<?php
namespace BackupEase\Restore;

use BackupEase\BackupEngine;
use BackupEase\BackupHistory;
use BackupEase\FileHandler;
use BackupEase\Logger;
use BackupEase\Paths;
use BackupEase\Plugin;
use WP_Error;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * ForeignBackup Class
 *
 * Turns a backup made by another plugin into a normal BackupEase backup record, so the
 * existing restore (with its 24 hour undo) can restore it without any change.
 *
 * This first version reads UpdraftPlus sets: the database (-db.gz) and the uploads
 * (-uploads.zip). Plugins, themes and other parts are listed but not imported, and
 * BackWPup archives are only listed as found. Files are only looked for in the folders
 * those plugins use by default, so no path ever comes from the request, and nothing in
 * an archive is ever run: the dump is only unpacked, the zip only has its entries renamed.
 *
 * The conversion runs in time-limited steps that the browser calls one after another.
 * Work files live in a folder under staging/, which the orphan cleanup never enters.
 */
final class ForeignBackup {

	/**
	 * AJAX action that lists the backup sets found.
	 */
	const SCAN_ACTION = 'backupease_scan_foreign';

	/**
	 * AJAX action that runs one step of an import.
	 */
	const IMPORT_ACTION = 'backupease_import_foreign';

	/**
	 * Trigger stored on imported backup records.
	 */
	const TRIGGER = 'import';

	/**
	 * Folder under staging/ holding the files of an import in progress.
	 */
	const WORK_DIR = 'foreign-import';

	/**
	 * UpdraftPlus file name: backup_{date}-{time}_{site}_{nonce}-{part}{number}.{ext}
	 */
	const UPDRAFT_PATTERN = '/^backup_(\d{4}-\d{2}-\d{2}-\d{4})_(.*)_([0-9a-f]{12})-(db|plugins|themes|uploads|others|mu-plugins|wpcore|more)(\d*)\.(zip|gz|gz\.crypt|crypt)$/';

	/**
	 * First line of an UpdraftPlus database dump.
	 */
	const DUMP_HEADER = '# WordPress MySQL database backup';

	/**
	 * Seconds one import step may run.
	 */
	const STEP_SECONDS = 15;

	/**
	 * Bytes read and written at a time.
	 */
	const CHUNK_BYTES = 1048576;

	/**
	 * Free space kept while unpacking, so a dump larger than it claims stops in time.
	 */
	const MIN_FREE_BYTES = 268435456;

	/**
	 * Register the AJAX actions and the box on the Restore tab.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_ajax_' . self::SCAN_ACTION, [ __CLASS__, 'ajax_scan' ] );
		add_action( 'wp_ajax_' . self::IMPORT_ACTION, [ __CLASS__, 'ajax_import' ] );
		add_action( 'backupease_restore_tab_after_list', [ __CLASS__, 'render' ] );
	}

	/**
	 * Print the import box under the restore list.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! Plugin::can_manage_backups() ) {
			return;
		}

		include BACKUPEASE_DIR . 'partials/import-foreign.php';
	}

	/**
	 * Folder UpdraftPlus keeps its backups in by default.
	 *
	 * @return string Absolute path, no trailing slash.
	 */
	public static function get_updraft_dir(): string {
		return wp_normalize_path( Paths::get_content_dir() . '/updraft' );
	}

