<?php
namespace BackupEase\StorageProviders;

use WP_Error;
use BackupEase\Msg;

defined( 'ABSPATH' ) || exit;

/**
 * ChunkedDownload
 *
 * Shared write half of a resumable download. Every provider fetches its bytes
 * differently - a Range header, an SFTP read, an FTP transfer - but they all then put
 * those bytes on disk in exactly the same way, and getting that half wrong corrupts a
 * restore silently rather than loudly. It is written once here.
 */
trait ChunkedDownload {

	/**
	 * Append one downloaded chunk to a local file.
	 *
	 * @param string $local_destination Absolute path to write to.
	 * @param string $chunk             The bytes.
	 * @param int    $offset            Byte offset the chunk belongs at, zero based.
	 *
	 * @return int|WP_Error Bytes written, or error.
	 */
	protected function append_chunk( string $local_destination, string $chunk, int $offset ) {
		$length = strlen( $chunk );

		if ( 0 === $length ) {
			return 0;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $local_destination, 0 === $offset ? 'wb' : 'ab' );

		if ( false === $handle ) {
			return new WP_Error(
				'file_open_failed',
				Msg::t( static fn() => __( 'The downloaded backup could not be written. Please check folder permissions.', 'backupease' ) )
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$written = fwrite( $handle, $chunk );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( false === $written || $written < $length ) {
			return new WP_Error(
				'write_failed',
				Msg::t( static fn() => __( 'The downloaded backup could not be written in full. The server may be out of disk space.', 'backupease' ) )
			);
		}

		return $written;
	}
}
