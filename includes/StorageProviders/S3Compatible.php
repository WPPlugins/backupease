<?php
namespace BackupEase\StorageProviders;

use WP_Error;
use BackupEase\Msg;
use BackupEase\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * S3Compatible
 *
 * Amazon S3 and every service that speaks the same API (Backblaze B2, Wasabi,
 * Cloudflare R2, DigitalOcean Spaces, MinIO). Requests are signed with AWS
 * Signature Version 4 and sent with wp_remote_request(), so no SDK is needed.
 * Large files go up as a multipart upload that can stop at a deadline and be
 * resumed in the next request; downloads come back in ranged chunks.
 *
 * Objects are addressed path style (`https://endpoint/bucket/key`), which all of
 * the services above accept.
 */
final class S3Compatible implements StorageInterface {
	use HttpRetry;
	use ChunkedDownload;

	/**
	 * Destination slug.
	 *
	 * @var string
	 */
	public const SLUG = 's3compatible';

	/**
	 * Smallest part S3 accepts in a multipart upload (all parts but the last).
	 *
	 * @var int
	 */
	private const MIN_PART = 5242880;

	/**
	 * Largest part this class sends. S3 allows 5 GiB; a piece is held in memory.
	 *
	 * @var int
	 */
	private const MAX_PART = 536870912;

	/**
	 * Most parts a multipart upload may have.
	 *
	 * @var int
	 */
	private const MAX_PARTS = 10000;

	/**
	 * Bytes fetched per ranged download request.
	 *
	 * @var int
	 */
	private const DOWNLOAD_CHUNK = 5242880;

	/**
	 * Endpoint base URL, scheme and host (and port) only.
	 *
	 * @var string
	 */
	private string $endpoint = '';

	/**
	 * Signing region.
	 *
	 * @var string
	 */
	private string $region = 'us-east-1';

	/**
	 * Bucket name.
	 *
	 * @var string
	 */
	private string $bucket = '';

	/**
	 * Access key ID.
	 *
	 * @var string
	 */
	private string $access_key = '';

	/**
	 * Secret access key.
	 *
	 * @var string
	 */
	private string $secret_key = '';

	/**
	 * Folder inside the bucket, empty or ending in a slash.
	 *
	 * @var string
	 */
	private string $prefix = '';

	/**
	 * Whether a complete configuration was accepted.
	 *
	 * @var bool
	 */
	private bool $authenticated = false;

	/**
	 * Credentials from the plugin settings, with the secret decrypted.
	 *
	 * @param array $settings Plugin settings (Plugin::get_settings()).
	 *
	 * @return array
	 */
	public static function credentials_from_settings( array $settings ): array {
		return [
			'endpoint'   => (string) ( $settings['s3_endpoint'] ?? '' ),
			'region'     => (string) ( $settings['s3_region'] ?? '' ),
			'bucket'     => (string) ( $settings['s3_bucket'] ?? '' ),
			'access_key' => (string) ( $settings['s3_access_key'] ?? '' ),
			'secret_key' => Plugin::decrypt_value( (string) ( $settings['s3_secret_key'] ?? '' ) ),
			'path'       => (string) ( $settings['s3_path'] ?? '' ),
		];
	}

	/**
	 * Whether the settings hold everything an upload needs.
	 *
	 * @param array $settings Plugin settings.
	 *
	 * @return bool
	 */
	public static function is_configured( array $settings ): bool {
		return true === ( new self() )->authenticate( self::credentials_from_settings( $settings ) );
	}

