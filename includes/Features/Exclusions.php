<?php
namespace BackupEase\Features;

use BackupEase\Paths;
use BackupEase\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Exclusions Feature Class - Singleton Pattern
 * Manages file and folder exclusions for backups
 */
final class Exclusions {
	private static ?Exclusions $instance = null;

	/**
	 * Default exclusions that should always be excluded.
	 *
	 * Computed at runtime because the plugin's base directory location is
	 * derived from the uploads directory via Paths and cannot be a
	 * class constant.
	 *
	 * Exposed as `public static` so it can be called both internally
	 * via `self::get_default_exclusions()` and externally via
	 * `Exclusions::get_instance()->get_default_exclusions()`.
	 *
	 * @return array
	 */
	public static function get_default_exclusions(): array {
		return [
			'wp-content/cache',
			Paths::relative_to_site_root( Paths::get_base_dir()['basedir'] ),
		];
	}

	/**
	 * Option key for tracking auto-added backup directory exclusions.
	 */
	private const AUTO_EXCLUDED_DIRS_OPTION = 'backupease_auto_excluded_dirs';

	/**
	 * Prevents cloning of the singleton instance
	 *
	 * @return void
	 */
	public function __clone() {
		_doing_it_wrong( __FUNCTION__, esc_html__( 'Something went wrong.', 'backupease' ), esc_html( BACKUPEASE_VERSION ) );
	}

	/**
	 * Prevents unserializing of the singleton instance
	 *
	 * @return void
	 */
	public function __wakeup() {
		_doing_it_wrong( __FUNCTION__, esc_html__( 'Something went wrong.', 'backupease' ), esc_html( BACKUPEASE_VERSION ) );
	}

	/**
	 * Private constructor to enforce singleton pattern
	 */
	private function __construct() {
	}

