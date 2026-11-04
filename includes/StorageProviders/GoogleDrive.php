<?php
namespace BackupEase\StorageProviders;

use WP_Error;
use BackupEase\Msg;
use BackupEase\Plugin;
use BackupEase\FileHandler;
use BackupEase\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * GoogleDrive Storage Provider
 * Implements StorageInterface for Google Drive using WordPress HTTP API
 * No external dependencies required
 */
class GoogleDrive implements StorageInterface {
	use ChunkedDownload;

	private ?GoogleDriveAPI $api = null;
	private bool $authenticated = false;
	private string $folder_id = '';
	private int $chunk_size = 5242880; // Download chunk, 5 MB like the other providers.

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->api = new GoogleDriveAPI();
	}

	/**
	 * Bytes per resumable-upload request. Drive requires a multiple of 256 KiB.
	 *
	 * @return int
	 */
	private function upload_chunk_size(): int {
		return UploadChunkSize::bytes( 'googledrive', 262144, 262144 );
	}

	/**
	 * Authenticate with Google Drive
	 *
	 * @param array $credentials Authentication credentials
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function authenticate( array $credentials ) {
		if ( empty( $credentials['client_id'] ) || empty( $credentials['client_secret'] ) ) {
			return new WP_Error(
				'missing_credentials',
				Msg::t( static fn() => __( 'Google Drive client ID and client secret are required', 'backupease' ) )
			);
		}

		$this->api->set_credentials( [
			'client_id'     => $credentials['client_id'],
			'client_secret' => $credentials['client_secret'],
			'access_token'  => $credentials['access_token'] ?? '',
			'refresh_token' => $credentials['refresh_token'] ?? '',
		] );

		$this->folder_id = $credentials['folder_id'] ?? '';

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

		if ( empty( $credentials['access_token'] ) ) {
			if ( empty( $credentials['refresh_token'] ) ) {
				return new WP_Error(
					'not_connected',
					Msg::t( static fn() => __( 'Google Drive is not connected. Authorize access in Settings first.', 'backupease' ) )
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

		if ( ! empty( $credentials['access_token'] ) ) {
			$result = $this->fetch_about();

			if ( is_wp_error( $result ) ) {
				if ( ! empty( $credentials['refresh_token'] ) ) {
					$refresh_result = $this->api->refresh_access_token();

					if ( is_wp_error( $refresh_result ) ) {
						return $refresh_result;
					}

					$this->save_access_token( [
						'access_token'  => $refresh_result['access_token'],
						'expires_in'    => $refresh_result['expires_in'],
						'refresh_token' => $credentials['refresh_token'],
					] );

					$result = $this->fetch_about();

					if ( is_wp_error( $result ) ) {
						return $result;
					}
				} else {
					return new WP_Error(
						'token_expired',
						Msg::t( static fn() => __( 'Access token expired and no refresh token available', 'backupease' ) )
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
	 * A valid access token is not proof the connection actually works: the `about`
	 * call above only requires the token and the scope to be good, while the project
	 * it belongs to can still have the Drive API itself disabled in Google Cloud
	 * Console - the OAuth consent screen and the token exchange both succeed in that
	 * case, and the failure only surfaces on the first real backup. Routing it through
	 * {@see verify_round_trip()} after `about` means the account that cannot actually
	 * read or write a file is caught here, before the caller reports a connection.
	 *
	 * @return bool|WP_Error True if connection successful, WP_Error on failure
	 */
	public function test_connection() {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
			);
		}

		$result = $this->fetch_about();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->verify_round_trip();
	}

	/**
	 * Upload a tiny marker file, download it back and compare the bytes, then
	 * remove the remote copy - the only way to prove this account can actually
	 * read and write in the configured folder, rather than just hold a valid token.
	 *
	 * @return true|WP_Error
	 */
	private function verify_round_trip() {
		$file_handler = FileHandler::get_instance();

		$staging_ready = $file_handler->create_staging_dir();
		if ( is_wp_error( $staging_ready ) ) {
			return $staging_ready;
		}

		$marker     = 'BackupEase connection test ' . wp_generate_password( 16, false );
		$local_path = Paths::get_staging_dir() . '/gdrive-test-' . wp_generate_password( 8, false ) . '.txt';

		$written = $file_handler->write_file( $local_path, $marker );

		if ( is_wp_error( $written ) ) {
			return $written;
		}

		$remote_name = 'backupease-connection-test-' . wp_generate_password( 8, false ) . '.txt';
		$uploaded    = $this->upload_file( $local_path, $remote_name );
		$file_handler->delete_file( $local_path );

		if ( is_wp_error( $uploaded ) ) {
			return $uploaded;
		}

		$remote_id     = $uploaded['id'];
		$download_path = Paths::get_staging_dir() . '/gdrive-test-dl-' . wp_generate_password( 8, false ) . '.txt';
		$downloaded    = $this->download_file( $remote_id, $download_path );

		if ( is_wp_error( $downloaded ) ) {
			$this->delete_file( $remote_id );
			$file_handler->delete_file( $download_path );
			return $downloaded;
		}

		$read_back = $file_handler->read_file( $download_path );
		$file_handler->delete_file( $download_path );
		$this->delete_file( $remote_id );

		if ( is_wp_error( $read_back ) ) {
			return $read_back;
		}

		if ( $read_back !== $marker ) {
			return new WP_Error(
				'round_trip_mismatch',
				Msg::t( static fn() => __( 'Google Drive accepted a test upload but returned different content when it was downloaded back.', 'backupease' ) )
			);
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
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
			);
		}

		if ( empty( $local_file_path ) ) {
			\BackupEase\Logger::error( 'GoogleDrive::upload_file called with empty file path' );
			return new WP_Error(
				'empty_path',
				Msg::t( static fn() => __( 'Empty file path provided to upload_file()', 'backupease' ) )
			);
		}

		if ( ! file_exists( $local_file_path ) ) {
			\BackupEase\Logger::error( sprintf( 'GoogleDrive: File not found for upload: %s', basename( $local_file_path ) ) );
			return new WP_Error(
				'file_not_found',
				Msg::t(
					/* translators: %s: file name */
					static fn() => __( 'Local file not found: %s', 'backupease' ),
					basename( $local_file_path )
				)
			);
		}

		$file_size = filesize( $local_file_path );
		\BackupEase\Logger::info( sprintf( 'GoogleDrive: Uploading %s (%s)', basename( $local_file_path ), size_format( $file_size ) ) );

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
		$upload_url = $this->api->start_resumable_upload( $local_file_path, $remote_destination, $this->folder_id );

		if ( is_wp_error( $upload_url ) ) {
			return $upload_url;
		}

		$file_size  = filesize( $local_file_path );
		$offset     = 0;
		$iterations = 0;
		$backup_id  = (int) ( $options['backup_id'] ?? 0 );
		$chunk_size = $this->upload_chunk_size();

		while ( $offset < $file_size ) {
			if ( Plugin::is_upload_cancelled( $backup_id, 'googledrive' ) ) {
				\BackupEase\Logger::info( 'GoogleDrive: upload cancelled by user; abandoning resumable session' );

				return new WP_Error(
					'backupease_upload_cancelled',
					Msg::t( static fn() => __( 'Upload cancelled', 'backupease' ) )
				);
			}

			if ( $backup_id > 0 ) {
				$chunk_start = $offset;
				Plugin::report_upload_bytes( function ( int $sent ) use ( $chunk_start, $chunk_size, $file_size, $options, $backup_id ): void {
					$this->update_upload_progress(
						$chunk_start + min( $sent, $chunk_size ),
						$file_size,
						(float) ( $options['progress_start'] ?? 75.0 ),
						(float) ( $options['progress_end'] ?? 100.0 ),
						$backup_id
					);
				} );
			}

			$result = $this->api->upload_chunk( $upload_url, $local_file_path, $offset, $chunk_size );

			if ( $backup_id > 0 ) {
				Plugin::report_upload_bytes( null );
			}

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

			$this->update_upload_progress(
				$offset,
				$file_size,
				(float) ( $options['progress_start'] ?? 75.0 ),
				(float) ( $options['progress_end'] ?? 100.0 ),
				(int)   ( $options['backup_id']     ?? 0 )
			);

			$iterations++;
			if ( 0 === $iterations % 10 ) {
				// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- prevent OOM during large file uploads
				gc_collect_cycles();
			}
		}

		return new WP_Error(
			'upload_incomplete',
			Msg::t( static fn() => __( 'Upload did not complete', 'backupease' ) )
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
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
			);
		}

		$upload_url = $this->api->start_resumable_upload( $local_file_path, $remote_destination, $this->folder_id );

		if ( is_wp_error( $upload_url ) ) {
			return $upload_url;
		}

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
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
			);
		}

		$session = $this->get_upload_session( $session_id );

		if ( ! $session ) {
			return new WP_Error(
				'invalid_session',
				Msg::t( static fn() => __( 'Invalid upload session', 'backupease' ) )
			);
		}

		$result = $this->api->upload_chunk(
			$session['upload_url'],
			$session['local_file_path'],
			$offset,
			$this->upload_chunk_size()
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$session['uploaded_bytes'] = $result['uploaded'];
		$this->save_upload_session( $session_id, $session );

		if ( $result['complete'] ) {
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
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
			);
		}

		$total = $this->get_remote_size( $remote_file_id );

		if ( is_wp_error( $total ) ) {
			return $total;
		}

		$offset = 0;

		do {
			$written = $this->download_chunk( $remote_file_id, $local_destination, $offset );

			if ( is_wp_error( $written ) ) {
				return $written;
			}

			if ( 0 === $written ) {
				break;
			}

			$offset += $written;
		} while ( $offset < $total );

		return true;
	}

	/**
	 * Download one chunk of a file and append it to a local file.
	 *
	 * Holds one chunk in memory rather than the whole archive, so a multi-gigabyte
	 * backup can be pulled back down without exhausting the memory limit.
	 *
	 * @param string $remote_file_id    Remote file ID
	 * @param string $local_destination Absolute path to write to
	 * @param int    $offset            Byte to resume from, zero based
	 * @param int    $chunk_size        Bytes to fetch, defaults to 5 MB
	 *
	 * @return int|WP_Error Bytes written, or error
	 */
	public function download_chunk( string $remote_file_id, string $local_destination, int $offset, int $chunk_size = 0 ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
			);
		}

		if ( $chunk_size < 1 ) {
			$chunk_size = $this->chunk_size;
		}

		$chunk = $this->api->download_range( $remote_file_id, $offset, $chunk_size );

		if ( is_wp_error( $chunk ) ) {
			return $chunk;
		}

		return $this->append_chunk( $local_destination, $chunk, $offset );
	}

	/**
	 * Size of a remote file in bytes.
	 *
	 * @param string $remote_file_id Remote file ID
	 *
	 * @return int|WP_Error Size in bytes, or error
	 */
	public function get_remote_size( string $remote_file_id ) {
		$meta = $this->get_file_metadata( $remote_file_id );

		if ( is_wp_error( $meta ) ) {
			return $meta;
		}

		return (int) ( $meta['size'] ?? 0 );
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
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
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
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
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
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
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
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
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
		unset( $settings['google_drive_auth_error'], $settings['google_drive_auth_error_msg'], $settings['google_drive_auth_error_time'] );
		Plugin::save_settings( $settings );
	}

	/**
	 * Call the Drive about endpoint and record which account answered.
	 *
	 * Every verification path already asks Google who it is talking to, and the
	 * reply carries the account email for free. Routing those calls through here
	 * means a site that connected before this was added still learns its own
	 * account on the next health check, backup or test, with no extra request.
	 *
	 * @return array|WP_Error About data or error
	 */
	private function fetch_about() {
		$result = $this->api->get_about();

		if ( ! is_wp_error( $result ) && is_array( $result ) ) {
			$this->remember_account( $result );
		}

		return $result;
	}

	/**
	 * Store the connected account email when it is new or has changed.
	 *
	 * @param array $about About response from the Drive API.
	 *
	 * @return void
	 */
	private function remember_account( array $about ): void {
		$email = sanitize_text_field( (string) ( $about['user']['emailAddress'] ?? '' ) );

		if ( '' === $email ) {
			return;
		}

		$settings = Plugin::get_settings();

		if ( ( $settings['google_drive_account'] ?? '' ) === $email ) {
			return;
		}

		$settings['google_drive_account'] = $email;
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

		$upload_progress = $start_pct + ( $file_pct / 100.0 ) * ( $end_pct - $start_pct );

		if ( $backup_id > 0 ) {
			set_transient( Plugin::upload_progress_key( $backup_id, 'googledrive' ), Msg::attach( [
				'status'   => 'uploading',
				'progress' => round( min( 100.0, $upload_progress ), 1 ),
				'phase'    => Msg::t(
					/* translators: 1: uploaded bytes, 2: total bytes */
					static fn() => __( 'Uploading to Google Drive: %1$s / %2$s', 'backupease' ),
					Msg::bytes( $uploaded_bytes ),
					Msg::bytes( $total_size )
				),
				'uploaded' => $uploaded_bytes,
				'total'    => $total_size,
			] ), 7200 );

			return;
		}

		$engine = \BackupEase\BackupEngine::get_instance();
		$state  = $engine->get_state();

		$current = (float) ( $state['progress'] ?? 0 );
		if ( $upload_progress < $current ) {
			$upload_progress = $current;
		} elseif ( $upload_progress > $current + 20.0 ) {
			$upload_progress = $current + 20.0;
		}

		$state['progress'] = round( min( 100.0, $upload_progress ), 2 );
		$state['phase']    = Msg::t(
			/* translators: 1: uploaded bytes, 2: total bytes */
			static fn() => __( 'Uploading to Google Drive: %1$s / %2$s', 'backupease' ),
			Msg::bytes( $uploaded_bytes ),
			Msg::bytes( $total_size )
		);

		$engine->save_state( $state );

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
