<?php
namespace BackupEase\CLI;

use WP_CLI;
use BackupEase\BackupEngine;
use BackupEase\Msg;
use BackupEase\Paths;
use BackupEase\Backup\DatabaseDumper;
use BackupEase\Backup\ArchiveBuilder;
use BackupEase\Backup\WorkerWatch;
use BackupEase\Features\Scheduler;
use BackupEase\Restore\EmergencyLink;
use BackupEase\Restore\RestoreEngine;
use BackupEase\Restore\RestorePoints;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * WP-CLI Command for BackupEase
 * Handles background backup execution via WP-CLI
 */
class BackupCommand {
	/**
	 * Run a complete backup process
	 *
	 * ## OPTIONS
	 *
	 * [--database-only]
	 * : Only backup the database
	 *
	 * [--files-only]
	 * : Only backup files. Cannot be combined with --database-only.
	 *
	 * [--storage=<provider>]
	 * : Storage provider (local, googledrive)
	 * ---
	 * default: local
	 * ---
	 *
	 * [--schedule=<id>]
	 * : Run a saved schedule by id (sched_xxxxxxxx). When set, the schedule's
	 * stored content type, storage destinations, and per-schedule exclusions
	 * override --database-only / --files-only / --storage.
	 *
	 * [--detach]
	 * : Start the backup and return at once instead of waiting. Check it later
	 * with `wp backupease status`.
	 *
	 * Before anything is backed up, each storage destination is checked the same way
	 * the dashboard and the schedules check it. When none can be used the command
	 * stops at once; a dead one among working ones is named, skipped and recorded as
	 * a failed upload.
	 *
	 * The command exits with status 1 when the backup was made but an upload to a
	 * storage destination failed, after printing the failed destinations.
	 *
	 * The command starts the backup, prints what the run includes and, unless
	 * --detach is given, waits and prints progress until it ends. With WP-CLI mode
	 * the backup runs in its own background process, in its own session where
	 * setsid or the PHP posix extension exists, so there it keeps going if this
	 * command is stopped or the terminal is closed.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease run
	 *     wp backupease run --database-only
	 *     wp backupease run --storage=googledrive
	 *     wp backupease run --schedule=sched_abc12345
	 *     wp backupease run --schedule=sched_abc12345 --detach
	 *
	 * @when after_wp_load
	 */
	public function run( $args, $assoc_args ) {
		$schedule_id = isset( $assoc_args['schedule'] ) ? (string) $assoc_args['schedule'] : '';
		$trigger     = 'manual';
		$options     = [];

		$engine = BackupEngine::get_instance();

		if ( '' !== $schedule_id ) {
			$schedule = Scheduler::get_instance()->get_schedule( $schedule_id );

			if ( null === $schedule ) {
				WP_CLI::error(
					sprintf(
						/* translators: %s: schedule ID */
						__( 'Schedule "%s" not found in backupease_schedules.', 'backupease' ),
						$schedule_id
					)
				);
			}

			if ( empty( $schedule['enabled'] ) ) {
				WP_CLI::error(
					sprintf(
						/* translators: %s: schedule name */
						__( 'Schedule "%s" is disabled - enable it first or omit --schedule to run an ad-hoc backup.', 'backupease' ),
						$schedule['name'] ?? $schedule_id
					)
				);
			}

			$include_db           = ! empty( $schedule['include_db'] );
			$include_files        = ! empty( $schedule['include_files'] );
			$storage_destinations = ! empty( $schedule['storage_destinations'] ) ? (array) $schedule['storage_destinations'] : [ 'local' ];

			if ( ! $include_db && ! $include_files ) {
				WP_CLI::error(
					sprintf(
						/* translators: %s: schedule name */
						__( 'Schedule "%s" has neither database nor files selected - nothing to back up.', 'backupease' ),
						$schedule['name'] ?? $schedule_id
					)
				);
			}

			$trigger = 'scheduled';
			$options = [
				'exclusions'      => \BackupEase\Features\Exclusions::with_detected_backup_dirs( isset( $schedule['excluded_files'] ) ? (array) $schedule['excluded_files'] : [] ),
				'excluded_tables' => isset( $schedule['excluded_tables'] ) ? (array) $schedule['excluded_tables'] : [],
				'schedule_id'     => $schedule_id,
			];

			WP_CLI::log(
				sprintf(
					/* translators: 1: schedule name, 2: schedule ID */
					__( 'BackupEase: Starting scheduled backup "%1$s" (id %2$s)...', 'backupease' ),
					$schedule['name'] ?? $schedule_id,
					$schedule_id
				)
			);
		} else {
			$database_only = isset( $assoc_args['database-only'] );
			$files_only    = isset( $assoc_args['files-only'] );
			$storage       = $assoc_args['storage'] ?? 'local';

			if ( $database_only && $files_only ) {
				WP_CLI::error( __( 'Use either --database-only or --files-only, not both.', 'backupease' ) );
			}

			WP_CLI::log( __( 'BackupEase: Starting backup process...', 'backupease' ) );

			$include_db    = ! $files_only;
			$include_files = ! $database_only;

			$storage_destinations = [];
			foreach ( explode( ',', $storage ) as $s ) {
				$s = trim( $s );
				if ( ! empty( $s ) ) {
					$storage_destinations[] = $s;
				}
			}
			if ( empty( $storage_destinations ) ) {
				$storage_destinations = [ 'local' ];
			}
		}

		$preflight = \BackupEase\Plugin::preflight_destinations( $storage_destinations );

		if ( empty( $preflight['usable'] ) ) {
			if ( '' !== $schedule_id ) {
				Scheduler::get_instance()->record_blocked_cli_run( $schedule_id, $storage_destinations, $preflight['blocked'] );
			}

			WP_CLI::error( wp_specialchars_decode( implode( ' ', $preflight['blocked'] ), ENT_QUOTES ) );
		}

		if ( ! empty( $preflight['blocked'] ) ) {
			foreach ( $preflight['blocked'] as $reason ) {
				WP_CLI::warning( wp_specialchars_decode( $reason, ENT_QUOTES ) );
			}

			\BackupEase\Logger::warning(
				sprintf(
					'CLI backup continuing without %s: %s | Still using: %s',
					implode( ', ', array_keys( $preflight['blocked'] ) ),
					implode( ' ', $preflight['blocked'] ),
					implode( ', ', $preflight['usable'] )
				)
			);

			$storage_destinations            = $preflight['usable'];
			$options['skipped_destinations'] = $preflight['blocked'];
		}

		$result = $engine->start_backup( $storage_destinations, $include_db, $include_files, $trigger, '', $options );

		if ( is_wp_error( $result ) ) {
			if ( 'backup_running' === $result->get_error_code() ) {
				WP_CLI::log( __( 'Check it with: wp backupease status. If its process is gone and it is stuck, stop it with: wp backupease cancel', 'backupease' ) );
			}

			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::log( __( 'Backup initiated successfully.', 'backupease' ) );

		$this->print_run_contents( (array) $engine->get_state() );

		if ( isset( $assoc_args['detach'] ) ) {
			WP_CLI::log( __( 'Running in the background. Check it with: wp backupease status', 'backupease' ) );
			return;
		}

		WP_CLI::log( __( 'Waiting for the backup to finish. The backup runs in its own process, so where setsid or the PHP posix extension exists, stopping this command does not stop it. Check it later with: wp backupease status', 'backupease' ) );

		$max_iterations = 1000;
		$iteration      = 0;

		while ( $iteration < $max_iterations ) {
			sleep( 2 );

			$status = $engine->get_backup_status();

			if ( ! $status ) {
				WP_CLI::error( __( 'Failed to get backup status', 'backupease' ) );
			}

			$progress_bar = str_repeat( '=', (int) ( $status['progress'] / 2 ) );
			$progress_bar = str_pad( $progress_bar, 50, '-' );

			WP_CLI::log(
				sprintf(
					'[%s] %d%% - %s',
					$progress_bar,
					$status['progress'],
					$status['phase']
				)
			);

			if ( 'complete' === $status['status'] ) {
				if ( empty( $status['failed_destinations'] ) ) {
					WP_CLI::success( __( 'Backup completed successfully!', 'backupease' ) );
				} else {
					WP_CLI::warning( __( 'Backup completed with errors: some uploads failed.', 'backupease' ) );
				}
				WP_CLI::log(
					sprintf(
						/* translators: %s: file path */
						__( 'Database file: %s', 'backupease' ),
						$status['db_file'] ?? __( 'N/A', 'backupease' )
					)
				);
				WP_CLI::log(
					sprintf(
						/* translators: %s: file path */
						__( 'Archive file: %s', 'backupease' ),
						$status['zip_file'] ?? __( 'N/A', 'backupease' )
					)
				);
				if ( ! empty( $status['failed_destinations'] ) ) {
					$this->halt_for_failed_uploads( (array) $status['failed_destinations'] );
				}
				return;
			}

			if ( 'error' === $status['status'] ) {
				WP_CLI::log(
					sprintf(
						/* translators: %s: error message */
						__( 'Backup failed: %s', 'backupease' ),
						$status['error'] ?? __( 'Unknown error', 'backupease' )
					)
				);
				WP_CLI::error(
					sprintf(
						/* translators: %s: error message */
						__( 'Backup failed: %s', 'backupease' ),
						$status['error'] ?? __( 'Unknown error', 'backupease' )
					)
				);
			}

			$iteration++;
		}

		WP_CLI::error( __( 'Stopped waiting after about 33 minutes. The backup may still be running in the background; check it with: wp backupease status', 'backupease' ) );
	}

	/**
	 * Remove the PHP time limit for the rest of the worker, where the host allows it.
	 *
	 * @return void
	 */
	private static function lift_time_limit(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- A background worker with no request to finish; some hosts refuse it.
		}
	}

