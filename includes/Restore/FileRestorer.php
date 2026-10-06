<?php
namespace BackupEase\Restore;

use BackupEase\Logger;
use BackupEase\Paths;
use WP_Error;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * FileRestorer Class
 *
 * Puts the files from a backup archive back on disk, a time-budgeted batch at a time.
 *
 * Files are written straight into the site rather than unpacked to a staging copy
 * first, because a staging copy would need as much free disk space again as the site
 * itself, which shared hosting rarely has. What makes that safe is that every file
 * about to be replaced is moved into a rollback folder first, and every file that did
 * not exist before is written down, so the whole phase can be undone.
 *
 * Each individual file still goes through a temporary file beside its target and is
 * renamed into place, so the target is only ever the old file or the new one, never a
 * half-written one. That costs one extra directory entry at a time, not a second copy
 * of the site.
 *
 * The order entries are restored in is deliberate: everything except plugins and
 * themes goes first, and the code directories go last. While files are being restored
 * the site is running old code against the current database, and that mismatch is
 * where a fatal error would come from. Doing the code last keeps that window down to
 * the tail of the phase instead of the whole of it.
 */
final class FileRestorer {

	/**
	 * Paths never taken from a backup, relative to the site root.
	 *
	 * Server and WordPress configuration belongs to the site as it is now, not to the
	 * site the backup came from. Restoring wp-config.php would point the site at the
	 * old database credentials and lock the user out.
	 *
	 * The last three are the drop-ins. WordPress loads them unconditionally, before
	 * plugins, and each is configured by constants that live in wp-config.php - which
	 * this list never restores - so a drop-in put back without its constants fails on
	 * the next request and takes the restore's own admin-ajax.php polling with it.
	 * Pro's migration importer keeps a separate list covering the same ground; the
	 * two have drifted apart before, so changing either means checking the other.
	 */
	private const ALWAYS_SKIP = [
		'wp-config.php',
		'wp-config-sample.php',
		'.htaccess',
		'.user.ini',
		'php.ini',
		'.maintenance',
		'wordfence-waf.php',
		'wp-content/debug.log',
		'wp-content/advanced-cache.php',
		'wp-content/object-cache.php',
		'wp-content/db.php',
	];

	/**
	 * Suffix of the temporary file each restored file is written to before the swap.
	 */
	private const TEMP_SUFFIX = '.backupease-tmp';

	/**
	 * Write the list of entries to restore, in the order to restore them.
	 *
	 * @param string $zip_file      Absolute path to the backup archive.
	 * @param string $manifest_file Absolute path to write the list to.
	 *
	 * @return int|WP_Error Number of entries to restore.
	 */
	public static function build_manifest( string $zip_file, string $manifest_file ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip_support', __( 'This server cannot open zip files, so file restore is not available here.', 'backupease' ) );
		}

