<?php
namespace BackupEase\Backup;

use WP_Error;
use BackupEase\FileHandler;
use BackupEase\BackupEngine;
use BackupEase\Msg;
use BackupEase\Restore\SqlImporter;

defined( 'ABSPATH' ) || exit;

/**
 * DatabaseDumper Class
 * Handles MySQL database export with WP-CLI and PHP fallback methods
 */
class DatabaseDumper {
	/**
	 * Size in bytes after which the PHP dump starts a new INSERT, like mysqldump does.
	 *
	 * Keeps every statement well under the server's max_allowed_packet (4 to 64 MB).
	 * A single row bigger than this still gets a statement of its own.
	 *
	 * @var int
	 */
	private const MAX_INSERT_BYTES = 1048576;

	/**
	 * Backslash escapes for a binary value inside _binary'...', the same set
	 * mysqldump uses. Works byte by byte, so any bytes come back unchanged.
	 *
	 * @var array<string,string>
	 */
	private const BINARY_ESCAPES = [
		'\\'   => '\\\\',
		"'"    => "\\'",
		'"'    => '\\"',
		"\0"   => '\\0',
		"\n"   => '\\n',
		"\r"   => '\\r',
		"\x1a" => '\\Z',
	];

	/**
	 * Flag added to the WP-CLI dump command for a consistent, non-locking InnoDB dump.
	 *
	 * @var string
	 */
	private const SNAPSHOT_FLAG = ' --single-transaction';

	private FileHandler $file_handler;
	private string $output_file;
	private array $config;
	private int $current_offset = 0;
	private string $current_table = '';
	private array $tables = [];
	private array $table_sizes = [];
	private int $total_db_size = 0;
	private int $bytes_processed = 0;

	/**
	 * Whether the PHP fallback was used instead of WP-CLI for the current dump.
	 * Callers (e.g. BackupCommand::run_background) can inspect this to decide
	 * whether they need to loop through process_chunk() calls.
	 */
	private bool $used_php_fallback = false;

	/**
	 * Everything the last WP-CLI dump attempt printed, for run_dump_command().
	 *
	 * @var string
	 */
	private string $last_dump_output = '';

	/**
	 * Table the row order below was worked out for.
	 *
	 * @var string
	 */
	private string $order_table = '';

	/**
	 * Primary key columns of that table, in key order. Empty: the rows are read unordered.
	 *
	 * @var array
	 */
	private array $order_columns = [];

	/**
	 * The primary key column when it is a single integer column, so each slice can start
	 * after the last key read instead of counting rows from the top. Empty otherwise.
	 *
	 * @var string
	 */
	private string $seek_column = '';

	/**
	 * Last value of $seek_column written to the dump, null before the first slice.
	 *
	 * @var string|null
	 */
	private ?string $last_key = null;

	/**
	 * Table whose columns $select_columns describes.
	 *
	 * @var string
	 */
	private string $columns_table = '';

	/**
	 * Columns to read from $columns_table, empty to read every column. Only set when the table
	 * has generated columns, which MySQL computes itself and refuses a value for on restore.
	 *
	 * @var string[]
	 */
	private array $select_columns = [];

	/**
	 * Binary, blob and bit columns of $columns_table, as column name => 'bit' or 'binary'.
	 * Their values are written as _binary escaped bytes, numbers or hex, never as plain quoted text.
	 *
	 * @var array<string,string>
	 */
	private array $binary_columns = [];

	/**
	 * Included tables (post-exclusion) for the current run, sorted alphabetically
	 * to match mysqldump's output order for accurate per-table progress mapping.
	 *
	 * @var array
	 */
	private array $included_tables = [];

	/**
	 * Tables a restore is working with, which never go into a backup.
	 *
	 * @var array
	 */
	private array $working_tables = [];

	/**
	 * Tables of another WordPress site that shares this database, which are left out.
	 *
	 * @var array
	 */
	private array $other_site_tables = [];

	/**
	 * Tables actually excluded this run (configured exclusions ∩ existing tables).
	 * Surfaced in the live log so users can verify their exclusions took effect.
	 *
	 * @var array
	 */
	private array $excluded_applied = [];

	/**
	 * Database views, which never go into a backup.
	 *
	 * @var array
	 */
	private array $views = [];