	/**
	 * Get singleton instance
	 *
	 * @return Exclusions
	 */
	public static function get_instance(): Exclusions {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Get current exclusions list
	 *
	 * @param bool $include_defaults Whether to include default exclusions
	 *
	 * @return array List of excluded paths
	 */
	public function get_exclusions( bool $include_defaults = true ): array {
		$settings   = Plugin::get_settings();
		$exclusions = $settings['exclusions'] ?? [];

		if ( ! is_array( $exclusions ) ) {
			$exclusions = [];
		}

		if ( $include_defaults ) {
			$exclusions = array_unique( array_merge( self::get_default_exclusions(), $exclusions ) );
		}

		return array_values( $exclusions );
	}

	/**
	 * Add path to exclusions
	 *
	 * @param string $path Path to exclude (relative to ABSPATH)
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function add_exclusion( string $path ) {
		$validated = $this->validate_exclusion( $path );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$path = trim( $path, '/\\' );

		$exclusions = $this->get_exclusions( false );

		if ( in_array( $path, $exclusions, true ) ) {
			return new WP_Error( 'duplicate', esc_html__( 'Path is already excluded', 'backupease' ) );
		}

		$exclusions[] = $path;

		return $this->save_exclusions( $exclusions );
	}

	/**
	 * Remove path from exclusions
	 *
	 * @param string $path Path to remove from exclusions
	 *
	 * @return bool True on success, false on failure
	 */
	public function remove_exclusion( string $path ): bool {
		$exclusions = $this->get_exclusions( false );

		$key = array_search( $path, $exclusions, true );
		if ( false === $key ) {
			return false;
		}

		unset( $exclusions[ $key ] );

		return $this->save_exclusions( $exclusions );
	}

	/**
	 * Check if a path is excluded
	 *
	 * @param string $path Path to check (relative to ABSPATH or absolute)
	 *
	 * @return bool True if excluded, false otherwise
	 */
	public function is_excluded( string $path ): bool {
		$relative_path = Paths::relative_to_site_root( $path );

		$exclusions = $this->get_exclusions();

		if ( in_array( $relative_path, $exclusions, true ) ) {
			return true;
		}

		foreach ( $exclusions as $exclusion ) {
			if ( 0 === strpos( $relative_path, trailingslashit( $exclusion ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate exclusion path
	 *
	 * @param string $path Path to validate
	 *
	 * @return bool|WP_Error True if valid, WP_Error if invalid
	 */
	public function validate_exclusion( string $path ) {
		$path = trim( $path, '/\\' );

		if ( empty( $path ) ) {
			return new WP_Error( 'empty', esc_html__( 'Exclusion path cannot be empty', 'backupease' ) );
		}

		if ( false !== strpos( $path, '..' ) ) {
			return new WP_Error( 'traversal', esc_html__( 'Invalid path: directory traversal not allowed', 'backupease' ) );
		}

		if ( 0 === strpos( $path, '/' ) || 1 === strpos( $path, ':' ) ) {
			return new WP_Error( 'absolute', esc_html__( 'Path must be relative to WordPress root', 'backupease' ) );
		}

		return true;
	}

	/**
	 * Set all exclusions (replaces existing)
	 *
	 * @param array $exclusions Array of paths to exclude
	 *
	 * @return bool True on success, false on failure
	 */
	public function set_exclusions( array $exclusions ): bool {
		$normalized = [];
		foreach ( $exclusions as $path ) {
			$validated = $this->validate_exclusion( $path );
			if ( is_wp_error( $validated ) ) {
				return false;
			}
			$normalized[] = trim( $path, '/\\' );
		}

		return $this->save_exclusions( $normalized );
	}

	/**
	 * Save exclusions to settings
	 *
	 * @param array $exclusions Exclusions array
	 *
	 * @return bool True on success, false on failure
	 */
	private function save_exclusions( array $exclusions ): bool {
		$settings               = Plugin::get_settings();
		$settings['exclusions'] = array_values( array_unique( $exclusions ) );

		Plugin::save_settings( $settings );

		return true;
	}

	/**
	 * Get preset exclusion templates
	 *
	 * @return array Array of preset templates
	 */
	public function get_presets(): array {
		return [
			'minimal' => [
				'label' => esc_html__( 'Minimal (Cache & Staging Only)', 'backupease' ),
				'paths' => self::get_default_exclusions(),
			],
			'standard' => [
				'label' => esc_html__( 'Standard (Cache, Logs, Staging)', 'backupease' ),
				'paths' => array_merge(
					self::get_default_exclusions(),
					[
						'wp-content/debug.log',
						'wp-content/uploads/wc-logs',
						'wp-content/et-cache',
						'wp-content/w3tc-cache',
					]
				),
			],
			'aggressive' => [
				'label' => esc_html__( 'Aggressive (Exclude Common Plugin Caches)', 'backupease' ),
				'paths' => array_merge(
					self::get_default_exclusions(),
					[
						'wp-content/debug.log',
						'wp-content/uploads/wc-logs',
						'wp-content/et-cache',
						'wp-content/w3tc-cache',
						'wp-content/cache',
						'wp-content/object-cache.php',
						'wp-content/advanced-cache.php',
						'wp-content/uploads/cache',
						'wp-content/uploads/minify',
						'wp-content/uploads/wpo-cache',
					]
				),
			],
		];
	}

	/**
	 * Common cache, log and temp locations worth leaving out of a backup.
	 *
	 * Only paths that exist on this site and are not already always-excluded
	 * are returned, so the list shown to the admin is never padded with
	 * folders the site does not have. Paths are relative to the site root, in
	 * the same form the exclusions lists store.
	 *
	 * @return string[]
	 */
	public static function get_suggested_exclusions(): array {
		$candidates = [
			'wp-content/upgrade',
			'wp-content/debug.log',
			'wp-content/et-cache',
			'wp-content/w3tc-cache',
			'wp-content/litespeed',
			'wp-content/wflogs',
			'wp-content/uploads/wc-logs',
			'wp-content/uploads/cache',
			'wp-content/uploads/minify',
			'wp-content/uploads/wpo-cache',
			'wp-content/uploads/elementor/css',
		];

		/**
		 * Filters the list of suggested exclusion paths (relative to the site root).
		 *
		 * @param string[] $candidates Paths to check for on disk.
		 */
		$candidates = apply_filters( 'backupease_suggested_exclusions', $candidates );
		if ( ! is_array( $candidates ) ) {
			return [];
		}

		$root     = trailingslashit( Paths::get_site_root() );
		$defaults = self::get_default_exclusions();
		$found    = [];

		foreach ( $candidates as $path ) {
			if ( ! is_string( $path ) ) {
				continue;
			}
			$path = trim( $path, '/\\' );
			if ( true !== self::get_instance()->validate_exclusion( $path ) || in_array( $path, $defaults, true ) ) {
				continue;
			}
			if ( file_exists( $root . $path ) ) {
				$found[] = $path;
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Apply a preset template
	 *
	 * @param string $preset_key Preset key (minimal, standard, aggressive)
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function apply_preset( string $preset_key ) {
		$presets = $this->get_presets();

		if ( ! isset( $presets[ $preset_key ] ) ) {
			return new WP_Error( 'invalid_preset', esc_html__( 'Invalid preset key', 'backupease' ) );
		}

		return $this->set_exclusions( $presets[ $preset_key ]['paths'] );
	}
	
	/**
	 * Auto-detect and add wp-content subdirectories that look like leftover
	 * backup / migration plugin folders to the user's exclusions list.
	 *
	 * Scans wp-content for top-level directories whose name matches any of a
	 * known set of backup-tool slug substrings (case-insensitive) and adds any
	 * newly discovered ones to the user's exclusions. Detected entries are
	 * surfaced in the exclusions UI so the admin can un-exclude them if they
	 * want a full backup. Directories the user has since removed from the
	 * list are not re-added.
	 *
	 * @return void
	 */
	public function maybe_auto_add_backup_directories(): void {
		if ( ! Plugin::can_manage_backups() ) {
			return;
		}

		if ( false !== get_transient( 'backupease_auto_exclusions_checked' ) ) {
			return;
		}
		set_transient( 'backupease_auto_exclusions_checked', 1, HOUR_IN_SECONDS );

		/**
		 * Case-insensitive substrings matched against top-level wp-content
		 * directory names. Each entry targets a known backup, migration, or
		 * staging plugin that leaves heavyweight folders behind:
		 *
		 *  - backup           BackupEase, BackupBuddy / Solid Backups,
		 *                     ai1wm-backups, wpvividbackups, generic "backups"
		 *  - updraft          UpdraftPlus -> wp-content/updraft
		 *  - dup-installer    Duplicator installer leftovers
		 *  - bv-tmp           BlogVault temp / staging
		 *  - wp-time-capsule  WP Time Capsule snapshots
		 *  - wpvivid          WPvivid bare folders not caught by "backup"
		 *  - migrate          All-in-One WP Migration / generic migration dirs
		 */
		$known_patterns = [
			'backup',
			'updraft',
			'dup-installer',
			'bv-tmp',
			'wp-time-capsule',
			'wpvivid',
			'migrate',
		];
		
		$detected           = [];
		$default_exclusions = self::get_default_exclusions();
		$content_dir        = Paths::get_content_dir();
		
		if ( ! is_dir( $content_dir ) || ! is_readable( $content_dir ) ) {
			return;
		}
		
		$items = scandir( $content_dir );
		if ( ! is_array( $items ) ) {
			return;
		}
		
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			
			if ( ! is_dir( $content_dir . DIRECTORY_SEPARATOR . $item ) ) {
				continue;
			}
			
			$rel_path = 'wp-content/' . $item;
			
			if ( in_array( $rel_path, $default_exclusions, true ) ) {
				continue;
			}
			
			foreach ( $known_patterns as $pattern ) {
				if ( false !== stripos( $item, $pattern ) ) {
					$detected[] = $rel_path;
					break;
				}
			}
		}
		
		if ( empty( $detected ) ) {
			return;
		}
		
		$tracked = get_option( self::AUTO_EXCLUDED_DIRS_OPTION, [] );
		if ( ! is_array( $tracked ) ) {
			$tracked = [];
		}
		
		$settings   = Plugin::get_settings();
		$exclusions = $settings['exclusions'] ?? [];
		if ( ! is_array( $exclusions ) ) {
			$exclusions = [];
		}
		
		$exclusions_changed = false;
		$tracking_changed   = false;
		
		foreach ( $detected as $dir ) {
			if ( in_array( $dir, $exclusions, true ) ) {
				if ( ! in_array( $dir, $tracked, true ) ) {
					$tracked[]        = $dir;
					$tracking_changed = true;
				}
				continue;
			}
			
			if ( in_array( $dir, $tracked, true ) ) {
				continue;
			}
			
			$exclusions[]       = $dir;
			$tracked[]          = $dir;
			$exclusions_changed = true;
			$tracking_changed   = true;
		}
		
		if ( $exclusions_changed ) {
			$settings['exclusions'] = array_values( array_unique( $exclusions ) );

			Plugin::save_settings( $settings );
		}
		
		if ( $tracking_changed ) {
			update_option( self::AUTO_EXCLUDED_DIRS_OPTION, array_values( array_unique( $tracked ) ) );
		}
	}
}