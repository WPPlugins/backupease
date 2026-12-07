<?php
namespace BackupEase\Backup;

use WP_Error;
use ZipArchive;
use BackupEase\FileHandler;
use BackupEase\BackupEngine;
use BackupEase\Paths;
use BackupEase\Msg;

defined( 'ABSPATH' ) || exit;

/**
 * ArchiveBuilder Class
 * Handles ZIP archive creation with WP-CLI/system and PHP fallback methods
 */
class ArchiveBuilder implements CompressionInterface {
	private FileHandler $file_handler;
	private string $output_file;
	private array $config;
	private array $files_to_add = [];
	private int $files_processed = 0;
	private array $exclusions = [];
	private int $total_bytes = 0;
	private int $bytes_processed = 0;
	private array $file_sizes = [];

	/** @var array Files that failed to add to archive */
	private array $failed_files = [];

	/** @var array Files that were gone by the time the archive reached them - see safe_add_file() */
	private array $vanished_files = [];

	/** @var int Count of files successfully added to archive */
	private int $files_successfully_added = 0;

	/** @var bool Whether PHP chunked mode is being used (false when system zip handled the archive) */
	private bool $uses_chunked_mode = false;

	/** @var callable|null Progress reporter for callers that have no BackupEngine state to write through */
	private $progress_callback = null;

	/** @var int Number of files handed to the system zip command, kept for progress reporting */
	private int $system_zip_file_count = 0;

	/** @var IoThrottle Holds archive writes to the configured bytes-per-second ceiling */
	private IoThrottle $throttle;

