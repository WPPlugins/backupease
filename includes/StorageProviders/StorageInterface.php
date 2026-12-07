<?php
namespace BackupEase\StorageProviders;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * StorageInterface
 * Interface for all remote storage providers
 * Ensures consistent API across different storage backends
 */
interface StorageInterface {
	/**
	 * Authenticate with the storage provider
	 *
	 * @param array $credentials Authentication credentials (API keys, OAuth tokens, etc.)
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function authenticate( array $credentials );

	/**
	 * Test connection to the storage provider
	 *
	 * @return bool|WP_Error True if connection is successful, WP_Error on failure
	 */
	public function test_connection();

	/**
	 * Upload a file to remote storage
	 * Must support chunked/resumable uploads for large files
	 *
	 * @param string $local_file_path    Path to local file
	 * @param string $remote_destination Remote destination path/name
	 * @param array  $options            Optional upload parameters (chunk_size, metadata, etc.)
	 *
	 * @return array|WP_Error Upload result with file ID and metadata, or error
	 */
	public function upload_file( string $local_file_path, string $remote_destination, array $options = [] );

	/**
	 * Upload file chunk (for resumable uploads)
	 *
	 * @param string $session_id  Upload session ID
	 * @param string $chunk_data  Chunk data
	 * @param int    $offset      Byte offset for this chunk
	 * @param int    $total_size  Total file size
	 *
	 * @return array|WP_Error Upload progress or error
	 */
	public function upload_chunk( string $session_id, string $chunk_data, int $offset, int $total_size );

	/**
	 * Start a resumable upload session
	 *
	 * @param string $local_file_path    Local file path
	 * @param string $remote_destination Remote destination
	 * @param array  $metadata           Optional file metadata
	 *
	 * @return string|WP_Error Session ID or error
	 */
	public function start_upload_session( string $local_file_path, string $remote_destination, array $metadata = [] );

	/**
	 * Download a file from remote storage
	 *
	 * @param string $remote_file_id   Remote file ID or path
	 * @param string $local_destination Local destination path
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function download_file( string $remote_file_id, string $local_destination );

	/**
	 * Delete a file from remote storage
	 *
	 * @param string $remote_file_id Remote file ID or path
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function delete_file( string $remote_file_id );

	/**
	 * List all backups in remote storage
	 *
	 * @param int $limit Optional limit on number of results
	 *
	 * @return array|WP_Error Array of backup files with metadata, or error
	 *                        Format: [
	 *                          [
	 *                            'id' => 'file_id',
	 *                            'name' => 'filename.zip',
	 *                            'size' => 12345678,
	 *                            'created_at' => '2024-01-01 12:00:00',
	 *                            'type' => 'database|files|full',
	 *                          ]
	 *                        ]
	 */
	public function list_backups( int $limit = 50 );

	/**
	 * Get file metadata
	 *
	 * @param string $remote_file_id Remote file ID or path
	 *
	 * @return array|WP_Error File metadata or error
	 */
	public function get_file_metadata( string $remote_file_id );

	/**
	 * Get available storage space
	 *
	 * @return array|WP_Error Storage quota information or error
	 *                        Format: [
	 *                          'total' => 1234567890,
	 *                          'used' => 123456789,
	 *                          'free' => 1111111101,
	 *                        ]
	 */
	public function get_storage_quota();

	/**
	 * Check if provider is authenticated and ready
	 *
	 * @return bool True if authenticated and ready
	 */
	public function is_authenticated(): bool;

	/**
	 * Get provider name
	 *
	 * @return string Provider name (e.g., 'Google Drive', 'Dropbox', 'AWS S3')
	 */
	public function get_provider_name(): string;

	/**
	 * Get provider icon/logo URL
	 *
	 * @return string Provider icon URL
	 */
	public function get_provider_icon(): string;
}
