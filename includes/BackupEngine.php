<?php
namespace BackupEase;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * BackupEngine Class
 * Handles backup execution, WP-CLI detection, background processing, and AJAX progress polling
 */
final class BackupEngine {
	private static ?BackupEngine $instance = null;
	private string $staging_dir;
	private string $state_file;
	
	/**
	 * Backup process states
	 */
	const STATE_IDLE = 'idle';
	const STATE_INITIALIZING = 'initializing';
	const STATE_DUMPING_DB = 'dumping_database';
	const STATE_ZIPPING = 'zipping_files';
	const STATE_UPLOADING = 'uploading';
	const STATE_COMPLETE = 'complete';
	const STATE_ERROR = 'error';

	/**
	 * Cron hook that advances a self-driven PHP backup when the loopback driver is not running.
	 */
	const DRIVER_HOOK = 'backupease_advance_backup';

	/**
	 * AJAX action the loopback driver calls to advance a self-driven PHP backup.
	 */
	const DRIVER_ACTION = 'backupease_drive_backup';

	/**
	 * Hard ceiling on how many times a self-driven run may hand itself on, so a step that
	 * stops making progress cannot chain for ever.
	 */
	const DRIVER_MAX_ROUNDS = 2000;

	/**
	 * Private constructor
	 */
	private function __construct() {
		$this->staging_dir = Paths::get_staging_dir();
		$this->state_file  = $this->staging_dir . '/backup-state.json';
	}
	
	/**
	 * Get singleton instance
	 *
	 * @return self
	 */
	public static function get_instance(): BackupEngine {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		
		return self::$instance;
	}
	
	/**
	 * Start a new backup process
	 *
	 * @param array  $storage_destinations Storage destinations (e.g., ['local', 'googledrive'])
	 * @param bool   $include_db Whether to include the database in the backup
	 * @param bool   $include_files Whether to include files in the backup
	 * @param string $trigger What triggered the backup: 'manual' or 'scheduled'
	 * @param string $label Optional user-supplied label for this backup
	 * @param array  $options Optional run-time overrides:
	 *                       - 'exclusions'      array<string> Per-run file path exclusions (relative to ABSPATH).
	 *                       - 'excluded_tables' array<string> Per-run excluded DB tables.
	 *                       - 'schedule_id'     string        Originating schedule id (for logs / cleanup).
	 *                       When 'exclusions' / 'excluded_tables' keys are absent, the global
	 *                       Manual-Backup settings are used (legacy behaviour).
	 *
	 * @return array|WP_Error Backup start result or error
	 */
	public function start_backup( array $storage_destinations = [], bool $include_db = true, bool $include_files = true, string $trigger = 'manual', string $label = '', array $options = [] ) {
		// Check if a backup is already running. get_backup_status() (rather than the raw
		// get_state()) is used here so a stale run - one that stopped reporting progress
		// more than 10 minutes ago, whether a killed WP-CLI child or a PHP chunked run that
		// stopped being polled - is resolved to a terminal status first. Without this, a
		// single stuck run blocks every later backup with "A backup is already in progress"
		// until someone deletes backup-state.json by hand.
		$current_state = $this->get_backup_status();
		if ( $current_state ) {
			// Allow starting a new backup if the current one is in a terminal state (complete, error, or cancelled)
			$running_statuses = self::get_running_statuses();
			if ( in_array( $current_state['status'], $running_statuses, true ) && ! ( $current_state['cancelled'] ?? false ) ) {
				return new WP_Error( 'backup_running', __( 'A backup is already in progress', 'backupease' ) );
			}
			
			// Clean up stale error or cancelled state
			if ( ( self::STATE_ERROR === $current_state['status'] || self::STATE_COMPLETE === $current_state['status'] ) || ( $current_state['cancelled'] ?? false ) ) {
				$this->cleanup_state_files();
			}
		}
		
		// Allow plugins to block backup (e.g., during migration)
		$can_start = apply_filters( 'backupease_can_start_backup', true );
		if ( ! $can_start ) {
			return new WP_Error( 'backup_blocked', __( 'A migration is currently in progress. Please wait until it completes.', 'backupease' ) );
		}
		
		// Default to local storage if no destinations specified
		if ( empty( $storage_destinations ) ) {
			$storage_destinations = [ 'local' ];
		}
		
		Logger::info(
			sprintf(
				'%s backup started. DB=%s, Files=%s, Destinations=%s',
				mb_strtoupper( $trigger ),
				$include_db ? 'true' : 'false',
				$include_files ? 'true' : 'false',
				implode( ', ', $storage_destinations )
			)
		);
		
		// Pre-flight: verify enough disk space is available in the staging directory
		$file_handler = FileHandler::get_instance();
		$settings     = Plugin::get_settings();

		// Resolve effective exclusions for this run.
		// If $options['exclusions'] is provided (even as an empty array), it REPLACES the global list.
		// DEFAULT_EXCLUSIONS (cache, staging dir, base upload dir) are always merged in for safety,
		// on both the per-schedule and the manual/global path.
		$default_exclusions = Features\Exclusions::get_instance()->get_default_exclusions();
		if ( array_key_exists( 'exclusions', $options ) ) {
			$exclusions = array_merge( $default_exclusions, (array) $options['exclusions'] );
		} else {
			$exclusions = array_merge( $default_exclusions, (array) ( $settings['exclusions'] ?? [] ) );
		}
		$exclusions = array_values( array_unique( $exclusions ) );

		// Resolve effective excluded tables similarly.
		if ( array_key_exists( 'excluded_tables', $options ) ) {
			$excluded_tables = array_values( (array) $options['excluded_tables'] );
		} else {
			$excluded_tables = $settings['excluded_tables'] ?? [];
		}

		$required_bytes = 0;
		
		if ( $include_db ) {
			$db_size = $file_handler->get_database_size();
			if ( ! is_wp_error( $db_size ) ) {
				$required_bytes += $db_size;
			}
		}
		
		if ( $include_files ) {
			$files_size = $file_handler->get_directory_size( ABSPATH, $exclusions );
			if ( ! is_wp_error( $files_size ) ) {
				$required_bytes += $files_size;
			}
		}
		
		if ( $required_bytes > 0 ) {
			$space_check = $file_handler->check_disk_space( $required_bytes );
			if ( is_wp_error( $space_check ) ) {
				Logger::warning( 'Disk space check failed: ' . $space_check->get_error_message() );
				
				return $space_check;
			}
		}
		
		// Initialize state
		$initial_state = [
			'status'               => self::STATE_INITIALIZING,
			'progress'             => 0,
			'phase'                => 'Initializing backup...',
			'started_at'           => wp_date( 'Y-m-d H:i:s' ),
			'started_at_ts'        => time(),
			'use_wpcli'            => $this->is_wpcli_available(),
			'db_file'              => '',
			'zip_file'             => '',
			'files_total'          => 0,
			'files_done'           => 0,
			'error'                => null,
			'storage_destinations' => $storage_destinations,
			'include_db'           => $include_db,
			'include_files'        => $include_files,
			'trigger'              => $trigger,
			'label'                => $label,
			'exclusions'           => $exclusions,
			'excluded_tables'      => $excluded_tables,
			'schedule_id'          => isset( $options['schedule_id'] ) ? (string) $options['schedule_id'] : '',
		];

		// Destinations the caller already found unusable and dropped from the run. Seeded as
		// failures up front so they travel with the state: the completion warning names them,
		// the Backup Log entry records them, and describe_failure() reads their reason from
		// the "{slug}_error" key the upload path uses for live failures.
		if ( ! empty( $options['skipped_destinations'] ) ) {
			$initial_state['failed_destinations'] = array_keys( (array) $options['skipped_destinations'] );

			foreach ( (array) $options['skipped_destinations'] as $slug => $reason ) {
				$initial_state[ $slug . '_error' ] = (string) $reason;
			}
		}

		$this->save_state( $initial_state );
		
		// Detect execution method
		if ( $initial_state['use_wpcli'] ) {
			return $this->start_wpcli_backup();
		} else {
			return $this->start_php_backup();
		}
	}
	
