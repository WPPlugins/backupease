<?php
namespace BackupEase\StorageProviders;

use BackupEase\BackupEngine;

defined( 'ABSPATH' ) || exit;

/**
 * How many bytes a chunked HTTP upload sends per request.
 *
 * One rule for every provider that uploads in pieces (Google Drive here, and
 * OneDrive, Dropbox and S3 in Pro). Each request opens a new connection and
 * waits for the provider to acknowledge the range before the next one goes,
 * so small pieces spend more time waiting than sending. The size comes from
 * the aggressiveness setting, is capped by the memory the request has left,
 * and is then fitted to the provider's own limits.
 *
 * A class rather than a trait so Pro can check for it with class_exists() and
 * keep working against an older free plugin that does not have it.
 */
final class UploadChunkSize {

	/**
	 * Bytes to send per request for one provider.
	 *
	 * @param string $provider    Provider slug, passed to the filter.
	 * @param int    $multiple_of Size the provider requires the piece to be a multiple of.
	 * @param int    $min         Smallest piece the provider accepts (except the last one).
	 * @param int    $max         Largest piece the provider accepts.
	 * @return int
	 */
	public static function bytes( string $provider, int $multiple_of = 1, int $min = 1, int $max = PHP_INT_MAX ): int {
		$config = BackupEngine::get_instance()->get_aggressiveness_config();
		$size   = (int) ( $config['upload_chunk_size'] ?? 33554432 );

		$memory_limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $memory_limit > 0 ) {
			$size = min( $size, (int) ( ( $memory_limit - memory_get_usage( true ) ) / 3 ) );
		}

		/**
		 * Filters how many bytes a chunked upload sends per request.
		 *
		 * The result is still fitted to the provider's limits afterwards.
		 *
		 * @param int    $size     Bytes per request.
		 * @param string $provider Provider slug: googledrive, onedrive, dropbox or s3compatible.
		 */
		$size = (int) apply_filters( 'backupease_upload_chunk_size', $size, $provider );

		$multiple_of = max( 1, $multiple_of );
		$size        = min( $max, $size );
		$size        = intdiv( $size, $multiple_of ) * $multiple_of;
		$floor       = (int) ceil( max( 1, $min ) / $multiple_of ) * $multiple_of;

		return max( $floor, $size );
	}
}