	/**
	 * Warns about the destinations whose upload failed and exits with status 1.
	 *
	 * @param array $failed_destinations Destination slugs that failed.
	 *
	 * @return void
	 */
	private function halt_for_failed_uploads( array $failed_destinations ): void {
		WP_CLI::warning(
			sprintf(
				/* translators: %s: comma separated list of storage destinations. */
				__( 'Upload failed for: %s', 'backupease' ),
				implode( ', ', array_map( [ \BackupEase\Plugin::class, 'get_storage_label' ], array_unique( $failed_destinations ) ) )
			)
		);
		WP_CLI::halt( 1 );
	}

	/**
	 * Prints what a run backs up, from the state start_backup() wrote.
	 *
	 * The exclusions are the effective ones for the run: the built-in defaults plus the
	 * schedule's, or the global setting for an ad-hoc run.
	 *
	 * @param array $state Backup state of the run that just started.
	 *
	 * @return void
	 */
	private function print_run_contents( array $state ): void {
		$include_db           = (bool) ( $state['include_db'] ?? true );
		$include_files        = (bool) ( $state['include_files'] ?? true );
		$storage_destinations = (array) ( $state['storage_destinations'] ?? [] );
		$exclusions           = (array) ( $state['exclusions'] ?? [] );
		$excluded_tables      = (array) ( $state['excluded_tables'] ?? [] );
		$none                 = __( 'none', 'backupease' );
		$clean                = static function ( array $items ): array {
			return array_map( 'sanitize_text_field', array_map( 'strval', $items ) );
		};

		WP_CLI::log( __( 'This run includes:', 'backupease' ) );
		WP_CLI::log(
			sprintf(
				/* translators: %s: yes or no */
				__( '  Database: %s', 'backupease' ),
				$include_db ? __( 'yes', 'backupease' ) : __( 'no', 'backupease' )
			)
		);

		if ( $include_db ) {
			WP_CLI::log(
				sprintf(
					/* translators: %s: comma separated table names */
					__( '  Excluded tables: %s', 'backupease' ),
					$excluded_tables ? implode( ', ', $clean( $excluded_tables ) ) : $none
				)
			);
		}

		WP_CLI::log(
			sprintf(
				/* translators: %s: yes or no */
				__( '  Files (the whole site folder, minus the excluded paths): %s', 'backupease' ),
				$include_files ? __( 'yes', 'backupease' ) : __( 'no', 'backupease' )
			)
		);

		if ( $include_files ) {
			WP_CLI::log(
				sprintf(
					/* translators: %s: comma separated paths */
					__( '  Excluded paths: %s', 'backupease' ),
					$exclusions ? implode( ', ', $clean( $exclusions ) ) : $none
				)
			);
		}

		WP_CLI::log(
			sprintf(
				/* translators: %s: comma separated destination names */
				__( '  Destinations: %s', 'backupease' ),
				implode( ', ', $clean( $storage_destinations ) )
			)
		);
	}