		if ( ! file_exists( $zip_file ) ) {
			return new WP_Error( 'zip_missing', __( 'The files archive for this backup could not be found.', 'backupease' ) );
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $zip_file ) ) {
			return new WP_Error( 'zip_unreadable', __( 'The files archive for this backup could not be opened. It may be incomplete.', 'backupease' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $manifest_file, 'wb' );

		if ( false === $handle ) {
			$zip->close();

			return new WP_Error( 'manifest_failed', __( 'The restore could not prepare its working files. Please check folder permissions.', 'backupease' ) );
		}

		$skip_prefixes = self::get_skip_prefixes();
		$total         = 0;

		foreach ( [ false, true ] as $code_pass ) {
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$name = $zip->getNameIndex( $i );

				if ( false === $name || '' === $name ) {
					continue;
				}

				if ( self::is_code_path( $name ) !== $code_pass ) {
					continue;
				}

				if ( self::should_skip( $name, $skip_prefixes ) ) {
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, $name . "\n" );
				++$total;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		$zip->close();

		if ( 0 === $total ) {
			return new WP_Error( 'zip_empty', __( 'This backup archive contains no files that can be restored.', 'backupease' ) );
		}

		return $total;
	}

	/**
	 * Restore one time-budgeted batch of entries.
	 *
	 * @param string $zip_file      Absolute path to the backup archive.
	 * @param string $manifest_file Absolute path to the entry list.
	 * @param int    $offset        Byte offset in the entry list to resume from.
	 * @param string $rollback_dir  Folder to move replaced files into.
	 * @param string $created_list  File recording entries that did not exist before.
	 * @param int    $deadline      Unix timestamp to stop work at.
	 *
	 * @return array|WP_Error {
	 *     @type int      $offset   Byte offset reached.
	 *     @type bool     $done     Whether the end of the list was reached.
	 *     @type int      $files    Files restored in this batch.
	 *     @type string[] $warnings Entries that could not be written.
	 * }
	 */
	public static function restore_batch( string $zip_file, string $manifest_file, int $offset, string $rollback_dir, string $created_list, int $deadline ) {
		$zip = new ZipArchive();

		if ( true !== $zip->open( $zip_file ) ) {
			return new WP_Error( 'zip_unreadable', __( 'The files archive for this backup could not be opened. It may be incomplete.', 'backupease' ) );
		}

		$handle = is_readable( $manifest_file ) ? fopen( $manifest_file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			$zip->close();

			return new WP_Error( 'manifest_missing', __( 'The restore lost track of which files it was restoring. Please start it again.', 'backupease' ) );
		}

		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		$site_root = Paths::get_site_root();
		$restored  = 0;
		$warnings  = [];
		$position  = $offset;
		$done      = true;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$position += strlen( $line );
			$name      = trim( $line );

			if ( '' === $name ) {
				continue;
			}

			$result = self::restore_entry( $zip, $name, $site_root, $rollback_dir, $created_list );

			if ( is_wp_error( $result ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				$zip->close();

				return $result;
			}

			if ( 'restored' === $result ) {
				++$restored;
			} elseif ( 'skipped' === $result ) {
				$warnings[] = $name;
			}

			if ( time() >= $deadline ) {
				$done = false;
				break;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		$zip->close();

		return [
			'offset'   => $position,
			'done'     => $done,
			'files'    => $restored,
			'warnings' => $warnings,
		];
	}

	/**
	 * Restore a single entry, moving whatever it replaces out of the way first.
	 *
	 * The entry is written to a temporary file beside its target and renamed on top of
	 * it, rather than opened over the live file. A handle opened 'wb' truncates the
	 * target to zero bytes for as long as the copy takes, and the archive carries
	 * WordPress core as well as the site's own files: a request that boots in that
	 * window requires an empty wp-includes class file, gets no class and no error from
	 * require_once, and dies further down on a class that does not exist. RestoreGuard
	 * cannot cover that, because core is required by wp-settings.php long before
	 * active_plugins is read. A rename is atomic, so the target is either the old file
	 * or the new one.
	 *
	 * @param ZipArchive $zip          Open archive.
	 * @param string     $name         Entry name, relative to the site root.
	 * @param string     $site_root    Absolute site root, with trailing slash.
	 * @param string     $rollback_dir Folder to move replaced files into.
	 * @param string     $created_list File recording entries that did not exist before.
	 *
	 * @return string|WP_Error 'restored', 'skipped' or 'directory'.
	 */
	private static function restore_entry( ZipArchive $zip, string $name, string $site_root, string $rollback_dir, string $created_list ) {
		$target = wp_normalize_path( $site_root . $name );

		if ( 0 !== strpos( $target, wp_normalize_path( $site_root ) ) || false !== strpos( $name, '..' ) ) {
			return 'skipped';
		}

		if ( '/' === substr( $name, -1 ) ) {
			wp_mkdir_p( untrailingslashit( $target ) );

			return 'directory';
		}

		$parent = dirname( $target );

		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			return 'skipped';
		}

		$stream = $zip->getStream( $name );

		if ( false === $stream ) {
			return 'skipped';
		}

		$temp = $target . self::TEMP_SUFFIX;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( $temp, 'wb' );

		if ( false === $out ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream );

			return 'skipped';
		}

		$copied = stream_copy_to_stream( $stream, $out );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $stream );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );

		if ( false === $copied ) {
			wp_delete_file( $temp );

			return self::write_failed( $name );
		}

		if ( file_exists( $target ) ) {
			$moved = self::move_aside( $target, trailingslashit( $rollback_dir ) . $name );

			if ( ! $moved ) {
				wp_delete_file( $temp );

				return 'skipped';
			}
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $created_list, $name . "\n", FILE_APPEND );
		}

		if ( ! self::swap_into_place( $temp, $target ) ) {
			return self::write_failed( $name );
		}

		return 'restored';
	}

	/**
	 * The error a file that could not be written ends the whole restore with.
	 *
	 * @param string $name Entry name, relative to the site root.
	 *
	 * @return WP_Error
	 */
	private static function write_failed( string $name ): WP_Error {
		return new WP_Error(
			'write_failed',
			sprintf(
				/* translators: %s: file path */
				__( 'The file %s could not be written. The server may be out of disk space.', 'backupease' ),
				$name
			)
		);
	}

	/**
	 * Put a finished temporary file where it belongs.
	 *
	 * The copy fallback is for the filesystem that will not rename, and gives up the
	 * atomic swap to get the file into place at all.
	 *
	 * @param string $temp   Absolute path of the finished temporary file.
	 * @param string $target Absolute path it belongs at.
	 *
	 * @return bool True when the target holds the new contents.
	 */
	private static function swap_into_place( string $temp, string $target ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( rename( $temp, $target ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		$copied = copy( $temp, $target );
		wp_delete_file( $temp );

		return $copied;
	}

	/**
	 * Move a file that is about to be replaced into the rollback folder.
	 *
	 * @param string $source      Absolute path of the file being replaced.
	 * @param string $destination Absolute path inside the rollback folder.
	 *
	 * @return bool True when the file was preserved.
	 */
	private static function move_aside( string $source, string $destination ): bool {
		$parent = dirname( $destination );

		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( rename( $source, $destination ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		if ( copy( $source, $destination ) ) {
			wp_delete_file( $source );

			return true;
		}

		return false;
	}

	/**
	 * Put every replaced file back and remove every file the restore added.
	 *
	 * This runs the whole rollback in one go, so it is only for the places that have
	 * no way to come back for a second round. Anything driven a step at a time uses
	 * the batch methods below instead.
	 *
	 * @param string $rollback_dir Folder holding the replaced files.
	 * @param string $created_list File recording entries that did not exist before.
	 *
	 * @return int Number of files put back.
	 */
	public static function roll_back( string $rollback_dir, string $created_list ): int {
		$manifest_file = $rollback_dir . '-list.txt';

		self::remove_created_batch( $created_list, 0, PHP_INT_MAX );
		self::build_rollback_manifest( $rollback_dir, $manifest_file );

		$result   = self::roll_back_batch( $rollback_dir, $manifest_file, 0, PHP_INT_MAX );
		$restored = (int) $result['restored'];

		self::finish_roll_back( $rollback_dir, $created_list, $manifest_file );
		Logger::info( sprintf( 'Restore: rolled back %d file(s).', $restored ) );

		return $restored;
	}

	/**
	 * Delete one time-budgeted batch of the files the restore added.
	 *
	 * @param string $created_list File recording entries that did not exist before.
	 * @param int    $offset       Byte offset in the list to resume from.
	 * @param int    $deadline     Unix timestamp to stop work at.
	 *
	 * @return array {
	 *     @type int  $offset  Byte offset reached.
	 *     @type bool $done    Whether the end of the list was reached.
	 *     @type int  $removed Files deleted in this batch.
	 * }
	 */
	public static function remove_created_batch( string $created_list, int $offset, int $deadline ): array {
		$result = [
			'offset'  => $offset,
			'done'    => true,
			'removed' => 0,
		];

		if ( ! file_exists( $created_list ) ) {
			return $result;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $created_list, 'rb' );

		if ( false === $handle ) {
			return $result;
		}

		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		$site_root = Paths::get_site_root();
		$position  = $offset;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$position += strlen( $line );
			$name      = trim( $line );

			if ( '' !== $name && false === strpos( $name, '..' ) ) {
				$path = wp_normalize_path( $site_root . $name );

				if ( is_file( $path ) ) {
					wp_delete_file( $path );
					++$result['removed'];
				}
			}

			if ( time() >= $deadline ) {
				$result['done'] = false;
				break;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$result['offset'] = $position;

		return $result;
	}

	/**
	 * Write the list of entries to put back, in the order to put them back.
	 *
	 * Each line is the entry's path relative to the rollback folder, prefixed with d
	 * for a directory and f for a file, so a batch does not have to stat the source
	 * again to know which it is dealing with.
	 *
	 * @param string $rollback_dir  Folder holding the replaced files.
	 * @param string $manifest_file Absolute path to write the list to.
	 *
	 * @return int Number of entries to put back.
	 */
	public static function build_rollback_manifest( string $rollback_dir, string $manifest_file ): int {
		if ( ! is_dir( $rollback_dir ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $manifest_file, 'wb' );

		if ( false === $handle ) {
			return 0;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $rollback_dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		$base_length = strlen( trailingslashit( wp_normalize_path( $rollback_dir ) ) );
		$total       = 0;

		foreach ( $iterator as $item ) {
			$relative = substr( wp_normalize_path( $item->getPathname() ), $base_length );

			if ( '' === $relative ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $handle, ( $item->isDir() ? 'd' : 'f' ) . $relative . "\n" );
			++$total;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		return $total;
	}

	/**
	 * Put one time-budgeted batch of replaced files back.
	 *
	 * @param string $rollback_dir  Folder holding the replaced files.
	 * @param string $manifest_file Absolute path to the entry list.
	 * @param int    $offset        Byte offset in the entry list to resume from.
	 * @param int    $deadline      Unix timestamp to stop work at.
	 *
	 * @return array {
	 *     @type int  $offset   Byte offset reached.
	 *     @type bool $done     Whether the end of the list was reached.
	 *     @type int  $restored Files put back in this batch.
	 * }
	 */
	public static function roll_back_batch( string $rollback_dir, string $manifest_file, int $offset, int $deadline ): array {
		$result = [
			'offset'   => $offset,
			'done'     => true,
			'restored' => 0,
		];

		$handle = is_readable( $manifest_file ) ? fopen( $manifest_file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return $result;
		}

		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		$site_root     = Paths::get_site_root();
		$rollback_root = trailingslashit( wp_normalize_path( $rollback_dir ) );
		$position      = $offset;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$position += strlen( $line );
			$entry     = rtrim( $line, "\r\n" );
			$relative  = substr( $entry, 1 );

			if ( '' !== $relative && false === strpos( $relative, '..' ) ) {
				$target = wp_normalize_path( $site_root . $relative );

				if ( 'd' === substr( $entry, 0, 1 ) ) {
					wp_mkdir_p( $target );
				} else {
					$parent = dirname( $target );

					if ( ! is_dir( $parent ) ) {
						wp_mkdir_p( $parent );
					}

					if ( self::put_back_file( $rollback_root . $relative, $target ) ) {
						++$result['restored'];
					}
				}
			}

			if ( time() >= $deadline ) {
				$result['done'] = false;
				break;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$result['offset'] = $position;

		return $result;
	}

	/**
	 * Put one replaced file back, through a temporary file beside it.
	 *
	 * copy() truncates its destination before it writes, which leaves the same
	 * zero-byte window restore_entry() avoids, and an undo walks the same wp-includes
	 * files a restore does.
	 *
	 * @param string $source Absolute path inside the rollback folder.
	 * @param string $target Absolute path in the site.
	 *
	 * @return bool True when the file was put back.
	 */
	private static function put_back_file( string $source, string $target ): bool {
		$temp = $target . self::TEMP_SUFFIX;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		if ( ! copy( $source, $temp ) ) {
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}

			return false;
		}

		return self::swap_into_place( $temp, $target );
	}

	/**
	 * Clear away everything a finished rollback no longer needs.
	 *
	 * @param string $rollback_dir  Folder holding the replaced files.
	 * @param string $created_list  File recording entries that did not exist before.
	 * @param string $manifest_file Absolute path to the entry list.
	 *
	 * @return void
	 */
	public static function finish_roll_back( string $rollback_dir, string $created_list, string $manifest_file ): void {
		if ( file_exists( $created_list ) ) {
			wp_delete_file( $created_list );
		}

		if ( file_exists( $manifest_file ) ) {
			wp_delete_file( $manifest_file );
		}

		self::delete_directory( $rollback_dir );
	}

	/**
	 * Remove a directory and everything inside it.
	 *
	 * @param string $directory Absolute path.
	 *
	 * @return void
	 */
	public static function delete_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $item->getPathname() );
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $directory );
	}

	/**
	 * Whether an entry belongs to a plugin or theme directory.
	 *
	 * @param string $name Entry name, relative to the site root.
	 *
	 * @return bool True for plugin and theme files.
	 */
	private static function is_code_path( string $name ): bool {
		return false !== strpos( $name, 'wp-content/plugins/' ) || false !== strpos( $name, 'wp-content/themes/' );
	}

	/**
	 * Path prefixes that must never be written to during a restore.
	 *
	 * BackupEase's own plugin folder and working directory are excluded because the
	 * restore is running from them: replacing them mid-run would swap the code out
	 * from under the process doing the restoring. The restore guard is excluded for the
	 * same reason: it is what keeps the restore's own requests working while this phase
	 * runs, so an archive that happens to carry a copy of it must not overwrite the live
	 * one with a stale expiry.
	 *
	 * @return string[] Site-root-relative prefixes.
	 */
	private static function get_skip_prefixes(): array {
		$base = Paths::get_base_dir();
		$skip = [
			'wp-content/plugins/backupease/',
			'wp-content/plugins/backupease-pro/',
			'wp-content/uploads/backupease-',
		];

		$guard = RestoreGuard::get_relative_path();

		if ( '' !== $guard ) {
			$skip[] = $guard;
		}

		if ( ! empty( $base['basedir'] ) ) {
			$working = Paths::relative_to_site_root( $base['basedir'] );

			if ( '' !== $working ) {
				$skip[] = trailingslashit( $working );
			}
		}

		/**
		 * Filters the paths a restore will not write to.
		 *
		 * @param string[] $skip Site-root-relative path prefixes.
		 */
		return apply_filters( 'backupease_restore_skip_paths', $skip );
	}

	/**
	 * Whether an entry should be left out of the restore.
	 *
	 * @param string   $name          Entry name, relative to the site root.
	 * @param string[] $skip_prefixes Path prefixes to leave out.
	 *
	 * @return bool True when the entry must not be restored.
	 */
	private static function should_skip( string $name, array $skip_prefixes ): bool {
		if ( in_array( $name, self::ALWAYS_SKIP, true ) ) {
			return true;
		}

		if ( false !== strpos( $name, '..' ) ) {
			return true;
		}

		foreach ( $skip_prefixes as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}

		return false;
	}
}
