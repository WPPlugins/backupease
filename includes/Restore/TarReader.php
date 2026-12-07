<?php
namespace BackupEase\Restore;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * TarReader Class
 *
 * Reads a plain tar archive and unpacks .tar.gz and .tar.zst ones to a plain tar first.
 *
 * Backups made in the tar formats are restored the same way as zip ones, a batch at a
 * time across several requests. A compressed tar can only be read from the start, so
 * it is unpacked once into a plain tar in the restore's working folder. A plain tar
 * lists in a single pass over its headers, and any entry can then be read straight
 * from the byte offset the list recorded.
 *
 * Nothing here calls WordPress functions beyond WP_Error, because the emergency
 * restore page loads this class without WordPress.
 *
 * @package BackupEase
 */
final class TarReader {

	/**
	 * Bytes in a tar block.
	 */
	private const BLOCK = 512;

	/**
	 * Bytes copied per read while unpacking.
	 */
	private const CHUNK = 1048576;

	/**
	 * Open archive handle, or null.
	 *
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * Size of the archive in bytes.
	 *
	 * @var int
	 */
	private int $size = 0;

	/**
	 * Byte offset the next header is read from.
	 *
	 * @var int
	 */
	private int $position = 0;

	/**
	 * What stopped the walk early, if anything.
	 *
	 * @var WP_Error|null
	 */
	private ?WP_Error $error = null;

	/**
	 * Whether a file name is a tar archive of any kind this class can read.
	 *
	 * @param string $file File name or path.
	 *
	 * @return bool
	 */
	public static function is_tar_file( string $file ): bool {
		return 1 === preg_match( '/\.(tar|tar\.gz|tgz|tar\.zst)$/i', $file );
	}

	/**
	 * Whether a file is a plain, uncompressed tar, which is what gets read entry by entry.
	 *
	 * @param string $file File name or path.
	 *
	 * @return bool
	 */
	public static function is_plain_tar( string $file ): bool {
		return 1 === preg_match( '/\.tar$/i', $file );
	}

	/**
	 * Whether a file has to be unpacked to a plain tar before it can be read.
	 *
	 * @param string $file File name or path.
	 *
	 * @return bool
	 */
	public static function needs_unpacking( string $file ): bool {
		return 1 === preg_match( '/\.(tar\.gz|tgz|tar\.zst)$/i', $file );
	}

	/**
	 * Whether this server can unpack a compressed archive, or read a plain one.
	 *
	 * @param string $file File name or path.
	 *
	 * @return bool
	 */
	public static function can_read( string $file ): bool {
		if ( 1 === preg_match( '/\.(tar\.gz|tgz)$/i', $file ) ) {
			return function_exists( 'gzopen' );
		}

		if ( 1 === preg_match( '/\.tar\.zst$/i', $file ) ) {
			return self::zstd_stream_available() || '' !== self::locate_zstd();
		}

		return self::is_tar_file( $file );
	}

