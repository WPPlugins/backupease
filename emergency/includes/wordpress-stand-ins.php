<?php
/**
 * Plain PHP stand-ins for the WordPress functions the shared restore classes call.
 *
 * Loaded only by the emergency restore page, which runs without WordPress. Never
 * loaded inside WordPress.
 *
 * The functions are declared in the BackupEase\Restore namespace rather than
 * globally. An unqualified call inside SqlImporter or FileRestorer looks in that
 * namespace first and only then falls back to the global function, so the classes
 * pick these up here and WordPress's own everywhere else, without either class
 * changing and without this file defining a single WordPress function name.
 *
 * WP_Error is the exception: the classes import it by name, and class names do not
 * fall back, so wp-error.php declares a minimal one globally.
 *
 * @package BackupEase
 */

namespace BackupEase\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Translations for the emergency page, msgid => translation.
 *
 * @param array|null $messages Messages to keep, or null to read them back.
 *
 * @return array
 */
function emergency_translations( ?array $messages = null ): array {
	static $current = [];

	if ( null !== $messages ) {
		$current = $messages;
	}

	return $current;
}

/**
 * Translate a string from the emergency page's own translations.
 *
 * @param string $text   Text to translate.
 * @param string $domain Text domain, ignored: only BackupEase strings pass through here.
 *
 * @return string
 */
function __( $text, $domain = 'default' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as the function it stands in for.
	$messages = emergency_translations();

	return isset( $messages[ $text ] ) && '' !== $messages[ $text ] ? (string) $messages[ $text ] : (string) $text;
}

/**
 * Whether a value is an error object.
 *
 * @param mixed $thing Value to check.
 *
 * @return bool
 */
function is_wp_error( $thing ): bool {
	return $thing instanceof \WP_Error;
}

/**
 * Escape a value for use in a query, against the open standalone connection.
 *
 * @param string $data Value to escape.
 *
 * @return string
 *
 * @throws \RuntimeException When there is no connection to escape against.
 */
function esc_sql( $data ): string {
	$database = StandaloneDatabase::current();

	if ( null === $database ) {
		throw new \RuntimeException( 'No database connection to escape against.' );
	}

	return $database->escape( (string) $data );
}

/**
 * Normalize a filesystem path, as WordPress does.
 *
 * Forward slashes, repeated slashes collapsed, Windows drive letter upper case,
 * stream wrappers left alone.
 *
 * @param string $path Path to normalize.
 *
 * @return string
 */
function wp_normalize_path( $path ): string {
	$path    = (string) $path;
	$wrapper = '';

	$scheme_end = strpos( $path, '://' );

	if ( false !== $scheme_end && in_array( substr( $path, 0, $scheme_end ), stream_get_wrappers(), true ) ) {
		$wrapper = substr( $path, 0, $scheme_end + 3 );
		$path    = substr( $path, $scheme_end + 3 );
	}

	$path = str_replace( '\\', '/', $path );
	$path = (string) preg_replace( '|(?<=.)/+|', '/', $path );

	if ( ':' === substr( $path, 1, 1 ) ) {
		$path = ucfirst( $path );
	}

	return $wrapper . $path;
}

/**
 * Remove trailing forward and back slashes.
 *
 * @param string $value Path or URL.
 *
 * @return string
 */
function untrailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' );
}

/**
 * Make sure a value ends in exactly one forward slash.
 *
 * @param string $value Path or URL.
 *
 * @return string
 */
function trailingslashit( $value ): string {
	return untrailingslashit( $value ) . '/';
}

/**
 * Create a directory and any missing parents, as WordPress does.
 *
 * New folders take the permissions of the nearest existing parent, and a path
 * climbing out with .. is refused.
 *
 * @param string $target Absolute path.
 *
 * @return bool True when the directory exists afterwards.
 */
function wp_mkdir_p( $target ): bool {
	$target = rtrim( str_replace( '//', '/', (string) $target ), '/' );

	if ( '' === $target ) {
		$target = '/';
	}

	if ( file_exists( $target ) ) {
		return is_dir( $target );
	}

	if ( false !== strpos( $target, '../' ) || false !== strpos( $target, '..' . DIRECTORY_SEPARATOR ) ) {
		return false;
	}

	$parent = dirname( $target );

	while ( '.' !== $parent && ! is_dir( $parent ) && dirname( $parent ) !== $parent ) {
		$parent = dirname( $parent );
	}

	$stat  = @stat( $parent ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Same as core: an unreadable parent falls back to 0777 less the umask.
	$perms = $stat ? $stat['mode'] & 0007777 : 0777;

	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Same as core: a failure is reported by the return value.
	if ( ! @mkdir( $target, $perms, true ) ) {
		return false;
	}

	if ( ( $perms & ~umask() ) !== $perms ) {
		$folders = explode( '/', substr( $target, strlen( $parent ) + 1 ) );

		for ( $i = 1, $count = count( $folders ); $i <= $count; $i++ ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			chmod( $parent . '/' . implode( '/', array_slice( $folders, 0, $i ) ), $perms );
		}
	}

	return true;
}

/**
 * Delete a file.
 *
 * @param string $file Absolute path.
 *
 * @return bool True when the file was removed.
 */
function wp_delete_file( $file ): bool {
	$file = (string) $file;

	if ( '' === $file ) {
		return false;
	}

	return @unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Same as core: a file already gone is not an error.
}
