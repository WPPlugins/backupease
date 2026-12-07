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
	 * Site root used in place of the one WordPress reports, or null.
	 *
	 * @var string|null
	 */
	private static ?string $site_root = null;

	/**
	 * Path prefixes used in place of get_skip_prefixes(), when a site root is set.
	 *
	 * @var string[]
	 */
	private static array $skip_prefixes = [];

	/**
	 * Restore into a site root given here rather than the one WordPress reports.
	 *
	 * Only the emergency restore page uses this. Without WordPress there is no
	 * get_home_path(), no uploads folder lookup and no filter to build the skip list
	 * from, so the page works both out from wp-config.php and hands them in.
	 * ALWAYS_SKIP still applies on top of the prefixes given.
	 *
	 * @param string|null $site_root     Absolute site root, or null to go back to WordPress's.
	 * @param string[]    $skip_prefixes Site-root-relative prefixes never to write to.
	 *
	 * @return void
	 */
	public static function use_site( ?string $site_root, array $skip_prefixes = [] ): void {
		self::$site_root     = null === $site_root ? null : rtrim( wp_normalize_path( $site_root ), '/' ) . '/';
		self::$skip_prefixes = null === $site_root ? [] : array_values( $skip_prefixes );
	}

	/**
	 * Absolute site root, with trailing slash.
	 *
	 * @return string
	 */
	private static function get_site_root(): string {
		return self::$site_root ?? Paths::get_site_root();
	}

	/**
	 * Write the list of entries to restore, in the order to restore them.
	 *
	 * @param string $zip_file      Absolute path to the backup archive.
	 * @param string $manifest_file Absolute path to write the list to.
	 *
	 * @return int|WP_Error Number of entries to restore.
	 */
	public static function build_manifest( string $zip_file, string $manifest_file ) {
		if ( TarReader::is_plain_tar( $zip_file ) ) {
			return self::build_tar_manifest( $zip_file, $manifest_file );
		}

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

				if ( self::is_symlink_entry( $zip, $i ) ) {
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
	 * Write the restore list for a plain tar archive.
	 *
	 * Same order and same exclusions as the zip list. Each line carries the offset and
	 * size of the entry's data as well as its name, so the restore reads it directly.
	 *
	 * @param string $tar_file      Absolute path to the plain tar.
	 * @param string $manifest_file Absolute path to write the list to.
	 *
	 * @return int|WP_Error Number of entries to restore.
	 */
	private static function build_tar_manifest( string $tar_file, string $manifest_file ) {
		if ( ! file_exists( $tar_file ) ) {
			return new WP_Error( 'zip_missing', __( 'The files archive for this backup could not be found.', 'backupease' ) );
		}

		$tar    = new TarReader();
		$opened = $tar->open( $tar_file );

		if ( true !== $opened ) {
			return $opened;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $manifest_file, 'wb' );

		if ( false === $handle ) {
			$tar->close();

			return new WP_Error( 'manifest_failed', __( 'The restore could not prepare its working files. Please check folder permissions.', 'backupease' ) );
		}

		$skip_prefixes = self::get_skip_prefixes();
		$total         = 0;

		foreach ( [ false, true ] as $code_pass ) {
			$tar->rewind();

			while ( null !== ( $entry = $tar->next_entry() ) ) {
				if ( self::is_code_path( $entry['name'] ) !== $code_pass || self::should_skip( $entry['name'], $skip_prefixes ) ) {
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $handle, $entry['offset'] . "\t" . $entry['size'] . "\t" . $entry['name'] . "\n" );
				++$total;
			}

			if ( null !== $tar->get_error() ) {
				break;
			}
		}

		$error = $tar->get_error();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		$tar->close();

		if ( null !== $error ) {
			return $error;
		}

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
		$is_tar = TarReader::is_plain_tar( $zip_file );

		if ( $is_tar ) {
			$zip    = new TarReader();
			$opened = $zip->open( $zip_file );
		} else {
			$zip    = new ZipArchive();
			$opened = $zip->open( $zip_file );
		}

		if ( true !== $opened ) {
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

		$site_root = self::get_site_root();
		$restored  = 0;
		$warnings  = [];
		$position  = $offset;
		$done      = true;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$position += strlen( $line );
			$name      = trim( $line );
			$entry     = null;

			if ( '' === $name ) {
				continue;
			}

			if ( $is_tar ) {
				$parts = explode( "	", $name, 3 );

				if ( 3 !== count( $parts ) ) {
					continue;
				}

				$entry = [
					'offset' => (int) $parts[0],
					'size'   => (int) $parts[1],
				];
				$name  = $parts[2];
			}

			$result = self::restore_entry( $zip, $name, $site_root, $rollback_dir, $created_list, $entry );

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
	 * @param ZipArchive|TarReader $zip          Open archive.
	 * @param string               $name         Entry name, relative to the site root.
	 * @param string               $site_root    Absolute site root, with trailing slash.
	 * @param string               $rollback_dir Folder to move replaced files into.
	 * @param string               $created_list File recording entries that did not exist before.
	 * @param array|null           $entry        Where the entry's data sits in a tar: 'offset' and 'size'.
	 *
	 * @return string|WP_Error 'restored', 'skipped' or 'directory'.
	 */
	private static function restore_entry( $zip, string $name, string $site_root, string $rollback_dir, string $created_list, ?array $entry = null ) {
		$target = wp_normalize_path( $site_root . $name );

		if ( ! self::is_safe_entry_name( $name ) || in_array( strtolower( $name ), self::ALWAYS_SKIP, true ) || 0 !== strpos( $target, wp_normalize_path( $site_root ) ) ) {
			return 'skipped';
		}

		if ( '/' === substr( $name, -1 ) ) {
			self::make_directory( untrailingslashit( $target ), $site_root, $created_list );

			return 'directory';
		}

		$parent = dirname( $target );

		if ( ! is_dir( $parent ) && ! self::make_directory( $parent, $site_root, $created_list ) ) {
			return 'skipped';
		}

		$limit  = null;
		$stream = false;

		if ( $zip instanceof TarReader ) {
			$limit  = (int) $entry['size'];
			$stream = $zip->open_entry( (int) $entry['offset'] );
		} else {
			$stream = $zip->getStream( $name );
		}

		if ( false === $stream ) {
			return 'skipped';
		}

		$temp = $target . self::TEMP_SUFFIX;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( $temp, 'wb' );

		if ( false === $out ) {
			if ( null === $limit ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $stream );
			}

			return 'skipped';
		}

		if ( null === $limit ) {
			$copied = stream_copy_to_stream( $stream, $out );
		} else {
			$copied = ( 0 === $limit ) ? 0 : stream_copy_to_stream( $stream, $out, $limit );
		}

		if ( null === $limit ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );

		if ( false === $copied || ( null !== $limit && $copied !== $limit ) ) {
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
	 * Create a folder and the folders above it, writing down each one that is new.
	 *
	 * The undo removes the folders written down here once their files are gone, so it
	 * does not leave empty ones behind.
	 *
	 * @param string $directory    Absolute path.
	 * @param string $site_root    Absolute site root, with trailing slash.
	 * @param string $created_list File recording entries that did not exist before.
	 *
	 * @return bool True when the folder exists.
	 */
	private static function make_directory( string $directory, string $site_root, string $created_list ): bool {
		$root    = trailingslashit( wp_normalize_path( $site_root ) );
		$path    = untrailingslashit( wp_normalize_path( $directory ) );
		$missing = [];

		while ( 0 === strpos( $path, $root ) && ! is_dir( $path ) ) {
			$missing[] = $path;
			$path      = dirname( $path );
		}

		$made = wp_mkdir_p( $directory );

		foreach ( array_reverse( $missing ) as $folder ) {
			if ( is_dir( $folder ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $created_list, substr( $folder, strlen( $root ) ) . "/\n", FILE_APPEND );
			}
		}

		return $made;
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

		self::finish_roll_back( $rollback_dir, $created_list, $manifest_file, (int) $result['failed'] > 0 );
		Logger::info( sprintf( 'Restore: rolled back %d file(s).', $restored ) );

		if ( (int) $result['failed'] > 0 ) {
			Logger::error( sprintf( 'Restore: %d file(s) could not be put back. Their old copies are kept in %s.', (int) $result['failed'], $rollback_dir ) );
		}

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

		$site_root = self::get_site_root();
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
	 *     @type int  $failed   Files that could not be put back in this batch.
	 * }
	 */
	public static function roll_back_batch( string $rollback_dir, string $manifest_file, int $offset, int $deadline ): array {
		$result = [
			'offset'   => $offset,
			'done'     => true,
			'restored' => 0,
			'failed'   => 0,
		];

		$handle = is_readable( $manifest_file ) ? fopen( $manifest_file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return $result;
		}

		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		$site_root     = self::get_site_root();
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
					} else {
						++$result['failed'];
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
	 * The rollback folder is the only copy of the files the restore replaced, so when
	 * any of them could not be put back it is kept for the person to recover by hand.
	 *
	 * @param string $rollback_dir   Folder holding the replaced files.
	 * @param string $created_list   File recording entries that did not exist before.
	 * @param string $manifest_file  Absolute path to the entry list.
	 * @param bool   $keep_rollback  True when some files could not be put back.
	 *
	 * @return void
	 */
	public static function finish_roll_back( string $rollback_dir, string $created_list, string $manifest_file, bool $keep_rollback = false ): void {
		if ( file_exists( $created_list ) ) {
			self::remove_created_directories( $created_list );
			wp_delete_file( $created_list );
		}

		if ( file_exists( $manifest_file ) ) {
			wp_delete_file( $manifest_file );
		}

		if ( ! $keep_rollback ) {
			self::delete_directory( $rollback_dir );
		}
	}

	/**
	 * Remove the folders the restore created, once the files in them are gone.
	 *
	 * The list names each folder before anything inside it, so walking it backwards
	 * takes the deepest first. A folder that is not empty holds something put there
	 * after the restore, and is left alone.
	 *
	 * @param string $created_list File recording entries that did not exist before.
	 *
	 * @return void
	 */
	private static function remove_created_directories( string $created_list ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $created_list, 'rb' );

		if ( false === $handle ) {
			return;
		}

		$folders = [];

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$name = trim( $line );

			if ( '/' === substr( $name, -1 ) && false === strpos( $name, '..' ) ) {
				$folders[] = $name;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$site_root = self::get_site_root();

		foreach ( array_reverse( $folders ) as $name ) {
			$path = untrailingslashit( wp_normalize_path( $site_root . $name ) );

			if ( ! is_dir( $path ) ) {
				continue;
			}

			try {
				$is_empty = ! ( new \FilesystemIterator( $path ) )->valid();
			} catch ( \UnexpectedValueException $e ) {
				continue;
			}

			if ( $is_empty ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $path );
			}
		}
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
		if ( null !== self::$site_root ) {
			return self::$skip_prefixes;
		}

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
	 * The comparisons ignore case. Windows and macOS file systems do, so an entry
	 * named WP-CONFIG.PHP lands on wp-config.php there.
	 *
	 * @param string   $name          Entry name, relative to the site root.
	 * @param string[] $skip_prefixes Path prefixes to leave out.
	 *
	 * @return bool True when the entry must not be restored.
	 */
	private static function should_skip( string $name, array $skip_prefixes ): bool {
		if ( ! self::is_safe_entry_name( $name ) ) {
			return true;
		}

		$lower = strtolower( $name );

		if ( in_array( $lower, self::ALWAYS_SKIP, true ) ) {
			return true;
		}

		foreach ( $skip_prefixes as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( $lower, strtolower( $prefix ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an entry name can only ever mean a path inside the site root.
	 *
	 * An archive is not trusted just because BackupEase made it: the file sits in a
	 * folder the web server can write to, and the emergency restore page restores
	 * it without WordPress around it. Each rule closes a way a crafted name could
	 * write somewhere other than where it appears to:
	 *
	 * - NUL ends the string early in the file system calls underneath PHP.
	 * - A backslash is a separator on Windows, so it could hide a .. segment.
	 * - A leading slash is an absolute path.
	 * - An empty, . or .. segment changes which folder the rest lands in.
	 *
	 * Three more only mean something on Windows, so they are only applied there,
	 * where a name that breaks them could not be written properly anyway:
	 *
	 * - A colon covers drive letters (C:) and NTFS streams (wp-config.php::$DATA).
	 * - Windows drops a trailing dot or space, so "wp-config.php." is wp-config.php.
	 * - A ~ followed by a digit can be an 8.3 short name for another file
	 *   (WP-CON~1.PHP), which Windows resolves to the long name.
	 *
	 * @param string $name Entry name, relative to the site root.
	 *
	 * @return bool True when the name is safe to write.
	 */
	public static function is_safe_entry_name( string $name ): bool {
		if ( '' === $name || false !== strpbrk( $name, "\0\\" ) || '/' === $name[0] ) {
			return false;
		}

		if ( 1 === preg_match( '/[\x00-\x1f\x7f]/', $name ) || trim( $name ) !== $name ) {
			return false;
		}

		$windows = '\\' === DIRECTORY_SEPARATOR;

		if ( $windows && false !== strpos( $name, ':' ) ) {
			return false;
		}

		$segments = explode( '/', '/' === substr( $name, -1 ) ? substr( $name, 0, -1 ) : $name );

		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}

			if ( ! $windows ) {
				continue;
			}

			$last = substr( $segment, -1 );

			if ( '.' === $last || ' ' === $last || 1 === preg_match( '/~\d/', $segment ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether an archive entry is a symbolic link.
	 *
	 * ZipArchive writes a link entry out as a plain file holding the link target, so
	 * restoring one would not create a link, but it would put the target path where a
	 * file was expected. Neither is ever wanted, and BackupEase does not store links.
	 *
	 * @param ZipArchive $zip   Open archive.
	 * @param int        $index Entry index.
	 *
	 * @return bool True for a link entry.
	 */
	private static function is_symlink_entry( ZipArchive $zip, int $index ): bool {
		$opsys      = 0;
		$attributes = 0;

		if ( ! $zip->getExternalAttributesIndex( $index, $opsys, $attributes ) ) {
			return false;
		}

		if ( ZipArchive::OPSYS_UNIX !== $opsys ) {
			return false;
		}

		return 0120000 === ( ( $attributes >> 16 ) & 0170000 );
	}
}
