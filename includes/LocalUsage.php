<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * How much disk space the backups kept on this server use.
 *
 * Read only. Counts the database and files archives of recorded backups that are
 * still on disk. The result is cached for a minute.
 */
final class LocalUsage {

	const TRANSIENT = 'backupease_local_usage';

	/**
	 * Count and size of the local backup files.
	 *
	 * @return array{files:int,bytes:int}
	 */
	public static function get_totals(): array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['files'], $cached['bytes'] ) ) {
			return [
				'files' => (int) $cached['files'],
				'bytes' => (int) $cached['bytes'],
			];
		}

		$files = 0;
		$bytes = 0;
		$seen  = [];
		$page  = 1;

		do {
			$ids = get_posts(
				[
					'post_type'              => BackupHistory::POST_TYPE,
					'post_status'            => 'any',
					'posts_per_page'         => 100,
					'paged'                  => $page,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'update_post_term_cache' => false,
				]
			);

			update_meta_cache( 'post', $ids );

			foreach ( $ids as $id ) {
				foreach ( [ '_backupease_db_file', '_backupease_zip_file' ] as $key ) {
					$path = Paths::resolve_backup_file_path( (string) get_post_meta( $id, $key, true ) );
					if ( ! $path || isset( $seen[ $path ] ) || ! is_file( $path ) ) {
						continue;
					}
					$seen[ $path ] = true;
					$size          = filesize( $path );
					if ( false !== $size ) {
						++$files;
						$bytes += (int) $size;
					}
				}
			}

			++$page;
		} while ( count( $ids ) === 100 );

		$totals = [
			'files' => $files,
			'bytes' => $bytes,
		];
		set_transient( self::TRANSIENT, $totals, MINUTE_IN_SECONDS );

		return $totals;
	}

	/**
	 * The one line shown to the user.
	 *
	 * @return string Plain text, not escaped.
	 */
	public static function get_line(): string {
		$totals = self::get_totals();

		return sprintf(
			/* translators: 1: number of files, 2: size such as 4.2 GB */
			_n( 'Local backups: %1$d file, %2$s', 'Local backups: %1$d files, %2$s', $totals['files'], 'backupease' ),
			$totals['files'],
			size_format( $totals['bytes'] )
		);
	}
}
