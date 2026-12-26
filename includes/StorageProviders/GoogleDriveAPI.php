<?php
namespace BackupEase\StorageProviders;

use WP_Error;
use BackupEase\Msg;

defined( 'ABSPATH' ) || exit;

/**
 * Google Drive REST API Wrapper
 * Lightweight implementation using WordPress HTTP API
 */
class GoogleDriveAPI {
	use HttpRetry;

	private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	private const UPLOAD_URL = 'https://www.googleapis.com/upload/drive/v3/files';
	private const FILES_URL = 'https://www.googleapis.com/drive/v3/files';
	private const ABOUT_URL = 'https://www.googleapis.com/drive/v3/about';
	private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

	private string $access_token = '';
	private string $refresh_token = '';
	private string $client_id = '';
	private string $client_secret = '';

	/**
	 * Set credentials
	 *
	 * @param array $credentials Credentials array
	 *
	 * @return void
	 */
	public function set_credentials( array $credentials ): void {
		$this->access_token = $credentials['access_token'] ?? '';
		$this->refresh_token = $credentials['refresh_token'] ?? '';
		$this->client_id = $credentials['client_id'] ?? '';
		$this->client_secret = $credentials['client_secret'] ?? '';
	}

	/**
	 * Exchange authorization code for tokens
	 *
	 * @param string $code Authorization code
	 * @param string $redirect_uri Redirect URI
	 *
	 * @return array|WP_Error Token data or error
	 */
	public function exchange_code( string $code, string $redirect_uri ) {
		$response = wp_remote_post( self::TOKEN_URL, [
			'body' => [
				'code' => $code,
				'client_id' => $this->client_id,
				'client_secret' => $this->client_secret,
				'redirect_uri' => $redirect_uri,
				'grant_type' => 'authorization_code',
			],
			'timeout' => 30,
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
			return new WP_Error(
				$data['error'],
				$this->translate_google_error( $data['error'], is_string( $data['error_description'] ?? '' ) ? ( $data['error_description'] ?? '' ) : '', 'authorization_code' )
			);
		}

		if ( ! is_array( $data ) || empty( $data['access_token'] ) ) {
			return new WP_Error(
				'invalid_token_response',
				Msg::t( static fn() => __( 'Google returned an unexpected response. Please try again in a moment.', 'backupease' ) )
			);
		}

		return $data;
	}

	/**
	 * Refresh access token
	 *
	 * @return array|WP_Error New token data or error
	 */
	public function refresh_access_token() {
		if ( empty( $this->refresh_token ) ) {
			return new WP_Error(
				'no_refresh_token',
				Msg::t( static fn() => __( 'No refresh token available', 'backupease' ) )
			);
		}

		$response = $this->request_with_retry( self::TOKEN_URL, [
			'method' => 'POST',
			'body' => [
				'refresh_token' => $this->refresh_token,
				'client_id' => $this->client_id,
				'client_secret' => $this->client_secret,
				'grant_type' => 'refresh_token',
			],
			'timeout' => 30,
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( isset( $data['error'] ) ) {
			return new WP_Error(
				$data['error'],
				$this->translate_google_error( $data['error'], $data['error_description'] ?? '', 'refresh_token' )
			);
		}

		if ( ! is_array( $data ) || empty( $data['access_token'] ) ) {
			return new WP_Error(
				'invalid_token_response',
				Msg::t( static fn() => __( 'Google returned an unexpected response while refreshing the access token.', 'backupease' ) )
			);
		}

		$this->access_token = $data['access_token'];

		return $data;
	}

	/**
	 * Tell Google to drop a token, so the site no longer shows under the
	 * account's third-party access.
	 *
	 * Revoking the refresh token also ends every access token made from it.
	 * Google answers 400 invalid_token for a token it no longer knows (already
	 * revoked, expired or from a deleted OAuth client): the connection is gone
	 * either way, so that counts as done.
	 * A token that no longer decrypts (changed site keys) also gets that
	 * answer, and also counts as done: there is nothing more the site can send.
	 *
	 * @param string $token Refresh token, or an access token when there is no refresh token.
	 *
	 * @return true|WP_Error True when Google no longer honours the token.
	 */
	public function revoke_token( string $token ) {
		$response = wp_remote_post( self::REVOKE_URL, [
			'body' => [
				'token' => $token,
			],
			'timeout' => 15,
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return true;
		}

		$data  = json_decode( wp_remote_retrieve_body( $response ), true );
		$error = is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : '';
		if ( 400 === $code && 'invalid_token' === $error ) {
			return true;
		}

		return new WP_Error( 'revoke_failed', sprintf( 'HTTP %d %s', $code, $error ) );
	}

	/**
	 * Translate a raw Google OAuth error code into a human-readable message.
	 *
	 * Google returns terse machine-readable codes (invalid_client,
	 * redirect_uri_mismatch, access_denied, invalid_grant, etc.) which end up
	 * surfaced to site admins during setup. This map converts them into
	 * actionable guidance that tells the admin exactly what to check.
	 *
	 * The original code is preserved as the {@see WP_Error} code so logs and
	 * telemetry can still correlate on it.
	 *
	 * @param string $error_code        Machine-readable code from Google's response body.
	 * @param string $error_description Optional human description from Google (used as fallback).
	 * @param string $grant_type        Which grant produced the error: 'authorization_code' or 'refresh_token'.
	 *
	 * @return string Translated, escaped message safe to display in admin UI.
	 */
	private function translate_google_error( string $error_code, string $error_description = '', string $grant_type = 'authorization_code' ): string {
		if ( 'invalid_grant' === $error_code && 'refresh_token' === $grant_type ) {
			return Msg::t( static fn() => esc_html__( 'Google has disconnected BackupEase from your Drive account. The usual cause is an OAuth app left in "Testing" mode, which Google disconnects every 7 days. In Google Cloud, open the OAuth consent screen, go to Audience and click "Publish app" so the status reads "In production". Then reconnect here. Other causes are revoking BackupEase\'s access in your Google Account, or changing your Google password.', 'backupease' ) );
		}

		$map = [
			'invalid_client'        => static fn() => __( 'Client ID or Client Secret is wrong. Re-copy them from Google Cloud → APIs & Services → Credentials.', 'backupease' ),
			'redirect_uri_mismatch' => static fn() => esc_html__( 'The redirect URI in Google Cloud does not match this site. Copy the URI shown in Step 4 and paste it into your OAuth Client\'s "Authorized redirect URIs" list.', 'backupease' ),
			'access_denied'         => static fn() => esc_html__( 'You cancelled the Google consent screen. Click Connect again and choose Allow.', 'backupease' ),
			'admin_policy_enforced' => static fn() => esc_html__( 'Your Google Workspace administrator has restricted Drive API access. Contact your admin to grant permission.', 'backupease' ),
			'invalid_grant'         => static fn() => esc_html__( 'The authorization code has expired or has already been used. Click Connect again to start over.', 'backupease' ),
			'unauthorized_client'   => static fn() => esc_html__( 'Your OAuth Client is not authorized to use this grant type. Recreate the OAuth Client in Google Cloud as type "Web application".', 'backupease' ),
			'invalid_scope'         => static fn() => esc_html__( 'The requested Drive scope is not enabled. Enable the Drive API in your Google Cloud project.', 'backupease' ),
			'invalid_request'       => static fn() => esc_html__( 'The request to Google was malformed. This usually means the redirect URI in Google Cloud has a typo. Re-copy it from Step 4.', 'backupease' ),
		];

		if ( isset( $map[ $error_code ] ) ) {
			return Msg::t( $map[ $error_code ] );
		}

		return '' !== $error_description ? $error_description : $error_code;
	}

	/**
	 * Get user info and storage quota
	 *
	 * @return array|WP_Error User info or error
	 */
	public function get_about() {
		$response = $this->request_with_retry( self::ABOUT_URL . '?fields=user,storageQuota', [
			'method' => 'GET',
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
			],
			'timeout' => 30,
		] );

		return $this->handle_response( $response );
	}

	/**
	 * Upload file (simple upload for files < 5MB)
	 *
	 * Deliberately does NOT use request_with_retry(). Every other call in this
	 * class is safe to replay, but a multipart files.create is not: Drive has no
	 * overwrite-by-name, so each call creates a brand new file. If a request
	 * committed and then the response was lost, retrying would leave a duplicate
	 * that this plugin never records and retention never deletes - a silent
	 * storage leak. Failing loudly is the better trade here. Routing small files
	 * through the resumable path instead would make retries safe for them too.
	 *
	 * @param string $file_path Local file path
	 * @param string $file_name Remote file name
	 * @param string $folder_id Parent folder ID
	 *
	 * @return array|WP_Error File data or error
	 */
	public function upload_simple( string $file_path, string $file_name, string $folder_id = '' ) {
		if ( ! file_exists( $file_path ) ) {
			return new WP_Error(
				'file_not_found',
				Msg::t( static fn() => __( 'File not found', 'backupease' ) )
			);
		}

		$boundary = wp_generate_password( 32, false );
		$metadata = [
			'name' => $file_name,
		];

		if ( ! empty( $folder_id ) ) {
			$metadata['parents'] = [ $folder_id ];
		}

		$mime_type = mime_content_type( $file_path );
		$file_content = file_get_contents( $file_path );

		$body = "--{$boundary}\r\n";
		$body .= "Content-Type: application/json; charset=UTF-8\r\n\r\n";
		$body .= wp_json_encode( $metadata ) . "\r\n";
		$body .= "--{$boundary}\r\n";
		$body .= "Content-Type: {$mime_type}\r\n\r\n";
		$body .= $file_content . "\r\n";
		$body .= "--{$boundary}--";

		$response = wp_remote_post( self::UPLOAD_URL . '?uploadType=multipart&fields=id,name,size,createdTime', [
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
				'Content-Type' => 'multipart/related; boundary=' . $boundary,
			],
			'body' => $body,
			'timeout' => 300,
		] );

		return $this->handle_response( $response );
	}

	/**
	 * Start resumable upload session
	 *
	 * @param string $file_path Local file path
	 * @param string $file_name Remote file name
	 * @param string $folder_id Parent folder ID
	 *
	 * @return string|WP_Error Upload URL or error
	 */
	public function start_resumable_upload( string $file_path, string $file_name, string $folder_id = '' ) {
		if ( ! file_exists( $file_path ) ) {
			return new WP_Error(
				'file_not_found',
				Msg::t( static fn() => __( 'File not found', 'backupease' ) )
			);
		}

		$metadata = [
			'name' => $file_name,
		];

		if ( ! empty( $folder_id ) ) {
			$metadata['parents'] = [ $folder_id ];
		}

		if ( function_exists( 'mime_content_type' ) ) {
			$mime_type = mime_content_type( $file_path );
			if ( false === $mime_type ) {
				$mime_type = 'application/octet-stream';
			}
		} else {
			$mime_type = 'application/octet-stream';
		}

		$response = $this->request_with_retry( self::UPLOAD_URL . '?uploadType=resumable&fields=id,name,size,createdTime', [
			'method' => 'POST',
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
				'Content-Type' => 'application/json; charset=UTF-8',
				'X-Upload-Content-Type' => $mime_type,
				'X-Upload-Content-Length' => filesize( $file_path ),
			],
			'body' => wp_json_encode( $metadata ),
			'timeout' => 30,
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$upload_url = wp_remote_retrieve_header( $response, 'location' );

		if ( empty( $upload_url ) ) {
			$body = wp_remote_retrieve_body( $response );
			$data = json_decode( $body, true );

			return new WP_Error(
				'upload_start_failed',
				$data['error']['message'] ?? Msg::t( static fn() => __( 'Failed to start upload', 'backupease' ) )
			);
		}

		return $upload_url;
	}

	/**
	 * Upload chunk to resumable session
	 *
	 * @param string $upload_url Upload session URL
	 * @param string $file_path Local file path
	 * @param int $offset Byte offset
	 * @param int $chunk_size Chunk size in bytes
	 *
	 * @return array|WP_Error Upload status or error
	 */
	public function upload_chunk( string $upload_url, string $file_path, int $offset, int $chunk_size ) {
		$file_size = filesize( $file_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file_path, 'rb' );

		if ( false === $handle ) {
			return new WP_Error(
				'file_open_failed',
				Msg::t( static fn() => __( 'Failed to open file', 'backupease' ) )
			);
		}

		fseek( $handle, $offset );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$chunk = fread( $handle, $chunk_size );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$chunk_length = strlen( $chunk );
		$chunk_end    = min( $offset + $chunk_size - 1, $file_size - 1 );

		$response = $this->request_with_retry( $upload_url, [
			'method'  => 'PUT',
			'headers' => [
				'Content-Length' => $chunk_length,
				'Content-Range'  => "bytes {$offset}-{$chunk_end}/{$file_size}",
			],
			'body'    => $chunk,
			'timeout' => 300,
		] );

		unset( $chunk );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( 308 === $status_code ) {
			$range = wp_remote_retrieve_header( $response, 'range' );
			preg_match( '/bytes=0-(\d+)/', $range, $matches );
			$uploaded_bytes = isset( $matches[1] ) ? (int) $matches[1] + 1 : $offset + $chunk_length;

			return [
				'complete' => false,
				'uploaded' => $uploaded_bytes,
				'total' => $file_size,
				'progress' => ( $uploaded_bytes / $file_size ) * 100,
			];
		}

		if ( 200 === $status_code || 201 === $status_code ) {
			$body = wp_remote_retrieve_body( $response );
			$data = json_decode( $body, true );

			return [
				'complete' => true,
				'uploaded' => $file_size,
				'total' => $file_size,
				'progress' => 100,
				'file' => $data,
			];
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		return new WP_Error(
			'chunk_upload_failed',
			$data['error']['message'] ?? Msg::t( static fn() => __( 'Chunk upload failed', 'backupease' ) )
		);
	}

	/**
	 * Download file
	 *
	 * @param string $file_id File ID
	 *
	 * @return string|WP_Error File content or error
	 */
	public function download_file( string $file_id ) {
		$response = $this->request_with_retry( self::FILES_URL . '/' . $file_id . '?alt=media', [
			'method' => 'GET',
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
			],
			'timeout' => 300,
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $status_code ) {
			$body = wp_remote_retrieve_body( $response );
			$data = json_decode( $body, true );

			return new WP_Error(
				'download_failed',
				$data['error']['message'] ?? Msg::t( static fn() => __( 'Download failed', 'backupease' ) )
			);
		}

		return wp_remote_retrieve_body( $response );
	}

	/**
	 * Download one byte range of a file.
	 *
	 * A ranged GET is idempotent, so unlike the upload path this can safely go
	 * through the retry trait.
	 *
	 * @param string $file_id File ID
	 * @param int    $start   First byte to fetch, zero based
	 * @param int    $length  How many bytes to fetch
	 *
	 * @return string|WP_Error The bytes, or error
	 */
	public function download_range( string $file_id, int $start, int $length ) {
		if ( $length < 1 ) {
			return '';
		}

		$end = $start + $length - 1;

		$response = $this->request_with_retry( self::FILES_URL . '/' . $file_id . '?alt=media', [
			'method' => 'GET',
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
				'Range'         => sprintf( 'bytes=%d-%d', $start, $end ),
			],
			'timeout' => 120,
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( 206 !== $status_code && 200 !== $status_code ) {
			$body = wp_remote_retrieve_body( $response );
			$data = json_decode( $body, true );

			return new WP_Error(
				'download_failed',
				$data['error']['message'] ?? Msg::t( static fn() => __( 'Download failed', 'backupease' ) )
			);
		}

		if ( 200 === $status_code && 0 !== $start ) {
			return new WP_Error(
				'range_unsupported',
				Msg::t( static fn() => __( 'Your cloud storage sent the whole file instead of the part that was asked for, so this backup cannot be downloaded in stages.', 'backupease' ) )
			);
		}

		return wp_remote_retrieve_body( $response );
	}

	/**
	 * Delete file
	 *
	 * @param string $file_id File ID
	 *
	 * @return bool|WP_Error True on success, error on failure
	 */
	public function delete_file( string $file_id ) {
		$response = $this->request_with_retry( self::FILES_URL . '/' . $file_id, [
			'method' => 'DELETE',
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
			],
			'timeout' => 30,
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( 204 !== $status_code ) {
			$body    = wp_remote_retrieve_body( $response );
			$data    = json_decode( $body, true );
			$message = $data['error']['message'] ?? Msg::t( static fn() => __( 'Delete failed', 'backupease' ) );

			if ( 404 === $status_code || 410 === $status_code ) {
				return new WP_Error( 'not_found', $message, [ 'status' => $status_code ] );
			}

			return new WP_Error( 'delete_failed', $message, [ 'status' => $status_code ] );
		}

		return true;
	}

	/**
	 * List files
	 *
	 * @param array $args Query arguments
	 *
	 * @return array|WP_Error Files array or error
	 */
	public function list_files( array $args = [] ) {
		$defaults = [
			'q' => "name contains 'backup' and trashed=false",
			'pageSize' => 50,
			'fields' => 'files(id,name,size,createdTime,mimeType)',
			'orderBy' => 'createdTime desc',
		];

		$args = wp_parse_args( $args, $defaults );
		$query = http_build_query( $args );

		$response = $this->request_with_retry( self::FILES_URL . '?' . $query, [
			'method' => 'GET',
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
			],
			'timeout' => 30,
		] );

		return $this->handle_response( $response );
	}

	/**
	 * Create a folder in the Drive root.
	 *
	 * Deliberately does NOT use request_with_retry(), for the same reason as
	 * upload_simple(): Drive allows two folders with the same name, so a replay
	 * after a lost response would leave a duplicate folder.
	 *
	 * @param string $name Folder name.
	 *
	 * @return array|WP_Error Folder data (id, name) or error.
	 */
	public function create_folder( string $name ) {
		$response = wp_remote_post( self::FILES_URL . '?fields=id,name', [
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
				'Content-Type'  => 'application/json; charset=UTF-8',
			],
			'body'    => wp_json_encode( [
				'name'     => $name,
				'mimeType' => 'application/vnd.google-apps.folder',
			] ),
			'timeout' => 30,
		] );

		return $this->handle_response( $response );
	}

	/**
	 * Get file metadata
	 *
	 * @param string $file_id File ID
	 *
	 * @return array|WP_Error File metadata or error
	 */
	public function get_file_metadata( string $file_id ) {
		$response = $this->request_with_retry( self::FILES_URL . '/' . $file_id . '?fields=id,name,size,createdTime,modifiedTime,mimeType,md5Checksum,sha256Checksum', [
			'method' => 'GET',
			'headers' => [
				'Authorization' => 'Bearer ' . $this->access_token,
			],
			'timeout' => 30,
		] );

		return $this->handle_response( $response );
	}

	/**
	 * Handle API response
	 *
	 * @param array|WP_Error $response HTTP response
	 *
	 * @return array|WP_Error Parsed data or error
	 */
	private function handle_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $status_code >= 200 && $status_code < 300 ) {
			return $data;
		}

		return new WP_Error(
			'api_error',
			$data['error']['message'] ?? Msg::t( static fn() => __( 'API request failed', 'backupease' ) ),
			[ 'status' => $status_code ]
		);
	}

	/**
	 * Get authorization URL
	 *
	 * @param string $redirect_uri Redirect URI
	 * @param array $scopes OAuth scopes
	 *
	 * @return string Authorization URL
	 */
	public function get_auth_url( string $redirect_uri, array $scopes = [] ): string {
		if ( empty( $scopes ) ) {
			$scopes = [ 'https://www.googleapis.com/auth/drive.file' ];
		}

		$params = [
			'client_id' => $this->client_id,
			'redirect_uri' => $redirect_uri,
			'response_type' => 'code',
			'scope' => implode( ' ', $scopes ),
			'access_type' => 'offline',
			'prompt' => 'consent',
		];

		return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query( $params );
	}
}