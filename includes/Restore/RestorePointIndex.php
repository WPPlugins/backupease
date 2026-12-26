<?php
namespace BackupEase\Restore;

use BackupEase\BackupHistory;
use BackupEase\Logger;
use BackupEase\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * RestorePointIndex Class
 *
 * Keeps a list of the backups on this server, with a SHA-256 of each file, in a file of
 * its own beside them: {staging}/restore-points.php.
 *
 * The emergency restore page reads it because it has to work when the database is the
 * thing that is broken, and then the backup records cannot be read. The hashes let that
 * page, and anything else, refuse a file that has changed since the backup finished:
 * a truncated copy, a disk error, or a different file put in its place.
 *
 * The file starts with an exit so a request that reaches it gets nothing, and holds
 * only file names, never paths: whoever reads it resolves the names inside the staging
 * folder and nowhere else.
 */
final class RestorePointIndex {

	/**
	 * Name of the index file inside the staging folder.
	 */
	public const FILE_NAME = 'restore-points.php';

	/**
	 * First line of the file. Everything after it is JSON.
	 */
	public const GUARD = "<?php exit; ?>\n";

	/**
	 * Format version written into the file.
	 */
	public const VERSION = 1;

	/**
	 * Cron hook that hashes backups too large to hash while the backup finishes.
	 */
	public const HASH_HOOK = 'backupease_hash_restore_points';

	/**
	 * Largest backup, both files together, hashed in the request that finishes it.
	 *
	 * Hashing runs at a few hundred megabytes a second at best, and the request that
	 * finishes a backup may already be close to its time limit. Anything larger waits
	 * for the cron event, which has a request to itself.
	 */
	private const INLINE_LIMIT = 268435456;

	/**
	 * How many times a backup is tried before it is left unhashed.
	 *
	 * A file so large that hashing it outlasts the time limit would otherwise be
	 * retried on every cron run forever. Each try is counted before it starts, so a
	 * request killed partway through still counts.
	 */
	private const MAX_ATTEMPTS = 2;

