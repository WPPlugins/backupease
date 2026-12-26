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
	 * Name of the lock file that serialises starting a backup, in the staging directory.
	 */
	public const START_LOCK_NAME = 'start-backup.lock';

	/**
	 * Name of the lock file that lets only one process run a backup's completion work.
	 */
	private const COMPLETION_LOCK_NAME = 'completion.lock';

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
	 * Code carried by the exception of a cancelled run.
	 *
	 * A cancellation is recognised by this code and never by the words of its message. The
	 * message is translated, so looking for "cancelled" in it only ever worked in English.
	 */
	const CANCEL_CODE = 49001;

	/**
	 * Codes of the errors the dump and archive builders and the storage providers return when
	 * the user stops a run, as opposed to a genuine failure.
	 */
	const CANCEL_ERROR_CODES = [
		'db_dump_cancelled',
		'wpcli_cancelled',
		'zip_cancelled',
		'archive_cancelled',
		'zstd_cancelled',
		'backupease_upload_cancelled',
	];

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
		$lock = $this->acquire_start_lock();
		if ( false === $lock ) {
			return new WP_Error( 'backup_running', __( 'A backup is already in progress', 'backupease' ) );
		}

		$initial_state = $this->prepare_backup( $storage_destinations, $include_db, $include_files, $trigger, $label, $options );

		$this->release_start_lock( $lock );

		if ( is_wp_error( $initial_state ) ) {
			return $initial_state;
		}

		if ( $initial_state['use_wpcli'] ) {
			return $this->start_wpcli_backup();
		}

		return $this->start_php_backup();
	}

	/**
	 * Take the lock that serialises starting a backup.
	 *
	 * @return resource|true|false A handle to release, true when locking is not possible on
	 *                             this host (the start then goes ahead unguarded, as before),
	 *                             or false when another start holds the lock.
	 */
	private function acquire_start_lock() {
		if ( ! function_exists( 'flock' ) ) {
			return true;
		}

		FileHandler::get_instance()->create_staging_dir();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $this->staging_dir . '/' . self::START_LOCK_NAME, 'c' );
		if ( ! $handle ) {
			return true;
		}

		$would_block = 0;
		if ( ! flock( $handle, LOCK_EX | LOCK_NB, $would_block ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );

			if ( ! $would_block ) {
				return true;
			}

			Logger::info( 'Backup start skipped: another start is in progress' );

			return false;
		}

		return $handle;
	}

	/**
	 * Release the lock taken by acquire_start_lock().
	 *
	 * @param resource|true $lock Value returned by acquire_start_lock().
	 *
	 * @return void
	 */
	private function release_start_lock( $lock ): void {
		if ( is_resource( $lock ) ) {
			flock( $lock, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $lock );
		}
	}

	/**
	 * Check a backup may start, settle any previous run and write the new run's state.
	 *
	 * @param array  $storage_destinations Destinations.
	 * @param bool   $include_db           Include the database.
	 * @param bool   $include_files        Include the files.
	 * @param string $trigger              What started it.
	 * @param string $label                Label.
	 * @param array  $options              Options, as for start_backup().
	 *
	 * @return array|WP_Error The state that was written, or the reason the backup cannot start.
	 */
	private function prepare_backup( array $storage_destinations, bool $include_db, bool $include_files, string $trigger, string $label, array $options ) {
		$current_state = $this->get_backup_status();
		if ( $current_state ) {
			$running_statuses = self::get_running_statuses();
			if ( in_array( $current_state['status'], $running_statuses, true ) && ! ( $current_state['cancelled'] ?? false ) ) {
				return new WP_Error( 'backup_running', __( 'A backup is already in progress', 'backupease' ) );
			}
			
			if ( ( self::STATE_ERROR === $current_state['status'] || self::STATE_COMPLETE === $current_state['status'] ) || ( $current_state['cancelled'] ?? false ) ) {
				$this->cleanup_state_files();
			}
		}
		
		if ( \BackupEase\Restore\RestoreEngine::is_restore_running() ) {
			return new WP_Error( 'restore_running', __( 'A restore is in progress. Please wait until it finishes.', 'backupease' ) );
		}

		$can_start = apply_filters( 'backupease_can_start_backup', true );
		if ( ! $can_start ) {
			return new WP_Error( 'backup_blocked', __( 'A migration is currently in progress. Please wait until it completes.', 'backupease' ) );
		}
		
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
		
		$file_handler = FileHandler::get_instance();
		$settings     = Plugin::get_settings();

		$default_exclusions = Features\Exclusions::get_instance()->get_default_exclusions();
		if ( array_key_exists( 'exclusions', $options ) ) {
			$exclusions = array_merge( $default_exclusions, (array) $options['exclusions'] );
		} else {
			$exclusions = array_merge( $default_exclusions, (array) ( $settings['exclusions'] ?? [] ) );
		}
		$exclusions = array_values( array_unique( $exclusions ) );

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
			$space_check = $this->check_space_after_retention(
				static function () use ( $file_handler, $required_bytes ) {
					return $file_handler->check_disk_space( $required_bytes );
				},
				$trigger,
				isset( $options['schedule_id'] ) ? (string) $options['schedule_id'] : ''
			);
			if ( is_wp_error( $space_check ) ) {
				return $space_check;
			}
		}
		
		$initial_state = [
			'status'               => self::STATE_INITIALIZING,
			'progress'             => 0,
			'phase'                => Msg::t( static fn() => __( 'Initializing backup...', 'backupease' ) ),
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

		if ( ! empty( $options['skipped_destinations'] ) ) {
			$initial_state['failed_destinations'] = array_keys( (array) $options['skipped_destinations'] );

			foreach ( (array) $options['skipped_destinations'] as $slug => $reason ) {
				$initial_state[ $slug . '_error' ] = (string) $reason;
			}
		}

		$this->save_state( $initial_state );

		return $initial_state;
	}

	/**
	 * Check the free disk space, and when it is short apply the local retention rule and check again.
	 *
	 * Old local copies that retention never removed can be what fills the disk, and
	 * refusing every backup then means the site can never free that space by itself.
	 * Only this run's own source is cleaned, its newest backup is always kept, and a
	 * source whose local rule is off loses nothing.
	 *
	 * @param callable $check       Runs the check: true, or a WP_Error when space is short.
	 * @param string   $trigger     What started the run.
	 * @param string   $schedule_id Schedule of the run, or ''.
	 *
	 * @return true|WP_Error
	 */
	private function check_space_after_retention( callable $check, string $trigger, string $schedule_id ) {
		$result = $check();

		if ( ! is_wp_error( $result ) ) {
			return $result;
		}

		Logger::warning( 'Disk space check failed: ' . $result->get_error_message() );

		$cleanup = BackupHistory::cleanup_backups_by_provider(
			'local',
			[
				'trigger'     => $trigger,
				'schedule_id' => $schedule_id,
				'keep_newest' => true,
			]
		);

		if ( empty( $cleanup['deleted'] ) ) {
			return $result;
		}

		Logger::info( sprintf( 'Local retention removed %d old backup(s) to make room. Checking the disk space again.', (int) $cleanup['deleted'] ) );

		$result = $check();

		if ( is_wp_error( $result ) ) {
			Logger::warning( 'Disk space check failed again: ' . $result->get_error_message() );
		}

		return $result;
	}

	/**
	 * Start backup using WP-CLI (background process)
	 *
	 * @return array|WP_Error Backup start confirmation, or the error raised by the
	 *                        PHP fallback this defers to when the launch fails.
	 */
	private function start_wpcli_backup() {
		$state             = $this->get_state();
		$state['phase']    = Msg::t( static fn() => __( 'Starting WP-CLI background process...', 'backupease' ) );
		$state['progress'] = 5;
		$this->save_state( $state );
		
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

		$php_cli = Plugin::php_cli_for_launch( (string) Plugin::get_settings( 'php_cli_path' ) );
		if ( empty( $php_cli ) ) {
			Logger::warning( 'No PHP CLI binary found. Falling back to PHP mode.' );
			$state['use_wpcli'] = false;
			$this->save_state( $state );

			return $this->start_php_backup();
		}
		
		if ( ! file_exists( $this->staging_dir ) ) {
			wp_mkdir_p( $this->staging_dir );
		}
		
		$log_file = $this->staging_dir . '/wpcli-debug.log';
		
		$is_windows = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) );

		$wp_root = untrailingslashit( ABSPATH );

		if ( $is_windows ) {
			$command = sprintf(
				'%s %s backupease run_background --path=%s --skip-themes --allow-root',
				escapeshellarg( $php_cli ),
				escapeshellarg( $wpcli_path ),
				escapeshellarg( ABSPATH )
			);
		} else {
			$command = sprintf(
				'cd %s && ($(command -v setsid || command -v nohup) %s %s backupease run_background --path=%s --skip-themes --allow-root >> %s 2>&1 &) && echo backupease_bg_launched',
				escapeshellarg( $wp_root ),
				escapeshellarg( $php_cli ),
				escapeshellarg( $wpcli_path ),
				escapeshellarg( ABSPATH ),
				escapeshellarg( $log_file )
			);
		}
		
		Logger::info( 'Launching WP-CLI background process' );
		
		$log_handle = fopen( $log_file, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $log_handle ) {
			$log_handle = null;
			Logger::warning( 'WP-CLI debug log could not be opened: ' . $log_file );
		}

		$pre_log = sprintf(
			"[%s] BackupEase: Executing command: %s\n",
			wp_date( 'Y-m-d H:i:s' ),
			$command
		);
		if ( $log_handle ) {
			fwrite( $log_handle, $pre_log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fflush( $log_handle );
		}

		if ( ! $is_windows && $log_handle ) {
			fclose( $log_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$log_handle = null;
		}

		if ( $is_windows ) {
			$exec_result = null;

			if ( function_exists( 'proc_open' ) ) {
				$descriptorspec = [
					0 => [ 'file', 'nul', 'r' ],
					1 => $log_handle ? $log_handle : [ 'file', $log_file, 'a' ],
					2 => $log_handle ? $log_handle : [ 'file', $log_file, 'a' ],
				];

				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open,Generic.PHP.ForbiddenFunctions.Found
				$proc = proc_open( $command, $descriptorspec, $pipes, $wp_root, null, [ 'bypass_shell' => true ] );

				if ( is_resource( $proc ) ) {
					Logger::info( 'WP-CLI launched via detached proc_open' );
					$exec_result = '';
				}
			}
		} else {
			$exec_result = function_exists( 'shell_exec' ) ? shell_exec( $command ) : null;
		}

		$post_log = sprintf(
			"[%s] BackupEase: launch returned: %s\n",
			wp_date( 'Y-m-d H:i:s' ),
			( null === $exec_result ) ? 'NULL (exec failed, disabled, or unavailable)' : 'string(len=' . strlen( $exec_result ) . ')'
		);
		if ( $log_handle ) {
			fwrite( $log_handle, $post_log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fflush( $log_handle );
		} elseif ( false === file_put_contents( $log_file, $post_log, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			Logger::warning( 'WP-CLI debug log write failed: ' . $log_file );
		}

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
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open,Generic.PHP.ForbiddenFunctions.Found
			$proc           = proc_open( 'sh -c ' . escapeshellarg( $bg_cmd . ' &' ), $descriptorspec, $pipes, $wp_root );
			if ( is_resource( $proc ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $pipes[0] );
				proc_close( $proc );
				Logger::info( 'WP-CLI launched via proc_open fallback' );
				$exec_result = '';
			}
		}
		
		if ( null === $exec_result ) {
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
		$state         = $this->get_state();
		$include_db    = $state['include_db'] ?? true;
		$include_files = $state['include_files'] ?? true;
		
		if ( $include_db ) {
			$state['status'] = self::STATE_DUMPING_DB;
			$state['phase']  = Msg::t( static fn() => __( 'Preparing database backup...', 'backupease' ) );
		} elseif ( $include_files ) {
			$state['status'] = self::STATE_ZIPPING;
			$state['phase']  = Msg::t( static fn() => __( 'Preparing file archive...', 'backupease' ) );
		} else {
			$state['status'] = self::STATE_UPLOADING;
			$state['phase']  = Msg::t( static fn() => __( 'Preparing upload...', 'backupease' ) );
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
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, consumed here; matches spawn_cron() pattern.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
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
				Msg::t( static fn() => __( 'The backup stopped making progress and was given up on to avoid running for ever. The log lines above show which stage it was on when it stalled.', 'backupease' ) ),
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
			if ( $include_db ) {
				$fresh = $this->get_state();
				if ( $fresh && ( $fresh['cancelled'] ?? false ) ) {
					throw self::cancel_exception();
				}

				$state['status']   = self::STATE_DUMPING_DB;
				$state['phase']    = Msg::t( static fn() => __( 'Dumping database...', 'backupease' ) );
				$state['progress'] = 5;
				$this->save_state( $state );

				$dumper  = new Backup\DatabaseDumper();
				$db_file = $this->staging_dir . '/database-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '-' . Paths::get_random_suffix() . '.sql';
				$result  = $dumper->start_dump( $db_file, true );

				if ( is_wp_error( $result ) ) {
					throw self::exception_from_error( $result );
				}

				$result = $dumper->process_all( $this, $state );

				if ( is_wp_error( $result ) ) {
					throw self::exception_from_error( $result );
				}

				Logger::info( 'Database dump complete' );
				$state['db_file']        = $db_file;
				$state['db_bytes']       = file_exists( $db_file ) ? (int) @filesize( $db_file ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$state['db_tables_done'] = (int) ( $state['db_tables_total'] ?? 0 );
				$state['progress']       = 35;
				$this->save_state( $state );
			}

			if ( $include_files ) {
				$fresh = $this->get_state();
				if ( $fresh && ( $fresh['cancelled'] ?? false ) ) {
					throw self::cancel_exception();
				}

				$state['status']   = self::STATE_ZIPPING;
				$state['phase']    = Msg::t( static fn() => __( 'Creating files archive...', 'backupease' ) );
				$state['progress'] = 35;
				$this->save_state( $state );

				$settings = Plugin::get_settings();
				$exclusions = $state['exclusions'] ?? ( $settings['exclusions'] ?? [] );

				/** @var Backup\CompressionInterface $builder */
				$builder  = apply_filters( 'backupease_make_archive_builder', new Backup\ArchiveBuilder(), $settings );
				$zip_file = $this->staging_dir . '/files-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '-' . Paths::get_random_suffix() . '.' . $builder->get_archive_extension();

				$state['zip_file'] = $zip_file;
				$this->save_state( $state );

				$result = $builder->start_archive( $zip_file, ABSPATH, $exclusions );

				if ( is_wp_error( $result ) ) {
					throw self::exception_from_error( $result );
				}

				if ( $builder->needs_chunked_processing() ) {
					$result = $builder->process_all( $this, $state );

					if ( is_wp_error( $result ) ) {
						throw self::exception_from_error( $result );
					}
				} else {
					$refreshed = $this->get_state();
					if ( $refreshed ) {
						$state = $refreshed;
					}
				}

				Logger::info( 'File archive complete: ' . basename( $zip_file ) );

				$verify_result = $builder->verify_archive();
				if ( is_wp_error( $verify_result ) ) {
					Logger::error( 'Archive verification failed: ' . $verify_result->get_error_message() );
					throw new \Exception(
						Msg::t(
							/* translators: %s: error message */
							static fn() => __( 'Archive verification failed: %s', 'backupease' ),
							$verify_result->get_error_message()
						)
					);
				}
				Logger::info( 'Archive verification passed' );

				$state['progress'] = 75;
				$this->save_state( $state );
			}

			$fresh = $this->get_state();
			if ( $fresh && ( $fresh['cancelled'] ?? false ) ) {
				throw self::cancel_exception();
			}

			$state['status']   = self::STATE_UPLOADING;
			$state['phase']    = Msg::t( static fn() => __( 'Starting uploads...', 'backupease' ) );
			$state['progress'] = 75;
			$this->save_state( $state );

			$max_upload_iterations = 50;
			$upload_iteration      = 0;

			while ( $upload_iteration < $max_upload_iterations ) {
				$state = $this->process_upload_step( $state );

				if ( self::STATE_COMPLETE === ( $state['status'] ?? '' ) ) {
					break;
				}

				if ( self::STATE_ERROR === ( $state['status'] ?? '' ) ) {
					throw new \Exception( $state['error'] ?? Msg::t( static fn() => __( 'Upload failed', 'backupease' ) ) );
				}

				$fresh = $this->get_state();
				if ( $fresh && ( $fresh['cancelled'] ?? false ) ) {
					throw self::cancel_exception();
				}

				$upload_iteration++;
			}

			return $state;
		} catch ( \Exception $e ) {
			$is_cancelled = self::is_cancel_exception( $e );

			$message = $is_cancelled ? self::cancel_message() : $e->getMessage();

			if ( $is_cancelled ) {
				$state['cancelled'] = true;
				if ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) {
					wp_delete_file( $state['db_file'] );
				}
				if ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) {
					wp_delete_file( $state['zip_file'] );
				}
			}

			$this->fail_backup( $state, $message, $is_cancelled ? 'cancellation' : 'execution' );

			return new WP_Error( 'full_backup_failed', $message );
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

		if ( $state['cancelled'] ?? false ) {
			if ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) {
				wp_delete_file( $state['db_file'] );
			}
			if ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) {
				wp_delete_file( $state['zip_file'] );
			}

			$state['status'] = self::STATE_ERROR;
			$state['error']  = self::cancel_message();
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
		
		if ( is_array( $result ) && self::STATE_ERROR === ( $result['status'] ?? '' ) ) {
			$result = $this->fail_backup( $result, (string) ( $result['error'] ?? Msg::t( static fn() => __( 'Backup failed', 'backupease' ) ) ), '' );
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
		
		if ( ! empty( $state['dumper_state'] ) ) {
			$dumper->restore_state( $state['dumper_state'] );
		} else {
			$db_file = $this->staging_dir . '/database-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '-' . Paths::get_random_suffix() . '.sql';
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
			$state['db_tables_total']    = $dumper->get_table_count();
			$state['db_tables_excluded'] = $dumper->get_excluded_applied();
			$state['db_tables_done']     = 0;
		}
		
		$result = $dumper->process_chunk();
		
		if ( is_wp_error( $result ) ) {
			Logger::error( 'Database dump failed: ' . $result->get_error_message() );
			$state['status'] = self::STATE_ERROR;
			$state['error']  = $result->get_error_message();
		} elseif ( ! empty( $result['complete'] ) ) {
			Logger::info( 'Database dump complete' );
			unset( $state['dumper_state'] );
			$state['db_bytes']       = ! empty( $state['db_file'] ) && file_exists( $state['db_file'] )
				? (int) @filesize( $state['db_file'] ) // phpcs:ignore WordPress.PHP.NoSilencedErrors
				: 0;
			$state['db_tables_done'] = (int) ( $state['db_tables_total'] ?? 0 );
			$state['progress']       = $this->smooth_progress( 35, $state['progress'] ?? 0 );
			$this->save_state( $state );

			if ( $state['include_files'] ?? true ) {
				$state['status'] = self::STATE_ZIPPING;
				$state['phase']  = Msg::t( static fn() => __( 'Starting file archive...', 'backupease' ) );
			} else {
				$state['status']   = self::STATE_UPLOADING;
				$state['phase']    = Msg::t( static fn() => __( 'Starting upload...', 'backupease' ) );
				$state['progress'] = $this->smooth_progress( 75, $state['progress'] ?? 0 );
			}
		} else {
			$state['phase']          = $result['message'] ?? Msg::t( static fn() => __( 'Exporting database…', 'backupease' ) );
			$state['progress']       = $this->smooth_progress( 5 + ( $result['progress'] * 0.3 ), $state['progress'] ?? 0 );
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

		if ( ! empty( $state['builder_state'] ) ) {
			$builder->restore_state( $state['builder_state'] );
		} else {
			$zip_file = $this->staging_dir . '/files-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '-' . Paths::get_random_suffix() . '.' . $builder->get_archive_extension();
			$exclusions = $state['exclusions'] ?? ( $settings['exclusions'] ?? [] );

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
		
		$result = $builder->process_chunk();
		
		if ( is_wp_error( $result ) ) {
			Logger::error( 'File archive failed: ' . $result->get_error_message() );
			$state['status'] = self::STATE_ERROR;
			$state['error']  = $result->get_error_message();
		} elseif ( ! empty( $result['complete'] ) ) {
			Logger::info( sprintf( 'File archive complete. Files: %d', $result['files_total'] ?? 0 ) );

			$verify_result = $builder->verify_archive();
			if ( is_wp_error( $verify_result ) ) {
				Logger::error( 'Archive verification failed: ' . $verify_result->get_error_message() );
				$state['status'] = self::STATE_ERROR;
				$state['error']  = Msg::t(
					/* translators: %s: error message */
					static fn() => __( 'Archive verification failed: %s', 'backupease' ),
					$verify_result->get_error_message()
				);

				return $state;
			}
			Logger::info( 'Archive verification passed' );

			$state['status']      = self::STATE_UPLOADING;
			$state['phase']       = Msg::t( static fn() => __( 'Starting upload...', 'backupease' ) );
			$state['progress']    = $this->smooth_progress( 75, $state['progress'] ?? 0 );
			$state['files_total'] = $result['files_total'] ?? 0;
			$state['files_done']  = $result['files_processed'] ?? 0;
			unset( $state['builder_state'] );
		} else {
			$state['phase']         = $result['message'] ?? Msg::t( static fn() => __( 'Creating archive...', 'backupease' ) );
			$state['progress']      = $this->smooth_progress( 35 + ( $result['progress'] * 0.4 ), $state['progress'] ?? 0 );
			$state['files_total']   = $result['files_total'] ?? 0;
			$state['files_done']    = $result['files_processed'] ?? 0;
			$state['builder_state'] = $builder->get_state();
		}
		
		$this->save_state( $state );
		
		return $state;
	}
	
	/**
	 * The last line of a finished backup: plain when every destination worked, and
	 * naming the destinations that did not when some failed.
	 *
	 * @param string[] $failed Slugs of the destinations whose upload failed.
	 * @return string The phase text.
	 */
	public static function completed_phase( array $failed ): string {
		$failed = array_values( array_unique( array_filter( array_map( 'strval', $failed ) ) ) );

		if ( empty( $failed ) ) {
			return Msg::t( static fn() => __( 'Backup complete', 'backupease' ) );
		}

		$labels = implode( ', ', array_map( [ Plugin::class, 'get_storage_label' ], $failed ) );

		return Msg::t(
			/* translators: %s: comma-separated names of the storage destinations whose upload failed */
			static fn() => __( 'Backup completed with errors (%s upload failed)', 'backupease' ),
			$labels
		);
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
		
		if ( ! isset( $state['uploads_complete'] ) ) {
			$state['uploads_complete'] = [];
		}

		if ( ! isset( $state['upload_slot_map'] ) ) {
			$state['upload_slot_map'] = $this->build_upload_slot_map( $state );
			$this->save_state( $state );
		}

		if ( empty( $state['upload_started'] ) ) {
			$state['upload_started'] = true;
			$this->save_state( $state );
		}
		
		foreach ( $storage_destinations as $destination ) {
			if ( in_array( $destination, $state['uploads_complete'], true ) ) {
				continue;
			}

			if ( in_array( $destination, $state['failed_destinations'] ?? [], true ) ) {
				continue;
			}
			
			if ( 'local' === $destination ) {
				$state['uploads_complete'][] = 'local';
				$state['phase']              = Msg::t( static fn() => __( 'Uploaded to local storage', 'backupease' ) );
				if ( empty( $state['upload_slot_map'] ) ) {
					$state['progress'] = $this->smooth_progress( 100, $state['progress'] ?? 0 );
				}
				Logger::info( 'Uploaded to local storage' );
				$this->save_state( $state );
				continue;
			}
			
			if ( 'googledrive' === $destination ) {
				$gd_db_slot  = $this->find_upload_slot( $state, 'googledrive', 'db' );
				$gd_zip_slot = $this->find_upload_slot( $state, 'googledrive', 'zip' );

				$upload_state = $this->process_googledrive_upload( $state, $gd_db_slot, $gd_zip_slot );

				if ( ! empty( $upload_state['googledrive_failed'] ) ) {
					Logger::warning( 'Google Drive upload failed: ' . ( $upload_state['googledrive_error'] ?? 'Unknown error' ) );
					if ( ! isset( $state['failed_destinations'] ) ) {
						$state['failed_destinations'] = [];
					}
					$state['failed_destinations'][] = 'googledrive';
					$state = array_merge( $state, $upload_state );
					$this->save_state( $state );
					continue;
				}

				if ( ! empty( $upload_state['googledrive_complete'] ) ) {
					Logger::info( 'Uploaded to Google Drive' );
					$state['uploads_complete'][] = 'googledrive';
					$state['phase']              = Msg::t( static fn() => __( 'Uploaded to Google Drive', 'backupease' ) );
					$gd_last_slot    = ! empty( $state['zip_file'] ) ? $gd_zip_slot : $gd_db_slot;
					$state['progress'] = $this->smooth_progress( (float) $gd_last_slot['end_pct'], $state['progress'] ?? 0 );
					$state['db_uploaded']        = $upload_state['db_uploaded'] ?? false;
					$state['zip_uploaded']       = $upload_state['zip_uploaded'] ?? false;
					$state['googledrive_db_file_id']  = $upload_state['googledrive_db_file_id'] ?? ( $state['googledrive_db_file_id'] ?? '' );
					$state['googledrive_zip_file_id'] = $upload_state['googledrive_zip_file_id'] ?? ( $state['googledrive_zip_file_id'] ?? '' );
					$this->save_state( $state );
				} else {
					$state = array_merge( $state, $upload_state );
					$this->save_state( $state );

					return $state;
				}
			} else {
				$label = Plugin::get_storage_label( $destination );

				if ( empty( $state['upload_announced'][ $destination ] ) ) {
					$state['upload_announced'][ $destination ] = true;
					/* translators: %s: storage destination name */
					Logger::info( sprintf( __( 'Uploading backup to %s...', 'backupease' ), $label ) );
					$state['phase'] = Msg::t(
						/* translators: %s: storage destination name */
						static fn() => __( 'Uploading to %s...', 'backupease' ),
						$label
					);
					$this->save_state( $state );
				}

				$upload_state = apply_filters( 'backupease_upload_to_destination', null, $destination, $state );

				if ( null === $upload_state ) {
					/* translators: %s: storage destination name */
					Logger::warning( sprintf( __( 'No upload handler for %s', 'backupease' ), $label ) );
					if ( empty( $state[ $destination . '_error' ] ) ) {
						/* translators: %s: storage destination name */
						$state[ $destination . '_error' ] = sprintf( __( 'No upload handler for %s', 'backupease' ), $label );
					}
					$state['failed_destinations'][] = $destination;
					$this->save_state( $state );
					continue;
				}

				if ( null !== $upload_state ) {
					if ( self::STATE_ERROR === ( $upload_state['status'] ?? '' ) ) {
						/* translators: 1: storage destination name, 2: error message */
						Logger::warning( sprintf( __( '%1$s upload failed: %2$s', 'backupease' ), $label, $upload_state['error'] ?? __( 'Unknown error', 'backupease' ) ) );
						if ( empty( $upload_state[ $destination . '_error' ] ) ) {
							$upload_state[ $destination . '_error' ] = (string) ( $upload_state['error'] ?? '' );
						}
						unset( $upload_state['status'], $upload_state['error'] );
						$state = array_merge( $state, $upload_state );
						if ( ! isset( $state['failed_destinations'] ) ) {
							$state['failed_destinations'] = [];
						}
						$state['failed_destinations'][] = $destination;
						$this->save_state( $state );
						continue;
					}

					$complete_key = $destination . '_complete';
					if ( ! empty( $upload_state[ $complete_key ] ) ) {
						/* translators: %s: storage destination name */
						Logger::info( sprintf( __( 'Uploaded to %s', 'backupease' ), $label ) );
						$state                       = array_merge( $state, $upload_state );
						$state['uploads_complete'][] = $destination;
						$state['phase']    = Msg::t(
							/* translators: %s: storage destination name */
							static fn() => __( 'Uploaded to %s', 'backupease' ),
							$label
						);
						$pro_last_file     = ! empty( $state['zip_file'] ) ? 'zip' : 'db';
						$pro_last_slot     = $this->find_upload_slot( $state, $destination, $pro_last_file );
						$state['progress'] = $this->smooth_progress( (float) $pro_last_slot['end_pct'], $state['progress'] ?? 0 );
						$this->save_state( $state );
					} else {
						$state = array_merge( $state, $upload_state );
						$this->save_state( $state );

						return $state;
					}
				}
			}
		}
		
		$uploads_count = count( $state['uploads_complete'] ?? [] );
		$failed_count = count( array_intersect( $state['failed_destinations'] ?? [], $storage_destinations ) );
		$total_destinations = count( $storage_destinations );

		if ( ( $uploads_count + $failed_count ) >= $total_destinations ) {
			$has_failures = ! empty( $state['failed_destinations'] );

			if ( $total_destinations > 0 && 0 === $uploads_count ) {
				$failed_list = implode( ', ', array_map( [ Plugin::class, 'get_storage_label' ], array_unique( (array) ( $state['failed_destinations'] ?? [] ) ) ) );

				$state = $this->fail_backup(
					$state,
					Msg::t(
						/* translators: %s: comma-separated list of failed storage destinations */
						static fn() => __( 'All upload destinations failed: %s. The backup was not stored.', 'backupease' ),
						$failed_list
					),
					'upload'
				);

				return $state;
			}

			if ( $has_failures ) {
				Logger::warning( 'Backup completed with some upload failures: ' . implode( ', ', $state['failed_destinations'] ) );
			} else {
				Logger::info( 'Backup complete' );
			}

			$state['status']     = self::STATE_COMPLETE;
			$state['phase']      = self::completed_phase( (array) ( $state['failed_destinations'] ?? [] ) );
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

			$cleanup_local = ! in_array( 'local', $storage_destinations, true ) && empty( $state['failed_destinations'] );

			if ( ! empty( $state['backup_history_id'] ) ) {
				if ( $cleanup_local ) {
					$this->cleanup_after_upload( $state );
				}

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
					'schedule_id'             => $state['schedule_id'] ?? '',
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

			if ( $cleanup_local ) {
				$this->cleanup_after_upload( $state );
			}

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
		
		$settings = Plugin::get_settings();
		
		$folder_id = StorageProviders\GoogleDrive::clean_folder_id( (string) ( $settings['google_drive_folder_id'] ?? '' ) );
		if ( ! empty( $folder_id ) && ! preg_match( '/^[a-zA-Z0-9_-]{20,}$/', $folder_id ) ) {
			Logger::warning( 'Invalid Google Drive folder ID configured; falling back to root folder' );
			$folder_id = '';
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
			Logger::error( 'Google Drive authentication failed: ' . $auth_result->get_error_message() );
			$auth_error = Msg::t(
				/* translators: %s: error message */
				static fn() => __( 'Google Drive authentication failed: %s', 'backupease' ),
				$auth_result->get_error_message()
			);
			Plugin::record_google_drive_auth_error( $auth_error );
			$state['googledrive_failed'] = true;
			$state['googledrive_error']  = $auth_error;
			$this->save_state( $state );

			return $state;
		}
		
		if ( ! empty( $state['db_file'] ) && empty( $state['db_uploaded'] ) ) {
			$db_remote_name = basename( $state['db_file'] );

			$existing_db_id = $drive->find_file_by_name( $db_remote_name, $this->local_file_size( $state['db_file'] ) );
			if ( null !== $existing_db_id ) {
				Logger::info( 'Google Drive: reusing existing database file (already present): ' . $db_remote_name );
				$state['googledrive_db_file_id'] = $existing_db_id;
				$state['db_uploaded']            = true;
				$state['progress']               = $this->smooth_progress( (float) ( $db_slot['end_pct'] ?? 100.0 ), $state['progress'] ?? 0 );
				$state['phase']                  = Msg::t( static fn() => __( 'Uploading files archive...', 'backupease' ) );
				$this->save_state( $state );

				return $state;
			}

			$result = $drive->upload_file(
				$state['db_file'],
				$db_remote_name,
				[
					'progress_start' => $db_slot['start_pct'] ?? 75.0,
					'progress_end'   => $db_slot['end_pct'] ?? 100.0,
					'room_bytes'     => ! empty( $state['zip_file'] ) ? $this->local_file_size( $state['db_file'] ) + $this->local_file_size( $state['zip_file'] ) : 0,
				]
			);

			if ( is_wp_error( $result ) ) {
				$upload_error = $result->get_error_message();
				Logger::error( 'Google Drive database upload failed: ' . $upload_error );
				$state['googledrive_failed'] = true;
				$state['googledrive_error']  = $upload_error;
				$this->save_state( $state );

				return $state;
			}

			if ( isset( $result['id'] ) ) {
				$state['googledrive_db_file_id'] = $result['id'];
			}

			Logger::info( 'Google Drive upload complete: ' . basename( $state['db_file'] ) );
			$state['db_uploaded'] = true;
			$state['progress'] = $this->smooth_progress( (float) ( $db_slot['end_pct'] ?? 100.0 ), $state['progress'] ?? 0 );
			$state['phase']    = Msg::t( static fn() => __( 'Uploading files archive...', 'backupease' ) );
			$this->save_state( $state );

			return $state;
		}

		if ( ! empty( $state['zip_file'] ) && empty( $state['zip_uploaded'] ) ) {
			$zip_remote_name = basename( $state['zip_file'] );

			$existing_zip_id = $drive->find_file_by_name( $zip_remote_name, $this->local_file_size( $state['zip_file'] ) );
			if ( null !== $existing_zip_id ) {
				Logger::info( 'Google Drive: reusing existing files archive (already present): ' . $zip_remote_name );
				$state['googledrive_zip_file_id'] = $existing_zip_id;
				$state['zip_uploaded']            = true;
				$state['progress']                = $this->smooth_progress( (float) ( $zip_slot['end_pct'] ?? 100.0 ), $state['progress'] ?? 0 );
				$state['googledrive_complete']    = true;
				$state['phase']                   = Msg::t( static fn() => __( 'Google Drive upload complete', 'backupease' ) );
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
				$state['googledrive_failed'] = true;
				$state['googledrive_error']  = $upload_error;
				$this->save_state( $state );

				return $state;
			}

			if ( isset( $result['id'] ) ) {
				$state['googledrive_zip_file_id'] = $result['id'];
			}

			Logger::info( 'Google Drive upload complete: ' . basename( $state['zip_file'] ) );
			$state['zip_uploaded'] = true;
			$state['progress'] = $this->smooth_progress( (float) ( $zip_slot['end_pct'] ?? 100.0 ), $state['progress'] ?? 0 );
		}
		
		$state['googledrive_complete'] = true;
		$state['phase']                = Msg::t( static fn() => __( 'Google Drive upload complete', 'backupease' ) );
		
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
	public function build_upload_slot_map( array $state ): array {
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
	 * The phase and error text come back in the language of the request that asks, whichever
	 * process wrote them. This is a copy for showing, never for saving: save_state() takes the
	 * state from get_state().
	 *
	 * @return array|null Current state or null
	 */
	public function get_backup_status(): ?array {
		$state = $this->resolve_backup_status();

		if ( null === $state ) {
			return null;
		}

		return Msg::localize( $state );
	}

	/**
	 * Read the current state, settling a stale run on the way.
	 *
	 * @return array|null Stored state, as written, or null
	 */
	private function resolve_backup_status(): ?array {
		$state = $this->get_state();

		if ( ! $state ) {
			return null;
		}

		$startup_error = $this->find_wpcli_startup_error( $state );

		if ( '' !== $startup_error ) {
			return $this->fail_backup(
				$state,
				Msg::t(
					/* translators: %s: error printed by WP-CLI */
					static fn() => __( 'The WP-CLI background process stopped before the backup began: %s', 'backupease' ),
					$startup_error
				),
				'execution (WP-CLI stopped while starting)'
			);
		}

		$gone_reason = Backup\WorkerWatch::find_gone_reason( $state, $this->staging_dir . '/wpcli-debug.log' );

		if ( '' !== $gone_reason ) {
			$fresh = $this->get_state();

			if ( ! is_array( $fresh ) || ! empty( $fresh['failure_recorded'] ) || ! in_array( $fresh['status'] ?? '', self::get_running_statuses(), true ) ) {
				return $fresh;
			}

			$state = $fresh;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $this->staging_dir . '/wpcli-debug.log', '[' . wp_date( 'Y-m-d H:i:s' ) . '] BackupEase: ' . $gone_reason . "\n", FILE_APPEND );

			if ( $this->check_if_backup_completed( $state ) ) {
				$done    = array_merge( [ 'local' ], (array) ( $state['uploads_complete'] ?? [] ), (array) ( $state['failed_destinations'] ?? [] ) );
				$pending = array_values( array_diff( (array) ( $state['storage_destinations'] ?? [] ), $done ) );

				foreach ( $pending as $slug ) {
					$state['failed_destinations'][] = $slug;
					$state[ $slug . '_error' ]      = $gone_reason;
				}

				Logger::warning( 'Backup recovered after the WP-CLI worker stopped: ' . $gone_reason . ( $pending ? ' | Not uploaded to: ' . implode( ', ', $pending ) : '' ) );

				return $this->finalize_recovered_backup( $state );
			}

			return $this->fail_backup( $state, $gone_reason, 'execution (WP-CLI background process gone)' );
		}

		$running_statuses = self::get_running_statuses();
		if (
			in_array( $state['status'] ?? '', $running_statuses, true ) &&
			! empty( $state['last_updated_at'] ) &&
			( time() - (int) $state['last_updated_at'] ) > 600
		) {
			if ( $this->check_if_backup_completed( $state ) ) {
				Logger::info( 'Stale backup recovered: backup files exist and appear valid' );
				$state = $this->finalize_recovered_backup( $state );
			} else {
				if ( $state['use_wpcli'] ?? false ) {
					$stale_error = Msg::t( static fn() => __( 'The backup stopped reporting progress for over 10 minutes and was marked as failed. The WP-CLI background process was terminated by the server - usually an out-of-memory or process/time limit. See staging/wpcli-debug.log for the child process output.', 'backupease' ) );
				} elseif ( $state['self_driven'] ?? false ) {
					$stale_error = Msg::t( static fn() => __( 'The backup stopped reporting progress for over 10 minutes and was marked as failed. It was running in PHP mode and advancing itself, so either the server stopped it part way through a step - usually an out-of-memory or time limit - or both of the things that keep it moving are blocked on this host: requests from the site to itself, and WP-Cron.', 'backupease' ) );
				} else {
					$stale_error = Msg::t( static fn() => __( 'The backup stopped reporting progress for over 10 minutes and was marked as failed. In PHP mode a backup started from the browser only advances while the BackupEase page is open, so it stops when the tab is closed.', 'backupease' ) );
				}

				$state = $this->fail_backup( $state, $stale_error, 'execution (no progress for over 10 minutes)' );
			}
		} elseif (
			( $state['use_wpcli'] ?? false ) &&
			self::STATE_COMPLETE === ( $state['status'] ?? '' ) &&
			empty( $state['backup_history_id'] )
		) {
			Logger::info( 'Completed backup missing history record: retrying history save' );
			$state = $this->finalize_recovered_backup( $state );
		}

		return $state;
	}

	/**
	 * The error a WP-CLI child printed before it ever reported in.
	 *
	 * Only a run still at `initializing` is checked: the child moves it on as its first
	 * act, so until then the debug log holds nothing but the launcher's two lines and
	 * whatever the child printed while WP-CLI and WordPress loaded. WP-CLI's `Error:`
	 * and a PHP fatal both end the process, so either one means the run is over.
	 *
	 * @param array $state Current backup state.
	 *
	 * @return string The first such line, or '' when there is none.
	 */
	private function find_wpcli_startup_error( array $state ): string {
		if ( empty( $state['use_wpcli'] ) || self::STATE_INITIALIZING !== ( $state['status'] ?? '' ) ) {
			return '';
		}

		$log_file = $this->staging_dir . '/wpcli-debug.log';

		clearstatcache( true, $log_file );

		if ( ! is_readable( $log_file ) || (int) filemtime( $log_file ) < (int) ( $state['started_at_ts'] ?? 0 ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
		$log = file_get_contents( $log_file, false, null, 0, 65536 );

		if ( ! is_string( $log ) || ! preg_match( '/^(?:Error:|(?:PHP )?(?:Fatal|Parse) error:).*$/m', $log, $match ) ) {
			return '';
		}

		return substr( trim( preg_replace( '/^Error:\s*/', '', $match[0] ) ), 0, 300 );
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

		if ( $include_db && '' === $db_file ) {
			Logger::info( 'Backup recovery check: no database file was ever recorded' );
			return false;
		}

		if ( $include_files && '' === $zip_file ) {
			Logger::info( 'Backup recovery check: no archive file was ever recorded' );
			return false;
		}

		$status = $state['status'] ?? '';

		if ( ( $include_db && in_array( $status, [ self::STATE_INITIALIZING, self::STATE_DUMPING_DB ], true ) ) || ( $include_files && in_array( $status, [ self::STATE_INITIALIZING, self::STATE_DUMPING_DB, self::STATE_ZIPPING ], true ) ) ) {
			Logger::info( 'Backup recovery check: the run stopped while a backup file was still being written, so the backup is not recovered' );
			return false;
		}

		if ( $include_db && ! empty( $db_file ) ) {
			if ( ! file_exists( $db_file ) ) {
				Logger::info( 'Backup recovery check: DB file does not exist: ' . $db_file );
				return false;
			}
			$db_size = filesize( $db_file );
			if ( $db_size < 1000 ) {
				Logger::info( 'Backup recovery check: DB file too small: ' . size_format( $db_size ) );
				return false;
			}
		}

		if ( $include_files && ! empty( $zip_file ) ) {
			if ( ! file_exists( $zip_file ) ) {
				Logger::info( 'Backup recovery check: ZIP file does not exist: ' . $zip_file );
				return false;
			}
			$zip_size = filesize( $zip_file );
			if ( $zip_size < 1000 ) {
				Logger::info( 'Backup recovery check: ZIP file too small: ' . size_format( $zip_size ) );
				return false;
			}

			if ( Restore\TarReader::is_tar_file( $zip_file ) ) {
				Logger::info( 'Backup recovery check: a tar archive cannot be checked without reading it all, so the backup is not recovered' );
				return false;
			}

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
		$state['phase']        = Msg::t( static fn() => __( 'Backup complete (recovered)', 'backupease' ) );
		$state['progress']     = 100;
		$state['completed_at'] = wp_date( 'Y-m-d H:i:s' );
		$state['files_done']   = $state['files_total'] ?? 0;

		$storage_destinations = $state['storage_destinations'] ?? [ 'local' ];
		if ( in_array( 'local', $storage_destinations, true ) ) {
			$state['uploads_complete'] = array_unique( array_merge( $state['uploads_complete'] ?? [], [ 'local' ] ) );
		}

		$this->save_state( $state );

		if ( ! $this->acquire_file_lock( 'save-history.lock' ) ) {
			return $state;
		}

		$disk_state = $this->get_state();
		if ( empty( $state['backup_history_id'] ) && ! empty( $disk_state['backup_history_id'] ) ) {
			$state['backup_history_id'] = $disk_state['backup_history_id'];
		}

		if ( empty( $state['backup_history_id'] ) ) {
			$existing = $this->find_record_for_files( $state );

			if ( $existing > 0 ) {
				$state['backup_history_id'] = $existing;
				$this->save_state( $state );

				Logger::info( 'Recovered backup already had a history record, ID: ' . $existing );
			}
		}

		if ( empty( $state['backup_history_id'] ) ) {
			$backup_id = BackupHistory::save_backup(
				[
					'started_at'              => $state['started_at'] ?? wp_date( 'Y-m-d H:i:s' ),
					'completed_at'            => $state['completed_at'],
					'method'                  => ( $state['use_wpcli'] ?? false ) ? 'wpcli' : 'php',
					'trigger'                 => $state['trigger'] ?? 'manual',
					'label'                   => $state['label'] ?? '',
					'schedule_id'             => $state['schedule_id'] ?? '',
					'db_file'                 => $state['db_file'] ?? '',
					'zip_file'                => $state['zip_file'] ?? '',
					'include_db'              => (bool) ( $state['include_db'] ?? true ),
					'include_files'           => (bool) ( $state['include_files'] ?? true ),
					'status'                  => 'complete',
					'storage_locations'       => $state['uploads_complete'] ?? [ 'local' ],
					'failed_destinations'     => $state['failed_destinations'] ?? [],
					'googledrive_db_file_id'  => $state['googledrive_db_file_id'] ?? '',
					'googledrive_zip_file_id' => $state['googledrive_zip_file_id'] ?? '',
					'defer_index'             => true,
				]
			);

			$state['backup_history_id'] = $backup_id;
			$this->save_state( $state );

			Logger::info( 'Recovered backup saved to history, ID: ' . $backup_id );
		}

		$this->release_file_lock( 'save-history.lock' );

		if ( ! empty( $state['backup_history_id'] ) ) {
			$state = $this->run_completion_once( $state );
		}

		return $state;
	}

	/**
	 * The complete record that already points at the files of this run.
	 *
	 * @param array $state Backup state.
	 *
	 * @return int Record ID, or 0.
	 */
	private function find_record_for_files( array $state ): int {
		$matches = null;

		foreach ( [ 'db_file', 'zip_file' ] as $key ) {
			if ( empty( $state[ $key ] ) ) {
				continue;
			}

			$ids     = BackupHistory::find_by_file( (string) $state[ $key ] );
			$matches = null === $matches ? $ids : array_intersect( $matches, $ids );
		}

		foreach ( (array) $matches as $id ) {
			if ( 'complete' === get_post_meta( (int) $id, '_backupease_status', true ) ) {
				return (int) $id;
			}
		}

		return 0;
	}

	/**
	 * Run the work that follows a finished backup, once per run.
	 *
	 * The completion action (retention, the email, the remote file keys) never waits on
	 * a large hash: a small backup is hashed before it, a large cloud-only one after it,
	 * and a large local one by the cron event. The index is optional: a failure there is
	 * logged and never stops the completion work. A `completion_fired` flag in the state,
	 * set under a lock, keeps a second process (a recovery, a second worker) from
	 * running it again.
	 *
	 * Public because the WP-CLI worker (CLI\BackupCommand::run_background()) finishes
	 * its runs outside this class.
	 *
	 * @param array $state Backup state, with backup_history_id when the record was saved.
	 *
	 * @return array Updated state.
	 */
	public function run_completion_once( array $state ): array {
		if ( ! $this->acquire_file_lock( self::COMPLETION_LOCK_NAME ) ) {
			Logger::info( 'Backup completion work skipped: another process is running it' );

			return $state;
		}

		$disk_state = $this->get_state();
		$fire       = empty( $state['completion_fired'] ) && empty( $disk_state['completion_fired'] );

		if ( $fire ) {
			$state['completion_fired'] = true;
			$this->save_state( $state );
		}

		$this->release_file_lock( self::COMPLETION_LOCK_NAME );

		if ( ! $fire ) {
			return $state;
		}

		$backup_id = $state['backup_history_id'] ?? 0;

		$this->update_restore_point_index( (int) $backup_id, false );

		do_action( 'backupease_after_backup_complete', $backup_id, $state );

		$this->update_restore_point_index( (int) $backup_id, true );

		return $state;
	}

	/**
	 * Hash a saved backup and update the restore point index, logging any failure.
	 *
	 * @param int  $backup_id    Backup record ID, or 0.
	 * @param bool $inline_large Whether a large cloud-only backup is hashed now.
	 *
	 * @return void
	 */
	private function update_restore_point_index( int $backup_id, bool $inline_large ): void {
		if ( $backup_id <= 0 ) {
			return;
		}

		try {
			Restore\RestorePointIndex::backup_saved( $backup_id, $inline_large );
		} catch ( \Throwable $e ) {
			Logger::warning( sprintf( 'Restore point index not updated for backup #%d: %s', $backup_id, $e->getMessage() ) );
		}
	}

	/**
	 * Take an exclusive lock file in the staging directory.
	 *
	 * A lock older than 30 seconds, far longer than the work it guards takes, was left
	 * by a process that died and is cleared first.
	 *
	 * @param string $name Lock file name.
	 *
	 * @return bool True when this process holds the lock.
	 */
	private function acquire_file_lock( string $name ): bool {
		$lock_file = $this->staging_dir . '/' . $name;

		if ( file_exists( $lock_file ) && ( time() - (int) @filemtime( $lock_file ) ) > 30 ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			wp_delete_file( $lock_file );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $lock_file, 'x' );

		if ( false === $handle ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		return true;
	}

	/**
	 * Release a lock taken by acquire_file_lock().
	 *
	 * @param string $name Lock file name.
	 *
	 * @return void
	 */
	private function release_file_lock( string $name ): void {
		wp_delete_file( $this->staging_dir . '/' . $name );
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

		$log_line = $this->describe_failure( $state, $error, $context );

		$state['status']           = self::STATE_ERROR;
		$state['error']            = $error;
		$state['phase']            = Msg::t( static fn() => __( 'Backup failed', 'backupease' ) );
		$state['completed_at']     = $state['completed_at'] ?? wp_date( 'Y-m-d H:i:s' );
		$state['failure_recorded'] = true;
		$this->save_state( $state );

		Logger::error( $log_line );

		if ( empty( $state['backup_history_id'] ) && empty( $state['cancelled'] ) ) {
			$db_file  = ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) ? $state['db_file'] : '';
			$zip_file = ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) ? $state['zip_file'] : '';

			$backup_id = BackupHistory::save_backup(
				[
					'started_at'          => $state['started_at'] ?? wp_date( 'Y-m-d H:i:s' ),
					'completed_at'        => $state['completed_at'],
					'method'              => ( $state['use_wpcli'] ?? false ) ? 'wpcli' : 'php',
					'trigger'             => $state['trigger'] ?? 'manual',
					'label'               => $state['label'] ?? '',
					'schedule_id'         => $state['schedule_id'] ?? '',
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

		if ( ! empty( $state['failed_destinations'] ) ) {
			$reasons = [];
			foreach ( (array) $state['failed_destinations'] as $slug ) {
				$reasons[] = $slug . ' - ' . (string) ( $state[ $slug . '_error' ] ?? __( 'unknown error', 'backupease' ) );
			}
			$parts[] = 'Destination errors: ' . implode( '; ', $reasons );
		}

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
	 * The one message every cancelled run ends with.
	 *
	 * Built by Msg::t(), so the dashboard shows it in the language of whoever is looking at it
	 * rather than the language of the process that noticed the cancellation.
	 *
	 * @return string Message in the language of this request.
	 */
	public static function cancel_message(): string {
		return Msg::t( static fn() => __( 'Backup cancelled by user', 'backupease' ) );
	}

	/**
	 * An exception that says the run was cancelled.
	 *
	 * It carries a code so the catch block can tell a cancellation from a failure without
	 * comparing words, which only worked while the site was in English.
	 *
	 * @return \Exception Exception with the cancellation code.
	 */
	public static function cancel_exception(): \Exception {
		return new \Exception( self::cancel_message(), self::CANCEL_CODE );
	}

	/**
	 * Whether an exception was raised because the run was cancelled.
	 *
	 * @param \Throwable $error Exception caught from a build step.
	 *
	 * @return bool True for a cancellation.
	 */
	public static function is_cancel_exception( \Throwable $error ): bool {
		return self::CANCEL_CODE === $error->getCode();
	}

	/**
	 * Turns the error a build step returned into an exception, keeping the cancellation code.
	 *
	 * @param WP_Error $error Error from the database, archive or upload step.
	 *
	 * @return \Exception Exception with the cancellation code when the step stopped for a cancel.
	 */
	public static function exception_from_error( WP_Error $error ): \Exception {
		$code = in_array( $error->get_error_code(), self::CANCEL_ERROR_CODES, true ) ? self::CANCEL_CODE : 0;

		return new \Exception( $error->get_error_message(), $code );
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
		FileHandler::get_instance()->create_staging_dir();

		clearstatcache( true, $this->state_file );
		$existing = file_exists( $this->state_file ) ? $this->get_state() : null;

		if ( empty( $state['cancelled'] ) && is_array( $existing ) && ! empty( $existing['cancelled'] ) ) {
			$state['cancelled'] = true;
			$state['status']    = self::STATE_ERROR;
			$state['error']     = $existing['error'] ?? self::cancel_message();
			$state['phase']     = $existing['phase'] ?? Msg::t( static fn() => __( 'Backup cancelled', 'backupease' ) );

			foreach ( [ 'error', 'phase' ] as $field ) {
				if ( isset( $existing[ $field . '_msg' ] ) ) {
					$state[ $field . '_msg' ] = $existing[ $field . '_msg' ];
				}
			}
		}

		$state = Msg::attach( $state );

		if ( isset( $state['files_done'] ) && is_array( $existing ) && isset( $existing['files_done'] ) ) {
			$state['files_done'] = max( (int) $state['files_done'], (int) $existing['files_done'] );
		}
		if ( isset( $state['files_done'], $state['files_total'] ) && (int) $state['files_total'] > 0 ) {
			$state['files_done'] = min( (int) $state['files_done'], (int) $state['files_total'] );
		}

		$state['last_updated_at'] = time();

		$json = wp_json_encode( $state, JSON_PRETTY_PRINT );
		if ( false === $json ) {
			return false;
		}

		return false !== file_put_contents( $this->state_file, $json, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Path of the record file for one long-running child process.
	 *
	 * Child PIDs live in their own small files rather than inside backup-state.json.
	 * The worker holds an in-memory copy of the state and writes it back every few
	 * seconds to report progress, so anything another process adds to that file is
	 * liable to be overwritten by the next progress update.
	 *
	 * @param string $key Short identifier for the process, e.g. 'zip' or 'db'.
	 *
	 * @return string Absolute path.
	 */
	private function process_file( string $key ): string {
		return $this->staging_dir . '/process-' . sanitize_key( $key ) . '.json';
	}

	/**
	 * Record a child process so a cancel request can stop it directly.
	 *
	 * @param string $key         Short identifier for the process, e.g. 'zip' or 'db'.
	 * @param int    $pid         Process ID.
	 * @param string $fingerprint Text that must still appear in the process command line
	 *                            before it may be signalled, guarding against PID reuse.
	 *
	 * @return void
	 */
	public function record_process_pid( string $key, int $pid, string $fingerprint = '' ): void {
		if ( $pid <= 1 ) {
			return;
		}

		FileHandler::get_instance()->create_staging_dir();

		$payload = wp_json_encode(
			[
				'pid'         => $pid,
				'fingerprint' => $fingerprint,
				'recorded_at' => time(),
			]
		);

		if ( false === $payload ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->process_file( $key ), $payload, LOCK_EX );
	}

	/**
	 * Forget a child process, once it has exited on its own.
	 *
	 * @param string $key Short identifier used when the process was recorded.
	 *
	 * @return void
	 */
	public function clear_process_pid( string $key ): void {
		$file = $this->process_file( $key );

		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Stop every recorded child process and forget them.
	 *
	 * Only the heavy children (zip, mysqldump) are killed, never the worker that
	 * launched them: the worker notices the cancel flag at its next checkpoint and
	 * still needs to run its own cleanup and write the terminal state.
	 *
	 * @return int Number of processes that were signalled.
	 */
	public function terminate_recorded_processes(): int {
		$files = glob( $this->staging_dir . '/process-*.json' );

		if ( ! is_array( $files ) ) {
			return 0;
		}

		$terminated = 0;

		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
			$raw    = file_get_contents( $file );
			$record = is_string( $raw ) ? json_decode( $raw, true ) : null;

			wp_delete_file( $file );

			if ( ! is_array( $record ) || empty( $record['pid'] ) ) {
				continue;
			}

			if ( self::terminate_pid( (int) $record['pid'], (string) ( $record['fingerprint'] ?? '' ) ) ) {
				$terminated++;
				Logger::info( 'Cancelled backup: terminated process ' . (int) $record['pid'] );
			}
		}

		return $terminated;
	}

	/**
	 * Terminate a process by PID, politely first and then by force.
	 *
	 * @param int    $pid             Process ID.
	 * @param string $expect_fragment Text that must still appear in the process command
	 *                                line. A PID is reused once its original owner exits,
	 *                                so without this check a stale record could kill an
	 *                                unrelated process that happens to have inherited it.
	 *
	 * @return bool True if the process was signalled and is no longer running.
	 */
	public static function terminate_pid( int $pid, string $expect_fragment = '' ): bool {
		if ( $pid <= 1 ) {
			return false;
		}

		if ( 'Windows' === PHP_OS_FAMILY ) {
			if ( ! function_exists( 'exec' ) ) {
				return false;
			}

			$output = [];
			$status = 1;
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
			@exec( 'taskkill /F /T /PID ' . (int) $pid . ' 2>&1', $output, $status );

			return 0 === $status;
		}

		if ( ! self::pid_matches( $pid, $expect_fragment ) ) {
			return false;
		}

		$descendants = self::collect_descendants( $pid );

		$stopped = self::stop_process( $pid );

		foreach ( $descendants as $descendant_pid ) {
			if ( self::pid_is_running( $descendant_pid ) ) {
				self::stop_process( $descendant_pid );
			}
		}

		return $stopped;
	}

	/**
	 * Ask one process to stop, then insist.
	 *
	 * @param int $pid Process ID.
	 *
	 * @return bool True if the process is no longer running.
	 */
	private static function stop_process( int $pid ): bool {
		$cont = Backup\IoThrottle::cont_signal();
		if ( 0 !== $cont ) {
			self::signal_pid( $pid, $cont );
		}

		self::signal_pid( $pid, 15 );

		for ( $attempt = 0; $attempt < 6; $attempt++ ) {
			usleep( 50000 );
			if ( ! self::pid_is_running( $pid ) ) {
				return true;
			}
		}

		self::signal_pid( $pid, 9 );
		usleep( 100000 );

		return ! self::pid_is_running( $pid );
	}

	/**
	 * A process and everything it has spawned.
	 *
	 * @param int $pid Process ID.
	 *
	 * @return array The PID followed by its descendants.
	 */
	public static function get_process_tree( int $pid ): array {
		if ( $pid <= 1 ) {
			return [];
		}

		return array_merge( [ $pid ], self::collect_descendants( $pid ) );
	}

	/**
	 * Collect the descendants of a process, deepest last.
	 *
	 * @param int $pid   Process ID.
	 * @param int $depth Current recursion depth, used to stop runaway walks.
	 *
	 * @return array List of descendant PIDs.
	 */
	private static function collect_descendants( int $pid, int $depth = 0 ): array {
		if ( $depth > 3 ) {
			return [];
		}

		$children_file = '/proc/' . $pid . '/task/' . $pid . '/children';

		if ( ! is_readable( $children_file ) ) {
			return [];
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
		$raw = file_get_contents( $children_file );

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return [];
		}

		$descendants = [];

		foreach ( preg_split( '/\s+/', trim( $raw ) ) as $child ) {
			$child_pid = (int) $child;

			if ( $child_pid <= 1 ) {
				continue;
			}

			$descendants[] = $child_pid;
			$descendants   = array_merge( $descendants, self::collect_descendants( $child_pid, $depth + 1 ) );
		}

		return $descendants;
	}

	/**
	 * Send a signal to a process.
	 *
	 * @param int $pid    Process ID.
	 * @param int $signal Signal number.
	 *
	 * @return bool True if the signal was sent.
	 */
	public static function signal_pid( int $pid, int $signal ): bool {
		if ( function_exists( 'posix_kill' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return (bool) @posix_kill( $pid, $signal );
		}

		if ( ! function_exists( 'exec' ) ) {
			return false;
		}

		$output = [];
		$status = 1;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		@exec( 'kill -' . (int) $signal . ' ' . (int) $pid . ' 2>&1', $output, $status );

		return 0 === $status;
	}

	/**
	 * Whether a process is still running.
	 *
	 * @param int $pid Process ID.
	 *
	 * @return bool
	 */
	public static function pid_is_running( int $pid ): bool {
		if ( $pid <= 1 ) {
			return false;
		}

		if ( is_dir( '/proc' ) ) {
			clearstatcache( true, '/proc/' . $pid );

			return file_exists( '/proc/' . $pid );
		}

		if ( function_exists( 'posix_kill' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return (bool) @posix_kill( $pid, 0 );
		}

		return self::signal_pid( $pid, 0 );
	}

	/**
	 * Whether a PID still belongs to the process that was recorded under it.
	 *
	 * @param int    $pid             Process ID.
	 * @param string $expect_fragment Text that must appear in the command line. An empty
	 *                                fragment skips the check.
	 *
	 * @return bool
	 */
	private static function pid_matches( int $pid, string $expect_fragment ): bool {
		if ( ! self::pid_is_running( $pid ) ) {
			return false;
		}

		if ( '' === $expect_fragment ) {
			return true;
		}

		$cmdline_file = '/proc/' . $pid . '/cmdline';

		if ( ! is_readable( $cmdline_file ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
		$cmdline = file_get_contents( $cmdline_file );

		if ( ! is_string( $cmdline ) || '' === $cmdline ) {
			return true;
		}

		$cmdline = str_replace( "\0", ' ', $cmdline );

		return false !== strpos( $cmdline, $expect_fragment );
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

		$this->terminate_recorded_processes();

		$is_completed = self::STATE_COMPLETE === ( $state['status'] ?? '' )
			&& empty( $state['cancelled'] );

		if ( ! $is_completed ) {
			if ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) {
				wp_delete_file( $state['db_file'] );
				if ( file_exists( $state['db_file'] ) ) {
					Logger::warning( 'Failed to delete stale database file: ' . $state['db_file'] );
				}
			}

			if ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) {
				wp_delete_file( $state['zip_file'] );
				if ( file_exists( $state['zip_file'] ) ) {
					Logger::warning( 'Failed to delete stale zip file: ' . $state['zip_file'] );
				}
			}
		}

		if ( file_exists( $this->state_file ) ) {
			wp_delete_file( $this->state_file );
			if ( file_exists( $this->state_file ) ) {
				usleep( 100000 );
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
		
		$is_wpcli           = $state['use_wpcli'] ?? false;
		$state['status']    = self::STATE_ERROR;
		$state['error']     = self::cancel_message();
		$state['cancelled'] = true;
		$this->save_state( $state );

		$terminated = $this->terminate_recorded_processes();

		Logger::info(
			'Backup marked as cancelled (' . ( $is_wpcli ? 'WP-CLI' : 'PHP' ) . ' mode). '
			. ( $terminated > 0 ? $terminated . ' active process(es) terminated. ' : '' )
			. 'Active process will terminate at its next checkpoint.'
		);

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
				'db_batch_size'      => 500,
				'zip_batch_size'     => 100,
				'upload_chunk_size'  => 16777216,
				'io_rate_limit'      => 8388608,
				'max_execution_time' => 10,
			],
			'medium' => [
				'db_batch_size'      => 1000,
				'zip_batch_size'     => 500,
				'upload_chunk_size'  => 33554432,
				'io_rate_limit'      => 0,
				'max_execution_time' => 20,
			],
			'high'   => [
				'db_batch_size'      => 2000,
				'zip_batch_size'     => 1000,
				'upload_chunk_size'  => 67108864,
				'io_rate_limit'      => 0,
				'max_execution_time' => 30,
			],
		];

		$config = $configs[ $aggressiveness ] ?? $configs['medium'];

		/**
		 * Filters the disk write ceiling, in bytes per second.
		 *
		 * Applies to the database dump and the archive, whichever way they are built.
		 * Return 0 for no limit. Shared hosts meter actual bytes moved rather than
		 * average load, so this is the only setting that changes what they measure.
		 *
		 * @param int    $io_rate_limit  Bytes per second, 0 for unlimited.
		 * @param string $aggressiveness Current aggressiveness setting: low, medium or high.
		 */
		$config['io_rate_limit'] = max( 0, (int) apply_filters( 'backupease_io_rate_limit', $config['io_rate_limit'], $aggressiveness ) );

		return $config;
	}
	
	/**
	 * Size of a local file in bytes, or null when it cannot be read.
	 *
	 * @param string $path Local file path.
	 *
	 * @return int|null Size in bytes or null.
	 */
	private function local_file_size( string $path ): ?int {
		clearstatcache( true, $path );
		$size = filesize( $path );

		return false === $size ? null : (int) $size;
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
		if ( $new_progress < $current_progress ) {
			return $current_progress;
		}
		
		if ( $new_progress > $current_progress + $max_jump ) {
			return $current_progress + $max_jump;
		}
		
		return min( 100, max( 0, $new_progress ) );
	}
	
	/**
	 * Clean up temporary files and state
	 *
	 * @return bool True on success
	 */
	public function cleanup(): bool {
		if ( file_exists( $this->state_file ) ) {
			wp_delete_file( $this->state_file );
		}
		
		FileHandler::get_instance()->cleanup_staging( false );
		
		return true;
	}
}