	/**
	 * Find the backup sets in the known folders.
	 *
	 * @return array {
	 *     @type array[] $sets  UpdraftPlus sets, newest first: nonce, time, db, encrypted, and one list per part.
	 *     @type string[] $other Files found from plugins this version cannot import yet.
	 * }
	 */
	public static function scan(): array {
		$sets = [];

		foreach ( self::list_files( self::get_updraft_dir() ) as $name ) {
			if ( 1 !== preg_match( self::UPDRAFT_PATTERN, $name, $m ) ) {
				continue;
			}

			$nonce = $m[3];

			if ( ! isset( $sets[ $nonce ] ) ) {
				$sets[ $nonce ] = [
					'nonce'     => $nonce,
					'time'      => $m[1],
					'db'        => '',
					'encrypted' => false,
					'parts'     => [],
				];
			}

			if ( 'db' === $m[4] ) {
				if ( '' === $m[5] ) {
					$sets[ $nonce ]['db']        = $name;
					$sets[ $nonce ]['encrypted'] = false !== strpos( $m[6], 'crypt' );
				}
				continue;
			}

			if ( 'zip' === $m[6] ) {
				$sets[ $nonce ]['parts'][ $m[4] ][] = $name;
			}
		}

		foreach ( $sets as &$set ) {
			foreach ( $set['parts'] as &$files ) {
				natsort( $files );
				$files = array_values( $files );
			}
			unset( $files );
		}
		unset( $set );

		uasort(
			$sets,
			static function ( array $a, array $b ): int {
				return strcmp( $b['time'], $a['time'] );
			}
		);

		$other = [];
		$dirs  = glob( wp_normalize_path( (string) wp_upload_dir( null, false )['basedir'] ) . '/backwpup-*', GLOB_ONLYDIR );

		foreach ( false !== $dirs ? $dirs : [] as $dir ) {
			foreach ( self::list_files( $dir ) as $name ) {
				if ( 1 === preg_match( '/\.(zip|tar|tar\.gz|tar\.bz2)$/i', $name ) ) {
					$other[] = 'BackWPup: ' . $name;
				}
			}
		}

		return [
			'sets'  => array_values( $sets ),
			'other' => $other,
		];
	}

	/**
	 * Find one UpdraftPlus set by its nonce.
	 *
	 * @param string $nonce Twelve hex characters.
	 *
	 * @return array|null The set, as scan() returns it.
	 */
	public static function find_set( string $nonce ): ?array {
		foreach ( self::scan()['sets'] as $set ) {
			if ( $set['nonce'] === $nonce ) {
				return $set;
			}
		}

		return null;
	}

