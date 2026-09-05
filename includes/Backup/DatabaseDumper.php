<?php
namespace BackupEase\Backup;

use WP_Error;
use BackupEase\FileHandler;
use BackupEase\BackupEngine;

defined( 'ABSPATH' ) || exit;

/**
 * DatabaseDumper Class
 * Handles MySQL database export with WP-CLI and PHP fallback methods
 */
class DatabaseDumper {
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
	 * Included tables (post-exclusion) for the current run, sorted alphabetically
	 * to match mysqldump's output order for accurate per-table progress mapping.
	 *
	 * @var array
	 */
	private array $included_tables = [];

	/**
	 * Tables actually excluded this run (configured exclusions ∩ existing tables).
	 * Surfaced in the live log so users can verify their exclusions took effect.
	 *
	 * @var array
	 */
	private array $excluded_applied = [];

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->file_handler = FileHandler::get_instance();
		$this->config       = BackupEngine::get_instance()->get_aggressiveness_config();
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
				// WP-CLI dump completed successfully (atomic, no chunking needed).
				return $result;
			}

			// WP-CLI dump failed - log the reason and fall back to PHP.
			\BackupEase\Logger::warning(
				'WP-CLI database dump failed, switching to PHP fallback: ' . $result->get_error_message()
			);
		}

		// Use PHP chunked fallback.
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

		// WP-CLI's `wp db export` calls PHP's exec() function internally
		// (see DB_Command.php). If exec() is disabled via disable_functions,
		// the WP-CLI subprocess will crash with a fatal error.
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

		// Fall back to discovery rather than a bare 'wp'. The webserver's shell often
		// has a stripped PATH, so an unqualified 'wp' fails with a confusing
		// "command not found" instead of cleanly dropping to the PHP dump.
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

		// Build the included/excluded table lists in-process (one SHOW TABLES, no extra
		// WP-CLI bootstrap) and persist a manifest to state so the live log can show
		// "Exporting database: N tables" up front and name the excluded tables. The
		// $excluded_tables list (configured exclusions) drives the --exclude_tables flag.
		$this->compute_table_lists();
		$excluded_tables = $this->get_excluded_tables();

		$manifest_engine = BackupEngine::get_instance();
		$manifest_state  = $manifest_engine->get_state();
		if ( is_array( $manifest_state ) ) {
			$manifest_state['db_tables_total']    = count( $this->included_tables );
			$manifest_state['db_tables_excluded'] = $this->excluded_applied;
			$manifest_state['db_tables_done']     = 0;
			$manifest_engine->save_state( $manifest_state );
		}

		// Resolve the PHP CLI binary. On CGI/FastCGI servers the default PHP binary
		// uses the wrong SAPI, so WP-CLI (and its internal `wp db export`) must be
		// invoked via an explicit CLI PHP binary.
		$php_cli = ! empty( $settings['php_cli_path'] ) ? $settings['php_cli_path'] : '';
		if ( empty( $php_cli ) ) {
			$php_cli = \BackupEase\Plugin::resolve_php_cli_binary();
		}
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

		// Detect the best available dump binary. MariaDB deprecates the `mysqldump`
		// symlink in favour of `mariadb-dump`. For standard `mysqldump` binaries we
		// pass `--mysqldump=<path>` to WP-CLI directly. For `mariadb-dump` we cannot
		// use that flag because WP-CLI forwards it verbatim to the binary, which does
		// not recognise it and exits with an error. Instead we create a temporary
		// `mysqldump` symlink and prepend its directory to PATH so WP-CLI resolves
		// the correct binary transparently.
		$dump_binary  = self::resolve_dump_binary();
		$temp_bin_dir = '';

		// Build WP-CLI command - prefix with PHP CLI binary to avoid CGI/FastCGI SAPI rejection
		$command = sprintf(
			'%s %s db export %s --allow-root --path=%s',
			escapeshellarg( $php_cli ),
			escapeshellarg( $wpcli_path ),
			escapeshellarg( $this->output_file ),
			escapeshellarg( ABSPATH )
		);

		if ( ! empty( $dump_binary ) ) {
			if ( 'mysqldump' === basename( $dump_binary ) ) {
				// Standard binary: WP-CLI accepts --mysqldump= without forwarding it to the binary.
				$command .= ' --mysqldump=' . escapeshellarg( $dump_binary );
			} else {
				// mariadb-dump (or other non-mysqldump binary): WP-CLI forwards --mysqldump to the
				// binary, which rejects it as an unknown variable (exit code 7). Create a temp
				// 'mysqldump' symlink and prepend its directory to PATH instead.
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

		// Check current backup state for cancellation
		$engine = BackupEngine::get_instance();
		$state = $engine->get_state();
		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Backup state before execution: cancelled=%s',
				isset( $state['cancelled'] ) ? ( $state['cancelled'] ? 'YES' : 'NO' ) : 'not set'
			)
		);

		// Use proc_open for asynchronous execution with progress monitoring
		if ( $can_proc_open ) {
			\BackupEase\Logger::info( '[WP-CLI] Using proc_open (async mode with progress tracking)' );
			$result = $this->dump_with_wpcli_async( $command );
			self::cleanup_temp_bin_dir( $temp_bin_dir );
			return $result;
		}

		// Fallback to synchronous shell_exec (no progress tracking)
		if ( $can_shell_exec ) {
			\BackupEase\Logger::info( '[WP-CLI] Using shell_exec (sync mode, no progress tracking)' );
			$result = $this->dump_with_wpcli_sync( $command );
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
	 * Execute WP-CLI dump synchronously (no progress tracking)
	 *
	 * @param string $command WP-CLI command to execute
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function dump_with_wpcli_sync( string $command ) {
		\BackupEase\Logger::info( '[WP-CLI] Executing synchronous WP-CLI dump with shell_exec' );

		// Run from the WordPress root: WP-CLI eval()s wp-config.php, so a relative
		// `require` in it (e.g. Cloudways' `require 'wp-salt.php';`) resolves against
		// the working directory, which in a web request is the running script's
		// directory rather than the docroot. See BackupEngine::start_wpcli_backup().
		$command = 'cd ' . escapeshellarg( untrailingslashit( ABSPATH ) ) . ' && ' . $command;

		$output = (string) shell_exec( $command . ' 2>&1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

		\BackupEase\Logger::info( '[WP-CLI] shell_exec completed' );

		if ( ! empty( $output ) ) {
			\BackupEase\Logger::info( '[WP-CLI] Command output: ' . trim( $output ) );
		}

		// Check if file was created and is non-empty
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

		// Run from the WordPress root - see dump_with_wpcli_sync() for why.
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

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[0] );

		// Set streams to non-blocking for progress monitoring
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		// Get estimated database size for progress calculation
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

		// Monitor dump progress
		$output = '';
		$error_output = '';
		$last_update = 0;
		$loop_count = 0;

		while ( true ) {
			$loop_count++;

			// Check if backup has been cancelled
			$engine = BackupEngine::get_instance();
			$state = $engine->get_state();
			$is_cancelled = $state && ( $state['cancelled'] ?? false );

			// Log cancellation check every 50 loops (to avoid log spam)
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

				// Terminate the WP-CLI process
				proc_terminate( $proc, 15 ); // SIGTERM
				usleep( 500000 ); // Wait 500ms for graceful termination
				if ( proc_get_status( $proc )['running'] ) {
					\BackupEase\Logger::info( '[WP-CLI] Process still running after SIGTERM, sending SIGKILL' );
					proc_terminate( $proc, 9 ); // SIGKILL if still running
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

			// Update progress roughly once per second. Prefer per-table progress parsed
			// from the dump file's own mysqldump markers; fall back to an honest
			// indeterminate label (with a byte-based estimate when available) otherwise.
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

			// Read output
			$output .= (string) stream_get_contents( $pipes[1] );
			$error_output .= (string) stream_get_contents( $pipes[2] );

			// Check if process has finished
			if ( ! $status['running'] ) {
				\BackupEase\Logger::info(
					sprintf(
						'[WP-CLI] Process finished after %d loop iterations, exit code: %s',
						$loop_count,
						isset( $status['exitcode'] ) ? $status['exitcode'] : 'unknown'
					)
				);
				break;
			}

			// Small sleep to prevent CPU spinning
			usleep( 100000 ); // 0.1 seconds
		}

		// Read any remaining output
		$output .= (string) stream_get_contents( $pipes[1] );
		$error_output .= (string) stream_get_contents( $pipes[2] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[2] );
		$exit_code = proc_close( $proc );

		$full_output = $output . $error_output;

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Process completed with exit code: %d',
				$exit_code
			)
		);

		if ( ! empty( $output ) ) {
			\BackupEase\Logger::info( '[WP-CLI] STDOUT: ' . trim( $output ) );
		}

		if ( ! empty( $error_output ) ) {
			\BackupEase\Logger::info( '[WP-CLI] STDERR: ' . trim( $error_output ) );
		}

		// Check if file was created and is non-empty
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
		return $this->validate_dump_file( $full_output );
	}

	/**
	 * Validate dump file size
	 *
	 * @param string $output Command output for logging
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	private function validate_dump_file( string $output ) {
		$file_size     = filesize( $this->output_file );
		$expected_size = $this->file_handler->get_database_size();

		\BackupEase\Logger::info(
			sprintf(
				'[WP-CLI] Validating dump file size: actual=%s, expected=%s',
				size_format( $file_size ),
				is_wp_error( $expected_size ) ? 'unknown' : size_format( $expected_size )
			)
		);
		
		// If dump file is less than 10% of expected database size, it's likely incomplete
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

		\BackupEase\Logger::info( '[WP-CLI] Dump file validation passed successfully' );
		return true;
	}

	/**
	 * Resolve the best available database dump binary.
	 *
	 * MariaDB deprecates the `mysqldump` symlink and will remove it in a future
	 * release. This method checks for `mariadb-dump` first (the canonical name),
	 * then falls back to `mysqldump`. The result is passed to WP-CLI's
	 * `--mysqldump=<path>` flag so the correct binary is always used.
	 *
	 * @return string Absolute path to the dump binary, or empty string if neither is found.
	 */
	private static function resolve_dump_binary(): string {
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

		// mkdir() rather than wp_mkdir_p(), because it fails when the directory
		// already exists and that is what proves this process created it. The name
		// used to come from time(), so any local user on a shared host could
		// pre-create the path and get their own directory onto the dump's PATH.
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

		// Estimate progress within the database range (5-35%) when a size is known,
		// without letting it jump more than 20% at once.
		if ( $estimated_size > 0 && $current_size > 0 ) {
			$db_progress = 5 + ( min( 100, ( $current_size / $estimated_size ) * 100 ) * 0.30 );
			if ( ! empty( $state['progress'] ) && $db_progress > (float) $state['progress'] + 20 ) {
				$db_progress = (float) $state['progress'] + 20;
			}
			$state['progress'] = round( $db_progress, 2 );
		}

		// Honest indeterminate label - no fake byte counter.
		$state['phase'] = __( 'Exporting database…', 'backupease' );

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

		// Never let the counter regress (the dump footer has no table marker).
		$done = max( $done, (int) ( $state['db_tables_done'] ?? 0 ) );

		$state['db_tables_done'] = $done;
		$state['progress']       = round( min( 35, 5 + ( ( $done / $total ) * 30 ) ), 2 );
		$state['phase']          = sprintf(
			/* translators: 1: table name, 2: current table number, 3: total tables */
			__( 'Exporting table: %1$s (%2$d/%3$d)', 'backupease' ),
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

		$read   = 32768; // Last 32 KB is plenty to contain the latest table marker.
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
		$all = $wpdb->get_col( 'SHOW TABLES' );
		sort( $all );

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
		// Build the included/excluded table lists (single SHOW TABLES, shared with the
		// WP-CLI path). $this->tables drives the chunked dump below.
		$this->compute_table_lists();
		$this->tables = $this->included_tables;

		if ( empty( $this->tables ) ) {
			return new WP_Error(
				'no_tables',
				__( 'No database tables found', 'backupease' )
			);
		}

		// Initialize table tracking (sizes calculated on-the-fly for performance)
		$this->table_sizes     = [];
		$this->total_db_size   = 0;
		$this->bytes_processed = 0;

		// Reset state
		$this->current_table  = '';
		$this->current_offset = 0;

		// Write SQL header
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
		$large_batch_size  = 5000; // Bigger batches since we have no time limit

		// Persist the table manifest so the live log can show the table list and counts.
		$state['db_tables_total']    = $total_tables;
		$state['db_tables_excluded'] = $this->excluded_applied;
		$state['db_tables_done']     = 0;
		$engine->save_state( $state );

		while ( true ) {
			// Check cancellation between tables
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

			// Dump current table chunk using larger batch size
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

			// Update state every 3 seconds for progress polling
			$now = microtime( true );
			if ( $now - $last_state_update >= 3 ) {
				$current_index           = array_search( $this->current_table, $this->tables, true );
				$progress                = false !== $current_index ? ( $current_index / $total_tables ) * 100 : 0;
				$done                    = ( false !== $current_index ? (int) $current_index : 0 ) + 1;
				$state['progress']       = 5 + (int) ( $progress * 0.3 ); // 5-35% range
				$state['db_tables_done'] = $done;
				$state['phase']          = sprintf(
					/* translators: 1: table name, 2: current table number, 3: total tables */
					__( 'Exporting table: %1$s (%2$d/%3$d)', 'backupease' ),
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

		// If offset is 0, write table structure
		if ( 0 === $this->current_offset ) {
			$result = $this->dump_table_structure( $table );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		// Query table rows in chunks
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM `' . esc_sql( $table ) . '` LIMIT %d OFFSET %d',
				$batch_size,
				$this->current_offset
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return [ 'table_complete' => true ];
		}

		// Generate INSERT statements
		$sql = $this->generate_insert_statements( $table, $rows );

		// Append to file
		$result = $this->file_handler->write_file( $this->output_file, $sql, true );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->current_offset += $batch_size;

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

		// Suspend cache to save memory
		wp_suspend_cache_addition( true );

		// If no current table, start with first table
		if ( empty( $this->current_table ) ) {
			$this->current_table  = $this->tables[0];
			$this->current_offset = 0;
		}

		$start_time = microtime( true );
		$max_time   = $this->config['max_execution_time'];

		while ( microtime( true ) - $start_time < $max_time ) {
			// Get current table index
			$table_index = array_search( $this->current_table, $this->tables, true );

			if ( false === $table_index ) {
				// All tables processed
				$this->write_sql_footer();
				return [
					'complete' => true,
					'progress' => 100,
					'message'  => __( 'Database dump complete', 'backupease' ),
				];
			}

			// Dump current table chunk
			$result = $this->dump_table_chunk( $this->current_table );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( $result['table_complete'] ) {
				// Move to next table
				$table_index++;
				if ( $table_index < count( $this->tables ) ) {
					$this->current_table  = $this->tables[ $table_index ];
					$this->current_offset = 0;
				} else {
					// All tables processed
					$this->write_sql_footer();
					return [
						'complete' => true,
						'progress' => 100,
						'message'  => __( 'Database dump complete', 'backupease' ),
					];
				}
			}
		}

		// Calculate progress based on table count (faster than byte-based)
		$table_index = array_search( $this->current_table, $this->tables, true );
		$progress = false !== $table_index ? ( $table_index / count( $this->tables ) ) * 100 : 0;

		return [
			'complete'      => false,
			'progress'      => round( $progress, 2 ),
			'current_table' => $this->current_table,
			'tables_total'  => count( $this->tables ),
			'tables_done'   => $table_index,
			'message'       => sprintf(
				/* translators: 1: table name, 2: current table number, 3: total tables */
				__( 'Exporting table: %1$s (%2$d/%3$d)', 'backupease' ),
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

		// If offset is 0, write table structure
		if ( 0 === $this->current_offset ) {
			$result = $this->dump_table_structure( $table );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		// Get batch size from config
		$batch_size = $this->config['db_batch_size'];

		// Query table rows in chunks
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM `' . esc_sql( $table ) . '` LIMIT %d OFFSET %d',
				$batch_size,
				$this->current_offset
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			// Table complete
			return [ 'table_complete' => true ];
		}

		// Generate INSERT statements
		$sql = $this->generate_insert_statements( $table, $rows );

		// Append to file
		$result = $this->file_handler->write_file( $this->output_file, $sql, true );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Update offset
		$this->current_offset += $batch_size;

		// Free memory
		unset( $rows );
		unset( $sql );

		return [ 'table_complete' => false ];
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

		// Get CREATE TABLE statement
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

		// Get column names from first row
		$columns = array_keys( $rows[0] );
		$columns_sql = '`' . implode( '`, `', $columns ) . '`';

		// Generate extended INSERT (more efficient)
		$values_array = [];

		foreach ( $rows as $row ) {
			$values = [];
			foreach ( $row as $value ) {
				if ( null === $value ) {
					$values[] = 'NULL';
				} else {
					/*
					 * wpdb::_real_escape() runs its result through add_placeholder_escape(),
					 * which replaces every "%" with a 66-character {sha256} token. WordPress
					 * strips that token again only inside wpdb::query(), via the "query" filter
					 * registered in wpdb::placeholder_escape(). A dump written to a file never
					 * passes through wpdb::query(), so the token must be removed here or it is
					 * written verbatim into the .sql - breaking URL encoding (%D7%90 and the
					 * like) and the byte counts of every serialized value.
					 */
					$values[] = "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $value ) ) . "'";
				}
			}
			$values_array[] = '(' . implode( ', ', $values ) . ')';
		}

		$sql .= "INSERT INTO `{$table}` ({$columns_sql}) VALUES\n";
		$sql .= implode( ",\n", $values_array ) . ";\n";

		return $sql;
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
		$header .= "/*!40101 SET NAMES utf8mb4 */;\n\n";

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

		$footer = "\n/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n";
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