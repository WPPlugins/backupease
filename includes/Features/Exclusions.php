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
	 * Computed at runtime because the staging directory location is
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
			Paths::relative_to_site_root( Paths::get_staging_dir() ),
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
		// No hooks needed - this is a utility class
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

		// Ensure exclusions is an array
		if ( ! is_array( $exclusions ) ) {
			$exclusions = [];
		}

		// Add defaults if requested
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
		// Validate path
		$validated = $this->validate_exclusion( $path );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		// Normalize to the same slash-trimmed form validation checks, so stored
		// values match the relative-path comparisons used at backup time.
		$path = trim( $path, '/\\' );

		// Get current exclusions
		$exclusions = $this->get_exclusions( false );

		// Check if already excluded
		if ( in_array( $path, $exclusions, true ) ) {
			return new WP_Error( 'duplicate', esc_html__( 'Path is already excluded', 'backupease' ) );
		}

		// Add to exclusions
		$exclusions[] = $path;

		// Save settings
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
		// Get current exclusions
		$exclusions = $this->get_exclusions( false );

		// Find and remove the path
		$key = array_search( $path, $exclusions, true );
		if ( false === $key ) {
			return false;
		}

		unset( $exclusions[ $key ] );

		// Save settings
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
		// Normalize path to relative
		$relative_path = Paths::relative_to_site_root( $path );

		// Get exclusions
		$exclusions = $this->get_exclusions();

		// Check exact match
		if ( in_array( $relative_path, $exclusions, true ) ) {
			return true;
		}

		// Check if path is within an excluded directory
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
		// Remove leading/trailing slashes
		$path = trim( $path, '/\\' );

		// Check if empty
		if ( empty( $path ) ) {
			return new WP_Error( 'empty', esc_html__( 'Exclusion path cannot be empty', 'backupease' ) );
		}

		// Check for directory traversal attempts
		if ( false !== strpos( $path, '..' ) ) {
			return new WP_Error( 'traversal', esc_html__( 'Invalid path: directory traversal not allowed', 'backupease' ) );
		}

		// Check if path is absolute (should be relative)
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
		// Validate all paths and normalize to the slash-trimmed storage form.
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

		return update_option( 'backupease_settings', $settings );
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
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Throttle the wp-content scan to once per hour. This hook fires on every
		// admin_init; without the guard it would scandir() wp-content on every
		// admin page load. Set before scanning so an early return (no dirs found)
		// still suppresses re-scanning for the hour.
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
		
		// Dirs previously auto-detected (used to respect user removals).
		$tracked = get_option( self::AUTO_EXCLUDED_DIRS_OPTION, [] );
		if ( ! is_array( $tracked ) ) {
			$tracked = [];
		}
		
		// Current user-saved exclusions (not merged with hard-coded defaults).
		$settings   = Plugin::get_settings();
		$exclusions = $settings['exclusions'] ?? [];
		if ( ! is_array( $exclusions ) ) {
			$exclusions = [];
		}
		
		$exclusions_changed = false;
		$tracking_changed   = false;
		
		foreach ( $detected as $dir ) {
			if ( in_array( $dir, $exclusions, true ) ) {
				// Already excluded - ensure it is recorded in the tracking list.
				if ( ! in_array( $dir, $tracked, true ) ) {
					$tracked[]        = $dir;
					$tracking_changed = true;
				}
				continue;
			}
			
			// Previously tracked but no longer in exclusions: user removed it - respect that.
			if ( in_array( $dir, $tracked, true ) ) {
				continue;
			}
			
			// First time seeing this dir: add it to exclusions and tracking.
			$exclusions[]       = $dir;
			$tracked[]          = $dir;
			$exclusions_changed = true;
			$tracking_changed   = true;
		}
		
		if ( $exclusions_changed ) {
			$settings['exclusions'] = array_values( array_unique( $exclusions ) );
			update_option( 'backupease_settings', $settings );
		}
		
		if ( $tracking_changed ) {
			update_option( self::AUTO_EXCLUDED_DIRS_OPTION, array_values( array_unique( $tracked ) ) );
		}
	}
}