<?php
namespace BackupEase\Restore;

use BackupEase\BackupHistory;
use BackupEase\Logger;
use BackupEase\Msg;
use BackupEase\Paths;
use BackupEase\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * RestorePoints Class
 *
 * Answers two questions for the restore engine: which backups can be restored, and
 * where the files for one of them actually are.
 *
 * A backup that only exists on a remote destination is still restorable; the file is
 * pulled back down to the staging folder first. Google Drive is handled here because
 * it ships in the free plugin. Every other destination is offered to Pro through the
 * backupease_download_from_destination filter.
 */
final class RestorePoints {

	/**
	 * Filter applied to every record get() returns. Add-ons check this constant to
	 * know the free plugin passes records through it.
	 */
	const POINT_FILTER = 'backupease_restore_point';

	/**
	 * Backups offered on the restore screen.
	 *
	 * @param int $limit Maximum number of backups to return.
	 *
	 * @return array[] Restore points, newest first.
	 */
	public static function get_all( int $limit = 30 ): array {
		$points      = [];
		$labels      = Plugin::get_storage_labels();
		$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$per_page    = max( $limit, 30 );

		for ( $page = 1; $page <= 20 && count( $points ) < $limit; $page++ ) {
			$backups = BackupHistory::get_recent_backups( $per_page, $page );

			foreach ( $backups as $backup ) {
				if ( 'complete' !== $backup['status'] && '' !== $backup['status'] ) {
					continue;
				}

				$has_db  = self::has_copy( $backup, 'db' );
				$has_zip = self::has_copy( $backup, 'zip' );

				if ( ! $has_db && ! $has_zip ) {
					continue;
				}

				$points[] = [
					'id'         => (int) $backup['id'],
					'label'      => $backup['label'],
					'imported'   => ForeignBackup::TRIGGER === ( $backup['trigger'] ?? '' ),
					'date'       => self::format_date( (string) $backup['completed_at'], $date_format ),
					'has_db'     => $has_db,
					'has_zip'    => $has_zip,
					'is_local'   => $backup['db_exists'] || $backup['zip_exists'],
					'db_size'    => BackupHistory::format_size( (int) $backup['db_size'] ),
					'zip_size'   => BackupHistory::format_size( (int) $backup['zip_size'] ),
					'locations'  => array_map(
						static function ( $slug ) use ( $labels ): string {
							return (string) ( $labels[ $slug ] ?? $slug );
						},
						$backup['storage_locations']
					),
				];

				if ( count( $points ) >= $limit ) {
					break 2;
				}
			}

			if ( count( $backups ) < $per_page ) {
				break;
			}
		}

		return $points;
	}

	/**
	 * Show a stored site-time date in the site's date and time format.
	 *
	 * @param string $raw    Stored date such as "2026-11-25 02:03:11".
	 * @param string $format Date format.
	 *
	 * @return string Formatted date, or the raw value when it cannot be read.
	 */
	private static function format_date( string $raw, string $format ): string {
		if ( '' === $raw ) {
			return $raw;
		}

		try {
			$date = new \DateTimeImmutable( $raw, wp_timezone() );
		} catch ( \Exception $e ) {
			return $raw;
		}

		return wp_date( $format, $date->getTimestamp() );
	}

