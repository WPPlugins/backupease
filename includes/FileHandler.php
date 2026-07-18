<?php
namespace BackupEase;

use WP_Error;
use WP_Filesystem_Base;

defined( 'ABSPATH' ) || exit;

/**
 * FileHandler Class
 * Central file operations manager using WP_Filesystem API
 * Handles staging directory, disk operations, and file cleanup
 */
final class FileHandler {
	private static ?FileHandler $instance = null;
	private ?WP_Filesystem_Base $filesystem = null;
	
	/**
	 * Private constructor
	 */
	private function __construct() {
	}
	
	/**
	 * Get singleton instance
	 *
	 * @return self
	 */
	public static function get_instance(): FileHandler {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		
		return self::$instance;
	}
	
	/**
	 * Initialize WordPress Filesystem API
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function init_filesystem() {
		if ( null !== $this->filesystem ) {
			return true;
		}
		
		global $wp_filesystem;
		
		// Load the filesystem API if not already loaded
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		
		// Try to initialize with direct method first
		$credentials = request_filesystem_credentials( '', '', false, false, null );
		
		// Initialize WP_Filesystem
		if ( ! WP_Filesystem( $credentials ) ) {
			return new WP_Error(
				'filesystem_init_failed',
				__( 'Unable to initialize WordPress Filesystem API. Please check file permissions.', 'backupease' )
			);
		}
		
		// Check if filesystem is available
		if ( ! is_object( $wp_filesystem ) ) {
			return new WP_Error(
				'filesystem_unavailable',
				__( 'WordPress Filesystem API is not available.', 'backupease' )
			);
		}
		
		$this->filesystem = $wp_filesystem;
		
		return true;
	}
	
	/**
	 * Get WP_Filesystem instance
	 *
	 * @return WP_Filesystem_Base|WP_Error Filesystem instance or error
	 */
	public function get_filesystem() {
		if ( null === $this->filesystem ) {
			$init_result = $this->init_filesystem();
			if ( is_wp_error( $init_result ) ) {
				return $init_result;
			}
		}
		
		return $this->filesystem;
	}
	