	/**
	 * Check that a file is an UpdraftPlus database dump that can be unpacked.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return true|WP_Error
	 */
	public static function check_database( string $file ) {
		if ( false !== strpos( $file, '.crypt' ) ) {
			return new WP_Error( 'foreign_encrypted', __( 'The database in this backup is encrypted. Decrypt it in UpdraftPlus first, then scan again.', 'backupease' ) );
		}

		if ( ! function_exists( 'gzopen' ) ) {
			return new WP_Error( 'foreign_no_gzip', __( 'This server cannot open .gz files, so the database cannot be imported.', 'backupease' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file, 'rb' );
		$magic  = false !== $handle ? fread( $handle, 2 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

		if ( false !== $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		if ( "\x1f\x8b" !== $magic ) {
			return new WP_Error( 'foreign_not_gzip', __( 'The database file is not a valid .gz file. It may be damaged or incomplete.', 'backupease' ) );
		}

		$gz   = gzopen( $file, 'rb' );
		$head = false !== $gz ? (string) gzread( $gz, 512 ) : '';

		if ( false !== $gz ) {
			gzclose( $gz );
		}

		if ( 0 !== strpos( ltrim( $head, "\xEF\xBB\xBF \r\n\t" ), self::DUMP_HEADER ) ) {
			return new WP_Error( 'foreign_not_dump', __( 'The database file is not an UpdraftPlus database backup.', 'backupease' ) );
		}

		return true;
	}

	/**
	 * Check every entry of an UpdraftPlus uploads zip before anything is copied.
	 *
	 * Each name must be a plain path under uploads/, with no .. segment, no absolute
	 * path and no link, the same rules the restore itself applies.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return int|WP_Error Total size of the entries once unpacked.
	 */
	public static function check_uploads_zip( string $file ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'foreign_no_zip', __( 'This server cannot open zip files, so the uploads cannot be imported.', 'backupease' ) );
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $file ) ) {
			return new WP_Error( 'foreign_zip_unreadable', __( 'The uploads archive could not be opened. It may be damaged or incomplete.', 'backupease' ) );
		}

		$total = 0;
		$count = $zip->numFiles;

		for ( $i = 0; $i < $count; $i++ ) {
			$stat  = $zip->statIndex( $i );
			$name  = is_array( $stat ) ? (string) $stat['name'] : '';
			$error = self::check_entry( $zip, $i, $name );

			if ( is_wp_error( $error ) ) {
				$zip->close();

				return $error;
			}

			$total += (int) $stat['size'];
		}

		$zip->close();

		if ( 0 === $count ) {
			return new WP_Error( 'foreign_zip_empty', __( 'The uploads archive is empty.', 'backupease' ) );
		}

		return $total;
	}

	/**
	 * Check one zip entry name.
	 *
	 * @param ZipArchive $zip   Open archive.
	 * @param int        $index Entry index.
	 * @param string     $name  Entry name.
	 *
	 * @return true|WP_Error
	 */
	private static function check_entry( ZipArchive $zip, int $index, string $name ) {
		if ( ( 'uploads/' !== $name && 0 !== strpos( $name, 'uploads/' ) ) || ! FileRestorer::is_safe_entry_name( $name ) ) {
			return new WP_Error(
				'foreign_unsafe_entry',
				/* translators: %s: file name inside the archive */
				sprintf( __( 'The uploads archive was refused because it holds a file with an unsafe name: %s', 'backupease' ), wp_check_invalid_utf8( $name, true ) )
			);
		}

		$opsys      = 0;
		$attributes = 0;

		if ( $zip->getExternalAttributesIndex( $index, $opsys, $attributes ) && ZipArchive::OPSYS_UNIX === $opsys && 0120000 === ( ( $attributes >> 16 ) & 0170000 ) ) {
			return new WP_Error(
				'foreign_link_entry',
				/* translators: %s: file name inside the archive */
				sprintf( __( 'The uploads archive was refused because it holds a link instead of a file: %s', 'backupease' ), wp_check_invalid_utf8( $name, true ) )
			);
		}

		return true;
	}

	/**
	 * Run one step of an import. Starts it on the first call.
	 *
	 * @param string $nonce UpdraftPlus set nonce.
	 *
	 * @return array|WP_Error [ 'done' => bool, 'percent' => int, 'message' => string, 'backup_id' => int ]
	 */
	public static function import_step( string $nonce ) {
		if ( BackupEngine::is_backup_running() || RestoreEngine::is_restore_running() ) {
			return new WP_Error( 'foreign_busy', __( 'A backup or restore is running. Try the import again when it has finished.', 'backupease' ) );
		}

		$state = self::read_state();

		if ( null === $state || $state['nonce'] !== $nonce ) {
			$state = self::begin( $nonce );

			if ( is_wp_error( $state ) ) {
				return $state;
			}
		}

		$deadline = time() + self::STEP_SECONDS;
		$result   = true;

		if ( 'db' === $state['stage'] ) {
			$result = self::step_unpack_db( $state );
		} elseif ( 'copy' === $state['stage'] ) {
			$result = self::step_copy_zip( $state, $deadline );
		} elseif ( 'rename' === $state['stage'] ) {
			$result = self::step_rename_entries( $state );
		} elseif ( 'save' === $state['stage'] ) {
			$result = self::step_save( $state );
		}

		if ( is_wp_error( $result ) ) {
			Logger::error( 'Import from UpdraftPlus failed: ' . $result->get_error_message() );
			self::clear();

			return $result;
		}

		if ( 'done' === $state['stage'] ) {
			self::clear();

			return [
				'done'      => true,
				'percent'   => 100,
				'message'   => __( 'Imported. The backup is now in the list above, ready to test or restore.', 'backupease' ),
				'backup_id' => (int) $state['backup_id'],
			];
		}

		self::write_state( $state );

		$percent = $state['total'] > 0 ? (int) min( 99, floor( 100 * $state['done_bytes'] / $state['total'] ) ) : 0;

		return [
			'done'      => false,
			'percent'   => $percent,
			'message'   => 'db' === $state['stage'] ? __( 'Unpacking the database', 'backupease' ) : __( 'Preparing the uploads', 'backupease' ),
			'backup_id' => 0,
		];
	}

	/**
	 * Check a set and write the first state of its import.
	 *
	 * @param string $nonce UpdraftPlus set nonce.
	 *
	 * @return array|WP_Error New state.
	 */
	private static function begin( string $nonce ) {
		self::clear();

		$set = self::find_set( $nonce );

		if ( null === $set ) {
			return new WP_Error( 'foreign_missing', __( 'This backup set is no longer in the UpdraftPlus folder. Scan again.', 'backupease' ) );
		}

		$dir     = self::get_updraft_dir() . '/';
		$uploads = $set['parts']['uploads'] ?? [];

		if ( count( $uploads ) > 1 ) {
			return new WP_Error( 'foreign_split_uploads', __( 'The uploads in this backup are split into several zip files. This version can only import uploads kept in one zip file.', 'backupease' ) );
		}

		if ( '' === $set['db'] && empty( $uploads ) ) {
			return new WP_Error( 'foreign_nothing', __( 'This backup set has no database and no uploads, so there is nothing this version can import.', 'backupease' ) );
		}

		$need     = 0;
		$db_src   = '';
		$zip_src  = '';
		$db_size  = 0;
		$zip_size = 0;

		if ( '' !== $set['db'] ) {
			$db_src  = $dir . $set['db'];
			$checked = self::check_database( $db_src );

			if ( is_wp_error( $checked ) ) {
				return $checked;
			}

			$db_size = self::gzip_size( $db_src );
			$need   += $db_size;
		}

		if ( ! empty( $uploads ) ) {
			$zip_src  = $dir . $uploads[0];
			$unpacked = self::check_uploads_zip( $zip_src );

			if ( is_wp_error( $unpacked ) ) {
				return $unpacked;
			}

			$zip_size = (int) filesize( $zip_src );
			$need += 2 * $zip_size + $unpacked;
		}

		$space = FileHandler::get_instance()->check_disk_space( $need );

		if ( is_wp_error( $space ) ) {
			return $space;
		}

		if ( ! wp_mkdir_p( self::get_work_dir() ) ) {
			return new WP_Error( 'foreign_no_dir', __( 'BackupEase could not create its working folder. Please check folder permissions.', 'backupease' ) );
		}

		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d-Hi', $set['time'], wp_timezone() );

		Logger::info( sprintf( 'Import from UpdraftPlus started for set %s.', $nonce ) );

		return [
			'nonce'      => $nonce,
			'label'      => sprintf(
				/* translators: %s: date the UpdraftPlus backup was made */
				__( 'Imported from UpdraftPlus (%s)', 'backupease' ),
				$date ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $date->getTimestamp() ) : $set['time']
			),
			'stage'      => '' !== $db_src ? 'db' : 'copy',
			'db_src'     => $db_src,
			'zip_src'    => $zip_src,
			'db_out'     => '' !== $db_src ? self::get_work_dir() . '/import-' . $nonce . '.sql' : '',
			'zip_out'    => '' !== $zip_src ? self::get_work_dir() . '/import-' . $nonce . '.zip' : '',
			'offset'     => 0,
			'total'      => $db_size + $zip_size,
			'done_bytes' => 0,
			'backup_id'  => 0,
		];
	}