	/**
	 * Check and store the configuration. Makes no request.
	 *
	 * @param array $credentials Keys: endpoint, region, bucket, access_key, secret_key, path.
	 *
	 * @return bool|WP_Error
	 */
	public function authenticate( array $credentials ) {
		$this->authenticated = false;

		$bucket     = trim( (string) ( $credentials['bucket'] ?? '' ) );
		$access_key = trim( (string) ( $credentials['access_key'] ?? '' ) );
		$secret_key = trim( (string) ( $credentials['secret_key'] ?? '' ) );
		$region     = trim( (string) ( $credentials['region'] ?? '' ) );
		$endpoint   = trim( (string) ( $credentials['endpoint'] ?? '' ) );

		if ( '' === $bucket || '' === $access_key || '' === $secret_key ) {
			return new WP_Error(
				's3_not_configured',
				Msg::t( static fn() => __( 'S3 storage is not set up. Enter the bucket, access key and secret key in Settings → Storage.', 'backupease' ) )
			);
		}

		if ( 1 !== preg_match( '/^[A-Za-z0-9._-]{3,63}$/', $bucket ) ) {
			return new WP_Error(
				's3_invalid_bucket',
				Msg::t( static fn() => __( 'The bucket name may only contain letters, numbers, dots, dashes and underscores.', 'backupease' ) )
			);
		}

		if ( '' === $region ) {
			$region = 'us-east-1';
		}

		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,40}$/', $region ) ) {
			return new WP_Error(
				's3_invalid_region',
				Msg::t( static fn() => __( 'The region may only contain letters, numbers and dashes, for example us-east-1.', 'backupease' ) )
			);
		}

		if ( '' === $endpoint ) {
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The address of the storage the site owner chose for backups; no scripts or images are loaded from it.
			$endpoint = 'https://s3.' . $region . '.amazonaws.com';
		} elseif ( false === strpos( $endpoint, '://' ) ) {
			$endpoint = 'https://' . $endpoint;
		}

		$parts  = wp_parse_url( $endpoint );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = (string) ( $parts['host'] ?? '' );

		if ( '' === $host || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new WP_Error(
				's3_invalid_endpoint',
				Msg::t( static fn() => __( 'The endpoint must be a web address such as https://s3.us-west-004.backblazeb2.com.', 'backupease' ) )
			);
		}

		$port = (int) ( $parts['port'] ?? 0 );
		if ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
			$port = 0;
		}

		$this->endpoint   = $scheme . '://' . strtolower( $host ) . ( $port > 0 ? ':' . $port : '' );
		$this->region     = $region;
		$this->bucket     = $bucket;
		$this->access_key = $access_key;
		$this->secret_key = $secret_key;
		$this->prefix     = self::clean_prefix( (string) ( $credentials['path'] ?? '' ) );

		$this->authenticated = true;

		return true;
	}

	/**
	 * Turn a typed folder path into an object key prefix.
	 *
	 * @param string $path Folder path, for example "backups/site1".
	 *
	 * @return string Empty, or the cleaned path ending in a slash.
	 */
	public static function clean_prefix( string $path ): string {
		$segments = array_filter(
			explode( '/', str_replace( '\\', '/', $path ) ),
			static function ( string $segment ): bool {
				return '' !== $segment && '.' !== $segment && '..' !== $segment;
			}
		);

		return empty( $segments ) ? '' : implode( '/', $segments ) . '/';
	}

	/**
	 * Object key for a backup file name.
	 *
	 * @param string $name File name.
	 *
	 * @return string
	 */
	public function object_key( string $name ): string {
		return $this->prefix . basename( $name );
	}

	/**
	 * Quick check that the keys and bucket are accepted, for the pre-flight.
	 *
	 * Lists at most one object. A key that may write but not list is still let through,
	 * because uploads do not need the list permission.
	 *
	 * @return bool|WP_Error
	 */
	public function check_access() {
		if ( ! $this->authenticated ) {
			return new WP_Error( 's3_not_configured', __( 'S3 storage is not set up.', 'backupease' ) );
		}

		$response = $this->send( 'GET', '', [ 'list-type' => '2', 'max-keys' => '1', 'prefix' => $this->prefix ] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code ) {
			return true;
		}

		if ( 403 === $code && 'AccessDenied' === $this->error_code( $response ) ) {
			return true;
		}

		return $this->response_error( $response );
	}

	/**
	 * Write a small file, read it back and delete it.
	 *
	 * @return bool|WP_Error
	 */
	public function test_connection() {
		if ( ! $this->authenticated ) {
			return new WP_Error( 's3_not_configured', __( 'S3 storage is not set up.', 'backupease' ) );
		}

		$key     = $this->prefix . 'backupease-connection-test-' . wp_generate_password( 8, false ) . '.txt';
		$content = 'BackupEase connection test ' . gmdate( 'c' );

		$put = $this->send( 'PUT', $key, [], $content );
		if ( is_wp_error( $put ) ) {
			return $put;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $put ) ) {
			return $this->response_error( $put );
		}

		$get = $this->send( 'GET', $key );
		if ( is_wp_error( $get ) ) {
			$this->send( 'DELETE', $key );
			return $get;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $get ) || wp_remote_retrieve_body( $get ) !== $content ) {
			$this->send( 'DELETE', $key );
			return new WP_Error(
				's3_read_back_failed',
				__( 'A test file was written to the bucket but could not be read back.', 'backupease' )
			);
		}

		$delete = $this->delete_file( $key );
		if ( is_wp_error( $delete ) ) {
			return $delete;
		}

		return true;
	}

	/**
	 * Start an upload of one local file. Sends nothing yet.
	 *
	 * @param string $local_file_path    Local file.
	 * @param string $remote_destination File name to store it under.
	 * @param array  $metadata           Unused.
	 *
	 * @return array|WP_Error Session array for upload_step().
	 */
	public function start_upload_session( string $local_file_path, string $remote_destination, array $metadata = [] ) {
		unset( $metadata );

		if ( ! is_readable( $local_file_path ) ) {
			return new WP_Error( 'file_not_found', __( 'The backup file to upload was not found.', 'backupease' ) );
		}

		$size = (int) filesize( $local_file_path );

		$floor = (int) ( ceil( $size / self::MAX_PARTS / 1048576 ) * 1048576 );
		$part  = UploadChunkSize::bytes( self::SLUG, 1048576, max( self::MIN_PART, $floor ), self::MAX_PART );

		return [
			'file'      => $local_file_path,
			'key'       => $this->object_key( $remote_destination ),
			'size'      => $size,
			'offset'    => 0,
			'part_size' => $part,
			'upload_id' => '',
			'parts'     => [],
			'done'      => false,
		];
	}

	/**
	 * Send the next parts of an upload until it is finished or the deadline passes.
	 *
	 * @param array         $session     Session from start_upload_session() or an earlier call.
	 * @param int           $deadline    Unix time to stop sending new parts.
	 * @param int           $backup_id   Backup post ID for a Backup Log upload (cancel and live
	 *                                   progress), 0 during a backup run.
	 * @param callable|null $on_progress Called with ( bytes uploaded, file size ) after each part.
	 *
	 * @return array|WP_Error Updated session; 'done' is true once the object exists.
	 */
	public function upload_step( array $session, int $deadline, int $backup_id = 0, ?callable $on_progress = null ) {
		if ( ! $this->authenticated ) {
			return new WP_Error( 's3_not_configured', __( 'S3 storage is not set up.', 'backupease' ) );
		}

		$size = (int) $session['size'];
		$key  = (string) $session['key'];
		$part = (int) $session['part_size'];

		if ( '' === $session['upload_id'] && $size <= $part ) {
			if ( $backup_id > 0 && Plugin::is_upload_cancelled( $backup_id, self::SLUG ) ) {
				return $this->cancelled_error();
			}

			$body = $this->read_part( (string) $session['file'], 0, max( 1, $size ) );
			if ( is_wp_error( $body ) ) {
				return $body;
			}

			$this->report_bytes( $backup_id, 0, $size, $on_progress );
			$response = $this->send( 'PUT', $key, [], $body );
			Plugin::report_upload_bytes( null );

			if ( is_wp_error( $response ) ) {
				return $response;
			}
			if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return $this->response_error( $response );
			}

			$session['offset'] = $size;
			$session['done']   = true;

			if ( null !== $on_progress ) {
				$on_progress( $size, $size );
			}

			return $session;
		}

		if ( '' === $session['upload_id'] ) {
			$response = $this->send( 'POST', $key, [ 'uploads' => '' ], '', false );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			if ( 1 !== preg_match( '#<UploadId>([^<]+)</UploadId>#', wp_remote_retrieve_body( $response ), $match ) ) {
				return $this->response_error( $response );
			}
			$session['upload_id'] = $match[1];
		}

		while ( (int) $session['offset'] < $size ) {
			if ( $backup_id > 0 && Plugin::is_upload_cancelled( $backup_id, self::SLUG ) ) {
				$this->abort_upload( $session );
				return $this->cancelled_error();
			}

			$offset = (int) $session['offset'];
			$body   = $this->read_part( (string) $session['file'], $offset, min( $part, $size - $offset ) );
			if ( is_wp_error( $body ) ) {
				$this->abort_upload( $session );
				return $body;
			}

			$number = count( $session['parts'] ) + 1;

			$this->report_bytes( $backup_id, $offset, $size, $on_progress );
			$response = $this->send(
				'PUT',
				$key,
				[
					'partNumber' => (string) $number,
					'uploadId'   => (string) $session['upload_id'],
				],
				$body
			);
			Plugin::report_upload_bytes( null );

			if ( is_wp_error( $response ) ) {
				$this->abort_upload( $session );
				return $response;
			}
			if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				$error = $this->response_error( $response );
				$this->abort_upload( $session );
				return $error;
			}

			$etag = wp_remote_retrieve_header( $response, 'etag' );
			$etag = is_array( $etag ) ? (string) reset( $etag ) : (string) $etag;

			$session['parts'][ $number ] = $etag;
			$session['offset']           = $offset + strlen( $body );

			if ( null !== $on_progress ) {
				$on_progress( (int) $session['offset'], $size );
			}

			if ( time() >= $deadline && (int) $session['offset'] < $size ) {
				return $session;
			}
		}

		$xml = '<CompleteMultipartUpload>';
		foreach ( $session['parts'] as $number => $etag ) {
			$xml .= '<Part><PartNumber>' . (int) $number . '</PartNumber><ETag>' . esc_html( $etag ) . '</ETag></Part>';
		}
		$xml .= '</CompleteMultipartUpload>';

		$response = $this->send( 'POST', $key, [ 'uploadId' => (string) $session['upload_id'] ], $xml, false );
		if ( is_wp_error( $response ) ) {
			$this->abort_upload( $session );
			return $response;
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || false !== strpos( wp_remote_retrieve_body( $response ), '<Error>' ) ) {
			$error = $this->response_error( $response );
			$this->abort_upload( $session );
			return $error;
		}

		$session['done'] = true;

		return $session;
	}

	/**
	 * Abandon an unfinished multipart upload so the parts stop taking space.
	 *
	 * @param array $session Upload session.
	 *
	 * @return void
	 */
	public function abort_upload( array $session ): void {
		if ( empty( $session['upload_id'] ) || ! $this->authenticated ) {
			return;
		}

		$this->send( 'DELETE', (string) $session['key'], [ 'uploadId' => (string) $session['upload_id'] ] );
	}

	/**
	 * Upload a whole file in one call (Backup Log uploads, which run without a time limit).
	 *
	 * @param string $local_file_path    Local file.
	 * @param string $remote_destination File name to store it under.
	 * @param array  $options            Optional 'backup_id' (int) and 'on_progress' (callable).
	 *
	 * @return array|WP_Error [ 'id' => object key, 'size' => bytes ].
	 */
	public function upload_file( string $local_file_path, string $remote_destination, array $options = [] ) {
		$session = $this->start_upload_session( $local_file_path, $remote_destination );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		$on_progress = isset( $options['on_progress'] ) && is_callable( $options['on_progress'] ) ? $options['on_progress'] : null;

		while ( empty( $session['done'] ) ) {
			$session = $this->upload_step( $session, PHP_INT_MAX, (int) ( $options['backup_id'] ?? 0 ), $on_progress );
			if ( is_wp_error( $session ) ) {
				return $session;
			}
		}

		return [
			'id'   => $session['key'],
			'size' => $session['size'],
		];
	}

	/**
	 * Not used: parts are sent by upload_step(), which needs the whole session.
	 *
	 * @param string $session_id Unused.
	 * @param string $chunk_data Unused.
	 * @param int    $offset     Unused.
	 * @param int    $total_size Unused.
	 *
	 * @return WP_Error
	 */
	public function upload_chunk( string $session_id, string $chunk_data, int $offset, int $total_size ) {
		unset( $session_id, $chunk_data, $offset, $total_size );

		return new WP_Error( 'not_supported', __( 'Use upload_step() for S3 uploads.', 'backupease' ) );
	}

	/**
	 * Download one chunk of an object and append it to a local file.
	 *
	 * @param string $key               Object key.
	 * @param string $local_destination Local file.
	 * @param int    $offset            Byte to start at.
	 *
	 * @return array|WP_Error [ 'written' => bytes, 'total' => object size ].
	 */
	public function download_chunk( string $key, string $local_destination, int $offset ) {
		$response = $this->send( 'GET', $key, [], '', true, [ 'Range' => 'bytes=' . $offset . '-' . ( $offset + self::DOWNLOAD_CHUNK - 1 ) ] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( 404 === $code ) {
			return new WP_Error( 'not_found', __( 'The backup file is no longer in the S3 bucket.', 'backupease' ) );
		}

		if ( 200 === $code && 0 === $offset ) {
			$total = strlen( $body );
		} elseif ( 206 === $code ) {
			$range = wp_remote_retrieve_header( $response, 'content-range' );
			$range = is_array( $range ) ? (string) reset( $range ) : (string) $range;
			$total = 1 === preg_match( '#/(\d+)$#', $range, $match ) ? (int) $match[1] : 0;
		} elseif ( 200 === $code ) {
			return new WP_Error( 'range_unsupported', __( 'The storage service sent the whole file instead of the requested part.', 'backupease' ) );
		} else {
			return $this->response_error( $response );
		}

		$written = $this->append_chunk( $local_destination, $body, $offset );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		return [
			'written' => (int) $written,
			'total'   => $total,
		];
	}

	/**
	 * Download a whole object.
	 *
	 * @param string $remote_file_id    Object key.
	 * @param string $local_destination Local file.
	 *
	 * @return bool|WP_Error
	 */
	public function download_file( string $remote_file_id, string $local_destination ) {
		$offset = 0;

		do {
			$chunk = $this->download_chunk( $remote_file_id, $local_destination, $offset );
			if ( is_wp_error( $chunk ) ) {
				return $chunk;
			}
			$offset += $chunk['written'];
		} while ( $chunk['written'] > 0 && $offset < $chunk['total'] );

		return true;
	}

	/**
	 * Delete an object. S3 answers the same whether or not it existed.
	 *
	 * @param string $remote_file_id Object key.
	 *
	 * @return bool|WP_Error
	 */
	public function delete_file( string $remote_file_id ) {
		$response = $this->send( 'DELETE', $remote_file_id );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 204 === $code || 200 === $code ) {
			return true;
		}

		if ( 404 === $code ) {
			return new WP_Error( 'not_found', __( 'The backup file is no longer in the S3 bucket.', 'backupease' ) );
		}

		return $this->response_error( $response );
	}

	/**
	 * List backup files in the folder.
	 *
	 * @param int $limit Most files to return.
	 *
	 * @return array|WP_Error
	 */
	public function list_backups( int $limit = 50 ) {
		$response = $this->send( 'GET', '', [ 'list-type' => '2', 'max-keys' => (string) max( 1, min( 1000, $limit ) ), 'prefix' => $this->prefix ] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $this->response_error( $response );
		}

		preg_match_all( '#<Contents>(.*?)</Contents>#s', wp_remote_retrieve_body( $response ), $items );

		$files = [];
		foreach ( $items[1] as $item ) {
			$key  = 1 === preg_match( '#<Key>([^<]*)</Key>#', $item, $m ) ? html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1 ) : '';
			$name = basename( $key );

			if ( 0 !== strpos( $name, 'database-' ) && 0 !== strpos( $name, 'files-' ) ) {
				continue;
			}

			$files[] = [
				'id'         => $key,
				'name'       => $name,
				'size'       => 1 === preg_match( '#<Size>(\d+)</Size>#', $item, $m ) ? (int) $m[1] : 0,
				'created_at' => 1 === preg_match( '#<LastModified>([^<]+)</LastModified>#', $item, $m ) ? gmdate( 'Y-m-d H:i:s', (int) strtotime( $m[1] ) ) : '',
				'type'       => 0 === strpos( $name, 'database-' ) ? 'database' : 'files',
			];
		}

		return $files;
	}

	/**
	 * Size and date of an object.
	 *
	 * @param string $remote_file_id Object key.
	 *
	 * @return array|WP_Error
	 */
	public function get_file_metadata( string $remote_file_id ) {
		$response = $this->send( 'HEAD', $remote_file_id );

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $this->response_error( $response );
		}

		return [
			'id'   => $remote_file_id,
			'name' => basename( $remote_file_id ),
			'size' => (int) wp_remote_retrieve_header( $response, 'content-length' ),
		];
	}

	/**
	 * S3 has no quota to read.
	 *
	 * @return WP_Error
	 */
	public function get_storage_quota() {
		return new WP_Error( 'not_supported', __( 'S3 storage does not report free space.', 'backupease' ) );
	}

	/**
	 * Whether a complete configuration was accepted.
	 *
	 * @return bool
	 */
	public function is_authenticated(): bool {
		return $this->authenticated;
	}

	/**
	 * Provider name.
	 *
	 * @return string
	 */
	public function get_provider_name(): string {
		return __( 'S3 Compatible', 'backupease' );
	}

	/**
	 * Provider icon URL.
	 *
	 * @return string
	 */
	public function get_provider_icon(): string {
		return BACKUPEASE_PLUGIN_URL . 'assets/img/icon-s3.svg';
	}

	/**
	 * Read part of a local file.
	 *
	 * @param string $file   Local file.
	 * @param int    $offset Byte to start at.
	 * @param int    $length Bytes to read.
	 *
	 * @return string|WP_Error
	 */
	private function read_part( string $file, int $offset, int $length ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file, 'rb' );

		if ( false === $handle ) {
			return new WP_Error( 'file_open_failed', __( 'The backup file could not be opened for upload.', 'backupease' ) );
		}

		fseek( $handle, $offset );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$data = fread( $handle, $length );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		return false === $data ? '' : $data;
	}

	/**
	 * Move the Backup Log card while a part is on the wire.
	 *
	 * @param int           $backup_id   Backup post ID, 0 during a backup run.
	 * @param int           $offset      Bytes sent before this part.
	 * @param int           $size        File size.
	 * @param callable|null $on_progress Progress callback.
	 *
	 * @return void
	 */
	private function report_bytes( int $backup_id, int $offset, int $size, ?callable $on_progress ): void {
		if ( $backup_id <= 0 || null === $on_progress ) {
			return;
		}

		Plugin::report_upload_bytes(
			static function ( int $sent ) use ( $offset, $size, $on_progress ): void {
				$on_progress( min( $size, $offset + $sent ), $size );
			}
		);
	}

	/**
	 * Error returned when the user cancelled the upload.
	 *
	 * @return WP_Error
	 */
	private function cancelled_error(): WP_Error {
		return new WP_Error( 'backupease_upload_cancelled', __( 'Upload cancelled.', 'backupease' ) );
	}

	/**
	 * Send a signed request.
	 *
	 * @param string $method  HTTP method.
	 * @param string $key     Object key, or '' for the bucket.
	 * @param array  $query   Query parameters.
	 * @param string $body    Request body.
	 * @param bool   $retry   Whether a transient failure may be sent again.
	 * @param array  $headers Extra headers.
	 *
	 * @return array|WP_Error
	 */
	private function send( string $method, string $key, array $query = [], string $body = '', bool $retry = true, array $headers = [] ) {
		$path = '/' . rawurlencode( $this->bucket );
		if ( '' !== $key ) {
			$path .= '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
		}

		ksort( $query );
		$pairs = [];
		foreach ( $query as $name => $value ) {
			$pairs[] = rawurlencode( (string) $name ) . '=' . rawurlencode( (string) $value );
		}
		$query_string = implode( '&', $pairs );

		$url  = $this->endpoint . $path . ( '' !== $query_string ? '?' . $query_string : '' );
		$host = (string) wp_parse_url( $this->endpoint, PHP_URL_HOST );
		$port = wp_parse_url( $this->endpoint, PHP_URL_PORT );
		if ( $port ) {
			$host .= ':' . (int) $port;
		}

		$amz_date     = gmdate( 'Ymd\THis\Z' );
		$date         = substr( $amz_date, 0, 8 );
		$payload_hash = hash( 'sha256', $body );

		$signed = [
			'host'                 => $host,
			'x-amz-content-sha256' => $payload_hash,
			'x-amz-date'           => $amz_date,
		];
		ksort( $signed );

		$canonical_headers = '';
		foreach ( $signed as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
		}
		$signed_names = implode( ';', array_keys( $signed ) );

		$canonical_request = implode( "\n", [ $method, $path, $query_string, $canonical_headers, $signed_names, $payload_hash ] );
		$scope             = $date . '/' . $this->region . '/s3/aws4_request';
		$string_to_sign    = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );

		$signing_key = hash_hmac( 'sha256', 'aws4_request', hash_hmac( 'sha256', 's3', hash_hmac( 'sha256', $this->region, hash_hmac( 'sha256', $date, 'AWS4' . $this->secret_key, true ), true ), true ), true );
		$signature   = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		$headers['x-amz-content-sha256'] = $payload_hash;
		$headers['x-amz-date']           = $amz_date;
		$headers['Authorization']        = 'AWS4-HMAC-SHA256 Credential=' . $this->access_key . '/' . $scope . ', SignedHeaders=' . $signed_names . ', Signature=' . $signature;

		$args = [
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 300,
		];

		if ( '' !== $body || in_array( $method, [ 'PUT', 'POST' ], true ) ) {
			$args['body'] = $body;
		}

		return $retry ? $this->request_with_retry( $url, $args ) : wp_remote_request( $url, $args );
	}

	/**
	 * The S3 error code in a response body, if any.
	 *
	 * @param array $response wp_remote_request() response.
	 *
	 * @return string
	 */
	private function error_code( array $response ): string {
		return 1 === preg_match( '#<Code>([^<]+)</Code>#', wp_remote_retrieve_body( $response ), $match ) ? $match[1] : '';
	}

	/**
	 * Turn a failed response into a readable error.
	 *
	 * @param array $response wp_remote_request() response.
	 *
	 * @return WP_Error
	 */
	private function response_error( array $response ): WP_Error {
		$http = (int) wp_remote_retrieve_response_code( $response );
		$code = $this->error_code( $response );

		$known = [
			'InvalidAccessKeyId'           => __( 'The access key ID was not accepted. Check it in Settings → Storage.', 'backupease' ),
			'SignatureDoesNotMatch'        => __( 'The secret access key was not accepted. Check it in Settings → Storage.', 'backupease' ),
			'NoSuchBucket'                 => __( 'The bucket was not found. Check the bucket name, endpoint and region.', 'backupease' ),
			'AccessDenied'                 => __( 'The key does not have permission to use this bucket.', 'backupease' ),
			'AuthorizationHeaderMalformed' => __( 'The region does not match the bucket. Check the region in Settings → Storage.', 'backupease' ),
			'PermanentRedirect'            => __( 'The bucket is in another region. Check the endpoint and region in Settings → Storage.', 'backupease' ),
		];

		if ( isset( $known[ $code ] ) ) {
			$message = $known[ $code ];
		} elseif ( 1 === preg_match( '#<Message>([^<]+)</Message>#', wp_remote_retrieve_body( $response ), $match ) ) {
			$message = sprintf(
				/* translators: 1: HTTP status code, 2: error text from the storage service */
				__( 'The storage service answered %1$d: %2$s', 'backupease' ),
				$http,
				sanitize_text_field( $match[1] )
			);
		} else {
			$message = sprintf(
				/* translators: %d: HTTP status code */
				__( 'The storage service answered with HTTP %d.', 'backupease' ),
				$http
			);
		}

		return new WP_Error( '' !== $code ? 's3_' . sanitize_key( $code ) : 's3_http_' . $http, $message );
	}
}
