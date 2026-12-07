<?php
namespace BackupEase\Backup;

use WP_Error;
use BackupEase\BackupEngine;

defined( 'ABSPATH' ) || exit;

/**
 * CompressionInterface
 *
 * Contract for archive/compression builders used by BackupEngine.
 * ArchiveBuilder (ZIP) implements this directly. Pro adds ZstdArchiveBuilder (tar.zst)
 * which is swapped in via the `backupease_make_archive_builder` filter.
 */
interface CompressionInterface {
	/**
	 * Begin archive creation.
	 *
	 * @param string $output_file   Absolute path to the output archive file.
	 * @param string $source_dir    Absolute path to the directory to archive.
	 * @param array  $exclusions    Paths to exclude from the archive.
	 * @param bool   $force_chunked Force chunked PHP mode (long-running mode uses false).
	 *
	 * @return bool|WP_Error True on success or when async process launched, WP_Error on failure.
	 */
	public function start_archive( string $output_file, string $source_dir, array $exclusions = [], bool $force_chunked = false );

	/**
	 * Process ALL remaining files in a single long-running call.
	 * Used by the long-running AJAX/WP-CLI execution path.
	 *
	 * @param BackupEngine $engine Backup engine instance for state persistence.
	 * @param array        $state  Current backup state array (passed by reference).
	 *
	 * @return true|WP_Error True on completion, WP_Error on failure or cancellation.
	 */
	public function process_all( BackupEngine $engine, array &$state );

	/**
	 * Process a single chunk of files.
	 * Used by the chunked AJAX execution path (short PHP timeout environments).
	 *
	 * @return array|WP_Error Progress status array or WP_Error on failure.
	 */
	public function process_chunk();

	/**
	 * Whether the archive still needs process_chunk() calls to complete.
	 * Returns false when the archive was completed synchronously inside start_archive().
	 *
	 * @return bool
	 */
	public function needs_chunked_processing(): bool;

	/**
	 * Return the current archive state for serialization (resumable backups).
	 *
	 * @return array State array suitable for passing to restore_state().
	 */
	public function get_state(): array;

	/**
	 * Restore archive state from a previously serialized state array.
	 *
	 * @param array $state State array from get_state().
	 * @return void
	 */
	public function restore_state( array $state ): void;

	/**
	 * Estimate the total archive size before compression.
	 *
	 * @param string $source_dir Source directory.
	 * @param array  $exclusions Paths to exclude.
	 *
	 * @return int|WP_Error Estimated size in bytes, or WP_Error on failure.
	 */
	public function estimate_archive_size( string $source_dir, array $exclusions = [] );

	/**
	 * Get the actual size of the created archive file.
	 *
	 * @return int|WP_Error File size in bytes, or WP_Error if not yet created.
	 */
	public function get_archive_size();

	/**
	 * Verify archive integrity after creation.
	 *
	 * @return bool|WP_Error True if valid, WP_Error if corrupted or missing.
	 */
	public function verify_archive();

	/**
	 * Return the file extension used by this archive format (without leading dot).
	 * Used by BackupEngine to name the archive file before calling start_archive().
	 *
	 * Examples: 'zip', 'tar.zst'
	 *
	 * @return string Archive file extension.
	 */
	public function get_archive_extension(): string;
}