	/**
	 * Count one more try of a step that runs in a single request, and save it first.
	 *
	 * A request the server kills leaves the stage unchanged, so without this count the
	 * browser would retry the same step forever.
	 *
	 * @param array $state Import state, updated in place.
	 *
	 * @return true|WP_Error Error once a retry has also failed to finish.
	 */
	private static function count_attempt( array &$state ) {
		$state['attempts'] = (int) ( $state['attempts'] ?? 0 ) + 1;

		if ( $state['attempts'] > 2 ) {
			return new WP_Error( 'foreign_step_timeout', __( 'The import stopped twice before it could finish. The server may limit how long a request can run. Ask your host to raise the PHP time limit, then try again.', 'backupease' ) );
		}

		self::write_state( $state );

		return true;
	}

	/**
	 * Unpack the database dump in one go.
	 *
	 * A gzip stream cannot jump to an offset without decompressing everything before it,
	 * so resuming across requests would get slower each time. TarReader::unpack() does the same.
	 *
	 * @param array $state Import state, updated in place.
	 *
	 * @return true|WP_Error
	 */
	private static function step_unpack_db( array &$state ) {
		$space = FileHandler::get_instance()->check_disk_space( self::MIN_FREE_BYTES );

		if ( is_wp_error( $space ) ) {
			return $space;
		}

		$attempt = self::count_attempt( $state );

		if ( is_wp_error( $attempt ) ) {
			return $attempt;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions
		}

		$in = gzopen( $state['db_src'], 'rb' );

		if ( false === $in ) {
			return new WP_Error( 'foreign_db_read', __( 'The database file could not be read.', 'backupease' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( $state['db_out'], 'wb' );

		if ( false === $out ) {
			gzclose( $in );

			return new WP_Error( 'foreign_db_write', __( 'The database could not be written to the working folder. Please check folder permissions.', 'backupease' ) );
		}

		$error  = null;
		$chunks = 0;

		while ( ! gzeof( $in ) ) {
			if ( 0 === ++$chunks % 64 ) {
				$space = FileHandler::get_instance()->check_disk_space( self::MIN_FREE_BYTES );

				if ( is_wp_error( $space ) ) {
					$error = $space;
					break;
				}
			}

			$chunk = gzread( $in, self::CHUNK_BYTES );

			if ( false === $chunk || ( '' === $chunk && ! gzeof( $in ) ) ) {
				$error = new WP_Error( 'foreign_db_damaged', __( 'The database file is damaged and could not be unpacked.', 'backupease' ) );
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( strlen( $chunk ) !== fwrite( $out, $chunk ) ) {
				$error = new WP_Error( 'foreign_db_write', __( 'The database could not be written to the working folder. The disk may be full.', 'backupease' ) );
				break;
			}
		}

		gzclose( $in );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( null !== $error ) {
			return $error;
		}

		$state['done_bytes'] = self::gzip_size( $state['db_src'] );
		$state['stage']      = '' !== $state['zip_src'] ? 'copy' : 'save';
		$state['offset']     = 0;
		$state['attempts']   = 0;

		return true;
	}

	/**
	 * Copy the next part of the uploads zip into the working folder.
	 *
	 * The user's own file is never changed, so its entries are renamed on a copy.
	 *
	 * @param array $state    Import state, updated in place.
	 * @param int   $deadline Unix time to stop by.
	 *
	 * @return true|WP_Error
	 */
	private static function step_copy_zip( array &$state, int $deadline ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Chunked copy of a multi-gigabyte file across requests.
		$in  = fopen( $state['zip_src'], 'rb' );
		$out = fopen( $state['zip_out'], 0 === $state['offset'] ? 'wb' : 'ab' );

		if ( false === $in || false === $out ) {
			if ( false !== $in ) {
				fclose( $in );
			}
			if ( false !== $out ) {
				fclose( $out );
			}

			return new WP_Error( 'foreign_zip_copy', __( 'The uploads archive could not be copied to the working folder. Please check folder permissions.', 'backupease' ) );
		}

		fseek( $in, $state['offset'] );
		$error = null;

		while ( ! feof( $in ) && time() < $deadline ) {
			$chunk = fread( $in, self::CHUNK_BYTES );

			if ( false === $chunk ) {
				$error = new WP_Error( 'foreign_zip_copy', __( 'The uploads archive could not be read.', 'backupease' ) );
				break;
			}

			if ( strlen( $chunk ) !== fwrite( $out, $chunk ) ) {
				$error = new WP_Error( 'foreign_zip_copy', __( 'The uploads archive could not be copied. The disk may be full.', 'backupease' ) );
				break;
			}

			$state['offset'] += strlen( $chunk );
		}

		$finished = feof( $in );

		fclose( $in );
		fclose( $out );
		// phpcs:enable

		if ( null !== $error ) {
			return $error;
		}

		$state['done_bytes'] = min( (int) $state['total'], (int) $state['total'] - (int) filesize( $state['zip_src'] ) + (int) $state['offset'] );

		if ( $finished ) {
			$state['stage']  = 'rename';
			$state['offset'] = 0;
		}

		return true;
	}

	/**
	 * Move every entry of the copied zip from uploads/ to this site's uploads folder.
	 *
	 * Each name is checked again here, on the copy that will be restored.
	 *
	 * @param array $state Import state, updated in place.
	 *
	 * @return true|WP_Error
	 */
	private static function step_rename_entries( array &$state ) {
		$prefix = trailingslashit( Paths::relative_to_site_root( (string) wp_upload_dir( null, false )['basedir'] ) );

		if ( '/' === $prefix || ! FileRestorer::is_safe_entry_name( $prefix ) ) {
			return new WP_Error( 'foreign_uploads_path', __( 'The uploads folder of this site could not be found inside the site folder.', 'backupease' ) );
		}

		$attempt = self::count_attempt( $state );

		if ( is_wp_error( $attempt ) ) {
			return $attempt;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $state['zip_out'] ) ) {
			return new WP_Error( 'foreign_zip_unreadable', __( 'The uploads archive could not be opened. It may be damaged or incomplete.', 'backupease' ) );
		}

		$count = $zip->numFiles;

		for ( $i = 0; $i < $count; $i++ ) {
			$name  = (string) $zip->getNameIndex( $i );
			$error = self::check_entry( $zip, $i, $name );

			if ( is_wp_error( $error ) ) {
				$zip->close();

				return $error;
			}

			if ( ! $zip->renameIndex( $i, $prefix . substr( $name, strlen( 'uploads/' ) ) ) ) {
				$zip->close();

				return new WP_Error( 'foreign_zip_rename', __( 'The uploads archive could not be prepared for restore.', 'backupease' ) );
			}
		}

		if ( ! $zip->close() ) {
			return new WP_Error( 'foreign_zip_rename', __( 'The uploads archive could not be prepared for restore. The disk may be full.', 'backupease' ) );
		}

		$state['stage']    = 'save';
		$state['attempts'] = 0;

		return true;
	}

	/**
	 * Move the converted files next to the other backups and save the backup record.
	 *
	 * @param array $state Import state, updated in place.
	 *
	 * @return true|WP_Error
	 */
	private static function step_save( array &$state ) {
		$staging = Paths::get_staging_dir() . '/';
		$suffix  = $state['nonce'] . '-' . Paths::get_random_suffix();
		$db_file = '';
		$zip     = '';

		if ( '' !== $state['db_out'] ) {
			$db_file = $staging . 'database-updraftplus-' . $suffix . '.sql';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same folder tree, so a rename instead of a second copy.
			if ( ! rename( $state['db_out'], $db_file ) ) {
				return new WP_Error( 'foreign_save', __( 'The imported backup could not be saved.', 'backupease' ) );
			}
		}

		if ( '' !== $state['zip_out'] ) {
			$zip = $staging . 'files-updraftplus-' . $suffix . '.zip';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same folder tree, so a rename instead of a second copy.
			if ( ! rename( $state['zip_out'], $zip ) ) {
				if ( '' !== $db_file ) {
					wp_delete_file( $db_file );
				}

				return new WP_Error( 'foreign_save', __( 'The imported backup could not be saved.', 'backupease' ) );
			}
		}

		$now  = wp_date( 'Y-m-d H:i:s' );
		$data = [
			'started_at'        => $now,
			'completed_at'      => $now,
			'method'            => 'php',
			'trigger'           => self::TRIGGER,
			'label'             => $state['label'],
			'status'            => 'complete',
			'include_db'        => '' !== $db_file,
			'include_files'     => '' !== $zip,
			'storage_locations' => [ 'local' ],
		];

		if ( '' !== $db_file ) {
			$data['db_file'] = $db_file;
		}

		if ( '' !== $zip ) {
			$data['zip_file'] = $zip;
		}

		$backup_id = BackupHistory::save_backup( $data );

		if ( ! $backup_id ) {
			if ( '' !== $db_file ) {
				wp_delete_file( $db_file );
			}
			if ( '' !== $zip ) {
				wp_delete_file( $zip );
			}

			return new WP_Error( 'foreign_save', __( 'The imported backup could not be saved.', 'backupease' ) );
		}

		Logger::info( sprintf( 'Import from UpdraftPlus finished for set %s as backup #%d.', $state['nonce'], (int) $backup_id ) );

		$state['stage']     = 'done';
		$state['backup_id'] = (int) $backup_id;

		return true;
	}

	/**
	 * Size of a gzip file once unpacked, from its trailer.
	 *
	 * The trailer holds the size modulo 4 GB, so it is a floor for larger dumps.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return int Bytes.
	 */
	private static function gzip_size( string $file ): int {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Reads the four byte gzip trailer.
		$handle = fopen( $file, 'rb' );

		if ( false === $handle || 0 !== fseek( $handle, -4, SEEK_END ) ) {
			if ( false !== $handle ) {
				fclose( $handle );
			}

			return 0;
		}

		$tail = fread( $handle, 4 );
		fclose( $handle );
		// phpcs:enable

		$size = is_string( $tail ) && 4 === strlen( $tail ) ? unpack( 'V', $tail ) : false;

		return is_array( $size ) ? (int) $size[1] : 0;
	}

	/**
	 * File names directly inside a folder.
	 *
	 * @param string $dir Absolute path.
	 *
	 * @return string[]
	 */
	private static function list_files( string $dir ): array {
		if ( ! is_dir( $dir ) ) {
			return [];
		}

		$items = scandir( $dir );
		$files = [];

		foreach ( false !== $items ? $items : [] as $item ) {
			if ( '.' !== $item[0] && is_file( $dir . '/' . $item ) ) {
				$files[] = $item;
			}
		}

		return $files;
	}

	/**
	 * Absolute path of the working folder.
	 *
	 * @return string No trailing slash.
	 */
	private static function get_work_dir(): string {
		return Paths::get_staging_dir() . '/' . self::WORK_DIR;
	}

	/**
	 * State of the import in progress.
	 *
	 * @return array|null
	 */
	private static function read_state(): ?array {
		$file = self::get_work_dir() . '/state.json';

		if ( ! is_file( $file ) ) {
			return null;
		}

		$state = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $state ) && isset( $state['nonce'], $state['stage'] ) ? $state : null;
	}

	/**
	 * Save the state of the import in progress.
	 *
	 * @param array $state Import state.
	 *
	 * @return void
	 */
	private static function write_state( array $state ): void {
		file_put_contents( self::get_work_dir() . '/state.json', wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Remove the working folder and everything in it.
	 *
	 * @return void
	 */
	public static function clear(): void {
		$dir = self::get_work_dir();

		foreach ( self::list_files( $dir ) as $name ) {
			wp_delete_file( $dir . '/' . $name );
		}

		if ( is_dir( $dir ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * Check the nonce and the user's rights for an AJAX request, or end it with 403.
	 *
	 * @return void
	 */
	private static function verify_request(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'backupease_foreign_import' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ], 403 );
		}

		if ( ! Plugin::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ], 403 );
		}
	}

	/**
	 * AJAX: list the backup sets found, in the words the box shows.
	 *
	 * @return void
	 */
	public static function ajax_scan(): void {
		self::verify_request();

		$found = self::scan();
		$sets  = [];
		$names = [
			'plugins'    => __( 'Plugins', 'backupease' ),
			'themes'     => __( 'Themes', 'backupease' ),
			'mu-plugins' => __( 'Must-use plugins', 'backupease' ),
			'others'     => __( 'Other files', 'backupease' ),
			'wpcore'     => __( 'WordPress core', 'backupease' ),
			'more'       => __( 'More files', 'backupease' ),
		];

		foreach ( $found['sets'] as $set ) {
			$parts   = [];
			$skipped = [];
			$note    = '';

			if ( '' !== $set['db'] ) {
				$parts[] = __( 'Database', 'backupease' );
			}

			if ( ! empty( $set['parts']['uploads'] ) ) {
				$parts[] = __( 'Uploads', 'backupease' );
			}

			foreach ( $names as $key => $label ) {
				if ( ! empty( $set['parts'][ $key ] ) ) {
					$skipped[] = $label;
				}
			}

			if ( $set['encrypted'] ) {
				$note = __( 'The database is encrypted. Decrypt it in UpdraftPlus first.', 'backupease' );
			} elseif ( count( $set['parts']['uploads'] ?? [] ) > 1 ) {
				$note = __( 'The uploads are split into several zip files, which this version cannot import yet.', 'backupease' );
			}

			$date = \DateTimeImmutable::createFromFormat( 'Y-m-d-Hi', $set['time'], wp_timezone() );

			$sets[] = [
				'nonce'      => $set['nonce'],
				'date'       => $date ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $date->getTimestamp() ) : $set['time'],
				'importable' => '' === $note && ! empty( $parts ),
				'found'      => implode( ', ', $parts ),
				/* translators: %s: list of backup parts such as Plugins, Themes */
				'skipped'    => empty( $skipped ) ? '' : sprintf( __( 'Not restored in this version: %s', 'backupease' ), implode( ', ', $skipped ) ),
				'note'       => $note,
			];
		}

		wp_send_json_success(
			[
				'sets'  => $sets,
				'other' => $found['other'],
			]
		);
	}

	/**
	 * AJAX: run one step of an import.
	 *
	 * @return void
	 */
	public static function ajax_import(): void {
		self::verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce and capability verified in verify_request() above.
		$nonce = isset( $_POST['set'] ) ? sanitize_key( wp_unslash( $_POST['set'] ) ) : '';

		if ( 1 !== preg_match( '/^[0-9a-f]{12}$/', $nonce ) ) {
			wp_send_json_error( [ 'message' => __( 'This backup set is no longer in the UpdraftPlus folder. Scan again.', 'backupease' ) ] );
		}

		$result = self::import_step( $nonce );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( $result );
	}
}
