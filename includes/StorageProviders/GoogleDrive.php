<?php
namespace BackupEase\StorageProviders;

use WP_Error;
use BackupEase\Plugin;
use BackupEase\FileHandler;

defined( 'ABSPATH' ) || exit;

/**
 * GoogleDrive Storage Provider
 * Implements StorageInterface for Google Drive using WordPress HTTP API
 * No external dependencies required
 */
class GoogleDrive implements StorageInterface {
	private ?GoogleDriveAPI $api = null;
	private bool $authenticated = false;
	private string $folder_id = '';
	private int $chunk_size = 5242880; // 5MB default

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->api = new GoogleDriveAPI();

		// Set chunk size based on aggressiveness
		$config           = \BackupEase\BackupEngine::get_instance()->get_aggressiveness_config();
		$this->chunk_size = $config['upload_chunk_size'] ?? 5242880;
	}

	/**
	 * Authenticate with Google Drive
	 *
	 * @param array $credentials Authentication credentials
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function authenticate( array $credentials ) {
		// Validate credentials
		if ( empty( $credentials['client_id'] ) || empty( $credentials['client_secret'] ) ) {
			return new WP_Error(
				'missing_credentials',
				__( 'Google Drive client ID and client secret are required', 'backupease' )
			);
		}

		// Set credentials in API
		$this->api->set_credentials( [
			'client_id'     => $credentials['client_id'],
			'client_secret' => $credentials['client_secret'],
			'access_token'  => $credentials['access_token'] ?? '',
			'refresh_token' => $credentials['refresh_token'] ?? '',
		] );

		// Set folder ID if provided
		$this->folder_id = $credentials['folder_id'] ?? '';

		// Google's access tokens last an hour, and every stored one older than that is
		// certain to be rejected. Refreshing on the recorded expiry saves the wasted API
		// call, and the round trip it costs, on every backup that runs more than an hour
		// after the last one. A minute of slack covers a slow upload starting just before
		// the token lapses. The reactive refresh below still stands, for a token revoked
		// before its expiry.
		$stored_expiry = (int) ( Plugin::get_settings()['google_drive_expires'] ?? 0 );

		if ( ! empty( $credentials['access_token'] ) && ! empty( $credentials['refresh_token'] ) && $stored_expiry > 0 && time() >= ( $stored_expiry - MINUTE_IN_SECONDS ) ) {
			$refresh_result = $this->api->refresh_access_token();

			if ( is_wp_error( $refresh_result ) ) {
				return $refresh_result;
			}

			$this->save_access_token( [
				'access_token'  => $refresh_result['access_token'],
				'expires_in'    => $refresh_result['expires_in'],
				'refresh_token' => $credentials['refresh_token'],
			] );

			$credentials['access_token'] = $refresh_result['access_token'];
		}

		// Having no access token is not an authenticated state. Falling through to
		// the success return below left is_authenticated() true with an empty bearer
		// token, so every later call failed against Google with an opaque 401
		// instead of reporting here that the connection was never established.
		if ( empty( $credentials['access_token'] ) ) {
			if ( empty( $credentials['refresh_token'] ) ) {
				return new WP_Error(
					'not_connected',
					__( 'Google Drive is not connected. Authorize access in Settings first.', 'backupease' )
				);
			}

			$refresh_result = $this->api->refresh_access_token();

			if ( is_wp_error( $refresh_result ) ) {
				return $refresh_result;
			}

			$this->save_access_token( [
				'access_token'  => $refresh_result['access_token'],
				'expires_in'    => $refresh_result['expires_in'],
				'refresh_token' => $credentials['refresh_token'],
			] );

			$credentials['access_token'] = $refresh_result['access_token'];
		}

		// If we have an access token, try to verify it
		if ( ! empty( $credentials['access_token'] ) ) {
			$result = $this->api->get_about();

			if ( is_wp_error( $result ) ) {
				// Try refreshing the token
				if ( ! empty( $credentials['refresh_token'] ) ) {
					$refresh_result = $this->api->refresh_access_token();

					if ( is_wp_error( $refresh_result ) ) {
						return $refresh_result;
					}

					// Save new access token
					$this->save_access_token( [
						'access_token'  => $refresh_result['access_token'],
						'expires_in'    => $refresh_result['expires_in'],
						'refresh_token' => $credentials['refresh_token'],
					] );

					// Verify again
					$result = $this->api->get_about();

					if ( is_wp_error( $result ) ) {
						return $result;
					}
				} else {
					return new WP_Error(
						'token_expired',
						__( 'Access token expired and no refresh token available', 'backupease' )
					);
				}
			}
		}

		$this->authenticated = true;

		return true;
	}

	/**
	 * Test connection to Google Drive
	 *
	 * @return bool|WP_Error True if connection successful, WP_Error on failure
	 */
	public function test_connection() {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		$result = $this->api->get_about();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Upload file to Google Drive
	 *
	 * @param string $local_file_path    Local file path
	 * @param string $remote_destination Remote file name
	 * @param array  $options            Upload options
	 *
	 * @return array|WP_Error Upload result or error
	 */
	public function upload_file( string $local_file_path, string $remote_destination, array $options = [] ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		// Validate path
		if ( empty( $local_file_path ) ) {
			\BackupEase\Logger::error( 'GoogleDrive::upload_file called with empty file path' );
			return new WP_Error(
				'empty_path',
				__( 'Empty file path provided to upload_file()', 'backupease' )
			);
		}

		if ( ! file_exists( $local_file_path ) ) {
			\BackupEase\Logger::error( sprintf( 'GoogleDrive: File not found for upload: %s', basename( $local_file_path ) ) );
			return new WP_Error(
				'file_not_found',
				sprintf(
					/* translators: %s: file name */
					__( 'Local file not found: %s', 'backupease' ),
					basename( $local_file_path )
				)
			);
		}

		$file_size = filesize( $local_file_path );
		\BackupEase\Logger::info( sprintf( 'GoogleDrive: Uploading %s (%s)', basename( $local_file_path ), size_format( $file_size ) ) );

		// Every file goes through the resumable path, including small ones. A simple upload
		// posts the whole file in one request, so a connection dropped part way through
		// loses all of it and there is no session to resume from; the resumable path can
		// pick up where it stopped, and for a file below the chunk size it is still a
		// single chunk on the wire. It also gets cancellation support, which the simple
		// upload never had.
		return $this->resumable_upload( $local_file_path, $remote_destination, $options );
	}

	/**
	 * Resumable upload for large files
	 *
	 * @param string $local_file_path    Local file path
	 * @param string $remote_destination Remote file name
	 * @param array  $options            Upload options
	 *
	 * @return array|WP_Error Upload result or error
	 */
	private function resumable_upload( string $local_file_path, string $remote_destination, array $options = [] ) {
		// Start upload session
		$upload_url = $this->api->start_resumable_upload( $local_file_path, $remote_destination, $this->folder_id );

		if ( is_wp_error( $upload_url ) ) {
			return $upload_url;
		}

		$file_size  = filesize( $local_file_path );
		$offset     = 0;
		$iterations = 0;
		$backup_id  = (int) ( $options['backup_id'] ?? 0 );

		// Upload in chunks
		while ( $offset < $file_size ) {
			// Honour a cancel request before spending another chunk on the wire.
			// Drive only materialises the file when the final chunk closes the
			// resumable session, so walking away here leaves nothing behind; the
			// abandoned session expires on Google's side.
			if ( Plugin::is_upload_cancelled( $backup_id, 'googledrive' ) ) {
				\BackupEase\Logger::info( 'GoogleDrive: upload cancelled by user; abandoning resumable session' );

				return new WP_Error(
					'backupease_upload_cancelled',
					__( 'Upload cancelled', 'backupease' )
				);
			}

			$result = $this->api->upload_chunk( $upload_url, $local_file_path, $offset, $this->chunk_size );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( $result['complete'] ) {
				return [
					'id'         => $result['file']['id'],
					'name'       => $result['file']['name'],
					'size'       => $result['file']['size'],
					'created_at' => $result['file']['createdTime'],
				];
			}

			$offset = $result['uploaded'];
			unset( $result );

			// Update progress for state file, using the slot range supplied by the caller.
			$this->update_upload_progress(
				$offset,
				$file_size,
				(float) ( $options['progress_start'] ?? 75.0 ),
				(float) ( $options['progress_end'] ?? 100.0 ),
				(int)   ( $options['backup_id']     ?? 0 )
			);

			// Force garbage collection every 10 chunks to reclaim memory from large uploads.
			$iterations++;
			if ( 0 === $iterations % 10 ) {
				// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- prevent OOM during large file uploads
				gc_collect_cycles();
			}
		}

		return new WP_Error(
			'upload_incomplete',
			__( 'Upload did not complete', 'backupease' )
		);
	}

	/**
	 * Start resumable upload session
	 *
	 * @param string $local_file_path    Local file path
	 * @param string $remote_destination Remote destination
	 * @param array  $metadata           File metadata
	 *
	 * @return string|WP_Error Session ID or error
	 */
	public function start_upload_session( string $local_file_path, string $remote_destination, array $metadata = [] ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		$upload_url = $this->api->start_resumable_upload( $local_file_path, $remote_destination, $this->folder_id );

		if ( is_wp_error( $upload_url ) ) {
			return $upload_url;
		}

		// Store session data
		$session_id = wp_generate_uuid4();
		$this->save_upload_session( $session_id, [
			'upload_url'         => $upload_url,
			'local_file_path'    => $local_file_path,
			'remote_destination' => $remote_destination,
			'file_size'          => filesize( $local_file_path ),
			'uploaded_bytes'     => 0,
		] );

		return $session_id;
	}

	/**
	 * Upload file chunk
	 *
	 * @param string $session_id Upload session ID
	 * @param string $chunk_data Chunk data (not used, reads from file)
	 * @param int    $offset     Byte offset
	 * @param int    $total_size Total file size
	 *
	 * @return array|WP_Error Upload progress or error
	 */
	public function upload_chunk( string $session_id, string $chunk_data, int $offset, int $total_size ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		$session = $this->get_upload_session( $session_id );

		if ( ! $session ) {
			return new WP_Error(
				'invalid_session',
				__( 'Invalid upload session', 'backupease' )
			);
		}

		$result = $this->api->upload_chunk(
			$session['upload_url'],
			$session['local_file_path'],
			$offset,
			$this->chunk_size
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Update session
		$session['uploaded_bytes'] = $result['uploaded'];
		$this->save_upload_session( $session_id, $session );

		if ( $result['complete'] ) {
			// Upload complete
			$this->delete_upload_session( $session_id );

			return [
				'complete'   => true,
				'progress'   => 100,
				'file_id'    => $result['file']['id'],
				'file_name'  => $result['file']['name'],
				'file_size'  => $result['file']['size'],
				'created_at' => $result['file']['createdTime'],
			];
		}

		return [
			'complete' => false,
			'progress' => $result['progress'],
			'uploaded' => $result['uploaded'],
			'total'    => $result['total'],
		];
	}

	/**
	 * Download file from Google Drive
	 *
	 * @param string $remote_file_id   Remote file ID
	 * @param string $local_destination Local destination path
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function download_file( string $remote_file_id, string $local_destination ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		$content = $this->api->download_file( $remote_file_id );

		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$file_handler = FileHandler::get_instance();
		$result       = $file_handler->write_file( $local_destination, $content );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Delete file from Google Drive
	 *
	 * @param string $remote_file_id Remote file ID
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function delete_file( string $remote_file_id ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		return $this->api->delete_file( $remote_file_id );
	}

	/**
	 * List backups in Google Drive
	 *
	 * @param int $limit Result limit
	 *
	 * @return array|WP_Error Array of backups or error
	 */
	public function list_backups( int $limit = 50 ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		$query = "name contains 'backup' and trashed=false";

		if ( $this->folder_id ) {
			$query .= " and '" . $this->escape_query_value( $this->folder_id ) . "' in parents";
		}

		$result = $this->api->list_files( [
			'q'        => $query,
			'pageSize' => $limit,
			'fields'   => 'files(id,name,size,createdTime,mimeType)',
			'orderBy'  => 'createdTime desc',
		] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$backups = [];

		foreach ( $result['files'] as $file ) {
			$type = 'full';
			if ( false !== strpos( $file['name'], 'database' ) ) {
				$type = 'database';
			} elseif ( false !== strpos( $file['name'], 'files' ) ) {
				$type = 'files';
			}

			$backups[] = [
				'id'         => $file['id'],
				'name'       => $file['name'],
				'size'       => $file['size'],
				'created_at' => $file['createdTime'],
				'type'       => $type,
			];
		}

		return $backups;
	}

	/**
	 * Look up a non-trashed file in the configured folder by exact name.
	 *
	 * Used to avoid re-uploading a backup file that already exists on Drive
	 * when the local in-progress state has been lost (cron retry, manual rerun).
	 *
	 * @param string $name Exact remote file name (basename of the local backup file).
	 *
	 * @return string|null File ID if a match is found, null otherwise (also null on API error).
	 */
	public function find_file_by_name( string $name ): ?string {
		if ( ! $this->is_authenticated() || '' === $name ) {
			return null;
		}

		$query = "name = '" . $this->escape_query_value( $name ) . "' and trashed = false";

		if ( $this->folder_id ) {
			$query .= " and '" . $this->escape_query_value( $this->folder_id ) . "' in parents";
		}

		$result = $this->api->list_files( [
			'q'        => $query,
			'pageSize' => 1,
			'fields'   => 'files(id,name)',
			'orderBy'  => 'createdTime desc',
		] );

		if ( is_wp_error( $result ) || empty( $result['files'] ) ) {
			return null;
		}

		return $result['files'][0]['id'] ?? null;
	}

	/**
	 * Get file metadata
	 *
	 * @param string $remote_file_id Remote file ID
	 *
	 * @return array|WP_Error File metadata or error
	 */
	public function get_file_metadata( string $remote_file_id ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		$result = $this->api->get_file_metadata( $remote_file_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return [
			'id'           => $result['id'],
			'name'         => $result['name'],
			'size'         => $result['size'],
			'created_at'   => $result['createdTime'],
			'modified_at'  => $result['modifiedTime'],
			'mime_type'    => $result['mimeType'],
			'md5_checksum' => $result['md5Checksum'] ?? '',
		];
	}

	/**
	 * Get storage quota
	 *
	 * @return array|WP_Error Storage quota information or error
	 */
	public function get_storage_quota() {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				__( 'Not authenticated with Google Drive', 'backupease' )
			);
		}

		$result = $this->api->get_about();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$quota = $result['storageQuota'];

		return [
			'total' => $quota['limit'] ?? 0,
			'used'  => $quota['usage'] ?? 0,
			'free'  => ( $quota['limit'] ?? 0 ) - ( $quota['usage'] ?? 0 ),
		];
	}

	/**
	 * Check if authenticated
	 *
	 * @return bool True if authenticated
	 */
	public function is_authenticated(): bool {
		return $this->authenticated && null !== $this->api;
	}

	/**
	 * Get provider name
	 *
	 * @return string Provider name
	 */
	public function get_provider_name(): string {
		return 'Google Drive';
	}

	/**
	 * Get provider icon
	 *
	 * @return string Provider icon URL
	 */
	public function get_provider_icon(): string {
		return BACKUPEASE_PLUGIN_URL . 'assets/img/google-drive-icon.png';
	}

	/**
	 * Get authorization URL for OAuth
	 *
	 * @param string $redirect_uri Redirect URI
	 *
	 * @return string Authorization URL
	 */
	public function get_auth_url( string $redirect_uri ): string {
		return $this->api->get_auth_url( $redirect_uri );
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
		return $this->api->exchange_code( $code, $redirect_uri );
	}

	/**
	 * Save access token
	 *
	 * @param array $token Access token
	 *
	 * @return void
	 */
	private function save_access_token( array $token ): void {
		$settings                          = Plugin::get_settings();
		$settings['google_drive_token']    = $token['access_token'];
		$settings['google_drive_refresh']  = $token['refresh_token'] ?? '';
		$settings['google_drive_expires']  = time() + ( $token['expires_in'] ?? 3600 );
		unset( $settings['google_drive_auth_error'], $settings['google_drive_auth_error_time'] );
		Plugin::save_settings( $settings );
	}

	/**
	 * Update upload progress in the BackupEngine state file or a per-backup transient.
	 *
	 * When $backup_id > 0 (retry/on-demand upload context) the progress is written
	 * exclusively to the `backupease_upload_progress_{backup_id}_googledrive` transient
	 * so that it never corrupts an existing backup-engine state file, and never
	 * collides with another provider uploading the same backup in parallel.
	 *
	 * When $backup_id === 0 (regular backup context) the existing behaviour is preserved:
	 * write to the BackupEngine state file + the legacy global transient.
	 *
	 * Maps the current file's byte progress (0–100 %) into the caller-supplied
	 * sub-range of the overall progress bar, preventing any backward movement.
	 *
	 * @param int   $uploaded_bytes Bytes sent so far for this file.
	 * @param int   $total_size     Total byte size of this file.
	 * @param float $start_pct      Overall-progress value when this file upload started.
	 * @param float $end_pct        Overall-progress value when this file upload finishes.
	 * @param int   $backup_id      Backup post ID when called from a retry/on-demand upload; 0 for a regular backup.
	 *
	 * @return void
	 */
	private function update_upload_progress( int $uploaded_bytes, int $total_size, float $start_pct = 75.0, float $end_pct = 100.0, int $backup_id = 0 ): void {
		$file_pct = $total_size > 0 ? ( $uploaded_bytes / $total_size ) * 100.0 : 0.0;

		// Map this file's 0-100% into the slot's start_pct–end_pct band.
		$upload_progress = $start_pct + ( $file_pct / 100.0 ) * ( $end_pct - $start_pct );

		if ( $backup_id > 0 ) {
			// Retry / on-demand upload: write only to this provider's own transient.
			// Do NOT touch the BackupEngine state file (no active backup is running),
			// and do NOT share a key with other providers uploading the same backup.
			set_transient( Plugin::upload_progress_key( $backup_id, 'googledrive' ), [
				'status'   => 'uploading',
				'progress' => round( min( 100.0, $upload_progress ), 1 ),
				'phase'    => sprintf(
					/* translators: 1: uploaded bytes, 2: total bytes */
					__( 'Uploading to Google Drive: %1$s / %2$s', 'backupease' ),
					size_format( $uploaded_bytes, 2 ),
					size_format( $total_size, 2 )
				),
				'uploaded' => $uploaded_bytes,
				'total'    => $total_size,
			], 7200 );

			return;
		}

		// Regular backup context: update the BackupEngine state file.
		$engine = \BackupEase\BackupEngine::get_instance();
		$state  = $engine->get_state();

		// Never go backwards and never jump more than 20 points at once.
		$current = (float) ( $state['progress'] ?? 0 );
		if ( $upload_progress < $current ) {
			$upload_progress = $current;
		} elseif ( $upload_progress > $current + 20.0 ) {
			$upload_progress = $current + 20.0;
		}

		$state['progress'] = round( min( 100.0, $upload_progress ), 2 );
		$state['phase']    = sprintf(
			/* translators: 1: uploaded bytes, 2: total bytes */
			__( 'Uploading to Google Drive: %1$s / %2$s', 'backupease' ),
			size_format( $uploaded_bytes, 2 ),
			size_format( $total_size, 2 )
		);

		$engine->save_state( $state );

		// Also store in transient for backward compatibility
		set_transient( 'backupease_upload_progress', [
			'uploaded' => $uploaded_bytes,
			'total'    => $total_size,
			'progress' => $file_pct,
		], 300 );
	}

	/**
	 * Save upload session
	 *
	 * @param string $session_id Session ID
	 * @param array  $data       Session data
	 *
	 * @return void
	 */
	private function save_upload_session( string $session_id, array $data ): void {
		set_transient( 'backupease_upload_session_' . $session_id, $data, DAY_IN_SECONDS );
	}

	/**
	 * Get upload session
	 *
	 * @param string $session_id Session ID
	 *
	 * @return array|false Session data or false
	 */
	private function get_upload_session( string $session_id ) {
		return get_transient( 'backupease_upload_session_' . $session_id );
	}

	/**
	 * Delete upload session
	 *
	 * @param string $session_id Session ID
	 *
	 * @return void
	 */
	private function delete_upload_session( string $session_id ): void {
		delete_transient( 'backupease_upload_session_' . $session_id );
	}

	/**
	 * Escape a value for interpolation into a Google Drive API query string.
	 *
	 * @param string $value Raw value.
	 *
	 * @return string Value safe to place between single quotes in a query.
	 */
	private function escape_query_value( string $value ): string {
		return str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $value );
	}
}