	/** @var int Bytes the last safe_add_file() call put into the archive */
	private int $last_add_bytes = 0;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->file_handler = FileHandler::get_instance();
		$this->config       = BackupEngine::get_instance()->get_aggressiveness_config();
		$this->throttle     = IoThrottle::from_config( $this->config );
	}

	/**
	 * Set a progress reporter for callers that have no backup state.
	 *
	 * The system zip path reports through backup-state.json, which exists only
	 * while a real backup is running. A migration builds its archive outside that
	 * state, so update_zip_progress() finds nothing to write to and its progress
	 * bar would sit still for the whole of the blocking zip call. A caller in that
	 * position passes a reporter here instead. The callback receives one array
	 * with 'progress' (0-100), 'files_done' and 'files_total'.
	 *
	 * @param callable|null $callback Progress reporter, or null to clear.
	 *
	 * @return void
	 */
	public function set_progress_callback( ?callable $callback ): void {
		$this->progress_callback = $callback;
	}

	/**
	 * Send progress to the caller-supplied reporter, when one was set.
	 *
	 * @param float $progress    Progress within the archive phase (0-100).
	 * @param int   $files_done  Files added so far.
	 * @param int   $files_total Total files to add.
	 *
	 * @return void
	 */
	private function report_progress( float $progress, int $files_done, int $files_total ): void {
		if ( null === $this->progress_callback ) {
			return;
		}

		call_user_func(
			$this->progress_callback,
			[
				'progress'    => $progress,
				'files_done'  => $files_done,
				'files_total' => $files_total,
			]
		);
	}

	/**
	 * Start archive creation
	 *
	 * @param string $output_file   Output ZIP file path
	 * @param string $source_dir    Source directory to archive
	 * @param array  $exclusions    Paths to exclude
	 * @param bool   $force_chunked Force chunked PHP mode for progress tracking
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function start_archive( string $output_file, string $source_dir, array $exclusions = [], bool $force_chunked = false ) {
		$this->output_file = $output_file;
		$this->exclusions  = $exclusions;

		if ( $force_chunked ) {
			return $this->initialize_php_archive( $source_dir );
		}

		$settings = \BackupEase\Plugin::get_settings();
		if ( ! empty( $settings['wpcli_enabled'] ) && self::is_system_zip_available() ) {
			return $this->create_with_system_zip( $source_dir );
		}

		return $this->initialize_php_archive( $source_dir );
	}

	/**
	 * Check if system zip command is available
	 *
	 * Public and static because callers outside a backup need the same answer
	 * before deciding whether they can hand work to the binary - the Pro
	 * migration asks it before appending its SQL dump in place.
	 *
	 * @return bool True if available
	 */
	public static function is_system_zip_available(): bool {
		if ( ! function_exists( 'proc_open' ) ) {
			return false;
		}

		foreach ( [ '/usr/bin/zip', '/usr/local/bin/zip', '/bin/zip' ] as $path ) {
			if ( @file_exists( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return true;
			}
		}

		if ( function_exists( 'shell_exec' ) ) {
			$is_windows = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) );
			$lookup     = $is_windows ? 'where zip 2>nul' : 'which zip 2>/dev/null';

			$output = @shell_exec( $lookup ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return ! empty( trim( (string) $output ) );
		}

		return false;
	}

	/**
	 * Create archive using system zip command
	 *
	 * @param string $source_dir Source directory
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function create_with_system_zip( string $source_dir ) {
		$files = $this->file_handler->get_file_list( $source_dir, $this->exclusions );
		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$file_count    = count( $files );
		$source_prefix = trailingslashit( $source_dir );

		$file_list_path = \BackupEase\Paths::get_staging_dir() . '/system-zip-file-list.txt';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$list_handle = fopen( $file_list_path, 'wb' );
		if ( false === $list_handle ) {
			return new WP_Error(
				'file_list_write_failed',
				Msg::t( static fn() => __( 'Failed to write file list for system ZIP.', 'backupease' ) )
			);
		}

		$list_written = true;
		flock( $list_handle, LOCK_EX );

		foreach ( $files as $absolute_path ) {
			$relative_path = ltrim( str_replace( $source_prefix, '', $absolute_path ), '/' );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( false === fwrite( $list_handle, $relative_path . "\n" ) ) {
				$list_written = false;
				break;
			}
		}

		flock( $list_handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $list_handle );

		unset( $files );

		if ( ! $list_written ) {
			wp_delete_file( $file_list_path );

			return new WP_Error(
				'file_list_write_failed',
				Msg::t( static fn() => __( 'Failed to write file list for system ZIP.', 'backupease' ) )
			);
		}

		$exec_prefix = 'Windows' === PHP_OS_FAMILY ? '' : 'exec ';

		$command = sprintf(
			'cd %s && %szip %s -@ < %s 2>&1',
			escapeshellarg( $source_dir ),
			$exec_prefix,
			escapeshellarg( $this->output_file ),
			escapeshellarg( $file_list_path )
		);

		$estimated_size = $this->estimate_archive_size( $source_dir, $this->exclusions );
		if ( is_wp_error( $estimated_size ) ) {
			$estimated_size = 0;
		}

		\BackupEase\Logger::info( sprintf( '[ZIP] %d files to archive, estimated size: %s', $file_count, size_format( $estimated_size ) ) );

		$this->system_zip_file_count = $file_count;
		$this->report_progress( 0.0, 0, $file_count );

		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();
		if ( $state ) {
			$state['files_total']     = $file_count;
			$state['files_done']      = 0;
			$state['last_updated_at'] = time();
			$engine->save_state( $state );
		}

		if ( function_exists( 'proc_open' ) ) {
			\BackupEase\Logger::info( '[ZIP] Starting system zip with proc_open' );
			$result = $this->create_with_system_zip_async( $command, $estimated_size, $file_count );
		} else {
			\BackupEase\Logger::info( '[ZIP] Starting system zip with shell_exec (synchronous)' );
			$output = shell_exec( $command ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

			if ( ! file_exists( $this->output_file ) ) {
				wp_delete_file( $file_list_path );
				return new WP_Error(
					'system_zip_failed',
					Msg::t(
						/* translators: %s: command output */
						static fn() => __( 'System zip command failed: %s', 'backupease' ),
						self::summarize_zip_output( (string) $output )
					)
				);
			}

			\BackupEase\Logger::info( '[ZIP] System zip completed successfully' );
			$result = true;
		}

		if ( file_exists( $file_list_path ) ) {
			wp_delete_file( $file_list_path );
		}

		if ( true === $result ) {
			$this->report_progress( 100.0, $file_count, $file_count );

			$state = $engine->get_state();
			if ( $state && ! empty( $state['files_total'] ) ) {
				$state['files_done']      = (int) $state['files_total'];
				$state['last_updated_at'] = time();
				$engine->save_state( $state );
			}
		}

		return $result;
	}

	/**
	 * Create archive with system ZIP asynchronously and monitor progress
	 *
	 * @param string $command        ZIP command to execute
	 * @param int    $estimated_size Estimated final archive size
	 * @param int    $file_count     Estimated number of files to archive
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function create_with_system_zip_async( string $command, int $estimated_size, int $file_count = 0 ) {
		$descriptors = [
			0 => [ 'pipe', 'r' ],
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		];

		$proc = proc_open( $command, $descriptors, $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open,Generic.PHP.ForbiddenFunctions.Found

		if ( ! is_resource( $proc ) ) {
			\BackupEase\Logger::error( '[ZIP] Failed to start system ZIP process via proc_open' );
			return new WP_Error(
				'proc_open_failed',
				Msg::t( static fn() => __( 'Failed to start system ZIP process.', 'backupease' ) )
			);
		}

		$engine      = BackupEngine::get_instance();
		$proc_status = proc_get_status( $proc );
		$zip_pid     = (int) ( $proc_status['pid'] ?? 0 );

		$exit_status = $proc_status['running'] ? null : $proc_status;
		\BackupEase\Logger::info( sprintf( '[ZIP] System zip process started, PID: %s', $zip_pid > 0 ? $zip_pid : 'unknown' ) );

		$engine->record_process_pid( 'zip', $zip_pid, wp_basename( $this->output_file ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[0] );
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$output = '';
		$error_output = '';
		$last_update = 0;
		$last_log = 0;
		$loop_count = 0;
		$start_time = time();
		$files_added_count = 0;
		$last_size = 0;

		while ( true ) {
			$loop_count++;

			$state = $engine->get_state();
			if ( $state && ( $state['cancelled'] ?? false ) ) {
				\BackupEase\Logger::info( '[ZIP] Cancellation requested, terminating zip process' );

				$cont_signal = IoThrottle::cont_signal();
				if ( 0 !== $cont_signal ) {
					proc_terminate( $proc, $cont_signal );
				}

				proc_terminate( $proc, 15 );
				usleep( 500000 );
				if ( proc_get_status( $proc )['running'] ) {
					proc_terminate( $proc, 9 );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $pipes[1] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $pipes[2] );
				proc_close( $proc );
				$engine->clear_process_pid( 'zip' );

				return new WP_Error(
					'zip_cancelled',
					Msg::t( static fn() => __( 'Archive creation cancelled by user.', 'backupease' ) )
				);
			}

			$status = proc_get_status( $proc );
			if ( null === $exit_status && ! $status['running'] ) {
				$exit_status = $status;
			}
			$current_time = time();

			$new_output = (string) stream_get_contents( $pipes[1] );
			$new_error = (string) stream_get_contents( $pipes[2] );
			$output .= $new_output;
			$error_output .= $new_error;

			if ( ! empty( $new_output ) ) {
				$files_added_count += substr_count( $new_output, 'adding:' );
			}

			$file_exists  = file_exists( $this->output_file );
			$current_size = 0;
			if ( $file_exists ) {
				clearstatcache( true, $this->output_file );
				$current_size = (int) filesize( $this->output_file );
			}

			if ( $file_exists && $estimated_size > 0 ) {
				if ( $current_time - $last_update >= 2 ) {
					$progress = min( 100, ( $current_size / $estimated_size ) * 100 );
					$this->update_zip_progress( $progress, $current_size, $estimated_size, $files_added_count );
					$last_update = $current_time;
				}

				if ( $current_time - $last_log >= 30 ) {
					\BackupEase\Logger::info( sprintf(
						'[ZIP] Progress: %s / %s (%.1f%%), files: %d, loop: %d',
						size_format( $current_size ),
						size_format( $estimated_size ),
						min( 100, ( $current_size / $estimated_size ) * 100 ),
						$files_added_count,
						$loop_count
					) );
					$last_log = $current_time;
				}
			} elseif ( $current_time - $last_update >= 2 ) {
				$this->report_progress(
					$this->system_zip_file_count > 0 ? min( 100, ( $files_added_count / $this->system_zip_file_count ) * 100 ) : 0.0,
					$files_added_count,
					$this->system_zip_file_count
				);

				$state = $engine->get_state();
				if ( $state ) {
					$state['last_updated_at'] = $current_time;

					if ( $files_added_count > 0 ) {
						$state['files_done'] = min( $files_added_count, $state['files_total'] ?? $files_added_count );

						if ( ! empty( $state['files_total'] ) && $state['files_total'] > 0 ) {
							$progress = min( 100, ( $files_added_count / $state['files_total'] ) * 100 );
							$state['progress'] = 35 + ( $progress * 0.40 );
							$state['phase'] = Msg::t(
								/* translators: 1: files done, 2: total files */
								static fn() => __( 'Archiving files: %1$d / %2$d', 'backupease' ),
								min( $files_added_count, $state['files_total'] ),
								$state['files_total']
							);
						}
					}

					$engine->save_state( $state );
				}
				$last_update = $current_time;

				if ( $current_time - $last_log >= 30 ) {
					\BackupEase\Logger::info( sprintf(
						'[ZIP] Waiting for file (files counted from output: %d), loop: %d',
						$files_added_count,
						$loop_count
					) );
					$last_log = $current_time;
				}
			}

			if ( ! $status['running'] ) {
				\BackupEase\Logger::info( sprintf( '[ZIP] Process finished after %d loop iterations, exit code: %s', $loop_count, $status['exitcode'] ?? 'unknown' ) );
				break;
			}

			$held      = $this->throttle->hold_tree( BackupEngine::get_process_tree( $zip_pid ), max( 0, $current_size - $last_size ) );
			$last_size = $current_size;

			if ( $held > 0.0 ) {
				continue;
			}

			usleep( 100000 );
		}

		$output .= (string) stream_get_contents( $pipes[1] );
		$error_output .= (string) stream_get_contents( $pipes[2] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[2] );
		$exit_code = proc_close( $proc );
		$engine->clear_process_pid( 'zip' );

		$state = $engine->get_state();
		if ( $state && ( $state['cancelled'] ?? false ) ) {
			\BackupEase\Logger::info( '[ZIP] Process ended after a cancel request' );

			return new WP_Error(
				'zip_cancelled',
				Msg::t( static fn() => __( 'Archive creation cancelled by user.', 'backupease' ) )
			);
		}

		$full_output = $output . $error_output;

		if ( ! empty( trim( $full_output ) ) ) {
			\BackupEase\Logger::info( '[ZIP] Process output (tail): ' . substr( trim( $full_output ), -500 ) );
		}

		$status    = $exit_status ?? $status;
		$exit_note = WorkerWatch::describe_exit( $status );

		if ( ! file_exists( $this->output_file ) || WorkerWatch::is_fatal_zip_exit( $status ) ) {
			\BackupEase\Logger::error( sprintf( '[ZIP] Archive not finished, exit code: %s, proc_close: %d, %s', $status['exitcode'] ?? 'unknown', $exit_code, '' !== $exit_note ? $exit_note : 'no signal' ) );

			$messages = self::summarize_zip_output( $full_output );
			$messages = __( 'no output', 'backupease' ) === $messages ? '' : WorkerWatch::strip_paths( $messages );

			return new WP_Error(
				'system_zip_failed',
				Msg::join(
					array_filter(
						[
							Msg::t(
								/* translators: 1: how the process ended, 2: files added, 3: total files */
								static fn() => __( 'The zip process stopped before the archive was finished (%1$s) after %2$d of %3$d files.', 'backupease' ),
								'' !== $exit_note ? $exit_note : Msg::t( static fn() => __( 'no archive was written', 'backupease' ) ),
								$files_added_count,
								$file_count
							),
							WorkerWatch::low_disk_note( dirname( $this->output_file ) ),
							'' !== $messages ? Msg::t(
								/* translators: %s: output of the zip command */
								static fn() => __( 'zip said: %s', 'backupease' ),
								$messages
							) : '',
						]
					)
				)
			);
		}

		clearstatcache( true, $this->output_file );
		$final_size = filesize( $this->output_file );
		\BackupEase\Logger::info( sprintf( '[ZIP] Archive created successfully: %s', size_format( $final_size ) ) );

		return true;
	}

	/**
	 * Reduce raw zip output to the part worth showing in an error message.
	 *
	 * zip prints one "adding:" line per file, so on a failed run the output can
	 * be hundreds of kilobytes of progress lines with the real reason (for
	 * example "zip error: Interrupted") at the very end. The full output still
	 * goes to the log; the error message keeps only the last few lines that are
	 * not progress lines, capped in length.
	 *
	 * @param string $output Raw zip output (stdout and stderr).
	 * @return string Short text for the error message.
	 */
	public static function summarize_zip_output( string $output ): string {
		$output = (string) preg_replace( '/\b(?:adding|updating): [^\r\n]*?\((?:deflated|stored)[^)]*\)/', "\n", $output );
		$output = (string) preg_replace( '/\b(?:adding|updating): [^\r\n]*?(?=zip (?:error|warning)|\\r?$)/m', "\n", $output );

		$lines = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', $output ) ?: [] ), 'strlen' ) );
		$text  = implode( ' ', array_slice( $lines, -5 ) );

		if ( mb_strlen( $text ) > 500 ) {
			$text = '...' . mb_substr( $text, -497 );
		}

		return '' === $text ? __( 'no output', 'backupease' ) : $text;
	}

	/**
	 * Update system ZIP progress in backup state
	 *
	 * @param float $progress          Progress percentage (0-100)
	 * @param int   $current_size      Current archive file size in bytes
	 * @param int   $estimated_size    Estimated final size in bytes
	 * @param int   $files_added_count Real number of files zip has reported adding
	 *
	 * @return void
	 */
	private function update_zip_progress( float $progress, int $current_size, int $estimated_size, int $files_added_count = 0 ): void {
		$this->report_progress( $progress, $files_added_count, $this->system_zip_file_count );

		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();

		if ( null === $state ) {
			return;
		}

		$zip_progress = 35 + ( $progress * 0.40 );

		if ( ! empty( $state['progress'] ) && $zip_progress > $state['progress'] + 20 ) {
			$zip_progress = $state['progress'] + 20;
		}

		$state['progress']        = round( $zip_progress, 2 );
		$state['phase']           = Msg::t(
			/* translators: 1: current size, 2: estimated size */
			static fn() => __( 'Creating archive: %1$s / %2$s', 'backupease' ),
			Msg::bytes( $current_size ),
			Msg::bytes( $estimated_size )
		);
		$state['last_updated_at'] = time();

		if ( $files_added_count > 0 && ! empty( $state['files_total'] ) ) {
			$state['files_done'] = min( $files_added_count, (int) $state['files_total'] );
		}

		$engine->save_state( $state );
	}

	/**
	 * Initialize PHP-based archive creation
	 *
	 * @param string $source_dir Source directory
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function initialize_php_archive( string $source_dir ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'ziparchive_unavailable',
				Msg::t( static fn() => __( 'ZipArchive extension is not available. Please enable it in PHP.', 'backupease' ) )
			);
		}

		$files = $this->file_handler->get_file_list( $source_dir, $this->exclusions );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		if ( empty( $files ) ) {
			return new WP_Error(
				'no_files',
				Msg::t( static fn() => __( 'No files found to archive', 'backupease' ) )
			);
		}

		$this->files_to_add    = $files;
		$this->files_processed = 0;

		$this->file_sizes = [];
		$this->total_bytes = 0;
		$this->bytes_processed = 0;

		$zip = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		if ( true !== $result ) {
			return new WP_Error(
				'zip_create_failed',
				Msg::t(
					/* translators: %s: error code */
					static fn() => __( 'Failed to create ZIP archive. Error code: %s', 'backupease' ),
					$result
				)
			);
		}

		$this->uses_chunked_mode = true;
		$zip->close();

		return true;
	}

	/**
	 * Process ALL files in a single long-running call.
	 *
	 * Designed for the long-running AJAX endpoint where there is no per-request
	 * time limit. Keeps the ZIP open for longer stretches (reopening every 2000
	 * files to flush), updates the backup state for progress polling every few
	 * seconds, and checks the cancellation flag periodically.
	 *
	 * @param BackupEngine $engine Backup engine instance for state persistence.
	 * @param array        $state  Current backup state (passed by reference).
	 *
	 * @return true|WP_Error True on success, WP_Error on failure or cancellation.
	 */
	public function process_all( BackupEngine $engine, array &$state ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'ziparchive_unavailable',
				Msg::t( static fn() => __( 'ZipArchive extension is not available', 'backupease' ) )
			);
		}

		$zip    = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CREATE );

		if ( true !== $result ) {
			return new WP_Error(
				'zip_open_failed',
				Msg::t(
					/* translators: %s: error code */
					static fn() => __( 'Failed to open ZIP archive. Error code: %s', 'backupease' ),
					$result
				)
			);
		}

		$total_files       = count( $this->files_to_add );
		$files_since_flush = 0;
		$bytes_since_flush = 0;
		$flush_interval    = 2000;
		$flush_bytes       = 67108864;
		$last_state_update = microtime( true );
		$memory_limit      = $this->get_memory_limit_bytes();

		while ( $this->files_processed < $total_files ) {
			if ( 0 === $this->files_processed % 500 && $this->files_processed > 0 ) {
				$fresh_state = $engine->get_state();
				if ( $fresh_state && ( $fresh_state['cancelled'] ?? false ) ) {
					$zip->close();
					return new WP_Error(
						'archive_cancelled',
						Msg::t( static fn() => __( 'Archive creation cancelled by user.', 'backupease' ) )
					);
				}
			}

			$memory_usage = memory_get_usage( true );
			if ( $memory_usage > ( $memory_limit * 0.85 ) ) {
				\BackupEase\Logger::warning( sprintf(
					'Memory usage at 85%%, flushing archive. Usage: %s / %s',
					size_format( $memory_usage ),
					size_format( $memory_limit )
				) );
				$zip->close();
				$zip    = new ZipArchive();
				$result = $zip->open( $this->output_file, ZipArchive::CREATE );
				if ( true !== $result ) {
					return new WP_Error( 'zip_reopen_failed', Msg::t( static fn() => __( 'Failed to reopen ZIP archive after memory flush.', 'backupease' ) ) );
				}
				$files_since_flush = 0;
			}

			$file_path  = $this->files_to_add[ $this->files_processed ];
			$add_result = $this->safe_add_file( $zip, $file_path );

			if ( $add_result ) {
				$this->files_successfully_added++;
			} elseif ( count( $this->failed_files ) > 100 ) {
				$zip->close();
				return new WP_Error(
					'archive_failures',
					Msg::t(
						/* translators: 1: failure count, 2: last failed file */
						static fn() => __( 'Too many files failed to archive (%1$d failures). Last failed: %2$s', 'backupease' ),
						count( $this->failed_files ),
						$file_path
					)
				);
			}

			$this->files_processed++;
			$files_since_flush++;
			$bytes_since_flush += $this->last_add_bytes;

			if ( $files_since_flush >= $flush_interval || $bytes_since_flush >= $flush_bytes ) {
				$zip->close();
				$zip    = new ZipArchive();
				$result = $zip->open( $this->output_file, ZipArchive::CREATE );
				if ( true !== $result ) {
					return new WP_Error( 'zip_reopen_failed', Msg::t( static fn() => __( 'Failed to reopen ZIP archive.', 'backupease' ) ) );
				}
				$files_since_flush = 0;
				$bytes_since_flush = 0;
			}

			$this->throttle->wait( $this->last_add_bytes );

			$now = microtime( true );
			if ( $now - $last_state_update >= 3 ) {
				$progress             = ( $this->files_processed / $total_files ) * 100;
				$state['progress']    = 35 + (int) ( $progress * 0.4 );
				$state['files_total'] = $total_files;
				$state['files_done']  = min( $this->files_processed, $total_files );
				$state['phase']    = Msg::t(
					/* translators: 1: files processed, 2: total files */
					static fn() => __( 'Archiving files: %1$d / %2$d', 'backupease' ),
					min( $this->files_processed, $total_files ),
					$total_files
				);
				$engine->save_state( $state );
				$last_state_update = $now;
			}
		}

		$close_result = $zip->close();
		if ( false === $close_result ) {
			return new WP_Error(
				'zip_close_failed',
				Msg::t( static fn() => __( 'Failed to finalize ZIP archive. Disk may be full or file corrupted.', 'backupease' ) )
			);
		}

		$this->log_skipped_files( $total_files );

		$state['files_total'] = $total_files;
		$state['files_done']  = $total_files;
		$state['phase']       = Msg::t(
			/* translators: 1: files processed, 2: total files */
			static fn() => __( 'Archiving files: %1$d / %2$d', 'backupease' ),
			$total_files,
			$total_files
		);
		$engine->save_state( $state );

		return true;
	}

	/**
	 * Process a chunk of files (for PHP fallback)
	 *
	 * @return array|WP_Error Progress status or error
	 */
	public function process_chunk() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'ziparchive_unavailable',
				Msg::t( static fn() => __( 'ZipArchive extension is not available', 'backupease' ) )
			);
		}

		$start_time = microtime( true );
		$max_time   = $this->config['max_execution_time'];
		$batch_size = $this->config['zip_batch_size'];

		$zip    = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CREATE );

		if ( true !== $result ) {
			return new WP_Error(
				'zip_open_failed',
				Msg::t(
					/* translators: %s: error code */
					static fn() => __( 'Failed to open ZIP archive. Error code: %s', 'backupease' ),
					$result
				)
			);
		}

		$files_added = 0;
		$bytes_added = 0;
		$flush_bytes = 67108864;
		$total_files = count( $this->files_to_add );
		$memory_limit = $this->get_memory_limit_bytes();
		$first_file   = $this->files_processed;

		while ( $this->files_processed < $total_files && $files_added < $batch_size ) {
			if ( microtime( true ) - $start_time >= $max_time ) {
				break;
			}

			$memory_usage = memory_get_usage( true );
			if ( $memory_usage > ( $memory_limit * 0.85 ) ) {
				\BackupEase\Logger::warning( sprintf(
					'Memory usage at 85%%, pausing archive. Usage: %s / %s',
					size_format( $memory_usage ),
					size_format( $memory_limit )
				) );

				if ( $this->files_processed === $first_file ) {
					$zip->close();
					return new WP_Error(
						'memory_too_low',
						Msg::t(
							/* translators: 1: memory in use, 2: PHP memory limit */
							static fn() => __( 'Not enough PHP memory to add the next file to the archive (%1$s in use, limit %2$s). Ask your host to raise the PHP memory limit.', 'backupease' ),
							Msg::bytes( (int) $memory_usage ),
							Msg::bytes( (int) $memory_limit )
						)
					);
				}
				break;
			}

			$file_path  = $this->files_to_add[ $this->files_processed ];
			$add_result = $this->safe_add_file( $zip, $file_path );

			if ( $add_result ) {
				$files_added++;
				$this->files_successfully_added++;

				if ( file_exists( $file_path ) && is_readable( $file_path ) ) {
					$size = @filesize( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					if ( false !== $size ) {
						$this->bytes_processed += $size;
						if ( ! isset( $this->file_sizes[ $file_path ] ) ) {
							$this->file_sizes[ $file_path ] = $size;
							$this->total_bytes += $size;
						}
					}
				}
			} elseif ( count( $this->failed_files ) > 100 ) {
				$zip->close();
				return new WP_Error(
					'archive_failures',
					Msg::t(
						/* translators: 1: failure count, 2: last failed file */
						static fn() => __( 'Too many files failed to archive (%1$d failures). Last failed: %2$s', 'backupease' ),
						count( $this->failed_files ),
						$file_path
					)
				);
			}

			$this->files_processed++;
			$bytes_added += $this->last_add_bytes;

			$this->throttle->wait( $this->last_add_bytes );

			if ( $bytes_added >= $flush_bytes ) {
				break;
			}
		}

		$close_result = $zip->close();
		if ( false === $close_result ) {
			return new WP_Error(
				'zip_close_failed',
				Msg::t( static fn() => __( 'Failed to finalize ZIP archive. Disk may be full or file corrupted.', 'backupease' ) )
			);
		}

		$complete = $this->files_processed >= $total_files;

		if ( $complete ) {
			$this->log_skipped_files( $total_files );
		}


		$progress = $total_files > 0 ? ( $this->files_processed / $total_files ) * 100 : 100;

		if ( $complete ) {
			return [
				'complete'          => true,
				'progress'          => 100,
				'files_total'       => $total_files,
				'files_processed'   => $this->files_processed,
				'files_added'       => $this->files_successfully_added,
				'failed_files'      => count( $this->failed_files ),
				'bytes_total'       => $this->total_bytes,
				'bytes_processed'   => $this->bytes_processed,
				'message'           => Msg::t(
					/* translators: 1: files processed, 2: total files */
					static fn() => __( 'Archiving files: %1$d / %2$d', 'backupease' ),
					$total_files,
					$total_files
				),
			];
		}

		return [
			'complete'          => false,
			'progress'          => round( $progress, 2 ),
			'files_total'       => $total_files,
			'files_processed'   => $this->files_processed,
			'files_added'       => $this->files_successfully_added,
			'failed_files'      => count( $this->failed_files ),
			'bytes_total'       => $this->total_bytes,
			'bytes_processed'   => $this->bytes_processed,
			'message'           => Msg::t(
				/* translators: 1: files processed, 2: total files */
				static fn() => __( 'Archiving files: %1$d / %2$d', 'backupease' ),
				min( $this->files_processed, $total_files ),
				$total_files
			),
		];
	}

	/**
	 * Add single file to archive
	 *
	 * @param string $file_path File path to add
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function add_file( string $file_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'ziparchive_unavailable',
				Msg::t( static fn() => __( 'ZipArchive extension is not available', 'backupease' ) )
			);
		}

		if ( ! file_exists( $file_path ) ) {
			return new WP_Error(
				'file_not_found',
				Msg::t(
					/* translators: %s: file path */
					static fn() => __( 'File not found: %s', 'backupease' ),
					$file_path
				)
			);
		}

		$zip = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CREATE );

		if ( true !== $result ) {
			return new WP_Error(
				'zip_open_failed',
				Msg::t(
					/* translators: %s: error code */
					static fn() => __( 'Failed to open ZIP archive. Error code: %s', 'backupease' ),
					$result
				)
			);
		}

		$relative_path = Paths::relative_to_site_root( $file_path );
		$add_result    = $zip->addFile( $file_path, $relative_path );

		$zip->close();

		if ( ! $add_result ) {
			return new WP_Error(
				'add_file_failed',
				Msg::t(
					/* translators: %s: file path */
					static fn() => __( 'Failed to add file to archive: %s', 'backupease' ),
					$file_path
				)
			);
		}

		return true;
	}

	/**
	 * Add database SQL file to archive
	 *
	 * @param string $sql_file SQL file path
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function add_database_file( string $sql_file ) {
		if ( ! file_exists( $sql_file ) ) {
			return new WP_Error(
				'sql_file_not_found',
				Msg::t(
					/* translators: %s: file path */
					static fn() => __( 'Database SQL file not found: %s', 'backupease' ),
					$sql_file
				)
			);
		}

		return $this->add_file( $sql_file );
	}

	/**
	 * Get archive file size
	 *
	 * @return int|WP_Error File size in bytes or error
	 */
	public function get_archive_size() {
		if ( ! file_exists( $this->output_file ) ) {
			return new WP_Error(
				'archive_not_found',
				Msg::t( static fn() => __( 'Archive file not found', 'backupease' ) )
			);
		}

		$size = filesize( $this->output_file );

		if ( false === $size ) {
			return new WP_Error(
				'size_check_failed',
				Msg::t( static fn() => __( 'Failed to get archive file size', 'backupease' ) )
			);
		}

		return $size;
	}

	/**
	 * Verify archive integrity
	 *
	 * @return bool|WP_Error True if valid, WP_Error if corrupted
	 */
	public function verify_archive() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'ziparchive_unavailable',
				Msg::t( static fn() => __( 'ZipArchive extension is not available', 'backupease' ) )
			);
		}

		if ( ! file_exists( $this->output_file ) ) {
			return new WP_Error(
				'archive_not_found',
				Msg::t( static fn() => __( 'Archive file not found', 'backupease' ) )
			);
		}

		$zip = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CHECKCONS );

		if ( true !== $result ) {
			return new WP_Error(
				'archive_corrupted',
				Msg::t(
					/* translators: %s: error code */
					static fn() => __( 'Archive verification failed. Error code: %s', 'backupease' ),
					$result
				)
			);
		}

		$zip->close();

		return true;
	}

	/**
	 * Get current archive state (for resuming)
	 *
	 * The file list is stored in a separate temp file to avoid bloating
	 * the main backup-state.json with thousands of paths on every write.
	 *
	 * @return array State array
	 */
	public function get_state(): array {
		$file_list_path = $this->get_file_list_path();
		if ( ! empty( $this->files_to_add ) && ! empty( $file_list_path ) ) {
			file_put_contents( $file_list_path, wp_json_encode( $this->files_to_add ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return [
			'output_file'     => $this->output_file,
			'files_processed' => $this->files_processed,
			'exclusions'      => $this->exclusions,
			'file_list_path'  => $file_list_path,
		];
	}

	/**
	 * Get the path for the separate file list temp file
	 *
	 * @return string File path for the file list JSON
	 */
	private function get_file_list_path(): string {
		$staging_dir = BackupEngine::get_instance()->get_staging_dir();

		return $staging_dir . '/archive-file-list.json';
	}

	/**
	 * Whether the archive still requires process_chunk() calls to complete.
	 *
	 * Returns false when the system ZIP command handled the archive synchronously inside
	 * start_archive(), meaning no chunk loop is needed by the caller.
	 *
	 * @return bool
	 */
	public function needs_chunked_processing(): bool {
		return $this->uses_chunked_mode && $this->files_processed < count( $this->files_to_add );
	}

	/**
	 * Restore archive state (for resuming)
	 *
	 * @param array $state State array
	 *
	 * @return void
	 */
	public function restore_state( array $state ): void {
		$this->output_file       = $state['output_file'] ?? '';
		$this->files_processed   = $state['files_processed'] ?? 0;
		$this->exclusions        = $state['exclusions'] ?? [];
		$this->uses_chunked_mode = true;

		$file_list_path = $state['file_list_path'] ?? '';
		if ( ! empty( $file_list_path ) && file_exists( $file_list_path ) ) {
			$json = file_get_contents( $file_list_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$list = json_decode( $json, true );
			if ( is_array( $list ) ) {
				$this->files_to_add = $list;
			}
		}

		if ( empty( $this->files_to_add ) && ! empty( $state['files_to_add'] ) ) {
			$this->files_to_add = $state['files_to_add'];
		}
	}

	/**
	 * Estimate total archive size
	 *
	 * @param string $source_dir Source directory
	 * @param array  $exclusions Exclusions
	 *
	 * @return int|WP_Error Estimated size in bytes or error
	 */
	public function estimate_archive_size( string $source_dir, array $exclusions = [] ) {
		$size = $this->file_handler->get_directory_size( $source_dir, $exclusions );

		if ( is_wp_error( $size ) ) {
			return $size;
		}

		return (int) ( $size * 0.8 );
	}

	/**
	 * Return the file extension for ZIP archives.
	 *
	 * @return string
	 */
	public function get_archive_extension(): string {
		return 'zip';
	}

	/**
	 * Clean up temporary files
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function cleanup() {
		if ( file_exists( $this->output_file ) ) {
			return $this->file_handler->delete_file( $this->output_file );
		}

		return true;
	}

	/**
	 * Report anything the finished archive is missing.
	 *
	 * The two counts are logged at different levels because they mean different
	 * things: a vanished file is routine housekeeping on a live site, while a
	 * genuine failure is something the site owner may need to look at.
	 *
	 * @param int $total_files Number of files the archive set out to add.
	 *
	 * @return void
	 */
	private function log_skipped_files( int $total_files ): void {
		if ( ! empty( $this->vanished_files ) ) {
			\BackupEase\Logger::info( sprintf(
				'Archive complete: %d of %d files were deleted by the site while it was running and are not in the archive',
				count( $this->vanished_files ),
				$total_files
			) );
		}

		if ( ! empty( $this->failed_files ) ) {
			\BackupEase\Logger::warning( sprintf(
				'Archive complete with %d failed files out of %d total',
				count( $this->failed_files ),
				$total_files
			) );
		}
	}

	/**
	 * Safely add a file to the ZIP archive.
	 *
	 * For files under 5 MB, reads content immediately via addFromString() to
	 * avoid the ZipArchive deferred-read race condition (files deleted/modified
	 * between addFile() and close() produce corrupt entries). Larger files use
	 * addFile() with an existence guard to avoid memory exhaustion.
	 *
	 * Leaves the size of the file just added in $this->last_add_bytes, so the callers
	 * can flush and throttle on bytes rather than on a file count.
	 *
	 * **A file that is simply gone is not a failure.** The file list is built in one
	 * pass and then consumed over minutes, and a live site deletes files for the whole
	 * of that window: page caches expire, sessions and temp files are swept, log files
	 * rotate. Those go to $vanished_files, which nothing aborts on - the archive is
	 * short a file that no longer exists, which is the correct outcome. Only a file
	 * that is still there and still will not come back goes to $failed_files, which is
	 * what the callers' 100-failure abort counts, because that is a real fault (bad
	 * permissions, unreadable media, a full disk) that will apply to the rest of the
	 * run too. Lumping the two together aborted whole backups over nothing: a single
	 * WP Super Cache directory churning through 101 expiring HTML files during a
	 * migration archive was enough, and the cache was never worth archiving at all.
	 *
	 * @param ZipArchive $zip       Open ZipArchive instance.
	 * @param string     $file_path Absolute path to the file.
	 *
	 * @return bool True if the file was added successfully, false otherwise.
	 */
	private function safe_add_file( ZipArchive $zip, string $file_path ): bool {
		$this->last_add_bytes = 0;
		$relative_path        = Paths::relative_to_site_root( $file_path );

		if ( ! file_exists( $file_path ) ) {
			$this->vanished_files[] = $file_path;
			\BackupEase\Logger::info( 'File disappeared before it could be archived: ' . $file_path );
			return false;
		}

		if ( ! is_readable( $file_path ) ) {
			$this->failed_files[] = $file_path;
			\BackupEase\Logger::warning( 'File unreadable during backup: ' . $file_path );
			return false;
		}

		$file_size_bytes = @filesize( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		if ( false !== $file_size_bytes && $file_size_bytes < 5 * 1024 * 1024 ) {
			$contents = @file_get_contents( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( false === $contents ) {
				clearstatcache( true, $file_path );

				if ( ! file_exists( $file_path ) ) {
					$this->vanished_files[] = $file_path;
					\BackupEase\Logger::info( 'File disappeared mid-read during backup: ' . $file_path );
					return false;
				}

				$this->failed_files[] = $file_path;
				\BackupEase\Logger::warning( 'Failed to read file for archive: ' . $file_path );
				return false;
			}

			$add_result = $zip->addFromString( $relative_path, $contents );
			unset( $contents );

			if ( ! $add_result ) {
				$this->failed_files[] = $file_path;
				\BackupEase\Logger::warning( 'Failed to add file to archive: ' . $file_path );
				return false;
			}

			$this->last_add_bytes = (int) $file_size_bytes;

			return true;
		}

		$add_result = $zip->addFile( $file_path, $relative_path );

		if ( ! $add_result ) {
			$this->failed_files[] = $file_path;
			\BackupEase\Logger::warning( 'Failed to add file to archive: ' . $file_path );
			return false;
		}

		$this->last_add_bytes = false === $file_size_bytes ? 0 : (int) $file_size_bytes;

		return true;
	}

	/**
	 * Get PHP memory limit in bytes
	 *
	 * @return int Memory limit in bytes
	 */
	private function get_memory_limit_bytes(): int {
		$memory_limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		if ( $memory_limit < 1 ) {
			return PHP_INT_MAX;
		}

		return $memory_limit;
	}
}