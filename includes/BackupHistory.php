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
	 * Initialize backup history
	 */
	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_post_type' ] );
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

		// Save metadata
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

		// Paths are normalized before they are stored. update_post_meta() runs
		// wp_unslash() on its value, so a Windows path reaching it with
		// backslashes is stored mangled - which corrupts the reference the
		// orphan scanner and every download link read back, and makes the
		// file_exists() below fail so the size is never recorded. Paths::
		// generates normalized paths already; this guards callers that do not
		// (WP-CLI, filters, third-party integrations).
		if ( isset( $data['db_file'] ) ) {
			$db_file = wp_normalize_path( $data['db_file'] );
			update_post_meta( $post_id, '_backupease_db_file', $db_file );

			// Calculate DB file size
			if ( file_exists( $db_file ) ) {
				update_post_meta( $post_id, '_backupease_db_size', filesize( $db_file ) );
			}
		}

		if ( isset( $data['zip_file'] ) ) {
			$zip_file = wp_normalize_path( $data['zip_file'] );
			update_post_meta( $post_id, '_backupease_zip_file', $zip_file );

			// Calculate ZIP file size
			if ( file_exists( $zip_file ) ) {
				update_post_meta( $post_id, '_backupease_zip_size', filesize( $zip_file ) );
			}
		}

		// What the run was asked to include. Recorded so a failed run - which may have
		// produced no artefacts at all - can still be labelled Full / Database / Files in
		// the Backup Log, instead of being inferred from files that do not exist.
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

		// Save storage locations (for multi-storage support)
		if ( isset( $data['storage_locations'] ) && is_array( $data['storage_locations'] ) ) {
			update_post_meta( $post_id, '_backupease_storage_locations', $data['storage_locations'] );
		}

		// Save Google Drive file IDs (for deletion)
		if ( isset( $data['googledrive_db_file_id'] ) && ! empty( $data['googledrive_db_file_id'] ) ) {
			update_post_meta( $post_id, '_backupease_googledrive_db_file_id', $data['googledrive_db_file_id'] );
		}

		if ( isset( $data['googledrive_zip_file_id'] ) && ! empty( $data['googledrive_zip_file_id'] ) ) {
			update_post_meta( $post_id, '_backupease_googledrive_zip_file_id', $data['googledrive_zip_file_id'] );
		}

		// Save failed destinations (for retry UI)
		if ( isset( $data['failed_destinations'] ) && is_array( $data['failed_destinations'] ) && ! empty( $data['failed_destinations'] ) ) {
			update_post_meta( $post_id, '_backupease_failed_destinations', $data['failed_destinations'] );
		}

		return $post_id;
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
				'update_post_meta_cache'  => true, // Prime meta cache in one query
				'update_post_term_cache'  => false, // No taxonomy needed
			]
		);

		$backups = [];

		foreach ( $posts as $post ) {
			// Fetch all meta for this post at once (served from cache after priming above)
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
				'storage_locations'       => is_array( $storage_locations_raw ) ? $storage_locations_raw : [ 'local' ],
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
	 * @return array Stats about cleanup operation
	 */
	public static function cleanup_old_backups(): array {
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
			$results     = self::cleanup_backups_by_provider( (string) $provider );
			$deleted_ids = array_merge( $deleted_ids, $results['deleted_ids'] );
			$kept_ids    = array_merge( $kept_ids, $results['kept_ids'] );
		}

		// Counted by distinct backup, not by provider copy. Summing the
		// per-provider counts reports a backup held at three destinations three
		// times, which was already wrong for local + Google Drive and got
		// noticeably worse once Pro added five more providers.
		//
		// A backup counts as deleted if any copy of it was removed, so the two
		// buckets never overlap and always add up to the number of distinct
		// backups cleanup looked at.
		$deleted_ids   = array_unique( $deleted_ids );
		$total_deleted = count( $deleted_ids );
		$total_kept    = count( array_diff( array_unique( $kept_ids ), $deleted_ids ) );

		// Also purge any orphaned non-json/non-log files left in the staging directory.
		$orphaned = self::cleanup_orphaned_files();

		// Delete WP posts for backups whose files are gone and have no successful storage location.
		// This handles backups that only ever had a failed destination (e.g. a Dropbox upload that
		// never succeeded) - they are never touched by provider-specific cleanup above.
		$orphaned_posts_deleted = self::cleanup_orphaned_posts();

		// Failure records are skipped by every step above: they hold no files for the
		// orphaned-file scan, no storage locations for per-provider retention, and are
		// deliberately excluded from cleanup_orphaned_posts(). Without their own pass they
		// would build up in the Backup Log for ever.
		$failed_deleted = self::cleanup_failed_records();

		$message = sprintf(
			/* translators: 1: number of deleted backups, 2: number of kept backups */
			__( 'Deleted %1$d old backup(s), kept %2$d backup(s)', 'backupease' ),
			$total_deleted,
			$total_kept
		);

		if ( $orphaned['count'] > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: 1: number of orphaned files removed, 2: total size freed (e.g. "45.3 MB") */
				__( 'Also removed %1$d orphaned file(s) (%2$s).', 'backupease' ),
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
			// A failed record is not an orphan. This scanner deletes any record left with no
			// storage locations, on the assumption that it once held files which have since
			// been removed - true only of a completed backup. A failure record never had
			// files by definition, so without this guard every one written by
			// BackupEngine::fail_backup() would be destroyed by the next successful backup
			// (this runs on backupease_after_backup_complete), and the Backup Log would go
			// back to showing successes only.
			if ( 'complete' !== get_post_meta( $backup->ID, '_backupease_status', true ) ) {
				continue;
			}

			$storage_locations = get_post_meta( $backup->ID, '_backupease_storage_locations', true );

			if ( ! is_array( $storage_locations ) ) {
				$storage_locations = [];
			}

			// If 'local' is still listed as a location, verify the files actually exist.
			// If they are gone, treat the local location as no longer present.
			if ( in_array( 'local', $storage_locations, true ) ) {
				$db_file  = Paths::resolve_backup_file_path( get_post_meta( $backup->ID, '_backupease_db_file', true ) );
				$zip_file = Paths::resolve_backup_file_path( get_post_meta( $backup->ID, '_backupease_zip_file', true ) );

				$db_exists  = ! empty( $db_file ) && file_exists( $db_file );
				$zip_exists = ! empty( $zip_file ) && file_exists( $zip_file );

				if ( ! $db_exists && ! $zip_exists ) {
					$storage_locations = array_values( array_diff( $storage_locations, [ 'local' ] ) );
				}
			}

			// Only remove the post when there are truly no remaining storage locations.
			// Posts that still have cloud locations (Google Drive, etc.) must not be touched here.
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
		// A run in flight writes its dump and archive into this directory before any
		// history record references them, so every in-progress file reads as orphaned.
		// Without this guard, cleanup destroys the backup that is being taken.
		if ( BackupEngine::is_backup_running() ) {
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

		$protected        = [ '.', '..', '.htaccess', 'index.php' ];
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

			// Skip files that belong to existing backup records. Both keys are
			// checked: the full path is the precise match, the basename covers a
			// stored path that no longer resolves to this staging directory.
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
	private static function cleanup_orphaned_files(): array {
		return self::scan_orphaned_files( true );
	}

	/**
	 * Cleanup old backups for a specific storage provider
	 *
	 * @param string $provider Storage provider slug - 'local' or 'googledrive' here,
	 *                         plus whatever `backupease_retention_providers` adds.
	 *
	 * @return array Stats about cleanup operation
	 */
	public static function cleanup_backups_by_provider( string $provider ): array {
		$settings = Plugin::get_settings();

		/**
		 * Retention policy for a single provider.
		 *
		 * The free plugin keeps its providers' policy in `retention_{slug}_*`
		 * inside its own settings option. Pro stores its five providers as
		 * `{slug}_retention_*` in a separate option, so it overrides this filter;
		 * without it the free defaults would silently be applied to Pro
		 * destinations. Returning `enabled => false` skips the provider entirely.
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

		// Check if retention is enabled for this provider
		if ( empty( $config['enabled'] ) ) {
			return [
				'deleted'     => 0,
				'kept'        => 0,
				'deleted_ids' => [],
				'kept_ids'    => [],
				'message'     => sprintf( 'Retention policy is disabled for %s', $provider ),
			];
		}

		$policy = $config['policy'];
		$backups_to_delete = [];

		// Get all backups that were stored to this provider
		$all_backups = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'post_status'    => 'publish',
			]
		);

		// Filter backups by storage location
		$provider_backups = [];
		foreach ( $all_backups as $backup ) {
			$storage_locations = get_post_meta( $backup->ID, '_backupease_storage_locations', true );

			// Handle old backups without storage_locations metadata (assume local)
			if ( empty( $storage_locations ) ) {
				$storage_locations = [ 'local' ];
			}

			// Include if this backup was stored to the provider
			if ( in_array( $provider, $storage_locations, true ) ) {
				$provider_backups[] = $backup;
			}
		}

		$total_backups = count( $provider_backups );

		// Apply retention policy
		if ( 'count' === $policy || 'both' === $policy ) {
			$retention_count = intval( $config['count'] );

			// Guard against a corrupted/zero value wiping out every backup. We never
			// delete everything via a "keep N" rule; fall back to the default of 5.
			if ( $retention_count < 1 ) {
				$retention_count = 5;
			}

			// Keep only N most recent, mark rest for deletion
			if ( $total_backups > $retention_count ) {
				$excess_backups = array_slice( $provider_backups, $retention_count );
				foreach ( $excess_backups as $backup ) {
					$backups_to_delete[ $backup->ID ] = $backup;
				}
			}
		}

		if ( 'days' === $policy || 'both' === $policy ) {
			$retention_days = intval( $config['days'] );

			// Guard against a corrupted/zero/negative value, which would push the cutoff
			// to "now" (or the future) and mark every backup for deletion.
			if ( $retention_days < 1 ) {
				$retention_days = 30;
			}

			$cutoff_date = current_time( 'timestamp' ) - ( $retention_days * DAY_IN_SECONDS );

			foreach ( $provider_backups as $backup ) {
				$backup_date = strtotime( $backup->post_date );
				if ( $backup_date < $cutoff_date ) {
					$backups_to_delete[ $backup->ID ] = $backup;
				}
			}
		}

		// Delete marked backups from this storage provider
		$deleted_ids = [];
		foreach ( $backups_to_delete as $backup_id => $backup ) {
			if ( self::delete_backup_from_provider( $backup_id, $provider ) ) {
				$deleted_ids[] = $backup_id;
			}
		}

		$deleted_count = count( $deleted_ids );
		$kept_ids      = array_values( array_diff( wp_list_pluck( $provider_backups, 'ID' ), $deleted_ids ) );
		$kept_count    = count( $kept_ids );

		// The IDs are returned alongside the counts so cleanup_old_backups() can
		// total them by distinct backup. Its per-provider counts cannot simply be
		// summed: one backup stored to three destinations appears in three of
		// these arrays.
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
	 * Delete a backup from a specific provider
	 *
	 * @param int    $post_id  Post ID
	 * @param string $provider Storage provider
	 *
	 * @return bool True on success, false on failure
	 */
	public static function delete_backup_from_provider( int $post_id, string $provider ) {
		$post = get_post( $post_id );

		if ( ! $post || $post->post_type !== self::POST_TYPE ) {
			return false;
		}

		$storage_locations = get_post_meta( $post_id, '_backupease_storage_locations', true );
		if ( empty( $storage_locations ) ) {
			$storage_locations = [ 'local' ];
		}

		// Remove provider from storage locations (persisted only on success below).
		$storage_locations = array_diff( $storage_locations, [ $provider ] );

		// Track failure state. If the remote delete fails, we still try to
		// clean up the local record at the end - but only if no surviving
		// copies of this backup remain anywhere.
		$delete_failed = false;
		$failure_error = null; // WP_Error|null

		if ( 'local' === $provider ) {
			// Delete local files
			$file_handler = \BackupEase\FileHandler::get_instance();
			$db_file      = Paths::resolve_backup_file_path( get_post_meta( $post_id, '_backupease_db_file', true ) );
			$zip_file     = Paths::resolve_backup_file_path( get_post_meta( $post_id, '_backupease_zip_file', true ) );

			if ( $db_file && file_exists( $db_file ) ) {
				$file_handler->delete_file( $db_file );
			}

			if ( $zip_file && file_exists( $zip_file ) ) {
				$file_handler->delete_file( $zip_file );
			}
		} elseif ( 'googledrive' === $provider ) {
			// Delete from Google Drive using stored file IDs
			$db_file_id  = get_post_meta( $post_id, '_backupease_googledrive_db_file_id', true );
			$zip_file_id = get_post_meta( $post_id, '_backupease_googledrive_zip_file_id', true );

			if ( ! empty( $db_file_id ) || ! empty( $zip_file_id ) ) {
				try {
					$settings = Plugin::get_settings();
					$drive    = new \BackupEase\StorageProviders\GoogleDrive();

					// Authenticate with Google Drive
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
						// Delete database file from Google Drive
						if ( ! empty( $db_file_id ) ) {
							$result = $drive->delete_file( $db_file_id );
							if ( is_wp_error( $result ) ) {
								if ( 'not_found' === $result->get_error_code() ) {
									// File is already gone - desired end-state already holds.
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

						// Delete zip file from Google Drive
						if ( ! empty( $zip_file_id ) ) {
							$result = $drive->delete_file( $zip_file_id );
							if ( is_wp_error( $result ) ) {
								if ( 'not_found' === $result->get_error_code() ) {
									// File is already gone - desired end-state already holds.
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

		// If the remote delete failed, fall back to checking whether the
		// backup record is now an orphan (no usable copies anywhere). If it
		// is, clean up the record so the user is not stuck with a dangling
		// row that points at files which no longer exist; otherwise surface
		// the original error so the user can retry.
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

		// If no storage locations left, delete the entire backup record.
		if ( empty( $storage_locations ) ) {
			// Clear the object cache before deleting so we always work with fresh DB data.
			// Stale cache entries can cause get_post() to return a post that was already
			// removed from the database, making wp_delete_post() silently fail.
			clean_post_cache( $post_id );
			wp_delete_post( $post_id, true );
			clean_post_cache( $post_id );

			// Return true if the post is now gone (deleted or was already absent), false
			// only if it somehow still persists after a force-delete attempt.
			return ! ( get_post( $post_id ) instanceof \WP_Post );
		}

		// Update storage locations metadata
		update_post_meta( $post_id, '_backupease_storage_locations', $storage_locations );
		return true;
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
			// Another remote provider still claims a copy.
			return true;
		}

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