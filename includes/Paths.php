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
	 * Option holding the per-site random suffix appended to the base directory name.
	 */
	public const DIR_SECRET_OPTION = 'backupease_dir_secret';

	/**
	 * Legacy base directory name, used before the suffix was introduced.
	 */
	public const LEGACY_DIR_NAME = 'backupease';

	/**
	 * Name of the BackupEase directory inside the uploads folder.
	 *
	 * The name carries a 32-character random suffix ("backupease-<secret>")
	 * because everything below it sits under the public uploads URL. The
	 * directory ships an Apache .htaccess that denies web access, but nginx,
	 * IIS and CDN or static handlers never read it, so on those stacks the
	 * deny is silently absent. That left the fixed-path staging/backup-state.json
	 * publicly readable, and because the state JSON records the absolute
	 * db_file and zip_file paths, a logged-out visitor could take both
	 * basenames from it and fetch the plaintext database dump and the files
	 * archive - which contains wp-config.php - without guessing anything.
	 * An unguessable directory name closes that on every server, because it
	 * does not depend on the web server honouring a config file.
	 *
	 * Falls back to the legacy name until FileHandler::maybe_randomize_base_dir()
	 * has moved the directory and stored the secret, so a request that runs
	 * before the migration still resolves to the data that exists on disk.
	 * The secret is pattern-checked rather than trusted: it becomes a path
	 * segment, so a corrupted or tampered option must never introduce traversal.
	 *
	 * @return string Directory name, no slashes.
	 */
	public static function get_base_dir_name(): string {
		$secret = get_option( self::DIR_SECRET_OPTION, '' );

		if ( ! is_string( $secret ) || 1 !== preg_match( '/^[A-Za-z0-9]{32}$/', $secret ) ) {
			return self::LEGACY_DIR_NAME;
		}

		return self::LEGACY_DIR_NAME . '-' . $secret;
	}

	/**
	 * Get the BackupEase base directory inside the uploads folder.
	 *
	 * Returns an array with both the absolute path ('basedir') and the
	 * public URL ('baseurl') of <uploads>/backupease-<secret>/.
	 *
	 * The path is normalized to forward slashes. This is load-bearing on
	 * Windows, where the uploads basedir inherits ABSPATH's backslashes: every
	 * backup file path is built from this directory and ends up in post meta,
	 * and update_post_meta() runs wp_unslash() on its value, which strips the
	 * backslashes and silently corrupts every stored file reference. The URL is
	 * left alone - it is a URL, not a path.
	 *
	 * @return array {
	 *     @type string $basedir Absolute path, forward slashes, no trailing slash.
	 *     @type string $baseurl Public URL, no trailing slash.
	 * }
	 */
	public static function get_base_dir(): array {
		$uploads  = wp_upload_dir( null, false );
		$dir_name = self::get_base_dir_name();

		return [
			'basedir' => wp_normalize_path( untrailingslashit( $uploads['basedir'] ) . '/' . $dir_name ),
			'baseurl' => untrailingslashit( $uploads['baseurl'] ) . '/' . $dir_name,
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
	 * Resolve a backup file path read from post meta against the staging
	 * directory of the environment currently executing.
	 *
	 * Backup file paths are persisted as absolute paths at backup-creation
	 * time. If a site is cloned/migrated to a different absolute path (e.g. a
	 * staging subdomain promoted to production), the stored path no longer
	 * matches the current environment and calling file_exists() on it
	 * directly can trip open_basedir. Re-anchor any path that isn't already
	 * inside the current staging directory, by filename.
	 *
	 * Both sides of the prefix check are normalized to forward slashes.
	 * Normalizing only the stored path (as this did) made the check dead code on
	 * Windows, where the staging dir carried backslashes and could never be a
	 * prefix of anything - every path fell through to the basename re-anchor.
	 *
	 * @param string $stored_path Absolute path as read from post meta.
	 *
	 * @return string Absolute path usable in the current environment, forward
	 *                slashes, or '' if $stored_path is empty.
	 */
	public static function resolve_backup_file_path( string $stored_path ): string {
		if ( '' === $stored_path ) {
			return '';
		}

		$staging_dir = wp_normalize_path( trailingslashit( self::get_staging_dir() ) );
		$normalized  = wp_normalize_path( $stored_path );

		if ( 0 === strpos( $normalized, $staging_dir ) ) {
			return $normalized;
		}

		return $staging_dir . wp_basename( $stored_path );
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
	 * Absolute path to the WordPress installation root - the directory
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
	 * URL-safe slug of the site's host, for embedding in backup filenames.
	 *
	 * Example: https://tests.odedta.com/ becomes "tests-odedta-com". Lets a
	 * downloaded backup file be traced back to the site it came from. Falls
	 * back to "site" if the host cannot be resolved.
	 *
	 * @return string Lowercase, hyphenated, filesystem-safe host slug.
	 */
	public static function get_domain_slug(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$slug = $host ? sanitize_title( $host ) : '';

		return '' !== $slug ? $slug : 'site';
	}

	/**
	 * Normalize a path relative to the WordPress site root.
	 *
	 * Resilient against hosts where get_home_path() resolves through a
	 * different symlink (or a home/siteurl split) than the uploads basedir,
	 * which would otherwise leave the "relative" path fully absolute.
	 *
	 * @param string $absolute_path Absolute filesystem path.
	 *
	 * @return string Path relative to the site root, without leading slash.
	 */
	public static function relative_to_site_root( string $absolute_path ): string {
		// Force forward slashes and drop any trailing slash so prefix checks
		// behave identically on every OS and regardless of how the path was
		// produced (get_home_path() forces '/'; callers may pass mixed slashes).
		$normalize = static function ( string $path ): string {
			return rtrim( str_replace( '\\', '/', $path ), '/' );
		};

		$target = $normalize( $absolute_path );

		// Test every known site-root reference and use the first that is an
		// actual prefix of the target. A single reference is not reliable: the
		// home path and the uploads basedir can resolve through different
		// symlinks, so str_replace against one of them may strip nothing.
		$candidates = [ self::get_site_root(), ABSPATH ]; // phpcs:ignore WordPress.PHP.DiscouragedConstants

		foreach ( $candidates as $root ) {
			$root = $normalize( $root );

			if ( '' === $root ) {
				continue;
			}

			if ( $target === $root ) {
				return '';
			}

			if ( 0 === strpos( $target, $root . '/' ) ) {
				return ltrim( substr( $target, strlen( $root ) ), '/' );
			}
		}

		// Fallback: if no root matched but the path lives under wp-content
		// (true for the uploads basedir and every exclusion candidate),
		// collapse to a wp-content-relative path instead of returning an
		// absolute one.
		$pos = strpos( $target, '/wp-content/' );
		if ( false !== $pos ) {
			return ltrim( substr( $target, $pos + 1 ), '/' );
		}

		// Nothing matched - strip the leading slash rather than emit a
		// half-mangled value.
		return ltrim( $target, '/' );
	}
}