	/**
	 * Load a single backup record.
	 *
	 * @param int $backup_id Backup post ID.
	 *
	 * @return array|null Record in the shape BackupHistory::get_recent_backups() returns.
	 */
	public static function get( int $backup_id ): ?array {
		$post = get_post( $backup_id );

		if ( ! $post || BackupHistory::POST_TYPE !== $post->post_type ) {
			return null;
		}

		$db_file  = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_db_file', true ) );
		$zip_file = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_zip_file', true ) );
		$storage  = get_post_meta( $backup_id, '_backupease_storage_locations', true );

		$record = [
			'id'                      => $backup_id,
			'label'                   => (string) get_post_meta( $backup_id, '_backupease_label', true ),
			'completed_at'            => (string) get_post_meta( $backup_id, '_backupease_completed_at', true ),
			'status'                  => (string) get_post_meta( $backup_id, '_backupease_status', true ),
			'db_file'                 => $db_file,
			'zip_file'                => $zip_file,
			'db_size'                 => (int) get_post_meta( $backup_id, '_backupease_db_size', true ),
			'zip_size'                => (int) get_post_meta( $backup_id, '_backupease_zip_size', true ),
			'db_exists'               => $db_file && file_exists( $db_file ),
			'zip_exists'              => $zip_file && file_exists( $zip_file ),
			'storage_locations'       => is_array( $storage ) ? array_values( $storage ) : [ 'local' ],
			'googledrive_db_file_id'  => (string) get_post_meta( $backup_id, '_backupease_googledrive_db_file_id', true ),
			'googledrive_zip_file_id' => (string) get_post_meta( $backup_id, '_backupease_googledrive_zip_file_id', true ),
		];

		/**
		 * Filters the record of one backup before restore, download or WP-CLI use it.
		 *
		 * BackupEase Pro uses it to point a changed-files backup at the archive it
		 * rebuilds from the full backup it is built on.
		 *
		 * @param array $record    Backup record.
		 * @param int   $backup_id Backup post ID.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The constant is 'backupease_restore_point'.
		$filtered = apply_filters( self::POINT_FILTER, $record, $backup_id );

		return is_array( $filtered ) ? $filtered : $record;
	}

	/**
	 * Whether one part of a backup can be fetched, from this server or from a destination.
	 *
	 * @param array  $backup Backup record.
	 * @param string $type   Either 'db' or 'zip'.
	 *
	 * @return bool
	 */
	public static function has_copy( array $backup, string $type ): bool {
		return ! empty( $backup[ $type . '_exists' ] ) || '' !== self::get_remote_id( $backup, $type );
	}

	/**
	 * The destination Recent Backups can send the browser to for a backup file.
	 *
	 * Only a part that has left this server counts, and only on a destination an add-on
	 * has said it can build a direct download link for. Google Drive has its own link.
	 *
	 * @param array  $backup Backup record.
	 * @param string $type   Either 'db' or 'zip'.
	 *
	 * @return string Destination slug, or '' when there is no direct download.
	 */
	public static function direct_download_provider( array $backup, string $type ): string {
		if ( ! empty( $backup[ $type . '_exists' ] ) || '' !== ( $backup[ 'googledrive_' . $type . '_file_id' ] ?? '' ) ) {
			return '';
		}

		$provider = self::get_provider( $backup, $type );

		if ( 'local' === $provider || '' === self::get_remote_id( $backup, $type ) ) {
			return '';
		}

		/**
		 * Filters whether a storage destination can give the browser a direct download link.
		 *
		 * @param bool   $supported Whether an earlier handler already said yes.
		 * @param string $provider  Destination slug.
		 */
		return apply_filters( 'backupease_remote_download_supported', false, $provider ) ? $provider : '';
	}

	/**
	 * Make sure a backup file is on this server, downloading part of it if it is not.
	 *
	 * Returns between chunks so a multi-gigabyte archive is pulled down across as many
	 * requests as it takes, rather than in one request that runs out of memory or time.
	 *
	 * @param array  $backup   Backup record.
	 * @param string $type     Either 'db' or 'zip'.
	 * @param int    $offset   Byte to resume from, zero based.
	 * @param int    $deadline Unix time this slice must stop by.
	 *
	 * @return array|WP_Error [ 'path', 'offset', 'total', 'done' ]
	 */
	public static function download_slice( array $backup, string $type, int $offset, int $deadline ) {
		$local = 'db' === $type ? $backup['db_file'] : $backup['zip_file'];

		if ( 0 === $offset && $local && file_exists( $local ) ) {
			return [
				'path'   => $local,
				'offset' => 0,
				'total'  => 0,
				'done'   => true,
			];
		}

		$remote_id = self::get_remote_id( $backup, $type );

		if ( '' === $remote_id ) {
			return new WP_Error(
				'file_unavailable',
				Msg::t( static fn() => __( 'This part of the backup is no longer available on the server or in your cloud storage.', 'backupease' ) )
			);
		}

		$destination = self::get_download_path( $backup, $type );
		$provider    = self::get_provider( $backup, $type );

		if ( 0 === $offset ) {
			Logger::info( sprintf( 'Restore: downloading %s file for backup #%d from %s.', $type, (int) $backup['id'], $provider ) );
		}

		if ( 'googledrive' === $provider ) {
			return self::download_drive_slice( $remote_id, $destination, $offset, $deadline );
		}

		/**
		 * Filters the download of a backup file from a storage destination.
		 *
		 * A destination that can resume should append its slice to $destination and
		 * return [ 'offset' => int, 'total' => int, 'done' => bool ]; it will be called
		 * again with the offset it reported until it says done. One that cannot should
		 * write the whole file and return true. Return a WP_Error to fail the restore,
		 * or null to say the destination is not mine.
		 *
		 * @param null|bool|array|WP_Error $handled     Null until a destination handles it.
		 * @param string                   $provider    Destination slug.
		 * @param array                    $backup      Backup record.
		 * @param string                   $type        Either 'db' or 'zip'.
		 * @param string                   $destination Absolute path to write the file to.
		 * @param int                      $offset      Byte to resume from, zero based.
		 * @param int                      $deadline    Unix time this slice must stop by.
		 */
		$result = apply_filters( 'backupease_download_from_destination', null, $provider, $backup, $type, $destination, $offset, $deadline );

		if ( null === $result ) {
			return new WP_Error(
				'no_download_handler',
				Msg::t(
					/* translators: %s: storage destination name */
					static fn() => __( 'BackupEase cannot download this backup from %s. Download it yourself and upload it to the server first.', 'backupease' ),
					$provider
				)
			);
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( is_array( $result ) ) {
			$done = ! empty( $result['done'] );

			if ( $done && ! file_exists( $destination ) ) {
				return new WP_Error( 'download_failed', Msg::t( static fn() => __( 'The backup file could not be downloaded from your cloud storage.', 'backupease' ) ) );
			}

			return [
				'path'   => $destination,
				'offset' => (int) ( $result['offset'] ?? 0 ),
				'total'  => (int) ( $result['total'] ?? 0 ),
				'done'   => $done,
			];
		}

		if ( ! file_exists( $destination ) ) {
			return new WP_Error( 'download_failed', Msg::t( static fn() => __( 'The backup file could not be downloaded from your cloud storage.', 'backupease' ) ) );
		}

		clearstatcache( true, $destination );
		$size = (int) filesize( $destination );

		return [
			'path'   => $destination,
			'offset' => $size,
			'total'  => $size,
			'done'   => true,
		];
	}

	/**
	 * Pull as much of a Google Drive file as fits in this slice.
	 *
	 * @param string $file_id     Remote file ID.
	 * @param string $destination Absolute path to write the file to.
	 * @param int    $offset      Byte to resume from, zero based.
	 * @param int    $deadline    Unix time this slice must stop by.
	 *
	 * @return array|WP_Error [ 'path', 'offset', 'total', 'done' ]
	 */
	private static function download_drive_slice( string $file_id, string $destination, int $offset, int $deadline ) {
		$drive = self::make_drive();

		if ( is_wp_error( $drive ) ) {
			return $drive;
		}

		$total = $drive->get_remote_size( $file_id );

		if ( is_wp_error( $total ) ) {
			return $total;
		}

		if ( $total < 1 ) {
			return new WP_Error( 'download_failed', Msg::t( static fn() => __( 'Your cloud storage did not report the size of this backup, so it cannot be downloaded.', 'backupease' ) ) );
		}

		do {
			$written = $drive->download_chunk( $file_id, $destination, $offset );

			if ( is_wp_error( $written ) ) {
				return $written;
			}

			if ( 0 === $written ) {
				break;
			}

			$offset += $written;
		} while ( $offset < $total && time() < $deadline );

		$done = $offset >= $total;

		clearstatcache( true, $destination );

		if ( $done && (int) filesize( $destination ) !== $total ) {
			return new WP_Error(
				'download_incomplete',
				Msg::t( static fn() => __( 'The backup did not download in one piece. Please try again.', 'backupease' ) )
			);
		}

		return [
			'path'   => $destination,
			'offset' => $offset,
			'total'  => $total,
			'done'   => $done,
		];
	}

	/**
	 * An authenticated Google Drive provider.
	 *
	 * @return \BackupEase\StorageProviders\GoogleDrive|WP_Error
	 */
	public static function make_drive() {
		$settings = Plugin::get_settings();
		$drive    = new \BackupEase\StorageProviders\GoogleDrive();

		$authenticated = $drive->authenticate(
			[
				'client_id'     => $settings['google_drive_client_id'] ?? '',
				'client_secret' => $settings['google_drive_client_secret'] ?? '',
				'access_token'  => $settings['google_drive_token'] ?? '',
				'refresh_token' => $settings['google_drive_refresh'] ?? '',
				'folder_id'     => $settings['google_drive_folder_id'] ?? '',
			]
		);

		if ( is_wp_error( $authenticated ) ) {
			return $authenticated;
		}

		return $drive;
	}

	/**
	 * Remote file ID for one part of a backup.
	 *
	 * The destination is resolved first and passed on, so the ID that comes back is
	 * always the one belonging to the destination the file will actually be fetched
	 * from. A backup held on two add-on destinations would otherwise be able to answer
	 * with one destination's ID while the download went to the other.
	 *
	 * @param array  $backup Backup record.
	 * @param string $type   Either 'db' or 'zip'.
	 *
	 * @return string File ID, or '' when there is none.
	 */
	private static function get_remote_id( array $backup, string $type ): string {
		$id = $backup[ 'googledrive_' . $type . '_file_id' ] ?? '';

		if ( '' !== $id ) {
			return $id;
		}

		/**
		 * Filters the remote file ID for one part of a backup.
		 *
		 * @param string $id       Empty string until a destination supplies one.
		 * @param array  $backup   Backup record.
		 * @param string $type     Either 'db' or 'zip'.
		 * @param string $provider Destination slug the file will be fetched from.
		 */
		return (string) apply_filters( 'backupease_remote_file_id', '', $backup, $type, self::get_provider( $backup, $type ) );
	}

	/**
	 * Which destination a backup file will be downloaded from.
	 *
	 * @param array  $backup Backup record.
	 * @param string $type   Either 'db' or 'zip'.
	 *
	 * @return string Destination slug.
	 */
	private static function get_provider( array $backup, string $type ): string {
		if ( '' !== ( $backup[ 'googledrive_' . $type . '_file_id' ] ?? '' ) ) {
			return 'googledrive';
		}

		$first = '';
		foreach ( $backup['storage_locations'] as $location ) {
			if ( 'local' === $location ) {
				continue;
			}
			if ( '' !== (string) apply_filters( 'backupease_remote_file_id', '', $backup, $type, $location ) ) {
				return $location;
			}
			if ( '' === $first ) {
				$first = $location;
			}
		}

		return '' !== $first ? $first : 'local';
	}

	/**
	 * Where a downloaded backup file is written to.
	 *
	 * @param array  $backup Backup record.
	 * @param string $type   Either 'db' or 'zip'.
	 *
	 * @return string Absolute path.
	 */
	private static function get_download_path( array $backup, string $type ): string {
		$stored = 'db' === $type ? $backup['db_file'] : $backup['zip_file'];
		$name   = '' !== $stored ? basename( $stored ) : sprintf( 'backupease-%d.%s', (int) $backup['id'], 'db' === $type ? 'sql' : 'zip' );

		return wp_normalize_path( trailingslashit( Paths::get_staging_dir() ) . sanitize_file_name( $name ) );
	}
}
