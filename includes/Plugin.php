<?php
namespace BackupEase;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Main Plugin Class - Singleton Pattern
 * Handles admin UI, AJAX requests, and settings management
 */
final class Plugin {
	private static ?Plugin $instance = null;
	private static array $settings = [];
	public static ?FileHandler $file_handler = null;
	public static ?Features $features = null;
	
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
		self::$settings = get_option( 'backupease_settings', [] );
		
		// Decode exclusions if they were saved as JSON string
		if ( isset( self::$settings['exclusions'] ) && is_string( self::$settings['exclusions'] ) ) {
			$decoded = json_decode( self::$settings['exclusions'], true );
			if ( null !== $decoded && is_array( $decoded ) ) {
				self::$settings['exclusions'] = $decoded;
			}
		}
		
		// Decrypt sensitive fields so the rest of the plugin always works with plaintext
		self::$settings = self::decrypt_sensitive_settings( self::$settings );
		
		if ( is_admin() ) {
			self::$file_handler = FileHandler::get_instance();
		}

		// Initialize Features loader
		self::$features = Features::get_instance();
		
		$this->add_actions();
		$this->add_filters();
	}
	
	/**
	 * Get singleton instance
	 *
	 * @return self
	 */
	public static function get_instance(): ?Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		
		return self::$instance;
	}
	
	/**
	 * Plugin activation hook
	 *
	 * @return void
	 */
	public static function activate(): void {
		// Detect and store server capabilities first — detect_wpcli() reads
		// these results to decide whether exec() is available for WP-CLI mode.
		ServerCapabilities::detect_and_store();
		
		// Set default settings
		$wpcli_path       = self::detect_wpcli();
		$php_cli_path     = self::resolve_php_cli_binary();
		$default_settings = [
			'aggressiveness'     => 'medium',
			'staging_dir'        => Paths::get_staging_dir(),
			'wpcli_enabled'      => ! empty( $wpcli_path ),
			'wpcli_path'         => $wpcli_path,
			'php_cli_path'       => $php_cli_path,
			'storage_provider'   => 'local',
			'google_drive_token' => '',
			'exclusions'         => [
				'wp-content/cache',
				'wp-content/uploads/backupease',
			],
			'retention_enabled'  => true,
			'retention_policy'   => 'count',
			'retention_count'    => 5,
			'retention_days'     => 30,
		];
		
		add_option( 'backupease_settings', $default_settings );
		
		// Create staging directory using FileHandler
		$file_handler = FileHandler::get_instance();
		$file_handler->create_staging_dir();
	}
	
	/**
	 * Plugin deactivation hook
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		// Clear any scheduled cron jobs
		wp_clear_scheduled_hook( 'backupease_scheduled_backup' );
		wp_clear_scheduled_hook( 'backupease_cleanup_downloads' );

		// Clean up temporary download links
		FileHandler::get_instance()->cleanup_downloads_dir( true );
	}
	
	/**
	 * Detect if WP-CLI is available and return its absolute path.
	 *
	 * @return string Absolute path to WP-CLI executable, or empty string if not found.
	 */
	private static function detect_wpcli(): string {
		// Check if shell_exec function exists
		if ( !function_exists( 'shell_exec' ) ) {
			return '';
		}

		// Check if shell_exec is disabled via disable_functions
		$disabled_functions = ini_get( 'disable_functions' );
		if ( $disabled_functions && false !== stripos( $disabled_functions, 'shell_exec' ) ) {
			return '';
		}

		// WP-CLI's `wp db export` uses PHP's exec() function internally (DB_Command.php).
		// If exec() is disabled, the WP-CLI background process will start but the database
		// dump step will throw a fatal error. Treat exec() as a hard requirement for WP-CLI mode.
		if ( !ServerCapabilities::wpcli_db_dump_supported() ) {
			return '';
		}

		// Resolve the PHP CLI binary first. On CGI/FastCGI servers, the default PHP
		// binary is not the CLI SAPI, so WP-CLI will refuse to run without an explicit
		// CLI binary. If no CLI binary is found, WP-CLI mode cannot work.
		$php_cli = self::resolve_php_cli_binary();
		if ( empty( $php_cli ) ) {
			return '';
		}

		// Try common WP-CLI paths — absolute paths first so the stored value is always usable
		// by the webserver's shell (which may have a stripped PATH)
		$paths = [
			'/usr/local/bin/wp',     // Common install location
			'/usr/bin/wp',           // Alternative location
			'wp',                    // In PATH (last resort)
		];

		foreach ( $paths as $path ) {
			// Invoke WP-CLI via the CLI PHP binary to avoid CGI/FastCGI SAPI rejection.
			$output = @shell_exec( escapeshellarg( $php_cli ) . ' ' . escapeshellcmd( $path ) . ' --info --allow-root 2>&1' );
			// Check for 'WP-CLI version' specifically — the SAPI error message also
			// contains 'WP-CLI' which caused false-positive detection on CGI servers.
			if ( ! empty( $output ) && false !== strpos( $output, 'WP-CLI version' ) ) {
				// If we matched via bare 'wp', resolve to the absolute path so the
				// webserver's shell (which has a stripped PATH) can find the binary.
				if ( 'wp' === $path ) {
					$resolved = trim( (string) @shell_exec( 'which wp 2>/dev/null' ) );
					if ( ! empty( $resolved ) && file_exists( $resolved ) ) {
						$path = $resolved;
					}
				}

				// Persist the PHP CLI path alongside the WP-CLI path
				$existing                   = get_option( 'backupease_settings', [] );
				$existing['php_cli_path']   = $php_cli;
				update_option( 'backupease_settings', $existing );

				return $path;
			}
		}

		return '';
	}

	/**
	 * Resolve the PHP CLI binary path.
	 *
	 * On CGI/FastCGI servers the default PHP binary uses the wrong SAPI for WP-CLI.
	 * This method probes common PHP binary locations and returns the first one that
	 * reports the 'cli' SAPI, or an empty string if none is found.
	 *
	 * @return string Absolute path to a CLI PHP binary, or empty string.
	 */
	public static function resolve_php_cli_binary(): string {
		if ( !function_exists( 'shell_exec' ) ) {
			return '';
		}

		$candidates = [
			PHP_BINDIR . '/php',
			'/usr/local/bin/php',
			'/usr/bin/php',
		];

		// De-duplicate in case PHP_BINDIR points to one of the standard locations
		$candidates = array_unique( $candidates );

		foreach ( $candidates as $php ) {
			if ( ! file_exists( $php ) ) {
				continue;
			}
			$sapi = trim( (string) @shell_exec( escapeshellarg( $php ) . ' -r "echo PHP_SAPI;" 2>/dev/null' ) );
			if ( 'cli' === $sapi ) {
				return $php;
			}
		}

		return '';
	}

	/**
	 * Register WordPress actions
	 *
	 * @return void
	 */
	private function add_actions(): void {
		add_action( 'admin_menu', [ $this, 'admin_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_enqueue_scripts' ] );
		add_action( 'admin_init', [ $this, 'handle_google_oauth_callback' ] );
		add_action( 'admin_init', [ $this, 'maybe_auto_exclude_backup_dirs' ] );
		
		// AJAX handlers
		add_action( 'wp_ajax_backupease_save_settings', [ $this, 'ajax_save_settings' ] );
		add_action( 'wp_ajax_backupease_start_backup', [ $this, 'ajax_start_backup' ] );
		add_action( 'wp_ajax_backupease_check_progress', [ $this, 'ajax_check_progress' ] );
		add_action( 'wp_ajax_backupease_stream_progress', [ $this, 'ajax_stream_progress' ] );
		add_action( 'wp_ajax_backupease_test_storage', [ $this, 'ajax_test_storage' ] );
		add_action( 'wp_ajax_backupease_get_sizes', [ $this, 'ajax_get_sizes' ] );
		add_action( 'wp_ajax_backupease_get_file_tree', [ $this, 'ajax_get_file_tree' ] );
		add_action( 'wp_ajax_backupease_schedule_backup', [ $this, 'ajax_schedule_backup' ] );
		add_action( 'wp_ajax_backupease_unschedule_backup', [ $this, 'ajax_unschedule_backup' ] );
		add_action( 'wp_ajax_backupease_save_schedule_settings', [ $this, 'ajax_save_schedule_settings' ] );
		add_action( 'wp_ajax_backupease_recalculate_sizes', [ $this, 'ajax_recalculate_sizes' ] );
		add_action( 'wp_ajax_backupease_redetect_wpcli', [ $this, 'ajax_redetect_wpcli' ] );
		add_action( 'wp_ajax_backupease_process_step', [ $this, 'ajax_process_step' ] );
		add_action( 'wp_ajax_backupease_run_full_backup', [ $this, 'ajax_run_full_backup' ] );
		add_action( 'wp_ajax_backupease_cancel_backup', [ $this, 'ajax_cancel_backup' ] );
		add_action( 'wp_ajax_backupease_download_backup', [ $this, 'ajax_download_backup' ] );
		add_action( 'wp_ajax_backupease_delete_backup', [ $this, 'ajax_delete_backup' ] );
		add_action( 'wp_ajax_backupease_get_backup_log', [ $this, 'ajax_get_backup_log' ] );
		add_action( 'wp_ajax_backupease_download_backup_log', [ $this, 'ajax_download_backup_log' ] );
		add_action( 'wp_ajax_backupease_run_cleanup', [ $this, 'ajax_run_cleanup' ] );
		add_action( 'wp_ajax_backupease_get_cleanup_preview', [ $this, 'ajax_get_cleanup_preview' ] );
		add_action( 'wp_ajax_backupease_clear_backup_log', [ $this, 'ajax_clear_backup_log' ] );
		add_action( 'wp_ajax_backupease_save_excluded_tables', [ $this, 'ajax_save_excluded_tables' ] );
		add_action( 'wp_ajax_backupease_get_recent_backups', [ $this, 'ajax_get_recent_backups' ] );
		add_action( 'wp_ajax_backupease_browse_local_path', [ $this, 'ajax_browse_local_path' ] );
		add_action( 'wp_ajax_backupease_retry_upload', [ $this, 'ajax_retry_upload' ] );
		add_action( 'wp_ajax_backupease_get_upload_progress', [ $this, 'ajax_get_upload_progress' ] );
		add_action( 'wp_ajax_backupease_do_retry_upload', [ $this, 'ajax_do_retry_upload' ] );
	}
	
	/**
	 * Register WordPress filters
	 *
	 * @return void
	 */
	private function add_filters(): void {
		add_filter( 'plugin_action_links_' . BACKUPEASE_BASENAME, [ $this, 'action_links' ] );
		add_filter( 'plugin_row_meta', [ $this, 'plugin_row_meta' ], 10, 4 );
		add_filter( 'admin_body_class', [ $this, 'admin_body_class' ] );
	}
	
	/**
	 * Add a body class to the BackupEase admin page so plugin CSS can be scoped
	 * to avoid conflicts with WordPress core styles.
	 *
	 * @param string $classes Space-separated body class string.
	 *
	 * @return string
	 */
	public function admin_body_class( string $classes ): string {
		$screen = get_current_screen();
		
		if ( $screen && 'toplevel_page_backupease' === $screen->id ) {
			$classes .= ' backupease-admin-page';
		}
		
		return $classes;
	}
	
	/**
	 * Add admin menu
	 *
	 * @return void
	 */
	public function admin_menu(): void {
		add_menu_page(
			BACKUPEASE_NAME,
			BACKUPEASE_NAME,
			'manage_options',
			BACKUPEASE_SLUG,
			function() {
				if ( ! current_user_can( 'manage_options' ) ) {
					wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'backupease' ) );
				}
				
				include BACKUPEASE_DIR . 'partials/dashboard.php';
			},
			BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png',
			null
		);
	}
	
	/**
	 * Trigger auto-detection of wp-content backup directories and add them to exclusions.
	 *
	 * @return void
	 */
	public function maybe_auto_exclude_backup_dirs(): void {
		Features\Exclusions::get_instance()->maybe_auto_add_backup_directories();
	}
	
	/**
	 * Handle Google OAuth callback
	 *
	 * @return void
	 */
	public function handle_google_oauth_callback(): void {
		// Check if this is a Google OAuth callback
		if ( ! isset( $_GET['page'] ) || 'backupease' !== $_GET['page'] ) {
			return;
		}
		
		if ( ! isset( $_GET['google_oauth_callback'] ) ) {
			return;
		}
		
		// Check user permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'backupease' ) );
		}
		
		try {
			// Verify OAuth state parameter to prevent CSRF attacks
			$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
			if ( empty( $state ) || !wp_verify_nonce( $state, 'backupease_google_oauth' ) ) {
				wp_safe_redirect( add_query_arg( [
					'page'               => 'backupease',
					'google_oauth_error' => urlencode( 'Invalid or expired OAuth state. Please try connecting again.' ),
				], admin_url( 'admin.php' ) ) );
				exit;
			}
			
			// Check if user denied access
			if ( isset( $_GET['error'] ) ) {
				$error_message = isset( $_GET['error_description'] )
					? sanitize_text_field( wp_unslash( $_GET['error_description'] ) )
					: sanitize_text_field( wp_unslash( $_GET['error'] ) );
				
				wp_safe_redirect( add_query_arg( [
					'page'               => 'backupease',
					'google_oauth_error' => urlencode( $error_message ),
				], admin_url( 'admin.php' ) ) );
				exit;
			}
			
			// Check if we have authorization code
			if ( ! isset( $_GET['code'] ) ) {
				wp_safe_redirect( add_query_arg( [
					'page'               => 'backupease',
					'google_oauth_error' => urlencode( 'No authorization code received from Google' ),
				], admin_url( 'admin.php' ) ) );
				exit;
			}
			
			$code = sanitize_text_field( wp_unslash( $_GET['code'] ) );
			
			// Get current settings
			$settings = self::get_settings();
			
			if ( empty( $settings['google_drive_client_id'] ) || empty( $settings['google_drive_client_secret'] ) ) {
				wp_safe_redirect( add_query_arg( [
					'page'               => 'backupease',
					'google_oauth_error' => urlencode( 'Google Drive credentials not configured' ),
				], admin_url( 'admin.php' ) ) );
				exit;
			}
			
			// Initialize Google Drive API
			$api = new StorageProviders\GoogleDriveAPI();
			$api->set_credentials( [
				'client_id'     => $settings['google_drive_client_id'],
				'client_secret' => $settings['google_drive_client_secret'],
				'access_token'  => '',
				'refresh_token' => '',
			] );
			
			// Exchange code for tokens
			$redirect_uri = admin_url( 'admin.php?page=backupease&google_oauth_callback=1' );
			$result       = $api->exchange_code( $code, $redirect_uri );
			
			if ( is_wp_error( $result ) ) {
				wp_safe_redirect( add_query_arg( [
					'page'               => 'backupease',
					'google_oauth_error' => urlencode( $result->get_error_message() ),
				], admin_url( 'admin.php' ) ) );
				exit;
			}
			
			// Save tokens to settings (save_settings() encrypts sensitive fields before storage)
			$settings['google_drive_token']   = $result['access_token'];
			$settings['google_drive_refresh'] = $result['refresh_token'] ?? '';
			$settings['google_drive_expires'] = time() + ( $result['expires_in'] ?? 3600 );
			
			self::save_settings( $settings );
			
			// Redirect to settings with success message
			wp_safe_redirect(
				add_query_arg( [
					'page'                 => 'backupease',
					'google_oauth_success' => '1',
				], admin_url( 'admin.php' ) ) . '#settings'
			);
			exit;
			
		} catch( \Exception $e ) {
			// Catch any unexpected errors
			wp_safe_redirect( add_query_arg( [
				'page'               => 'backupease',
				'google_oauth_error' => urlencode( 'Error: ' . $e->getMessage() ),
			], admin_url( 'admin.php' ) ) );
			exit;
		}
	}
	
	/**
	 * Modifies the row meta displayed for the plugin on the plugins page.
	 *
	 * @param array  $plugin_meta Array of the plugin's metadata.
	 * @param string $plugin_file Path to the plugin file, relative to the plugins directory.
	 * @param array  $plugin_data Array of plugin data.
	 * @param string $status Plugin status (e.g., 'active', 'inactive').
	 *
	 * @return array Modified array of plugin metadata.
	 */
	public function plugin_row_meta( array $plugin_meta, string $plugin_file, array $plugin_data, string $status ): array {
		if ( BACKUPEASE_BASENAME === $plugin_file || 'backupease-pro/backupease-pro.php' === $plugin_file ) {
			$plugin_meta[1] = 'By <img src="' . BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png' . '" class="backupease-icon" alt="" /> PrecisionWP'; // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage
		}
		
		if ( BACKUPEASE_BASENAME === $plugin_file ) {
			$plugin_meta[] = '<a href="https://precisionwp.net/product/backupease/" target="_blank" aria-label="' . esc_attr__( '⚡ Upgrade to Pro', 'backupease' ) . '">' . esc_html__( '⚡ Upgrade to Pro', 'backupease' ) . '</a>';
		}
		
		return $plugin_meta;
	}
	
	/**
	 * Enqueue admin scripts and styles
	 *
	 * @param string $hook Current admin page hook
	 *
	 * @return void
	 */
	public function admin_enqueue_scripts( string $hook ): void {
		// Global styles
		wp_enqueue_style(
			BACKUPEASE_NAME . 'Global',
			BACKUPEASE_PLUGIN_URL . 'assets/css/BackupEaseGlobal.css',
			[],
			filemtime( BACKUPEASE_DIR . 'assets/css/BackupEaseGlobal.css' )
		);
		
		// Plugin-specific page
		if ( 'toplevel_page_backupease' === $hook ) {
			wp_enqueue_style(
				BACKUPEASE_NAME,
				BACKUPEASE_PLUGIN_URL . 'assets/css/BackupEase.css',
				[],
				filemtime( BACKUPEASE_DIR . 'assets/css/BackupEase.css' )
			);
			
			wp_enqueue_script(
				BACKUPEASE_NAME,
				BACKUPEASE_PLUGIN_URL . 'assets/js/BackupEase.js',
				[ 'jquery' ],
				filemtime( BACKUPEASE_DIR . 'assets/js/BackupEase.js' ),
				true
			);
			
			wp_localize_script(
				BACKUPEASE_NAME,
				BACKUPEASE_NAME . 'AjaxObj',
				[
					'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
					'adminUrl'          => admin_url( 'admin.php' ),
					'siteUrl'           => site_url(),
					'oauthRedirectUri'  => admin_url( 'admin.php?page=backupease&google_oauth_callback=1' ),
					'oauthNonce'        => wp_create_nonce( 'backupease_google_oauth' ),
					'security'     => [
						'saveSettings'         => wp_create_nonce( 'save_settings' ),
						'startBackup'          => wp_create_nonce( 'start_backup' ),
						'checkProgress'        => wp_create_nonce( 'check_progress' ),
						'testStorage'          => wp_create_nonce( 'test_storage' ),
						'getSizes'             => wp_create_nonce( 'get_sizes' ),
						'getFileTree'          => wp_create_nonce( 'get_file_tree' ),
						'scheduleBackup'       => wp_create_nonce( 'schedule_backup' ),
						'unscheduleBackup'     => wp_create_nonce( 'unschedule_backup' ),
						'saveScheduleSettings' => wp_create_nonce( 'save_schedule_settings' ),
						'recalculateSizes'     => wp_create_nonce( 'recalculate_sizes' ),
						'redetectWpcli'        => wp_create_nonce( 'redetect_wpcli' ),
						'processStep'          => wp_create_nonce( 'process_step' ),
						'runFullBackup'        => wp_create_nonce( 'run_full_backup' ),
						'cancelBackup'         => wp_create_nonce( 'cancel_backup' ),
						'downloadBackup'       => wp_create_nonce( 'download_backup' ),
						'deleteBackup'         => wp_create_nonce( 'delete_backup' ),
						'getRecentBackups'     => wp_create_nonce( 'get_recent_backups' ),
						'getBackupLog'         => wp_create_nonce( 'get_backup_log' ),
						'downloadBackupLog'    => wp_create_nonce( 'download_backup_log' ),
						'runCleanup'           => wp_create_nonce( 'run_cleanup' ),
						'getCleanupPreview'    => wp_create_nonce( 'get_cleanup_preview' ),
						'clearBackupLog'       => wp_create_nonce( 'clear_backup_log' ),
						'browseLocalPath'       => wp_create_nonce( 'browse_local_path' ),
						'retryUpload'           => wp_create_nonce( 'backupease_security' ),
						'getUploadProgress'     => wp_create_nonce( 'backupease_security' ),
					],
					'initialSizes' => $this->get_cached_dashboard_sizes(),
					'i18n'         => [
						'unknownError'      => esc_html__( 'An unknown error occurred. Refresh the page and try again.', 'backupease' ),
						'backupStarted'     => esc_html__( 'Backup started successfully', 'backupease' ),
						'backupComplete'    => esc_html__( 'Backup completed successfully', 'backupease' ),
						'backupFailed'      => esc_html__( 'Backup failed', 'backupease' ),
						'settingsSaved'     => esc_html__( 'Settings saved successfully', 'backupease' ),
						'connectionSuccess' => esc_html__( 'Connection test successful', 'backupease' ),
						'connectionFailed'  => esc_html__( 'Connection test failed', 'backupease' ),
						'confirmClearLog'   => esc_html__( 'Are you sure you want to permanently clear the log file?', 'backupease' ),
						'logCleared'        => esc_html__( 'Log cleared successfully', 'backupease' ),
						'uploadComplete'    => esc_html__( 'Upload completed successfully', 'backupease' ),
						'uploadFailed'      => esc_html__( 'Upload failed', 'backupease' ),
					],
				]
			);
		}
	}
	
	/**
	 * Return cached dashboard sizes for initial page load, or null if no cache exists.
	 * Never triggers a size scan — only reads existing transients.
	 *
	 * @return array{database_size: string, files_size: string}|null
	 */
	private function get_cached_dashboard_sizes(): ?array {
		$db_cached     = get_transient( 'backupease_db_size' );
		$exclusions    = self::$features->get_exclusions()->get_exclusions();
		$dir_cache_key = 'backupease_dir_size_' . md5( Paths::get_site_root() . wp_json_encode( $exclusions ) );
		$dir_cached    = get_transient( $dir_cache_key );
		
		if ( false === $db_cached || false === $dir_cached ) {
			return null;
		}
		
		$file_handler = FileHandler::get_instance();
		
		return [
			'database_size' => $file_handler->format_bytes( (int) $db_cached ),
			'files_size'    => $file_handler->format_bytes( (int) $dir_cached ),
		];
	}
	
	/**
	 * AJAX handler: Save settings
	 *
	 * @return void
	 */
	public function ajax_save_settings(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save_settings' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		parse_str( wp_unslash( $_POST['data'] ), $parsed_data );
		
		if ( empty( $parsed_data['backupease'] ) ) {
			wp_send_json_error( new WP_Error( 'data', esc_html__( 'No data was provided', 'backupease' ) ) );
		}
		
		// Decode JSON strings in the parsed data (e.g., exclusions array)
		if ( isset( $parsed_data['backupease']['exclusions'] ) && is_string( $parsed_data['backupease']['exclusions'] ) ) {
			$decoded = json_decode( $parsed_data['backupease']['exclusions'], true );
			if ( is_array( $decoded ) ) {
				$parsed_data['backupease']['exclusions'] = array_map( 'sanitize_text_field', array_map( 'wp_unslash', $decoded ) );
			}
		}
		
		$sanitized_settings = $this->wp_recursive_sanitize( $parsed_data['backupease'] );
		
		// Merge with existing settings to preserve fields not in the form
		$existing_settings = self::get_settings();
		$merged_settings   = array_merge( $existing_settings, $sanitized_settings );
		
		$validated_settings = $this->validate_settings( $merged_settings );
		
		if ( is_wp_error( $validated_settings ) ) {
			wp_send_json_error( $validated_settings );
		}
		
		self::save_settings( $validated_settings );

		do_action( 'backupease_settings_saved', $validated_settings );

		Logger::info( 'Settings saved by user' );
		
		wp_send_json_success( [ 'message' => esc_html__( 'Settings saved successfully', 'backupease' ) ] );
	}
	
	/**
	 * AJAX handler: Start backup
	 *
	 * @return void
	 */
	public function ajax_start_backup(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'start_backup' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		// Parse storage destinations from request
		$storage_destinations = [];
		if ( ! empty( $_POST['storage_local'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['storage_local'] ) ) ) {
			$storage_destinations[] = 'local';
		}
		if ( ! empty( $_POST['storage_googledrive'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['storage_googledrive'] ) ) ) {
			$storage_destinations[] = 'googledrive';
		}

		// Allow Pro/extensions to add their own storage destinations from POST data
		$sanitized_post       = $this->wp_recursive_sanitize( wp_unslash( $_POST ) );
		$storage_destinations = apply_filters( 'backupease_parse_storage_destinations', $storage_destinations, $sanitized_post );
		
		// Validate at least one destination selected
		if ( empty( $storage_destinations ) ) {
			wp_send_json_error( new WP_Error( 'no_storage', esc_html__( 'At least one storage destination is required', 'backupease' ) ) );
		}
		
		$include_db    = ! isset( $_POST['include_db'] ) || filter_var( wp_unslash( $_POST['include_db'] ), FILTER_VALIDATE_BOOLEAN );
		$include_files = ! isset( $_POST['include_files'] ) || filter_var( wp_unslash( $_POST['include_files'] ), FILTER_VALIDATE_BOOLEAN );
		
		$engine = BackupEngine::get_instance();
		$result = $engine->start_backup( $storage_destinations, $include_db, $include_files );
		
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result );
		}
		
		wp_send_json_success( $result );
	}
	
	/**
	 * AJAX handler: Check backup progress
	 *
	 * @return void
	 */
	public function ajax_check_progress(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'check_progress' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$engine = BackupEngine::get_instance();
		$status = $engine->get_backup_status();
		
		wp_send_json_success( $status );
	}
	
	/**
	 * SSE handler: Stream live backup progress to the browser.
	 *
	 * Replaces the old polling pattern. The browser opens one persistent
	 * text/event-stream connection; PHP pushes a status event every 2 seconds
	 * and closes the stream when the backup finishes or errors.
	 *
	 * Hardened against Cloudflare / proxy timeouts:
	 *  - Heartbeat comment sent every tick so the connection is never idle.
	 *  - zlib output compression disabled to prevent buffering.
	 *  - All ob_* buffer levels cleared before streaming.
	 *  - Loop exits immediately on client disconnect.
	 *
	 * @return void
	 */
	public function ajax_stream_progress(): void {
		// Security checks before any output.
		if ( ! isset( $_GET['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['security'] ) ), 'check_progress' ) ) {
			header( 'Content-Type: text/event-stream' );
			echo 'data: ' . wp_json_encode( [ 'status' => 'error', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] ) . "\n\n";
			die();
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			header( 'Content-Type: text/event-stream' );
			echo 'data: ' . wp_json_encode( [ 'status' => 'error', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] ) . "\n\n";
			die();
		}

		// Prevent gzip buffering from swallowing the stream — must be before headers.
		// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- required to flush SSE stream; no buffering allowed.
		@ini_set( 'zlib.output_compression', 'Off' );

		// Clear all output buffer levels WordPress or the host may have opened.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		// SSE headers.
		header( 'Content-Type: text/event-stream' );
		header( 'Cache-Control: no-cache' );
		header( 'X-Accel-Buffering: no' ); // Nginx: disable proxy buffering.

		// Best-effort time limit — some hosts cap this lower.
		// Browser auto-reconnect handles the case where the host kills the process.
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 1200 );
		ignore_user_abort( false ); // Exit loop immediately if client disconnects.

		$engine = BackupEngine::get_instance();

		while ( true ) {
			if ( connection_aborted() ) {
				break;
			}

			$status = $engine->get_backup_status();

			// Heartbeat comment keeps Cloudflare / proxies alive between ticks.
			echo ": heartbeat\n\n";
			echo 'data: ' . wp_json_encode( $status ) . "\n\n";

			// Guard: some hosts re-enable buffering between loop iterations.
			if ( ob_get_level() > 0 ) {
				ob_flush();
			}
			flush();

			if ( in_array( $status['status'], [ 'complete', 'error', 'idle' ], true ) ) {
				break;
			}

			sleep( 5 );
		}

		die();
	}

	/**
	 * AJAX handler: Test storage connection
	 *
	 * @return void
	 */
	public function ajax_test_storage(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'test_storage' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'local';
		
		if ( 'local' === $provider ) {
			// For local storage, verify the staging directory is writable
			$file_handler = FileHandler::get_instance();
			$staging_dir  = $file_handler->get_staging_dir();

			if ( ! is_dir( $staging_dir ) ) {
				$file_handler->create_staging_dir();
			}

			global $wp_filesystem;
			if ( empty( $wp_filesystem ) ) {
				// ABSPATH here is the standard WordPress pattern for loading core
				// admin include files; no public function alternative exists.
				require_once ABSPATH . 'wp-admin/includes/file.php'; // phpcs:ignore WordPress.PHP.DiscouragedConstants
				WP_Filesystem();
			}

			if ( $wp_filesystem && ! $wp_filesystem->is_writable( $staging_dir ) ) {
				wp_send_json_error(
					new WP_Error(
						'not_writable',
						sprintf(
						/* translators: %s: directory path */
							esc_html__( 'Staging directory is not writable: %s', 'backupease' ),
							$staging_dir
						)
					)
				);
			}
			
			wp_send_json_success( [ 'message' => esc_html__( 'Local storage is available and writable.', 'backupease' ) ] );
		} elseif ( 'googledrive' === $provider ) {
			$settings = self::get_settings();
			
			if ( empty( $settings['google_drive_token'] ) ) {
				wp_send_json_error( new WP_Error( 'not_connected', esc_html__( 'Google Drive is not connected. Please authorize access in Settings first.', 'backupease' ) ) );
			}
			
			$drive = new StorageProviders\GoogleDrive();
			$auth  = $drive->authenticate( [
				'access_token'  => $settings['google_drive_token'] ?? '',
				'refresh_token' => $settings['google_drive_refresh'] ?? '',
				'client_id'     => $settings['google_drive_client_id'] ?? '',
				'client_secret' => $settings['google_drive_client_secret'] ?? '',
				'folder_id'     => $settings['google_drive_folder_id'] ?? '',
			] );
			
			if ( is_wp_error( $auth ) ) {
				wp_send_json_error( $auth );
			}
			
			$result = $drive->test_connection();
			
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( $result );
			}
			
			wp_send_json_success( [ 'message' => esc_html__( 'Google Drive connection is working correctly.', 'backupease' ) ] );
		} else {
			// Allow Pro/extensions to handle their own storage providers
			$handled = apply_filters( 'backupease_handle_test_storage', false, $provider );
			if ( !$handled ) {
				wp_send_json_error( new WP_Error( 'unknown_provider', esc_html__( 'Unknown storage provider.', 'backupease' ) ) );
			}
		}
	}
	
	/**
	 * AJAX handler: Get database and files sizes
	 *
	 * @return void
	 */
	public function ajax_get_sizes(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'get_sizes' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$file_handler = FileHandler::get_instance();
		
		// Get database size
		$db_size = $file_handler->get_database_size();
		if ( is_wp_error( $db_size ) ) {
			$db_size_formatted = __( 'Unable to calculate', 'backupease' );
		} else {
			$db_size_formatted = $file_handler->format_bytes( $db_size );
		}
		
		// Get files size
		$exclusions = self::$features->get_exclusions()->get_exclusions();
		$files_size = $file_handler->get_directory_size( Paths::get_site_root(), $exclusions );
		
		if ( is_wp_error( $files_size ) ) {
			$files_size_formatted = __( 'Unable to calculate', 'backupease' );
		} else {
			$files_size_formatted = $file_handler->format_bytes( $files_size );
		}
		
		wp_send_json_success( [
			'database_size' => $db_size_formatted,
			'files_size'    => $files_size_formatted,
		] );
	}
	
	/**
	 * AJAX handler: Get file tree for exclusion selection
	 *
	 * @return void
	 */
	public function ajax_get_file_tree(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'get_file_tree' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$site_root = Paths::get_site_root();
		$path      = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : $site_root;

		// Remove trailing slashes for consistent comparison
		$path = untrailingslashit( $path );

		// Security: ensure path is within the site root
		$real_path = realpath( $path );
		if ( false === $real_path ) {
			// If realpath fails, try the path as-is if it exists
			if ( is_dir( $path ) ) {
				$real_path = $path;
			} else {
				wp_send_json_error( new WP_Error( 'invalid_path', esc_html__( 'Invalid path', 'backupease' ) ) );
			}
		}

		// Normalize paths for cross-platform comparison (handle Windows/Linux separators)
		$normalized_real_path = untrailingslashit( str_replace( '\\', '/', $real_path ) );
		$normalized_abspath   = untrailingslashit( str_replace( '\\', '/', $site_root ) );
		
		// Case-insensitive check on Windows, case-sensitive on Linux
		$is_within_abspath = ( DIRECTORY_SEPARATOR === '\\' )
			? ( 0 === stripos( $normalized_real_path, $normalized_abspath ) )
			: ( 0 === strpos( $normalized_real_path, $normalized_abspath ) );
		
		if ( !$is_within_abspath ) {
			wp_send_json_error( new WP_Error( 'invalid_path', esc_html__( 'Invalid path', 'backupease' ) ) );
		}
		
		// Use direct PHP scandir for better AJAX compatibility
		if ( ! is_readable( $real_path ) ) {
			wp_send_json_error( new WP_Error( 'not_readable', esc_html__( 'Directory is not readable', 'backupease' ) ) );
		}
		
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$items = @scandir( $real_path );
		
		if ( false === $items ) {
			wp_send_json_error( new WP_Error( 'scandir_failed', esc_html__( 'Failed to read directory', 'backupease' ) ) );
		}
		
		$folders = [];
		$files   = [];
		
		foreach ( $items as $item ) {
			// Skip . and ..
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			
			$item_path = trailingslashit( $real_path ) . $item;
			
			// Separate folders and files
			if ( is_dir( $item_path ) ) {
				$folders[] = [
					'text'     => $item,
					'path'     => $item_path,
					'children' => true, // Lazy load children
					'type'     => 'folder',
				];
			} else {
				$files[] = [
					'text'     => $item,
					'path'     => $item_path,
					'children' => false, // Files don't have children
					'type'     => 'file',
				];
			}
		}
		
		// Sort folders alphabetically
		usort( $folders, function( $a, $b ) {
			return strcasecmp( $a['text'], $b['text'] );
		} );
		
		// Sort files alphabetically
		usort( $files, function( $a, $b ) {
			return strcasecmp( $a['text'], $b['text'] );
		} );
		
		// Combine: folders first, then files
		$tree = array_merge( $folders, $files );
		
		wp_send_json_success( $tree );
	}
	
	/**
	 * AJAX handler: Browse local server path for selecting the WP-CLI executable
	 *
	 * @return void
	 */
	public function ajax_browse_local_path(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'browse_local_path' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$raw_path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '/';
		
		// Normalise to an absolute Unix path without relying on realpath() — realpath() can
		// return false for perfectly valid directories on some hosting stacks (chroots, bind
		// mounts, restricted open_basedir, etc.).  We do simple segment-level resolution
		// instead: collapse `.` and `..`, ensure leading slash, no trailing slash.
		$segments = explode( '/', str_replace( '\\', '/', $raw_path ) );
		$resolved = [];
		foreach ( $segments as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $resolved );
			} else {
				$resolved[] = $seg;
			}
		}
		$clean_path = '/' . implode( '/', $resolved );
		
		if ( ! is_dir( $clean_path ) ) {
			// When open_basedir is active the path may simply be outside the allowed set.
			// Return the accessible roots as navigation anchors instead of a raw error.
			$open_basedir = ini_get( 'open_basedir' );
			if ( ! empty( $open_basedir ) ) {
				$roots = [];
				foreach ( explode( PATH_SEPARATOR, $open_basedir ) as $root ) {
					$root = trim( $root );
					if ( '' !== $root && is_dir( $root ) ) {
						$roots[] = trailingslashit( $root );
					}
				}
				if ( ! empty( $roots ) ) {
					wp_send_json_success( [
						'path'              => '',
						'dirs'              => [],
						'files'             => [],
						'parent_accessible' => false,
						'roots'             => $roots,
					] );
				}
			}
			wp_send_json_error( new WP_Error( 'invalid_path', esc_html__( 'Invalid or inaccessible path.', 'backupease' ) ) );
		}
		
		if ( ! is_readable( $clean_path ) ) {
			wp_send_json_error( new WP_Error( 'not_readable', esc_html__( 'Directory is not readable.', 'backupease' ) ) );
		}
		
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$items = @scandir( $clean_path );
		if ( false === $items ) {
			wp_send_json_error( new WP_Error( 'scandir_failed', esc_html__( 'Failed to read directory.', 'backupease' ) ) );
		}
		
		$dirs  = [];
		$files = [];
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$item_path = trailingslashit( $clean_path ) . $item;
			if ( is_dir( $item_path ) ) {
				$dirs[] = $item;
			} elseif ( is_executable( $item_path ) ) {
				$files[] = $item;
			}
		}
		sort( $dirs );
		sort( $files );
		
		// Determine whether the parent directory is accessible (open_basedir may block it).
		$parent_path       = rtrim( dirname( $clean_path ), '/' );
		$parent_accessible = ( '' !== $parent_path ) && ( $parent_path !== $clean_path ) && is_dir( $parent_path );
		
		wp_send_json_success( [
			'path'              => trailingslashit( $clean_path ),
			'dirs'              => $dirs,
			'files'             => $files,
			'parent_accessible' => $parent_accessible,
		] );
	}
	
	/**
	 * Recursively sanitize all types of values
	 *
	 * @param mixed $value The value to sanitize
	 * @param array $context The field path context
	 *
	 * @return mixed The sanitized value
	 */
	public function wp_recursive_sanitize( mixed $value, array $context = [] ): mixed {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$new_context   = array_merge( $context, [ $key ] );
				$value[ $key ] = $this->wp_recursive_sanitize( $item, $new_context );
			}

			return $value;
		} elseif ( is_bool( $value ) ) {
			return (bool) $value;
		} elseif ( is_int( $value ) ) {
			return (int) $value;
		} elseif ( is_float( $value ) ) {
			return (float) $value;
		} elseif ( is_string( $value ) ) {
			return sanitize_text_field( $value );
		} else {
			return $value;
		}
	}
	
	/**
	 * Validate settings
	 *
	 * @param array $sanitized_settings Sanitized settings array
	 *
	 * @return array|WP_Error Validated settings or error
	 */
	public function validate_settings( array $sanitized_settings ) {
		// Validate aggressiveness setting
		if ( ! empty( $sanitized_settings['aggressiveness'] ) ) {
			$valid_levels = [ 'low', 'medium', 'high' ];
			if ( ! in_array( $sanitized_settings['aggressiveness'], $valid_levels, true ) ) {
				return new WP_Error( 'aggressiveness', esc_html__( 'Invalid aggressiveness level', 'backupease' ) );
			}
		}

		// Validate storage provider
		if ( ! empty( $sanitized_settings['storage_provider'] ) ) {
			$valid_providers = apply_filters( 'backupease_valid_storage_providers', [ 'local', 'googledrive' ] );
			if ( ! in_array( $sanitized_settings['storage_provider'], $valid_providers, true ) ) {
				return new WP_Error( 'storage_provider', esc_html__( 'Invalid storage provider', 'backupease' ) );
			}
		}

		// Validate retention policy
		if ( ! empty( $sanitized_settings['retention_policy'] ) ) {
			$valid_policies = [ 'count', 'days', 'both' ];
			if ( ! in_array( $sanitized_settings['retention_policy'], $valid_policies, true ) ) {
				return new WP_Error( 'retention_policy', esc_html__( 'Invalid retention policy', 'backupease' ) );
			}
		}

		// Validate retention count
		if ( isset( $sanitized_settings['retention_count'] ) ) {
			$count = (int) $sanitized_settings['retention_count'];
			if ( $count < 1 || $count > 100 ) {
				return new WP_Error( 'retention_count', esc_html__( 'Retention count must be between 1 and 100', 'backupease' ) );
			}
		}

		// Validate retention days
		if ( isset( $sanitized_settings['retention_days'] ) ) {
			$days = (int) $sanitized_settings['retention_days'];
			if ( $days < 1 || $days > 365 ) {
				return new WP_Error( 'retention_days', esc_html__( 'Retention days must be between 1 and 365', 'backupease' ) );
			}
		}

		return $sanitized_settings;
	}
	
	/**
	 * Get settings or a specific section
	 *
	 * @param string $key Optional settings key
	 *
	 * @return mixed
	 */
	public static function get_settings( string $key = '' ): mixed {
		if ( ! empty( $key ) ) {
			return self::$settings[ $key ] ?? null;
		}

		return self::$settings;
	}
	
	// -------------------------------------------------------------------------
	// Settings persistence — encryption helpers
	// -------------------------------------------------------------------------
	
	/**
	 * Settings fields that are encrypted at rest in wp_options.
	 * In-memory (self::$settings) values are always kept decrypted.
	 */
	private const ENCRYPTED_FIELDS = [
		'google_drive_token',
		'google_drive_refresh',
		'google_drive_client_secret',
	];
	
	/**
	 * Derive a 256-bit encryption key from the WordPress secret keys.
	 *
	 * @return string 32-byte raw key
	 */
	private static function get_encryption_key(): string {
		$secret = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );
		
		return hash( 'sha256', $secret, true );
	}
	
	/**
	 * Encrypt a single string value using AES-256-CBC.
	 * Returns the plaintext as-is when OpenSSL is unavailable or value is empty.
	 * Values that already carry the `backupease_enc:` prefix are not re-encrypted.
	 *
	 * @param string $value Plain-text value to encrypt
	 *
	 * @return string Encrypted value prefixed with `backupease_enc:`, or original value
	 */
	public static function encrypt_value( string $value ): string {
		if ( empty( $value ) || !function_exists( 'openssl_encrypt' ) ) {
			return $value;
		}
		// Already encrypted — do not double-encrypt
		if ( 0 === strpos( $value, 'backupease_enc:' ) ) {
			return $value;
		}
		$key    = self::get_encryption_key();
		$iv_len = openssl_cipher_iv_length( 'AES-256-CBC' );
		$iv     = random_bytes( $iv_len );
		$cipher = openssl_encrypt( $value, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return $value; // Encryption failed — store as plaintext (best effort)
		}
		
		return 'backupease_enc:' . base64_encode( $iv . $cipher );
	}
	
	/**
	 * Decrypt a value previously encrypted by encrypt_value().
	 * Returns the value unchanged when it is not prefixed (migration / OpenSSL absent).
	 *
	 * @param string $value Encrypted or plaintext value
	 *
	 * @return string Decrypted (or original) value
	 */
	public static function decrypt_value( string $value ): string {
		if ( empty( $value ) || !function_exists( 'openssl_decrypt' ) ) {
			return $value;
		}
		if ( 0 !== strpos( $value, 'backupease_enc:' ) ) {
			return $value; // Not encrypted — legacy / plaintext migration path
		}
		$decoded = base64_decode( substr( $value, strlen( 'backupease_enc:' ) ) );
		if ( false === $decoded ) {
			return '';
		}
		$key    = self::get_encryption_key();
		$iv_len = openssl_cipher_iv_length( 'AES-256-CBC' );
		$iv     = substr( $decoded, 0, $iv_len );
		$cipher = substr( $decoded, $iv_len );
		$plain  = openssl_decrypt( $cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		
		return false === $plain ? '' : $plain;
	}
	
	/**
	 * Return a copy of $settings with sensitive fields encrypted for storage.
	 *
	 * @param array $settings Decrypted settings array
	 *
	 * @return array Settings array with sensitive fields encrypted
	 */
	private static function encrypt_sensitive_settings( array $settings ): array {
		foreach ( self::ENCRYPTED_FIELDS as $field ) {
			if ( isset( $settings[ $field ] ) && '' !== $settings[ $field ] ) {
				$settings[ $field ] = self::encrypt_value( $settings[ $field ] );
			}
		}
		
		return $settings;
	}
	
	/**
	 * Return a copy of $settings with sensitive fields decrypted (for in-memory use).
	 *
	 * @param array $settings Raw settings array from wp_options
	 *
	 * @return array Settings array with sensitive fields decrypted
	 */
	private static function decrypt_sensitive_settings( array $settings ): array {
		foreach ( self::ENCRYPTED_FIELDS as $field ) {
			if ( ! empty( $settings[ $field ] ) ) {
				$settings[ $field ] = self::decrypt_value( $settings[ $field ] );
			}
		}
		
		return $settings;
	}
	
	/**
	 * Persist settings to wp_options, encrypting sensitive fields before storage.
	 * Also updates the in-memory cache (self::$settings) with the decrypted version.
	 *
	 * Use this method instead of calling update_option('backupease_settings', ...) directly.
	 *
	 * @param array $settings Decrypted settings to save
	 *
	 * @return void
	 */
	public static function save_settings( array $settings ): void {
		update_option( 'backupease_settings', self::encrypt_sensitive_settings( $settings ) );
		self::$settings = $settings; // In-memory cache always holds decrypted values
	}
	
	/**
	 * Add settings link to plugin actions
	 *
	 * @param array $links Existing plugin action links
	 *
	 * @return array Modified plugin action links
	 */
	public function action_links( array $links ): array {
		$link = '<a href="' . esc_url( admin_url( 'admin.php?page=' . BACKUPEASE_SLUG ) ) . '">' . esc_html__( 'Settings', 'backupease' ) . '</a>';

		return array_merge( [ $link ], $links );
	}
	
	/**
	 * AJAX handler: Schedule backup
	 *
	 * @return void
	 */
	public function ajax_schedule_backup(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'schedule_backup' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$frequency = isset( $_POST['frequency'] ) ? sanitize_text_field( wp_unslash( $_POST['frequency'] ) ) : 'daily';
		$time      = isset( $_POST['time'] ) ? sanitize_text_field( wp_unslash( $_POST['time'] ) ) : '02:00';
		$day       = isset( $_POST['day'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['day'] ) ) : null;
		
		$include_db    = ! isset( $_POST['include_db'] ) || filter_var( wp_unslash( $_POST['include_db'] ), FILTER_VALIDATE_BOOLEAN );
		$include_files = ! isset( $_POST['include_files'] ) || filter_var( wp_unslash( $_POST['include_files'] ), FILTER_VALIDATE_BOOLEAN );
		$storage_local = ! isset( $_POST['schedule_storage_local'] ) || filter_var( wp_unslash( $_POST['schedule_storage_local'] ), FILTER_VALIDATE_BOOLEAN );
		$storage_gd    = isset( $_POST['schedule_storage_googledrive'] ) && filter_var( wp_unslash( $_POST['schedule_storage_googledrive'] ), FILTER_VALIDATE_BOOLEAN );
		
		// Save to settings
		$settings                                 = self::get_settings();
		$settings['schedule_enabled']             = true;
		$settings['schedule_frequency']           = $frequency;
		$settings['schedule_time']                = $time;
		$settings['schedule_include_db']          = $include_db;
		$settings['schedule_include_files']       = $include_files;
		$settings['schedule_storage_local']       = $storage_local;
		$settings['schedule_storage_googledrive'] = $storage_gd;
		$settings['schedule_day_of_week'] = in_array( $frequency, [ 'weekly', 'monthly' ], true ) ? $day : ( $settings['schedule_day_of_week'] ?? 1 );
		self::save_settings( $settings );

		// Schedule the backup
		$scheduler = self::$features->get_scheduler();
		$result    = $scheduler->schedule_backup( $frequency, $time, $day );
		
		if ( ! $result ) {
			wp_send_json_error( new WP_Error( 'schedule_failed', esc_html__( 'Failed to schedule backup', 'backupease' ) ) );
		}
		
		$next_scheduled = $scheduler->get_next_scheduled();
		
		Logger::info( sprintf( 'Backup scheduled: %s at %s', $frequency, $time ) );
		
		wp_send_json_success( [
			'message'        => esc_html__( 'Backup scheduled successfully', 'backupease' ),
			'next_scheduled' => $next_scheduled ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_scheduled ) : '',
		] );
	}
	
	/**
	 * AJAX handler: Unschedule backup
	 *
	 * @return void
	 */
	public function ajax_unschedule_backup(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'unschedule_backup' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		// Update settings
		$settings                     = self::get_settings();
		$settings['schedule_enabled'] = false;
		self::save_settings( $settings );
		
		// Unschedule the backup
		$scheduler = self::$features->get_scheduler();
		$scheduler->unschedule_backup();
		
		Logger::info( 'Backup schedule disabled' );
		
		wp_send_json_success( [ 'message' => esc_html__( 'Schedule disabled successfully', 'backupease' ) ] );
	}
	
	/**
	 * AJAX handler: Save schedule settings (notifications)
	 *
	 * @return void
	 */
	public function ajax_save_schedule_settings(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save_schedule_settings' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$notifications = isset( $_POST['notifications'] ) && '1' === $_POST['notifications'];
		$email         = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : get_option( 'admin_email' );
		$failure_only  = isset( $_POST['failure_only'] ) && '1' === $_POST['failure_only'];

		// Validate email only when notifications are enabled
		if ( $notifications && !is_email( $email ) ) {
			wp_send_json_error( new WP_Error( 'invalid_email', esc_html__( 'Invalid email address', 'backupease' ) ) );
		}

		// Save to settings
		$settings                                    = self::get_settings();
		$settings['schedule_notifications']          = $notifications;
		$settings['schedule_email']                  = $email;
		$settings['schedule_notifications_failure_only'] = $failure_only;
		self::save_settings( $settings );
		
		Logger::info( 'Schedule notification settings saved' );
		
		wp_send_json_success( [ 'message' => esc_html__( 'Notification settings saved successfully', 'backupease' ) ] );
	}
	
	/**
	 * AJAX handler: Recalculate sizes
	 *
	 * @return void
	 */
	public function ajax_recalculate_sizes(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'recalculate_sizes' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$file_handler = FileHandler::get_instance();
		
		// Clear the cache first
		$file_handler->clear_size_cache();
		
		// Get database size (force recalculation)
		$db_size = $file_handler->get_database_size( true );
		if ( is_wp_error( $db_size ) ) {
			$db_size_formatted = __( 'Unable to calculate', 'backupease' );
		} else {
			$db_size_formatted = $file_handler->format_bytes( $db_size );
		}
		
		// Get files size (force recalculation)
		$exclusions = self::$features->get_exclusions()->get_exclusions();
		$files_size = $file_handler->get_directory_size( Paths::get_site_root(), $exclusions, true );
		
		if ( is_wp_error( $files_size ) ) {
			$files_size_formatted = __( 'Unable to calculate', 'backupease' );
		} else {
			$files_size_formatted = $file_handler->format_bytes( $files_size );
		}
		
		// Store calculation timestamp
		update_option( 'backupease_last_size_calc', time() );
		
		wp_send_json_success( [
			'database_size' => $db_size_formatted,
			'files_size'    => $files_size_formatted,
			'timestamp'     => time(),
		] );
	}
	
	/**
	 * AJAX handler for re-detecting WP-CLI
	 *
	 * @return void
	 */
	public function ajax_redetect_wpcli(): void {
		// Security checks
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'redetect_wpcli' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		// Refresh server capabilities first (exec() availability affects WP-CLI eligibility)
		ServerCapabilities::detect_and_store();
		
		// Re-run WP-CLI detection
		$wpcli_path = self::detect_wpcli();
		
		// Resolve PHP CLI binary (needed for WP-CLI execution on CGI/FastCGI servers)
		$php_cli_path = self::resolve_php_cli_binary();

		// Update settings
		$settings                  = self::get_settings();
		$settings['wpcli_enabled'] = ! empty( $wpcli_path );
		$settings['wpcli_path']    = $wpcli_path;
		$settings['php_cli_path']  = $php_cli_path;
		self::save_settings( $settings );

		if ( ! empty( $wpcli_path ) ) {
			wp_send_json_success( [
				'message'   => esc_html__( 'WP-CLI detected successfully!', 'backupease' ),
				'available' => true,
				'path'      => $wpcli_path,
			] );
		} else {
			// Provide diagnostic info
			$reason = '';
			if ( !function_exists( 'shell_exec' ) ) {
				$reason = esc_html__( 'shell_exec() function does not exist', 'backupease' );
			} else {
				$disabled_functions = ini_get( 'disable_functions' );
				if ( $disabled_functions && false !== stripos( $disabled_functions, 'shell_exec' ) ) {
					$reason = esc_html__( 'shell_exec() is disabled in php.ini', 'backupease' );
				} else {
					$reason = esc_html__( 'WP-CLI executable not found in /usr/local/bin/wp, /usr/bin/wp, or system PATH', 'backupease' );
				}
			}
			
			wp_send_json_success( [
				'message'   => esc_html__( 'WP-CLI not detected.', 'backupease' ),
				'available' => false,
				'reason'    => $reason,
			] );
		}
	}
	
	/**
	 * AJAX handler for running the full backup in a single long-running request.
	 *
	 * This replaces the many-short-AJAX-requests pattern with one request that
	 * completes the entire backup. The JS frontend polls progress via the
	 * existing check_status endpoint.
	 *
	 * @return void
	 */
	public function ajax_run_full_backup(): void {
		// Security checks
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'run_full_backup' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}

		// Allow up to 15 minutes for the full backup to complete
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 900 );
		ignore_user_abort( true );

		$engine = BackupEngine::get_instance();
		$result = $engine->run_full_backup();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler for processing backup steps
	 *
	 * @return void
	 */
	public function ajax_process_step(): void {
		// Security checks
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'process_step' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$engine = BackupEngine::get_instance();
		$config = $engine->get_aggressiveness_config();
		// Give the AJAX request 10 extra seconds beyond the configured step limit
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( (int) $config['max_execution_time'] + 10 );
		$result = $engine->process_backup_step();
		
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result );
		}
		
		wp_send_json_success( $result );
	}
	
	/**
	 * AJAX handler for canceling backup
	 *
	 * @return void
	 */
	public function ajax_cancel_backup(): void {
		// Security checks
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'cancel_backup' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$engine = BackupEngine::get_instance();
		$result = $engine->cancel_backup();
		
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result );
		}
		
		wp_send_json_success( $result );
	}
	
	/**
	 * AJAX handler for downloading backup files
	 */
	public function ajax_download_backup(): void {
		// Security checks
		if ( ! isset( $_GET['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_GET['security'] ) ), 'download_backup' ) ) {
			wp_die( esc_html__( 'Security check failed', 'backupease' ), '', [ 'response' => 403 ] );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions', 'backupease' ), '', [ 'response' => 403 ] );
		}

		$backup_id = isset( $_GET['backup_id'] ) ? absint( $_GET['backup_id'] ) : 0;
		$file_type = isset( $_GET['file_type'] ) ? sanitize_key( wp_unslash( $_GET['file_type'] ) ) : 'zip';

		if ( ! $backup_id ) {
			wp_die( esc_html__( 'Invalid backup ID', 'backupease' ), '', [ 'response' => 400 ] );
		}

		// Get backup file path
		$file_key  = 'db' === $file_type ? '_backupease_db_file' : '_backupease_zip_file';
		$file_path = get_post_meta( $backup_id, $file_key, true );

		if ( !$file_path || ! file_exists( $file_path ) ) {
			wp_die( esc_html__( 'Backup file not found', 'backupease' ), '', [ 'response' => 404 ] );
		}

		// Security: ensure the file is within the staging directory to prevent arbitrary file reads
		$staging_dir      = FileHandler::get_instance()->get_staging_dir();
		$real_file_path   = realpath( $file_path );
		$real_staging_dir = realpath( $staging_dir );
		if ( false === $real_file_path || false === $real_staging_dir || 0 !== strpos( $real_file_path, trailingslashit( $real_staging_dir ) ) ) {
			wp_die( esc_html__( 'Invalid backup file path', 'backupease' ), '', [ 'response' => 403 ] );
		}

		// Verify file is readable
		if ( ! is_readable( $file_path ) ) {
			wp_die( esc_html__( 'Backup file is not readable', 'backupease' ), '', [ 'response' => 403 ] );
		}

		$file_size = filesize( $file_path );
		if ( false === $file_size ) {
			wp_die( esc_html__( 'Cannot determine file size', 'backupease' ), '', [ 'response' => 500 ] );
		}

		// Only attempt direct web server serving for ZIP files.
		// SQL files are routinely blocked by server-level rules (mod_security, Nginx
		// deny rules, etc.) regardless of directory .htaccess, so always stream them
		// through PHP to avoid a 403 on the resulting redirect URL.
		if ( 'db' !== $file_type ) {
			$direct_url = FileHandler::get_instance()->create_direct_download_link( $file_path );

			if ( ! is_wp_error( $direct_url ) ) {
				// Opportunistic cleanup of expired download links
				FileHandler::get_instance()->cleanup_download_links();

				// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
				wp_redirect( $direct_url );
				exit;
			}
		}

		// Fallback: stream through PHP with Range support (for hosts where link()/symlink() unavailable)

		// Clear ALL output buffers to prevent memory issues with large files
		// WordPress and plugins may have multiple nested buffers
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		
		// Disable time limit for large files
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 0 );
		
		// Disable output buffering and compression for streaming
		// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- required for chunked file download streaming.
		@ini_set( 'zlib.output_compression', 'Off' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- required for chunked file download streaming.
		@ini_set( 'implicit_flush', 1 );
		
		// Tell the browser not to timeout
		ignore_user_abort( false );
		
		// Generate ETag for cache validation and resumable downloads
		$etag = $this->generate_etag( $file_path, $file_size );

		// Common headers for all responses (range and non-range)
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . basename( $file_path ) . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Pragma: public' );
		header( 'Expires: 0' );
		header( 'X-Accel-Buffering: no' ); // Nginx: disable proxy buffering
		header( 'Accept-Ranges: bytes' );
		header( 'ETag: ' . $etag );

		// Determine if this is a range request (resumable download)
		$range            = null;
		$is_range_request = isset( $_SERVER['HTTP_RANGE'] );

		if ( $is_range_request ) {
			// Validate If-Range: if present and does not match, ignore the Range
			// header and serve the full file (per RFC 7233 section 3.2)
			$if_range_valid = true;

			if ( isset( $_SERVER['HTTP_IF_RANGE'] ) ) {
				$if_range = sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_RANGE'] ) );
				if ( $etag !== $if_range ) {
					$if_range_valid = false;
				}
			}

			if ( $if_range_valid ) {
				$range = $this->parse_range_header( $file_size );

				// Range header was present but unsatisfiable
				if ( null === $range ) {
					header( 'Content-Range: bytes */' . $file_size );
					status_header( 416 );
					exit;
				}
			}
		}

		if ( null !== $range ) {
			// Partial content response (resumable download)
			status_header( 206 );
			header( 'Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $file_size );
			header( 'Content-Length: ' . $range['length'] );
		} else {
			// Full file response
			header( 'Content-Length: ' . $file_size );
		}

		// Stream file in chunks
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file_path, 'rb' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'Cannot open backup file', 'backupease' ), '', [ 'response' => 500 ] );
		}

		// Seek to range start if partial content
		if ( null !== $range && 0 < $range['start'] ) {
			fseek( $handle, $range['start'] );
		}

		// Stream in 8MB chunks
		$chunk_size = 8 * 1024 * 1024;

		if ( null !== $range ) {
			// Range request: track bytes to stop at exact offset
			$bytes_remaining = $range['length'];

			while ( 0 < $bytes_remaining && ! feof( $handle ) ) {
				if ( connection_aborted() ) {
					break;
				}

				$read_size = min( $chunk_size, $bytes_remaining );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$data = fread( $handle, $read_size );
				if ( false === $data ) {
					break;
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file stream; escaping would corrupt the data.
				echo $data;
				flush();
				$bytes_remaining -= strlen( $data );
			}
		} else {
			// Full file: stream until EOF (no byte counter — safe for files > 2 GB on 32-bit PHP)
			while ( ! feof( $handle ) ) {
				if ( connection_aborted() ) {
					break;
				}

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.AlternativeFunctions.file_system_operations_fread
				echo fread( $handle, $chunk_size );
				flush();
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		// Finish the request immediately. We deliberately do NOT call error_reporting()
		// here — modifying error_reporting at runtime can interfere with site debugging
		// (per WordPress.org plugin guidelines), and fastcgi_finish_request() / exit
		// already ends the request before any shutdown-time notices could leak into
		// the binary stream.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			exit;
		}
	}

	/**
	 * Generate an ETag for a file based on its size and modification time.
	 *
	 * Used for cache validation and If-Range header matching during
	 * resumable downloads. No content hashing — would be too slow for
	 * multi-GB backup files.
	 *
	 * @param string $file_path Absolute path to the file.
	 * @param int    $file_size File size in bytes.
	 *
	 * @return string Quoted ETag string per HTTP spec.
	 */
	private function generate_etag( string $file_path, int $file_size ): string {
		$mtime = filemtime( $file_path );

		return '"' . $file_size . '-' . $mtime . '"';
	}

	/**
	 * Parse and validate an HTTP Range header for a single byte range.
	 *
	 * Supports formats: bytes=START-END, bytes=START-, bytes=-SUFFIX.
	 * Multi-range requests (comma-separated) are rejected so the caller
	 * falls back to a full-file 200 response (safe per RFC 7233).
	 *
	 * @param int $file_size Total file size in bytes.
	 *
	 * @return array{start: int, end: int, length: int}|null Parsed range or null.
	 */
	private function parse_range_header( int $file_size ): ?array {
		if ( ! isset( $_SERVER['HTTP_RANGE'] ) ) {
			return null;
		}

		$range_header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) );

		// Must start with "bytes="
		if ( 0 !== strpos( $range_header, 'bytes=' ) ) {
			return null;
		}

		$range_spec = substr( $range_header, 6 );

		// Reject multi-range requests (contain commas)
		if ( false !== strpos( $range_spec, ',' ) ) {
			return null;
		}

		// Parse the single range
		if ( ! preg_match( '/^(\d*)-(\d*)$/', $range_spec, $matches ) ) {
			return null;
		}

		$start_str = $matches[1];
		$end_str   = $matches[2];

		if ( '' === $start_str && '' === $end_str ) {
			return null;
		}

		if ( '' === $start_str ) {
			// Suffix range: bytes=-500 means last 500 bytes
			$suffix_length = (int) $end_str;
			if ( 0 >= $suffix_length ) {
				return null;
			}
			$start = max( 0, $file_size - $suffix_length );
			$end   = $file_size - 1;
		} elseif ( '' === $end_str ) {
			// Open-ended range: bytes=1000-
			$start = (int) $start_str;
			$end   = $file_size - 1;
		} else {
			// Explicit range: bytes=1000-2000
			$start = (int) $start_str;
			$end   = (int) $end_str;
		}

		// Validate: start must be within file, end must not precede start
		if ( $start >= $file_size || $start > $end ) {
			return null;
		}

		// Clamp end to last byte
		$end = min( $end, $file_size - 1 );

		return [
			'start'  => $start,
			'end'    => $end,
			'length' => $end - $start + 1,
		];
	}

	/**
	 * AJAX handler for deleting backup
	 */
	public function ajax_delete_backup(): void {
		// Security checks
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'delete_backup' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Security check failed', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions', 'backupease' ) ) );
		}
		
		$backup_id = isset( $_POST['backup_id'] ) ? absint( $_POST['backup_id'] ) : 0;
		
		if ( ! $backup_id ) {
			wp_send_json_error( new WP_Error( 'invalid_id', esc_html__( 'Invalid backup ID', 'backupease' ) ) );
		}
		
		// Get provider parameter (optional - defaults to 'all' for backward compatibility)
		$provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : 'all';
		
		// Delete backup from specific provider or all providers
		if ( 'all' === $provider ) {
			// Delete from all providers (original behavior)
			$result = BackupHistory::delete_backup( $backup_id );
			
			if ( ! $result ) {
				wp_send_json_error( new WP_Error( 'delete_failed', esc_html__( 'Failed to delete backup', 'backupease' ) ) );
			}
			
			Logger::info( sprintf( 'Backup #%d deleted from all storage locations', $backup_id ) );
			
			wp_send_json_success( [
				'message'            => __( 'Backup deleted successfully from all storage locations', 'backupease' ),
				'removed_completely' => true,
			] );
		} else {
			// Delete from specific provider
			$result = BackupHistory::delete_backup_from_provider( $backup_id, $provider );
			
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( $result );
			}
			
			if ( ! $result ) {
				/* translators: %s: storage provider name */
				wp_send_json_error( new WP_Error( 'delete_failed', sprintf( __( 'Failed to delete backup from %s', 'backupease' ), $provider ) ) );
			}
			
			// Check if backup was removed completely (no storage locations left)
			$backup             = get_post( $backup_id );
			$removed_completely = ! $backup || BackupHistory::POST_TYPE !== $backup->post_type;
			
			$provider_label = 'local' === $provider ? __( 'Local', 'backupease' ) : ucfirst( $provider );
			
			Logger::info( sprintf( 'Backup #%d deleted from %s', $backup_id, $provider_label ) );
			
			wp_send_json_success( [
				/* translators: %s: storage provider label (e.g. "Local", "Google Drive") */
				'message'            => sprintf( __( 'Backup deleted successfully from %s', 'backupease' ), $provider_label ),
				'removed_completely' => $removed_completely,
			] );
		}
	}
	
	/**
	 * Render pagination HTML for the Recent Backups table
	 *
	 * @param int $current_page Current page number
	 * @param int $total_pages Total number of pages
	 *
	 * @return string Pagination HTML
	 */
	public function render_pagination_html( int $current_page, int $total_pages ): string {
		if ( $total_pages <= 1 ) {
			return '';
		}

		// Determine which page numbers to display (max 7 slots including ellipsis)
		$max_visible = 7;

		if ( $total_pages <= $max_visible ) {
			// Show all pages when total is small
			$pages_to_show = range( 1, $total_pages );
		} elseif ( $current_page <= 4 ) {
			// Near start: 1 2 3 4 5 ... N
			$pages_to_show = [ 1, 2, 3, 4, 5, '...', $total_pages ];
		} elseif ( $current_page >= $total_pages - 3 ) {
			// Near end: 1 ... N-4 N-3 N-2 N-1 N
			$pages_to_show = [ 1, '...', $total_pages - 4, $total_pages - 3, $total_pages - 2, $total_pages - 1, $total_pages ];
		} else {
			// Middle: 1 ... cur-1 cur cur+1 ... N
			$pages_to_show = [ 1, '...', $current_page - 1, $current_page, $current_page + 1, '...', $total_pages ];
		}

		// Build pagination nav
		$is_first = ( 1 === $current_page );
		$is_last = ( $total_pages === $current_page );

		$html = '<nav class="backupease-pagination" aria-label="' . esc_attr__( 'Backup history pages', 'backupease' ) . '">';

		// First button
		$html .= '<button type="button" class="button backupease-page-btn backupease-page-nav" data-page="1"';
		if ( $is_first ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'First page', 'backupease' ) . '">&laquo;</button>';

		// Previous button
		$prev_page = max( 1, $current_page - 1 );
		$html .= '<button type="button" class="button backupease-page-btn backupease-page-nav" data-page="' . esc_attr( $prev_page ) . '"';
		if ( $is_first ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'Previous page', 'backupease' ) . '">&lsaquo;</button>';

		// Page number slots
		foreach ( $pages_to_show as $page ) {
			if ( '...' === $page ) {
				$html .= '<span class="backupease-page-ellipsis" aria-hidden="true">&hellip;</span>';
			} else {
				$is_current = ( $page === $current_page );
				$html .= '<button type="button" class="button backupease-page-btn" data-page="' . esc_attr( $page ) . '"';
				if ( $is_current ) {
					$html .= ' aria-current="page" disabled';
				}
				// translators: %d is the page number.
				$html .= ' aria-label="' . esc_attr( sprintf( __( 'Page %d', 'backupease' ), $page ) ) . '">' . esc_html( $page ) . '</button>';
			}
		}

		// Next button
		$next_page = min( $total_pages, $current_page + 1 );
		$html .= '<button type="button" class="button backupease-page-btn backupease-page-nav" data-page="' . esc_attr( $next_page ) . '"';
		if ( $is_last ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'Next page', 'backupease' ) . '">&rsaquo;</button>';

		// Last button
		$html .= '<button type="button" class="button backupease-page-btn backupease-page-nav" data-page="' . esc_attr( $total_pages ) . '"';
		if ( $is_last ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'Last page', 'backupease' ) . '">&raquo;</button>';

		$html .= '</nav>';

		return $html;
	}

	/**
	 * AJAX handler: Return rendered HTML for the Recent Backups table (or empty-state paragraph).
	 *
	 * @return void
	 */
	public function ajax_get_recent_backups(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'get_recent_backups' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Security check failed.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions.', 'backupease' ) ) );
		}

		// Get pagination parameters from POST
		$per_page = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 10;
		// Validate per_page value
		if ( ! in_array( $per_page, [ 10, 20, 50 ], true ) ) {
			$per_page = 10;
		}
		$page = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
		if ( $page < 1 ) {
			$page = 1;
		}

		// Get total count and calculate pages
		$total = BackupHistory::get_backup_count();
		$total_pages = (int) ceil( $total / $per_page );

		// Fetch backups for current page
		$backups = BackupHistory::get_recent_backups( $per_page, $page );
		
		$storage_labels = [
			'local'       => __( 'Local Server', 'backupease' ),
			'googledrive' => __( 'Google Drive', 'backupease' ),
		];
		$storage_labels = apply_filters( 'backupease_storage_labels', $storage_labels );
		
		if ( empty( $backups ) ) {
			wp_send_json_success( [
				'has_backups' => false,
				'html'        => '<p class="backupease-empty-state"><span class="dashicons dashicons-info"></span>' .
								 esc_html__( 'No backups found. Create your first backup from the Manual Backup tab.', 'backupease' ) .
								 '</p>',
			] );
		}

		ob_start();
		include BACKUPEASE_DIR . 'partials/recent-backups-table.php';
		$html = ob_get_clean();

		// Append pagination controls
		$html .= $this->render_pagination_html( $page, $total_pages );

		wp_send_json_success( [
			'has_backups'  => true,
			'html'         => $html,
			'current_page' => $page,
			'total_pages'  => $total_pages,
			'per_page'     => $per_page,
		] );
	}
	
	/**
	 * AJAX handler: Get backup log contents
	 *
	 * @return void
	 */
	public function ajax_get_backup_log(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'get_backup_log' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$logger  = Logger::get_instance();
		$content = $logger->get_log_contents();
		
		wp_send_json_success( [
			'log' => $content,
		] );
	}
	
	/**
	 * AJAX handler: Manually run backup retention cleanup
	 *
	 * @return void
	 */
	public function ajax_run_cleanup(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'run_cleanup' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$result = BackupHistory::cleanup_old_backups();
		
		Logger::info( 'Manual cleanup triggered: ' . $result['message'] );
		
		wp_send_json_success( [
			'message' => $result['message'],
			'deleted' => $result['deleted'],
			'kept'    => $result['kept'],
		] );
	}
	
	/**
	 * AJAX handler: Preview orphaned files without deleting them
	 *
	 * @return void
	 */
	public function ajax_get_cleanup_preview(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'get_cleanup_preview' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$info = BackupHistory::get_orphaned_files_info();
		
		wp_send_json_success( [
			'count'          => $info['count'],
			'size'           => $info['size'],
			'size_formatted' => BackupHistory::format_size( $info['size'] ),
		] );
	}
	
	/**
	 * AJAX handler: Clear the backup log file
	 *
	 * @return void
	 */
	public function ajax_clear_backup_log(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'clear_backup_log' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$logger = Logger::get_instance();
		$logger->clear_log();
		
		wp_send_json_success( [ 'message' => esc_html__( 'Log cleared successfully', 'backupease' ) ] );
	}
	
	/**
	 * AJAX handler: Save excluded database tables
	 *
	 * @return void
	 */
	public function ajax_save_excluded_tables(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save_settings' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}
		
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}
		
		$excluded_tables = isset( $_POST['excluded_tables'] )
			? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['excluded_tables'] ) )
			: [];
		
		$settings                    = self::get_settings();
		$settings['excluded_tables'] = $excluded_tables;
		self::save_settings( $settings );
		
		Logger::info( 'Table exclusions saved: ' . ( empty( $excluded_tables ) ? 'none' : implode( ', ', $excluded_tables ) ) );
		
		wp_send_json_success( [ 'message' => esc_html__( 'Table exclusions saved successfully', 'backupease' ) ] );
	}
	
	/**
	 * AJAX handler: Download the backup log file
	 *
	 * @return void
	 */
	public function ajax_download_backup_log(): void {
		if ( ! isset( $_GET['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_GET['security'] ) ), 'download_backup_log' ) ) {
			wp_die( esc_html__( 'Security check failed', 'backupease' ), '', [ 'response' => 403 ] );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions', 'backupease' ), '', [ 'response' => 403 ] );
		}

		$log_file = Logger::get_instance()->get_log_path();

		if ( ! file_exists( $log_file ) ) {
			wp_die( esc_html__( 'Log file does not exist yet', 'backupease' ), '', [ 'response' => 404 ] );
		}

		if ( ! is_readable( $log_file ) ) {
			wp_die( esc_html__( 'Log file is not readable', 'backupease' ), '', [ 'response' => 403 ] );
		}

		$file_size = filesize( $log_file );
		if ( false === $file_size ) {
			wp_die( esc_html__( 'Cannot determine log file size', 'backupease' ), '', [ 'response' => 500 ] );
		}
		
		if ( ob_get_level() ) {
			ob_end_clean();
		}
		
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="backupease.log"' );
		header( 'Content-Length: ' . $file_size );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Pragma: public' );
		header( 'Expires: 0' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $log_file, 'rb' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'Cannot open log file', 'backupease' ), '', [ 'response' => 500 ] );
		}

		$chunk_size = 8 * 1024 * 1024;
		while ( ! feof( $handle ) ) {
			echo fread( $handle, $chunk_size ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.AlternativeFunctions.file_system_operations_fread
			flush();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		exit;
	}
	
	/**
	 * AJAX: Retry uploading a backup to a failed destination.
	 *
	 * Returns immediately after firing a non-blocking loopback request so that
	 * reverse-proxy gateway timeouts (Cloudflare 504 etc.) never affect the upload.
	 * The loopback runs `ajax_do_retry_upload()` server-to-server — no browser
	 * connection is held open. Progress is delivered to the client via the existing
	 * SSE stream (`ajax_stream_upload_progress`).
	 *
	 * @return void
	 */
	public function ajax_retry_upload(): void {
		check_ajax_referer( 'backupease_security', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions', 'backupease' ) ] );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? (int) $_POST['backup_id'] : 0;
		$provider  = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';

		if ( ! $backup_id || ! $provider ) {
			wp_send_json_error( [ 'message' => __( 'Missing required parameters', 'backupease' ) ] );
		}

		$backup = get_post( $backup_id );
		if ( ! $backup || 'backupease_backup' !== $backup->post_type ) {
			wp_send_json_error( [ 'message' => __( 'Backup not found', 'backupease' ) ] );
		}

		$db_file  = (string) get_post_meta( $backup_id, '_backupease_db_file', true );
		$zip_file = (string) get_post_meta( $backup_id, '_backupease_zip_file', true );

		if ( ( empty( $db_file ) || ! file_exists( $db_file ) ) && ( empty( $zip_file ) || ! file_exists( $zip_file ) ) ) {
			wp_send_json_error( [ 'message' => __( 'Backup files not found', 'backupease' ) ] );
		}

		// Seed the progress transient immediately so polls have something to read.
		set_transient( 'backupease_upload_progress_' . $backup_id, [
			'status'   => 'uploading',
			'progress' => 0,
			'phase'    => __( 'Starting upload...', 'backupease' ),
			'uploaded' => 0,
			'total'    => 0,
		], 7200 );

		// Forward the current request's cookies so the loopback can authenticate the nonce.
		// Without cookies, wp_get_current_user() returns user 0 and check_ajax_referer() fails.
		$cookies = [];
		foreach ( $_COOKIE as $cookie_name => $cookie_value ) {
			$cookies[] = new \WP_Http_Cookie(
				[
					'name'  => sanitize_text_field( $cookie_name ),
					'value' => sanitize_text_field( wp_unslash( $cookie_value ) ),
				]
			);
		}

		// Fire a non-blocking loopback request to perform the actual upload in the background.
		// Because it is server-to-server, no Cloudflare/nginx gateway timeout applies.
		// WordPress core uses the same pattern for spawning WP-Cron (see spawn_cron()).
		$loopback_result = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			[
				'blocking'  => false,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, consumed here; matches spawn_cron() pattern.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'timeout'   => 0.01,
				'cookies'   => $cookies,
				'body'      => [
					'action'    => 'backupease_do_retry_upload',
					'security'  => wp_create_nonce( 'backupease_security' ),
					'backup_id' => $backup_id,
					'provider'  => $provider,
				],
			]
		);

		if ( is_wp_error( $loopback_result ) ) {
			set_transient( 'backupease_upload_progress_' . $backup_id, [
				'status' => 'error',
				'phase'  => __( 'Failed to start background upload. Please try again.', 'backupease' ),
			], 60 );
			wp_send_json_error( [ 'message' => $loopback_result->get_error_message() ] );
		}

		wp_send_json_success( [ 'status' => 'started' ] );
	}
	
	/**
	 * AJAX: Return the current upload progress for a specific on-demand / retry upload.
	 *
	 * Reads the `backupease_upload_progress_{backup_id}` transient and returns it
	 * as JSON. Each call completes in <50ms — no long-lived connection, no proxy timeout.
	 *
	 * @return void
	 */
	public function ajax_get_upload_progress(): void {
		check_ajax_referer( 'backupease_security', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions', 'backupease' ) ] );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? (int) $_POST['backup_id'] : 0;
		if ( ! $backup_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid backup ID', 'backupease' ) ] );
		}

		$state = get_transient( 'backupease_upload_progress_' . $backup_id );
		if ( false === $state ) {
			$state = [ 'status' => 'uploading', 'progress' => 0 ];
		}

		wp_send_json_success( $state );
	}

	/**
	 * AJAX: Background worker — performs the actual retry upload without a browser connection.
	 *
	 * Called via a non-blocking loopback from ajax_retry_upload(). Because there is no
	 * browser-facing HTTP connection, reverse-proxy gateway timeouts (Cloudflare 504, nginx)
	 * never apply. Progress is written to the backupease_upload_progress_{id} transient so
	 * the SSE stream (ajax_stream_upload_progress) can deliver it to the client in real time.
	 * On completion, the transient also carries actions_html so the JS can update the row.
	 *
	 * @return void
	 */
	public function ajax_do_retry_upload(): void {
		check_ajax_referer( 'backupease_security', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			die();
		}

		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- background upload worker, no browser connection
		set_time_limit( 0 );
		ignore_user_abort( true );
		// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- background worker uploads large files; no user-facing request.
		ini_set( 'memory_limit', '-1' );

		$backup_id = isset( $_POST['backup_id'] ) ? (int) $_POST['backup_id'] : 0;
		$provider  = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';

		if ( ! $backup_id || ! $provider ) {
			die();
		}

		$backup = get_post( $backup_id );
		if ( ! $backup || 'backupease_backup' !== $backup->post_type ) {
			set_transient( 'backupease_upload_progress_' . $backup_id, [
				'status' => 'error',
				'phase'  => __( 'Backup not found', 'backupease' ),
			], 60 );
			die();
		}

		$db_file  = (string) get_post_meta( $backup_id, '_backupease_db_file', true );
		$zip_file = (string) get_post_meta( $backup_id, '_backupease_zip_file', true );

		if ( ( empty( $db_file ) || ! file_exists( $db_file ) ) && ( empty( $zip_file ) || ! file_exists( $zip_file ) ) ) {
			set_transient( 'backupease_upload_progress_' . $backup_id, [
				'status' => 'error',
				'phase'  => __( 'Backup files not found', 'backupease' ),
			], 60 );
			die();
		}

		$upload_success = false;
		$error_message  = '';

		if ( 'googledrive' === $provider ) {
			$upload_success = $this->retry_upload_to_googledrive( $backup_id, $db_file, $zip_file, $error_message );
		} else {
			$result = apply_filters( 'backupease_retry_upload_to_destination', null, $provider, $backup_id, $db_file, $zip_file );
			if ( is_array( $result ) ) {
				$upload_success = $result['success'] ?? false;
				$error_message  = $result['error'] ?? '';
			} else {
				$error_message = __( 'Provider not available', 'backupease' );
			}
		}

		if ( ! $upload_success ) {
			set_transient( 'backupease_upload_progress_' . $backup_id, [
				'status' => 'error',
				'phase'  => $error_message,
			], 60 );
			die();
		}

		// Update post meta on success.
		$storage_locations = get_post_meta( $backup_id, '_backupease_storage_locations', true );
		if ( ! is_array( $storage_locations ) ) {
			$storage_locations = [];
		}
		if ( ! in_array( $provider, $storage_locations, true ) ) {
			$storage_locations[] = $provider;
			update_post_meta( $backup_id, '_backupease_storage_locations', $storage_locations );
		}

		$failed_destinations = get_post_meta( $backup_id, '_backupease_failed_destinations', true );
		if ( is_array( $failed_destinations ) ) {
			$failed_destinations = array_diff( $failed_destinations, [ $provider ] );
			if ( ! empty( $failed_destinations ) ) {
				update_post_meta( $backup_id, '_backupease_failed_destinations', $failed_destinations );
			} else {
				delete_post_meta( $backup_id, '_backupease_failed_destinations' );
			}
		}

		if ( 'googledrive' === $provider ) {
			$current_settings = self::get_settings();
			if ( isset( $current_settings['google_drive_auth_error'] ) ) {
				unset( $current_settings['google_drive_auth_error'], $current_settings['google_drive_auth_error_time'] );
				self::save_settings( $current_settings );
			}
		}

		// Build actions HTML and embed it in the completion transient so the SSE stream
		// delivers it to the browser in a single event — no extra AJAX round-trip needed.
		$storage_labels = apply_filters( 'backupease_storage_labels', [
			'local'       => __( 'Local Server', 'backupease' ),
			'googledrive' => __( 'Google Drive', 'backupease' ),
		] );

		$actions_html = '';
		$backup       = get_post( $backup_id );
		if ( $backup && BackupHistory::POST_TYPE === $backup->post_type ) {
			ob_start();
			foreach ( $storage_locations as $p ) {
				?>
				<button type="button" class="button button-small button-link-delete backupease-delete-from-provider"
						data-backup-id="<?php echo esc_attr( (string) $backup_id ); ?>"
						data-provider="<?php echo esc_attr( $p ); ?>"
						title="<?php /* translators: %s: storage provider name (e.g. Google Drive, Dropbox) */ echo esc_attr( sprintf( __( 'Delete %s', 'backupease' ), $storage_labels[ $p ] ?? ucfirst( $p ) ) ); ?>">
					<span class="dashicons dashicons-trash"></span>
					<?php /* translators: %s: storage provider name (e.g. Google Drive, Dropbox) */ echo esc_html( sprintf( __( 'Delete %s', 'backupease' ), $storage_labels[ $p ] ?? ucfirst( $p ) ) ); ?>
				</button>
				<?php
			}
			$actions_html = ob_get_clean();
		}

		set_transient( 'backupease_upload_progress_' . $backup_id, [
			'status'       => 'complete',
			'progress'     => 100,
			'phase'        => __( 'Upload complete', 'backupease' ),
			'message'      => sprintf(
				/* translators: %s: storage provider name (e.g. Google Drive, Dropbox) */
				__( 'Upload to %s completed', 'backupease' ),
				$storage_labels[ $provider ] ?? ucfirst( $provider )
			),
			'actions_html' => $actions_html,
		], 60 );

		die();
	}

	/**
	 * Retry upload to Google Drive
	 *
	 * @param int     $backup_id Backup post ID
	 * @param string  $db_file Path to database SQL file
	 * @param string  $zip_file Path to files archive
	 * @param string &$error_message Error message passed by reference
	 *
	 * @return bool True on success, false on failure
	 */
	private function retry_upload_to_googledrive( int $backup_id, string $db_file, string $zip_file, string &$error_message ): bool {
		$settings = self::get_settings();
		$drive    = new StorageProviders\GoogleDrive();
		
		// Validate folder_id
		$folder_id = $settings['google_drive_folder_id'] ?? '';
		if ( ! empty( $folder_id ) && !preg_match( '/^[a-zA-Z0-9_-]{20,}$/', $folder_id ) ) {
			Logger::warning( 'Invalid Google Drive folder ID configured; falling back to root folder' );
			$folder_id = '';
		}
		
		// Authenticate
		$credentials = [
			'access_token'  => $settings['google_drive_token'] ?? '',
			'refresh_token' => $settings['google_drive_refresh'] ?? '',
			'client_id'     => $settings['google_drive_client_id'] ?? '',
			'client_secret' => $settings['google_drive_client_secret'] ?? '',
			'folder_id'     => $folder_id,
		];
		
		$auth_result = $drive->authenticate( $credentials );
		if ( is_wp_error( $auth_result ) ) {
			// translators: %s is the authentication error message.
			$error_message = sprintf( __( 'Google Drive authentication failed: %s', 'backupease' ), $auth_result->get_error_message() );
			Logger::error( $error_message );

			return false;
		}
		
		// Calculate proportional progress slots so each file occupies the right share of 0–100%.
		$db_exists  = ! empty( $db_file )  && file_exists( $db_file );
		$zip_exists = ! empty( $zip_file ) && file_exists( $zip_file );
		$db_size    = $db_exists  ? (int) @filesize( $db_file )  : 0;
		$zip_size   = $zip_exists ? (int) @filesize( $zip_file ) : 0;
		$total_size = $db_size + $zip_size;
		$db_end_pct = ( $db_size > 0 && $total_size > 0 ) ? round( ( $db_size / $total_size ) * 100.0, 1 ) : 100.0;

		// Upload database file if exists
		if ( $db_exists ) {
			$result = $drive->upload_file( $db_file, basename( $db_file ), [
				'progress_start' => 0.0,
				'progress_end'   => $db_end_pct,
				'backup_id'      => $backup_id,
			] );
			if ( is_wp_error( $result ) ) {
				// translators: %s is the upload error message.
				$error_message = sprintf( __( 'Failed to upload database: %s', 'backupease' ), $result->get_error_message() );
				Logger::error( $error_message );

				return false;
			}

			// Save file ID for later deletion
			if ( isset( $result['id'] ) ) {
				update_post_meta( $backup_id, '_backupease_googledrive_db_file_id', $result['id'] );
			}
		}

		// Upload zip file if exists
		if ( $zip_exists ) {
			$result = $drive->upload_file( $zip_file, basename( $zip_file ), [
				'progress_start' => $db_end_pct,
				'progress_end'   => 100.0,
				'backup_id'      => $backup_id,
			] );
			if ( is_wp_error( $result ) ) {
				// translators: %s is the upload error message.
				$error_message = sprintf( __( 'Failed to upload files archive: %s', 'backupease' ), $result->get_error_message() );
				Logger::error( $error_message );

				return false;
			}

			// Save file ID for later deletion
			if ( isset( $result['id'] ) ) {
				update_post_meta( $backup_id, '_backupease_googledrive_zip_file_id', $result['id'] );
			}
		}
		
		Logger::info( 'Backup retry upload to Google Drive completed successfully' );

		return true;
	}
}