	/**
	 * Start backup using WP-CLI (background process)
	 *
	 * @return array|WP_Error Backup start confirmation, or the error raised by the
	 *                        PHP fallback this defers to when the launch fails.
	 */
	private function start_wpcli_backup() {
		// Update state
		$state             = $this->get_state();
		$state['phase']    = 'Starting WP-CLI background process...';
		$state['progress'] = 5;
		$this->save_state( $state );
		
		// Get WP-CLI path - resolve a missing or bare 'wp' value to an absolute path so
		// the webserver's shell (which has a stripped PATH) can actually find the binary.
		$wpcli_path = Plugin::get_settings( 'wpcli_path' );

		if ( empty( $wpcli_path ) || 'wp' === $wpcli_path ) {
			$wpcli_path = ServerCapabilities::find_wp_cli();
		}

		if ( empty( $wpcli_path ) ) {
			Logger::warning( 'WP-CLI executable could not be located. Falling back to PHP mode.' );
			$state['use_wpcli'] = false;
			$this->save_state( $state );

			return $this->start_php_backup();
		}

		// Get the PHP CLI binary path. On CGI/FastCGI servers the default PHP binary
		// is not the CLI SAPI, so WP-CLI refuses to run. We must invoke WP-CLI via
		// an explicit CLI PHP binary: `php-cli /path/to/wp backupease run_background ...`
		$php_cli = Plugin::get_settings( 'php_cli_path' );
		if ( empty( $php_cli ) ) {
			$php_cli = Plugin::resolve_php_cli_binary();
		}
		if ( empty( $php_cli ) ) {
			Logger::warning( 'No PHP CLI binary found. Falling back to PHP mode.' );
			$state['use_wpcli'] = false;
			$this->save_state( $state );

			return $this->start_php_backup();
		}
		
		// Ensure staging directory exists for log file
		if ( ! file_exists( $this->staging_dir ) ) {
			wp_mkdir_p( $this->staging_dir );
		}
		
		// Log file for debugging
		$log_file = $this->staging_dir . '/wpcli-debug.log';
		
		// Build command based on platform
		$is_windows = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) );

		// The child must run *from* the WordPress root, not merely be pointed at it
		// with --path. WP-CLI does not include wp-config.php - it reads the file and
		// eval()s it (Runner::load_wordpress()), and code inside eval() has no file
		// context, so a relative `require` in the config resolves through include_path,
		// whose '.' is the process working directory. Hosts that split the salts into a
		// sibling file (`require 'wp-salt.php';` - Cloudways does this by default) then
		// fatal, because a web request's working directory is the running script's
		// directory (wp-admin/ for admin-ajax.php), not the docroot. --path tells WP-CLI
		// where to find wp-config.php; it does not change the working directory.
		$wp_root = untrailingslashit( ABSPATH );

		// --skip-themes: the backup needs no theme loaded, and a theme's functions.php
		// that assumes a web request is one more way to fatal before our command
		// registers. Plugins are deliberately NOT skipped - a bare --skip-plugins would
		// skip BackupEase itself and `wp backupease` would not exist.
		if ( $is_windows ) {
			// Windows: Use start /B for background execution
			$command = sprintf(
				'cd /d %s && start /B %s %s backupease run_background --path=%s --skip-themes --allow-root > %s 2>&1',
				escapeshellarg( $wp_root ),
				escapeshellarg( $php_cli ),
				escapeshellarg( $wpcli_path ),
				escapeshellarg( ABSPATH ),
				escapeshellarg( $log_file )
			);
		} else {
			// Linux/Unix: Use & for background execution
			// Echo a marker to ensure shell_exec returns non-null when command succeeds.
			// This prevents false-positive proc_open fallback on PHP versions that return null
			// for backgrounded commands with redirected output (even when they launch successfully).
			// Note the marker only proves the subshell forked - it says nothing about whether
			// the child survived bootstrap, which is why get_backup_status() must be able to
			// time out a run still sitting in `initializing`.
			// The PHP CLI binary is used explicitly to avoid CGI/FastCGI SAPI rejection.
			$command = sprintf(
				'cd %s && (%s %s backupease run_background --path=%s --skip-themes --allow-root > %s 2>&1 &) && echo backupease_bg_launched',
				escapeshellarg( $wp_root ),
				escapeshellarg( $php_cli ),
				escapeshellarg( $wpcli_path ),
				escapeshellarg( ABSPATH ),
				escapeshellarg( $log_file )
			);
		}
		
		Logger::info( 'Launching WP-CLI background process' );
		
		// Log the exact command before executing
		$pre_log = sprintf(
			"[%s] BackupEase: Executing command: %s\n",
			wp_date( 'Y-m-d H:i:s' ),
			$command
		);
		if ( false === file_put_contents( $log_file, $pre_log, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			Logger::warning( 'WP-CLI debug log write failed: ' . $log_file );
		}

		// Execute in background. shell_exec() itself must be guarded - on some hosts
		// (observed on Hostinger) a disabled exec function is removed outright rather
		// than merely blocked, so function_exists() returns false and an unguarded call
		// is an uncaught fatal, not the catchable-null "disabled for security reasons"
		// warning the null-check below was written for.
		$exec_result = function_exists( 'shell_exec' ) ? shell_exec( $command ) : null;

		// Log the return value
		$post_log = sprintf(
			"[%s] BackupEase: shell_exec returned: %s\n",
			wp_date( 'Y-m-d H:i:s' ),
			( null === $exec_result ) ? 'NULL (exec failed, disabled, or unavailable)' : 'string(len=' . strlen( $exec_result ) . ')'
		);
		if ( false === file_put_contents( $log_file, $post_log, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			Logger::warning( 'WP-CLI debug log write failed: ' . $log_file );
		}
		
		// On Windows, `start /B` launches the process in the background and produces no output,
		// so shell_exec correctly returns NULL even on success. Do NOT use proc_open as a
		// fallback on Windows - it would launch a second concurrent run_background process,
		// causing duplicate backup history entries.
		if ( null === $exec_result && ! $is_windows && function_exists( 'proc_open' ) ) {
			$descriptorspec = [
				0 => [ 'pipe', 'r' ],
				1 => [ 'file', $log_file, 'a' ],
				2 => [ 'file', $log_file, 'a' ],
			];
			$bg_cmd         = sprintf(
				'%s %s backupease run_background --path=%s --skip-themes --allow-root',
				escapeshellarg( $php_cli ),
				escapeshellarg( $wpcli_path ),
				escapeshellarg( ABSPATH )
			);
			// $wp_root as the cwd for the same reason the shell path cd's into it.
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open,Generic.PHP.ForbiddenFunctions.Found
			$proc           = proc_open( 'sh -c ' . escapeshellarg( $bg_cmd . ' &' ), $descriptorspec, $pipes, $wp_root );
			if ( is_resource( $proc ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $pipes[0] );
				proc_close( $proc );
				Logger::info( 'WP-CLI launched via proc_open fallback' );
				$exec_result = ''; // Mark as successfully launched
			}
		}
		
		// On Windows, treat null from shell_exec as a successful background launch
		// (start /B never writes to stdout). On other platforms, null means both
		// launch methods failed - fall back to PHP chunked mode.
		if ( null === $exec_result && ! $is_windows ) {
			Logger::warning( 'WP-CLI launch failed (shell_exec and proc_open both unavailable). Falling back to PHP mode.' );
			$state['use_wpcli'] = false;
			$this->save_state( $state );
			
			return $this->start_php_backup();
		}
		
		return [
			'message' => __( 'Backup started', 'backupease' ),
			'method'  => 'wpcli',
			'state'   => $state,
		];
	}
	
	/**
	 * Start backup using PHP fallback (chunked AJAX)
	 *
	 * @return array|WP_Error Backup start confirmation, or an error when the run has
	 *                        no browser to drive it (see the trigger check below).
	 */
	private function start_php_backup() {
		// Update state
		$state         = $this->get_state();
		$include_db    = $state['include_db'] ?? true;
		$include_files = $state['include_files'] ?? true;
		
		if ( $include_db ) {
			$state['status'] = self::STATE_DUMPING_DB;
			$state['phase']  = 'Preparing database backup...';
		} elseif ( $include_files ) {
			$state['status'] = self::STATE_ZIPPING;
			$state['phase']  = 'Preparing file archive...';
		} else {
			$state['status'] = self::STATE_UPLOADING;
			$state['phase']  = 'Preparing upload...';
		}
		
		$state['progress'] = 5;
		$this->save_state( $state );
		
		/**
		 * PHASE 3 IMPLEMENTATION:
		 * The PHP fallback will be executed through multiple AJAX requests.
		 *
		 * Flow:
		 * 1. First AJAX call starts DB dump (processes X rows at a time)
		 * 2. Subsequent AJAX calls continue until DB is complete
		 * 3. Then switch to zipping (add X files per AJAX call)
		 * 4. Finally upload in chunks
		 *
		 * Each AJAX request:
		 * - Reads state file
		 * - Processes next batch
		 * - Updates state file
		 * - Returns progress
		 */
		
		// The PHP path has no driver of its own: every step is advanced by the browser polling
		// ajax_process_step or holding the ajax_stream_progress connection open. The test is
		// whether a browser is on the other end of *this* request, not what the trigger says -
		// "Run Now" starts a `scheduled` backup and BackupEase.runScheduleNow() does drive it,
		// via runFullBackup(). A WP-Cron firing has nobody, and `wp backupease run` only polls
		// the state file. Such a run used to be told "Backup started" and then sat at 5 % until
		// the staleness check timed it out a day later, which on a host with no shell_exec and
		// no proc_open meant scheduled backups could not run at all. Those runs now drive
		// themselves: see start_self_driven_backup().
		$is_unattended = wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );

		if ( $is_unattended ) {
			return $this->start_self_driven_backup( $state );
		}

		Logger::info( 'Using PHP chunked fallback mode' );

		return [
			'message' => __( 'Backup started', 'backupease' ),
			'method'  => 'php',
			'state'   => $state,
		];
	}
	
	/**
	 * Start a PHP backup that advances itself, for a run with no browser behind it.
	 *
	 * Two drivers are armed, because either one alone can be blocked by a host. The fast
	 * path is a non-blocking loopback request to admin-ajax.php, which comes back within
	 * milliseconds and lets the run continue in a fresh PHP process with a fresh execution
	 * time limit. The safety net is a single WP-Cron event that advances the run inline if
	 * the loopback never arrives, which is what happens on a host that refuses to make HTTP
	 * requests to itself. Both re-arm after every chunk, so a run keeps moving on whichever
	 * of the two works.
	 *
	 * @param array $state Current backup state, already moved to its first working status.
	 *
	 * @return array Backup start confirmation.
	 */
	private function start_self_driven_backup( array $state ): array {
		$state['self_driven']   = true;
		$state['driver_key']    = wp_generate_password( 32, false, false );
		$state['driver_rounds'] = 0;
		$this->save_state( $state );

		Logger::info( 'Using PHP self-driven mode (no browser to advance this run)' );

		$this->schedule_driver_watchdog();

		if ( ! $this->spawn_driver( $state ) ) {
			Logger::warning( 'Loopback request to advance the backup could not be sent. Falling back to WP-Cron to advance it.' );
		}

		return [
			'message' => __( 'Backup started', 'backupease' ),
			'method'  => 'php',
			'state'   => $state,
		];
	}

	/**
	 * Fire the non-blocking loopback request that advances a self-driven run.
	 *
	 * @param array $state Current backup state, holding the driver key.
	 *
	 * @return bool True when the request was dispatched.
	 */
	private function spawn_driver( array $state ): bool {
		if ( empty( $state['driver_key'] ) ) {
			return false;
		}

		$response = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			[
				'blocking'  => false,
				'timeout'   => 0.01,
				'sslverify' => false,
				'body'      => [
					'action'     => self::DRIVER_ACTION,
					'driver_key' => $state['driver_key'],
				],
			]
		);

		return ! is_wp_error( $response );
	}

	/**
	 * Queue the WP-Cron event that advances the run if the loopback driver goes missing.
	 */
	private function schedule_driver_watchdog(): void {
		if ( wp_next_scheduled( self::DRIVER_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time() + 60, self::DRIVER_HOOK );
	}

	/**
	 * Check whether a driver key matches the running backup.
	 *
	 * A nonce cannot be used here: the loopback request carries no user session, so there
	 * is nothing for wp_verify_nonce() to tie the token to. The key is generated per run,
	 * kept in the state file inside the protected staging directory, and compared in
	 * constant time.
	 *
	 * @param string $key Key supplied by the caller.
	 *
	 * @return bool True when the key matches an active self-driven run.
	 */
	public function verify_driver_key( string $key ): bool {
		$state = $this->get_state();

		if ( ! $state || empty( $state['driver_key'] ) || empty( $state['self_driven'] ) ) {
			return false;
		}

		return hash_equals( (string) $state['driver_key'], $key );
	}

	/**
	 * WP-Cron callback for the driver watchdog.
	 *
	 * Only steps in when the run has gone quiet. A healthy loopback driver rewrites the
	 * state file on every chunk, so a recent last_updated_at means the fast path is alive
	 * and the watchdog simply re-arms itself and stays out of the way.
	 */
	public function handle_driver_watchdog(): void {
		$state = $this->get_state();

		if ( ! $state || empty( $state['self_driven'] ) ) {
			return;
		}

		if ( in_array( $state['status'] ?? '', [ self::STATE_COMPLETE, self::STATE_ERROR, self::STATE_IDLE ], true ) ) {
			return;
		}

		$last_updated = (int) ( $state['last_updated_at'] ?? 0 );

		if ( $last_updated > 0 && ( time() - $last_updated ) < 60 ) {
			$this->schedule_driver_watchdog();

			return;
		}

		Logger::warning( 'Backup has not advanced for 60 seconds. Advancing it from WP-Cron instead of the loopback request.' );

		$this->run_self_driven_steps();
	}

	/**
	 * Advance a self-driven run for one time slice, then hand it on.
	 *
	 * Steps are processed in a loop until the run finishes or the slice runs out, so a
	 * single request gets as much done as the host allows. Whatever is left is handed to a
	 * fresh loopback request (and to the watchdog, in case that request never lands).
	 */
	public function run_self_driven_steps(): void {
		ignore_user_abort( true );

		$state = $this->get_state();

		if ( ! $state || empty( $state['self_driven'] ) ) {
			return;
		}

		$rounds = (int) ( $state['driver_rounds'] ?? 0 );

		if ( $rounds >= self::DRIVER_MAX_ROUNDS ) {
			$this->fail_backup(
				$state,
				__( 'The backup stopped making progress and was given up on to avoid running for ever. The log lines above show which stage it was on when it stalled.', 'backupease' ),
				'execution'
			);

			return;
		}

		$state['driver_rounds'] = $rounds + 1;
		$this->save_state( $state );

		$config = $this->get_aggressiveness_config();
		$budget = max( 10, (int) ( $config['max_execution_time'] ?? 20 ) );

		@set_time_limit( $budget + 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged

		$deadline = time() + $budget;

		do {
			$result = $this->process_backup_step();

			if ( is_wp_error( $result ) ) {
				return;
			}

			$status = is_array( $result ) ? ( $result['status'] ?? '' ) : '';

			if ( in_array( $status, [ self::STATE_COMPLETE, self::STATE_ERROR, self::STATE_IDLE ], true ) ) {
				return;
			}
		} while ( time() < $deadline );

		$state = $this->get_state();

		if ( ! $state || empty( $state['self_driven'] ) ) {
			return;
		}

		if ( in_array( $state['status'] ?? '', [ self::STATE_COMPLETE, self::STATE_ERROR, self::STATE_IDLE ], true ) ) {
			return;
		}

		$this->schedule_driver_watchdog();
		$this->spawn_driver( $state );
	}

	/**
	 * Run the entire backup in a single long-running call.
	 *
	 * This replaces the many-short-AJAX-requests approach with a single request
	 * that runs DB dump, file archive, and uploads synchronously. Progress is
	 * written to the state file periodically so the JS frontend can poll it.
	 *
	 * @return array|WP_Error Final state on success, WP_Error on failure.
	 */
	public function run_full_backup() {
		$state = $this->get_state();

		if ( ! $state ) {
			return new WP_Error( 'no_state', __( 'No active backup found', 'backupease' ) );
		}

		$include_db    = $state['include_db'] ?? true;
		$include_files = $state['include_files'] ?? true;

		try {
			// Phase 1: Database dump
			if ( $include_db ) {
				$fresh = $this->get_state();
				if ( $fresh && ( $fresh['cancelled'] ?? false ) ) {
					throw new \Exception( __( 'Backup cancelled by user', 'backupease' ) );
				}

				$state['status']   = self::STATE_DUMPING_DB;
				$state['phase']    = __( 'Dumping database...', 'backupease' );
				$state['progress'] = 5;
				$this->save_state( $state );

				$dumper  = new Backup\DatabaseDumper();
				$db_file = $this->staging_dir . '/database-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '.sql';
				$result  = $dumper->start_dump( $db_file, true ); // Force PHP fallback for process_all()

				if ( is_wp_error( $result ) ) {
					throw new \Exception( $result->get_error_message() );
				}

				// Run all DB chunks in one go
				$result = $dumper->process_all( $this, $state );

				if ( is_wp_error( $result ) ) {
					throw new \Exception( $result->get_error_message() );
				}

				Logger::info( 'Database dump complete' );
				$state['db_file']        = $db_file;
				// Persist the dump size so the frontend can emit a reliable
				// "Database exported (N tables, size)" line. process_all() already set
				// db_tables_total/db_tables_excluded on $state (by reference).
				$state['db_bytes']       = file_exists( $db_file ) ? (int) @filesize( $db_file ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$state['db_tables_done'] = (int) ( $state['db_tables_total'] ?? 0 );
				$state['progress']       = 35;
				$this->save_state( $state );
			}

			// Phase 2: File archive
			if ( $include_files ) {
				$fresh = $this->get_state();
				if ( $fresh && ( $fresh['cancelled'] ?? false ) ) {
					throw new \Exception( __( 'Backup cancelled by user', 'backupease' ) );
				}

				$state['status']   = self::STATE_ZIPPING;
				$state['phase']    = __( 'Creating files archive...', 'backupease' );
				$state['progress'] = 35;
				$this->save_state( $state );

				$settings = Plugin::get_settings();
				// Prefer per-run exclusions persisted to state (set by start_backup);
				// fall back to global settings for legacy state files without the key.
				$exclusions = $state['exclusions'] ?? ( $settings['exclusions'] ?? [] );

				/** @var Backup\CompressionInterface $builder */
				$builder  = apply_filters( 'backupease_make_archive_builder', new Backup\ArchiveBuilder(), $settings );
				$zip_file = $this->staging_dir . '/files-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '.' . $builder->get_archive_extension();

				$state['zip_file'] = $zip_file;
				$this->save_state( $state );

				// Force chunked mode to populate file list, then process_all()
				$result = $builder->start_archive( $zip_file, ABSPATH, $exclusions, true );

				if ( is_wp_error( $result ) ) {
					throw new \Exception( $result->get_error_message() );
				}

				// Run all archive chunks in one go
				$result = $builder->process_all( $this, $state );

				if ( is_wp_error( $result ) ) {
					throw new \Exception( $result->get_error_message() );
				}

				Logger::info( 'File archive complete: ' . basename( $zip_file ) );

				// Verify archive integrity before proceeding
				$verify_result = $builder->verify_archive();
				if ( is_wp_error( $verify_result ) ) {
					Logger::error( 'Archive verification failed: ' . $verify_result->get_error_message() );
					throw new \Exception(
						sprintf(
							/* translators: %s: error message */
							__( 'Archive verification failed: %s', 'backupease' ),
							$verify_result->get_error_message()
						)
					);
				}
				Logger::info( 'Archive verification passed' );

				$state['progress'] = 75;
				$this->save_state( $state );
			}

			// Phase 3: Upload
			$fresh = $this->get_state();
			if ( $fresh && ( $fresh['cancelled'] ?? false ) ) {
				throw new \Exception( __( 'Backup cancelled by user', 'backupease' ) );
			}

			$state['status']   = self::STATE_UPLOADING;
			$state['phase']    = __( 'Starting uploads...', 'backupease' );
			$state['progress'] = 75;
			$this->save_state( $state );

			// Loop upload steps until all destinations are done
			$max_upload_iterations = 50;
			$upload_iteration      = 0;

			while ( $upload_iteration < $max_upload_iterations ) {
				$state = $this->process_upload_step( $state );

				if ( self::STATE_COMPLETE === ( $state['status'] ?? '' ) ) {
					break;
				}

				if ( self::STATE_ERROR === ( $state['status'] ?? '' ) ) {
					throw new \Exception( $state['error'] ?? __( 'Upload failed', 'backupease' ) );
				}

				// Check cancellation
				$fresh = $this->get_state();
				if ( $fresh && ( $fresh['cancelled'] ?? false ) ) {
					throw new \Exception( __( 'Backup cancelled by user', 'backupease' ) );
				}

				$upload_iteration++;
			}

			return $state;
		} catch ( \Exception $e ) {
			$is_cancelled = false !== strpos( $e->getMessage(), 'cancelled' );

			// Clean up temp files if cancelled. Flagged before fail_backup() so it can
			// tell a deliberate cancellation from a genuine failure and skip the history
			// record - a cancelled run is not a failed backup.
			if ( $is_cancelled ) {
				$state['cancelled'] = true;
				if ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) {
					wp_delete_file( $state['db_file'] );
				}
				if ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) {
					wp_delete_file( $state['zip_file'] );
				}
			}

			$this->fail_backup( $state, $e->getMessage(), $is_cancelled ? 'cancellation' : 'execution' );

			return new WP_Error( 'full_backup_failed', $e->getMessage() );
		}
	}

	/**
	 * Process a single backup step (called by AJAX for PHP fallback)
	 *
	 * @return array|WP_Error Step result
	 */
	public function process_backup_step() {
		$state = $this->get_state();
		
		if ( ! $state ) {
			return new WP_Error( 'no_state', __( 'No active backup found', 'backupease' ) );
		}

		// Mirrors the cancellation checkpoints in run_full_backup(): cancel_backup() only
		// flags the state and flips it to STATE_ERROR, it does not touch the db/zip files
		// directly, so the process actually driving the backup is responsible for cleaning
		// up after itself once it notices the flag.
		if ( $state['cancelled'] ?? false ) {
			if ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) {
				wp_delete_file( $state['db_file'] );
			}
			if ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) {
				wp_delete_file( $state['zip_file'] );
			}

			$state['status'] = self::STATE_ERROR;
			$state['error']  = 'Backup cancelled by user';
			$this->save_state( $state );

			Logger::info( 'Backup step aborted: cancellation flag detected (PHP chunked mode).' );

			do_action( 'backupease_backup_failed', $state['error'], $state );

			return $state;
		}

		/**
		 * PHASE 3 IMPLEMENTATION:
		 * This method will be the orchestrator for PHP fallback mode.
		 *
		 * Based on current state status, it will call:
		 * - DatabaseDumper::process_chunk() for STATE_DUMPING_DB
		 * - ArchiveBuilder::process_chunk() for STATE_ZIPPING
		 * - StorageProvider::upload_chunk() for STATE_UPLOADING
		 *
		 * It updates progress and returns status to frontend.
		 */
		
		switch ( $state['status'] ) {
			case self::STATE_DUMPING_DB:
				$result = $this->process_db_dump_step( $state );
				break;
			
			case self::STATE_ZIPPING:
				$result = $this->process_zip_step( $state );
				break;
			
			case self::STATE_UPLOADING:
				$result = $this->process_upload_step( $state );
				break;
			
			default:
				$result = $state;
		}
		
		// A step that ended in an error is a terminal failure: record it (log line, Backup
		// Log entry, notification) rather than only firing the action. The step methods have
		// already logged the specific cause; fail_backup() adds the run-level summary.
		if ( is_array( $result ) && self::STATE_ERROR === ( $result['status'] ?? '' ) ) {
			$result = $this->fail_backup( $result, (string) ( $result['error'] ?? __( 'Backup failed', 'backupease' ) ), '' );
		}

		return $result;
	}
	
	/**
	 * Process database dump step
	 *
	 * @param array $state Current state
	 *
	 * @return array Updated state
	 */
	private function process_db_dump_step( array $state ): array {
		$dumper = new Backup\DatabaseDumper();
		
		// Restore dumper state if exists
		if ( ! empty( $state['dumper_state'] ) ) {
			$dumper->restore_state( $state['dumper_state'] );
		} else {
			// Start new dump
			$db_file = $this->staging_dir . '/database-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '.sql';
			$result  = $dumper->start_dump( $db_file );
			
			if ( is_wp_error( $result ) ) {
				Logger::error( 'Database dump failed to start: ' . $result->get_error_message() );
				$state['status'] = self::STATE_ERROR;
				$state['error']  = $result->get_error_message();
				$this->save_state( $state );
				
				return $state;
			}
			
			Logger::info( 'Database dump started: ' . basename( $db_file ) );
			$state['db_file']            = $db_file;
			// Persist the table manifest so the live log can show the table list and
			// counts, and name the excluded tables for verification.
			$state['db_tables_total']    = $dumper->get_table_count();
			$state['db_tables_excluded'] = $dumper->get_excluded_applied();
			$state['db_tables_done']     = 0;
		}
		
		// Process chunk
		$result = $dumper->process_chunk();
		
		if ( is_wp_error( $result ) ) {
			Logger::error( 'Database dump failed: ' . $result->get_error_message() );
			$state['status'] = self::STATE_ERROR;
			$state['error']  = $result->get_error_message();
		} elseif ( ! empty( $result['complete'] ) ) {
			Logger::info( 'Database dump complete' );
			// Record the dump size persistently so the frontend can emit a reliable
			// "Database exported (N tables, size)" line even on a fast DB (the old
			// transient phase milestone was overwritten before the SSE poll sampled it).
			unset( $state['dumper_state'] );
			$state['db_bytes']       = ! empty( $state['db_file'] ) && file_exists( $state['db_file'] )
				? (int) @filesize( $state['db_file'] ) // phpcs:ignore WordPress.PHP.NoSilencedErrors
				: 0;
			$state['db_tables_done'] = (int) ( $state['db_tables_total'] ?? 0 );
			$state['progress']       = $this->smooth_progress( 35, $state['progress'] ?? 0 );
			$this->save_state( $state );

			if ( $state['include_files'] ?? true ) {
				$state['status'] = self::STATE_ZIPPING;
				$state['phase']  = __( 'Starting file archive...', 'backupease' );
			} else {
				$state['status']   = self::STATE_UPLOADING;
				$state['phase']    = __( 'Starting upload...', 'backupease' );
				$state['progress'] = $this->smooth_progress( 75, $state['progress'] ?? 0 );
			}
		} else {
			// Continue dumping
			$state['phase']          = $result['message'] ?? __( 'Exporting database…', 'backupease' );
			$state['progress']       = $this->smooth_progress( 5 + ( $result['progress'] * 0.3 ), $state['progress'] ?? 0 ); // 5-35% range
			if ( isset( $result['tables_done'] ) ) {
				$state['db_tables_done'] = (int) $result['tables_done'] + 1;
			}
			$state['dumper_state']   = $dumper->get_state();
		}
		
		$this->save_state( $state );
		
		return $state;
	}
	
	/**
	 * Process zip creation step
	 *
	 * @param array $state Current state
	 *
	 * @return array Updated state
	 */
	private function process_zip_step( array $state ): array {
		$settings = Plugin::get_settings();
		/** @var Backup\CompressionInterface $builder */
		$builder  = apply_filters( 'backupease_make_archive_builder', new Backup\ArchiveBuilder(), $settings );

		// Restore builder state if exists
		if ( ! empty( $state['builder_state'] ) ) {
			$builder->restore_state( $state['builder_state'] );
		} else {
			// Start new archive
			$zip_file = $this->staging_dir . '/files-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '.' . $builder->get_archive_extension();
			// Prefer per-run exclusions persisted to state (set by start_backup);
			// fall back to global settings for legacy state files without the key.
			$exclusions = $state['exclusions'] ?? ( $settings['exclusions'] ?? [] );

			// Force chunked mode for progress tracking during step-by-step processing
			$result = $builder->start_archive( $zip_file, ABSPATH, $exclusions, true );
			
			if ( is_wp_error( $result ) ) {
				Logger::error( 'File archive failed to start: ' . $result->get_error_message() );
				$state['status'] = self::STATE_ERROR;
				$state['error']  = $result->get_error_message();
				$this->save_state( $state );
				
				return $state;
			}
			
			Logger::info( 'File archive started (chunked mode): ' . basename( $zip_file ) );
			$state['zip_file'] = $zip_file;
		}
		
		// Process chunk
		$result = $builder->process_chunk();
		
		if ( is_wp_error( $result ) ) {
			Logger::error( 'File archive failed: ' . $result->get_error_message() );
			$state['status'] = self::STATE_ERROR;
			$state['error']  = $result->get_error_message();
		} elseif ( ! empty( $result['complete'] ) ) {
			Logger::info( sprintf( 'File archive complete. Files: %d', $result['files_total'] ?? 0 ) );

			// Verify archive integrity before proceeding
			$verify_result = $builder->verify_archive();
			if ( is_wp_error( $verify_result ) ) {
				Logger::error( 'Archive verification failed: ' . $verify_result->get_error_message() );
				$state['status'] = self::STATE_ERROR;
				$state['error']  = sprintf(
					/* translators: %s: error message */
					__( 'Archive verification failed: %s', 'backupease' ),
					$verify_result->get_error_message()
				);

				return $state;
			}
			Logger::info( 'Archive verification passed' );

			// Archive complete, move to uploading
			$state['status']      = self::STATE_UPLOADING;
			$state['phase']       = __( 'Starting upload...', 'backupease' );
			$state['progress']    = $this->smooth_progress( 75, $state['progress'] ?? 0 );
			$state['files_total'] = $result['files_total'] ?? 0;
			$state['files_done']  = $result['files_processed'] ?? 0;
			unset( $state['builder_state'] );
		} else {
			// Continue zipping
			$state['phase']         = $result['message'] ?? __( 'Creating archive...', 'backupease' );
			$state['progress']      = $this->smooth_progress( 35 + ( $result['progress'] * 0.4 ), $state['progress'] ?? 0 ); // 35-75% range
			$state['files_total']   = $result['files_total'] ?? 0;
			$state['files_done']    = $result['files_processed'] ?? 0;
			$state['builder_state'] = $builder->get_state();
		}
		
		$this->save_state( $state );
		
		return $state;
	}
	
	/**
	 * Process upload step
	 *
	 * @param array $state Current state
	 *
	 * @return array Updated state
	 */
	private function process_upload_step( array $state ): array {
		$storage_destinations = $state['storage_destinations'] ?? [ 'local' ];
		
		// Track which uploads are complete
		if ( ! isset( $state['uploads_complete'] ) ) {
			$state['uploads_complete'] = [];
		}

		// Build upload slot map once - divides the 75-100% band evenly across all remote file uploads.
		if ( ! isset( $state['upload_slot_map'] ) ) {
			$state['upload_slot_map'] = $this->build_upload_slot_map( $state );
			$this->save_state( $state );
		}
		
		// Process each storage destination
		foreach ( $storage_destinations as $destination ) {
			// Skip if already uploaded to this destination
			if ( in_array( $destination, $state['uploads_complete'], true ) ) {
				continue;
			}
			
			if ( 'local' === $destination ) {
				// Local storage - files already exist locally, no upload needed.
				$state['uploads_complete'][] = 'local';
				$state['phase']              = __( 'Uploaded to local storage', 'backupease' );
				// Only advance to 100% when local is the only destination (no remote slots).
				if ( empty( $state['upload_slot_map'] ) ) {
					$state['progress'] = $this->smooth_progress( 100, $state['progress'] ?? 0 );
				}
				Logger::info( 'Uploaded to local storage' );
				$this->save_state( $state );
				continue;
			}
			
			if ( 'googledrive' === $destination ) {
				// Resolve per-file slots so progress ranges are passed to the uploader.
				$gd_db_slot  = $this->find_upload_slot( $state, 'googledrive', 'db' );
				$gd_zip_slot = $this->find_upload_slot( $state, 'googledrive', 'zip' );

				$upload_state = $this->process_googledrive_upload( $state, $gd_db_slot, $gd_zip_slot );

				// Check if upload failed (non-fatal - continue to next destination)
				if ( ! empty( $upload_state['googledrive_failed'] ) ) {
					Logger::warning( 'Google Drive upload failed: ' . ( $upload_state['googledrive_error'] ?? 'Unknown error' ) );
					if ( ! isset( $state['failed_destinations'] ) ) {
						$state['failed_destinations'] = [];
					}
					$state['failed_destinations'][] = 'googledrive';
					$state = array_merge( $state, $upload_state );
					$this->save_state( $state );
					continue; // Continue to next destination
				}

				// If upload completed, mark as done and update state
				if ( ! empty( $upload_state['googledrive_complete'] ) ) {
					Logger::info( 'Uploaded to Google Drive' );
					$state['uploads_complete'][] = 'googledrive';
					$state['phase']              = __( 'Uploaded to Google Drive', 'backupease' );
					// Advance to the end of the last Google Drive slot (db-only or zip if present).
					$gd_last_slot    = ! empty( $state['zip_file'] ) ? $gd_zip_slot : $gd_db_slot;
					$state['progress'] = $this->smooth_progress( (float) $gd_last_slot['end_pct'], $state['progress'] ?? 0 );
					$state['db_uploaded']        = $upload_state['db_uploaded'] ?? false;
					$state['zip_uploaded']       = $upload_state['zip_uploaded'] ?? false;
					$this->save_state( $state );
					// Don't return yet - continue to check if all uploads are complete
				} else {
					// Upload still in progress, merge state and return to continue later
					$state = array_merge( $state, $upload_state );
					$this->save_state( $state );

					return $state;
				}
			} else {
				// Allow Pro/extensions to handle other destinations (ftp, sftp, onedrive, dropbox, etc.)
				$label = Plugin::get_storage_label( $destination );

				// This method is re-entered once per chunk until the destination reports
				// complete, so the announcement is guarded to fire on the first chunk only.
				if ( empty( $state['upload_announced'][ $destination ] ) ) {
					$state['upload_announced'][ $destination ] = true;
					/* translators: %s: storage destination name */
					Logger::info( sprintf( __( 'Uploading backup to %s...', 'backupease' ), $label ) );
					/* translators: %s: storage destination name */
					$state['phase'] = sprintf( __( 'Uploading to %s...', 'backupease' ), $label );
					$this->save_state( $state );
				}

				$upload_state = apply_filters( 'backupease_upload_to_destination', null, $destination, $state );

				if ( null !== $upload_state ) {
					// Check for non-fatal failure per-destination.
					// The merge comes first on purpose: the handler is passed this same
					// state array and returns it, so merging after the append would put
					// back the list as it stood before and lose the destination.
					if ( self::STATE_ERROR === ( $upload_state['status'] ?? '' ) ) {
						/* translators: 1: storage destination name, 2: error message */
						Logger::warning( sprintf( __( '%1$s upload failed: %2$s', 'backupease' ), $label, $upload_state['error'] ?? __( 'Unknown error', 'backupease' ) ) );
						$state = array_merge( $state, $upload_state );
						if ( ! isset( $state['failed_destinations'] ) ) {
							$state['failed_destinations'] = [];
						}
						$state['failed_destinations'][] = $destination;
						$this->save_state( $state );
						continue; // Continue to next destination
					}

					$complete_key = $destination . '_complete';
					if ( ! empty( $upload_state[ $complete_key ] ) ) {
						/* translators: %s: storage destination name */
						Logger::info( sprintf( __( 'Uploaded to %s', 'backupease' ), $label ) );
						$state                       = array_merge( $state, $upload_state );
						$state['uploads_complete'][] = $destination;
						/* translators: %s: storage destination name */
						$state['phase']    = sprintf( __( 'Uploaded to %s', 'backupease' ), $label );
						// Advance to the end of the last slot for this destination.
						$pro_last_file     = ! empty( $state['zip_file'] ) ? 'zip' : 'db';
						$pro_last_slot     = $this->find_upload_slot( $state, $destination, $pro_last_file );
						$state['progress'] = $this->smooth_progress( (float) $pro_last_slot['end_pct'], $state['progress'] ?? 0 );
						$this->save_state( $state );
					} else {
						// Upload still in progress, merge state and return
						$state = array_merge( $state, $upload_state );
						$this->save_state( $state );

						return $state;
					}
				}
			}
		}
		
		// All uploads complete (or failed, but we continue anyway for partial success)
		$uploads_count = count( $state['uploads_complete'] ?? [] );
		// Only failures among this run's own destinations count towards "everything has been
		// processed". A destination dropped by the pre-flight is seeded into
		// failed_destinations but is not in $storage_destinations, so counting it here would
		// satisfy the gate below early and end the backup while real uploads were still due.
		$failed_count = count( array_intersect( $state['failed_destinations'] ?? [], $storage_destinations ) );
		$total_destinations = count( $storage_destinations );

		// Check if all destinations have been processed (succeeded or failed)
		if ( ( $uploads_count + $failed_count ) >= $total_destinations ) {
			// Determine if this is a partial success (has both successful and failed)
			$has_failures = ! empty( $state['failed_destinations'] );

			// Total failure: at least one destination was requested but NONE succeeded.
			// Reporting this as "complete" would tell the user the backup was stored when
			// nothing was. Mark it as an error so the failure path / notifications fire.
			if ( $total_destinations > 0 && 0 === $uploads_count ) {
				$failed_list = implode( ', ', $state['failed_destinations'] ?? [] );

				$state = $this->fail_backup(
					$state,
					sprintf(
						/* translators: %s: comma-separated list of failed storage destinations */
						__( 'All upload destinations failed: %s. The backup was not stored.', 'backupease' ),
						$failed_list
					),
					'upload'
				);

				// Do not clean up local temp files - they may be needed for a retry.
				return $state;
			}

			if ( $has_failures ) {
				Logger::warning( 'Backup completed with some upload failures: ' . implode( ', ', $state['failed_destinations'] ) );
			} else {
				Logger::info( 'Backup complete' );
			}

			$state['status']     = self::STATE_COMPLETE;
			$state['phase']      = __( 'Backup complete', 'backupease' );
			$state['progress']   = 100;
			$state['files_done'] = $state['files_total'] ?? 0;
			$db_bytes            = ! empty( $state['db_file'] )  && file_exists( $state['db_file'] )  ? (int) @filesize( $state['db_file'] )  : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$zip_bytes           = ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ? (int) @filesize( $state['zip_file'] ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $db_bytes > 0 || $zip_bytes > 0 ) {
				$state['bytes_total']     = $db_bytes + $zip_bytes;
				$state['bytes_processed'] = $db_bytes + $zip_bytes;
			}
			$state['completed_at'] = wp_date( 'Y-m-d H:i:s' );
			$this->save_state( $state );

			// Clean up local temp files only if:
			// 1. Local storage was NOT one of the destinations (files were only uploaded to remote)
			// 2. AND there are no failed destinations (otherwise we might need files for retry)
			if ( ! in_array( 'local', $storage_destinations, true ) && empty( $state['failed_destinations'] ) ) {
				$this->cleanup_after_upload( $state );
			}

			// Save backup to history
			// Guard: if WP-CLI background process already saved the history record, skip saving again.
			if ( ! empty( $state['backup_history_id'] ) ) {
				do_action( 'backupease_after_backup_complete', $state['backup_history_id'], $state );

				return $state;
			}

			$backup_id = BackupHistory::save_backup(
				[
					'started_at'              => $state['started_at'] ?? wp_date( 'Y-m-d H:i:s' ),
					'completed_at'            => $state['completed_at'],
					'method'                  => $state['use_wpcli'] ? 'wpcli' : 'php',
					'trigger'                 => $state['trigger'] ?? 'manual',
					'label'                   => $state['label'] ?? '',
					'db_file'                 => $state['db_file'] ?? '',
					'zip_file'                => $state['zip_file'] ?? '',
					'include_db'              => (bool) ( $state['include_db'] ?? true ),
					'include_files'           => (bool) ( $state['include_files'] ?? true ),
					'status'                  => 'complete',
					'storage_locations'       => $state['uploads_complete'] ?? [],
					'failed_destinations'     => $state['failed_destinations'] ?? [],
					'googledrive_db_file_id'  => $state['googledrive_db_file_id'] ?? '',
					'googledrive_zip_file_id' => $state['googledrive_zip_file_id'] ?? '',
				]
			);

			$state['backup_history_id'] = $backup_id;
			$this->save_state( $state );

			// Allow Pro/extensions to act after a successful backup
			do_action( 'backupease_after_backup_complete', $backup_id, $state );
		}

		return $state;
	}
	
	/**
	 * Process Google Drive upload
	 *
	 * @param array $state    Current state.
	 * @param array $db_slot  Upload slot for the database file (start_pct / end_pct).
	 * @param array $zip_slot Upload slot for the zip file (start_pct / end_pct).
	 *
	 * @return array Updated state
	 */
	private function process_googledrive_upload( array $state, array $db_slot = [], array $zip_slot = [] ): array {
		$drive = new StorageProviders\GoogleDrive();
		
		// Authenticate
		$settings = Plugin::get_settings();
		
		// Validate folder_id - must be alphanumeric and at least 20 characters
		$folder_id = $settings['google_drive_folder_id'] ?? '';
		if ( ! empty( $folder_id ) && ! preg_match( '/^[a-zA-Z0-9_-]{20,}$/', $folder_id ) ) {
			Logger::warning( 'Invalid Google Drive folder ID configured; falling back to root folder' );
			$folder_id = ''; // Use root folder if invalid
		}
		
		$credentials = [
			'access_token'  => $settings['google_drive_token'] ?? '',
			'refresh_token' => $settings['google_drive_refresh'] ?? '',
			'client_id'     => $settings['google_drive_client_id'] ?? '',
			'client_secret' => $settings['google_drive_client_secret'] ?? '',
			'folder_id'     => $folder_id,
		];
		
		$auth_result = $drive->authenticate( $credentials );
		if ( is_wp_error( $auth_result ) ) {
			$auth_error = 'Google Drive authentication failed: ' . $auth_result->get_error_message();
			Logger::error( $auth_error );
			// Persist auth error for UI display
			$raw_settings = Plugin::get_settings();
			$raw_settings['google_drive_auth_error']      = $auth_error;
			$raw_settings['google_drive_auth_error_time'] = time();
			Plugin::save_settings( $raw_settings );
			// Mark as failed but don't set ERROR status (non-fatal failure)
			$state['googledrive_failed'] = true;
			$state['googledrive_error']  = $auth_error;
			$this->save_state( $state );

			return $state;
		}
		
		// Upload database file
		if ( ! empty( $state['db_file'] ) && empty( $state['db_uploaded'] ) ) {
			$db_remote_name = basename( $state['db_file'] );

			// Defend against duplicate uploads when the in-progress state has been
			// lost (cron retry, manual rerun): if a file with the same name already
			// exists in the destination folder, reuse it instead of re-uploading.
			$existing_db_id = $drive->find_file_by_name( $db_remote_name );
			if ( null !== $existing_db_id ) {
				Logger::info( 'Google Drive: reusing existing database file (already present): ' . $db_remote_name );
				$state['googledrive_db_file_id'] = $existing_db_id;
				$state['db_uploaded']            = true;
				$state['progress']               = $this->smooth_progress( (float) ( $db_slot['end_pct'] ?? 100.0 ), $state['progress'] ?? 0 );
				$state['phase']                  = __( 'Uploading files archive...', 'backupease' );
				$this->save_state( $state );

				return $state;
			}

			$result = $drive->upload_file(
				$state['db_file'],
				$db_remote_name,
				[
					'progress_start' => $db_slot['start_pct'] ?? 75.0,
					'progress_end'   => $db_slot['end_pct'] ?? 100.0,
				]
			);

			if ( is_wp_error( $result ) ) {
				$upload_error = $result->get_error_message();
				Logger::error( 'Google Drive database upload failed: ' . $upload_error );
				// Mark as failed but don't set ERROR status (non-fatal failure)
				$state['googledrive_failed'] = true;
				$state['googledrive_error']  = $upload_error;
				$this->save_state( $state );

				return $state;
			}

			// Save Google Drive file ID for later deletion
			if ( isset( $result['id'] ) ) {
				$state['googledrive_db_file_id'] = $result['id'];
			}

			Logger::info( 'Google Drive upload complete: ' . basename( $state['db_file'] ) );
			$state['db_uploaded'] = true;
			// Advance to this slot's end so progress never jumps back when the next file starts.
			$state['progress'] = $this->smooth_progress( (float) ( $db_slot['end_pct'] ?? 100.0 ), $state['progress'] ?? 0 );
			$state['phase']    = __( 'Uploading files archive...', 'backupease' );
			$this->save_state( $state );

			return $state;
		}

		// Upload zip file
		if ( ! empty( $state['zip_file'] ) && empty( $state['zip_uploaded'] ) ) {
			$zip_remote_name = basename( $state['zip_file'] );

			// Same dedupe guard as the database upload above.
			$existing_zip_id = $drive->find_file_by_name( $zip_remote_name );
			if ( null !== $existing_zip_id ) {
				Logger::info( 'Google Drive: reusing existing files archive (already present): ' . $zip_remote_name );
				$state['googledrive_zip_file_id'] = $existing_zip_id;
				$state['zip_uploaded']            = true;
				$state['progress']                = $this->smooth_progress( (float) ( $zip_slot['end_pct'] ?? 100.0 ), $state['progress'] ?? 0 );
				$state['googledrive_complete']    = true;
				$state['phase']                   = __( 'Google Drive upload complete', 'backupease' );
				$this->save_state( $state );

				return $state;
			}

			$result = $drive->upload_file(
				$state['zip_file'],
				$zip_remote_name,
				[
					'progress_start' => $zip_slot['start_pct'] ?? 75.0,
					'progress_end'   => $zip_slot['end_pct'] ?? 100.0,
				]
			);

			if ( is_wp_error( $result ) ) {
				$upload_error = $result->get_error_message();
				Logger::error( 'Google Drive zip upload failed: ' . $upload_error );
				// Mark as failed but don't set ERROR status (non-fatal failure)
				$state['googledrive_failed'] = true;
				$state['googledrive_error']  = $upload_error;
				$this->save_state( $state );

				return $state;
			}

			// Save Google Drive file ID for later deletion
			if ( isset( $result['id'] ) ) {
				$state['googledrive_zip_file_id'] = $result['id'];
			}

			Logger::info( 'Google Drive upload complete: ' . basename( $state['zip_file'] ) );
			$state['zip_uploaded'] = true;
			// Advance to this slot's end.
			$state['progress'] = $this->smooth_progress( (float) ( $zip_slot['end_pct'] ?? 100.0 ), $state['progress'] ?? 0 );
		}
		
		// Mark Google Drive upload as complete
		$state['googledrive_complete'] = true;
		$state['phase']                = __( 'Google Drive upload complete', 'backupease' );
		
		$this->save_state( $state );
		
		return $state;
	}
	
	/**
	 * Build the upload slot map for the current backup.
	 *
	 * Each "slot" represents one file (db or zip) being sent to one remote destination.
	 * Local storage is excluded - files already exist there with no upload needed.
	 * Slots are ordered by destination (in the order listed in storage_destinations),
	 * and within each destination db comes before zip.
	 *
	 * The 25-point band (75–100 %) is divided evenly across all slots so that progress
	 * advances monotonically without ever jumping back.
	 *
	 * @param array $state Current backup state.
	 *
	 * @return array Indexed array of slots, each with keys: dest, file, start_pct, end_pct.
	 */
	private function build_upload_slot_map( array $state ): array {
		$destinations = $state['storage_destinations'] ?? [ 'local' ];
		$has_db       = ! empty( $state['db_file'] );
		$has_zip      = ! empty( $state['zip_file'] );

		$slots = [];
		foreach ( $destinations as $destination ) {
			if ( 'local' === $destination ) {
				continue;
			}
			if ( $has_db ) {
				$slots[] = [ 'dest' => $destination, 'file' => 'db' ];
			}
			if ( $has_zip ) {
				$slots[] = [ 'dest' => $destination, 'file' => 'zip' ];
			}
		}

		$n = count( $slots );
		if ( 0 === $n ) {
			return [];
		}

		foreach ( $slots as $i => $slot ) {
			$slots[ $i ]['start_pct'] = 75.0 + ( (float) $i / $n * 25.0 );
			$slots[ $i ]['end_pct']   = 75.0 + ( (float) ( $i + 1 ) / $n * 25.0 );
		}

		return $slots;
	}

	/**
	 * Find a specific upload slot from the slot map stored in state.
	 *
	 * @param array  $state       Current backup state.
	 * @param string $destination Destination slug (e.g. 'googledrive', 'ftp').
	 * @param string $file        File type: 'db' or 'zip'.
	 *
	 * @return array Slot with start_pct and end_pct. Falls back to 75/100 when not found.
	 */
	private function find_upload_slot( array $state, string $destination, string $file ): array {
		foreach ( $state['upload_slot_map'] ?? [] as $slot ) {
			if ( $slot['dest'] === $destination && $slot['file'] === $file ) {
				return $slot;
			}
		}

		return [
			'dest'      => $destination,
			'file'      => $file,
			'start_pct' => 75.0,
			'end_pct'   => 100.0,
		];
	}

	/**
	 * Clean up local files after upload
	 *
	 * @param array $state Current state
	 *
	 * @return void
	 */
	private function cleanup_after_upload( array $state ): void {
		$file_handler = FileHandler::get_instance();
		
		if ( ! empty( $state['db_file'] ) ) {
			$file_handler->delete_file( $state['db_file'] );
		}
		
		if ( ! empty( $state['zip_file'] ) ) {
			$file_handler->delete_file( $state['zip_file'] );
		}
	}
	
	/**
	 * Get current backup status
	 *
	 * @return array|null Current state or null
	 */
	public function get_backup_status(): ?array {
		$state = $this->get_state();
		
		if ( ! $state ) {
			return null;
		}
		
		// Detect a stale backup: if the process driving it was killed by the server (OOM,
		// max execution time, etc.) or - for the PHP chunked path - the browser tab that was
		// polling it closed or lost connection, without transitioning to an error state, the
		// backup will appear stuck forever. A backup that hasn't reported progress in 10
		// minutes is considered stale - but before marking as failed, check if the backup
		// actually completed. This applies to both WP-CLI and PHP chunked runs: the PHP
		// chunked path has no server-side driver of its own between requests, so a run that
		// stops being polled is exactly as stuck as a killed WP-CLI child.
		//
		// STATE_INITIALIZING must be in this list. The WP-CLI launch is fire-and-forget - the
		// shell reports success as soon as the subshell forks - so a child that dies during
		// WP-CLI bootstrap never writes state at all and the run sits at `initializing`
		// forever. start_backup() counts `initializing` as running, so that one dead run then
		// blocks every subsequent backup with "A backup is already in progress" until the
		// state file is deleted by hand.
		$running_statuses = self::get_running_statuses();
		if (
			in_array( $state['status'] ?? '', $running_statuses, true ) &&
			! empty( $state['last_updated_at'] ) &&
			( time() - (int) $state['last_updated_at'] ) > 600
		) {
			// Before marking as error, check if backup actually completed successfully
			if ( $this->check_if_backup_completed( $state ) ) {
				Logger::info( 'Stale backup recovered: backup files exist and appear valid' );
				$state = $this->finalize_recovered_backup( $state );
			} else {
				// This branch used to only rewrite the state file: no log line, no history
				// record, no notification. A schedule that died here therefore left nothing
				// behind but a stale backup-state.json, and the Activity Log showed the run
				// starting and then simply stopping. The cause is knowable from the state, so
				// name it rather than reporting "stopped unexpectedly".
				if ( $state['use_wpcli'] ?? false ) {
					$stale_error = __( 'The backup stopped reporting progress for over 10 minutes and was marked as failed. The WP-CLI background process was terminated by the server - usually an out-of-memory or process/time limit. See staging/wpcli-debug.log for the child process output.', 'backupease' );
				} elseif ( $state['self_driven'] ?? false ) {
					$stale_error = __( 'The backup stopped reporting progress for over 10 minutes and was marked as failed. It was running in PHP mode and advancing itself, so either the server stopped it part way through a step - usually an out-of-memory or time limit - or both of the things that keep it moving are blocked on this host: requests from the site to itself, and WP-Cron.', 'backupease' );
				} else {
					$stale_error = __( 'The backup stopped reporting progress for over 10 minutes and was marked as failed. In PHP mode a backup started from the browser only advances while the BackupEase page is open, so it stops when the tab is closed.', 'backupease' );
				}

				$state = $this->fail_backup( $state, $stale_error, 'execution (no progress for over 10 minutes)' );
			}
		} elseif (
			( $state['use_wpcli'] ?? false ) &&
			self::STATE_COMPLETE === ( $state['status'] ?? '' ) &&
			empty( $state['backup_history_id'] )
		) {
			// The WP-CLI process already marked itself complete, but the history record
			// (backupease_backup post) never got saved - e.g. a stale save-history.lock
			// blocked it. finalize_recovered_backup() is a no-op on state/progress here
			// (already complete) and simply retries saving the missing history record.
			Logger::info( 'Completed backup missing history record: retrying history save' );
			$state = $this->finalize_recovered_backup( $state );
		}

		return $state;
	}

	/**
	 * Check if a stale backup actually completed successfully
	 *
	 * When the monitoring PHP process is killed, the WP-CLI background process may continue
	 * and complete the backup. This method checks if the backup files exist and appear valid.
	 *
	 * @param array $state Current backup state
	 *
	 * @return bool True if backup appears to have completed successfully
	 */
	private function check_if_backup_completed( array $state ): bool {
		$include_db    = $state['include_db'] ?? true;
		$include_files = $state['include_files'] ?? true;
		$db_file       = $state['db_file'] ?? '';
		$zip_file      = $state['zip_file'] ?? '';

		// An included content type with no recorded file means nothing was produced -
		// which is exactly the shape of a run that died before it wrote any state.
		// Testing `! empty( $file )` instead would skip the whole block and fall through
		// to `return true`, finalizing a backup that has no files behind it.
		if ( $include_db && '' === $db_file ) {
			Logger::info( 'Backup recovery check: no database file was ever recorded' );
			return false;
		}

		if ( $include_files && '' === $zip_file ) {
			Logger::info( 'Backup recovery check: no archive file was ever recorded' );
			return false;
		}

		// Check database file if it was included
		if ( $include_db && ! empty( $db_file ) ) {
			if ( ! file_exists( $db_file ) ) {
				Logger::info( 'Backup recovery check: DB file does not exist: ' . $db_file );
				return false;
			}
			$db_size = filesize( $db_file );
			if ( $db_size < 1000 ) { // Less than 1KB is likely incomplete/corrupt
				Logger::info( 'Backup recovery check: DB file too small: ' . size_format( $db_size ) );
				return false;
			}
		}

		// Check zip file if it was included
		if ( $include_files && ! empty( $zip_file ) ) {
			if ( ! file_exists( $zip_file ) ) {
				Logger::info( 'Backup recovery check: ZIP file does not exist: ' . $zip_file );
				return false;
			}
			$zip_size = filesize( $zip_file );
			if ( $zip_size < 1000 ) { // Less than 1KB is likely incomplete
				Logger::info( 'Backup recovery check: ZIP file too small: ' . size_format( $zip_size ) );
				return false;
			}

			// Verify zip file integrity (quick check - just opening it)
			if ( class_exists( 'ZipArchive' ) ) {
				$zip = new \ZipArchive();
				$result = $zip->open( $zip_file, \ZipArchive::CHECKCONS );
				if ( true !== $result ) {
					Logger::info( 'Backup recovery check: ZIP file appears corrupt, error code: ' . $result );
					return false;
				}
				$zip->close();
			}
		}

		Logger::info( sprintf(
			'Backup recovery check: Files appear valid - DB: %s, ZIP: %s',
			$include_db ? size_format( filesize( $db_file ) ) : 'N/A',
			$include_files ? size_format( filesize( $zip_file ) ) : 'N/A'
		) );

		return true;
	}

	/**
	 * Finalize a recovered stale backup
	 *
	 * Marks the backup as complete and saves it to history.
	 *
	 * @param array $state Current backup state
	 *
	 * @return array Updated state
	 */
	private function finalize_recovered_backup( array $state ): array {
		$state['status']       = self::STATE_COMPLETE;
		$state['phase']        = __( 'Backup complete (recovered)', 'backupease' );
		$state['progress']     = 100;
		$state['completed_at'] = wp_date( 'Y-m-d H:i:s' );
		$state['files_done']   = $state['files_total'] ?? 0;

		// Mark local storage as complete (the files are already there)
		$storage_destinations = $state['storage_destinations'] ?? [ 'local' ];
		if ( in_array( 'local', $storage_destinations, true ) ) {
			$state['uploads_complete'] = array_unique( array_merge( $state['uploads_complete'] ?? [], [ 'local' ] ) );
		}

		$this->save_state( $state );

		// Save backup to history if not already saved
		if ( empty( $state['backup_history_id'] ) ) {
			$backup_id = BackupHistory::save_backup(
				[
					'started_at'          => $state['started_at'] ?? wp_date( 'Y-m-d H:i:s' ),
					'completed_at'        => $state['completed_at'],
					'method'              => ( $state['use_wpcli'] ?? false ) ? 'wpcli' : 'php',
					'trigger'             => $state['trigger'] ?? 'manual',
					'label'               => $state['label'] ?? '',
					'db_file'             => $state['db_file'] ?? '',
					'zip_file'            => $state['zip_file'] ?? '',
					'include_db'          => (bool) ( $state['include_db'] ?? true ),
					'include_files'       => (bool) ( $state['include_files'] ?? true ),
					'status'              => 'complete',
					'storage_locations'   => $state['uploads_complete'] ?? [ 'local' ],
					'failed_destinations' => $state['failed_destinations'] ?? [],
				]
			);

			$state['backup_history_id'] = $backup_id;
			$this->save_state( $state );

			Logger::info( 'Recovered backup saved to history, ID: ' . $backup_id );
		}

		return $state;
	}

	/**
	 * Record a terminal backup failure.
	 *
	 * The single choke point for every fatal failure. It writes a detailed ERROR line
	 * to the Activity Log, marks the state file terminal, saves a `failed` record so the
	 * run appears in the Backup Log table, and fires `backupease_backup_failed` so the
	 * notification email goes out.
	 *
	 * Guarded by a `failure_recorded` state flag: the upload, step and run_full_backup
	 * paths can each surface the same failure - process_upload_step() sets the error
	 * state and process_backup_step() then sees it, and run_full_backup() throws on the
	 * same state - and one run must not produce two emails or two history rows.
	 *
	 * A cancelled run gets the log line and the action but no history record; a backup
	 * the user stopped on purpose is not a failure worth listing.
	 *
	 * Public because the WP-CLI background worker (CLI\BackupCommand::run_background())
	 * fails outside this class and must report through the same choke point.
	 *
	 * @param array  $state   Backup state at the point of failure.
	 * @param string $error   Human-readable error message.
	 * @param string $context Short phase label for the log line (e.g. 'upload').
	 *
	 * @return array Updated state.
	 */
	public function fail_backup( array $state, string $error, string $context = '' ): array {
		if ( ! empty( $state['failure_recorded'] ) ) {
			return $state;
		}

		// Composed before the state is overwritten, so the log line reports the phase and
		// progress the run actually reached rather than the terminal 'Backup failed'.
		$log_line = $this->describe_failure( $state, $error, $context );

		$state['status']           = self::STATE_ERROR;
		$state['error']            = $error;
		$state['phase']            = __( 'Backup failed', 'backupease' );
		$state['completed_at']     = $state['completed_at'] ?? wp_date( 'Y-m-d H:i:s' );
		$state['failure_recorded'] = true;
		$this->save_state( $state );

		Logger::error( $log_line );

		if ( empty( $state['backup_history_id'] ) && empty( $state['cancelled'] ) ) {
			// Only reference artefacts that survive on disk. A path recorded for a file that
			// was never finished would make the row offer a download that cannot work, and
			// would add the partial file to the orphan scanner's keep-list.
			$db_file  = ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) ? $state['db_file'] : '';
			$zip_file = ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) ? $state['zip_file'] : '';

			$backup_id = BackupHistory::save_backup(
				[
					'started_at'          => $state['started_at'] ?? wp_date( 'Y-m-d H:i:s' ),
					'completed_at'        => $state['completed_at'],
					'method'              => ( $state['use_wpcli'] ?? false ) ? 'wpcli' : 'php',
					'trigger'             => $state['trigger'] ?? 'manual',
					'label'               => $state['label'] ?? '',
					'db_file'             => $db_file,
					'zip_file'            => $zip_file,
					'include_db'          => (bool) ( $state['include_db'] ?? true ),
					'include_files'       => (bool) ( $state['include_files'] ?? true ),
					'status'              => 'failed',
					'error'               => $error,
					'storage_locations'   => $state['uploads_complete'] ?? [],
					'failed_destinations' => $state['failed_destinations'] ?? [],
				]
			);

			if ( $backup_id ) {
				$state['backup_history_id'] = $backup_id;
				$this->save_state( $state );
			} else {
				Logger::warning( 'Failed backup could not be written to the Backup Log history.' );
			}
		}

		do_action( 'backupease_backup_failed', $error, $state );

		return $state;
	}

	/**
	 * Build the detailed ERROR line written for a failed backup.
	 *
	 * The Activity Log is the only record a user has of an unattended run, so the line
	 * names the trigger, the schedule, the phase reached, the execution mode, the
	 * destinations and which artefacts were produced - not just the error string.
	 *
	 * @param array  $state   Backup state at the point of failure.
	 * @param string $error   Human-readable error message.
	 * @param string $context Short phase label supplied by the caller.
	 *
	 * @return string
	 */
	private function describe_failure( array $state, string $error, string $context ): string {
		$trigger = mb_strtoupper( (string) ( $state['trigger'] ?? 'manual' ) );

		if ( ! empty( $state['schedule_id'] ) ) {
			$trigger .= ' [' . $state['schedule_id'] . ']';
		}

		$parts = [
			sprintf(
				'%s backup FAILED%s: %s',
				$trigger,
				'' !== $context ? ' during ' . $context : '',
				$error
			),
			'Phase: ' . (string) ( $state['phase'] ?? 'unknown' ),
			'Progress: ' . (int) ( $state['progress'] ?? 0 ) . '%',
			'Mode: ' . ( ( $state['use_wpcli'] ?? false ) ? 'WP-CLI' : 'PHP' ),
			'Started: ' . (string) ( $state['started_at'] ?? 'unknown' ),
			'Destinations: ' . implode( ', ', (array) ( $state['storage_destinations'] ?? [] ) ),
		];

		if ( $state['include_db'] ?? true ) {
			$parts[] = 'DB file: ' . $this->describe_artifact( (string) ( $state['db_file'] ?? '' ) );
		}

		if ( $state['include_files'] ?? true ) {
			$parts[] = 'Archive: ' . $this->describe_artifact( (string) ( $state['zip_file'] ?? '' ) );
		}

		if ( ! empty( $state['uploads_complete'] ) ) {
			$parts[] = 'Uploaded to: ' . implode( ', ', (array) $state['uploads_complete'] );
		}

		// Per-destination reasons. The aggregate message only names the slugs, but each
		// provider records its own error under "{slug}_error" - that is the actionable part
		// (an expired token, a quota, a refused connection).
		if ( ! empty( $state['failed_destinations'] ) ) {
			$reasons = [];
			foreach ( (array) $state['failed_destinations'] as $slug ) {
				$reasons[] = $slug . ' - ' . (string) ( $state[ $slug . '_error' ] ?? __( 'unknown error', 'backupease' ) );
			}
			$parts[] = 'Destination errors: ' . implode( '; ', $reasons );
		}

		// Collapse any newline a provider's error string carried in - the Activity Log is
		// one entry per line, and a wrapped message reads as several truncated entries.
		return trim( (string) preg_replace( '/\s*[\r\n]+\s*/', ' ', implode( ' | ', $parts ) ) );
	}

	/**
	 * Describe a backup artefact for the failure log line.
	 *
	 * @param string $path Absolute path recorded in state, possibly empty.
	 *
	 * @return string
	 */
	private function describe_artifact( string $path ): string {
		if ( '' === $path ) {
			return 'never created';
		}

		if ( ! file_exists( $path ) ) {
			return basename( $path ) . ' (missing)';
		}

		return basename( $path ) . ' (' . size_format( (int) filesize( $path ) ) . ')';
	}

	/**
	 * Check if WP-CLI is available
	 *
	 * @return bool True if WP-CLI is available
	 */
	private function is_wpcli_available(): bool {
		$settings = Plugin::get_settings();
		
		return (bool) ( $settings['wpcli_enabled'] ?? false );
	}
	
	/**
	 * Statuses that mean a run is still in flight.
	 *
	 * @return array<int, string> Status values.
	 */
	public static function get_running_statuses(): array {
		return [ self::STATE_INITIALIZING, self::STATE_DUMPING_DB, self::STATE_ZIPPING, self::STATE_UPLOADING ];
	}

	/**
	 * Whether a backup is running right now.
	 *
	 * Reads the raw state rather than get_backup_status(), so asking the question
	 * never has the side effect of resolving a stale run to a terminal status.
	 *
	 * @return bool True while a run is in flight.
	 */
	public static function is_backup_running(): bool {
		$state = self::get_instance()->get_state();

		if ( ! is_array( $state ) || ! empty( $state['cancelled'] ) ) {
			return false;
		}

		return in_array( $state['status'] ?? '', self::get_running_statuses(), true );
	}

	/**
	 * Get backup state from JSON file
	 *
	 * Uses a shared lock so concurrent readers never see a partial write from save_state().
	 *
	 * @return array|null State array or null if not found
	 */
	public function get_state(): ?array {
		// Try up to twice: a torn read concurrent with save_state() yields invalid JSON,
		// so on a decode failure we re-read once (the writer will have finished by then).
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			clearstatcache( true, $this->state_file );
			if ( ! file_exists( $this->state_file ) ) {
				return null;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = fopen( $this->state_file, 'rb' );
			if ( false === $handle ) {
				return null;
			}

			// Acquire a *blocking* shared lock so we wait for an in-progress LOCK_EX write
			// to finish instead of reading a half-written file. flock() is unavailable on
			// some NFS/shared-hosting stacks - it returns false there and we degrade to an
			// un-locked read (covered by the decode-retry below).
			$locked = flock( $handle, LOCK_SH );

			$json = '';
			while ( ! feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$json .= fread( $handle, 8192 );
			}

			if ( $locked ) {
				flock( $handle, LOCK_UN );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );

			if ( '' === $json ) {
				return null;
			}

			$state = json_decode( $json, true );
			if ( is_array( $state ) ) {
				return $state;
			}
		}

		return null;
	}
	
	/**
	 * Whether the current backup has been flagged for cancellation.
	 *
	 * @return bool True if a cancel request has been recorded on disk.
	 */
	public function is_cancelled(): bool {
		$state = $this->get_state();

		return is_array( $state ) && ! empty( $state['cancelled'] );
	}

	/**
	 * Get staging directory path
	 *
	 * @return string Absolute path to the staging directory
	 */
	public function get_staging_dir(): string {
		return $this->staging_dir;
	}
	
	/**
	 * Save backup state to JSON file
	 *
	 * @param array $state State to save
	 *
	 * @return bool True on success, false on failure
	 */
	public function save_state( array $state ): bool {
		// Ensure staging directory exists with .htaccess / index.php protection files
		if ( ! file_exists( $this->staging_dir ) ) {
			FileHandler::get_instance()->create_staging_dir();
		}

		// Read the current on-disk state once, shared by the sticky-cancellation guard
		// and the monotonic files_done clamp below.
		clearstatcache( true, $this->state_file );
		$existing = file_exists( $this->state_file ) ? $this->get_state() : null;

		// Sticky-cancellation guard.
		//
		// The WP-CLI background worker keeps an in-memory copy of the state and
		// writes it back every few seconds to report progress. If a cancel request
		// lands (cancel_backup() sets cancelled=true on disk) between the worker's
		// read and its next progress write, that stale write would erase the flag
		// and the backup would keep running. If the on-disk state is already
		// cancelled and the incoming write is not, carry the terminal fields
		// forward so the flag can never be clobbered by a progress update.
		//
		// Starting a new backup deletes the state file first (cleanup_state_files()),
		// so a fresh run is never blocked by a previous cancellation.
		if ( empty( $state['cancelled'] ) && is_array( $existing ) && ! empty( $existing['cancelled'] ) ) {
			$state['cancelled'] = true;
			$state['status']    = self::STATE_ERROR;
			$state['error']     = $existing['error'] ?? __( 'Backup cancelled by user', 'backupease' );
			$state['phase']     = $existing['phase'] ?? __( 'Backup cancelled', 'backupease' );
		}

		// Monotonic archived-file counter: within a run it may only climb, and it never
		// exceeds files_total. Guards against a divergent estimator or a frozen upload
		// phase ever moving the "X / Y files" counter backwards.
		if ( isset( $state['files_done'] ) && is_array( $existing ) && isset( $existing['files_done'] ) ) {
			$state['files_done'] = max( (int) $state['files_done'], (int) $existing['files_done'] );
		}
		if ( isset( $state['files_done'], $state['files_total'] ) && (int) $state['files_total'] > 0 ) {
			$state['files_done'] = min( (int) $state['files_done'], (int) $state['files_total'] );
		}

		// Record the write timestamp so get_backup_status() can detect a stale WP-CLI process
		$state['last_updated_at'] = time();

		$json = wp_json_encode( $state, JSON_PRETTY_PRINT );
		if ( false === $json ) {
			return false;
		}

		// LOCK_EX prevents concurrent WP-CLI and AJAX writes from interleaving
		return false !== file_put_contents( $this->state_file, $json, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}
	
	/**
	 * Clean up state files and temporary backup files
	 *
	 * @return void
	 */
	private function cleanup_state_files(): void {
		$state = $this->get_state();
		if ( ! $state ) {
			return;
		}

		// Only delete backup files for failed or cancelled backups.
		// Completed backups have their files saved to history and must be preserved.
		$is_completed = self::STATE_COMPLETE === ( $state['status'] ?? '' )
			&& empty( $state['cancelled'] );

		if ( ! $is_completed ) {
			// Delete temporary database file
			if ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) {
				wp_delete_file( $state['db_file'] );
				if ( file_exists( $state['db_file'] ) ) {
					Logger::warning( 'Failed to delete stale database file: ' . $state['db_file'] );
				}
			}

			// Delete temporary zip file
			if ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) {
				wp_delete_file( $state['zip_file'] );
				if ( file_exists( $state['zip_file'] ) ) {
					Logger::warning( 'Failed to delete stale zip file: ' . $state['zip_file'] );
				}
			}
		}

		// Always delete the state file itself
		if ( file_exists( $this->state_file ) ) {
			wp_delete_file( $this->state_file );
			if ( file_exists( $this->state_file ) ) {
				// Try again after a brief delay
				usleep( 100000 ); // 100ms
				wp_delete_file( $this->state_file );
				if ( file_exists( $this->state_file ) ) {
					Logger::warning( 'Failed to delete stale state file: ' . $this->state_file );
				}
			}
		}
	}
	
	/**
	 * Cancel the current backup
	 *
	 * @return array Success message
	 */
	public function cancel_backup(): array {
		$state = $this->get_state();
		
		if ( ! $state ) {
			return [
				'message' => __( 'No active backup to cancel', 'backupease' ),
			];
		}
		
		// Mark the state as cancelled instead of deleting immediately, for both WP-CLI and
		// PHP-mode backups. Whichever process is actually driving the backup - the WP-CLI
		// background process, the long-running run_full_backup() request, or the chunked
		// process_backup_step() fallback - checks this flag at its own checkpoints and
		// terminates gracefully, cleaning up its own db/zip files and state itself. Deleting
		// files/state here immediately raced against that process: it would read stale
		// in-memory state (still holding the old file paths) after our deletion and call
		// save_state() again, recreating the files and continuing the backup unaffected.
		$is_wpcli           = $state['use_wpcli'] ?? false;
		$state['status']    = self::STATE_ERROR;
		$state['error']     = 'Backup cancelled by user';
		$state['cancelled'] = true;
		$this->save_state( $state );

		Logger::info( 'Backup marked as cancelled (' . ( $is_wpcli ? 'WP-CLI' : 'PHP' ) . ' mode). Active process will terminate at its next checkpoint.' );

		return [
			'message'   => __( 'Backup cancellation requested. It will stop at its next checkpoint.', 'backupease' ),
			'method'    => $is_wpcli ? 'wpcli' : 'php',
			'cancelled' => true,
		];
	}
	
	/**
	 * Get aggressiveness settings (batch sizes, delays, chunk sizes)
	 *
	 * @return array Aggressiveness configuration
	 */
	public function get_aggressiveness_config(): array {
		$settings       = Plugin::get_settings();
		$aggressiveness = $settings['aggressiveness'] ?? 'medium';
		
		$configs = [
			'low'    => [
				'db_batch_size'      => 500,   // Rows per DB query
				'zip_batch_size'     => 100,   // Files per zip operation
				'upload_chunk_size'  => 2097152, // 2MB chunks
				'ajax_delay'         => 2000,  // 2 seconds between AJAX calls
				'max_execution_time' => 10,    // Max 10 seconds per AJAX call
			],
			'medium' => [
				'db_batch_size'      => 1000,
				'zip_batch_size'     => 500,
				'upload_chunk_size'  => 5242880, // 5MB chunks
				'ajax_delay'         => 1000,  // 1 second
				'max_execution_time' => 20,    // 20 seconds
			],
			'high'   => [
				'db_batch_size'      => 2000,
				'zip_batch_size'     => 1000,
				'upload_chunk_size'  => 10485760, // 10MB chunks
				'ajax_delay'         => 500,   // 0.5 seconds
				'max_execution_time' => 30,    // 30 seconds
			],
		];
		
		return $configs[ $aggressiveness ] ?? $configs['medium'];
	}
	
	/**
	 * Smooth progress to prevent large jumps and backwards movement
	 *
	 * @param float $new_progress New calculated progress value
	 * @param float $current_progress Current progress value
	 * @param float $max_jump Maximum allowed progress jump (default: 20%)
	 *
	 * @return float Smoothed progress value
	 */
	private function smooth_progress( float $new_progress, float $current_progress, float $max_jump = 20.0 ): float {
		// Ensure progress never goes backwards
		if ( $new_progress < $current_progress ) {
			return $current_progress;
		}
		
		// Prevent jumps larger than max_jump at once
		if ( $new_progress > $current_progress + $max_jump ) {
			return $current_progress + $max_jump;
		}
		
		// Ensure progress stays within 0-100 range
		return min( 100, max( 0, $new_progress ) );
	}
	
	/**
	 * Clean up temporary files and state
	 *
	 * @return bool True on success
	 */
	public function cleanup(): bool {
		// Delete state file
		if ( file_exists( $this->state_file ) ) {
			wp_delete_file( $this->state_file );
		}
		
		// Remove orphaned temporary .sql and .zip files from staging directory
		FileHandler::get_instance()->cleanup_staging( false );
		
		return true;
	}
}