	/** @var IoThrottle Holds dump writes to the configured bytes-per-second ceiling */
	private IoThrottle $throttle;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->file_handler = FileHandler::get_instance();
		$this->config       = BackupEngine::get_instance()->get_aggressiveness_config();
		$this->throttle     = IoThrottle::from_config( $this->config );
	}

	/**
	 * Whether the PHP fallback was used for the most recent start_dump() call.
	 * Useful for callers that need to know whether to loop process_chunk().
	 *
	 * @return bool
	 */
	public function used_php_fallback(): bool {
		return $this->used_php_fallback;
	}

	/**
	 * Start database dump
	 *
	 * Tries WP-CLI first (when wpcli_enabled and not forced to PHP). If the
	 * WP-CLI dump fails for any reason (e.g. exec() disabled on the server),
	 * it automatically falls back to the PHP-based chunked dump so the backup
	 * never hard-fails due to a missing execution function.
	 *
	 * @param string $output_file       Output SQL file path.
	 * @param bool   $force_php_fallback Force PHP fallback, skipping WP-CLI.
	 *
	 * @return bool|WP_Error True on success (WP-CLI path), true on PHP init
	 *                       success, or WP_Error only when PHP fallback itself fails.
	 */
	public function start_dump( string $output_file, bool $force_php_fallback = false ) {
		$this->output_file      = $output_file;
		$this->used_php_fallback = false;

		$settings = \BackupEase\Plugin::get_settings();

		if ( ! $force_php_fallback && ! empty( $settings['wpcli_enabled'] ) ) {
			$result = $this->dump_with_wpcli();

			if ( ! is_wp_error( $result ) ) {
				return $result;
			}

			\BackupEase\Logger::warning(
				'WP-CLI database dump failed, switching to PHP fallback: ' . $result->get_error_message()
			);
		}

		\BackupEase\Logger::info( 'Using PHP chunked mode for database dump' );
		$this->used_php_fallback = true;
		return $this->initialize_php_dump();
	}

	/**
	 * Dump database using WP-CLI
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function dump_with_wpcli() {
		\BackupEase\Logger::info( '[WP-CLI] Starting WP-CLI database dump attempt' );

		$can_shell_exec = function_exists( 'shell_exec' );
		$can_proc_open  = function_exists( 'proc_open' );

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Function availability: shell_exec=%s, proc_open=%s',
				$can_shell_exec ? 'YES' : 'NO',
				$can_proc_open ? 'YES' : 'NO'
			)
		);

		if ( ! $can_shell_exec && ! $can_proc_open ) {
			\BackupEase\Logger::warning( '[WP-CLI] Neither shell_exec() nor proc_open() is available' );
			return new WP_Error(
				'no_exec_available',
				__( 'Neither shell_exec() nor proc_open() is available. Cannot use WP-CLI.', 'backupease' )
			);
		}

		$wpcli_supported = \BackupEase\ServerCapabilities::wpcli_db_dump_supported();
		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] ServerCapabilities::wpcli_db_dump_supported() = %s',
				$wpcli_supported ? 'YES' : 'NO'
			)
		);

		if ( ! $wpcli_supported ) {
			\BackupEase\Logger::warning( '[WP-CLI] exec() is disabled on this server' );
			return new WP_Error(
				'exec_disabled',
				__( 'WP-CLI database dump requires exec() which is disabled on this server. Using PHP fallback.', 'backupease' )
			);
		}

		$settings   = \BackupEase\Plugin::get_settings();
		$wpcli_path = ! empty( $settings['wpcli_path'] ) ? $settings['wpcli_path'] : '';

		if ( empty( $wpcli_path ) || 'wp' === $wpcli_path ) {
			$wpcli_path = \BackupEase\ServerCapabilities::find_wp_cli();
		}

		if ( empty( $wpcli_path ) ) {
			\BackupEase\Logger::warning( '[WP-CLI] WP-CLI executable could not be located' );
			return new WP_Error(
				'no_wpcli_binary',
				__( 'The WP-CLI executable could not be located on this server. Using PHP fallback.', 'backupease' )
			);
		}

		$this->compute_table_lists();
		$excluded_tables = array_merge( $this->get_excluded_tables(), $this->working_tables, $this->other_site_tables );

		if ( ! empty( $this->other_site_tables ) && strlen( implode( ',', $excluded_tables ) ) > 6000 ) {
			return new WP_Error(
				'exclude_list_too_long',
				__( 'The list of tables to skip is too long for WP-CLI. Using PHP fallback.', 'backupease' )
			);
		}

		$manifest_engine = BackupEngine::get_instance();
		$manifest_state  = $manifest_engine->get_state();
		if ( is_array( $manifest_state ) ) {
			$manifest_state['db_tables_total']    = count( $this->included_tables );
			$manifest_state['db_tables_excluded'] = $this->excluded_applied;
			$manifest_state['db_tables_done']     = 0;
			$manifest_engine->save_state( $manifest_state );
		}

		$excluded_tables = array_merge( $excluded_tables, $this->views );

		$php_cli = \BackupEase\Plugin::php_cli_for_launch( ! empty( $settings['php_cli_path'] ) ? (string) $settings['php_cli_path'] : '' );
		if ( empty( $php_cli ) ) {
			\BackupEase\Logger::warning( '[WP-CLI] No PHP CLI binary found - cannot run wp db export' );
			return new WP_Error(
				'no_php_cli',
				__( 'No PHP CLI binary found. WP-CLI requires the CLI SAPI.', 'backupease' )
			);
		}

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Configuration: php_cli=%s, wpcli_path=%s, excluded_tables=%s',
				$php_cli,
				$wpcli_path,
				! empty( $excluded_tables ) ? implode( ', ', $excluded_tables ) : 'none'
			)
		);

		$dump_binary  = self::resolve_dump_binary();
		$temp_bin_dir = '';

		self::apply_client_port_env();

		$command = sprintf(
			'%s %s db export %s --allow-root --path=%s',
			escapeshellarg( $php_cli ),
			escapeshellarg( $wpcli_path ),
			escapeshellarg( $this->output_file ),
			escapeshellarg( ABSPATH )
		);

		$charset = self::resolve_dump_charset();

		if ( '' !== $charset ) {
			$command .= ' --default-character-set=' . $charset;
			\BackupEase\Logger::info( '[WP-CLI] Dumping with character set: ' . $charset );
		}

		if ( ! empty( $dump_binary ) ) {
			if ( 'mysqldump' === strtolower( (string) pathinfo( $dump_binary, PATHINFO_FILENAME ) ) ) {
				self::prepend_to_path( dirname( $dump_binary ) );
			} else {
				$temp_bin_dir = self::create_mysqldump_symlink( $dump_binary );
				if ( ! empty( $temp_bin_dir ) ) {
					$current_path = getenv( 'PATH' );

					if ( ! is_string( $current_path ) || '' === $current_path ) {
						$current_path = '/usr/bin:/bin';
					}

					$command = 'env PATH=' . escapeshellarg( $temp_bin_dir . ':' . $current_path ) . ' ' . $command;
					\BackupEase\Logger::info( '[WP-CLI] Using PATH-based mysqldump symlink: ' . $temp_bin_dir );
				}
			}
		}

		if ( ! empty( $excluded_tables ) ) {
			$command .= ' ' . escapeshellarg( '--exclude_tables=' . implode( ',', $excluded_tables ) );
		}

		\BackupEase\Logger::info( '[WP-CLI] Executing command: ' . $command );

		$engine = BackupEngine::get_instance();
		$state = $engine->get_state();
		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Backup state before execution: cancelled=%s',
				isset( $state['cancelled'] ) ? ( $state['cancelled'] ? 'YES' : 'NO' ) : 'not set'
			)
		);

		if ( $can_proc_open ) {
			\BackupEase\Logger::info( '[WP-CLI] Using proc_open (async mode with progress tracking)' );
			$result = $this->run_dump_command( $command, true );
			self::cleanup_temp_bin_dir( $temp_bin_dir );
			return $result;
		}

		if ( $can_shell_exec ) {
			\BackupEase\Logger::info( '[WP-CLI] Using shell_exec (sync mode, no progress tracking)' );
			$result = $this->run_dump_command( $command, false );
			self::cleanup_temp_bin_dir( $temp_bin_dir );
			return $result;
		}

		\BackupEase\Logger::warning( '[WP-CLI] No execution method available (should not reach here)' );
		return new WP_Error(
			'no_exec_available',
			__( 'No execution method available for WP-CLI.', 'backupease' )
		);
	}

	/**
	 * Run the dump as one snapshot, and once more the old way when the snapshot is refused.
	 *
	 * The snapshot (SNAPSHOT_FLAG) reads InnoDB tables from one consistent view instead
	 * of locking every table it reads, so a busy shop can still take orders during the
	 * dump. mysqldump drops its --lock-tables default by itself when it is given.
	 *
	 * @param string $command WP-CLI command, without SNAPSHOT_FLAG.
	 * @param bool   $async   True for proc_open() with progress, false for shell_exec().
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function run_dump_command( string $command, bool $async ) {
		\BackupEase\Logger::info( '[WP-CLI] Dumping with single-transaction' );

		$this->last_dump_output = '';

		$result = $async ? $this->dump_with_wpcli_async( $command . self::SNAPSHOT_FLAG ) : $this->dump_with_wpcli_sync( $command . self::SNAPSHOT_FLAG );

		if ( ! is_wp_error( $result ) || 'wpcli_cancelled' === $result->get_error_code() || ! self::snapshot_refused( $this->last_dump_output ) ) {
			return $result;
		}

		\BackupEase\Logger::warning( '[WP-CLI] The snapshot dump was refused or failed (see output above), dumping again without --single-transaction' );

		return $async ? $this->dump_with_wpcli_async( $command ) : $this->dump_with_wpcli_sync( $command );
	}

	/**
	 * Whether dump output says the snapshot flag itself was refused.
	 *
	 * Three causes: a dump binary that does not know the option ("unknown option
	 * '--single-transaction'", or "unknown variable" from an option file parser),
	 * another plugin rebuilding or emptying a table mid-dump, which the snapshot
	 * cannot survive ("Got error: 1412: Table definition has changed"; without the
	 * flag the dump waits for the table instead), and MySQL 8.0.32 and later with GTID on, where the snapshot also runs
	 * FLUSH TABLES WITH READ LOCK and a database user without the RELOAD or
	 * FLUSH_TABLES privilege gets "Access denied". Without the flag mysqldump only
	 * needs LOCK TABLES, as before.
	 *
	 * @param string $output Everything the dump attempt printed.
	 *
	 * @return bool
	 */
	private static function snapshot_refused( string $output ): bool {
		return 1 === preg_match( '/unknown (?:option|variable)\W+(?:--)?single[-_]transaction|RELOAD or FLUSH_TABLES privilege|FLUSH TABLES WITH READ LOCK|Got error: 1412|Table definition has changed/i', $output );
	}

	/**
	 * Execute WP-CLI dump synchronously (no progress tracking)
	 *
	 * @param string $command WP-CLI command to execute
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function dump_with_wpcli_sync( string $command ) {
		\BackupEase\Logger::info( '[WP-CLI] Executing synchronous WP-CLI dump with shell_exec' );

		$command = 'cd ' . escapeshellarg( untrailingslashit( ABSPATH ) ) . ' && ' . $command;

		$output = (string) shell_exec( $command . ' 2>&1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

		$this->last_dump_output = $output;

		\BackupEase\Logger::info( '[WP-CLI] shell_exec completed' );

		$reportable = self::strip_benign_output( $output );

		if ( ! empty( $reportable ) ) {
			\BackupEase\Logger::info( '[WP-CLI] Command output: ' . $reportable );
		}

		$file_exists = file_exists( $this->output_file );
		$file_size = $file_exists ? filesize( $this->output_file ) : 0;

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Output file check: exists=%s, size=%s',
				$file_exists ? 'YES' : 'NO',
				$file_exists ? size_format( $file_size ) : 'N/A'
			)
		);

		if ( ! $file_exists || 0 === $file_size ) {
			\BackupEase\Logger::error(
				sprintf(
					'[WP-CLI] Dump failed - output file %s or empty',
					$file_exists ? 'is empty' : 'does not exist'
				)
			);
			return new WP_Error(
				'wpcli_dump_failed',
				sprintf(
					/* translators: %s: command output */
					__( 'WP-CLI database dump failed: %s', 'backupease' ),
					$output
				)
			);
		}

		\BackupEase\Logger::info( '[WP-CLI] Validating dump file' );
		return $this->validate_dump_file( $output );
	}

	/**
	 * Execute WP-CLI dump asynchronously with progress monitoring
	 *
	 * @param string $command WP-CLI command to execute
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function dump_with_wpcli_async( string $command ) {
		\BackupEase\Logger::info( '[WP-CLI] Initializing async WP-CLI dump with proc_open' );

		$descriptors = [
			0 => [ 'pipe', 'r' ],
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		];

		if ( 'Windows' !== PHP_OS_FAMILY ) {
			$command = 'exec ' . $command;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open,Generic.PHP.ForbiddenFunctions.Found
		$proc = proc_open( $command, $descriptors, $pipes, untrailingslashit( ABSPATH ) );

		if ( ! is_resource( $proc ) ) {
			\BackupEase\Logger::error( '[WP-CLI] proc_open() failed to create process resource' );
			return new WP_Error(
				'proc_open_failed',
				__( 'Failed to start WP-CLI process.', 'backupease' )
			);
		}

		\BackupEase\Logger::info( '[WP-CLI] Process created successfully, starting monitoring loop' );

		$engine      = BackupEngine::get_instance();
		$proc_status = proc_get_status( $proc );
		$dump_pid    = (int) ( $proc_status['pid'] ?? 0 );
		$engine->record_process_pid( 'db', $dump_pid, wp_basename( $this->output_file ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[0] );

		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$estimated_size = $this->file_handler->get_database_size();
		if ( is_wp_error( $estimated_size ) ) {
			$estimated_size = 0;
		}

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Estimated database size: %s',
				$estimated_size > 0 ? size_format( $estimated_size ) : 'unknown'
			)
		);

		$output = '';
		$error_output = '';
		$last_update = 0;
		$loop_count = 0;
		$exit_code  = -1;
		$last_size = 0;

		while ( true ) {
			$loop_count++;

			$state = $engine->get_state();
			$is_cancelled = $state && ( $state['cancelled'] ?? false );

			if ( 0 === $loop_count % 50 ) {
				\BackupEase\Logger::info(
					sprintf(
						'[WP-CLI] Monitoring loop iteration %d, cancelled=%s',
						$loop_count,
						$is_cancelled ? 'YES' : 'NO'
					)
				);
			}

			if ( $is_cancelled ) {
				\BackupEase\Logger::warning(
					sprintf(
						'[WP-CLI] Backup cancellation detected at loop %d, terminating WP-CLI process',
						$loop_count
					)
				);

				$engine->terminate_recorded_processes();

				$cont_signal = IoThrottle::cont_signal();
				if ( 0 !== $cont_signal ) {
					proc_terminate( $proc, $cont_signal );
				}

				proc_terminate( $proc, 15 );
				usleep( 500000 );
				if ( proc_get_status( $proc )['running'] ) {
					\BackupEase\Logger::info( '[WP-CLI] Process still running after SIGTERM, sending SIGKILL' );
					proc_terminate( $proc, 9 );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $pipes[1] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $pipes[2] );
				proc_close( $proc );

				\BackupEase\Logger::info( '[WP-CLI] Process terminated due to user cancellation' );
				
				return new WP_Error(
					'wpcli_cancelled',
					__( 'Database dump cancelled by user.', 'backupease' )
				);
			}

			$status = proc_get_status( $proc );

			$current_time = time();
			if ( $current_time - $last_update >= 1 ) {
				$current_table = $this->detect_current_table();
				if ( '' !== $current_table ) {
					$this->update_wpcli_table_progress( $current_table );
				} else {
					clearstatcache( true, $this->output_file );
					$current_size = file_exists( $this->output_file ) ? (int) filesize( $this->output_file ) : 0;
					$this->update_wpcli_progress( $current_size, $estimated_size );
				}
				$last_update = $current_time;
			}

			$output .= (string) stream_get_contents( $pipes[1] );
			$error_output .= (string) stream_get_contents( $pipes[2] );

			if ( ! $status['running'] ) {
				$exit_code = isset( $status['exitcode'] ) ? (int) $status['exitcode'] : -1;
				\BackupEase\Logger::info(
					sprintf(
						'[WP-CLI] Process finished after %d loop iterations, exit code: %s',
						$loop_count,
						isset( $status['exitcode'] ) ? $status['exitcode'] : 'unknown'
					)
				);
				break;
			}

			if ( $this->throttle->is_active() ) {
				clearstatcache( true, $this->output_file );
				$current_size = file_exists( $this->output_file ) ? (int) filesize( $this->output_file ) : 0;

				$held      = $this->throttle->hold_tree( BackupEngine::get_process_tree( $dump_pid ), max( 0, $current_size - $last_size ) );
				$last_size = $current_size;

				if ( $held > 0.0 ) {
					continue;
				}
			}

			usleep( 100000 );
		}

		$output .= (string) stream_get_contents( $pipes[1] );
		$error_output .= (string) stream_get_contents( $pipes[2] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[2] );
		$exit_code = self::resolve_exit_code( $exit_code, proc_close( $proc ) );
		$engine->clear_process_pid( 'db' );

		$state = $engine->get_state();
		if ( $state && ( $state['cancelled'] ?? false ) ) {
			\BackupEase\Logger::warning( '[WP-CLI] Process ended after a cancel request' );

			return new WP_Error(
				'wpcli_cancelled',
				__( 'Database dump cancelled by user.', 'backupease' )
			);
		}

		$full_output = $output . $error_output;

		$this->last_dump_output = $full_output;

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Process completed with exit code: %d',
				$exit_code
			)
		);

		$reportable_output = self::strip_benign_output( $output );
		$reportable_error  = self::strip_benign_output( $error_output );

		if ( ! empty( $reportable_output ) ) {
			\BackupEase\Logger::info( '[WP-CLI] STDOUT: ' . $reportable_output );
		}

		if ( ! empty( $reportable_error ) ) {
			\BackupEase\Logger::info( '[WP-CLI] STDERR: ' . $reportable_error );
		}

		$file_exists = file_exists( $this->output_file );
		$file_size = $file_exists ? filesize( $this->output_file ) : 0;

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Output file check: exists=%s, size=%s',
				$file_exists ? 'YES' : 'NO',
				$file_exists ? size_format( $file_size ) : 'N/A'
			)
		);

		if ( ! $file_exists || 0 === $file_size ) {
			\BackupEase\Logger::error(
				sprintf(
					'[WP-CLI] Dump failed - output file %s or empty',
					$file_exists ? 'is empty' : 'does not exist'
				)
			);
			return new WP_Error(
				'wpcli_dump_failed',
				sprintf(
					/* translators: %s: command output */
					__( 'WP-CLI database dump failed: %s', 'backupease' ),
					$full_output
				)
			);
		}

		\BackupEase\Logger::info( '[WP-CLI] Validating dump file' );
		return $this->validate_dump_file( $full_output, $exit_code );
	}

	/**
	 * Drop the output lines a perfectly healthy WP-CLI child writes anyway.
	 *
	 * Two of them are all but guaranteed on Windows and say nothing about the
	 * dump. `wp db export` decides whether to pass `--skip-column-statistics` by
	 * running `mysqldump --help | grep "column-statistics"` (DB_Command::export),
	 * a pipeline cmd.exe cannot run, so every Windows export reports `'grep' is
	 * not recognized`. And a php.ini declaring an extension the build does not
	 * ship makes the child announce that at startup - LocalWP does exactly this
	 * for imagick. Both were logged verbatim beside a backup that had just
	 * succeeded, where they read as the cause of a failure that never happened.
	 *
	 * Only these two exact shapes are dropped. `'mysqldump' is not recognized` is
	 * a real failure and has to survive, which is why this does not filter the
	 * general "is not recognized" form. Every failure path in this class reports
	 * the unfiltered output, so nothing is hidden from a run that went wrong.
	 *
	 * @param string $output Raw child output.
	 *
	 * @return string Output with the known-benign lines removed.
	 */
	private static function strip_benign_output( string $output ): string {
		$lines = preg_split( '/\R/', $output );

		if ( ! is_array( $lines ) ) {
			return trim( $output );
		}

		$kept           = [];
		$drop_next_hint = false;

		foreach ( $lines as $line ) {
			$trimmed = trim( $line );

			if ( $drop_next_hint && 'operable program or batch file.' === $trimmed ) {
				$drop_next_hint = false;
				continue;
			}

			$drop_next_hint = false;

			if ( 0 === strpos( $trimmed, "'grep' is not recognized" ) ) {
				$drop_next_hint = true;
				continue;
			}

			if ( preg_match( '/^(PHP )?Warning:\s+PHP Startup: Unable to load dynamic library/', $trimmed ) ) {
				continue;
			}

			$kept[] = $line;
		}

		return trim( implode( "\n", $kept ) );
	}

	/**
	 * Pick the exit code to trust for a finished process.
	 *
	 * @param int $seen   Exit code from the proc_get_status() call that saw the process stop, -1 if none.
	 * @param int $closed Return value of proc_close(), which is -1 on PHP < 8.3 once the status was read.
	 *
	 * @return int The exit code, or -1 when it is not known.
	 */
	private static function resolve_exit_code( int $seen, int $closed ): int {
		return -1 !== $seen ? $seen : $closed;
	}

	/**
	 * Validate dump file size
	 *
	 * @param string $output    Command output for logging
	 * @param int    $exit_code Exit code of the dump process, 0 when it is not known (shell_exec). -1 also means unknown.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function validate_dump_file( string $output, int $exit_code = 0 ) {
		if ( 0 !== $exit_code && -1 !== $exit_code ) {
			\BackupEase\Logger::error( sprintf( '[WP-CLI] Dump failed - exit code %d', $exit_code ) );

			return new WP_Error(
				'wpcli_dump_failed',
				sprintf(
					/* translators: %s: command output */
					__( 'WP-CLI database dump failed: %s', 'backupease' ),
					$output
				)
			);
		}

		$file_size     = filesize( $this->output_file );
		$expected_size = $this->file_handler->get_database_size();

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Validating dump file size: actual=%s, expected=%s',
				size_format( $file_size ),
				is_wp_error( $expected_size ) ? 'unknown' : size_format( $expected_size )
			)
		);
		
		if ( ! is_wp_error( $expected_size ) && $file_size < ( $expected_size * 0.1 ) ) {
			\BackupEase\Logger::warning(
				sprintf(
					'[WP-CLI] Database dump file (%s) is suspiciously small compared to database size (%s). Dump may be incomplete. WP-CLI output: %s',
					size_format( $file_size ),
					size_format( $expected_size ),
					$output
				)
			);
			
			return new WP_Error(
				'wpcli_dump_incomplete',
				sprintf(
					/* translators: 1: dump file size, 2: expected database size */
					__( 'WP-CLI database dump appears incomplete: dump file is %1$s but database is %2$s. This may indicate a timeout or memory limit issue.', 'backupease' ),
					size_format( $file_size ),
					size_format( $expected_size )
				)
			);
		}

		if ( ! self::dump_is_complete( $this->output_file ) ) {
			\BackupEase\Logger::warning(
				sprintf(
					'[WP-CLI] Database dump file (%s) does not end with the "Dump completed" line. WP-CLI output: %s',
					size_format( $file_size ),
					$output
				)
			);

			return new WP_Error(
				'wpcli_dump_incomplete',
				__( 'WP-CLI database dump was cut short: the file does not end with the normal "Dump completed" line.', 'backupease' )
			);
		}

		$this->scrub_dump_file();

		\BackupEase\Logger::info( '[WP-CLI] Dump file validation passed successfully' );
		return true;
	}

	/**
	 * Whether a dump file ends with the "-- Dump completed" line mysqldump writes last.
	 *
	 * Only the last 512 bytes are read. The match ignores case and trailing whitespace.
	 *
	 * @param string $file Dump file path.
	 *
	 * @return bool
	 */
	private static function dump_is_complete( string $file ): bool {
		$size   = is_file( $file ) ? (int) filesize( $file ) : 0;
		$handle = $size > 0 ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return false;
		}

		fseek( $handle, max( 0, $size - 512 ) );
		$tail = (string) fread( $handle, 512 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return 1 === preg_match( '/^-- Dump completed/mi', rtrim( $tail ) );
	}

	/**
	 * Blank this server's secrets inside a dump, keeping its length.
	 *
	 * The working directory secret names the folder every backup sits in, and the
	 * settings hold the Google Drive tokens and client secret and the S3 secret key, so a copy of the dump
	 * must not carry them. A restore keeps the live values (see
	 * RestoreEngine::capture_preserved_options()), so nothing is lost by blanking them
	 * here. The fill is the same length as the original, which keeps serialized
	 * settings valid and lets the WP-CLI file be edited in place instead of copied.
	 *
	 * @param string $sql SQL text, as written by mysqldump or generate_insert_statements().
	 *
	 * @return string The same text with the secret values replaced by dashes. Stored backup
	 *                paths are re-anchored by file name (Paths::resolve_backup_file_path()),
	 *                so history rows stay usable.
	 */
	public static function scrub_secrets( string $sql ): string {
		if ( false === strpos( $sql, 'backupease' ) && false === strpos( $sql, 'google_drive_' ) ) {
			return $sql;
		}

		$blank = static function ( array $match ): string {
			return $match[1] . str_repeat( '-', strlen( $match[2] ) );
		};

		$sql = preg_replace_callback( '/(backupease_dir_secret\',\s*\')([A-Za-z0-9]{32})(?=\')/', $blank, $sql );

		$sql = preg_replace_callback( '/(backupease-)([A-Za-z0-9]{32})(?![A-Za-z0-9])/', $blank, $sql );

		return preg_replace_callback(
			'/((?:google_drive_token|google_drive_refresh|google_drive_client_secret|s3_secret_key)\\\\?";s:(\d+):\\\\?")([^"\\\\\',]+)/',
			static function ( array $match ): string {
				$length = min( (int) $match[2], strlen( $match[3] ) );

				return $match[1] . str_repeat( '-', $length ) . substr( $match[3], $length );
			},
			$sql
		);
	}

	/**
	 * Run scrub_secrets() over the finished WP-CLI dump, in place.
	 *
	 * Reads the file once in blocks. The blocks overlap so a value cut by the end of
	 * one block is whole in the next. Because the fill keeps every length, the file
	 * is only rewritten where something changed.
	 *
	 * @return void
	 */
	private function scrub_dump_file(): void {
		$handle = fopen( $this->output_file, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large dump, edited in place in blocks.

		if ( false === $handle ) {
			\BackupEase\Logger::warning( 'Could not open the database dump to blank this server\'s secrets.' );
			return;
		}

		$block   = 4 * MB_IN_BYTES;
		$overlap = 8192;
		$offset  = 0;

		while ( true ) {
			fseek( $handle, $offset );
			$data = fread( $handle, $block + $overlap ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $data || '' === $data ) {
				break;
			}

			$clean = self::scrub_secrets( $data );

			if ( $clean !== $data ) {
				fseek( $handle, $offset );
				fwrite( $handle, $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}

			if ( strlen( $data ) <= $block ) {
				break;
			}

			$offset += $block;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * Character set both dump paths declare their bytes to be in.
	 *
	 * Left to itself, WP-CLI hands mysqldump whatever DB_CHARSET says. That is wrong
	 * on a very large number of sites: wpdb widens a DB_CHARSET of utf8 to utf8mb4 on
	 * any server that supports it, so wp-config can still say utf8 years after every
	 * table on the site became utf8mb4. Dumping such a site over a three-byte
	 * connection writes each four-byte character - emoji above all - into the dump as
	 * a question mark, and no restore can bring back what the dump never held.
	 *
	 * WP-CLI does guard against this exact case, but it gets the answer by shelling
	 * out to the mysql client, and that binary is not reliably on PATH from here. The
	 * charset wpdb is already connected with is the same answer without a subprocess,
	 * and passing it explicitly also stops WP-CLI from running the lookup at all.
	 *
	 * @return string Character set name, or empty string when it cannot be told.
	 */
	private static function resolve_dump_charset(): string {
		global $wpdb;

		$charset = strtolower( (string) $wpdb->charset );

		if ( 1 !== preg_match( '/^[a-z0-9_]+$/', $charset ) ) {
			return '';
		}

		return $charset;
	}

	/**
	 * Resolve the best available database dump binary.
	 *
	 * MariaDB deprecates the `mysqldump` symlink and will remove it in a future
	 * release. This method checks for `mariadb-dump` first (the canonical name),
	 * then falls back to `mysqldump`. The result reaches WP-CLI through PATH, since
	 * `wp db export` has no flag for naming the binary.
	 *
	 * @return string Absolute path to the dump binary, or empty string if neither is found.
	 */
	private static function resolve_dump_binary(): string {
		if ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) ) {
			foreach ( self::get_windows_dump_candidates() as $path ) {
				if ( file_exists( $path ) ) {
					\BackupEase\Logger::info( '[WP-CLI] Resolved dump binary: ' . $path );
					return $path;
				}
			}

			\BackupEase\Logger::info( '[WP-CLI] No explicit dump binary found, WP-CLI will use its default' );
			return '';
		}

		$candidates = [
			'/usr/bin/mariadb-dump',
			'/usr/local/bin/mariadb-dump',
			'/usr/bin/mysqldump',
			'/usr/local/bin/mysqldump',
		];

		foreach ( $candidates as $path ) {
			if ( file_exists( $path ) && is_executable( $path ) ) {
				\BackupEase\Logger::info( '[WP-CLI] Resolved dump binary: ' . $path );
				return $path;
			}
		}

		\BackupEase\Logger::info( '[WP-CLI] No explicit dump binary found, WP-CLI will use its default' );
		return '';
	}

	/**
	 * Build the list of candidate dump binaries on Windows.
	 *
	 * Only `mysqldump.exe` is accepted. The `mariadb-dump` alias handling used on
	 * POSIX depends on symlinks and an `env PATH=` prefix, neither of which exists
	 * here, so a MariaDB-only install simply falls through to the PHP dump rather
	 * than half-working. Windows servers rarely have either binary on the web
	 * process's PATH, which is why the bundled locations are probed explicitly.
	 *
	 * @return array List of absolute candidate paths, newest install first.
	 */
	private static function get_windows_dump_candidates(): array {
		$patterns  = [];
		$lightning = self::get_lightning_services_dir();

		if ( '' !== $lightning ) {
			$families = self::server_is_mariadb() ? [ 'mariadb', 'mysql' ] : [ 'mysql', 'mariadb' ];

			foreach ( $families as $family ) {
				$patterns[] = $lightning . '/' . $family . '-*/bin/*/bin/mysqldump.exe';
			}
		}

		$patterns[] = 'C:/xampp/mysql/bin/mysqldump.exe';
		$patterns[] = 'C:/Program Files/MySQL/MySQL Server */bin/mysqldump.exe';
		$patterns[] = 'C:/Program Files/MariaDB */bin/mysqldump.exe';

		$candidates = [];

		foreach ( $patterns as $pattern ) {
			$matches = glob( $pattern );

			if ( is_array( $matches ) ) {
				usort(
					$matches,
					static function ( string $a, string $b ): int {
						return strnatcasecmp( $b, $a );
					}
				);

				$candidates = array_merge( $candidates, $matches );
			}
		}

		return $candidates;
	}

	/**
	 * Point the MySQL client binaries at the port PHP is actually connecting on.
	 *
	 * WordPress can reach a non-standard port without DB_HOST ever naming it, because
	 * php.ini supplies it through mysqli.default_port - LocalWP relies on exactly that.
	 * mysqldump and mysql read neither file, default to 3306 and die with
	 * "Can't connect to server on 'localhost' (10061)". MYSQL_TCP_PORT is the
	 * client-side equivalent and is honoured by both binaries, so it also silences
	 * WP-CLI's separate character-set lookup. Skipped when DB_HOST names a port, since
	 * WP-CLI already forwards that itself.
	 */
	private static function apply_client_port_env(): void {
		if ( ! function_exists( 'putenv' ) || ! defined( 'DB_HOST' ) ) {
			return;
		}

		if ( 1 === preg_match( '/:\d+$/', (string) DB_HOST ) ) {
			return;
		}

		$port = (int) ini_get( 'mysqli.default_port' );

		if ( 1 > $port || 3306 === $port ) {
			return;
		}

		putenv( 'MYSQL_TCP_PORT=' . $port ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		\BackupEase\Logger::info( '[WP-CLI] Set MYSQL_TCP_PORT=' . $port . ' from mysqli.default_port' );
	}

	/**
	 * Determine whether the database server is MariaDB rather than MySQL.
	 *
	 * @return bool True when the server identifies itself as MariaDB.
	 */
	private static function server_is_mariadb(): bool {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'db_server_info' ) ) {
			return false;
		}

		return false !== stripos( (string) $wpdb->db_server_info(), 'mariadb' );
	}

	/**
	 * Locate LocalWP's `lightning-services` directory from the running PHP binary.
	 *
	 * Local installs its bundled PHP, MySQL and Apache as siblings under that one
	 * directory, so walking up from PHP_BINARY finds the MySQL client tree without
	 * hard-coding a user profile path. Returns an empty string off Local.
	 *
	 * @return string Normalised directory path, or empty string when not found.
	 */
	private static function get_lightning_services_dir(): string {
		$dir = wp_normalize_path( dirname( PHP_BINARY ) );

		while ( '' !== $dir && dirname( $dir ) !== $dir ) {
			if ( 'lightning-services' === basename( $dir ) ) {
				return $dir;
			}

			$dir = dirname( $dir );
		}

		return '';
	}

	/**
	 * Prepend a directory to the process PATH, skipping it when already present.
	 *
	 * putenv() writes to the real process environment block, which is what
	 * proc_open() hands to the child when no explicit environment is passed. The
	 * duplicate check matters because a FastCGI worker serves many requests and an
	 * unconditional prepend would grow PATH without bound.
	 *
	 * @param string $dir Directory to place at the front of PATH.
	 */
	private static function prepend_to_path( string $dir ): void {
		if ( ! function_exists( 'putenv' ) || '' === $dir ) {
			return;
		}

		$current = getenv( 'PATH' );

		if ( ! is_string( $current ) ) {
			$current = '';
		}

		$native = str_replace( '/', DIRECTORY_SEPARATOR, $dir );

		foreach ( explode( PATH_SEPARATOR, $current ) as $entry ) {
			if ( 0 === strcasecmp( rtrim( $entry, '\\/' ), $native ) ) {
				return;
			}
		}

		putenv( 'PATH=' . $native . PATH_SEPARATOR . $current ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		\BackupEase\Logger::info( '[WP-CLI] Prepended to PATH: ' . $native );
	}

	/**
	 * Create a temporary directory containing a `mysqldump` symlink to the given binary.
	 *
	 * Used when the resolved binary is `mariadb-dump` to avoid passing --mysqldump
	 * to WP-CLI (which forwards it verbatim to the binary, causing a fatal error).
	 *
	 * @param string $dump_binary Absolute path to the real dump binary.
	 * @return string Temp dir path on success, empty string on failure.
	 */
	private static function create_mysqldump_symlink( string $dump_binary ): string {
		if ( ! function_exists( 'symlink' ) ) {
			\BackupEase\Logger::warning( '[WP-CLI] symlink() is disabled on this host, cannot alias the dump binary' );
			return '';
		}

		$temp_bin_dir = sys_get_temp_dir() . '/backupease-bin-' . wp_generate_password( 32, false );

		if ( ! mkdir( $temp_bin_dir, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			\BackupEase\Logger::warning( '[WP-CLI] Could not create temp bin dir for mysqldump symlink' );
			return '';
		}

		$symlink = $temp_bin_dir . '/mysqldump';
		if ( ! symlink( $dump_binary, $symlink ) ) {
			\BackupEase\Logger::warning( '[WP-CLI] Could not create mysqldump symlink in ' . $temp_bin_dir );
			rmdir( $temp_bin_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			return '';
		}

		\BackupEase\Logger::info( '[WP-CLI] Created ' . $symlink . ' -> ' . $dump_binary );
		return $temp_bin_dir;
	}

	/**
	 * Remove the temporary bin directory created by create_mysqldump_symlink().
	 *
	 * @param string $temp_bin_dir Path returned by create_mysqldump_symlink(), or empty string.
	 */
	private static function cleanup_temp_bin_dir( string $temp_bin_dir ): void {
		if ( empty( $temp_bin_dir ) ) {
			return;
		}

		$symlink = $temp_bin_dir . '/mysqldump';
		if ( file_exists( $symlink ) || is_link( $symlink ) ) {
			unlink( $symlink ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		if ( is_dir( $temp_bin_dir ) ) {
			rmdir( $temp_bin_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * Update WP-CLI dump progress with an honest, indeterminate label.
	 *
	 * Used early in the dump (before any table marker is written) or as a fallback on
	 * hosts where the output file is buffered. The granular "Exporting table: X (i/N)"
	 * updates are handled by update_wpcli_table_progress() once markers are available.
	 *
	 * @param int $current_size   Current dump file size in bytes (0 if unknown).
	 * @param int $estimated_size Estimated final size in bytes (0 if unknown).
	 *
	 * @return void
	 */
	private function update_wpcli_progress( int $current_size, int $estimated_size ): void {
		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();
		if ( ! is_array( $state ) ) {
			return;
		}

		if ( $estimated_size > 0 && $current_size > 0 ) {
			$db_progress = 5 + ( min( 100, ( $current_size / $estimated_size ) * 100 ) * 0.30 );
			if ( ! empty( $state['progress'] ) && $db_progress > (float) $state['progress'] + 20 ) {
				$db_progress = (float) $state['progress'] + 20;
			}
			$state['progress'] = round( $db_progress, 2 );
		}

		$state['phase'] = Msg::t( static fn() => __( 'Exporting database…', 'backupease' ) );

		$engine->save_state( $state );
	}

	/**
	 * Update backup state with the table currently being exported (WP-CLI path).
	 *
	 * Maps the detected table name to its position in the precomputed, alphabetically
	 * sorted included list to derive an accurate "i/N" count and a 5-35% progress value.
	 *
	 * @param string $table Table currently being exported.
	 *
	 * @return void
	 */
	private function update_wpcli_table_progress( string $table ): void {
		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();
		if ( ! is_array( $state ) ) {
			return;
		}

		$total = count( $this->included_tables );
		if ( $total < 1 ) {
			$total = max( 1, (int) ( $state['db_tables_total'] ?? 1 ) );
		}

		$index = array_search( $table, $this->included_tables, true );
		$done  = ( false !== $index ) ? ( (int) $index + 1 ) : (int) ( $state['db_tables_done'] ?? 0 );

		$done = max( $done, (int) ( $state['db_tables_done'] ?? 0 ) );

		$state['db_tables_done'] = $done;
		$state['progress']       = round( min( 35, 5 + ( ( $done / $total ) * 30 ) ), 2 );
		$state['phase']          = Msg::t(
			/* translators: 1: table name, 2: current table number, 3: total tables */
			static fn() => __( 'Exporting table: %1$s (%2$d/%3$d)', 'backupease' ),
			$table,
			$done,
			$total
		);

		$engine->save_state( $state );
	}

	/**
	 * Detect the table currently being written by tail-parsing the dump file's
	 * mysqldump comment markers (e.g. "-- Table structure for table `wp_posts`").
	 *
	 * @return string The most recent table name, or '' if none found yet.
	 */
	private function detect_current_table(): string {
		if ( ! file_exists( $this->output_file ) ) {
			return '';
		}

		clearstatcache( true, $this->output_file );
		$size = (int) filesize( $this->output_file );
		if ( $size <= 0 ) {
			return '';
		}

		$read   = 32768;
		$offset = max( 0, $size - $read );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $this->output_file, 'rb' );
		if ( false === $handle ) {
			return '';
		}
		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$tail = (string) fread( $handle, $read );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( preg_match_all( '/-- (?:Table structure for table|Dumping data for table) `([^`]+)`/', $tail, $matches ) ) {
			return (string) end( $matches[1] );
		}

		return '';
	}

	/**
	 * Resolve the user's configured table exclusions for this run.
	 *
	 * Prefers per-run exclusions persisted to state by BackupEngine::start_backup();
	 * falls back to the global Manual-Backup setting for legacy code paths.
	 *
	 * @return array List of excluded table names (may include non-existent tables).
	 */
	private function get_excluded_tables(): array {
		$run_state = BackupEngine::get_instance()->get_state();
		if ( is_array( $run_state ) && array_key_exists( 'excluded_tables', $run_state ) ) {
			return is_array( $run_state['excluded_tables'] ) ? $run_state['excluded_tables'] : [];
		}

		$settings = \BackupEase\Plugin::get_settings();
		if ( ! empty( $settings['excluded_tables'] ) && is_array( $settings['excluded_tables'] ) ) {
			return $settings['excluded_tables'];
		}

		return [];
	}

	/**
	 * Build the included/excluded table lists for this run from a single SHOW TABLES
	 * query (in-process - no extra WP-CLI bootstrap). The included list is sorted
	 * alphabetically to match mysqldump's output order for accurate i/N mapping.
	 *
	 * @return void
	 */
	private function compute_table_lists(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$all = $wpdb->get_col( 'SHOW FULL TABLES' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- null runs no query, it reads the second column of the SHOW FULL TABLES result above.
		$types       = $wpdb->get_col( null, 1 );
		$known_views = $this->views;
		$this->views = [];
		foreach ( $all as $index => $name ) {
			if ( 'VIEW' === ( $types[ $index ] ?? '' ) ) {
				$this->views[] = $name;
				if ( ! in_array( $name, $known_views, true ) ) {
					/* translators: %s: database view name */
					\BackupEase\Logger::info( sprintf( __( 'View %s is not backed up.', 'backupease' ), $name ) );
				}
			}
		}
		$all = array_values( array_diff( $all, $this->views ) );
		sort( $all );

		$this->working_tables = array_values( array_filter( $all, [ SqlImporter::class, 'is_working_table' ] ) );
		$all                  = array_values( array_diff( $all, $this->working_tables ) );

		$this->other_site_tables = self::other_site_tables( $all );
		if ( ! empty( $this->other_site_tables ) ) {
			\BackupEase\Logger::info(
				sprintf(
					/* translators: 1: number of tables, 2: table prefixes of the other WordPress sites, 3: table names. */
					__( 'Skipped %1$d tables of another WordPress site in this database (prefix %2$s): %3$s', 'backupease' ),
					count( $this->other_site_tables ),
					implode( ', ', self::other_site_prefixes( $all ) ),
					implode( ', ', array_slice( $this->other_site_tables, 0, 20 ) ) . ( count( $this->other_site_tables ) > 20 ? ', ...' : '' )
				)
			);
		}
		$all = array_values( array_diff( $all, $this->other_site_tables ) );

		$excluded = $this->get_excluded_tables();
		if ( ! empty( $excluded ) ) {
			$this->excluded_applied = array_values( array_intersect( $all, $excluded ) );
			$this->included_tables  = array_values( array_diff( $all, $excluded ) );
		} else {
			$this->excluded_applied = [];
			$this->included_tables  = $all;
		}
	}

	/**
	 * Tables that belong to another WordPress site sharing this database.
	 *
	 * A prefix counts as another site when it has its own core tables (options, posts, users
	 * and postmeta) and does not start with this site's table prefix, so a multisite network's
	 * own sites are never touched. Tables that are not part of a full WordPress set stay in the
	 * backup, as before. The filter `backupease_skip_other_site_tables` (default true) lets a
	 * site opt back in to backing up the whole database.
	 *
	 * @param string[] $tables Table names of the database, working tables already removed.
	 *
	 * @return string[] The other site's table names.
	 */
	public static function other_site_tables( array $tables ): array {
		global $wpdb;

		$prefixes = self::other_site_prefixes( $tables );
		if ( empty( $prefixes ) ) {
			return [];
		}

		$own_prefix = strtolower( (string) $wpdb->base_prefix );

		$own_tables = array_map( 'strtolower', array_merge( array_values( $wpdb->tables( 'all' ) ), [ $wpdb->users, $wpdb->usermeta ] ) );

		$other = [];
		foreach ( $tables as $table ) {
			$lower = strtolower( $table );
			if ( 0 === strpos( $lower, $own_prefix ) || in_array( $lower, $own_tables, true ) ) {
				continue;
			}
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $lower, $prefix ) ) {
					$other[] = $table;
					break;
				}
			}
		}

		return $other;
	}

	/**
	 * Table prefixes (lower case) of other WordPress sites in this database.
	 *
	 * A prefix counts when it ends in an underscore, is at least two characters long, has its
	 * own options, posts, users and postmeta tables and does not start with this site's prefix.
	 *
	 * @param string[] $tables Table names of the database, working tables already removed.
	 *
	 * @return string[] Prefixes.
	 */
	public static function other_site_prefixes( array $tables ): array {
		global $wpdb;

		$own_prefix = strtolower( (string) $wpdb->base_prefix );
		if ( '' === $own_prefix || ! apply_filters( 'backupease_skip_other_site_tables', true ) ) {
			return [];
		}

		$names    = array_flip( array_map( 'strtolower', $tables ) );
		$prefixes = [];
		foreach ( $names as $table => $unused ) {
			if ( 0 === strpos( $table, $own_prefix ) || 'options' !== substr( $table, -7 ) ) {
				continue;
			}
			$prefix = substr( $table, 0, -7 );
			if ( strlen( $prefix ) < 2 || '_' !== substr( $prefix, -1 ) ) {
				continue;
			}
			if ( isset( $names[ $prefix . 'posts' ], $names[ $prefix . 'users' ], $names[ $prefix . 'postmeta' ] ) ) {
				$prefixes[] = $prefix;
			}
		}

		return $prefixes;
	}

	/**
	 * Number of tables that will be exported this run (post-exclusion).
	 *
	 * @return int
	 */
	public function get_table_count(): int {
		return count( $this->included_tables );
	}

	/**
	 * Tables actually excluded this run (configured exclusions ∩ existing tables).
	 *
	 * @return array
	 */
	public function get_excluded_applied(): array {
		return $this->excluded_applied;
	}

	/**
	 * Initialize PHP-based dump
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function initialize_php_dump() {
		$this->compute_table_lists();
		$this->tables = $this->included_tables;

		if ( empty( $this->tables ) ) {
			return new WP_Error(
				'no_tables',
				__( 'No database tables found', 'backupease' )
			);
		}

		$this->table_sizes     = [];
		$this->total_db_size   = 0;
		$this->bytes_processed = 0;

		$this->current_table  = '';
		$this->current_offset = 0;
		$this->order_table    = '';

		$header = $this->generate_sql_header();
		$result = $this->file_handler->write_file( $this->output_file, $header, false );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Process ALL tables in a single long-running call.
	 *
	 * Designed for the long-running AJAX endpoint where there is no per-request
	 * time limit. Updates the backup state file every few seconds for progress
	 * polling and checks the cancellation flag between tables.
	 *
	 * @param BackupEngine $engine Backup engine instance for state persistence.
	 * @param array        $state  Current backup state (passed by reference).
	 *
	 * @return true|WP_Error True on success, WP_Error on failure or cancellation.
	 */
	public function process_all( BackupEngine $engine, array &$state ) {
		global $wpdb;

		wp_suspend_cache_addition( true );

		if ( empty( $this->current_table ) ) {
			$this->current_table  = $this->tables[0];
			$this->current_offset = 0;
		}

		$last_state_update = microtime( true );
		$total_tables      = count( $this->tables );
		$large_batch_size  = 5000;

		$state['db_tables_total']    = $total_tables;
		$state['db_tables_excluded'] = $this->excluded_applied;
		$state['db_tables_done']     = 0;
		$engine->save_state( $state );

		while ( true ) {
			$fresh_state = $engine->get_state();
			if ( $fresh_state && ( $fresh_state['cancelled'] ?? false ) ) {
				return new WP_Error(
					'db_dump_cancelled',
					__( 'Database dump cancelled by user.', 'backupease' )
				);
			}

			$table_index = array_search( $this->current_table, $this->tables, true );

			if ( false === $table_index ) {
				$this->write_sql_footer();
				return true;
			}

			$result = $this->dump_table_chunk_with_batch( $this->current_table, $large_batch_size );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( $result['table_complete'] ) {
				$table_index++;
				if ( $table_index < $total_tables ) {
					$this->current_table  = $this->tables[ $table_index ];
					$this->current_offset = 0;
				} else {
					$this->write_sql_footer();
					return true;
				}
			}

			$now = microtime( true );
			if ( $now - $last_state_update >= 3 ) {
				$current_index           = array_search( $this->current_table, $this->tables, true );
				$progress                = false !== $current_index ? ( $current_index / $total_tables ) * 100 : 0;
				$done                    = ( false !== $current_index ? (int) $current_index : 0 ) + 1;
				$state['progress']       = 5 + (int) ( $progress * 0.3 );
				$state['db_tables_done'] = $done;
				$state['phase']          = Msg::t(
					/* translators: 1: table name, 2: current table number, 3: total tables */
					static fn() => __( 'Exporting table: %1$s (%2$d/%3$d)', 'backupease' ),
					$this->current_table,
					$done,
					$total_tables
				);
				$engine->save_state( $state );
				$last_state_update = $now;
			}
		}
	}

	/**
	 * Dump a chunk of a table with a custom batch size
	 *
	 * @param string $table      Table name
	 * @param int    $batch_size Number of rows per query
	 *
	 * @return array|WP_Error Status array or error
	 */
	private function dump_table_chunk_with_batch( string $table, int $batch_size ) {
		global $wpdb;

		if ( 0 === $this->current_offset ) {
			$result = $this->dump_table_structure( $table );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$rows = $this->read_rows( $table, $batch_size );

		if ( '' !== $wpdb->last_error ) {
			return $this->rows_failed( $table );
		}

		if ( empty( $rows ) ) {
			return [ 'table_complete' => true ];
		}

		$sql = $this->generate_insert_statements( $table, $rows );

		$result = $this->file_handler->write_file( $this->output_file, $sql, true );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->throttle->wait( strlen( $sql ) );

		$this->current_offset += $batch_size;
		$this->remember_last_key( $rows );

		unset( $rows );
		unset( $sql );

		return [ 'table_complete' => false ];
	}

	/**
	 * Process a chunk of database dump (for PHP fallback)
	 *
	 * @return array|WP_Error Progress status or error
	 */
	public function process_chunk() {
		global $wpdb;

		if ( empty( $this->tables ) ) {
			return [
				'complete' => true,
				'progress' => 100,
				'message'  => Msg::t( static fn() => __( 'Database dump complete', 'backupease' ) ),
			];
		}

		wp_suspend_cache_addition( true );

		if ( empty( $this->current_table ) ) {
			$this->current_table  = $this->tables[0];
			$this->current_offset = 0;
		}

		$start_time = microtime( true );
		$max_time   = $this->config['max_execution_time'];

		while ( microtime( true ) - $start_time < $max_time ) {
			$table_index = array_search( $this->current_table, $this->tables, true );

			if ( false === $table_index ) {
				$this->write_sql_footer();
				return [
					'complete' => true,
					'progress' => 100,
					'message'  => Msg::t( static fn() => __( 'Database dump complete', 'backupease' ) ),
				];
			}

			$result = $this->dump_table_chunk( $this->current_table );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( $result['table_complete'] ) {
				$table_index++;
				if ( $table_index < count( $this->tables ) ) {
					$this->current_table  = $this->tables[ $table_index ];
					$this->current_offset = 0;
				} else {
					$this->write_sql_footer();
					return [
						'complete' => true,
						'progress' => 100,
						'message'  => Msg::t( static fn() => __( 'Database dump complete', 'backupease' ) ),
					];
				}
			}
		}

		$table_index = array_search( $this->current_table, $this->tables, true );
		$progress = false !== $table_index ? ( $table_index / count( $this->tables ) ) * 100 : 0;

		return [
			'complete'      => false,
			'progress'      => round( $progress, 2 ),
			'current_table' => $this->current_table,
			'tables_total'  => count( $this->tables ),
			'tables_done'   => $table_index,
			'message'       => Msg::t(
				/* translators: 1: table name, 2: current table number, 3: total tables */
				static fn() => __( 'Exporting table: %1$s (%2$d/%3$d)', 'backupease' ),
				$this->current_table,
				$table_index + 1,
				count( $this->tables )
			),
		];
	}

	/**
	 * Dump a chunk of a table
	 *
	 * @param string $table Table name
	 *
	 * @return array|WP_Error Status array or error
	 */
	private function dump_table_chunk( string $table ) {
		global $wpdb;

		if ( 0 === $this->current_offset ) {
			$result = $this->dump_table_structure( $table );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$batch_size = $this->config['db_batch_size'];

		$rows = $this->read_rows( $table, $batch_size );

		if ( '' !== $wpdb->last_error ) {
			return $this->rows_failed( $table );
		}

		if ( empty( $rows ) ) {
			return [ 'table_complete' => true ];
		}

		$sql = $this->generate_insert_statements( $table, $rows );

		$result = $this->file_handler->write_file( $this->output_file, $sql, true );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->throttle->wait( strlen( $sql ) );

		$this->current_offset += $batch_size;
		$this->remember_last_key( $rows );

		unset( $rows );
		unset( $sql );

		return [ 'table_complete' => false ];
	}

	/**
	 * Read the next slice of a table's rows.
	 *
	 * Rows are read in primary key order. With a single integer key the slice starts after
	 * the last key read, so a row added or deleted while the dump runs cannot shift the
	 * slices and make a row go missing or be written twice. With any other primary key the
	 * slice still counts rows from the top: the order is fixed, but a row added or deleted
	 * before the place reached can still shift the rest. A table without a primary key is
	 * read as before. Rows are read with the session time zone set to UTC, as the file header
	 * says, and the earlier time zone is put back afterwards.
	 *
	 * @param string $table      Table name.
	 * @param int    $batch_size Number of rows to read.
	 *
	 * @return array Rows, empty when none are left or the query failed (see $wpdb->last_error).
	 */
	private function read_rows( string $table, int $batch_size ): array {
		global $wpdb;

		if ( $this->order_table !== $table || 0 === $this->current_offset ) {
			$this->load_table_order( $table );
		}

		if ( $this->columns_table !== $table ) {
			$this->load_select_columns( $table );
		}

		$select = empty( $this->select_columns ) ? '*' : implode( ', ', array_map( [ $this, 'quote_column' ], $this->select_columns ) );
		$from   = 'SELECT ' . $select . ' FROM `' . esc_sql( $table ) . '`';
		$order  = '';

		if ( ! empty( $this->order_columns ) ) {
			$order = ' ORDER BY ' . implode( ', ', array_map( [ $this, 'quote_column' ], $this->order_columns ) );
		}

		$limit = ' LIMIT %d OFFSET %d';
		$args  = [ $batch_size, $this->current_offset ];

		if ( '' !== $this->seek_column ) {
			$limit = ' LIMIT %d';
			$args  = [ $batch_size ];

			if ( null !== $this->last_key ) {
				$from .= ' WHERE ' . $this->quote_column( $this->seek_column ) . ' > ' . $this->last_key;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$time_zone = (string) $wpdb->get_var( 'SELECT @@SESSION.time_zone' );
		$switch    = '' !== $time_zone && '+00:00' !== $time_zone;

		if ( $switch ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( "SET time_zone = '+00:00'" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names are quoted, the key is digits only, the numbers go through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $from . $order . $limit, $args ), ARRAY_A );

		if ( $switch ) {
			$last_error = $wpdb->last_error;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $time_zone ) );
			$wpdb->last_error = $last_error;
		}

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Work out the row order for a table from its primary key.
	 *
	 * @param string $table Table name.
	 *
	 * @return void
	 */
	private function load_table_order( string $table ): void {
		global $wpdb;

		$this->order_table   = $table;
		$this->order_columns = [];
		$this->seek_column   = '';
		$this->last_key      = null;

		if ( 0 !== $this->current_offset ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Table name sanitized via esc_sql()
		$keys = $wpdb->get_results( 'SHOW KEYS FROM `' . esc_sql( $table ) . "` WHERE Key_name = 'PRIMARY'", ARRAY_A );

		if ( empty( $keys ) ) {
			return;
		}

		$columns = [];
		foreach ( $keys as $key ) {
			$columns[ (int) $key['Seq_in_index'] ] = (string) $key['Column_name'];
		}
		ksort( $columns );

		$this->order_columns = array_values( $columns );

		if ( 1 !== count( $this->order_columns ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$type = $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name sanitized via esc_sql()
			$wpdb->prepare( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '` WHERE Field = %s', $this->order_columns[0] ),
			1
		);

		if ( 1 === preg_match( '/^(tiny|small|medium|big)?int/i', (string) $type ) ) {
			$this->seek_column = $this->order_columns[0];
		}
	}

	/**
	 * Work out which columns to read from a table: every column except generated ones.
	 * A generated column is computed by MySQL, which refuses a value for it on restore,
	 * so it is left out of the INSERTs and rebuilt from the table structure instead.
	 *
	 * @param string $table Table name.
	 *
	 * @return void
	 */
	private function load_select_columns( string $table ): void {
		global $wpdb;

		$this->columns_table  = $table;
		$this->select_columns = [];
		$this->binary_columns = [];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Table name sanitized via esc_sql()
		$columns = $wpdb->get_results( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`', ARRAY_A );

		if ( empty( $columns ) ) {
			return;
		}

		$keep      = [];
		$generated = [];
		foreach ( $columns as $column ) {
			if ( 1 === preg_match( '/^(bit|binary|varbinary|tinyblob|blob|mediumblob|longblob)\b/i', (string) ( $column['Type'] ?? '' ), $type ) ) {
				$this->binary_columns[ (string) $column['Field'] ] = 'bit' === strtolower( $type[1] ) ? 'bit' : 'binary';
			}

			if ( 1 === preg_match( '/(^|\s)(VIRTUAL|STORED|PERSISTENT) GENERATED/i', (string) ( $column['Extra'] ?? '' ) ) ) {
				$generated[] = (string) $column['Field'];
			} else {
				$keep[] = (string) $column['Field'];
			}
		}

		if ( empty( $generated ) || empty( $keep ) ) {
			return;
		}

		$this->select_columns = $keep;

		if ( in_array( $this->seek_column, $generated, true ) ) {
			$this->seek_column = '';
			$this->last_key    = null;
		}

		if ( 0 !== $this->current_offset ) {
			return;
		}

		\BackupEase\Logger::info( sprintf( 'Database dump: generated column(s) %s in %s are not written; MySQL rebuilds them on restore.', implode( ', ', $generated ), $table ) );
	}

	/**
	 * Keep the key of the last row written, for the next slice to start after.
	 *
	 * @param array $rows Rows just written.
	 *
	 * @return void
	 */
	private function remember_last_key( array $rows ): void {
		if ( '' === $this->seek_column ) {
			return;
		}

		$last = end( $rows );
		$key  = (string) ( $last[ $this->seek_column ] ?? '' );

		if ( 1 === preg_match( '/^-?\d+$/', $key ) ) {
			$this->last_key = $key;
		} else {
			$this->seek_column = '';
		}
	}

	/**
	 * Quote a column name for use in a query handed to $wpdb->prepare().
	 *
	 * @param string $column Column name.
	 *
	 * @return string
	 */
	private function quote_column( string $column ): string {
		return '`' . str_replace( [ '`', '%' ], [ '``', '%%' ], $column ) . '`';
	}

	/**
	 * The error for a row query that failed.
	 *
	 * @param string $table Table name.
	 *
	 * @return WP_Error
	 */
	private function rows_failed( string $table ): WP_Error {
		global $wpdb;

		\BackupEase\Logger::error( sprintf( 'Database dump: reading rows of %s failed: %s', $table, $wpdb->last_error ) );

		return new WP_Error(
			'read_rows_failed',
			sprintf(
				/* translators: %s: table name */
				__( 'Failed to read the rows of: %s', 'backupease' ),
				$table
			)
		);
	}

	/**
	 * Dump table structure (CREATE TABLE statement)
	 *
	 * @param string $table Table name
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function dump_table_structure( string $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name sanitized via esc_sql()
		$create_table = $wpdb->get_row( 'SHOW CREATE TABLE `' . esc_sql( $table ) . '`', ARRAY_N );

		if ( empty( $create_table ) ) {
			return new WP_Error(
				'create_table_failed',
				sprintf(
					/* translators: %s: table name */
					__( 'Failed to get CREATE TABLE for: %s', 'backupease' ),
					$table
				)
			);
		}

		$sql = "\n\n--\n";
		$sql .= "-- Table structure for table `{$table}`\n";
		$sql .= "--\n\n";
		$sql .= "DROP TABLE IF EXISTS `{$table}`;\n";
		$sql .= $create_table[1] . ";\n\n";
		$sql .= "--\n";
		$sql .= "-- Dumping data for table `{$table}`\n";
		$sql .= "--\n\n";

		return $this->file_handler->write_file( $this->output_file, $sql, true );
	}

	/**
	 * Generate INSERT statements for rows
	 *
	 * @param string $table Table name
	 * @param array  $rows  Rows data
	 *
	 * @return string SQL INSERT statements
	 */
	private function generate_insert_statements( string $table, array $rows ): string {
		global $wpdb;

		if ( empty( $rows ) ) {
			return '';
		}

		$sql = '';

		$columns = array_keys( $rows[0] );
		$columns_sql = '`' . implode( '`, `', $columns ) . '`';

		$values_array = [];
		$insert_sql   = "INSERT INTO `{$table}` ({$columns_sql}) VALUES\n";
		$bytes        = 0;

		$binary_columns = $this->columns_table === $table ? $this->binary_columns : [];
		$bit_as_number = extension_loaded( 'mysqlnd' );
		$binary_as_text = in_array( self::resolve_dump_charset(), [ '', 'utf8', 'utf8mb3', 'utf8mb4', 'latin1', 'ascii', 'binary' ], true );

		foreach ( $rows as $row ) {
			$values = [];
			foreach ( $row as $column => $value ) {
				if ( null === $value ) {
					$values[] = 'NULL';
				} elseif ( isset( $binary_columns[ $column ] ) && '' !== $value ) {
					if ( 'bit' === $binary_columns[ $column ] ) {
						$values[] = $bit_as_number && ctype_digit( $value ) ? $value : '0x' . bin2hex( $value );
					} elseif ( $binary_as_text ) {
						$values[] = "_binary'" . strtr( $value, self::BINARY_ESCAPES ) . "'";
					} else {
						$values[] = '0x' . bin2hex( $value );
					}
				} else {
					$values[] = "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $value ) ) . "'";
				}
			}
			$row_sql   = '(' . implode( ', ', $values ) . ')';
			$row_bytes = strlen( $row_sql ) + 2;

			if ( ! empty( $values_array ) && $bytes + $row_bytes > self::MAX_INSERT_BYTES ) {
				$sql         .= $insert_sql . implode( ",\n", $values_array ) . ";\n";
				$values_array = [];
				$bytes        = 0;
			}

			$values_array[] = $row_sql;
			$bytes         += $row_bytes;
		}

		if ( ! empty( $values_array ) ) {
			$sql .= $insert_sql . implode( ",\n", $values_array ) . ";\n";
		}

		if ( '_options' !== substr( $table, -8 ) && '_postmeta' !== substr( $table, -9 ) ) {
			return $sql;
		}

		return self::scrub_secrets( $sql );
	}

	/**
	 * Generate SQL file header
	 *
	 * @return string SQL header
	 */
	private function generate_sql_header(): string {
		global $wpdb;

		$header = "-- BackupEase Database Dump\n";
		$header .= "-- https://precisionwp.net/product/backupease/\n";
		$header .= "--\n";
		$header .= "-- Host: " . DB_HOST . "\n";
		$header .= "-- Database: " . DB_NAME . "\n";
		$header .= "-- Generation Time: " . wp_date( 'Y-m-d H:i:s' ) . "\n";
		$header .= "-- PHP Version: " . PHP_VERSION . "\n";
		$header .= "-- WordPress Version: " . get_bloginfo( 'version' ) . "\n";
		$header .= "-- MySQL Version: " . $wpdb->db_version() . "\n";
		$header .= "--\n\n";
		$header .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
		$header .= "SET time_zone = \"+00:00\";\n\n";
		$header .= "/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n";
		$header .= "/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n";
		$header .= "/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n";
		$charset = self::resolve_dump_charset();

		if ( '' === $charset ) {
			$charset = 'utf8mb4';
		}

		$header .= '/*!40101 SET NAMES ' . $charset . " */;\n";
		$header .= "/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;\n";
		$header .= "/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n\n";

		return $header;
	}

	/**
	 * Write SQL file footer
	 *
	 * Also lifts the cache suspension that process_all() and process_chunk() put
	 * in place for the row loops. This is the one point every completed dump
	 * passes through, and the rest of the run - archiving, upload, writing the
	 * history record - should get a working object cache back.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function write_sql_footer() {
		wp_suspend_cache_addition( false );

		$footer  = "\n/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n";
		$footer .= "/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;\n";
		$footer .= "/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n";
		$footer .= "/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n";
		$footer .= "/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\n";

		return $this->file_handler->write_file( $this->output_file, $footer, true );
	}

	/**
	 * Get current dump state (for resuming)
	 *
	 * @return array State array
	 */
	public function get_state(): array {
		return [
			'current_table'  => $this->current_table,
			'current_offset' => $this->current_offset,
			'tables'         => $this->tables,
			'output_file'    => $this->output_file,
			'order_table'    => $this->order_table,
			'order_columns'  => $this->order_columns,
			'seek_column'    => $this->seek_column,
			'last_key'       => $this->last_key,
		];
	}

	/**
	 * Restore dump state (for resuming)
	 *
	 * @param array $state State array
	 *
	 * @return void
	 */
	public function restore_state( array $state ): void {
		$this->current_table  = $state['current_table'] ?? '';
		$this->current_offset = $state['current_offset'] ?? 0;
		$this->tables         = $state['tables'] ?? [];
		$this->output_file    = $state['output_file'] ?? '';
		$this->order_table    = '';
		$this->order_columns  = [];
		$this->seek_column    = '';
		$this->last_key       = null;

		$order_table   = $state['order_table'] ?? '';
		$order_columns = $state['order_columns'] ?? [];
		$seek_column   = $state['seek_column'] ?? '';
		$last_key      = $state['last_key'] ?? null;

		if ( ! is_string( $order_table ) || ! is_string( $seek_column ) || ! is_array( $order_columns ) || array_filter( $order_columns, 'is_string' ) !== $order_columns ) {
			return;
		}

		if ( '' !== $seek_column && ( ! is_string( $last_key ) || 1 !== preg_match( '/^-?\d+$/', $last_key ) ) ) {
			return;
		}

		$this->order_table   = $order_table;
		$this->order_columns = array_values( $order_columns );
		$this->seek_column   = $seek_column;
		$this->last_key      = '' !== $seek_column ? $last_key : null;
	}

	/**
	 * Estimate total database size
	 *
	 * @return int|WP_Error Size in bytes or error
	 */
	public function estimate_dump_size() {
		return $this->file_handler->get_database_size();
	}

}