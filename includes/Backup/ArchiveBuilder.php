<?php
namespace BackupEase\Backup;

use WP_Error;
use ZipArchive;
use BackupEase\FileHandler;
use BackupEase\BackupEngine;
use BackupEase\Paths;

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

	/** @var int Count of files successfully added to archive */
	private int $files_successfully_added = 0;

	/** @var bool Whether PHP chunked mode is being used (false when system zip handled the archive) */
	private bool $uses_chunked_mode = false;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->file_handler = FileHandler::get_instance();
		$this->config       = BackupEngine::get_instance()->get_aggressiveness_config();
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

		// If force_chunked is true, always use PHP chunked mode for progress tracking
		if ( $force_chunked ) {
			return $this->initialize_php_archive( $source_dir );
		}

		// Check if WP-CLI/system zip is available
		$settings = \BackupEase\Plugin::get_settings();
		if ( ! empty( $settings['wpcli_enabled'] ) && $this->is_system_zip_available() ) {
			return $this->create_with_system_zip( $source_dir );
		}

		// Use PHP fallback
		return $this->initialize_php_archive( $source_dir );
	}

	/**
	 * Check if system zip command is available
	 *
	 * @return bool True if available
	 */
	private function is_system_zip_available(): bool {
		// proc_open is required for async execution with progress monitoring
		if ( ! function_exists( 'proc_open' ) ) {
			return false;
		}

		// Check common install paths first (avoids shell_exec disable_functions issues)
		foreach ( [ '/usr/bin/zip', '/usr/local/bin/zip', '/bin/zip' ] as $path ) {
			if ( @file_exists( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return true;
			}
		}

		// Fall back to shell_exec lookup
		if ( function_exists( 'shell_exec' ) ) {
			$output = @shell_exec( 'which zip 2>/dev/null' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return ! empty( trim( (string) $output ) );
		}

		return false;
	}

	/**
	 * Count files to be archived (quick estimation without building full list)
	 *
	 * @param string $source_dir Source directory
	 * @param array  $exclusions Paths to exclude
	 *
	 * @return int File count (0 on error)
	 */
	public function count_files_to_archive( string $source_dir, array $exclusions = [] ): int {
		$count = 0;
		$source_dir = trailingslashit( $source_dir );

		// Normalise exclusions for fast matching
		$normalised_exclusions = [];
		foreach ( $exclusions as $exclusion ) {
			$normalised_exclusions[] = trailingslashit( $exclusion );
		}

		try {
			$dir_iterator = new \RecursiveDirectoryIterator(
				$source_dir,
				\FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS
			);

			// Prune excluded nodes during recursion: returning false for a
			// directory stops the iterator descending into it, so excluded
			// subtrees are never walked.
			$filtered = new \RecursiveCallbackFilterIterator(
				$dir_iterator,
				static function ( $current ) use ( $normalised_exclusions ): bool {
					$path = trailingslashit( $current->getPathname() );
					foreach ( $normalised_exclusions as $exclusion ) {
						if ( false !== strpos( $path, $exclusion ) ) {
							return false;
						}
					}
					return true;
				}
			);

			$iterator = new \RecursiveIteratorIterator(
				$filtered,
				\RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( $item->isFile() ) {
					$count++;
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			\BackupEase\Logger::warning( 'File count error: ' . $e->getMessage() );
		}

		return $count;
	}

	/**
	 * Create archive using system zip command
	 *
	 * @param string $source_dir Source directory
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function create_with_system_zip( string $source_dir ) {
		// Build the definitive file list once so the zip command processes
		// exactly the same files that were counted. Without this, zip -r does
		// its own live directory scan and picks up temp/cache files created
		// between the count pass and the archive pass, causing files_added_count
		// to exceed files_total.
		$files = $this->file_handler->get_file_list( $source_dir, $this->exclusions );
		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$file_count    = count( $files );
		$source_prefix = trailingslashit( $source_dir );

		// Write relative paths (relative to source_dir) for zip -@
		$file_list_path  = \BackupEase\Paths::get_staging_dir() . '/system-zip-file-list.txt';
		$relative_paths = [];
		foreach ( $files as $absolute_path ) {
			$relative_paths[] = ltrim( str_replace( $source_prefix, '', $absolute_path ), '/' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $file_list_path, implode( "\n", $relative_paths ), LOCK_EX ) ) {
			return new WP_Error(
				'file_list_write_failed',
				__( 'Failed to write file list for system ZIP.', 'backupease' )
			);
		}

		// Feed the pre-built list via stdin so zip touches exactly those files
		$command = sprintf(
			'cd %s && zip %s -@ < %s 2>&1',
			escapeshellarg( $source_dir ),
			escapeshellarg( $this->output_file ),
			escapeshellarg( $file_list_path )
		);

		// Get estimated size for progress monitoring
		$estimated_size = $this->estimate_archive_size( $source_dir, $this->exclusions );
		if ( is_wp_error( $estimated_size ) ) {
			$estimated_size = 0;
		}

		\BackupEase\Logger::info( sprintf( '[ZIP] %d files to archive, estimated size: %s', $file_count, size_format( $estimated_size ) ) );

		// Store file count in state for frontend progress display
		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();
		if ( $state ) {
			$state['files_total']     = $file_count;
			$state['files_done']      = 0;
			$state['last_updated_at'] = time();
			$engine->save_state( $state );
		}

		// Use proc_open for async execution with progress monitoring if available
		if ( function_exists( 'proc_open' ) ) {
			\BackupEase\Logger::info( '[ZIP] Starting system zip with proc_open' );
			$result = $this->create_with_system_zip_async( $command, $estimated_size, $file_count );
		} else {
			// Fallback to synchronous execution
			\BackupEase\Logger::info( '[ZIP] Starting system zip with shell_exec (synchronous)' );
			$output = shell_exec( $command ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

			if ( ! file_exists( $this->output_file ) ) {
				wp_delete_file( $file_list_path );
				return new WP_Error(
					'system_zip_failed',
					sprintf(
						/* translators: %s: command output */
						__( 'System zip command failed: %s', 'backupease' ),
						$output
					)
				);
			}

			\BackupEase\Logger::info( '[ZIP] System zip completed successfully' );
			$result = true;
		}

		// Clean up the temp file list now that zip has finished
		if ( file_exists( $file_list_path ) ) {
			wp_delete_file( $file_list_path );
		}

		// Archive finished: pin the file counter to the real total so the upload phase
		// inherits files_done === files_total. Guarded on success and on an active backup
		// state (the standalone create-archive command has no state file).
		if ( true === $result ) {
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
				__( 'Failed to start system ZIP process.', 'backupease' )
			);
		}

		// Get process info for logging
		$proc_status = proc_get_status( $proc );
		$pid = $proc_status['pid'] ?? 'unknown';
		\BackupEase\Logger::info( sprintf( '[ZIP] System zip process started, PID: %s', $pid ) );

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
		$files_added_count = 0; // Count files from zip output

		while ( true ) {
			$loop_count++;

			// Check if backup has been cancelled
			$engine = BackupEngine::get_instance();
			$state = $engine->get_state();
			if ( $state && ( $state['cancelled'] ?? false ) ) {
				\BackupEase\Logger::info( '[ZIP] Cancellation requested, terminating zip process' );
				// Terminate the zip process
				proc_terminate( $proc, 15 ); // SIGTERM
				usleep( 500000 ); // Wait 500ms for graceful termination
				if ( proc_get_status( $proc )['running'] ) {
					proc_terminate( $proc, 9 ); // SIGKILL if still running
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $pipes[1] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $pipes[2] );
				proc_close( $proc );

				return new WP_Error(
					'zip_cancelled',
					__( 'Archive creation cancelled by user.', 'backupease' )
				);
			}

			$status = proc_get_status( $proc );
			$current_time = time();

			// Read output incrementally to count files being added
			$new_output = (string) stream_get_contents( $pipes[1] );
			$new_error = (string) stream_get_contents( $pipes[2] );
			$output .= $new_output;
			$error_output .= $new_error;

			// Count "adding:" lines in zip output to track actual file progress
			if ( ! empty( $new_output ) ) {
				$files_added_count += substr_count( $new_output, 'adding:' );
			}

			// Monitor file size for progress (if file exists)
			$file_exists = file_exists( $this->output_file );
			if ( $file_exists && $estimated_size > 0 ) {
				clearstatcache( true, $this->output_file );
				$current_size = filesize( $this->output_file );

				// Update progress every 2 seconds
				if ( $current_time - $last_update >= 2 ) {
					$progress = min( 100, ( $current_size / $estimated_size ) * 100 );
					$this->update_zip_progress( $progress, $current_size, $estimated_size, $files_added_count );
					$last_update = $current_time;
				}

				// Log progress every 30 seconds for debugging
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
				// File doesn't exist yet - use file count from output for progress
				$state = $engine->get_state();
				if ( $state ) {
					$state['last_updated_at'] = $current_time;

					// Update files_done based on counted files from zip output
					if ( $files_added_count > 0 ) {
						$state['files_done'] = min( $files_added_count, $state['files_total'] ?? $files_added_count );

						// Estimate progress based on file count
						if ( ! empty( $state['files_total'] ) && $state['files_total'] > 0 ) {
							$progress = min( 100, ( $files_added_count / $state['files_total'] ) * 100 );
							$state['progress'] = 35 + ( $progress * 0.40 ); // Map to 35-75% range
							$state['phase'] = sprintf(
								/* translators: 1: files done, 2: total files */
								__( 'Archiving files: %1$d / %2$d', 'backupease' ),
								min( $files_added_count, $state['files_total'] ),
								$state['files_total']
							);
						}
					}

					$engine->save_state( $state );
				}
				$last_update = $current_time;

				// Log progress every 30 seconds even without file size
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

			usleep( 100000 ); // 0.1 seconds
		}

		$output .= (string) stream_get_contents( $pipes[1] );
		$error_output .= (string) stream_get_contents( $pipes[2] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[2] );
		$exit_code = proc_close( $proc );

		$full_output = $output . $error_output;

		// Log completion details
		if ( ! empty( trim( $full_output ) ) ) {
			\BackupEase\Logger::info( '[ZIP] Process output: ' . substr( trim( $full_output ), 0, 500 ) );
		}

		// Check if file was created
		if ( ! file_exists( $this->output_file ) ) {
			\BackupEase\Logger::error( '[ZIP] Archive file not created, exit code: ' . $exit_code );
			return new WP_Error(
				'system_zip_failed',
				sprintf(
					/* translators: %s: command output */
					__( 'System zip command failed: %s', 'backupease' ),
					$full_output
				)
			);
		}

		// Log final archive size
		clearstatcache( true, $this->output_file );
		$final_size = filesize( $this->output_file );
		\BackupEase\Logger::info( sprintf( '[ZIP] Archive created successfully: %s', size_format( $final_size ) ) );

		return true;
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
		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();

		// Calculate actual progress within the archiving range (35-75%)
		$zip_progress = 35 + ( $progress * 0.40 ); // Map 0-100% to 35-75% range

		// Don't let progress jump more than 20% at once
		if ( ! empty( $state['progress'] ) && $zip_progress > $state['progress'] + 20 ) {
			$zip_progress = $state['progress'] + 20;
		}

		$state['progress']        = round( $zip_progress, 2 );
		$state['phase']           = sprintf(
			/* translators: 1: current size, 2: estimated size */
			__( 'Creating archive: %1$s / %2$s', 'backupease' ),
			size_format( $current_size, 2 ),
			size_format( $estimated_size, 2 )
		);
		$state['last_updated_at'] = time();

		// files_done must track the REAL number of files zip has reported adding
		// (parsed from its 'adding:' output). A byte-ratio estimate undershoots the
		// real count and can move backwards; the byte ratio drives only the bar above.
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
		// Check if ZipArchive is available
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'ziparchive_unavailable',
				__( 'ZipArchive extension is not available. Please enable it in PHP.', 'backupease' )
			);
		}

		// Get list of all files
		$files = $this->file_handler->get_file_list( $source_dir, $this->exclusions );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		if ( empty( $files ) ) {
			return new WP_Error(
				'no_files',
				__( 'No files found to archive', 'backupease' )
			);
		}

		$this->files_to_add    = $files;
		$this->files_processed = 0;

		// Initialize byte tracking (will be populated during processing for better performance)
		$this->file_sizes = [];
		$this->total_bytes = 0;
		$this->bytes_processed = 0;

		// Create initial zip file
		$zip = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		if ( true !== $result ) {
			return new WP_Error(
				'zip_create_failed',
				sprintf(
					/* translators: %s: error code */
					__( 'Failed to create ZIP archive. Error code: %s', 'backupease' ),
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
				__( 'ZipArchive extension is not available', 'backupease' )
			);
		}

		$zip    = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CREATE );

		if ( true !== $result ) {
			return new WP_Error(
				'zip_open_failed',
				sprintf(
					/* translators: %s: error code */
					__( 'Failed to open ZIP archive. Error code: %s', 'backupease' ),
					$result
				)
			);
		}

		$total_files       = count( $this->files_to_add );
		$files_since_flush = 0;
		$flush_interval    = 2000; // Close/reopen every 2000 files
		$last_state_update = microtime( true );
		$memory_limit      = $this->get_memory_limit_bytes();

		while ( $this->files_processed < $total_files ) {
			// Check cancellation every 500 files
			if ( 0 === $this->files_processed % 500 && $this->files_processed > 0 ) {
				$fresh_state = $engine->get_state();
				if ( $fresh_state && ( $fresh_state['cancelled'] ?? false ) ) {
					$zip->close();
					return new WP_Error(
						'archive_cancelled',
						__( 'Archive creation cancelled by user.', 'backupease' )
					);
				}
			}

			// Check memory - pause and reopen if at 85% of limit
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
					return new WP_Error( 'zip_reopen_failed', __( 'Failed to reopen ZIP archive after memory flush.', 'backupease' ) );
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
					sprintf(
						/* translators: 1: failure count, 2: last failed file */
						__( 'Too many files failed to archive (%1$d failures). Last failed: %2$s', 'backupease' ),
						count( $this->failed_files ),
						$file_path
					)
				);
			}

			$this->files_processed++;
			$files_since_flush++;

			// Flush ZIP every 2000 files to write data to disk
			if ( $files_since_flush >= $flush_interval ) {
				$zip->close();
				$zip    = new ZipArchive();
				$result = $zip->open( $this->output_file, ZipArchive::CREATE );
				if ( true !== $result ) {
					return new WP_Error( 'zip_reopen_failed', __( 'Failed to reopen ZIP archive.', 'backupease' ) );
				}
				$files_since_flush = 0;
			}

			// Update state every 3 seconds for progress polling
			$now = microtime( true );
			if ( $now - $last_state_update >= 3 ) {
				$progress             = ( $this->files_processed / $total_files ) * 100;
				$state['progress']    = 35 + (int) ( $progress * 0.4 ); // 35-75% range
				$state['files_total'] = $total_files;
				$state['files_done']  = min( $this->files_processed, $total_files );
				$state['phase']    = sprintf(
					/* translators: 1: files processed, 2: total files */
					__( 'Archiving files: %1$d / %2$d', 'backupease' ),
					min( $this->files_processed, $total_files ),
					$total_files
				);
				$engine->save_state( $state );
				$last_state_update = $now;
			}
		}

		// Final close
		$close_result = $zip->close();
		if ( false === $close_result ) {
			return new WP_Error(
				'zip_close_failed',
				__( 'Failed to finalize ZIP archive. Disk may be full or file corrupted.', 'backupease' )
			);
		}

		if ( ! empty( $this->failed_files ) ) {
			\BackupEase\Logger::warning( sprintf(
				'Archive complete with %d failed files out of %d total',
				count( $this->failed_files ),
				$total_files
			) );
		}

		// Archive finished: pin the counter to the real total so the upload phase
		// inherits files_done === files_total even if the last periodic tick was mid-run.
		$state['files_total'] = $total_files;
		$state['files_done']  = $total_files;
		$state['phase']       = sprintf(
			/* translators: 1: files processed, 2: total files */
			__( 'Archiving files: %1$d / %2$d', 'backupease' ),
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
				__( 'ZipArchive extension is not available', 'backupease' )
			);
		}

		$start_time = microtime( true );
		$max_time   = $this->config['max_execution_time'];
		$batch_size = $this->config['zip_batch_size'];

		// Open existing zip file
		$zip    = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CREATE );

		if ( true !== $result ) {
			return new WP_Error(
				'zip_open_failed',
				sprintf(
					/* translators: %s: error code */
					__( 'Failed to open ZIP archive. Error code: %s', 'backupease' ),
					$result
				)
			);
		}

		$files_added = 0;
		$total_files = count( $this->files_to_add );
		$memory_limit = $this->get_memory_limit_bytes();

		// Add files in batches
		while ( $this->files_processed < $total_files && $files_added < $batch_size ) {
			// Check execution time
			if ( microtime( true ) - $start_time >= $max_time ) {
				break;
			}

			// Check memory usage - pause if at 85% of limit
			$memory_usage = memory_get_usage( true );
			if ( $memory_usage > ( $memory_limit * 0.85 ) ) {
				\BackupEase\Logger::warning( sprintf(
					'Memory usage at 85%%, pausing archive. Usage: %s / %s',
					size_format( $memory_usage ),
					size_format( $memory_limit )
				) );
				break;
			}

			$file_path  = $this->files_to_add[ $this->files_processed ];
			$add_result = $this->safe_add_file( $zip, $file_path );

			if ( $add_result ) {
				$files_added++;
				$this->files_successfully_added++;

				// Track bytes processed on-the-fly (lazy calculation for performance)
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
				// Too many failures - abort
				$zip->close();
				return new WP_Error(
					'archive_failures',
					sprintf(
						/* translators: 1: failure count, 2: last failed file */
						__( 'Too many files failed to archive (%1$d failures). Last failed: %2$s', 'backupease' ),
						count( $this->failed_files ),
						$file_path
					)
				);
			}

			$this->files_processed++;

		}

		// Close and save zip file - validate the result
		$close_result = $zip->close();
		if ( false === $close_result ) {
			return new WP_Error(
				'zip_close_failed',
				__( 'Failed to finalize ZIP archive. Disk may be full or file corrupted.', 'backupease' )
			);
		}

		// Check if complete
		$complete = $this->files_processed >= $total_files;

		// Log warning if completed with failures
		if ( $complete && ! empty( $this->failed_files ) ) {
			\BackupEase\Logger::warning( sprintf(
				'Archive complete with %d failed files out of %d total',
				count( $this->failed_files ),
				$total_files
			) );
		}
		
		// Calculate progress - use file count based progress (simpler and faster)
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
				'message'           => sprintf(
					/* translators: 1: files processed, 2: total files */
					__( 'Archiving files: %1$d / %2$d', 'backupease' ),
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
			'message'           => sprintf(
				/* translators: 1: files processed, 2: total files */
				__( 'Archiving files: %1$d / %2$d', 'backupease' ),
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
				__( 'ZipArchive extension is not available', 'backupease' )
			);
		}

		if ( ! file_exists( $file_path ) ) {
			return new WP_Error(
				'file_not_found',
				sprintf(
					/* translators: %s: file path */
					__( 'File not found: %s', 'backupease' ),
					$file_path
				)
			);
		}

		$zip = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CREATE );

		if ( true !== $result ) {
			return new WP_Error(
				'zip_open_failed',
				sprintf(
					/* translators: %s: error code */
					__( 'Failed to open ZIP archive. Error code: %s', 'backupease' ),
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
				sprintf(
					/* translators: %s: file path */
					__( 'Failed to add file to archive: %s', 'backupease' ),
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
				sprintf(
					/* translators: %s: file path */
					__( 'Database SQL file not found: %s', 'backupease' ),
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
				__( 'Archive file not found', 'backupease' )
			);
		}

		$size = filesize( $this->output_file );

		if ( false === $size ) {
			return new WP_Error(
				'size_check_failed',
				__( 'Failed to get archive file size', 'backupease' )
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
				__( 'ZipArchive extension is not available', 'backupease' )
			);
		}

		if ( ! file_exists( $this->output_file ) ) {
			return new WP_Error(
				'archive_not_found',
				__( 'Archive file not found', 'backupease' )
			);
		}

		$zip = new ZipArchive();
		$result = $zip->open( $this->output_file, ZipArchive::CHECKCONS );

		if ( true !== $result ) {
			return new WP_Error(
				'archive_corrupted',
				sprintf(
					/* translators: %s: error code */
					__( 'Archive verification failed. Error code: %s', 'backupease' ),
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
		// Persist file list to a separate temp file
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

		// Load file list from separate temp file
		$file_list_path = $state['file_list_path'] ?? '';
		if ( ! empty( $file_list_path ) && file_exists( $file_list_path ) ) {
			$json = file_get_contents( $file_list_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$list = json_decode( $json, true );
			if ( is_array( $list ) ) {
				$this->files_to_add = $list;
			}
		}

		// Backward compatibility: fall back to inline list if present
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

		// Zip compression typically achieves 20-30% reduction
		// Use conservative 20% estimate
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
	 * Safely add a file to the ZIP archive.
	 *
	 * For files under 5 MB, reads content immediately via addFromString() to
	 * avoid the ZipArchive deferred-read race condition (files deleted/modified
	 * between addFile() and close() produce corrupt entries). Larger files use
	 * addFile() with an existence guard to avoid memory exhaustion.
	 *
	 * @param ZipArchive $zip       Open ZipArchive instance.
	 * @param string     $file_path Absolute path to the file.
	 *
	 * @return bool True if the file was added successfully, false otherwise.
	 */
	private function safe_add_file( ZipArchive $zip, string $file_path ): bool {
		$relative_path = Paths::relative_to_site_root( $file_path );

		// Guard: file must still exist and be readable
		if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			$this->failed_files[] = $file_path;
			\BackupEase\Logger::warning( 'File disappeared or unreadable during backup: ' . $file_path );
			return false;
		}

		$file_size_bytes = @filesize( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		// Small files (<5 MB): read immediately to eliminate deferred-read race condition
		if ( false !== $file_size_bytes && $file_size_bytes < 5 * 1024 * 1024 ) {
			$contents = @file_get_contents( $file_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( false === $contents ) {
				$this->failed_files[] = $file_path;
				\BackupEase\Logger::warning( 'Failed to read file for archive: ' . $file_path );
				return false;
			}

			$add_result = $zip->addFromString( $relative_path, $contents );
			unset( $contents ); // Free memory immediately

			if ( ! $add_result ) {
				$this->failed_files[] = $file_path;
				\BackupEase\Logger::warning( 'Failed to add file to archive: ' . $file_path );
				return false;
			}

			return true;
		}

		// Large files: use deferred addFile() (existence already verified above)
		$add_result = $zip->addFile( $file_path, $relative_path );

		if ( ! $add_result ) {
			$this->failed_files[] = $file_path;
			\BackupEase\Logger::warning( 'Failed to add file to archive: ' . $file_path );
			return false;
		}

		return true;
	}

	/**
	 * Get PHP memory limit in bytes
	 *
	 * @return int Memory limit in bytes
	 */
	private function get_memory_limit_bytes(): int {
		$memory_limit = ini_get( 'memory_limit' );

		if ( '-1' === $memory_limit ) {
			return PHP_INT_MAX;
		}

		if ( preg_match( '/^(\d+)(.)$/', $memory_limit, $matches ) ) {
			$value = (int) $matches[1];
			$unit  = strtoupper( $matches[2] );

			switch ( $unit ) {
				case 'G':
					return $value * 1024 * 1024 * 1024;
				case 'M':
					return $value * 1024 * 1024;
				case 'K':
					return $value * 1024;
				default:
					return $value;
			}
		}

		// Default to 128MB if we can't parse the limit
		return 128 * 1024 * 1024;
	}
}