	/**
	 * How long one cron run keeps hashing before it hands over to the next.
	 */
	private const CRON_BUDGET = 20;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::HASH_HOOK, [ __CLASS__, 'hash_pending' ] );
		add_action( 'deleted_post', [ __CLASS__, 'on_deleted_post' ], 10, 2 );
	}

	/**
	 * Absolute path of the index file.
	 *
	 * @return string
	 */
	public static function get_path(): string {
		return Paths::get_staging_dir() . '/' . self::FILE_NAME;
	}

	/**
	 * Hash a backup that has just finished and bring the index up to date.
	 *
	 * @param int  $backup_id    Backup post ID.
	 * @param bool $inline_large Optional. Whether a large cloud-only backup is hashed now.
	 *                           False hashes small backups only, for a caller that has
	 *                           more important work to do first and calls again after it.
	 *
	 * @return void
	 */
	public static function backup_saved( int $backup_id, bool $inline_large = true ): void {
		$files = self::get_local_files( $backup_id );
		$size  = 0;

		foreach ( $files as $file ) {
			$size += (int) filesize( $file );
		}

		$locations  = get_post_meta( $backup_id, '_backupease_storage_locations', true );
		$cloud_only = is_array( $locations ) && ! in_array( 'local', $locations, true );

		if ( ( $cloud_only && $inline_large ) || $size <= self::INLINE_LIMIT ) {
			self::hash_backup( $backup_id );
		}

		self::refresh();
	}

	/**
	 * Keep the index in step when a backup record is deleted.
	 *
	 * @param int      $post_id Deleted post ID.
	 * @param \WP_Post $post    Deleted post.
	 *
	 * @return void
	 */
	public static function on_deleted_post( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || BackupHistory::POST_TYPE !== $post->post_type ) {
			return;
		}

		self::refresh();
	}

	/**
	 * Cron handler: hash every local backup that has no hashes yet, for as long as the budget lasts.
	 *
	 * @return void
	 */
	public static function hash_pending(): void {
		$deadline = time() + self::CRON_BUDGET;

		foreach ( self::get_unhashed_ids() as $backup_id ) {
			if ( time() >= $deadline ) {
				break;
			}

			self::hash_backup( $backup_id );
		}

		self::refresh();
	}

	/**
	 * Rewrite the index from the backup records, and queue hashing for any backup without hashes.
	 *
	 * @return bool True when the file was written.
	 */
	public static function refresh(): bool {
		global $wpdb;

		$staging = Paths::get_staging_dir();

		if ( ! is_dir( $staging ) ) {
			return false;
		}

		$data = [
			'version'   => self::VERSION,
			'generated' => time(),
			'site'      => [
				'home'           => (string) get_option( 'home' ),
				'siteurl'        => (string) get_option( 'siteurl' ),
				'table_prefix'   => $wpdb->prefix,
				'locale'         => get_locale(),
				'plugin_version' => defined( 'BACKUPEASE_VERSION' ) ? BACKUPEASE_VERSION : '',
				'wp_root'        => Paths::relative_to_site_root( ABSPATH ),
			],
			'points'    => self::collect_points(),
		];

		$written = self::write( self::get_path(), $data );

		if ( ! empty( self::get_unhashed_ids() ) && ! wp_next_scheduled( self::HASH_HOOK ) ) {
			wp_schedule_single_event( time(), self::HASH_HOOK );
		}

		return $written;
	}

	/**
	 * Read an index file.
	 *
	 * Plain PHP only, because the emergency restore page calls it without WordPress.
	 * Anything that is not a well formed index of a known version reads as no index.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return array|null Decoded index, or null.
	 */
	public static function read( string $file ): ?array {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}

		$contents = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $contents || 0 !== strpos( $contents, self::GUARD ) ) {
			return null;
		}

		$data = json_decode( substr( $contents, strlen( self::GUARD ) ), true );

		if ( ! is_array( $data ) || self::VERSION !== ( $data['version'] ?? null ) || ! isset( $data['points'] ) || ! is_array( $data['points'] ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * Write the index atomically: a temporary file beside it, then a rename.
	 *
	 * A reader never sees half a file, and two requests refreshing at once each write a
	 * complete index built from the same records.
	 *
	 * @param string $file Absolute path.
	 * @param array  $data Index contents.
	 *
	 * @return bool True when written.
	 */
	private static function write( string $file, array $data ): bool {
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( false === $json ) {
			return false;
		}

		$temp = $file . '.' . wp_generate_password( 8, false ) . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $temp, self::GUARD . $json, LOCK_EX ) ) {
			Logger::warning( 'Could not write the restore points index.' );

			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! rename( $temp, $file ) ) {
			wp_delete_file( $temp );
			Logger::warning( 'Could not write the restore points index.' );

			return false;
		}

		return true;
	}

	/**
	 * Every complete backup with at least one file on this server, newest first.
	 *
	 * @return array[]
	 */
	private static function collect_points(): array {
		$points = [];

		foreach ( self::get_complete_ids() as $backup_id ) {
			$db_file  = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_db_file', true ) );
			$zip_file = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_zip_file', true ) );
			$has_db   = '' !== $db_file && is_file( $db_file );
			$has_zip  = '' !== $zip_file && is_file( $zip_file );

			if ( ! $has_db && ! $has_zip ) {
				continue;
			}

			/**
			 * Filters whether a backup is listed on the emergency restore page.
			 *
			 * BackupEase Pro leaves out changed-files backups, which that page cannot rebuild.
			 *
			 * @param bool $include   Whether the backup is listed.
			 * @param int  $backup_id Backup post ID.
			 */
			if ( ! apply_filters( 'backupease_restore_point_in_index', true, $backup_id ) ) {
				continue;
			}

			$points[] = [
				'id'            => $backup_id,
				'date'          => (string) get_post_meta( $backup_id, '_backupease_completed_at', true ),
				'label'         => (string) get_post_meta( $backup_id, '_backupease_label', true ),
				'trigger'       => (string) get_post_meta( $backup_id, '_backupease_trigger', true ),
				'include_db'    => '0' !== get_post_meta( $backup_id, '_backupease_include_db', true ),
				'include_files' => '0' !== get_post_meta( $backup_id, '_backupease_include_files', true ),
				'db_file'       => $has_db ? wp_basename( $db_file ) : '',
				'db_size'       => $has_db ? (int) filesize( $db_file ) : 0,
				'db_sha256'     => $has_db ? (string) get_post_meta( $backup_id, '_backupease_db_sha256', true ) : '',
				'zip_file'      => $has_zip ? wp_basename( $zip_file ) : '',
				'zip_size'      => $has_zip ? (int) filesize( $zip_file ) : 0,
				'zip_sha256'    => $has_zip ? (string) get_post_meta( $backup_id, '_backupease_zip_sha256', true ) : '',
			];
		}

		return $points;
	}

	/**
	 * Hash whichever of a backup's local files has no hash yet.
	 *
	 * @param int $backup_id Backup post ID.
	 *
	 * @return void
	 */
	private static function hash_backup( int $backup_id ): void {
		$attempts = (int) get_post_meta( $backup_id, '_backupease_hash_attempts', true );

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			return;
		}

		update_post_meta( $backup_id, '_backupease_hash_attempts', $attempts + 1 );

		foreach ( self::get_local_files( $backup_id ) as $type => $file ) {
			$key = '_backupease_' . $type . '_sha256';

			if ( '' !== (string) get_post_meta( $backup_id, $key, true ) ) {
				continue;
			}

			$hash = hash_file( 'sha256', $file );

			if ( false === $hash ) {
				Logger::warning( sprintf( 'Could not read the %s file of backup #%d to record its checksum.', $type, $backup_id ) );
				continue;
			}

			update_post_meta( $backup_id, $key, $hash );
		}
	}

	/**
	 * A backup's files that are on this server, keyed 'db' and 'zip'.
	 *
	 * @param int $backup_id Backup post ID.
	 *
	 * @return string[]
	 */
	private static function get_local_files( int $backup_id ): array {
		$files = [];

		foreach ( [ 'db', 'zip' ] as $type ) {
			$file = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_' . $type . '_file', true ) );

			if ( '' !== $file && is_file( $file ) ) {
				$files[ $type ] = $file;
			}
		}

		return $files;
	}

	/**
	 * IDs of every complete backup, newest first.
	 *
	 * Records from before the status was stored have none, and count as complete,
	 * the same as RestorePoints::get_all() treats them.
	 *
	 * @return int[]
	 */
	private static function get_complete_ids(): array {
		return array_map(
			'intval',
			get_posts(
				[
					'post_type'              => BackupHistory::POST_TYPE,
					'post_status'            => 'any',
					'posts_per_page'         => -1,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'fields'                 => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Backup records only, a few dozen rows at most.
					'meta_query'             => [
						'relation' => 'OR',
						[
							'key'   => '_backupease_status',
							'value' => 'complete',
						],
						[
							'key'     => '_backupease_status',
							'compare' => 'NOT EXISTS',
						],
					],
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				]
			)
		);
	}

	/**
	 * IDs of complete local backups still missing a hash and not yet given up on.
	 *
	 * @return int[]
	 */
	private static function get_unhashed_ids(): array {
		$pending = [];

		foreach ( self::get_complete_ids() as $backup_id ) {
			if ( (int) get_post_meta( $backup_id, '_backupease_hash_attempts', true ) >= self::MAX_ATTEMPTS ) {
				continue;
			}

			foreach ( array_keys( self::get_local_files( $backup_id ) ) as $type ) {
				if ( '' === (string) get_post_meta( $backup_id, '_backupease_' . $type . '_sha256', true ) ) {
					$pending[] = $backup_id;
					break;
				}
			}
		}

		return $pending;
	}
}
