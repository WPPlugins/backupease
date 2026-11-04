<?php
namespace BackupEase\CLI;

use WP_CLI;
use BackupEase\BackupEngine;
use BackupEase\Msg;
use BackupEase\Paths;
use BackupEase\Backup\DatabaseDumper;
use BackupEase\Backup\ArchiveBuilder;
use BackupEase\Features\Scheduler;
use BackupEase\Restore\EmergencyLink;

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
	 * : Only backup files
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
	 * ## EXAMPLES
	 *
	 *     wp backupease run
	 *     wp backupease run --database-only
	 *     wp backupease run --storage=googledrive
	 *     wp backupease run --schedule=sched_abc12345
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
				'exclusions'      => isset( $schedule['excluded_files'] ) ? (array) $schedule['excluded_files'] : [],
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

		$result = $engine->start_backup( $storage_destinations, $include_db, $include_files, $trigger, '', $options );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::log( __( 'Backup initiated successfully.', 'backupease' ) );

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
				return;
			}

			if ( 'error' === $status['status'] ) {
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

		WP_CLI::error( __( 'Backup timeout - maximum iterations reached', 'backupease' ) );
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

					$folder_id = $drive_settings['google_drive_folder_id'] ?? '';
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

						$result = $drive->upload_file( $db_file_path, $db_file_name, $file_slot( $slot_map, 'googledrive', 'db' ) );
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

			do_action( 'backupease_after_backup_complete', $backup_id, $state );

			if ( ! empty( $backup_id ) && ! empty( $failed_destinations ) ) {
				\BackupEase\Logger::warning( 'Backup completed with errors (upload failed: ' . implode( ', ', $failed_destinations ) . ')' );
				WP_CLI::warning( __( 'Backup completed with errors: some uploads failed.', 'backupease' ) );
			} elseif ( ! empty( $backup_id ) ) {
				\BackupEase\Logger::info( 'Backup completed successfully' );
				WP_CLI::success( __( 'Backup completed successfully!', 'backupease' ) );
			} else {
				\BackupEase\Logger::error( 'Backup completed but the history record could not be saved; files remain on disk' );
				WP_CLI::warning( __( 'Backup completed but the history record could not be saved; files remain on disk', 'backupease' ) );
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
			WP_CLI::warning(
				sprintf(
					/* translators: %s: error message */
					__( 'Error: %s', 'backupease' ),
					$status['error']
				)
			);
		}
	}

	/**
	 * Clean up staging directory
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease cleanup
	 *
	 * @when after_wp_load
	 */
	public function cleanup( $args, $assoc_args ) {
		$file_handler = \BackupEase\FileHandler::get_instance();
		$result       = $file_handler->cleanup_staging( false );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( __( 'Staging directory cleaned up', 'backupease' ) );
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
