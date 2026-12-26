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
	 * Whether the last list_folders() call stopped at its page limit with folders left.
	 *
	 * @var bool
	 */
	private bool $more_folders_left = false;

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
	 * Take the folder ID out of what was typed in the Folder ID box.
	 *
	 * A folder's web address (".../folders/<id>?usp=sharing" or "...open?id=<id>") gives
	 * the ID in it. Anything else is returned trimmed, so folder_id_error() can judge it.
	 *
	 * @param string $value Saved Folder ID setting.
	 *
	 * @return string Folder ID, or the trimmed text when it holds no address.
	 */
	public static function clean_folder_id( string $value ): string {
		$value = trim( $value );

		if ( 1 === preg_match( '#(?:/folders/|[?&]id=)([a-zA-Z0-9_-]+)#', $value, $match ) ) {
			return $match[1];
		}

		return $value;
	}

	/**
	 * Say why a Folder ID setting cannot be used, if it cannot.
	 *
	 * Empty means the Drive root and is fine. Before this check an unusable value was
	 * dropped at upload time and the backup went to the root without a word.
	 *
	 * @param string $value Saved Folder ID setting.
	 *
	 * @return WP_Error|null WP_Error naming the value when it is not a folder ID, null otherwise.
	 */
	public static function folder_id_error( string $value ): ?WP_Error {
		$folder_id = self::clean_folder_id( $value );

		if ( '' === $folder_id || 1 === preg_match( '/^[a-zA-Z0-9_-]{20,}$/', $folder_id ) ) {
			return null;
		}

		if ( 1 === preg_match( '/^0A[a-zA-Z0-9_-]{17}$/', $folder_id ) ) {
			return new WP_Error(
				'invalid_folder_id',
				__( 'The Google Drive Folder ID is a shared drive. BackupEase saves to folders in My Drive: choose a folder there, or leave the Folder ID empty to use the Drive root.', 'backupease' )
			);
		}

		return new WP_Error(
			'invalid_folder_id',
			sprintf(
				/* translators: %s: the text saved in the Google Drive Folder ID setting. */
				__( 'The Google Drive Folder ID %s is not a valid folder ID. In Settings → Storage, paste the folder web address or the last part of it, or leave the Folder ID empty to use the Drive root.', 'backupease' ),
				$folder_id
			)
		);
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

		$this->folder_id = self::clean_folder_id( (string) ( $credentials['folder_id'] ?? '' ) );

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
		$uploaded    = $this->upload_file( $local_path, $remote_name, [ 'skip_make_room' => true ] );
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

		if ( empty( $options['skip_make_room'] ) ) {
			$room_bytes = max( (int) $file_size, (int) ( $options['room_bytes'] ?? 0 ) );
			$has_room   = $this->make_room_for_upload( $room_bytes );

			if ( ! $has_room && $room_bytes > (int) $file_size ) {
				$quota = $this->get_storage_quota();
				$free  = is_wp_error( $quota ) ? 0 : max( 0, (int) $quota['free'] );
				$error = new WP_Error(
					'not_enough_space',
					Msg::t(
						/* translators: 1: space needed, 2: free space */
						static fn() => __( 'Not enough free space on Google Drive for this backup: %1$s needed, %2$s free. Nothing was uploaded.', 'backupease' ),
						size_format( $room_bytes ),
						size_format( $free )
					)
				);
				\BackupEase\Logger::error( 'GoogleDrive: ' . $error->get_error_message() );
				return $error;
			}
		}

		return $this->resumable_upload( $local_file_path, $remote_destination, $options );
	}

	/**
	 * Free space on the Drive account before an upload when it would not fit.
	 *
	 * Retention only ran after a backup finished, so a full account refused the
	 * upload ("storage quota exceeded") and the backup was lost. If the free space
	 * is below the file size, delete the oldest surplus backup (per the Google
	 * Drive retention rule, leaving a slot for the incoming one) and check again.
	 * An unlimited account (no limit reported) or an unreadable quota is skipped,
	 * so the upload proceeds as before.
	 *
	 * @param int $needed_bytes Size of the file about to be uploaded.
	 *
	 * @return bool False when the free space is known to be too small and no more can be freed, true otherwise.
	 */
	private function make_room_for_upload( int $needed_bytes ): bool {
		$needed_bytes = (int) ceil( $needed_bytes * 1.01 );
		$previous     = null;

		for ( $i = 0; $i < 20; $i++ ) {
			$quota = $this->get_storage_quota();
			if ( is_wp_error( $quota ) ) {
				if ( $i > 0 ) {
					\BackupEase\Logger::warning( 'GoogleDrive: could not read the free space again while making room, giving up: ' . $quota->get_error_message() );
				}
				return true;
			}
			if ( empty( $quota['total'] ) ) {
				if ( $i > 0 ) {
					\BackupEase\Logger::warning( 'GoogleDrive: Google reported no storage limit while making room, giving up' );
				}
				return true;
			}

			$free = (int) $quota['free'];
			if ( null !== $previous ) {
				\BackupEase\Logger::info(
					sprintf(
						'GoogleDrive: after removing an old backup, free space went from %s to %s (%s needed)',
						size_format( max( 0, $previous ) ),
						size_format( max( 0, $free ) ),
						size_format( $needed_bytes )
					)
				);
			}
			if ( $free >= $needed_bytes ) {
				return true;
			}
			$previous = $free;

			if ( 0 === $i ) {
				\BackupEase\Logger::warning(
					sprintf(
						'GoogleDrive: only %s free, %s needed; removing the oldest backups (per the retention rule first, then old files with no backup record) before uploading',
						size_format( max( 0, $free ) ),
						size_format( $needed_bytes )
					)
				);
			}

			if ( ! \BackupEase\BackupHistory::delete_oldest_for_room( 'googledrive' ) && ! $this->delete_oldest_unrecorded_file( $free, $needed_bytes ) ) {
				\BackupEase\Logger::warning( 'GoogleDrive: not enough free space and no older backup can be removed' );
				$this->log_cleanup_failure_details( $quota );
				return false;
			}

			$this->wait_for_free_space_to_rise( $needed_bytes, $free );
		}

		\BackupEase\Logger::warning( 'GoogleDrive: still not enough free space after removing 20 old files, giving up' );

		return false;
	}

	/**
	 * Wait until Google reports at least the needed free space after a delete.
	 *
	 * Google's free space number lags behind a delete, and a small rise does not mean
	 * the room is there. Re-reads up to 15 times, pausing between reads (seconds set
	 * by the backupease_googledrive_quota_wait filter, 2 by default, so about 30
	 * seconds at most) and stops as soon as the free space is enough, or once it
	 * has risen above its value before the delete and stayed the same over two
	 * reads (the rise is done, so the next delete can go ahead).
	 *
	 * @param int $needed_bytes Free bytes the upload needs.
	 * @param int $before_free  Free bytes reported before the delete.
	 */
	private function wait_for_free_space_to_rise( int $needed_bytes, int $before_free ): void {
		$seconds = max( 0, (int) apply_filters( 'backupease_googledrive_quota_wait', 2 ) );
		$last    = $before_free;

		for ( $attempt = 0; $attempt < 15; $attempt++ ) {
			if ( $seconds > 0 ) {
				sleep( $seconds );
			}
			$quota = $this->get_storage_quota();
			if ( is_wp_error( $quota ) ) {
				continue;
			}
			$free = (int) $quota['free'];
			if ( $free >= $needed_bytes ) {
				return;
			}
			if ( $free > $before_free && $free === $last ) {
				return;
			}
			$last = $free;
		}
	}

	/**
	 * Delete the oldest backup file in the backup folder that no backup record knows.
	 *
	 * Retention only sees files a backup record points at. Files from before the
	 * records existed stay on Drive for ever and fill it. Deliberately narrow:
	 * - only when Drive retention is on, as "keep 2 or more" or with a days rule,
	 * - only inside the chosen backup folder, and only names this site creates
	 *   (database-/files- plus this site's domain slug), so other sites sharing the
	 *   folder are never touched,
	 * - nothing at all when no backup record points at Drive (after a restore, a
	 *   migration or a reinstall the records are gone and those files may be the
	 *   only copies),
	 * - for a days rule, only files older than that many days,
	 * - never a file younger than a day (filter `backupease_unrecorded_file_min_age`, seconds).
	 *
	 * - when the bytes needed are given, nothing unless the free space plus all removable
	 *   files would make enough room.
	 *
	 * @param int $free_bytes   Free bytes on Drive now.
	 * @param int $needed_bytes Bytes the upload needs, 0 to skip the room check.
	 *
	 * @return bool True if a file was deleted.
	 */
	private function delete_oldest_unrecorded_file( int $free_bytes = 0, int $needed_bytes = 0 ): bool {
		$config = \BackupEase\BackupHistory::get_remote_retention_config( 'googledrive' );
		if ( empty( $config['enabled'] ) || empty( $this->folder_id ) ) {
			return false;
		}

		$policy = $config['policy'] ?? 'count';
		if ( in_array( $policy, [ 'count', 'both' ], true ) && intval( $config['count'] ?? 0 ) < 2 ) {
			return false;
		}

		if ( \BackupEase\BackupHistory::get_oldest_recorded_remote_time( 'googledrive' ) <= 0 ) {
			return false;
		}

		/**
		 * Filters the minimum age, in seconds, of a backup file with no record before it may be deleted.
		 *
		 * Meant for testing. A very small value can remove a file uploaded moments ago
		 * whose backup record is not saved yet. A longer days rule still wins.
		 *
		 * @param int $min_age Minimum age in seconds. Default DAY_IN_SECONDS.
		 */
		$min_age = max( 0, (int) apply_filters( 'backupease_unrecorded_file_min_age', DAY_IN_SECONDS ) );
		$cutoff  = time() - $min_age;
		if ( in_array( $policy, [ 'days', 'both' ], true ) ) {
			$cutoff = min( $cutoff, time() - max( 1, intval( $config['days'] ?? 30 ) ) * DAY_IN_SECONDS );
		}

		$files = $this->get_unrecorded_backup_files();

		if ( $needed_bytes > 0 ) {
			$removable = max( 0, $free_bytes );
			foreach ( $files as $file ) {
				$created = strtotime( (string) ( $file['createdTime'] ?? '' ) );
				if ( $created && $created < $cutoff ) {
					$removable += (int) ( $file['size'] ?? 0 );
				}
			}
			if ( $removable < $needed_bytes ) {
				\BackupEase\Logger::warning(
					sprintf(
						'GoogleDrive: old backup files with no backup record would free only %s, %s needed; not deleting them',
						size_format( $removable ),
						size_format( $needed_bytes )
					)
				);
				return false;
			}
		}

		foreach ( $files as $file ) {
			$name = (string) ( $file['name'] ?? '' );
			$id   = (string) ( $file['id'] ?? '' );

			$created = strtotime( (string) ( $file['createdTime'] ?? '' ) );
			if ( ! $created || $created >= $cutoff ) {
				continue;
			}

			$deleted = $this->delete_file( $id );
			if ( true === $deleted || ( is_wp_error( $deleted ) && 'not_found' === $deleted->get_error_code() ) ) {
				\BackupEase\Logger::info( 'GoogleDrive: removed old backup file with no backup record to free space: ' . $name );
				return true;
			}

		}

		return false;
	}

	/**
	 * This site's database and files backups in the backup folder, oldest first.
	 *
	 * @param bool $unrecorded_only Leave out the files a backup record points at.
	 *
	 * @return array[] File arrays (id, name, size, createdTime), empty on error.
	 */
	private function get_backup_folder_files( bool $unrecorded_only ): array {
		$files      = [];
		$page_token = '';
		for ( $page = 0; $page < 10; $page++ ) {
			$args = [
				'q'        => "'" . $this->escape_query_value( $this->folder_id ) . "' in parents and trashed=false and (name contains 'database-' or name contains 'files-')",
				'pageSize' => 100,
				'fields'   => 'nextPageToken,files(id,name,size,createdTime)',
				'orderBy'  => 'createdTime',
			];
			if ( '' !== $page_token ) {
				$args['pageToken'] = $page_token;
			}
			$result = $this->api->list_files( $args );
			if ( is_wp_error( $result ) ) {
				return [];
			}
			$files      = array_merge( $files, $result['files'] ?? [] );
			$page_token = (string) ( $result['nextPageToken'] ?? '' );
			if ( '' === $page_token ) {
				break;
			}
		}

		$recorded = \BackupEase\BackupHistory::get_recorded_remote_file_ids( 'googledrive' );
		$pattern  = '/^(database|files)-' . preg_quote( \BackupEase\Paths::get_domain_slug(), '/' ) . '-\d{4}(-\d{2}){5}(-[a-z0-9]+)?\.(sql|zip|tar\.gz|tgz|tar\.zst)$/i';

		$matching = [];
		foreach ( $files as $file ) {
			$id = (string) ( $file['id'] ?? '' );
			if ( '' === $id || ! preg_match( $pattern, (string) ( $file['name'] ?? '' ) ) ) {
				continue;
			}
			if ( $unrecorded_only && in_array( $id, $recorded, true ) ) {
				continue;
			}
			$file['recorded'] = in_array( $id, $recorded, true );
			$matching[]       = $file;
		}

		return $matching;
	}

	/**
	 * This site's backup files in the backup folder that no backup record knows.
	 *
	 * @return array[] File arrays, oldest first.
	 */
	private function get_unrecorded_backup_files(): array {
		return $this->get_backup_folder_files( true );
	}

	/**
	 * Log the quota and this site's backup files in the folder, after a failed cleanup.
	 *
	 * @param array $quota Quota from get_storage_quota().
	 *
	 * @return void
	 */
	private function log_cleanup_failure_details( array $quota ): void {
		\BackupEase\Logger::warning(
			sprintf(
				'GoogleDrive: quota %s free of %s',
				size_format( max( 0, (int) ( $quota['free'] ?? 0 ) ) ),
				size_format( (int) ( $quota['total'] ?? 0 ) )
			)
		);

		foreach ( $this->get_backup_folder_files( false ) as $file ) {
			\BackupEase\Logger::warning(
				sprintf(
					'GoogleDrive: folder holds %s, %s, created %s, %s',
					(string) ( $file['name'] ?? '' ),
					size_format( (int) ( $file['size'] ?? 0 ) ),
					(string) ( $file['createdTime'] ?? '' ),
					! empty( $file['recorded'] ) ? 'recorded' : 'not recorded'
				)
			);
		}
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
				$size_error = $this->check_uploaded_size( $result['file'] ?? null, $local_file_path );

				if ( null !== $size_error ) {
					return $size_error;
				}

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
	 * Compare the size Drive stored with the local file once an upload is complete.
	 *
	 * On a mismatch the cut-short file is deleted from Drive, so it is never taken for a good backup.
	 *
	 * @param mixed  $file            File resource Drive returned for the finished upload.
	 * @param string $local_file_path Local file path.
	 *
	 * @return WP_Error|null WP_Error when the sizes differ, null when they match or a size is unknown.
	 */
	private function check_uploaded_size( $file, string $local_file_path ): ?WP_Error {
		if ( ! is_array( $file ) || ! isset( $file['size'] ) || ! is_numeric( $file['size'] ) ) {
			return null;
		}

		clearstatcache( true, $local_file_path );
		$local_size = filesize( $local_file_path );

		if ( false === $local_size ) {
			return null;
		}

		$remote_size = (int) $file['size'];

		if ( (int) $local_size === $remote_size ) {
			return null;
		}

		\BackupEase\Logger::error( sprintf( 'GoogleDrive: %s stored with %d bytes, local file has %d; deleting the incomplete copy', basename( $local_file_path ), $remote_size, $local_size ) );

		$deleted = empty( $file['id'] ) ? true : $this->api->delete_file( (string) $file['id'] );

		if ( is_wp_error( $deleted ) && 'not_found' !== $deleted->get_error_code() ) {
			\BackupEase\Logger::error( 'GoogleDrive: could not delete the incomplete copy: ' . $deleted->get_error_message() );

			return new WP_Error(
				'upload_size_mismatch',
				Msg::t(
					/* translators: 1: bytes stored on Google Drive, 2: bytes in the backup file, 3: file name. */
					static fn() => __( 'Google Drive stored %1$s bytes but the backup file has %2$s bytes. The incomplete copy could not be removed: delete %3$s from Google Drive before you retry.', 'backupease' ),
					$remote_size,
					(int) $local_size,
					(string) ( $file['name'] ?? basename( $local_file_path ) )
				)
			);
		}

		return new WP_Error(
			'upload_size_mismatch',
			Msg::t(
				/* translators: 1: bytes stored on Google Drive, 2: bytes in the backup file. */
				static fn() => __( 'Google Drive stored %1$s bytes but the backup file has %2$s bytes. The upload was incomplete, so it was removed from Google Drive.', 'backupease' ),
				$remote_size,
				(int) $local_size
			)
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

			$size_error = $this->check_uploaded_size( $result['file'] ?? null, $session['local_file_path'] );

			if ( null !== $size_error ) {
				return $size_error;
			}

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

		$query = "(name contains 'database-' or name contains 'files-') and trashed=false";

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
			if ( 0 === strpos( $file['name'], 'database-' ) ) {
				$type = 'database';
			} elseif ( 0 === strpos( $file['name'], 'files-' ) ) {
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
	 * @param string   $name          Exact remote file name (basename of the local backup file).
	 * @param int|null $expected_size Local file size in bytes. When given, a copy of a different size is deleted and not reused.
	 *
	 * @return string|null File ID if a match is found, null otherwise (also null on API error or a size mismatch).
	 */
	public function find_file_by_name( string $name, ?int $expected_size = null ): ?string {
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
			'fields'   => 'files(id,name,size)',
			'orderBy'  => 'createdTime desc',
		] );

		if ( is_wp_error( $result ) || empty( $result['files'] ) ) {
			return null;
		}

		$file = $result['files'][0];

		if ( null !== $expected_size && isset( $file['size'] ) && is_numeric( $file['size'] ) && (int) $file['size'] !== $expected_size ) {
			\BackupEase\Logger::error( sprintf( 'GoogleDrive: existing %s has %d bytes, local file has %d; not reusing it', $name, (int) $file['size'], $expected_size ) );

			if ( ! empty( $file['id'] ) ) {
				$this->api->delete_file( (string) $file['id'] );
			}

			return null;
		}

		return $file['id'] ?? null;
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
			'id'              => $result['id'],
			'name'            => $result['name'],
			'size'            => $result['size'],
			'created_at'      => $result['createdTime'],
			'modified_at'     => $result['modifiedTime'],
			'mime_type'       => $result['mimeType'],
			'md5_checksum'    => $result['md5Checksum'] ?? '',
			'sha256_checksum' => $result['sha256Checksum'] ?? '',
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
			if ( Plugin::is_upload_cancelled( $backup_id, 'googledrive' ) ) {
				return;
			}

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
	 * AJAX handler: tell Google to drop the saved token before Disconnect clears it.
	 *
	 * Called by the Disconnect button just before it blanks the tokens through the
	 * normal settings save. It never blocks the disconnect: when Google cannot be
	 * reached it logs a warning and answers revoked = false with a hint, and the
	 * button carries on.
	 *
	 * Google drops the whole grant for this client ID and Google account, so
	 * another site that reuses the same OAuth client and account loses its
	 * Drive connection too.
	 *
	 * @return void
	 */
	public static function ajax_revoke(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save_settings' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! Plugin::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$settings = Plugin::get_settings();
		$token    = (string) ( $settings['google_drive_refresh'] ?? '' );
		if ( '' === $token ) {
			$token = (string) ( $settings['google_drive_token'] ?? '' );
		}

		if ( '' === $token ) {
			wp_send_json_success( [ 'revoked' => true ] );
		}

		$result = ( new GoogleDriveAPI() )->revoke_token( $token );

		if ( is_wp_error( $result ) ) {
			\BackupEase\Logger::warning( 'Google Drive disconnect: could not revoke access at Google (' . $result->get_error_message() . '). The user can remove it in their Google account.' );
			wp_send_json_success(
				[
					'revoked' => false,
					'message' => __( 'Disconnected here, but could not tell Google. You can remove access in your Google account.', 'backupease' ),
				]
			);
		}

		\BackupEase\Logger::info( 'Google Drive access revoked at Google' );
		wp_send_json_success( [ 'revoked' => true ] );
	}

	/**
	 * List the folders this connection can save to, newest first.
	 *
	 * With the drive.file permission Google only returns folders BackupEase
	 * created itself, so a folder made by hand in Drive is never listed.
	 * Reads at most 10 pages (1,000 folders); more_folders_left says if there were more.
	 *
	 * @return array|WP_Error List of [ 'id' => string, 'name' => string ] or error.
	 */
	public function list_folders() {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
			);
		}

		$folders                 = [];
		$page_token              = '';
		$this->more_folders_left = false;

		for ( $page = 0; $page < 10; $page++ ) {
			$args = [
				'q'        => "mimeType = 'application/vnd.google-apps.folder' and trashed = false",
				'pageSize' => 100,
				'fields'   => 'nextPageToken,files(id,name)',
				'orderBy'  => 'createdTime desc',
			];
			if ( '' !== $page_token ) {
				$args['pageToken'] = $page_token;
			}

			$result = $this->api->list_files( $args );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			foreach ( (array) ( $result['files'] ?? [] ) as $file ) {
				if ( empty( $file['id'] ) ) {
					continue;
				}

				$folders[] = [
					'id'   => (string) $file['id'],
					'name' => (string) ( $file['name'] ?? '' ),
				];
			}

			$page_token = (string) ( $result['nextPageToken'] ?? '' );
			if ( '' === $page_token ) {
				break;
			}
		}

		$this->more_folders_left = '' !== $page_token;

		return $folders;
	}

	/**
	 * The saved folder as a picker entry, named from Google when it can see it.
	 *
	 * @param string $folder_id Folder ID.
	 *
	 * @return array [ 'id' => string, 'name' => string ].
	 */
	private function saved_folder_entry( string $folder_id ): array {
		$result = $this->api->get_file_metadata( $folder_id );
		$name   = is_wp_error( $result ) ? '' : trim( (string) ( $result['name'] ?? '' ) );

		if ( '' === $name ) {
			$name = sprintf(
				/* translators: %s: Google Drive folder ID. */
				__( 'Saved folder (%s)', 'backupease' ),
				$folder_id
			);
		}

		return [
			'id'   => $folder_id,
			'name' => $name,
		];
	}

	/**
	 * Create a folder in the Drive root.
	 *
	 * @param string $name Folder name.
	 *
	 * @return array|WP_Error [ 'id' => string, 'name' => string ] or error.
	 */
	public function create_folder( string $name ) {
		if ( ! $this->is_authenticated() ) {
			return new WP_Error(
				'not_authenticated',
				Msg::t( static fn() => __( 'Not authenticated with Google Drive', 'backupease' ) )
			);
		}

		$result = $this->api->create_folder( $name );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( empty( $result['id'] ) ) {
			return new WP_Error( 'api_error', __( 'Google Drive did not return the new folder.', 'backupease' ) );
		}

		return [
			'id'   => (string) $result['id'],
			'name' => (string) ( $result['name'] ?? $name ),
		];
	}

	/**
	 * Check the folder-picker AJAX request and connect to Drive with the saved tokens.
	 *
	 * Sends a JSON error and stops on a bad nonce, a user without rights or a
	 * connection that does not work.
	 *
	 * @return GoogleDrive Connected provider.
	 */
	private static function connected_for_ajax(): GoogleDrive {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save_settings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! Plugin::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => __( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$settings = Plugin::get_settings();
		$drive    = new self();
		$auth     = $drive->authenticate( [
			'client_id'     => $settings['google_drive_client_id'] ?? '',
			'client_secret' => $settings['google_drive_client_secret'] ?? '',
			'access_token'  => $settings['google_drive_token'] ?? '',
			'refresh_token' => $settings['google_drive_refresh'] ?? '',
		] );

		if ( is_wp_error( $auth ) ) {
			wp_send_json_error( [ 'message' => self::plain_message( $auth ) ] );
		}

		return $drive;
	}

	/**
	 * Turn a Drive error into plain text for the folder picker.
	 *
	 * Drive API messages are HTML-escaped for screens that print them as HTML.
	 * The picker inserts them with .text(), so quotes must be decoded here.
	 *
	 * @param \WP_Error $error Error from the Drive API.
	 *
	 * @return string Plain-text message.
	 */
	private static function plain_message( \WP_Error $error ): string {
		return wp_specialchars_decode( $error->get_error_message(), ENT_QUOTES );
	}

	/**
	 * AJAX handler: list the Drive folders BackupEase can save to.
	 *
	 * Replies are plain text: the browser shows them with .text().
	 *
	 * @return void
	 */
	public static function ajax_list_folders(): void {
		$drive   = self::connected_for_ajax();
		$folders = $drive->list_folders();

		if ( is_wp_error( $folders ) ) {
			wp_send_json_error( [ 'message' => self::plain_message( $folders ) ] );
		}

		$current = isset( $_POST['current'] ) ? self::clean_folder_id( sanitize_text_field( wp_unslash( $_POST['current'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in connected_for_ajax().

		if ( '' !== $current && null === self::folder_id_error( $current ) && ! in_array( $current, array_column( $folders, 'id' ), true ) ) {
			array_unshift( $folders, $drive->saved_folder_entry( $current ) );
		}

		$data = [ 'folders' => $folders ];
		if ( $drive->more_folders_left ) {
			$data['more'] = true;
		}

		wp_send_json_success( $data );
	}

	/**
	 * AJAX handler: create a Drive folder from the name typed in the picker.
	 *
	 * @return void
	 */
	public static function ajax_create_folder(): void {
		$drive = self::connected_for_ajax();
		$name = isset( $_POST['name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in connected_for_ajax().

		if ( '' === $name ) {
			wp_send_json_error( [ 'message' => __( 'Enter a folder name.', 'backupease' ) ] );
		}

		if ( mb_strlen( $name ) > 255 ) {
			wp_send_json_error( [ 'message' => __( 'The folder name is too long. Use 255 characters or fewer.', 'backupease' ) ] );
		}

		$folder = $drive->create_folder( $name );

		if ( is_wp_error( $folder ) ) {
			wp_send_json_error( [ 'message' => self::plain_message( $folder ) ] );
		}

		\BackupEase\Logger::info( 'Google Drive folder created from the folder picker: ' . $folder['id'] );
		wp_send_json_success( [ 'folder' => $folder ] );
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
