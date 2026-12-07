<?php
namespace BackupEase\Restore;

use BackupEase\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * RestoreGuard Class
 *
 * Keeps BackupEase's own restore requests alive while the file phase rewrites the
 * plugin directories underneath them.
 *
 * A restore replaces plugin files in place, so for the length of that phase a plugin
 * folder on disk is a mixture of old and new files. Any request that boots WordPress
 * in that window can autoload a class whose interface has not been written yet and
 * die with an uncaught fatal. The requests that matter here are BackupEase's own: the
 * status poll the browser runs every few seconds, the loopback driver that carries the
 * restore forward, and the browser's manual nudge. Losing the poll blanks the progress
 * UI, and losing the driver stalls the restore until the cron watchdog picks it up.
 *
 * The fix is a temporary must-use plugin. Must-use plugins load before regular ones,
 * so it can filter `active_plugins` down to BackupEase alone for those three requests
 * and let the rest of the site load normally. It is written when the file phase starts
 * and removed when the run ends, and it carries its own expiry so a restore that dies
 * without cleaning up cannot leave the site permanently altered.
 */
final class RestoreGuard {

	/**
	 * File name of the must-use plugin, inside WPMU_PLUGIN_DIR.
	 */
	private const GUARD_FILE = 'backupease-restore-guard.php';

	/**
	 * Seconds after which the guard stops acting regardless of cleanup.
	 */
	private const GUARD_LIFETIME = 3600;

	/**
	 * AJAX actions the guard applies to.
	 */
	private const GUARDED_ACTIONS = [
		'backupease_restore_status',
		'backupease_drive_restore',
		'backupease_process_restore_step',
	];

	/**
	 * Site-root-relative path of the guard, for the restore's own skip list.
	 *
	 * @return string Relative path, or empty string when mu-plugins sit outside wp-content.
	 */
	public static function get_relative_path(): string {
		if ( ! defined( 'WPMU_PLUGIN_DIR' ) || ! defined( 'ABSPATH' ) ) {
			return '';
		}

		$dir  = wp_normalize_path( WPMU_PLUGIN_DIR );
		$root = wp_normalize_path( ABSPATH );

		if ( 0 !== strpos( $dir, $root ) ) {
			return '';
		}

		return ltrim( substr( $dir, strlen( $root ) ), '/' ) . '/' . self::GUARD_FILE;
	}

	/**
	 * Write the must-use plugin.
	 *
	 * Best effort: a site whose mu-plugins directory cannot be created keeps the
	 * behaviour it has today rather than failing the restore over it.
	 *
	 * @return bool True when the guard is in place.
	 */
	public static function install(): bool {
		if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
			return false;
		}

		$dir = wp_normalize_path( WPMU_PLUGIN_DIR );

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			Logger::warning( 'Restore guard could not be installed: ' . $dir . ' is not writable. Concurrent requests may fail while files are restored.' );

			return false;
		}

		$written = file_put_contents( $dir . '/' . self::GUARD_FILE, self::build_source() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( false === $written ) {
			Logger::warning( 'Restore guard could not be written. Concurrent requests may fail while files are restored.' );

			return false;
		}

		Logger::info( 'Restore guard installed for the file phase.' );

		return true;
	}

	/**
	 * Remove the must-use plugin.
	 *
	 * @return void
	 */
	public static function remove(): void {
		if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
			return;
		}

		$path = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/' . self::GUARD_FILE;

		if ( ! file_exists( $path ) ) {
			return;
		}

		if ( unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			Logger::info( 'Restore guard removed.' );

			return;
		}

		Logger::warning( 'Restore guard could not be removed: ' . $path . '. It stops acting on its own within an hour.' );
	}

	/**
	 * Build the guard's source.
	 *
	 * The expiry and the action list are baked in as literals so the guard needs to
	 * read nothing at request time - it runs before the rest of WordPress exists and
	 * has to be cheap and self-contained.
	 *
	 * @return string PHP source for the must-use plugin.
	 */
	private static function build_source(): string {
		$expires = time() + self::GUARD_LIFETIME;
		$actions = "'" . implode( "', '", self::GUARDED_ACTIONS ) . "'";

		$lines = [
			'<?php',
			'/**',
			' * Plugin Name: BackupEase Restore Guard',
			' * Description: Temporary. Loads only BackupEase for its own restore requests while a restore rewrites plugin files. Removed automatically when the restore ends.',
			' */',
			'',
			"defined( 'ABSPATH' ) || exit;",
			'',
			'if ( time() > ' . $expires . ' ) {',
			"\treturn;",
			'}',
			'',
			"if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) {",
			"\treturn;",
			'}',
			'',
			'// phpcs:ignore WordPress.Security.NonceVerification.Recommended',
			"if ( ! isset( \$_REQUEST['action'] ) || ! in_array( \$_REQUEST['action'], [ " . $actions . ' ], true ) ) {',
			"\treturn;",
			'}',
			'',
			'/**',
			' * Drop every plugin except BackupEase from the list WordPress is about to load.',
			' *',
			' * @param mixed $plugins Stored active_plugins value.',
			' *',
			' * @return mixed Filtered list.',
			' */',
			'function backupease_restore_guard_filter_plugins( $plugins ) {',
			"\tif ( ! is_array( \$plugins ) ) {",
			"\t\treturn \$plugins;",
			"\t}",
			'',
			"\t\$keep = [];",
			'',
			"\tforeach ( \$plugins as \$plugin ) {",
			"\t\tif ( is_string( \$plugin ) && 0 === strpos( \$plugin, 'backupease' ) ) {",
			"\t\t\t\$keep[] = \$plugin;",
			"\t\t}",
			"\t}",
			'',
			"\treturn \$keep;",
			'}',
			'',
			'/**',
			' * Stop filtering as soon as WordPress has finished including plugins.',
			' *',
			' * Leaving the filter in place would be dangerous rather than merely untidy: the',
			" * restore's own finalize step reads active_plugins and writes it back, so a filtered",
			' * read would persist the shortened list and deactivate every other plugin on the site.',
			' *',
			' * @return void',
			' */',
			'function backupease_restore_guard_stand_down() {',
			"\tremove_filter( 'option_active_plugins', 'backupease_restore_guard_filter_plugins' );",
			'}',
			'',
			"add_filter( 'option_active_plugins', 'backupease_restore_guard_filter_plugins' );",
			"add_action( 'plugins_loaded', 'backupease_restore_guard_stand_down', -9999 );",
			'',
		];

		return implode( "\n", $lines );
	}
}