	/**
	 * Check if backup has been cancelled and throw exception if so
	 *
	 * @param BackupEngine $engine The backup engine instance
	 * @throws \Exception
	 */
	private function check_cancellation( $engine ) {
		$state = $engine->get_state();
		if ( $state && ( $state['cancelled'] ?? false ) ) {
			throw new \Exception( BackupEngine::cancel_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the terminal, never rendered as HTML.
		}
	}

	/**
	 * Run backup process in background (called by start_wpcli_backup)
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease run_background
	 *
	 * @when after_wp_load
	 */
	public function run_background( $args, $assoc_args ) {
		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();

		if ( ! $state ) {
			WP_CLI::error( __( 'No active backup state found', 'backupease' ) );
		}

		/**
		 * Filters whether the backup worker moves itself into a new session.
		 *
		 * The test suite turns it off, so PHPUnit itself is not detached.
		 *
		 * @param bool $detach True to call posix_setsid().
		 */
		if ( function_exists( 'posix_setsid' ) && apply_filters( 'backupease_worker_new_session', true ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Already a session leader is fine.
			@posix_setsid();
		}

		$worker = WorkerWatch::stamp( [] );
		$fresh  = $engine->get_state();
		$engine->save_state( array_merge( is_array( $fresh ) ? $fresh : $state, $worker ) );
		$state = array_merge( $state, $worker );

		self::lift_time_limit();

		try {
			$include_db    = $state['include_db'] ?? true;
			$include_files = $state['include_files'] ?? true;

			if ( $include_db ) {
				$this->check_cancellation( $engine );

				$state['status']   = BackupEngine::STATE_DUMPING_DB;
				$state['phase']    = Msg::t( static fn() => __( 'Dumping database...', 'backupease' ) );
				$state['progress'] = 5;
				$engine->save_state( $state );

				$dumper  = new DatabaseDumper();
				$db_file = Paths::get_staging_dir() . '/database-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '-' . Paths::get_random_suffix() . '.sql';
				
				$state['dumping'] = true;
				$engine->save_state( $state );
				
				$result  = $dumper->start_dump( $db_file );
				
				$this->check_cancellation( $engine );

				if ( is_wp_error( $result ) ) {
					throw new \Exception( $result->get_error_message() );
				}

				if ( $dumper->used_php_fallback() ) {
					$state['phase']              = Msg::t( static fn() => __( 'Dumping database (PHP fallback)...', 'backupease' ) );
					$state['db_tables_total']    = $dumper->get_table_count();
					$state['db_tables_excluded'] = $dumper->get_excluded_applied();
					$state['db_tables_done']     = 0;
					$engine->save_state( $state );

					while ( true ) {
						$this->check_cancellation( $engine );

						$chunk_result = $dumper->process_chunk();

						if ( is_wp_error( $chunk_result ) ) {
							throw new \Exception( $chunk_result->get_error_message() );
						}

						if ( isset( $chunk_result['progress'] ) ) {
							$state['progress']        = 5 + (int) ( $chunk_result['progress'] * 0.3 );
							$state['phase']           = $chunk_result['message'] ?? Msg::t( static fn() => __( 'Exporting database…', 'backupease' ) );
							if ( isset( $chunk_result['tables_done'] ) ) {
								$state['db_tables_done'] = (int) $chunk_result['tables_done'] + 1;
							}
							$state['last_updated_at'] = time();
							$engine->save_state( $state );
						}

						if ( ! empty( $chunk_result['complete'] ) ) {
							break;
						}
					}
				}

				$fresh = $engine->get_state();
				if ( is_array( $fresh ) ) {
					$state = $fresh;
				}
				$state['db_file']        = $db_file;
				$state['db_bytes']       = file_exists( $db_file ) ? (int) @filesize( $db_file ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$state['db_tables_done'] = (int) ( $state['db_tables_total'] ?? 0 );
				$state['progress']       = 35;
				$engine->save_state( $state );
			}

			if ( $include_files ) {
				$state = $engine->get_state();
				if ( $state && ( $state['cancelled'] ?? false ) ) {
					throw new \Exception( BackupEngine::cancel_message() );
				}

				$state['status']   = BackupEngine::STATE_ZIPPING;
				$state['phase']    = Msg::t( static fn() => __( 'Creating files archive...', 'backupease' ) );
				$state['progress'] = 35;
				$engine->save_state( $state );

				$settings = \BackupEase\Plugin::get_settings();
				$exclusions = $state['exclusions'] ?? ( $settings['exclusions'] ?? [] );

				/** @var \BackupEase\Backup\CompressionInterface $builder */
				$builder  = apply_filters( 'backupease_make_archive_builder', new ArchiveBuilder(), $settings );
				$zip_file = Paths::get_staging_dir() . '/files-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '-' . Paths::get_random_suffix() . '.' . $builder->get_archive_extension();
				
				$state['zip_file']        = $zip_file;
				$state['last_updated_at'] = time();
				$engine->save_state( $state );

				\BackupEase\Logger::info( '[WP-CLI] Starting file archive: ' . basename( $zip_file ) );
				\BackupEase\Logger::info( '[WP-CLI] Source directory: ' . Paths::get_site_root() );
				\BackupEase\Logger::info( '[WP-CLI] Exclusions: ' . ( empty( $exclusions ) ? 'none' : implode( ', ', $exclusions ) ) );
				$result = $builder->start_archive( $zip_file, Paths::get_site_root(), $exclusions );

				if ( is_wp_error( $result ) ) {
					throw new \Exception( $result->get_error_message() );
				}

				if ( $builder->needs_chunked_processing() ) {
					while ( true ) {
						$state = $engine->get_state();
						if ( $state && ( $state['cancelled'] ?? false ) ) {
							throw new \Exception( BackupEngine::cancel_message() );
						}

						$chunk_result = $builder->process_chunk();

						if ( is_wp_error( $chunk_result ) ) {
							throw new \Exception( $chunk_result->get_error_message() );
						}

						$state['progress']        = 35 + ( $chunk_result['progress'] * 0.4 );
						$state['phase']           = $chunk_result['message'] ?? Msg::t( static fn() => __( 'Creating archive...', 'backupease' ) );
						$state['files_total']     = (int) ( $chunk_result['files_total'] ?? ( $state['files_total'] ?? 0 ) );
						$state['files_done']      = min( (int) ( $chunk_result['files_processed'] ?? 0 ), (int) ( $chunk_result['files_total'] ?? 0 ) );
						$state['last_updated_at'] = time();
						$engine->save_state( $state );

						if ( ! empty( $chunk_result['complete'] ) ) {
							break;
						}
					}
				}

				\BackupEase\Logger::info( '[WP-CLI] File archive completed: ' . basename( $zip_file ) );
				$state             = $engine->get_state();
				$state['progress'] = 75;
				if ( ! empty( $state['files_total'] ) ) {
					$state['files_done'] = (int) $state['files_total'];
				}
				$engine->save_state( $state );
			}

			$state = $engine->get_state();
			if ( $state && ( $state['cancelled'] ?? false ) ) {
				throw new \Exception( BackupEngine::cancel_message() );
			}

			$state['status']  = BackupEngine::STATE_UPLOADING;
			$state['upload_started'] = true;
			$state['phase']   = Msg::t( static fn() => __( 'Starting uploads...', 'backupease' ) );
			$state['progress'] = 75;
			$engine->save_state( $state );

			$storage_destinations = $state['storage_destinations'] ?? [ 'local' ];
			$uploads_complete = [];
			$failed_destinations = array_values( (array) ( $state['failed_destinations'] ?? [] ) );

			if ( ! isset( $state['upload_slot_map'] ) ) {
				$state['upload_slot_map'] = $engine->build_upload_slot_map( $state );
				$engine->save_state( $state );
			}
			$slot_map = $state['upload_slot_map'];
			$file_slot = static function ( array $map, string $dest, string $file ): array {
				foreach ( $map as $slot ) {
					if ( ( $slot['dest'] ?? '' ) === $dest && ( $slot['file'] ?? '' ) === $file ) {
						return [
							'progress_start' => (float) $slot['start_pct'],
							'progress_end'   => (float) $slot['end_pct'],
						];
					}
				}
				return [];
			};
			$slot_pct = static function ( array $map, string $dest, string $edge, float $fallback ): float {
				$found = null;
				foreach ( $map as $slot ) {
					if ( ( $slot['dest'] ?? '' ) !== $dest ) {
						continue;
					}
					if ( 'start_pct' === $edge ) {
						return (float) $slot['start_pct'];
					}
					$found = (float) $slot['end_pct'];
				}
				return $found ?? $fallback;
			};

			foreach ( $storage_destinations as $destination ) {
				if ( 'local' === $destination ) {
					$uploads_complete[] = 'local';
					$state['phase']    = Msg::t( static fn() => __( 'Uploaded to local storage', 'backupease' ) );
					if ( empty( $slot_map ) ) {
						$state['progress'] = 100;
					}
					$state['uploads_complete'] = $uploads_complete;
					$engine->save_state( $state );
					continue;
				}

				if ( 'googledrive' === $destination ) {
					$state['phase']    = Msg::t( static fn() => __( 'Uploading to Google Drive...', 'backupease' ) );
					$state['progress'] = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'start_pct', 75.0 ) );
					$engine->save_state( $state );

					$drive_settings = \BackupEase\Plugin::get_settings();
					$drive = new \BackupEase\StorageProviders\GoogleDrive();

					$folder_id = \BackupEase\StorageProviders\GoogleDrive::clean_folder_id( (string) ( $drive_settings['google_drive_folder_id'] ?? '' ) );
					if ( ! empty( $folder_id ) && ! preg_match( '/^[a-zA-Z0-9_-]{20,}$/', $folder_id ) ) {
						\BackupEase\Logger::warning( 'Invalid Google Drive folder ID configured; falling back to root folder' );
						$folder_id = '';
					}

					$credentials = [
						'access_token'  => $drive_settings['google_drive_token'] ?? '',
						'refresh_token' => $drive_settings['google_drive_refresh'] ?? '',
						'client_id'     => $drive_settings['google_drive_client_id'] ?? '',
						'client_secret' => $drive_settings['google_drive_client_secret'] ?? '',
						'folder_id'     => $folder_id,
					];

					\BackupEase\Logger::info( '[WP-CLI] Attempting Google Drive authentication' );
					$auth_result = $drive->authenticate( $credentials );
					if ( is_wp_error( $auth_result ) ) {
						$auth_error_msg = Msg::t(
							/* translators: %s: error message */
							static fn() => __( 'Google Drive authentication failed: %s', 'backupease' ),
							$auth_result->get_error_message()
						);
						\BackupEase\Logger::error( $auth_error_msg );
						\BackupEase\Plugin::record_google_drive_auth_error( $auth_error_msg );
						$failed_destinations[] = 'googledrive';
						$state['failed_destinations']     = $failed_destinations;
						$state['googledrive_error']      = (string) $auth_error_msg;
						$engine->save_state( $state );
						$state['progress'] = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'end_pct', 100.0 ) );
						$engine->save_state( $state );
						continue;
					}

					if ( ! empty( $state['db_file'] ) ) {
						$db_file_path = $state['db_file'];
						$db_file_name = pathinfo( $db_file_path, PATHINFO_BASENAME );

						\BackupEase\Logger::info( 'Uploading database file to Google Drive: ' . $db_file_name );

						if ( ! file_exists( $db_file_path ) ) {
							$err = 'Database file does not exist: ' . $db_file_name;
							\BackupEase\Logger::error( $err );
							$failed_destinations[] = 'googledrive';
							$state['failed_destinations']     = $failed_destinations;
							$state['googledrive_error']      = (string) $err;
							$engine->save_state( $state );
							$state['progress'] = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'end_pct', 100.0 ) );
							$engine->save_state( $state );
							continue;
						}

						$db_options = $file_slot( $slot_map, 'googledrive', 'db' );
						if ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) {
							$db_options['room_bytes'] = (int) filesize( $db_file_path ) + (int) filesize( $state['zip_file'] );
						}
						$result = $drive->upload_file( $db_file_path, $db_file_name, $db_options );
						if ( is_wp_error( $result ) ) {
							$err = 'Failed to upload database to Google Drive: ' . $result->get_error_message();
							\BackupEase\Logger::error( $err );
							$failed_destinations[] = 'googledrive';
							$state['failed_destinations']     = $failed_destinations;
							$state['googledrive_error']      = (string) $err;
							$engine->save_state( $state );
							$state['progress'] = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'end_pct', 100.0 ) );
							$engine->save_state( $state );
							continue;
						}

						if ( isset( $result['id'] ) ) {
							$state['googledrive_db_file_id'] = $result['id'];
						}

						\BackupEase\Logger::info( 'Database file uploaded to Google Drive successfully' );
					}

					if ( ! empty( $state['zip_file'] ) ) {
						$zip_file_path = $state['zip_file'];
						$zip_file_name = pathinfo( $zip_file_path, PATHINFO_BASENAME );

						\BackupEase\Logger::info( 'Uploading archive file to Google Drive: ' . $zip_file_name );

						if ( ! file_exists( $zip_file_path ) ) {
							$err = 'Archive file does not exist: ' . $zip_file_name;
							\BackupEase\Logger::error( $err );
							$failed_destinations[] = 'googledrive';
							$state['failed_destinations']     = $failed_destinations;
							$state['googledrive_error']      = (string) $err;
							$engine->save_state( $state );
							$state['progress'] = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'end_pct', 100.0 ) );
							$engine->save_state( $state );
							continue;
						}

						$result = $drive->upload_file( $zip_file_path, $zip_file_name, $file_slot( $slot_map, 'googledrive', 'zip' ) );
						if ( is_wp_error( $result ) ) {
							$err = 'Failed to upload archive to Google Drive: ' . $result->get_error_message();
							\BackupEase\Logger::error( $err );
							$failed_destinations[] = 'googledrive';
							$state['failed_destinations']     = $failed_destinations;
							$state['googledrive_error']      = (string) $err;
							$engine->save_state( $state );
							$state['progress'] = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'end_pct', 100.0 ) );
							$engine->save_state( $state );
							continue;
						}

						if ( isset( $result['id'] ) ) {
							$state['googledrive_zip_file_id'] = $result['id'];
						}

						\BackupEase\Logger::info( 'Archive file uploaded to Google Drive successfully' );
					}

					$uploads_complete[] = 'googledrive';
					$state['phase']    = Msg::t( static fn() => __( 'Uploaded to Google Drive', 'backupease' ) );
					$on_disk           = $engine->get_state();
					$state['progress'] = max(
						(float) ( $state['progress'] ?? 0 ),
						(float) ( $on_disk['progress'] ?? 0 ),
						$slot_pct( $slot_map, $destination, 'end_pct', 100.0 )
					);
					$state['uploads_complete'] = $uploads_complete;
					$engine->save_state( $state );
				} else {
					$label = \BackupEase\Plugin::get_storage_label( $destination );

					/* translators: %s: storage destination name */
					\BackupEase\Logger::info( sprintf( __( 'Uploading backup to %s...', 'backupease' ), $label ) );
					/* translators: %s: storage destination name */
					$state['phase']    = Msg::t( static fn() => __( 'Uploading to %s...', 'backupease' ), $label );
					$state['progress'] = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'start_pct', 75.0 ) );
					$engine->save_state( $state );

					$complete_key = $destination . '_complete';
					$max_attempts = 10;
					$attempt      = 0;

					while ( empty( $state[ $complete_key ] ) && $attempt < $max_attempts ) {
						$upload_state = apply_filters( 'backupease_upload_to_destination', null, $destination, $state );

						if ( null === $upload_state ) {
							\BackupEase\Logger::warning( 'No upload handler for destination: ' . $destination );
							$failed_destinations[] = $destination;
							$state['progress']     = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'end_pct', 100.0 ) );
							$state['failed_destinations']       = $failed_destinations;
							$state[ $destination . '_error' ] = 'No upload handler for ' . $destination;
							$engine->save_state( $state );
							break;
						}

						if ( isset( $upload_state['status'] ) && 'error' === $upload_state['status'] ) {
							$err = $upload_state['error'] ?? 'Upload failed for ' . $destination;
							\BackupEase\Logger::error( $err );
							$failed_destinations[] = $destination;
							$state['progress']     = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'end_pct', 100.0 ) );
							$state['failed_destinations']       = $failed_destinations;
							$state[ $destination . '_error' ] = (string) $err;
							$engine->save_state( $state );
							break;
						}

						$state = array_merge( $state, $upload_state );
						$engine->save_state( $state );
						$attempt++;
					}

					if ( empty( $state[ $complete_key ] ) && ! in_array( $destination, $failed_destinations, true ) ) {
						$failed_destinations[]            = $destination;
						$state['failed_destinations']     = $failed_destinations;
						$state[ $destination . '_error' ] = 'The upload did not finish.';
						$engine->save_state( $state );
					}

					if ( ! empty( $state[ $complete_key ] ) ) {
						/* translators: %s: storage destination name */
						\BackupEase\Logger::info( sprintf( __( 'Uploaded to %s', 'backupease' ), $label ) );
						$uploads_complete[] = $destination;
						/* translators: %s: storage destination name */
						$state['phase']            = Msg::t( static fn() => __( 'Uploaded to %s', 'backupease' ), $label );
						$state['progress']         = max( (float) ( $state['progress'] ?? 0 ), $slot_pct( $slot_map, $destination, 'end_pct', 100.0 ) );
						$state['uploads_complete'] = $uploads_complete;
						$engine->save_state( $state );
					}
				}
			}

			$has_local_files = ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) ||
							   ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) );

			if ( empty( $uploads_complete ) && ! empty( $failed_destinations ) ) {
				throw new \Exception(
					Msg::t(
						/* translators: %s: comma-separated list of failed storage destinations */
						static fn() => __( 'All upload destinations failed: %s. The backup was not stored.', 'backupease' ),
						implode( ', ', array_map( [ \BackupEase\Plugin::class, 'get_storage_label' ], array_unique( $failed_destinations ) ) )
					)
				);
			}

			if ( empty( $uploads_complete ) && ! $has_local_files ) {
				throw new \Exception( Msg::t( static fn() => __( 'Backup failed: no storage providers succeeded and no local files', 'backupease' ) ) );
			}

			self::lift_time_limit();

			$state['status']     = 'complete';
			$state['phase']      = empty( $failed_destinations )
				? Msg::t( static fn() => __( 'Backup completed successfully', 'backupease' ) )
				: \BackupEase\BackupEngine::completed_phase( $failed_destinations );
			$state['failed_destinations'] = array_values( array_unique( $failed_destinations ) );
			$state['progress']   = 100;
			$state['files_done'] = $state['files_total'] ?? 0;
			$db_bytes            = ! empty( $state['db_file'] )  && file_exists( $state['db_file'] )  ? (int) @filesize( $state['db_file'] )  : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$zip_bytes           = ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ? (int) @filesize( $state['zip_file'] ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $db_bytes > 0 || $zip_bytes > 0 ) {
				$state['bytes_total']     = $db_bytes + $zip_bytes;
				$state['bytes_processed'] = $db_bytes + $zip_bytes;
			}
			$state['completed_at'] = wp_date( 'Y-m-d H:i:s' );

			if ( ! empty( $failed_destinations ) ) {
				\BackupEase\Logger::warning( 'Backup completed with some upload failures: ' . implode( ', ', $failed_destinations ) );
			}

			if ( empty( $failed_destinations ) ) {
				$raw_settings = get_option( 'backupease_settings', [] );
				if ( isset( $raw_settings['google_drive_auth_error'] ) ) {
					unset( $raw_settings['google_drive_auth_error'], $raw_settings['google_drive_auth_error_time'] );
					update_option( 'backupease_settings', $raw_settings );
				}
			}

			$lock_file = $engine->get_staging_dir() . '/save-history.lock';

			if ( file_exists( $lock_file ) && ( time() - (int) @filemtime( $lock_file ) ) > 30 ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				\BackupEase\Logger::warning( 'Removing stale save-history.lock left by a previous run' );
				wp_delete_file( $lock_file );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$lock_fp   = @fopen( $lock_file, 'x' );

			if ( false !== $lock_fp ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $lock_fp );
				$disk_state = $engine->get_state();
				if ( ! empty( $disk_state['backup_history_id'] ) ) {
					$backup_id                  = $disk_state['backup_history_id'];
					$state['backup_history_id'] = $backup_id;
				} else {
					$backup_id = \BackupEase\BackupHistory::save_backup(
						[
							'started_at'                => $state['started_at'] ?? wp_date( 'Y-m-d H:i:s' ),
							'completed_at'              => $state['completed_at'],
							'method'                    => 'wpcli',
							'trigger'                   => $state['trigger'] ?? 'manual',
							'label'                     => $state['label'] ?? '',
							'schedule_id'               => $state['schedule_id'] ?? '',
							'db_file'                   => $state['db_file'] ?? '',
							'zip_file'                  => $state['zip_file'] ?? '',
							'include_db'                => (bool) ( $state['include_db'] ?? true ),
							'include_files'             => (bool) ( $state['include_files'] ?? true ),
							'status'                    => 'complete',
							'storage_locations'         => $uploads_complete,
							'failed_destinations'       => $failed_destinations,
							'googledrive_db_file_id'    => $state['googledrive_db_file_id'] ?? '',
							'googledrive_zip_file_id'   => $state['googledrive_zip_file_id'] ?? '',
							'defer_index'               => true,
						]
					);

					if ( false === $backup_id ) {
						\BackupEase\Logger::error( 'Failed to save backup history record (wp_insert_post failed); backup files are on disk but will not appear in Recent Backups' );
					}

					$state['backup_history_id'] = $backup_id;
					$engine->save_state( $state );
				}
				wp_delete_file( $lock_file );
			} else {
				$attempts = 0;
				do {
					usleep( 200000 );
					$disk_state = $engine->get_state();
					$backup_id  = $disk_state['backup_history_id'] ?? null;
					$attempts++;
				} while ( empty( $backup_id ) && $attempts < 15 );

				if ( ! empty( $backup_id ) ) {
					$state['backup_history_id'] = $backup_id;
				} else {
					\BackupEase\Logger::error( 'Backup history was not written by concurrent process within timeout; backup files are on disk but will not appear in Recent Backups' );
					$backup_id = 0;
				}
			}

			$state = $engine->run_completion_once( $state );

			if ( ! empty( $backup_id ) && ! empty( $failed_destinations ) ) {
				\BackupEase\Logger::warning( 'Backup completed with errors (upload failed: ' . implode( ', ', $failed_destinations ) . ')' );
				WP_CLI::warning( __( 'Backup completed with errors: some uploads failed.', 'backupease' ) );
				$this->halt_for_failed_uploads( $failed_destinations );
			} elseif ( ! empty( $backup_id ) ) {
				\BackupEase\Logger::info( 'Backup completed successfully' );
				WP_CLI::success( __( 'Backup completed successfully!', 'backupease' ) );
			} else {
				\BackupEase\Logger::error( 'Backup completed but the history record could not be saved; files remain on disk' );
				WP_CLI::warning( __( 'Backup completed but the history record could not be saved; files remain on disk', 'backupease' ) );
				if ( ! empty( $failed_destinations ) ) {
					$this->halt_for_failed_uploads( $failed_destinations );
				}
			}
		} catch ( \Exception $e ) {
			if ( false !== strpos( $e->getMessage(), 'Google Drive authentication failed' ) ) {
				\BackupEase\Plugin::record_google_drive_auth_error( $e->getMessage() );
			}

			$is_cancelled = BackupEngine::cancel_message() === $e->getMessage() || false !== strpos( $e->getMessage(), 'cancelled' );

			if ( $is_cancelled ) {
				$state['cancelled'] = true;

				if ( ! empty( $state['db_file'] ) && file_exists( $state['db_file'] ) ) {
					wp_delete_file( $state['db_file'] );
				}
				if ( ! empty( $state['zip_file'] ) && file_exists( $state['zip_file'] ) ) {
					wp_delete_file( $state['zip_file'] );
				}
			}

			$engine->fail_backup(
				$state,
				$e->getMessage(),
				$is_cancelled ? 'cancellation' : 'execution (WP-CLI background process)'
			);

			WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * Dump database only
	 *
	 * ## OPTIONS
	 *
	 * [--output=<file>]
	 * : Output SQL file path
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease dump_database
	 *     wp backupease dump_database --output=/tmp/database.sql
	 *
	 * @when after_wp_load
	 */
	public function dump_database( $args, $assoc_args ) {
		$output_file = $assoc_args['output'] ?? Paths::get_staging_dir() . '/database-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '-' . Paths::get_random_suffix() . '.sql';

		WP_CLI::log( __( 'Starting database dump...', 'backupease' ) );

		$dumper = new DatabaseDumper();
		$result = $dumper->start_dump( $output_file );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		if ( ! $dumper->used_php_fallback() ) {
			WP_CLI::success(
				sprintf(
					/* translators: %s: file path */
					__( 'Database dumped to: %s', 'backupease' ),
					$output_file
				)
			);
			return;
		}

		while ( true ) {
			$chunk_result = $dumper->process_chunk();

			if ( is_wp_error( $chunk_result ) ) {
				WP_CLI::error( $chunk_result->get_error_message() );
			}

			if ( ! empty( $chunk_result['complete'] ) ) {
				break;
			}

			WP_CLI::log( $chunk_result['message'] ?? __( 'Processing...', 'backupease' ) );
		}

		WP_CLI::success(
			sprintf(
				/* translators: %s: file path */
				__( 'Database dumped to: %s', 'backupease' ),
				$output_file
			)
		);
	}

	/**
	 * Create files archive only
	 *
	 * ## OPTIONS
	 *
	 * [--output=<file>]
	 * : Output file path. The archive follows the compression format chosen in the settings
	 * (.zip, .tar.gz or .tar.zst). A path ending in .zip always writes a ZIP.
	 *
	 * [--source=<dir>]
	 * : Source directory to archive. Defaults to the site root.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease create_archive
	 *     wp backupease create_archive --output=/tmp/files.zip
	 *
	 * @when after_wp_load
	 */
	public function create_archive( $args, $assoc_args ) {
		$source_dir = $assoc_args['source'] ?? Paths::get_site_root();

		WP_CLI::log( __( 'Starting archive creation...', 'backupease' ) );

		$settings   = \BackupEase\Plugin::get_settings();
		$exclusions = $settings['exclusions'] ?? [];

		$builder   = apply_filters( 'backupease_make_archive_builder', new ArchiveBuilder(), $settings );
		$extension = $builder->get_archive_extension();

		if ( isset( $assoc_args['output'] ) ) {
			$output_file = (string) $assoc_args['output'];

			if ( 'zip' !== $extension && 1 !== preg_match( '/\.' . preg_quote( $extension, '/' ) . '$/i', $output_file ) ) {
				if ( 1 === preg_match( '/\.zip$/i', $output_file ) ) {
					$builder = new ArchiveBuilder();
				} else {
					WP_CLI::error(
						sprintf(
							/* translators: 1: archive extension, 2: archive extension */
							__( 'The archive format is set to .%1$s, so the output file must end in .%2$s (or .zip for a ZIP).', 'backupease' ),
							$extension, $extension
						)
					);
				}
			}
		} else {
			$output_file = Paths::get_staging_dir() . '/files-' . Paths::get_domain_slug() . '-' . current_time( 'Y-m-d-H-i-s' ) . '-' . Paths::get_random_suffix() . '.' . $extension;
		}

		$result = $builder->start_archive( $output_file, $source_dir, $exclusions );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		while ( true ) {
			$chunk_result = $builder->process_chunk();

			if ( is_wp_error( $chunk_result ) ) {
				WP_CLI::error( $chunk_result->get_error_message() );
			}

			if ( ! empty( $chunk_result['complete'] ) ) {
				break;
			}

			WP_CLI::log(
				sprintf(
					'%s (%d%%)',
					$chunk_result['message'] ?? __( 'Processing...', 'backupease' ),
					$chunk_result['progress'] ?? 0
				)
			);
		}

		WP_CLI::success(
			sprintf(
				/* translators: %s: file path */
				__( 'Archive created: %s', 'backupease' ),
				$output_file
			)
		);
	}

	/**
	 * Get backup status
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease status
	 *
	 * @when after_wp_load
	 */
	public function status( $args, $assoc_args ) {
		$engine = BackupEngine::get_instance();
		$status = $engine->get_backup_status();

		if ( ! $status ) {
			WP_CLI::log( __( 'No active backup process', 'backupease' ) );
			return;
		}

		WP_CLI::log( __( 'Current backup status:', 'backupease' ) );
		WP_CLI::log(
			'  ' . sprintf(
				/* translators: %s: backup status */
				__( 'Status: %s', 'backupease' ),
				$status['status']
			)
		);
		WP_CLI::log(
			'  ' . sprintf(
				/* translators: %d: percent complete */
				__( 'Progress: %d%%', 'backupease' ),
				$status['progress']
			)
		);
		WP_CLI::log(
			'  ' . sprintf(
				/* translators: %s: current backup phase */
				__( 'Phase: %s', 'backupease' ),
				$status['phase']
			)
		);
		WP_CLI::log(
			'  ' . sprintf(
				/* translators: %s: start time */
				__( 'Started: %s', 'backupease' ),
				$status['started_at'] ?? __( 'Unknown', 'backupease' )
			)
		);

		if ( ! empty( $status['error'] ) ) {
			WP_CLI::log(
				'  ' . sprintf(
					/* translators: %s: error message */
					__( 'Error: %s', 'backupease' ),
					$status['error']
				)
			);
		}

		if ( in_array( $status['status'] ?? '', BackupEngine::get_running_statuses(), true ) ) {
			WP_CLI::log( __( 'If this backup is stuck and its process is gone, stop it with: wp backupease cancel', 'backupease' ) );
		}
	}

	/**
	 * Cancel the running backup
	 *
	 * Marks the backup as cancelled and stops its zip or database export process. Use it
	 * for a backup that is stuck on a phase after its process died: the next backup can
	 * then start.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease cancel
	 *
	 * @when after_wp_load
	 */
	public function cancel( $args, $assoc_args ) {
		$result = BackupEngine::get_instance()->cancel_backup();

		if ( empty( $result['cancelled'] ) ) {
			WP_CLI::log( (string) $result['message'] );
			return;
		}

		WP_CLI::success( (string) $result['message'] );
	}

	/**
	 * Remove leftovers from the staging directory
	 *
	 * Deletes only files no backup record points to (temp files and dumps left
	 * by a stopped run). Finished backups, the log and the Undo data are kept. Does nothing
	 * while a backup or a restore is running.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease cleanup
	 *
	 * @when after_wp_load
	 */
	public function cleanup( $args, $assoc_args ) {
		if ( BackupEngine::is_backup_running() || \BackupEase\Restore\RestoreEngine::is_restore_running() ) {
			WP_CLI::error( __( 'A backup or restore is running. Try again when it has finished, or stop a stuck run with: wp backupease cancel', 'backupease' ) );
		}

		$result = \BackupEase\BackupHistory::cleanup_orphaned_files();

		$message = sprintf(
			/* translators: 1: number of files removed, 2: size freed. */
			__( 'Removed %1$d leftover file(s), %2$s freed.', 'backupease' ),
			$result['count'],
			\BackupEase\BackupHistory::format_size( $result['size'] )
		);

		\BackupEase\Logger::info( 'CLI cleanup: ' . $message );

		WP_CLI::success( $message );
	}

	/**
	 * List recorded backups
	 *
	 * Prints the newest backups first: ID, date, type, status, size and the
	 * places each backup is stored.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum number of backups to list. Default 50. Use 0 for all.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease list
	 *     wp backupease list --format=json
	 *     wp backupease list --limit=0 --format=csv
	 *
	 * @subcommand list
	 * @when after_wp_load
	 */
	public function list_( $args, $assoc_args ) {
		$limit = 50;
		if ( isset( $assoc_args['limit'] ) ) {
			if ( ! ctype_digit( (string) $assoc_args['limit'] ) ) {
				WP_CLI::error( __( '--limit must be a whole number, 0 or more', 'backupease' ) );
			}
			$limit = (int) $assoc_args['limit'];
		}
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$items    = [];
		$page     = 1;
		$per_page = 100;

		while ( 0 === $limit || count( $items ) < $limit ) {
			$backups = \BackupEase\BackupHistory::get_recent_backups( $per_page, $page );
			if ( empty( $backups ) ) {
				break;
			}

			foreach ( $backups as $backup ) {
				$bytes   = (int) ( $backup['db_size'] ?? 0 ) + (int) ( $backup['zip_size'] ?? 0 );
				$items[] = [
					'id'      => (int) $backup['id'],
					'date'    => (string) ( $backup['completed_at'] ? $backup['completed_at'] : $backup['started_at'] ),
					'type'    => (string) $backup['trigger'],
					'status'  => (string) $backup['status'],
					'size'    => \BackupEase\BackupHistory::format_size( $bytes ),
					'bytes'   => $bytes,
					'storage' => implode( ',', array_map( 'strval', (array) $backup['storage_locations'] ) ),
				];
				if ( $limit > 0 && count( $items ) >= $limit ) {
					break 2;
				}
			}

			if ( count( $backups ) < $per_page ) {
				break;
			}
			++$page;
		}

		if ( empty( $items ) && 'table' === $format ) {
			WP_CLI::log( __( 'No backups found', 'backupease' ) );
			return;
		}

		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', wp_list_pluck( $items, 'id' ) ) );
			return;
		}

		WP_CLI\Utils\format_items( $format, $items, [ 'id', 'date', 'type', 'status', 'size', 'bytes', 'storage' ] );
	}

	/**
	 * Show Google Drive free space and the backup files in the folder
	 *
	 * Prints the exact total, used and free bytes of the connected Google Drive
	 * account, then the backup files in the configured folder, newest first. Only
	 * files named "database-*" or "files-*" are listed, and at most 1000 files are
	 * returned, so --limit=0 means the newest 1000. An unlimited account shows
	 * total 0 and free 0 in json (the table prints "unlimited" for both). Nothing in
	 * Drive is changed.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum number of files to list. Default 50. Use 0 for the maximum, 1000.
	 *
	 * [--format=<format>]
	 * : Output format. Json gives one object with the quota and the files.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease drive
	 *     wp backupease drive --format=json
	 *     wp backupease drive --limit=0 --format=csv
	 *
	 * @when after_wp_load
	 */
	public function drive( $args, $assoc_args ) {
		$limit = 50;
		if ( isset( $assoc_args['limit'] ) ) {
			if ( ! ctype_digit( (string) $assoc_args['limit'] ) ) {
				WP_CLI::error( __( '--limit must be a whole number, 0 or more', 'backupease' ) );
			}
			$limit = (int) $assoc_args['limit'];
		}
		if ( 0 === $limit || $limit > 1000 ) {
			$limit = 1000;
		}
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$drive = $this->get_drive_provider();
		if ( is_wp_error( $drive ) && 'missing_credentials' !== $drive->get_error_code() ) {
			WP_CLI::error( $drive->get_error_message() );
		}
		if ( is_wp_error( $drive ) || ! $drive->is_authenticated() ) {
			WP_CLI::error( __( 'Google Drive is not connected', 'backupease' ) );
		}

		$quota = $drive->get_storage_quota();
		if ( is_wp_error( $quota ) ) {
			WP_CLI::error( $quota->get_error_message() );
		}
		$total = (int) ( $quota['total'] ?? 0 );
		$used  = (int) ( $quota['used'] ?? 0 );
		$free  = (int) ( $quota['free'] ?? 0 );
		if ( 0 === $total ) {
			$free = 0;
		}

		$files = $drive->list_backups( $limit );
		if ( is_wp_error( $files ) ) {
			WP_CLI::error( $files->get_error_message() );
		}

		$items = [];
		foreach ( (array) $files as $file ) {
			$bytes   = (int) ( $file['size'] ?? 0 );
			$items[] = [
				'id'      => (string) $file['id'],
				'name'    => (string) $file['name'],
				'type'    => (string) $file['type'],
				'bytes'   => $bytes,
				'size'    => size_format( $bytes ),
				'created' => (string) $file['created_at'],
			];
		}

		if ( 'json' === $format ) {
			WP_CLI::line(
				wp_json_encode(
					[
						'total' => $total,
						'used'  => $used,
						'free'  => $free,
						'files' => $items,
					]
				)
			);
			return;
		}

		if ( 'table' === $format ) {
			WP_CLI::log(
				sprintf(
					/* translators: 1: total space (or "unlimited"), 2: used bytes, 3: free space (or "unlimited") */
					__( 'Total: %1$s. Used: %2$s bytes. Free: %3$s.', 'backupease' ),
					0 === $total ? __( 'unlimited', 'backupease' ) : $total . ' bytes',
					$used,
					0 === $total ? __( 'unlimited', 'backupease' ) : $free . ' bytes'
				)
			);
			if ( empty( $items ) ) {
				WP_CLI::log( __( 'No backup files found', 'backupease' ) );
				return;
			}
		}

		WP_CLI\Utils\format_items( $format, $items, [ 'id', 'name', 'type', 'bytes', 'size', 'created' ] );
	}

	/**
	 * Creates the Google Drive provider used by the drive command and signs it in with the saved keys.
	 *
	 * @return \BackupEase\StorageProviders\GoogleDrive|\WP_Error The signed-in provider, or the sign-in error.
	 */
	protected function get_drive_provider() {
		$drive    = $this->new_drive_provider();
		$settings = \BackupEase\Plugin::get_settings();

		$auth_result = $drive->authenticate(
			[
				'access_token'  => $settings['google_drive_token'] ?? '',
				'refresh_token' => $settings['google_drive_refresh'] ?? '',
				'client_id'     => $settings['google_drive_client_id'] ?? '',
				'client_secret' => $settings['google_drive_client_secret'] ?? '',
				'folder_id'     => \BackupEase\StorageProviders\GoogleDrive::clean_folder_id( (string) ( $settings['google_drive_folder_id'] ?? '' ) ),
			]
		);
		if ( is_wp_error( $auth_result ) ) {
			return $auth_result;
		}

		return $drive;
	}

	/**
	 * Builds an empty Google Drive provider. Tests replace this to swap in a fake.
	 *
	 * @return \BackupEase\StorageProviders\GoogleDrive
	 */
	protected function new_drive_provider() {
		return new \BackupEase\StorageProviders\GoogleDrive();
	}

	/**
	 * Check that a backup can be restored
	 *
	 * Runs the same check as "Verify backup" on the Restore tab. A backup that has a
	 * database is checked by loading that database into temporary tables, which are
	 * removed afterwards. A backup of files alone is checked by reading its archive.
	 * A backup kept only in remote storage is downloaded first. Nothing on the site
	 * is changed. The command exits with an error when the backup cannot be restored.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : ID of the backup to check. See the IDs with `wp backupease list`.
	 *
	 * [--latest]
	 * : Check the newest backup instead of giving an ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease verify 123
	 *     wp backupease verify --latest
	 *
	 * @when after_wp_load
	 */
	public function verify( $args, $assoc_args ) {
		$backup_id = isset( $args[0] ) ? absint( $args[0] ) : 0;

		if ( ! $backup_id && ! empty( $assoc_args['latest'] ) ) {
			$newest = \BackupEase\BackupHistory::get_recent_backups( 1 );

			if ( empty( $newest ) ) {
				WP_CLI::error( __( 'No backups found', 'backupease' ) );
			}

			$backup_id = (int) $newest[0]['id'];
			$points    = RestorePoints::get_all( 1 );

			if ( empty( $points ) || (int) $points[0]['id'] !== $backup_id ) {
				/* translators: %d: backup ID */
				WP_CLI::error( sprintf( __( 'The newest backup, #%d, failed or has no files left to check.', 'backupease' ), $backup_id ) );
			}
		}

		if ( ! $backup_id ) {
			WP_CLI::error( __( 'Give a backup ID, or --latest for the newest backup. See the IDs with: wp backupease list', 'backupease' ) );
		}

		$engine = RestoreEngine::get_instance();
		$last   = $engine->get_status();

		$ended = [ RestoreEngine::STATE_COMPLETE, RestoreEngine::STATE_ERROR, RestoreEngine::STATE_IDLE ];

		if ( ! empty( $last['can_undo'] ) || '' !== (string) ( $last['undo_error'] ?? '' ) ) {
			WP_CLI::error( __( 'A finished restore is still waiting to be kept or undone. Decide that on the Restore tab first, then check the backup.', 'backupease' ) );
		}

		if ( ! in_array( $last['status'], $ended, true ) ) {
			WP_CLI::error( __( 'A restore is already running. Wait for it to finish before starting another.', 'backupease' ) );
		}

		$result = $engine->start( $backup_id, RestoreEngine::MODE_VERIFY );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		/* translators: %d: backup ID */
		WP_CLI::log( sprintf( __( 'Checking backup #%d', 'backupease' ), $backup_id ) );

		$phase    = '';
		$updated  = 0;
		$previous = [];

		while ( true ) {
			$result = $engine->process_step();

			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}

			if ( in_array( $result['status'], $ended, true ) ) {
				break;
			}

			if ( $phase !== $result['phase'] ) {
				$phase = (string) $result['phase'];
				WP_CLI::log( $phase );
			}

			$state = $engine->get_state();
			$stamp = (int) ( $state['last_updated_at'] ?? time() );

			if ( ( time() - $stamp ) > 10 * MINUTE_IN_SECONDS ) {
				$engine->cancel();
				$engine->process_step();
				$engine->dismiss();
				WP_CLI::error( __( 'The check stopped making progress and was cancelled.', 'backupease' ) );
			}

			if ( $stamp === $updated && $result === $previous ) {
				usleep( 250000 );
			}

			$updated  = $stamp;
			$previous = $result;
		}

		$engine->dismiss();

		foreach ( (array) $result['warnings'] as $warning ) {
			WP_CLI::warning( (string) $warning );
		}

		if ( RestoreEngine::STATE_COMPLETE !== $result['status'] ) {
			$error = (string) $result['error'];

			if ( '' === $error ) {
				$error = __( 'The check ended without a result.', 'backupease' );
			}

			/* translators: 1: backup ID, 2: what is wrong with the backup */
			WP_CLI::error( sprintf( __( 'Backup #%1$d cannot be restored: %2$s', 'backupease' ), $backup_id, $error ) );
		}

		$report = (array) $result['report'];

		if ( ! empty( $report['files'] ) ) {
			/* translators: 1: number of files */
			$detail = sprintf( __( 'Checked %1$d files. The archive is readable and complete.', 'backupease' ), (int) $report['files'] );
		} elseif ( ! empty( $report['partial'] ) ) {
			/* translators: 1: number of tables */
			$detail = sprintf( __( 'Checked %1$d database tables. This backup holds part of a database rather than a whole site, so restoring it replaces those tables and leaves the rest of your database alone.', 'backupease' ), (int) ( $report['tables'] ?? 0 ) );
		} else {
			/* translators: 1: number of tables, 2: number of settings */
			$detail = sprintf( __( 'Checked %1$d database tables and %2$d settings. The backup is readable and complete.', 'backupease' ), (int) ( $report['tables'] ?? 0 ), (int) ( $report['options'] ?? 0 ) );
		}

		/* translators: 1: backup ID, 2: what was checked */
		WP_CLI::success( sprintf( __( 'Backup #%1$d can be restored. %2$s', 'backupease' ), $backup_id, $detail ) );
	}

	/**
	 * Restore a backup over this site
	 *
	 * Runs the same restore as the Restore tab, and prints each phase. The site's
	 * database and files are replaced, so the command asks first. A finished
	 * restore can be kept with --keep or undone with --undo, for up to 24 hours.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : ID of the backup to restore. See the IDs with `wp backupease list`.
	 *
	 * [--latest]
	 * : Restore the newest backup instead of giving an ID.
	 *
	 * [--database-only]
	 * : Restore only the database.
	 *
	 * [--files-only]
	 * : Restore only the files.
	 *
	 * [--keep]
	 * : Keep the last finished restore and remove its undo copy.
	 *
	 * [--undo]
	 * : Put the site back the way it was before the last finished restore.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease restore 123
	 *     wp backupease restore --latest --database-only --yes
	 *     wp backupease restore --keep
	 *     wp backupease restore --undo
	 *
	 * @when after_wp_load
	 */
	public function restore( $args, $assoc_args ) {
		$engine = RestoreEngine::get_instance();

		if ( ! empty( $assoc_args['keep'] ) && ! empty( $assoc_args['undo'] ) ) {
			WP_CLI::error( __( 'Use --keep or --undo, not both.', 'backupease' ) );
		}

		if ( ! empty( $assoc_args['keep'] ) ) {
			if ( empty( $engine->get_status()['can_undo'] ) ) {
				WP_CLI::error( __( 'There is no finished restore to keep.', 'backupease' ) );
			}

			$result = $engine->confirm();
			WP_CLI::success( $result['message'] );

			return;
		}

		if ( ! empty( $assoc_args['undo'] ) ) {
			if ( empty( $engine->get_status()['can_undo'] ) ) {
				WP_CLI::error( __( 'There is no finished restore to undo.', 'backupease' ) );
			}

			WP_CLI::confirm( __( 'Put this site back the way it was before the last restore?', 'backupease' ), $assoc_args );

			$result = $engine->undo();

			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}

			WP_CLI::log( $result['message'] );

			$result = $this->drive_restore_run( $engine );

			foreach ( (array) $result['warnings'] as $warning ) {
				WP_CLI::warning( (string) $warning );
			}

			if ( RestoreEngine::STATE_IDLE !== $result['status'] ) {
				$error = '' !== (string) $result['undo_error'] ? (string) $result['undo_error'] : (string) $result['error'];

				if ( '' === $error ) {
					$error = __( 'The undo ended without a result.', 'backupease' );
				}

				WP_CLI::error( $error );
			}

			WP_CLI::success( __( 'The site is back the way it was before the restore.', 'backupease' ) );

			return;
		}

		if ( ! empty( $assoc_args['database-only'] ) && ! empty( $assoc_args['files-only'] ) ) {
			WP_CLI::error( __( 'Use --database-only or --files-only, not both. Leave both out to restore the database and the files.', 'backupease' ) );
		}

		if ( isset( $args[0] ) && ( ! ctype_digit( (string) $args[0] ) || 0 === (int) $args[0] ) ) {
			WP_CLI::error(
				sprintf(
					/* translators: %s: the value that was given */
					__( '"%s" is not a backup ID. Use the IDs shown by wp backupease list.', 'backupease' ),
					(string) $args[0]
				)
			);
		}

		$backup_id = isset( $args[0] ) ? (int) $args[0] : 0;

		if ( $backup_id && ! empty( $assoc_args['latest'] ) ) {
			WP_CLI::error( __( 'Use either a backup ID or --latest, not both.', 'backupease' ) );
		}

		if ( ! $backup_id && ! empty( $assoc_args['latest'] ) ) {
			$newest = \BackupEase\BackupHistory::get_recent_backups( 1 );

			if ( empty( $newest ) ) {
				WP_CLI::error( __( 'No backups found', 'backupease' ) );
			}

			$backup_id = (int) $newest[0]['id'];
			$points    = RestorePoints::get_all( 1 );

			if ( empty( $points ) || (int) $points[0]['id'] !== $backup_id ) {
				/* translators: %d: backup ID */
				WP_CLI::error( sprintf( __( 'The newest backup, #%d, failed or has no files left to restore. Give the ID of the backup to restore instead.', 'backupease' ), $backup_id ) );
			}
		}

		if ( ! $backup_id ) {
			WP_CLI::error( __( 'Give a backup ID, or --latest for the newest backup. See the IDs with: wp backupease list', 'backupease' ) );
		}

		$last  = $engine->get_status();
		$ended = [ RestoreEngine::STATE_COMPLETE, RestoreEngine::STATE_ERROR, RestoreEngine::STATE_IDLE ];

		if ( ! empty( $last['can_undo'] ) ) {
			WP_CLI::error( __( 'The last restore is still waiting to be kept or undone. Run wp backupease restore --keep or --undo first.', 'backupease' ) );
		}

		if ( '' !== (string) ( $last['undo_error'] ?? '' ) ) {
			/* translators: %s: why the site could not be put back */
			WP_CLI::error( sprintf( __( 'The last restore failed and could not put everything back: %s Open the Restore tab before starting another restore.', 'backupease' ), (string) $last['undo_error'] ) );
		}

		if ( ! in_array( $last['status'], $ended, true ) ) {
			WP_CLI::error( __( 'A restore is already running. Wait for it to finish before starting another.', 'backupease' ) );
		}

		$backup = RestorePoints::get( $backup_id );

		if ( null === $backup ) {
			WP_CLI::error( __( 'That backup could not be found.', 'backupease' ) );
		}

		if ( 'complete' !== $backup['status'] && '' !== $backup['status'] ) {
			/* translators: %d: backup ID */
			WP_CLI::error( sprintf( __( 'Backup #%d did not finish, so it cannot be restored.', 'backupease' ), $backup_id ) );
		}

		if ( ! RestorePoints::has_copy( $backup, 'db' ) && ! RestorePoints::has_copy( $backup, 'zip' ) ) {
			/* translators: %d: backup ID */
			WP_CLI::error( sprintf( __( 'Backup #%d has nothing left to restore.', 'backupease' ), $backup_id ) );
		}

		$include_db    = empty( $assoc_args['files-only'] ) && RestorePoints::has_copy( $backup, 'db' );
		$include_files = empty( $assoc_args['database-only'] ) && RestorePoints::has_copy( $backup, 'zip' );

		if ( ! empty( $assoc_args['database-only'] ) && ! $include_db ) {
			/* translators: %d: backup ID */
			WP_CLI::error( sprintf( __( 'Backup #%d has no database to restore.', 'backupease' ), $backup_id ) );
		}

		if ( ! empty( $assoc_args['files-only'] ) && ! $include_files ) {
			/* translators: %d: backup ID */
			WP_CLI::error( sprintf( __( 'Backup #%d has no files to restore.', 'backupease' ), $backup_id ) );
		}

		if ( $include_db && $include_files ) {
			$what = __( 'the database and the files', 'backupease' );
		} elseif ( $include_db ) {
			$what = __( 'the database', 'backupease' );
		} else {
			$what = __( 'the files', 'backupease' );
		}

		WP_CLI::confirm(
			sprintf(
				/* translators: 1: what is replaced, 2: backup ID, 3: backup date */
				__( 'Replace %1$s of this site with backup #%2$d from %3$s?', 'backupease' ),
				$what,
				$backup_id,
				(string) $backup['completed_at']
			),
			$assoc_args
		);

		$result = $engine->start( $backup_id, RestoreEngine::MODE_RESTORE, $include_db, $include_files );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		/* translators: %d: backup ID */
		WP_CLI::log( sprintf( __( 'Restoring backup #%d', 'backupease' ), $backup_id ) );

		$result = $this->drive_restore_run( $engine );

		foreach ( (array) ( $result['warnings'] ?? [] ) as $warning ) {
			WP_CLI::warning( (string) $warning );
		}

		if ( RestoreEngine::STATE_COMPLETE !== $result['status'] ) {
			$error = (string) ( $result['error'] ?? '' );

			if ( '' !== (string) ( $result['undo_error'] ?? '' ) ) {
				/* translators: %s: why the site could not be put back */
				WP_CLI::warning( sprintf( __( 'The site could not be put back the way it was: %s Open the Restore tab.', 'backupease' ), (string) $result['undo_error'] ) );
			}

			if ( '' === $error ) {
				$error = __( 'The restore ended without a result.', 'backupease' );
			}

			/* translators: 1: backup ID, 2: why the restore failed */
			WP_CLI::error( sprintf( __( 'The restore of backup #%1$d failed: %2$s', 'backupease' ), $backup_id, $error ) );
		}

		/* translators: %d: backup ID */
		WP_CLI::success( sprintf( __( 'Backup #%d restored.', 'backupease' ), $backup_id ) );

		$this->log_database_restore_notice( $backup_id, $include_db );

		if ( ! empty( $result['can_undo'] ) ) {
			WP_CLI::log( __( 'Check the site, then keep the restore with: wp backupease restore --keep', 'backupease' ) );
			/* translators: %d: number of hours */
			WP_CLI::log( sprintf( __( 'Or put the site back the way it was with: wp backupease restore --undo (possible for %d hours)', 'backupease' ), RestoreEngine::UNDO_LIFETIME_HOURS ) );
		}
	}

	/**
	 * Says why newer backups drop out of the list after a database restore.
	 *
	 * Backup records live in the database, so the restored one holds only those finished before this backup.
	 *
	 * @param int  $backup_id  Backup that was restored.
	 * @param bool $include_db Whether the database was part of the restore.
	 *
	 * @return void
	 */
	private function log_database_restore_notice( int $backup_id, bool $include_db ): void {
		if ( ! $include_db ) {
			return;
		}

		/* translators: %d: backup ID */
		WP_CLI::log( sprintf( __( 'The database now matches backup #%d, so this backup and any newer ones no longer show in Recent Backups or wp backupease list. Their files are still on disk.', 'backupease' ), $backup_id ) );
	}

	/**
	 * Step a restore or an undo until it ends, printing each phase.
	 *
	 * @param RestoreEngine $engine Restore engine.
	 *
	 * @return array Public state the run ended with.
	 */
	private function drive_restore_run( RestoreEngine $engine ): array {
		$ended    = [ RestoreEngine::STATE_COMPLETE, RestoreEngine::STATE_ERROR, RestoreEngine::STATE_IDLE ];
		$phase    = '';
		$updated  = 0;
		$previous = [];

		$database       = __( 'Putting the database back', 'backupease' );
		$database_shown = false;

		while ( true ) {
			$result = $engine->process_step();

			if ( is_wp_error( $result ) && 'no_restore' === $result->get_error_code() ) {
				return [
					'status'     => RestoreEngine::STATE_IDLE,
					'error'      => '',
					'undo_error' => '',
					'warnings'   => [],
					'can_undo'   => false,
				];
			}

			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}

			$state = $engine->get_state();

			if (
				! $database_shown
				&& ! empty( $state['swapped'] )
				&& empty( $state['undo_stage'] )
				&& in_array( $state['status'] ?? '', [ RestoreEngine::STATE_FINALIZING, RestoreEngine::STATE_COMPLETE ], true )
			) {
				$database_shown = true;
				WP_CLI::log( $database );
			}

			if ( in_array( $result['status'], $ended, true ) ) {
				return $result;
			}

			if ( $phase !== $result['phase'] ) {
				$phase = (string) $result['phase'];

				if ( $database !== $phase || ! $database_shown ) {
					WP_CLI::log( $phase );
				}

				$database_shown = $database_shown || $database === $phase;
			}

			$stamp = (int) ( $state['last_updated_at'] ?? time() );

			if ( ( time() - $stamp ) > 10 * MINUTE_IN_SECONDS ) {
				WP_CLI::error( __( 'The run has made no progress for 10 minutes. Open the Restore tab to see where it stopped.', 'backupease' ) );
			}

			if ( $stamp === $updated && $result === $previous ) {
				usleep( 250000 );
			}

			$updated  = $stamp;
			$previous = $result;
		}
	}

	/**
	 * Delete backups, their local files and their copies on every storage destination
	 *
	 * Does what the Delete button on Recent Backups does (remote copies on Pro
	 * destinations are only removed while BackupEase Pro is active). Prints one line per
	 * backup and exits with an error if any could not be deleted. Refuses while a
	 * backup or a restore is running.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more backup IDs, as shown by `wp backupease list`.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease delete 123
	 *     wp backupease delete 123 456 --yes
	 *
	 * @when after_wp_load
	 */
	public function delete( $args, $assoc_args ) {
		$ids = [];
		foreach ( (array) $args as $arg ) {
			if ( ! ctype_digit( (string) $arg ) || 0 === (int) $arg ) {
				WP_CLI::error(
					sprintf(
						/* translators: %s: the value that was given */
						__( '"%s" is not a backup ID. Use the IDs shown by wp backupease list.', 'backupease' ),
						(string) $arg
					)
				);
			}
			$ids[] = (int) $arg;
		}
		$ids = array_values( array_unique( $ids ) );

		if ( empty( $ids ) ) {
			WP_CLI::error( __( 'Give at least one backup ID.', 'backupease' ) );
		}

		WP_CLI::confirm(
			sprintf(
				/* translators: %s: comma separated backup IDs */
				__( 'Delete backup(s) %s from this site and every storage destination?', 'backupease' ),
				implode( ', ', $ids )
			),
			$assoc_args
		);

		if ( BackupEngine::is_backup_running() ) {
			WP_CLI::error( __( 'A backup is running. Wait for it to finish before deleting backups.', 'backupease' ) );
		}

		if ( \BackupEase\Restore\RestoreEngine::is_restore_running() ) {
			WP_CLI::error( __( 'A restore is running. Wait for it to finish before deleting backups.', 'backupease' ) );
		}

		$failed = 0;
		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( ! $post || \BackupEase\BackupHistory::POST_TYPE !== $post->post_type ) {
				++$failed;
				WP_CLI::warning(
					sprintf(
						/* translators: %d: backup ID */
						__( 'Backup %d: not found.', 'backupease' ),
						$id
					)
				);
				continue;
			}

			if ( \BackupEase\BackupHistory::delete_backup( $id ) ) {
				\BackupEase\Logger::info( sprintf( 'Backup #%d deleted from all storage locations (WP-CLI)', $id ) );
				WP_CLI::log(
					sprintf(
						/* translators: %d: backup ID */
						__( 'Backup %d: deleted.', 'backupease' ),
						$id
					)
				);
			} else {
				++$failed;
				WP_CLI::warning(
					sprintf(
						/* translators: %d: backup ID */
						__( 'Backup %d: could not be deleted from every destination. Check the Backup Log.', 'backupease' ),
						$id
					)
				);
			}
		}

		if ( $failed > 0 ) {
			WP_CLI::error(
				sprintf(
					/* translators: 1: number of failed backups, 2: number asked for */
					__( '%1$d of %2$d backups could not be deleted.', 'backupease' ),
					$failed,
					count( $ids )
				)
			);
		}

		WP_CLI::success(
			sprintf(
				/* translators: %d: number of backups */
				_n( '%d backup deleted.', '%d backups deleted.', count( $ids ), 'backupease' ),
				count( $ids )
			)
		);
	}

	/**
	 * Make a link to the emergency restore page, which restores a backup when WordPress cannot load.
	 *
	 * The link works once and expires in 24 hours. Opening it still asks for an
	 * administrator's username and password. Making a new link replaces the old one.
	 *
	 * ## OPTIONS
	 *
	 * [--backup=<id>]
	 * : Backup to preselect on the page. Defaults to the newest.
	 *
	 * [--close]
	 * : Close the current link and sign out of the page instead of making a link.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease emergency-link
	 *     wp backupease emergency-link --backup=123
	 *     wp backupease emergency-link --close
	 *
	 * @subcommand emergency-link
	 * @when after_wp_load
	 */
	public function emergency_link( $args, $assoc_args ) {
		if ( ! empty( $assoc_args['close'] ) ) {
			EmergencyLink::close();
			WP_CLI::success( __( 'Emergency restore link closed.', 'backupease' ) );

			return;
		}

		$result = EmergencyLink::create( isset( $assoc_args['backup'] ) ? absint( $assoc_args['backup'] ) : 0 );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::log( $result['url'] );

		if ( '' !== $result['problem'] ) {
			WP_CLI::warning( $result['problem'] );
		}

		WP_CLI::success(
			sprintf(
				/* translators: %s: expiry date and time */
				__( 'Emergency restore link made. It works once and expires on %s.', 'backupease' ),
				wp_date( 'Y-m-d H:i', $result['expires'] )
			)
		);
	}
}