	/**
	 * Unpack a .tar.gz or .tar.zst to a plain tar.
	 *
	 * Written to a temporary name and renamed when complete, so a file with the final
	 * name is always a whole archive.
	 *
	 * @param string $source Compressed archive.
	 * @param string $dest   Plain tar to write.
	 *
	 * @return true|WP_Error
	 */
	public static function unpack( string $source, string $dest ) {
		if ( ! is_file( $source ) ) {
			return new WP_Error( 'tar_missing', __( 'The files archive for this backup could not be found.', 'backupease' ) );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions
		}

		$partial = $dest . '.partial';

		if ( file_exists( $partial ) ) {
			@unlink( $partial ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.unlink_unlink
		}

		if ( 1 === preg_match( '/\.(tar\.gz|tgz)$/i', $source ) ) {
			$result = self::unpack_stream( 'compress.zlib://' . $source, $partial );
		} elseif ( '' !== self::locate_zstd() || ! self::zstd_stream_available() ) {
			$result = self::unpack_with_binary( $source, $partial );
		} else {
			$result = self::unpack_stream( 'compress.zstd://' . $source, $partial, true );
		}

		if ( is_wp_error( $result ) ) {
			@unlink( $partial ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.unlink_unlink

			return $result;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! rename( $partial, $dest ) ) {
			@unlink( $partial ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.unlink_unlink

			return new WP_Error( 'tar_unpack_failed', __( 'The backup archive could not be unpacked. Please check folder permissions.', 'backupease' ) );
		}

		return true;
	}

	/**
	 * Copy a decompressing stream wrapper's output into a file.
	 *
	 * @param string $url            Stream URL that decompresses as it reads.
	 * @param string $dest           File to write.
	 * @param bool   $eof_unreliable True for a wrapper that never reports the end of its data.
	 *                               The end is then taken from the stream going quiet, and the
	 *                               tar's closing blocks are what prove nothing was cut off.
	 *
	 * @return true|WP_Error
	 */
	private static function unpack_stream( string $url, string $dest, bool $eof_unreliable = false ) {
		$in = @fopen( $url, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $in ) {
			return new WP_Error( 'tar_unreadable', __( 'The files archive for this backup could not be opened. It may be incomplete.', 'backupease' ) );
		}

		$out = @fopen( $dest, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $out ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			return new WP_Error( 'tar_unpack_failed', __( 'The backup archive could not be unpacked. Please check folder permissions.', 'backupease' ) );
		}

		$total = 0;
		$empty = 0;

		while ( ! feof( $in ) ) {
			$chunk = fread( $in, self::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $chunk ) {
				break;
			}

			if ( '' === $chunk ) {
				if ( ++$empty > 5 ) {
					break;
				}

				continue;
			}

			$empty = 0;

			$written = fwrite( $out, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

			if ( strlen( $chunk ) !== $written ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

				return new WP_Error( 'tar_disk_full', __( 'The backup archive could not be unpacked because the server ran out of disk space.', 'backupease' ) );
			}

			$total += $written;
		}

		$failed = ! feof( $in ) && ! ( $eof_unreliable && $empty > 5 );

		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( ! $failed && $eof_unreliable && ! self::ends_with_zero_block( $dest ) ) {
			$failed = true;
		}

		if ( $failed || 0 === $total ) {
			return new WP_Error( 'tar_unreadable', __( 'The files archive for this backup could not be opened. It may be incomplete.', 'backupease' ) );
		}

		return true;
	}

	/**
	 * Whether a tar file ends in the empty block every complete archive closes with.
	 *
	 * @param string $file Tar file.
	 *
	 * @return bool
	 */
	private static function ends_with_zero_block( string $file ): bool {
		$size = (int) filesize( $file );

		if ( $size < self::BLOCK ) {
			return false;
		}

		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return false;
		}

		fseek( $handle, $size - self::BLOCK );

		$tail = (string) fread( $handle, self::BLOCK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return str_repeat( "\0", self::BLOCK ) === $tail;
	}

	/**
	 * Unpack a .tar.zst with the system zstd binary.
	 *
	 * @param string $source Compressed archive.
	 * @param string $dest   File to write.
	 *
	 * @return true|WP_Error
	 */
	private static function unpack_with_binary( string $source, string $dest ) {
		$binary = self::locate_zstd();

		if ( '' === $binary ) {
			return new WP_Error( 'tar_no_zstd', __( 'This server cannot open Zstandard archives, so the files cannot be restored here. The database can still be restored.', 'backupease' ) );
		}

		$pipes   = [];
		$process = @proc_open( // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, Generic.PHP.ForbiddenFunctions.Found
			[ $binary, '-d', '-q', '-f', '-o', $dest, $source ],
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);

		if ( ! is_resource( $process ) ) {
			return new WP_Error( 'tar_unpack_failed', __( 'The backup archive could not be unpacked. Please check folder permissions.', 'backupease' ) );
		}

		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$code = proc_close( $process );

		if ( 0 !== $code || ! is_file( $dest ) || 0 === filesize( $dest ) ) {
			return new WP_Error( 'tar_unreadable', __( 'The files archive for this backup could not be opened. It may be incomplete.', 'backupease' ) );
		}

		return true;
	}

	/**
	 * Whether the PHP zstd extension can decompress as a stream.
	 *
	 * @return bool
	 */
	private static function zstd_stream_available(): bool {
		return in_array( 'compress.zstd', stream_get_wrappers(), true );
	}

	/**
	 * Find the zstd binary, or '' when this server has none that can run.
	 *
	 * @return string
	 */
	private static function locate_zstd(): string {
		$path = '';

		if ( function_exists( 'proc_open' ) ) {
			$disabled = array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) );

			if ( ! in_array( 'proc_open', $disabled, true ) ) {
				foreach ( [ '/usr/bin/zstd', '/usr/local/bin/zstd', '/bin/zstd', '/opt/homebrew/bin/zstd' ] as $candidate ) {
					if ( @is_file( $candidate ) && @is_executable( $candidate ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
						$path = $candidate;
						break;
					}
				}

				if ( '' === $path && function_exists( 'shell_exec' ) && ! in_array( 'shell_exec', $disabled, true ) ) {
					$lookup = 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) ? 'where zstd 2>nul' : 'which zstd 2>/dev/null';
					$found  = (string) @shell_exec( $lookup ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
					$lines  = preg_split( '/\R/', trim( $found ) );
					$first  = trim( (string) ( $lines[0] ?? '' ) );

					if ( '' !== $first && @is_file( $first ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
						$path = $first;
					}
				}
			}
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filter the zstd binary used to unpack a Zstandard backup before a restore.
			 *
			 * @param string $path Absolute path found on this server, or ''.
			 */
			$path = (string) apply_filters( 'backupease_restore_zstd_binary', $path );
		}

		return ( '' !== $path && @is_file( $path ) ) ? $path : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * Open a plain tar for listing or reading.
	 *
	 * @param string $file Absolute path to a plain tar.
	 *
	 * @return true|WP_Error
	 */
	public function open( string $file ) {
		$handle = is_readable( $file ) ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return new WP_Error( 'tar_unreadable', __( 'The files archive for this backup could not be opened. It may be incomplete.', 'backupease' ) );
		}

		$this->handle   = $handle;
		$this->size     = (int) filesize( $file );
		$this->position = 0;
		$this->error    = null;

		return true;
	}

	/**
	 * Close the archive.
	 *
	 * @return void
	 */
	public function close(): void {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		$this->handle = null;
	}

	/**
	 * Go back to the first entry.
	 *
	 * @return void
	 */
	public function rewind(): void {
		$this->position = 0;
		$this->error    = null;
	}

	/**
	 * The problem that ended the walk early, or null when it ended at the archive's end.
	 *
	 * @return WP_Error|null
	 */
	public function get_error(): ?WP_Error {
		return $this->error;
	}

	/**
	 * Read the next file or folder entry.
	 *
	 * Links, devices and the long-name headers that describe the next entry are read
	 * past, not returned.
	 *
	 * @return array|null {
	 *     @type string $name   Path inside the archive, with a trailing slash for a folder.
	 *     @type int    $offset Byte offset of the entry's data.
	 *     @type int    $size   Bytes of data.
	 *     @type bool   $dir    Whether it is a folder.
	 * } Null at the end of the archive or on a problem, which get_error() then explains.
	 */
	public function next_entry(): ?array {
		if ( ! is_resource( $this->handle ) ) {
			return null;
		}

		$long_name = '';
		$pax       = [];

		while ( $this->position + self::BLOCK <= $this->size ) {
			fseek( $this->handle, $this->position );

			$header = fread( $this->handle, self::BLOCK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $header || self::BLOCK !== strlen( $header ) ) {
				break;
			}

			if ( '' === trim( $header, "\0" ) ) {
				return null;
			}

			if ( ! self::checksum_matches( $header ) ) {
				$this->error = new WP_Error( 'tar_corrupt', __( 'The files archive for this backup is damaged and cannot be read.', 'backupease' ) );

				return null;
			}

			$type = $header[156];
			$size = self::read_number( substr( $header, 124, 12 ) );
			$data = $this->position + self::BLOCK;

			if ( isset( $pax['size'] ) ) {
				$size = (int) $pax['size'];
			}

			$carries_data = in_array( $type, [ '0', "\0", '7', 'L', 'K', 'x', 'g', 'X' ], true );
			$span         = $carries_data ? (int) ( ceil( $size / self::BLOCK ) * self::BLOCK ) : 0;

			if ( $carries_data && $data + $size > $this->size ) {
				$this->error = new WP_Error( 'tar_truncated', __( 'The files archive for this backup is incomplete and cannot be read.', 'backupease' ) );

				return null;
			}

			$this->position = $data + $span;

			if ( 'L' === $type ) {
				fseek( $this->handle, $data );
				$long_name = rtrim( (string) fread( $this->handle, $size ), "\0" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

				continue;
			}

			if ( 'x' === $type ) {
				fseek( $this->handle, $data );
				$pax = array_merge( $pax, self::parse_pax( (string) fread( $this->handle, $size ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

				continue;
			}

			if ( in_array( $type, [ 'K', 'g', 'X' ], true ) ) {
				continue;
			}

			$name = '' !== $long_name ? $long_name : ( $pax['path'] ?? self::read_name( $header ) );

			$long_name = '';
			$pax       = [];

			$is_dir  = '5' === $type;
			$is_file = in_array( $type, [ '0', "\0", '7' ], true );

			if ( ! $is_dir && ! $is_file ) {
				continue;
			}

			$name = self::clean_name( $name );

			if ( '' === $name ) {
				continue;
			}

			if ( $is_dir && '/' !== substr( $name, -1 ) ) {
				$name .= '/';
			}

			return [
				'name'   => $name,
				'offset' => $data,
				'size'   => $is_dir ? 0 : $size,
				'dir'    => $is_dir,
			];
		}

		return null;
	}

	/**
	 * Position the handle at one entry's data and return it for reading.
	 *
	 * The handle is shared, so the caller reads from it and never closes it.
	 *
	 * @param int $offset Byte offset from next_entry().
	 *
	 * @return resource|false
	 */
	public function open_entry( int $offset ) {
		if ( ! is_resource( $this->handle ) || $offset < 0 || 0 !== fseek( $this->handle, $offset ) ) {
			return false;
		}

		return $this->handle;
	}

	/**
	 * Whether a header block's stored checksum is the right one.
	 *
	 * @param string $header 512-byte header.
	 *
	 * @return bool
	 */
	private static function checksum_matches( string $header ): bool {
		$stored = octdec( trim( substr( $header, 148, 8 ), "\0 " ) );
		$sum    = array_sum( unpack( 'C*', substr( $header, 0, 148 ) ) ) + 256 + array_sum( unpack( 'C*', substr( $header, 156 ) ) );

		return (int) $stored === (int) $sum;
	}

	/**
	 * A number from a header field, in octal or the base-256 form used for huge values.
	 *
	 * @param string $field Raw field bytes.
	 *
	 * @return int
	 */
	private static function read_number( string $field ): int {
		if ( '' !== $field && ( ord( $field[0] ) & 0x80 ) ) {
			$value = ord( $field[0] ) & 0x7F;

			for ( $i = 1, $length = strlen( $field ); $i < $length; $i++ ) {
				$value = ( $value << 8 ) | ord( $field[ $i ] );
			}

			return $value;
		}

		$text = trim( $field, "\0 " );

		return '' === $text ? 0 : (int) octdec( $text );
	}

	/**
	 * The path in a ustar header, with its prefix when it has one.
	 *
	 * @param string $header 512-byte header.
	 *
	 * @return string
	 */
	private static function read_name( string $header ): string {
		$name = rtrim( substr( $header, 0, 100 ), "\0" );

		if ( "ustar\0" === substr( $header, 257, 6 ) ) {
			$prefix = rtrim( substr( $header, 345, 155 ), "\0" );

			if ( '' !== $prefix ) {
				$name = $prefix . '/' . $name;
			}
		}

		return $name;
	}

	/**
	 * Read the key=value records of a pax extended header.
	 *
	 * @param string $data Header data.
	 *
	 * @return array
	 */
	private static function parse_pax( string $data ): array {
		$records = [];
		$offset  = 0;
		$length  = strlen( $data );

		while ( $offset < $length ) {
			$space = strpos( $data, ' ', $offset );

			if ( false === $space ) {
				break;
			}

			$record_length = (int) substr( $data, $offset, $space - $offset );

			if ( $record_length <= 0 ) {
				break;
			}

			$record = substr( $data, $space + 1, $record_length - ( $space - $offset ) - 2 );
			$equals = strpos( $record, '=' );

			if ( false !== $equals ) {
				$records[ substr( $record, 0, $equals ) ] = substr( $record, $equals + 1 );
			}

			$offset += $record_length;
		}

		return $records;
	}

	/**
	 * A path as the restore expects it: nothing before the first folder.
	 *
	 * @param string $name Path from the archive.
	 *
	 * @return string
	 */
	private static function clean_name( string $name ): string {
		while ( 0 === strpos( $name, './' ) ) {
			$name = substr( $name, 2 );
		}

		return ( '.' === $name || './' === $name ) ? '' : $name;
	}
}
