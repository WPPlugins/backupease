<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * BackupHistory Class
 * Manages backup records using WordPress custom post type
 */
class BackupHistory {
	/**
	 * Custom post type name
	 */
	const POST_TYPE = 'backupease_backup';

	/**
	 * True when the last delete_backup_from_provider() call found every file already gone,
	 * so it freed no space at the destination.
	 *
	 * @var bool
	 */
	private static $last_remote_delete_freed_nothing = false;

	/**
	 * Retention group of the restore points made before updates. Matches the key
	 * get_retention_group() builds for a run with that trigger.
	 */
	const RESTORE_POINT_GROUP = 'trigger:' . Features\UpdatePrompt::TRIGGER;

	/**
	 * Initialize backup history
	 */
	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_post_type' ] );

		Restore\RestorePointIndex::init();
	}

	/**
	 * Register custom post type for backups
	 */
	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'              => [
					'name'          => __( 'Backups', 'backupease' ),
					'singular_name' => __( 'Backup', 'backupease' ),
				],
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'query_var'           => false,
				'rewrite'             => false,
				'capability_type'     => 'post',
				'has_archive'         => false,
				'hierarchical'        => false,
				
				'supports'            => [ 'title' ],
			]
		);
	}

	/**
	 * Save a backup record
	 *
	 * @param array $data Backup data
	 *
	 * @return int|false Post ID on success, false on failure
	 */
	public static function save_backup( array $data ) {
		$post_id = wp_insert_post(
			[
				'post_type'   => self::POST_TYPE,
				'post_title'  => sprintf(
					'Backup - %s',
					current_time( 'Y-m-d H:i:s' )
				),
				'post_status' => 'publish',
			]
		);

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return false;
		}

		if ( isset( $data['started_at'] ) ) {
			update_post_meta( $post_id, '_backupease_started_at', $data['started_at'] );
		}

		if ( isset( $data['completed_at'] ) ) {
			update_post_meta( $post_id, '_backupease_completed_at', $data['completed_at'] );
		}

		if ( isset( $data['method'] ) ) {
			update_post_meta( $post_id, '_backupease_method', $data['method'] );
		}

		if ( isset( $data['trigger'] ) ) {
			update_post_meta( $post_id, '_backupease_trigger', $data['trigger'] );
		}

		if ( isset( $data['label'] ) && '' !== $data['label'] ) {
			update_post_meta( $post_id, '_backupease_label', sanitize_text_field( $data['label'] ) );
		}

		if ( ! empty( $data['schedule_id'] ) ) {
			update_post_meta( $post_id, '_backupease_schedule_id', sanitize_key( $data['schedule_id'] ) );
		}

		if ( isset( $data['db_file'] ) ) {
			$db_file = wp_normalize_path( $data['db_file'] );
			update_post_meta( $post_id, '_backupease_db_file', $db_file );

			if ( file_exists( $db_file ) ) {
				update_post_meta( $post_id, '_backupease_db_size', filesize( $db_file ) );
			}
		}

		if ( isset( $data['zip_file'] ) ) {
			$zip_file = wp_normalize_path( $data['zip_file'] );
			update_post_meta( $post_id, '_backupease_zip_file', $zip_file );

			if ( file_exists( $zip_file ) ) {
				update_post_meta( $post_id, '_backupease_zip_size', filesize( $zip_file ) );
			}
		}

		if ( isset( $data['include_db'] ) ) {
			update_post_meta( $post_id, '_backupease_include_db', $data['include_db'] ? '1' : '0' );
		}

		if ( isset( $data['include_files'] ) ) {
			update_post_meta( $post_id, '_backupease_include_files', $data['include_files'] ? '1' : '0' );
		}

		if ( isset( $data['status'] ) ) {
			update_post_meta( $post_id, '_backupease_status', $data['status'] );
		}

		if ( isset( $data['error'] ) ) {
			update_post_meta( $post_id, '_backupease_error', $data['error'] );
		}

		if ( isset( $data['storage_locations'] ) && is_array( $data['storage_locations'] ) ) {
			update_post_meta( $post_id, '_backupease_storage_locations', $data['storage_locations'] );
		}

		if ( isset( $data['googledrive_db_file_id'] ) && ! empty( $data['googledrive_db_file_id'] ) ) {
			update_post_meta( $post_id, '_backupease_googledrive_db_file_id', $data['googledrive_db_file_id'] );
		}

		if ( isset( $data['googledrive_zip_file_id'] ) && ! empty( $data['googledrive_zip_file_id'] ) ) {
			update_post_meta( $post_id, '_backupease_googledrive_zip_file_id', $data['googledrive_zip_file_id'] );
		}

		if ( isset( $data['failed_destinations'] ) && is_array( $data['failed_destinations'] ) && ! empty( $data['failed_destinations'] ) ) {
			update_post_meta( $post_id, '_backupease_failed_destinations', $data['failed_destinations'] );
		}

		if ( isset( $data['status'] ) && 'complete' === $data['status'] && empty( $data['defer_index'] ) ) {
			Restore\RestorePointIndex::backup_saved( $post_id );
		}

		return $post_id;
	}

	/**
	 * Backup records that point at a file, as their database dump or their archive.
	 *
	 * @param string $file       Path of the file, as stored or as the backup state holds it.
	 * @param int    $exclude_id Optional. Record to leave out.
	 *
	 * @return int[] Record IDs, newest first.
	 */
	public static function find_by_file( string $file, int $exclude_id = 0 ): array {
		if ( '' === $file ) {
			return [];
		}

		$file = wp_normalize_path( $file );

		$ids = get_posts(
			[
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Backup records only, a few dozen rows at most.
				'meta_query'             => [
					'relation' => 'OR',
					[
						'key'   => '_backupease_db_file',
						'value' => $file,
					],
					[
						'key'   => '_backupease_zip_file',
						'value' => $file,
					],
				],
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			]
		);

		return array_values( array_diff( array_map( 'intval', $ids ), [ $exclude_id ] ) );
	}

	/**
	 * Get backup count
	 *
	 * @return int Total number of backup records
	 */
	public static function get_backup_count(): int {
		$counts = wp_count_posts( self::POST_TYPE );
		return (int) ( $counts->publish ?? 0 );
	}

	/**
	 * Get recent backups with pagination support
	 *
	 * @param int $per_page Number of backups to retrieve per page (default: 10)
	 * @param int $page Page number, 1-indexed (default: 1)
	 *
	 * @return array Array of backup records
	 */
	public static function get_recent_backups( int $per_page = 10, int $page = 1 ): array {
		$offset = ( $page - 1 ) * $per_page;
		$posts = get_posts(
			[
				'post_type'               => self::POST_TYPE,
				'posts_per_page'          => $per_page,
				'offset'                  => $offset,
				'orderby'                 => 'date',
				'order'                   => 'DESC',
				'post_status'             => 'publish',
				'update_post_meta_cache'  => true,
				'update_post_term_cache'  => false,
			]
		);

		$backups = [];

		foreach ( $posts as $post ) {
			$meta     = get_post_meta( $post->ID );
			$db_file  = isset( $meta['_backupease_db_file'][0] ) ? Paths::resolve_backup_file_path( $meta['_backupease_db_file'][0] ) : '';
			$zip_file = isset( $meta['_backupease_zip_file'][0] ) ? Paths::resolve_backup_file_path( $meta['_backupease_zip_file'][0] ) : '';

			$storage_locations_raw = isset( $meta['_backupease_storage_locations'][0] )
				? maybe_unserialize( $meta['_backupease_storage_locations'][0] )
				: null;

			$failed_destinations_raw = isset( $meta['_backupease_failed_destinations'][0] )
				? maybe_unserialize( $meta['_backupease_failed_destinations'][0] )
				: [];

			$backups[] = [
				'id'                      => $post->ID,
				'started_at'              => $meta['_backupease_started_at'][0] ?? '',
				'completed_at'            => $meta['_backupease_completed_at'][0] ?? '',
				'method'                  => $meta['_backupease_method'][0] ?? '',
				'trigger'                 => $meta['_backupease_trigger'][0] ?? 'manual',
				'label'                   => $meta['_backupease_label'][0] ?? '',
				'db_file'                 => $db_file,
				'zip_file'                => $zip_file,
				'db_size'                 => $meta['_backupease_db_size'][0] ?? 0,
				'zip_size'                => $meta['_backupease_zip_size'][0] ?? 0,
				'status'                  => $meta['_backupease_status'][0] ?? '',
				'error'                   => $meta['_backupease_error'][0] ?? '',
				'db_exists'               => $db_file && file_exists( $db_file ),
				'zip_exists'              => $zip_file && file_exists( $zip_file ),
				'storage_locations'       => is_array( $storage_locations_raw ) ? array_values( $storage_locations_raw ) : [ 'local' ],
				'failed_destinations'     => is_array( $failed_destinations_raw ) ? $failed_destinations_raw : [],
				'googledrive_db_file_id'  => $meta['_backupease_googledrive_db_file_id'][0] ?? '',
				'googledrive_zip_file_id' => $meta['_backupease_googledrive_zip_file_id'][0] ?? '',
			];
		}

		return $backups;
	}

	/**
	 * Delete a backup record and its files from all storage providers
	 *
	 * @param int $post_id Post ID
	 *
	 * @return bool True on success, false on failure
	 */
	public static function delete_backup( int $post_id ): bool {
		$post = get_post( $post_id );

		if ( ! $post || $post->post_type !== self::POST_TYPE ) {
			return false;
		}

		$storage_locations = get_post_meta( $post_id, '_backupease_storage_locations', true );
		if ( empty( $storage_locations ) ) {
			$storage_locations = [ 'local' ];
		}

		$success = true;
		foreach ( $storage_locations as $provider ) {
			$result = self::delete_backup_from_provider( $post_id, $provider );
			if ( false === $result || is_wp_error( $result ) ) {
				$success = false;
			}
		}

		return $success;
	}

	/**
	 * Cleanup old backups based on retention policy (legacy - calls new provider-specific methods)
	 *
	 * @param array $context Optional. The run that just finished, as `trigger` and
	 *                       `schedule_id`. When given, local retention only looks at
	 *                       backups from that same source. Empty (the Run Cleanup
	 *                       button) checks every source, each against its own rule.
	 *
	 * @return array Stats about cleanup operation
	 */
	public static function cleanup_old_backups( array $context = [] ): array {
		if ( Restore\RestoreEngine::is_restore_running() ) {
			Logger::info( 'Cleanup skipped: a restore is running' );

			return [
				'deleted'        => 0,
				'kept'           => 0,
				'orphaned_count' => 0,
				'orphaned_size'  => 0,
				'failed_deleted' => 0,
				'message'        => __( 'A restore is running. Cleanup was skipped.', 'backupease' ),
			];
		}

		/**
		 * Storage providers whose retention policy runs during cleanup.
		 *
		 * Pro appends its own five slugs here. Only the provider list and the
		 * settings source differ between the plugins - the policy logic itself
		 * stays in cleanup_backups_by_provider() rather than being reimplemented
		 * per plugin, so a fix to the count/days guards applies everywhere.
		 *
		 * @param string[] $providers Provider slugs.
		 */
		$providers = apply_filters( 'backupease_retention_providers', [ 'local', 'googledrive' ] );

		$deleted_ids = [];
		$kept_ids    = [];

		foreach ( $providers as $provider ) {
			$results     = self::cleanup_backups_by_provider( (string) $provider, $context );
			$deleted_ids = array_merge( $deleted_ids, $results['deleted_ids'] );
			$kept_ids    = array_merge( $kept_ids, $results['kept_ids'] );
		}

		$deleted_ids   = array_unique( $deleted_ids );
		$total_deleted = count( $deleted_ids );
		$total_kept    = count( array_diff( array_unique( $kept_ids ), $deleted_ids ) );

		$orphaned = self::cleanup_orphaned_files();

		$orphaned_posts_deleted = self::cleanup_orphaned_posts();

		$failed_deleted = self::cleanup_failed_records();

		$message = sprintf(
			/* translators: 1: number of deleted backups, 2: number of kept backups */
			__( 'Deleted %1$d old backup(s), kept %2$d backup(s)', 'backupease' ),
			$total_deleted,
			$total_kept
		);

		if ( $orphaned['count'] > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: 1: number of unreferenced files removed, 2: total size freed (e.g. "45.3 MB") */
				__( 'Also removed %1$d unreferenced file(s) from the local backup folder (%2$s). They had no backup record.', 'backupease' ),
				$orphaned['count'],
				self::format_size( $orphaned['size'] )
			);
		}

		if ( $failed_deleted > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of old failed backup records removed */
				__( 'Also removed %d old failed backup record(s).', 'backupease' ),
				$failed_deleted
			);
		}

		return [
			'deleted'        => $total_deleted,
			'kept'           => $total_kept,
			'orphaned_count' => $orphaned['count'],
			'orphaned_size'  => $orphaned['size'],
			'failed_deleted' => $failed_deleted,
			'message'        => $message,
		];
	}

	/**
	 * Delete failure records once there are too many of them or they are old enough to be
	 * of no use, keeping the most recent ones so a user can still see what went wrong.
	 *
	 * @return int Number of failure records deleted.
	 */
	private static function cleanup_failed_records(): int {
		/**
		 * How many failure records to keep in the Backup Log.
		 *
		 * @param int $keep Number of most recent failure records to keep.
		 */
		$keep = max( 0, (int) apply_filters( 'backupease_failed_history_limit', 20 ) );

		$failed = get_posts(
			[
				'post_type'              => self::POST_TYPE,
				'posts_per_page'         => -1,
				'post_status'            => 'publish',
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'meta_key'               => '_backupease_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'             => 'failed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);

		$cutoff  = time() - ( 90 * DAY_IN_SECONDS );
		$deleted = 0;

		foreach ( $failed as $index => $post_id ) {
			$post_id  = (int) $post_id;
			$too_many = $index >= $keep;
			$too_old  = (int) get_post_time( 'U', true, $post_id ) < $cutoff;

			$locations = get_post_meta( $post_id, '_backupease_storage_locations', true );
			if ( $index > 0 && empty( $locations ) && ! self::has_pending_upload( $post_id ) ) {
				$file_handler = \BackupEase\FileHandler::get_instance();

				foreach ( [ '_backupease_db_file', '_backupease_zip_file' ] as $meta_key ) {
					$file = Paths::resolve_backup_file_path( get_post_meta( $post_id, $meta_key, true ) );

					if ( $file && file_exists( $file ) ) {
						$file_handler->delete_file( $file );
					}
				}
			}

			if ( ! $too_many && ! $too_old ) {
				continue;
			}

			wp_delete_post( $post_id, true );
			clean_post_cache( $post_id );

			if ( ! ( get_post( $post_id ) instanceof \WP_Post ) ) {
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * Whether a retry upload for this backup is running or waiting in the queue.
	 *
	 * @param int $post_id Backup post ID.
	 * @return bool
	 */
	private static function has_pending_upload( int $post_id ): bool {
		$active = get_option( 'backupease_active_uploads', [] );
		foreach ( is_array( $active ) ? array_keys( $active ) : [] as $slot ) {
			if ( (int) $slot === $post_id ) {
				return true;
			}
		}

		$queue = get_option( 'backupease_upload_queue', [] );
		foreach ( is_array( $queue ) ? $queue : [] as $item ) {
			if ( is_array( $item ) && isset( $item['backup_id'] ) && (int) $item['backup_id'] === $post_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Delete backup posts whose physical files no longer exist and that have no successful
	 * storage location. This covers backups that failed to upload to every destination
	 * (e.g. a cloud-only backup whose upload failed) and were subsequently purged from
	 * the staging directory by cleanup_orphaned_files().
	 *
	 * @return int Number of orphaned backup posts deleted.
	 */
	private static function cleanup_orphaned_posts(): int {
		$all_backups = get_posts(
			[
				'post_type'              => self::POST_TYPE,
				'posts_per_page'         => -1,
				'post_status'            => 'publish',
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			]
		);

		$deleted = 0;

		foreach ( $all_backups as $backup ) {
			if ( 'complete' !== get_post_meta( $backup->ID, '_backupease_status', true ) ) {
				continue;
			}

			$storage_locations = get_post_meta( $backup->ID, '_backupease_storage_locations', true );

			if ( ! is_array( $storage_locations ) ) {
				$storage_locations = [];
			}

			if ( in_array( 'local', $storage_locations, true ) ) {
				$db_file  = Paths::resolve_backup_file_path( get_post_meta( $backup->ID, '_backupease_db_file', true ) );
				$zip_file = Paths::resolve_backup_file_path( get_post_meta( $backup->ID, '_backupease_zip_file', true ) );

				$db_exists  = ! empty( $db_file ) && file_exists( $db_file );
				$zip_exists = ! empty( $zip_file ) && file_exists( $zip_file );

				if ( ! $db_exists && ! $zip_exists ) {
					$storage_locations = array_values( array_diff( $storage_locations, [ 'local' ] ) );
				}
			}

			if ( ! empty( $storage_locations ) ) {
				continue;
			}

			clean_post_cache( $backup->ID );
			wp_delete_post( $backup->ID, true );
			clean_post_cache( $backup->ID );

			if ( ! ( get_post( $backup->ID ) instanceof \WP_Post ) ) {
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * Collect all file paths that are referenced by backup history records.
	 *
	 * Each file is indexed twice: by normalized absolute path, and by basename.
	 * The full path is the precise match; the basename is a safety net, so that
	 * a stored path which no longer resolves - a host migration, a symlinked
	 * docroot, a legacy record written before path normalization - can never
	 * cause a live backup file to be deleted as an orphan.
	 *
	 * @return array Associative array of file paths and basenames (keys) owned
	 *               by backup records.
	 */
	private static function get_referenced_files(): array {
		$all_backups = get_posts(
			[
				'post_type'              => self::POST_TYPE,
				'posts_per_page'         => -1,
				'post_status'            => 'publish',
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			]
		);

		$referenced = [];

		foreach ( $all_backups as $backup ) {
			$db_file  = get_post_meta( $backup->ID, '_backupease_db_file', true );
			$zip_file = get_post_meta( $backup->ID, '_backupease_zip_file', true );

			foreach ( [ $db_file, $zip_file ] as $file ) {
				if ( empty( $file ) ) {
					continue;
				}

				$referenced[ wp_normalize_path( $file ) ] = true;
				$referenced[ wp_basename( $file ) ]       = true;
			}
		}

		return $referenced;
	}

	/**
	 * Scan the staging directory for files that no backup history record
	 * references, optionally deleting them.
	 *
	 * get_orphaned_files_info() is the UI preview for cleanup_orphaned_files(),
	 * so the two must always report the same set. They share this single scan
	 * rather than each carrying a copy of it, so that they cannot drift.
	 *
	 * @param bool $delete Whether to delete each orphan that is found.
	 *
	 * @return array { count: int, size: int }
	 */
	private static function scan_orphaned_files( bool $delete ): array {
		if ( BackupEngine::is_backup_running() ) {
			return [ 'count' => 0, 'size' => 0 ];
		}

		if ( Restore\RestoreEngine::is_restore_running() ) {
			return [ 'count' => 0, 'size' => 0 ];
		}

		$staging_dir = Paths::get_staging_dir();
		$count       = 0;
		$total_size  = 0;

		if ( ! is_dir( $staging_dir ) ) {
			return [ 'count' => 0, 'size' => 0 ];
		}

		$items = scandir( $staging_dir );
		if ( false === $items ) {
			return [ 'count' => 0, 'size' => 0 ];
		}

		$protected        = [ '.', '..', '.htaccess', 'index.php', 'web.config', Restore\RestorePointIndex::FILE_NAME, Restore\EmergencyAccess::FILE_NAME, Restore\EmergencyAccess::LOCK_NAME, BackupEngine::START_LOCK_NAME ];
		$referenced_files = self::get_referenced_files();

		foreach ( $items as $item ) {
			if ( in_array( $item, $protected, true ) ) {
				continue;
			}

			$file_path = wp_normalize_path( trailingslashit( $staging_dir ) . $item );

			if ( ! is_file( $file_path ) ) {
				continue;
			}

			$ext = strtolower( pathinfo( $item, PATHINFO_EXTENSION ) );

			if ( 'json' === $ext || 'log' === $ext ) {
				continue;
			}

			if ( ! preg_match( '/^(database|files)-.+\.(sql|zip|tar|gz|tgz|zst)$/i', $item ) ) {
				continue;
			}

			if ( isset( $referenced_files[ $file_path ] ) || isset( $referenced_files[ $item ] ) ) {
				continue;
			}

			$file_size = filesize( $file_path );

			if ( ! $delete ) {
				$count++;
				$total_size += ( false !== $file_size ) ? $file_size : 0;
				continue;
			}

			wp_delete_file( $file_path );

			if ( ! file_exists( $file_path ) ) {
				$count++;
				$total_size += ( false !== $file_size ) ? $file_size : 0;
				Logger::info( sprintf(
					'Removed unreferenced file from the local backup folder (staging): %s (%s). No backup record uses it. Google Drive is not touched.',
					$item,
					self::format_size( ( false !== $file_size ) ? $file_size : 0 )
				) );
			}
		}

		return [ 'count' => $count, 'size' => $total_size ];
	}

	/**
	 * Preview orphaned files in the staging directory without deleting them.
	 * Returns the count and total size of files that would be removed by cleanup.
	 *
	 * @return array { count: int, size: int }
	 */
	public static function get_orphaned_files_info(): array {
		return self::scan_orphaned_files( false );
	}

	/**
	 * Delete orphaned files from the staging directory.
	 * Files that are not .json/.log and are not referenced by any backup history record
	 * are considered orphaned and will be removed.
	 *
	 * @return array { count: int, size: int } Number of files deleted and total bytes freed.
	 */
	public static function cleanup_orphaned_files(): array {
		return self::scan_orphaned_files( true );
	}

	/**
	 * Cleanup old backups for a specific storage provider
	 *
	 * @param string $provider Storage provider slug - 'local' or 'googledrive' here,
	 *                         plus whatever `backupease_retention_providers` adds.
	 * @param array  $context  Optional. See cleanup_old_backups(). Only the local
	 *                         provider uses it; remote retention stays global.
	 *                         `keep_newest` true never deletes the newest backup of a group.
	 *
	 * @return array Stats about cleanup operation
	 */
	public static function cleanup_backups_by_provider( string $provider, array $context = [] ): array {
		$settings = Plugin::get_settings();

		/**
		 * Retention policy for a single provider.
		 *
		 * The free plugin keeps its providers' policy in `retention_{slug}_*`
		 * inside its own settings option. Pro stores its five providers as
		 * `{slug}_retention_*` in a separate option, so it overrides this filter;
		 * without it the free defaults would silently be applied to Pro
		 * destinations. Returning `enabled => false` skips the provider entirely,
		 * except for `local`, where it only switches off the global rule: a
		 * schedule with its own local rule still applies it.
		 *
		 * @param array  $config   Keys: enabled (bool), policy (string), count (int), days (int).
		 * @param string $provider Provider slug.
		 */
		$config = apply_filters(
			'backupease_retention_config',
			[
				'enabled' => ! empty( $settings[ "retention_{$provider}_enabled" ] ),
				'policy'  => $settings[ "retention_{$provider}_policy" ] ?? 'count',
				'count'   => intval( $settings[ "retention_{$provider}_count" ] ?? 5 ),
				'days'    => intval( $settings[ "retention_{$provider}_days" ] ?? 30 ),
			],
			$provider
		);

		$is_local = ( 'local' === $provider );

		if ( ! $is_local && empty( $config['enabled'] ) ) {
			return [
				'deleted'     => 0,
				'kept'        => 0,
				'deleted_ids' => [],
				'kept_ids'    => [],
				'message'     => sprintf( 'Retention policy is disabled for %s', $provider ),
			];
		}

		$backups_to_delete = [];

		$all_backups = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'post_status'    => 'publish',
			]
		);

		$provider_backups = [];
		foreach ( $all_backups as $backup ) {
			if ( $is_local && 'failed' === get_post_meta( $backup->ID, '_backupease_status', true ) ) {
				continue;
			}

			$storage_locations = get_post_meta( $backup->ID, '_backupease_storage_locations', true );

			if ( empty( $storage_locations ) ) {
				$storage_locations = [ 'local' ];
			}

			if ( in_array( $provider, $storage_locations, true ) ) {
				$provider_backups[] = $backup;
				continue;
			}

			if ( 'local' === $provider && self::has_local_copy( $backup->ID ) ) {
				$provider_backups[] = $backup;
			}
		}

		$groups = [];
		if ( $is_local ) {
			foreach ( $provider_backups as $backup ) {
				$group = self::get_retention_group(
					(string) get_post_meta( $backup->ID, '_backupease_schedule_id', true ),
					(string) get_post_meta( $backup->ID, '_backupease_trigger', true )
				);

				$groups[ $group ][] = $backup;
			}

			if ( ! empty( $context ) ) {
				$scope  = self::get_retention_group(
					(string) ( $context['schedule_id'] ?? '' ),
					(string) ( $context['trigger'] ?? 'manual' )
				);
				$groups = isset( $groups[ $scope ] ) ? [ $scope => $groups[ $scope ] ] : [];
			}
		} else {
			foreach ( $provider_backups as $backup ) {
				$is_restore_point = Features\UpdatePrompt::TRIGGER === get_post_meta( $backup->ID, '_backupease_trigger', true );

				$groups[ $is_restore_point ? self::RESTORE_POINT_GROUP : '' ][] = $backup;
			}
		}

		$checked_backups = [];
		foreach ( $groups as $group => $group_backups ) {
			if ( self::RESTORE_POINT_GROUP === $group ) {
				$group_config = self::get_restore_point_config();
			} else {
				$group_config = $is_local ? self::get_local_group_config( (string) $group, $config ) : $config;
			}

			if ( empty( $group_config['enabled'] ) ) {
				continue;
			}

			$expired = self::select_expired_backups( $group_backups, $group_config );

			if ( ! empty( $context['keep_newest'] ) ) {
				unset( $expired[ $group_backups[0]->ID ] );
			}

			$checked_backups    = array_merge( $checked_backups, $group_backups );
			$backups_to_delete += $expired;
		}

		$deleted_ids = [];
		foreach ( $backups_to_delete as $backup_id => $backup ) {
			if ( true === self::delete_backup_from_provider( $backup_id, $provider, 'retention' ) ) {
				$deleted_ids[] = $backup_id;
			}
		}

		$deleted_count = count( $deleted_ids );
		$kept_ids      = array_values( array_diff( wp_list_pluck( $checked_backups, 'ID' ), $deleted_ids ) );
		$kept_count    = count( $kept_ids );

		return [
			'deleted'     => $deleted_count,
			'kept'        => $kept_count,
			'deleted_ids' => $deleted_ids,
			'kept_ids'    => $kept_ids,
			'message'     => sprintf(
				/* translators: 1: provider name, 2: number of deleted backups, 3: number of kept backups */
				__( '%1$s: Deleted %2$d old backup(s), kept %3$d backup(s)', 'backupease' ),
				ucfirst( $provider ),
				$deleted_count,
				$kept_count
			),
		];
	}

	/**
	 * Retention rule of a remote provider, as cleanup_backups_by_provider() reads it.
	 *
	 * @param string $provider Provider slug.
	 *
	 * @return array Keys: enabled, policy, count, days.
	 */
	public static function get_remote_retention_config( string $provider ): array {
		$settings = Plugin::get_settings();

		/** This filter is documented in cleanup_backups_by_provider(). */
		return (array) apply_filters(
			'backupease_retention_config',
			[
				'enabled' => ! empty( $settings[ "retention_{$provider}_enabled" ] ),
				'policy'  => $settings[ "retention_{$provider}_policy" ] ?? 'count',
				'count'   => intval( $settings[ "retention_{$provider}_count" ] ?? 5 ),
				'days'    => intval( $settings[ "retention_{$provider}_days" ] ?? 30 ),
			],
			$provider
		);
	}

	/**
	 * Remote file IDs that a backup record points at, for one provider.
	 *
	 * @param string $provider Provider slug.
	 *
	 * @return string[] File IDs.
	 */
	public static function get_recorded_remote_file_ids( string $provider ): array {
		global $wpdb;

		$keys = [ "_backupease_{$provider}_db_file_id", "_backupease_{$provider}_zip_file_id" ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND meta_value <> ''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$keys[0],
				$keys[1]
			)
		);

		return array_map( 'strval', (array) $ids );
	}

	/**
	 * Date of the oldest backup record that points at a file on a remote provider.
	 *
	 * @param string $provider Provider slug.
	 *
	 * @return int Unix time, or 0 when no record points at a remote file.
	 */
	public static function get_oldest_recorded_remote_time( string $provider ): int {
		$posts = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'post_status'    => 'publish',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => [
					'relation' => 'OR',
					[ 'key' => "_backupease_{$provider}_db_file_id", 'value' => '', 'compare' => '!=' ],
					[ 'key' => "_backupease_{$provider}_zip_file_id", 'value' => '', 'compare' => '!=' ],
				],
			]
		);

		foreach ( $posts as $post ) {
			$locations = get_post_meta( $post->ID, '_backupease_storage_locations', true );
			if ( is_array( $locations ) && in_array( $provider, $locations, true ) ) {
				return (int) strtotime( $post->post_date_gmt . ' UTC' );
			}
		}

		return 0;
	}

	/**
	 * Delete the oldest backup at a remote destination that the retention rule
	 * would drop once the backup being uploaded is added.
	 *
	 * Retention normally runs after a backup finishes, so at a full destination
	 * the upload failed with "quota exceeded" before the oldest copy was ever
	 * removed. This frees one slot early, only when the caller found that the
	 * destination lacks room. Only backups beyond "keep N minus one" are
	 * candidates (the incoming backup takes the last slot). A days-only rule has
	 * no slot to free, and a disabled rule frees nothing.
	 *
	 * @param string $provider Remote provider slug (never 'local').
	 *
	 * @return bool True if a backup was deleted from the provider.
	 */
	public static function delete_oldest_for_room( string $provider ): bool {
		if ( 'local' === $provider ) {
			return false;
		}

		$config = self::get_remote_retention_config( $provider );

		if ( empty( $config['enabled'] ) || ! in_array( $config['policy'] ?? 'count', [ 'count', 'both' ], true ) ) {
			return false;
		}

		if ( intval( $config['count'] ?? 0 ) < 2 ) {
			return false;
		}

		$keep = intval( $config['count'] ) - 1;

		$posts = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'post_status'    => 'publish',
			]
		);

		$on_provider = [];
		foreach ( $posts as $post ) {
			if ( Features\UpdatePrompt::TRIGGER === get_post_meta( $post->ID, '_backupease_trigger', true ) ) {
				continue;
			}
			$locations = get_post_meta( $post->ID, '_backupease_storage_locations', true );
			$has_ids = get_post_meta( $post->ID, "_backupease_{$provider}_db_file_id", true ) || get_post_meta( $post->ID, "_backupease_{$provider}_zip_file_id", true );
			if ( $has_ids && is_array( $locations ) && in_array( $provider, $locations, true ) ) {
				$on_provider[] = $post;
			}
		}

		$surplus = array_slice( $on_provider, $keep );
		if ( empty( $surplus ) ) {
			return false;
		}

		$oldest = end( $surplus );

		$deleted = self::delete_backup_from_provider( (int) $oldest->ID, $provider, 'making room for upload' );
		if ( true !== $deleted ) {
			return false;
		}

		if ( self::$last_remote_delete_freed_nothing ) {
			return self::delete_oldest_for_room( $provider );
		}

		return true;
	}

	/**
	 * Which local retention group a backup, or a finished run, belongs to.
	 *
	 * A schedule ID wins. Without one, a known trigger ('manual', or Pro's
	 * 'scheduled_pro') forms its own group. A 'scheduled' backup with no schedule
	 * ID, or one with no trigger at all, was made before backups recorded their
	 * schedule. Its schedule cannot be told reliably (names change), so those share
	 * a 'legacy' group that no newer backup competes with.
	 *
	 * @param string $schedule_id Schedule ID, or ''.
	 * @param string $trigger     Trigger, or ''.
	 *
	 * @return string Group key.
	 */
	private static function get_retention_group( string $schedule_id, string $trigger ): string {
		if ( '' !== $schedule_id ) {
			return 'schedule:' . $schedule_id;
		}

		if ( '' === $trigger || 'scheduled' === $trigger ) {
			return 'legacy';
		}

		return 'trigger:' . $trigger;
	}

	/**
	 * Local retention rule for one group.
	 *
	 * A schedule set to its own rule uses that rule. Everything else (manual
	 * backups, older backups, a schedule on "Use global setting", a schedule that
	 * has since been deleted) uses the global local rule.
	 *
	 * @param string $group  Group key from get_retention_group().
	 * @param array  $global Global local config: enabled, policy, count, days.
	 *
	 * @return array Config in the same shape.
	 */
	private static function get_local_group_config( string $group, array $global ): array {
		if ( 0 !== strpos( $group, 'schedule:' ) ) {
			return $global;
		}

		$schedule = Features\Scheduler::get_instance()->get_schedule( substr( $group, strlen( 'schedule:' ) ) );
		if ( null === $schedule ) {
			return $global;
		}

		$local = Features\Scheduler::get_local_retention( $schedule );
		if ( 'global' === $local['policy'] ) {
			return $global;
		}

		return [
			'enabled' => true,
			'policy'  => $local['policy'],
			'count'   => $local['count'],
			'days'    => $local['days'],
		];
	}

	/**
	 * Retention rule for restore points made before updates.
	 *
	 * They have a count of their own, always on, so the global local rule (which may
	 * be off, or set to a count that suits scheduled backups) never decides how many
	 * are kept, and they never take a slot from any other backup.
	 *
	 * @return array Config in the same shape as the other groups.
	 */
	private static function get_restore_point_config(): array {
		return [
			'enabled' => true,
			'policy'  => 'count',
			'count'   => Features\UpdatePrompt::get_keep(),
			'days'    => 30,
		];
	}

	/**
	 * Backups a retention rule marks for deletion.
	 *
	 * @param \WP_Post[] $backups Backups, newest first.
	 * @param array      $config  Keys: policy (string), count (int), days (int).
	 *
	 * @return array<int,\WP_Post> Backups to delete, keyed by post ID.
	 */
	private static function select_expired_backups( array $backups, array $config ): array {
		$policy            = $config['policy'] ?? 'count';
		$backups_to_delete = [];

		if ( 'count' === $policy || 'both' === $policy ) {
			$retention_count = intval( $config['count'] ?? 0 );

			if ( $retention_count < 1 ) {
				$retention_count = 5;
			}

			foreach ( array_slice( $backups, $retention_count ) as $backup ) {
				$backups_to_delete[ $backup->ID ] = $backup;
			}
		}

		if ( 'days' === $policy || 'both' === $policy ) {
			$retention_days = intval( $config['days'] ?? 0 );

			if ( $retention_days < 1 ) {
				$retention_days = 30;
			}

			$cutoff_date = current_time( 'timestamp' ) - ( $retention_days * DAY_IN_SECONDS );

			foreach ( $backups as $backup ) {
				$backup_date = strtotime( $backup->post_date );
				if ( $backup_date < $cutoff_date ) {
					$backups_to_delete[ $backup->ID ] = $backup;
				}
			}
		}

		return $backups_to_delete;
	}

	/**
	 * Delete a backup from a specific provider
	 *
	 * @param int    $post_id  Post ID
	 * @param string $provider Storage provider
	 * @param string $reason   Optional. Why the backup is removed ('retention', 'making room for upload'),
	 *                         only used in the Google Drive log line.
	 *
	 * @return bool|\WP_Error True on success, false on failure, WP_Error when a restore is running
	 */
	public static function delete_backup_from_provider( int $post_id, string $provider, string $reason = '' ) {
		if ( Restore\RestoreEngine::is_restore_running() ) {
			return new \WP_Error( 'restore_running', __( 'A restore is running. Try again when it has finished.', 'backupease' ) );
		}

		self::$last_remote_delete_freed_nothing = false;
		$removed_remote_files                   = 0;

		$post = get_post( $post_id );

		if ( ! $post || $post->post_type !== self::POST_TYPE ) {
			return false;
		}

		$storage_locations = get_post_meta( $post_id, '_backupease_storage_locations', true );
		if ( empty( $storage_locations ) ) {
			$storage_locations = [ 'local' ];
		}

		$storage_locations = array_values( array_diff( $storage_locations, [ $provider ] ) );

		$delete_failed = false;
		$failure_error = null;

		if ( 'local' === $provider ) {
			$file_handler = \BackupEase\FileHandler::get_instance();
			$db_file      = Paths::resolve_backup_file_path( get_post_meta( $post_id, '_backupease_db_file', true ) );
			$zip_file     = Paths::resolve_backup_file_path( get_post_meta( $post_id, '_backupease_zip_file', true ) );

			$db_shared  = self::is_file_kept_locally( (string) get_post_meta( $post_id, '_backupease_db_file', true ), $post_id );
			$zip_shared = self::is_file_kept_locally( (string) get_post_meta( $post_id, '_backupease_zip_file', true ), $post_id );

			if ( $db_file && file_exists( $db_file ) && ! $db_shared ) {
				$file_handler->delete_file( $db_file );
			}

			if ( $zip_file && file_exists( $zip_file ) && ! $zip_shared ) {
				$file_handler->delete_file( $zip_file );
			}

			if ( $db_shared || $zip_shared ) {
				Logger::info( sprintf( 'Backup #%d: local files kept, another backup record still uses them.', $post_id ) );
			}
		} elseif ( 'googledrive' === $provider ) {
			$db_file_id  = get_post_meta( $post_id, '_backupease_googledrive_db_file_id', true );
			$zip_file_id = get_post_meta( $post_id, '_backupease_googledrive_zip_file_id', true );

			if ( ! empty( $db_file_id ) || ! empty( $zip_file_id ) ) {
				try {
					$settings = Plugin::get_settings();
					$drive    = new \BackupEase\StorageProviders\GoogleDrive();

					$auth_credentials = [
						'client_id'     => $settings['google_drive_client_id'] ?? '',
						'client_secret' => $settings['google_drive_client_secret'] ?? '',
						'access_token'  => $settings['google_drive_token'] ?? '',
						'refresh_token' => $settings['google_drive_refresh'] ?? '',
						'folder_id'     => $settings['google_drive_folder_id'] ?? '',
					];

					$auth_result = $drive->authenticate( $auth_credentials );

					if ( is_wp_error( $auth_result ) ) {
						Logger::error( 'Failed to authenticate with Google Drive for deletion: ' . $auth_result->get_error_message() );
						$delete_failed = true;
						$failure_error = $auth_result;
					} else {
						if ( ! empty( $db_file_id ) ) {
							$result = $drive->delete_file( $db_file_id );
							$removed_remote_files += is_wp_error( $result ) ? 0 : 1;
							self::$last_remote_delete_freed_nothing = 0 === $removed_remote_files;
							if ( is_wp_error( $result ) ) {
								if ( 'not_found' === $result->get_error_code() ) {
									Logger::info( sprintf(
										'Database file already absent from Google Drive (post #%d): %s',
										$post_id,
										$result->get_error_message()
									) );
								} else {
									Logger::error( 'Failed to delete database file from Google Drive: ' . $result->get_error_message() );
									$delete_failed = true;
									$failure_error = $result;
								}
							}
						}

						if ( ! empty( $zip_file_id ) ) {
							$result = $drive->delete_file( $zip_file_id );
							$removed_remote_files += is_wp_error( $result ) ? 0 : 1;
							self::$last_remote_delete_freed_nothing = 0 === $removed_remote_files;
							if ( is_wp_error( $result ) ) {
								if ( 'not_found' === $result->get_error_code() ) {
									Logger::info( sprintf(
										'Zip file already absent from Google Drive (post #%d): %s',
										$post_id,
										$result->get_error_message()
									) );
								} else {
									Logger::error( 'Failed to delete zip file from Google Drive: ' . $result->get_error_message() );
									$delete_failed = true;
									$failure_error = $result;
								}
							}
						}

						if ( ! $delete_failed && $removed_remote_files > 0 ) {
							$parts = [];
							if ( ! empty( $db_file_id ) ) {
								$parts[] = 'database';
							}
							if ( ! empty( $zip_file_id ) ) {
								$parts[] = 'files';
							}
							Logger::info( sprintf(
								'GoogleDrive: removed backup #%d from %s (%s)%s',
								$post_id,
								$post->post_date,
								implode( ' + ', $parts ),
								'' !== $reason ? ', reason: ' . $reason : ''
							) );
						}
					}
				} catch ( \Exception $e ) {
					Logger::error( 'Exception while deleting from Google Drive: ' . $e->getMessage() );
					$delete_failed = true;
					$failure_error = new \WP_Error( 'delete_failed', $e->getMessage() );
				}
			}
		} else {
			/**
			 * Allow Pro/extensions to handle deletion for non-core storage providers.
			 *
			 * Return null to indicate the provider is not handled, true on success,
			 * false to signal a deletion failure, or a WP_Error for a typed failure
			 * (use code 'not_found' to signal "the file is already absent on the
			 * provider" - that is treated as success).
			 *
			 * @param null|bool|\WP_Error $handled  null = not handled, true = success,
			 *                                      false / WP_Error = failure.
			 * @param int                 $post_id  Backup post ID.
			 * @param string              $provider Storage provider slug (e.g. 'sftp', 'ftp').
			 */
			$handled = apply_filters( 'backupease_delete_from_provider', null, $post_id, $provider );
			if ( is_wp_error( $handled ) ) {
				if ( 'not_found' === $handled->get_error_code() ) {
					Logger::info( sprintf(
						'Backup #%d already absent from %s: %s',
						$post_id,
						$provider,
						$handled->get_error_message()
					) );
				} else {
					$delete_failed = true;
					$failure_error = $handled;
				}
			} elseif ( false === $handled ) {
				$delete_failed = true;
				/* translators: %s: storage provider slug */
				$failure_error = new \WP_Error( 'delete_failed', sprintf( __( 'Failed to delete backup from %s', 'backupease' ), $provider ) );
			}
		}

		if ( $delete_failed ) {
			if ( self::has_surviving_copies( $post_id, $storage_locations ) ) {
				return $failure_error instanceof \WP_Error ? $failure_error : false;
			}

			Logger::info( sprintf(
				'Backup #%d has no surviving copies after failed deletion from %s - removing orphaned record.',
				$post_id,
				$provider
			) );

			clean_post_cache( $post_id );
			wp_delete_post( $post_id, true );
			clean_post_cache( $post_id );

			return ! ( get_post( $post_id ) instanceof \WP_Post );
		}

		if ( empty( $storage_locations ) ) {
			clean_post_cache( $post_id );
			wp_delete_post( $post_id, true );
			clean_post_cache( $post_id );

			return ! ( get_post( $post_id ) instanceof \WP_Post );
		}

		update_post_meta( $post_id, '_backupease_storage_locations', $storage_locations );

		if ( 'local' === $provider ) {
			Restore\RestorePointIndex::refresh();
		}

		return true;
	}

	/**
	 * Whether another backup record keeps this file on the server.
	 *
	 * @param string $file    Stored path of the file.
	 * @param int    $post_id Record the file is being deleted for.
	 *
	 * @return bool
	 */
	private static function is_file_kept_locally( string $file, int $post_id ): bool {
		foreach ( self::find_by_file( $file, $post_id ) as $other_id ) {
			if ( 'failed' === get_post_meta( $other_id, '_backupease_status', true ) ) {
				continue;
			}

			$locations = get_post_meta( $other_id, '_backupease_storage_locations', true );

			if ( empty( $locations ) || in_array( 'local', (array) $locations, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determine whether either of a backup record's files is still on this server,
	 * regardless of what the record's storage locations claim.
	 *
	 * @param int $post_id Backup post ID.
	 *
	 * @return bool True if the dump or the archive still exists locally.
	 */
	private static function has_local_copy( int $post_id ): bool {
		$db_file  = Paths::resolve_backup_file_path( get_post_meta( $post_id, '_backupease_db_file', true ) );
		$zip_file = Paths::resolve_backup_file_path( get_post_meta( $post_id, '_backupease_zip_file', true ) );

		if ( $db_file && file_exists( $db_file ) ) {
			return true;
		}

		if ( $zip_file && file_exists( $zip_file ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Determine whether a backup record still has at least one usable copy
	 * either on a remote provider or as a local file on disk.
	 *
	 * @param int   $post_id                     Backup post ID.
	 * @param array $remaining_storage_locations Storage locations still claimed
	 *                                           after the current delete attempt
	 *                                           (i.e. without the provider being
	 *                                           deleted from).
	 *
	 * @return bool True if at least one copy still exists, false if the record
	 *              is an orphan that can be safely removed.
	 */
	private static function has_surviving_copies( int $post_id, array $remaining_storage_locations ): bool {
		if ( ! empty( $remaining_storage_locations ) ) {
			return true;
		}

		return self::has_local_copy( $post_id );
	}

	/**
	 * Name the format of a files archive from its file name.
	 *
	 * The download menu used to say "ZIP" for every files archive, which hid the
	 * real file of a .tar.gz or .tar.zst backup.
	 *
	 * @param string $file Archive path or name.
	 *
	 * @return string "TAR.ZST", "TAR.GZ" or "ZIP".
	 */
	public static function archive_format_label( string $file ): string {
		$name = strtolower( basename( $file ) );

		if ( '.tar.zst' === substr( $name, -8 ) ) {
			return 'TAR.ZST';
		}

		if ( '.tar.gz' === substr( $name, -7 ) || '.tgz' === substr( $name, -4 ) ) {
			return 'TAR.GZ';
		}

		return 'ZIP';
	}

	/**
	 * Format file size for display
	 *
	 * @param int $bytes File size in bytes
	 *
	 * @return string Formatted size
	 */
	public static function format_size( int $bytes ): string {
		if ( $bytes >= 1073741824 ) {
			return number_format( $bytes / 1073741824, 2 ) . ' GB';
		} elseif ( $bytes >= 1048576 ) {
			return number_format( $bytes / 1048576, 2 ) . ' MB';
		} elseif ( $bytes >= 1024 ) {
			return number_format( $bytes / 1024, 2 ) . ' KB';
		} else {
			return $bytes . ' bytes';
		}
	}
}