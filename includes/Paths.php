<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Paths Class
 *
 * Centralizes all filesystem path and URL resolution for the plugin.
 *
 * All writable directories used by the plugin live under the WordPress
 * uploads directory (wp_upload_dir()['basedir'] . '/backupease/'), in
 * compliance with the WordPress.org plugin guidelines which require
 * plugins to write only inside the uploads directory.
 *
 * Read-only references to the WordPress installation root (the directory
 * being backed up) and the wp-content directory (scanned to populate
 * exclusion candidates) are also funnelled through this class so that
 * the rest of the codebase never references the WordPress core constants
 * directly.
 */
final class Paths {

	/**
	 * Get the BackupEase base directory inside the uploads folder.
	 *
	 * Returns an array with both the absolute path ('basedir') and the
	 * public URL ('baseurl') of <uploads>/backupease/.
	 *
	 * @return array {
	 *     @type string $basedir Absolute path, no trailing slash.
	 *     @type string $baseurl Public URL, no trailing slash.
	 * }
	 */
	public static function get_base_dir(): array {
		$uploads = wp_upload_dir( null, false );

		return [
			'basedir' => untrailingslashit( $uploads['basedir'] ) . '/backupease',
			'baseurl' => untrailingslashit( $uploads['baseurl'] ) . '/backupease',
		];
	}

	/**
	 * Absolute path to the staging directory used for in-progress backups.
	 *
	 * @return string Absolute path, no trailing slash.
	 */
	public static function get_staging_dir(): string {
		return self::get_base_dir()['basedir'] . '/staging';
	}

	/**
	 * Absolute path to the web-accessible downloads directory.
	 *
	 * Holds short-lived hard/symlinks to completed backup files that the
	 * web server serves directly (bypassing PHP timeouts on multi-GB files).
	 *
	 * @return string Absolute path, no trailing slash.
	 */
	public static function get_downloads_dir(): string {
		return self::get_base_dir()['basedir'] . '/downloads';
	}

	/**
	 * Public URL of the downloads directory.
	 *
	 * @return string URL, no trailing slash.
	 */
	public static function get_downloads_url(): string {
		return self::get_base_dir()['baseurl'] . '/downloads';
	}

	/**
	 * Absolute path to the WordPress installation root — the directory
	 * tree that BackupEase backs up.
	 *
	 * Prefers get_home_path() (loaded from wp-admin/includes/file.php)
	 * because it returns the public-facing site root, which is what users
	 * expect to be backed up. Falls back to ABSPATH (which is the only
	 * value available before wp-admin is loaded, e.g. during WP-CLI runs
	 * or early front-end hooks) so that this helper is always safe to
	 * call from any context.
	 *
	 * @return string Absolute path WITH trailing slash, matching the
	 *                conventions of ABSPATH and get_home_path().
	 */
	public static function get_site_root(): string {
		if ( ! function_exists( 'get_home_path' ) && is_admin() ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}

		if ( function_exists( 'get_home_path' ) ) {
			$home = get_home_path();
			if ( ! empty( $home ) && '/' !== $home ) {
				return $home;
			}
		}

		// Fallback: ABSPATH is the only canonical reference to the WP root
		// available outside of admin context (e.g. WP-CLI, REST, cron).
		return ABSPATH; // phpcs:ignore WordPress.PHP.DiscouragedConstants
	}

	/**
	 * Absolute path to the wp-content directory.
	 *
	 * Used when scanning for top-level directories to suggest as backup
	 * exclusions. There is no public WordPress function that returns this
	 * path, so we derive it from the uploads basedir (uploads is always
	 * a child of wp-content by default) and fall back to WP_CONTENT_DIR.
	 *
	 * @return string Absolute path, no trailing slash.
	 */
	public static function get_content_dir(): string {
		$uploads = wp_upload_dir( null, false );

		if ( ! empty( $uploads['basedir'] ) ) {
			$parent = dirname( $uploads['basedir'] );
			if ( $parent && is_dir( $parent ) ) {
				return untrailingslashit( $parent );
			}
		}

		return untrailingslashit( WP_CONTENT_DIR ); // phpcs:ignore WordPress.PHP.DiscouragedConstants
	}

	/**
	 * Normalize a path relative to the WordPress site root.
	 *
	 * @param string $absolute_path Absolute filesystem path.
	 *
	 * @return string Path relative to the site root, without leading slash.
	 */
	public static function relative_to_site_root( string $absolute_path ): string {
		$root          = self::get_site_root();
		$relative_path = str_replace( $root, '', $absolute_path );

		return ltrim( $relative_path, '/\\' );
	}
}