	/**
	 * Create staging directory with security files
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function create_staging_dir() {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		// Create directory if it doesn't exist
		if ( ! $fs->is_dir( Paths::get_staging_dir() ) ) {
			if ( ! $fs->mkdir( Paths::get_staging_dir(), FS_CHMOD_DIR ) ) {
				return new WP_Error(
					'mkdir_failed',
					sprintf(
					/* translators: %s: directory path */
						__( 'Failed to create staging directory: %s', 'backupease' ),
						Paths::get_staging_dir()
					)
				);
			}
		}
		
		// Create .htaccess to block web access
		$htaccess_file    = Paths::get_staging_dir() . '/.htaccess';
		$htaccess_content = "# BackupEase Staging Directory - No Web Access\n";
		$htaccess_content .= "Options -Indexes\n";
		$htaccess_content .= "<IfModule mod_authz_core.c>\n";
		$htaccess_content .= "    Require all denied\n";
		$htaccess_content .= "</IfModule>\n";
		$htaccess_content .= "<IfModule !mod_authz_core.c>\n";
		$htaccess_content .= "    Deny from all\n";
		$htaccess_content .= "</IfModule>\n";
		
		if ( ! $fs->exists( $htaccess_file ) ) {
			$fs->put_contents( $htaccess_file, $htaccess_content, FS_CHMOD_FILE );
		}
		
		// Create index.php
		$index_file    = Paths::get_staging_dir() . '/index.php';
		$index_content = "<?php\n// Silence is golden\n";
		
		if ( ! $fs->exists( $index_file ) ) {
			$fs->put_contents( $index_file, $index_content, FS_CHMOD_FILE );
		}
		
		return true;
	}
	
	/**
	 * Create web-accessible downloads directory for direct file serving.
	 *
	 * Unlike the staging directory, this directory is intentionally web-accessible
	 * so the web server can serve backup files directly (bypassing PHP timeout).
	 * Files placed here use unguessable random tokens and are auto-cleaned.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function create_downloads_dir() {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		if ( ! $fs->is_dir( Paths::get_downloads_dir() ) ) {
			if ( ! $fs->mkdir( Paths::get_downloads_dir(), FS_CHMOD_DIR ) ) {
				return new WP_Error(
					'mkdir_failed',
					sprintf(
					/* translators: %s: directory path */
						__( 'Failed to create downloads directory: %s', 'backupease' ),
						Paths::get_downloads_dir()
					)
				);
			}
		}
		
		// .htaccess: explicitly grant access and force download headers.
		// Must include Require all granted + FollowSymLinks to override any parent deny
		// rules (e.g. blocking .sql files) and to allow symlink fallback serving.
		// Always overwrite so existing installations get the updated rules.
		$htaccess_file    = Paths::get_downloads_dir() . '/.htaccess';
		$htaccess_content = "# BackupEase Downloads - Temporary direct-access files\n";
		$htaccess_content .= "Options -Indexes +FollowSymLinks\n";
		$htaccess_content .= "<IfModule mod_authz_core.c>\n";
		$htaccess_content .= "    Require all granted\n";
		$htaccess_content .= "</IfModule>\n";
		$htaccess_content .= "<IfModule !mod_authz_core.c>\n";
		$htaccess_content .= "    Order Allow,Deny\n";
		$htaccess_content .= "    Allow from all\n";
		$htaccess_content .= "</IfModule>\n";
		$htaccess_content .= "<IfModule mod_headers.c>\n";
		$htaccess_content .= "    Header set Content-Disposition \"attachment\"\n";
		$htaccess_content .= "    Header set Content-Type \"application/octet-stream\"\n";
		$htaccess_content .= "</IfModule>\n";
		
		$fs->put_contents( $htaccess_file, $htaccess_content, FS_CHMOD_FILE );
		
		// Silence is golden
		$index_file    = Paths::get_downloads_dir() . '/index.php';
		$index_content = "<?php\n// Silence is golden\n";
		
		if ( ! $fs->exists( $index_file ) ) {
			$fs->put_contents( $index_file, $index_content, FS_CHMOD_FILE );
		}
		
		return true;
	}
	
	/**
	 * Create a temporary direct-download link for a backup file.
	 *
	 * Creates a hard link (or symlink fallback) with an unguessable token name
	 * in the web-accessible downloads directory. The web server serves the file
	 * directly, bypassing PHP streaming and its timeout constraints.
	 *
	 * @param string $file_path Absolute path to the backup file.
	 *
	 * @return string|WP_Error Direct download URL on success, WP_Error on failure.
	 */
	public function create_direct_download_link( string $file_path ) {
		if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return new WP_Error(
				'file_not_found',
				__( 'Backup file not found or not readable.', 'backupease' )
			);
		}
		
		$dir_result = $this->create_downloads_dir();
		if ( is_wp_error( $dir_result ) ) {
			return $dir_result;
		}
		
		$basename = basename( $file_path );
		
		// Check for an existing non-expired link for this file (avoids duplicates on rapid clicks)
		$existing_url = $this->find_existing_download_link( $basename );
		if ( null !== $existing_url ) {
			return $existing_url;
		}
		
		// Generate unguessable token (32 alphanumeric chars = 62^32 combinations).
		// The token is used as a subdirectory rather than a filename prefix, so
		// the served file keeps its clean name in the browser's Save dialog while
		// the URL stays unguessable.
		$token     = wp_generate_password( 32, false );
		$link_dir  = Paths::get_downloads_dir() . '/' . $token;
		$link_path = $link_dir . '/' . $basename;

		if ( ! wp_mkdir_p( $link_dir ) ) {
			return new WP_Error(
				'link_failed',
				__( 'Failed to create download directory.', 'backupease' )
			);
		}

		// Try hard link first (zero disk space, same inode). Guard with function_exists():
		// shared hosts disable link()/symlink() via disable_functions, and in PHP 8+ a
		// disabled function throws a fatal Error that @ does NOT suppress.
		$linked = false;
		if ( function_exists( 'link' ) ) {
			$linked = @\link( $file_path, $link_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		// Fall back to symlink (works cross-filesystem)
		if ( ! $linked && function_exists( 'symlink' ) ) {
			$linked = @\symlink( $file_path, $link_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		if ( ! $linked ) {
			@rmdir( $link_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			return new WP_Error(
				'link_failed',
				__( 'Failed to create download link. Both link() and symlink() are unavailable.', 'backupease' )
			);
		}

		// Store for cleanup tracking (1 hour expiry)
		set_transient( 'backupease_dl_' . $token, $link_path, HOUR_IN_SECONDS );

		return Paths::get_downloads_url() . '/' . $token . '/' . $basename;
	}
	
	/**
	 * Find an existing non-expired download link for a given backup filename.
	 *
	 * @param string $basename The backup filename to search for.
	 *
	 * @return string|null Direct download URL if found, null otherwise.
	 */
	private function find_existing_download_link( string $basename ): ?string {
		if ( ! is_dir( Paths::get_downloads_dir() ) ) {
			return null;
		}
		
		$items = @scandir( Paths::get_downloads_dir() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		if ( ! is_array( $items ) ) {
			return null;
		}

		$max_age = HOUR_IN_SECONDS;
		$now     = time();

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			// Links now live at downloads/{token}/{basename}; look one level down.
			$candidate = Paths::get_downloads_dir() . '/' . $item . '/' . $basename;
			if ( is_file( $candidate ) ) {
				$age = $now - (int) @filemtime( $candidate ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

				if ( $age < $max_age ) {
					return Paths::get_downloads_url() . '/' . $item . '/' . $basename;
				}
			}
		}

		return null;
	}
	
	/**
	 * Clean up expired download links.
	 *
	 * Removes temporary download links older than 1 hour. Uses native unlink()
	 * instead of WP_Filesystem because symlinks require native handling.
	 *
	 * @return void
	 */
	public function cleanup_download_links(): void {
		if ( ! is_dir( Paths::get_downloads_dir() ) ) {
			return;
		}
		
		$items = @scandir( Paths::get_downloads_dir() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_array( $items ) ) {
			return;
		}
		
		$max_age    = HOUR_IN_SECONDS;
		$now        = time();
		$skip_files = [ '.', '..', 'index.php', '.htaccess' ];
		
		foreach ( $items as $item ) {
			if ( in_array( $item, $skip_files, true ) ) {
				continue;
			}
			
			$item_path = Paths::get_downloads_dir() . '/' . $item;
			$age       = $now - (int) @filemtime( $item_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

			if ( $age <= $max_age ) {
				continue;
			}

			if ( is_dir( $item_path ) ) {
				// Token directory holding a single link - remove the link(s) then the dir.
				foreach ( (array) @scandir( $item_path ) as $inner ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					if ( '.' !== $inner && '..' !== $inner ) {
						@unlink( $item_path . '/' . $inner ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.unlink_unlink
					}
				}
				@rmdir( $item_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				// Legacy flat {token}-{basename} link from before the subdirectory layout.
				@unlink( $item_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}
	
	/**
	 * Clean up downloads directory.
	 *
	 * @param bool $remove_all Remove all files including the directory itself.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function cleanup_downloads_dir( bool $remove_all = false ) {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		if ( ! $fs->is_dir( Paths::get_downloads_dir() ) ) {
			return true;
		}
		
		$list = $fs->dirlist( Paths::get_downloads_dir(), false, false );
		if ( ! is_array( $list ) ) {
			return true;
		}
		
		foreach ( $list as $item ) {
			$item_path = trailingslashit( Paths::get_downloads_dir() ) . $item['name'];
			
			if ( ! $remove_all && in_array( $item['name'], [ '.htaccess', 'index.php' ], true ) ) {
				continue;
			}
			
			// Use native unlink for symlinks, WP_Filesystem for regular files
			if ( is_link( $item_path ) ) {
				@unlink( $item_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.unlink_unlink
			} elseif ( 'd' === $item['type'] ) {
				$fs->rmdir( $item_path, true );
			} else {
				$fs->delete( $item_path );
			}
		}
		
		if ( $remove_all ) {
			$fs->rmdir( Paths::get_downloads_dir(), true );
		}
		
		return true;
	}
	
	/**
	 * Get directory size recursively
	 *
	 * @param string $path      Directory path
	 * @param array  $exclusions Array of paths to exclude
	 * @param bool   $force     Force recalculation (bypass cache)
	 *
	 * @return int|WP_Error Total size in bytes or error
	 */
	public function get_directory_size( string $path, array $exclusions = [], bool $force = false ) {
		// Generate cache key based on path and exclusions
		$cache_key = 'backupease_dir_size_' . md5( $path . wp_json_encode( $exclusions ) );
		
		// Try to get from cache if not forcing recalculation
		if ( ! $force ) {
			$cached_size = get_transient( $cache_key );
			if ( false !== $cached_size ) {
				return (int) $cached_size;
			}
		}
		
		// Validate directory
		if ( ! is_dir( $path ) || ! is_readable( $path ) ) {
			return new WP_Error(
				'invalid_directory',
				sprintf(
				/* translators: %s: directory path */
					__( 'Invalid directory: %s', 'backupease' ),
					$path
				)
			);
		}
		
		// Calculate size
		$size = $this->calculate_directory_size( $path, $exclusions );
		
		// Cache for 1 hour
		set_transient( $cache_key, $size, HOUR_IN_SECONDS );
		
		return $size;
	}
	
	/**
	 * Calculate directory size recursively (optimized with native PHP)
	 *
	 * @param string $path       Directory path
	 * @param array  $exclusions Array of paths to exclude
	 *
	 * @return int Size in bytes
	 */
	private function calculate_directory_size( string $path, array $exclusions = [] ): int {
		$size = 0;
		
		// Normalize path
		$path = trailingslashit( $path );
		
		// Check if path should be excluded
		if ( $this->is_path_excluded( $path, $exclusions ) ) {
			return 0;
		}
		
		// Use native PHP scandir for better performance
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$items = @scandir( $path );
		
		if ( false === $items ) {
			return 0;
		}
		
		foreach ( $items as $item ) {
			// Skip . and ..
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			
			$item_path = $path . $item;
			
			// Check if item should be excluded
			if ( $this->is_path_excluded( $item_path, $exclusions ) ) {
				continue;
			}
			
			if ( is_dir( $item_path ) ) {
				// Recursively calculate subdirectory size
				$size += $this->calculate_directory_size( $item_path, $exclusions );
			} else {
				// Add file size using native filesize()
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$file_size = @filesize( $item_path );
				if ( false !== $file_size ) {
					$size += $file_size;
				}
			}
		}
		
		return $size;
	}
	
	/**
	 * Check if a path is excluded (optimized)
	 *
	 * @param string $path       Path to check
	 * @param array  $exclusions Array of exclusion patterns
	 *
	 * @return bool True if excluded, false otherwise
	 */
	private function is_path_excluded( string $path, array $exclusions ): bool {
		// Normalize path to relative
		$relative_path = Paths::relative_to_site_root( $path );
		
		// Check each exclusion pattern (boundary-aware: exact match or true subpath)
		$rel = untrailingslashit( $relative_path );
		foreach ( $exclusions as $exclusion ) {
			$exclusion = untrailingslashit( ltrim( $exclusion, '/\\' ) );

			if ( '' === $exclusion ) {
				continue;
			}

			if ( $rel === $exclusion || 0 === strpos( $rel, $exclusion . '/' ) ) {
				return true;
			}
		}

		return false;
	}
	
	/**
	 * Get database size
	 *
	 * @param bool $force Force recalculation (bypass cache)
	 *
	 * @return int|WP_Error Database size in bytes or error
	 */
	public function get_database_size( bool $force = false ) {
		$cache_key = 'backupease_db_size';
		
		// Try to get from cache if not forcing recalculation
		if ( ! $force ) {
			$cached_size = get_transient( $cache_key );
			if ( false !== $cached_size ) {
				return (int) $cached_size;
			}
		}
		
		global $wpdb;
		
		// Get excluded tables to calculate accurate size
		$excluded_tables = Plugin::get_settings( 'excluded_tables' );
		
		if ( ! empty( $excluded_tables ) && is_array( $excluded_tables ) ) {
			// Build WHERE clause to exclude specific tables
			$placeholders = implode( ',', array_fill( 0, count( $excluded_tables ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders contains only %s format specifiers
			$query = $wpdb->prepare(
				"SELECT SUM(data_length + index_length) as size
				FROM information_schema.TABLES
				WHERE table_schema = %s
				AND table_name NOT IN ($placeholders)",
				array_merge( [ DB_NAME ], $excluded_tables )
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			// No exclusions - get all tables
			$query = $wpdb->prepare(
				'SELECT SUM(data_length + index_length) as size FROM information_schema.TABLES WHERE table_schema = %s',
				DB_NAME
			);
		}
		
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$size = $wpdb->get_var( $query );
		
		if ( null === $size ) {
			return new WP_Error(
				'db_size_failed',
				__( 'Failed to calculate database size', 'backupease' )
			);
		}
		
		// Cache for 1 hour
		set_transient( $cache_key, (int) $size, HOUR_IN_SECONDS );
		
		return (int) $size;
	}
	
	/**
	 * Check if enough disk space is available
	 *
	 * @param int $required_bytes Required space in bytes
	 *
	 * @return bool|WP_Error True if enough space, WP_Error otherwise
	 */
	public function check_disk_space( int $required_bytes ) {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		// Get free disk space
		$free_space = disk_free_space( Paths::get_staging_dir() );
		
		if ( false === $free_space ) {
			// If we can't determine free space, allow the operation but warn
			return true;
		}
		
		// Add 10% buffer for safety
		$required_with_buffer = $required_bytes * 1.1;
		
		if ( $free_space < $required_with_buffer ) {
			return new WP_Error(
				'insufficient_disk_space',
				sprintf(
				/* translators: 1: required space, 2: available space */
					__( 'Insufficient disk space. Required: %1$s, Available: %2$s', 'backupease' ),
					$this->format_bytes( $required_with_buffer ),
					$this->format_bytes( $free_space )
				)
			);
		}
		
		return true;
	}
	
	/**
	 * Cleanup staging directory
	 *
	 * @param bool $remove_all Remove all files including directory
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function cleanup_staging( bool $remove_all = false ) {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		if ( ! $fs->is_dir( Paths::get_staging_dir() ) ) {
			return true;
		}
		
		// Get all files in staging directory
		$list = $fs->dirlist( Paths::get_staging_dir(), false, false );
		
		if ( ! is_array( $list ) ) {
			return true;
		}
		
		foreach ( $list as $item ) {
			$item_path = trailingslashit( Paths::get_staging_dir() ) . $item['name'];
			
			// Skip security files unless removing all
			if ( ! $remove_all && in_array( $item['name'], [ '.htaccess', 'index.php' ], true ) ) {
				continue;
			}
			
			if ( 'd' === $item['type'] ) {
				$fs->rmdir( $item_path, true );
			} else {
				$fs->delete( $item_path );
			}
		}
		
		// Remove directory itself if requested
		if ( $remove_all ) {
			$fs->rmdir( Paths::get_staging_dir(), true );
		}
		
		return true;
	}
	
	/**
	 * Write content to file
	 *
	 * @param string $file_path File path
	 * @param string $content   Content to write
	 * @param bool   $append    Append to file instead of overwriting
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function write_file( string $file_path, string $content, bool $append = false ) {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		if ( $append ) {
			// Use native FILE_APPEND to avoid O(n²) read-rewrite and prevent silent
			// truncation when get_contents() fails on large files (e.g. growing SQL dumps).
			$result = file_put_contents( $file_path, $content, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

			// file_put_contents() returns the number of bytes written. A short write
			// (e.g. disk full) returns a positive count smaller than the payload - treat
			// that as a failure so a partially-appended SQL dump is not reported as OK.
			if ( false === $result || strlen( $content ) !== $result ) {
				return new WP_Error(
					'write_failed',
					sprintf(
					/* translators: %s: file path */
						__( 'Failed to write file (incomplete write): %s', 'backupease' ),
						$file_path
					)
				);
			}

			return true;
		}

		$result = $fs->put_contents( $file_path, $content, FS_CHMOD_FILE );

		if ( false === $result ) {
			return new WP_Error(
				'write_failed',
				sprintf(
				/* translators: %s: file path */
					__( 'Failed to write file: %s', 'backupease' ),
					$file_path
				)
			);
		}

		return true;
	}
	
	/**
	 * Read file content
	 *
	 * @param string $file_path File path
	 *
	 * @return string|WP_Error File content or error
	 */
	public function read_file( string $file_path ) {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		if ( ! $fs->exists( $file_path ) ) {
			return new WP_Error(
				'file_not_found',
				sprintf(
				/* translators: %s: file path */
					__( 'File not found: %s', 'backupease' ),
					$file_path
				)
			);
		}
		
		$content = $fs->get_contents( $file_path );
		
		if ( false === $content ) {
			return new WP_Error(
				'read_failed',
				sprintf(
				/* translators: %s: file path */
					__( 'Failed to read file: %s', 'backupease' ),
					$file_path
				)
			);
		}
		
		return $content;
	}
	
	/**
	 * Delete file
	 *
	 * @param string $file_path File path
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function delete_file( string $file_path ) {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		if ( ! $fs->exists( $file_path ) ) {
			return true; // Already deleted
		}
		
		$result = $fs->delete( $file_path );
		
		if ( ! $result ) {
			return new WP_Error(
				'delete_failed',
				sprintf(
				/* translators: %s: file path */
					__( 'Failed to delete file: %s', 'backupease' ),
					$file_path
				)
			);
		}
		
		return true;
	}
	
	/**
	 * Copy file
	 *
	 * @param string $source      Source file path
	 * @param string $destination Destination file path
	 * @param bool   $overwrite   Overwrite existing file
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure
	 */
	public function copy_file( string $source, string $destination, bool $overwrite = false ) {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		
		if ( ! $fs->exists( $source ) ) {
			return new WP_Error(
				'source_not_found',
				sprintf(
				/* translators: %s: file path */
					__( 'Source file not found: %s', 'backupease' ),
					$source
				)
			);
		}
		
		if ( ! $overwrite && $fs->exists( $destination ) ) {
			return new WP_Error(
				'destination_exists',
				sprintf(
				/* translators: %s: file path */
					__( 'Destination file already exists: %s', 'backupease' ),
					$destination
				)
			);
		}
		
		$result = $fs->copy( $source, $destination, $overwrite, FS_CHMOD_FILE );
		
		if ( ! $result ) {
			return new WP_Error(
				'copy_failed',
				sprintf(
				/* translators: 1: source path, 2: destination path */
					__( 'Failed to copy file from %1$s to %2$s', 'backupease' ),
					$source,
					$destination
				)
			);
		}
		
		return true;
	}
	
	/**
	 * Format bytes to human readable format
	 *
	 * @param int $bytes     Bytes to format
	 * @param int $precision Decimal precision
	 *
	 * @return string Formatted size
	 */
	public function format_bytes( int $bytes, int $precision = 2 ): string {
		$units      = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		$unit_count = count( $units );
		
		for ( $i = 0; $bytes > 1024 && $i < $unit_count - 1; $i++ ) {
			$bytes /= 1024;
		}
		
		return round( $bytes, $precision ) . ' ' . $units[ $i ];
	}
	
	/**
	 * Get list of files recursively
	 *
	 * @param string $directory  Directory path
	 * @param array  $exclusions Array of paths to exclude
	 *
	 * @return array|WP_Error Array of file paths, or WP_Error on an invalid
	 *                        directory or a mid-scan cancellation.
	 */
	public function get_file_list( string $directory, array $exclusions = [] ) {
		$fs = $this->get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		if ( ! $fs->is_dir( $directory ) ) {
			return new WP_Error(
				'invalid_directory',
				sprintf(
				/* translators: %s: directory path */
					__( 'Invalid directory: %s', 'backupease' ),
					$directory
				)
			);
		}

		$files = [];

		try {
			$this->scan_directory( $directory, $files, $exclusions );
		} catch ( \RuntimeException $e ) {
			// Raised by scan_directory() when a cancel request is detected mid-scan.
			return new WP_Error( 'archive_cancelled', __( 'Backup cancelled by user', 'backupease' ) );
		}

		return $files;
	}

	/**
	 * Recursively scan directory for files using native PHP iterators.
	 *
	 * RecursiveDirectoryIterator is significantly faster than WP_Filesystem's
	 * dirlist() for large directory trees (thousands of files).
	 *
	 * @param string $directory  Directory path
	 * @param array  $files      Array to store file paths (by reference)
	 * @param array  $exclusions Array of paths to exclude
	 *
	 * @return void
	 *
	 * @throws \RuntimeException When the active backup has been cancelled mid-scan.
	 */
	private function scan_directory( string $directory, array &$files, array $exclusions = [] ): void {
		$directory = trailingslashit( $directory );

		// Normalise exclusions once for fast matching
		$normalised_exclusions = [];
		foreach ( $exclusions as $exclusion ) {
			$normalised_exclusions[] = trailingslashit( $exclusion );
		}

		try {
			$dir_iterator = new \RecursiveDirectoryIterator(
				$directory,
				\FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS
			);

			// Prune excluded nodes during recursion: returning false for a
			// directory stops the iterator descending into it, so excluded
			// subtrees are never walked.
			$filtered = new \RecursiveCallbackFilterIterator(
				$dir_iterator,
				static function ( $current ) use ( $normalised_exclusions ): bool {
					$path = trailingslashit( $current->getPathname() );
					foreach ( $normalised_exclusions as $exclusion ) {
						if ( false !== strpos( $path, $exclusion ) ) {
							return false;
						}
					}
					return true;
				}
			);

			$iterator = new \RecursiveIteratorIterator(
				$filtered,
				\RecursiveIteratorIterator::SELF_FIRST
			);

			$scanned = 0;
			foreach ( $iterator as $item ) {
				// Only add files, not directories
				if ( $item->isFile() ) {
					$files[] = $item->getPathname();
				}

				// Enumerating a large site can take minutes. Honour a cancel
				// request during the walk by checking the flag every 2000 nodes
				// and aborting immediately instead of finishing the whole scan.
				if ( 0 === ( ++$scanned % 2000 ) && BackupEngine::get_instance()->is_cancelled() ) {
					throw new \RuntimeException( 'backupease_cancelled' );
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			// Permission denied or unreadable directory - skip silently
			Logger::warning( 'Directory scan error: ' . $e->getMessage() );
		}
	}
	
	/**
	 * Clear cached size calculations
	 *
	 * @return void
	 */
	public function clear_size_cache(): void {
		global $wpdb;
		
		// Delete all size-related transients
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			"DELETE FROM {$wpdb->options}
			WHERE option_name LIKE '_transient_backupease_dir_size_%'
			OR option_name LIKE '_transient_timeout_backupease_dir_size_%'
			OR option_name = '_transient_backupease_db_size'
			OR option_name = '_transient_timeout_backupease_db_size'"
		);
	}
}