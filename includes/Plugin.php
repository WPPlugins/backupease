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
	 * Whether the BackupEase Pro plugin is active.
	 *
	 * Pro defines `BACKUPEASE_PRO_VERSION` at file-load time, so this check
	 * is reliable from `plugins_loaded` onwards. Used by the Scheduler cap
	 * helper and the dashboard upsell.
	 *
	 * @return bool
	 */
	public static function is_pro_active(): bool {
		return defined( 'BACKUPEASE_PRO_VERSION' );
	}

	/**
	 * Plugin activation hook
	 *
	 * @return void
	 */
	public static function activate(): void {
		// Detect and store server capabilities first - detect_wpcli() reads
		// these results to decide whether exec() is available for WP-CLI mode.
		ServerCapabilities::detect_and_store();

		// Detect WP-CLI and PHP CLI binaries.
		$wpcli_path   = self::detect_wpcli();
		$php_cli_path = self::resolve_php_cli_binary();

		// Default settings used only for keys that are not already present.
		$default_settings = [
			'aggressiveness'       => 'medium',
			'wpcli_enabled'        => ! empty( $wpcli_path ),
			'wpcli_path'           => $wpcli_path,
			'php_cli_path'         => $php_cli_path,
			'storage_provider'     => 'local',
			'google_drive_token'   => '',
			'exclusions'           => \BackupEase\Features\Exclusions::get_default_exclusions(),
			'retention_enabled'    => true,
			'retention_policy'     => 'count',
			'retention_count'      => 5,
			'retention_days'       => 30,
			'schedule_email_theme' => 'auto',
		];

		// Merge defaults *into* any existing settings so user choices (aggressiveness,
		// exclusions, retention) survive a re-activation, but ALWAYS overwrite the
		// detection-derived keys with the freshly-detected values. add_option() is a
		// no-op when the option already exists, which previously left stale
		// wpcli_enabled = false values around after upgrades - that was the root
		// cause of the "WP-CLI shows disabled until I click Re-detect" bug.
		$existing_settings              = get_option( 'backupease_settings', [] );
		$merged_settings                = is_array( $existing_settings ) ? array_merge( $default_settings, $existing_settings ) : $default_settings;
		$merged_settings['wpcli_enabled'] = ! empty( $wpcli_path );
		$merged_settings['wpcli_path']    = $wpcli_path;
		$merged_settings['php_cli_path']  = $php_cli_path;

		// Retro-fit migration: ensure the plugin's own backup folder
		// (wp-content/uploads/backupease) is listed in saved exclusions for sites
		// that were installed before this default was introduced. Preserves any
		// user-added paths.
		$backupease_base_dir_relative = Paths::relative_to_site_root( Paths::get_base_dir()['basedir'] );
		if ( ! isset( $merged_settings['exclusions'] ) || ! is_array( $merged_settings['exclusions'] ) ) {
			$merged_settings['exclusions'] = [];
		}
		if ( ! in_array( $backupease_base_dir_relative, $merged_settings['exclusions'], true ) ) {
			$merged_settings['exclusions'][] = $backupease_base_dir_relative;
		}

		update_option( 'backupease_settings', $merged_settings );

		// Defensive second chance: schedule a one-shot re-detection on the next
		// admin page view. Activation hooks sometimes run in a different SAPI/env
		// context than normal admin requests (e.g. CGI/FastCGI workers with a
		// stripped PATH), which can cause false-negative WP-CLI detection. The
		// admin_init handler consumes this transient and re-runs detection in a
		// regular request context.
		set_transient( 'backupease_pending_wpcli_recheck', 1, HOUR_IN_SECONDS );

		// Create staging directory using FileHandler
		$file_handler = FileHandler::get_instance();
		$file_handler->create_staging_dir();
	}

	/**
	 * Re-run WP-CLI detection on the next admin page view after activation.
	 *
	 * Activation hooks sometimes run in a CGI/FastCGI worker whose environment
	 * differs from the regular admin request that subsequently renders the
	 * dashboard. If the activation-time detection returned a false negative,
	 * this handler corrects the stored settings the first time an administrator
	 * loads wp-admin, removing the need to click the "Re-detect WP-CLI" button.
	 *
	 * @return void
	 */
	public static function maybe_recheck_wpcli_after_activation(): void {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}
		if ( ! get_transient( 'backupease_pending_wpcli_recheck' ) ) {
			return;
		}

		// Consume the transient first so a failure in detection does not loop.
		delete_transient( 'backupease_pending_wpcli_recheck' );

		ServerCapabilities::detect_and_store();
		$wpcli_path   = self::detect_wpcli();
		$php_cli_path = self::resolve_php_cli_binary();

		$settings                   = self::get_settings();
		$settings['wpcli_enabled']  = ! empty( $wpcli_path );
		$settings['wpcli_path']     = $wpcli_path;
		$settings['php_cli_path']   = $php_cli_path;
		self::save_settings( $settings );
	}
	
	/**
	 * Plugin deactivation hook
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		// Clear the legacy global cron job (in case migration never ran).
		wp_clear_scheduled_hook( 'backupease_scheduled_backup' );

		// Clear all per-id scheduled-backup cron events.
		$schedules = get_option( 'backupease_schedules', [] );
		if ( is_array( $schedules ) ) {
			foreach ( array_keys( $schedules ) as $id ) {
				wp_clear_scheduled_hook( 'backupease_scheduled_backup_' . (string) $id );
			}
		}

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

		// Locate the binary. ServerCapabilities runs the full cascade (`which wp` then
		// common install paths) and returns only absolute paths that pass
		// is_executable(), so the webserver's shell - which may have a stripped PATH -
		// can always find whatever we return here.
		foreach ( ServerCapabilities::get_wp_cli_candidates() as $path ) {
			// Invoke WP-CLI via the CLI PHP binary to avoid CGI/FastCGI SAPI rejection.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
			$output = @shell_exec( escapeshellarg( $php_cli ) . ' ' . escapeshellarg( $path ) . ' --info --allow-root 2>&1' );

			// Check for 'WP-CLI version' specifically - the SAPI error message also
			// contains 'WP-CLI' which caused false-positive detection on CGI servers.
			if ( ! empty( $output ) && false !== strpos( $output, 'WP-CLI version' ) ) {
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
		add_action( 'admin_init', [ self::class, 'maybe_recheck_wpcli_after_activation' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		
		// AJAX handlers
		add_action( 'wp_ajax_backupease_save_settings', [ $this, 'ajax_save_settings' ] );
		add_action( 'wp_ajax_backupease_save_gd_creds', [ $this, 'ajax_save_gd_creds' ] );
		add_action( 'wp_ajax_backupease_start_backup', [ $this, 'ajax_start_backup' ] );
		add_action( 'wp_ajax_backupease_check_progress', [ $this, 'ajax_check_progress' ] );
		add_action( 'wp_ajax_backupease_stream_progress', [ $this, 'ajax_stream_progress' ] );
		add_action( 'wp_ajax_backupease_test_storage', [ $this, 'ajax_test_storage' ] );
		add_action( 'wp_ajax_backupease_test_google_credentials', [ $this, 'ajax_test_google_credentials' ] );
		add_action( 'wp_ajax_backupease_get_sizes', [ $this, 'ajax_get_sizes' ] );
		add_action( 'wp_ajax_backupease_get_file_tree', [ $this, 'ajax_get_file_tree' ] );
		add_action( 'wp_ajax_backupease_create_schedule', [ $this, 'ajax_create_schedule' ] );
		add_action( 'wp_ajax_backupease_update_schedule', [ $this, 'ajax_update_schedule' ] );
		add_action( 'wp_ajax_backupease_delete_schedule', [ $this, 'ajax_delete_schedule' ] );
		add_action( 'wp_ajax_backupease_toggle_schedule', [ $this, 'ajax_toggle_schedule' ] );
		add_action( 'wp_ajax_backupease_get_schedule', [ $this, 'ajax_get_schedule' ] );
		add_action( 'wp_ajax_backupease_save_schedule_settings', [ $this, 'ajax_save_schedule_settings' ] );
		add_action( 'wp_ajax_backupease_run_schedule_now', [ $this, 'ajax_run_schedule_now' ] );

		// One-shot migration from the legacy single-schedule settings.
		add_action( 'plugins_loaded', [ $this, 'maybe_migrate_schedules' ], 20 );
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
		add_action( 'wp_ajax_backupease_get_backup_log_history', [ $this, 'ajax_get_backup_log_history' ] );
		add_action( 'wp_ajax_backupease_save_theme', [ $this, 'ajax_save_theme' ] );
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
			// .pwp-app is the shared PrecisionWP framework scope; the legacy
			// .backupease-admin-page class stays for JS hooks + bespoke CSS.
			$classes .= ' backupease-admin-page pwp-app';

			// Mirror an explicit theme preference onto <body> so the wp-admin content
			// chrome behind the app (which sits above the data-theme'd wrapper in the
			// DOM) flips too. 'auto' adds no class - the JS resolves it client-side.
			$theme = self::get_admin_theme();
			if ( 'light' === $theme || 'dark' === $theme ) {
				$classes .= ' backupease-theme-' . $theme . ' pwp-theme-' . $theme;
			}
		}

		return $classes;
	}

	/**
	 * Get the current user's saved admin theme preference.
	 *
	 * @return string One of 'light', 'dark', or 'auto' (resolved client-side).
	 */
	public static function get_admin_theme(): string {
		$theme = get_user_meta( get_current_user_id(), 'backupease_admin_theme', true );

		return in_array( $theme, [ 'light', 'dark' ], true ) ? $theme : 'auto';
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
			BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png?ver=' . filemtime( BACKUPEASE_DIR . 'assets/img/backupease-logo.png' ),
			100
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
	 * Generate a one-time OAuth state token stored as a transient.
	 *
	 * WordPress nonces are user-tied and require cookie authentication to verify,
	 * which is not available when Google performs the cross-site redirect back to
	 * the REST endpoint. A transient carries the user ID independently of cookies.
	 *
	 * @return string Random state token.
	 */
	private static function generate_oauth_state(): string {
		$token   = wp_generate_password( 32, false );
		$user_id = get_current_user_id();
		set_transient( 'backupease_oauth_state_' . $token, $user_id, 10 * MINUTE_IN_SECONDS );
		return $token;
	}

	/**
	 * Register REST API routes
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			'backupease/v1',
			'/google/callback',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'handle_google_oauth_rest_callback' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * Handle Google OAuth callback via REST API endpoint.
	 *
	 * This endpoint receives the redirect from Google after the user grants access.
	 * Using a REST route avoids Wordfence WAF blocking the `iss=https://...` parameter
	 * that Google appends when redirecting back to a wp-admin URL.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 *
	 * @return void
	 */
	public function handle_google_oauth_rest_callback( \WP_REST_Request $request ): void {
		$redirect_base = add_query_arg( [ 'page' => 'backupease' ], admin_url( 'admin.php' ) );

		try {
			// Verify OAuth state via transient (cookie-free: nonces require cookie auth which
			// is unavailable for cross-site redirects from Google).
			$state   = sanitize_text_field( (string) $request->get_param( 'state' ) );
			$user_id = (int) get_transient( 'backupease_oauth_state_' . $state );

			if ( empty( $state ) || ! $user_id ) {
				wp_safe_redirect(
					add_query_arg(
						[ 'google_oauth_error' => rawurlencode( 'Invalid or expired OAuth state. Please try connecting again.' ) ],
						$redirect_base
					)
				);
				exit;
			}

			// Consume the one-time token.
			delete_transient( 'backupease_oauth_state_' . $state );

			// Verify the initiating user still has admin capability.
			if ( ! user_can( $user_id, 'manage_options' ) ) {
				wp_safe_redirect(
					add_query_arg(
						[ 'google_oauth_error' => rawurlencode( 'You do not have sufficient permissions.' ) ],
						$redirect_base
					)
				);
				exit;
			}

			// Check if the user denied access.
			$error = $request->get_param( 'error' );
			if ( ! empty( $error ) ) {
				$error_description = $request->get_param( 'error_description' );
				$error_message     = ! empty( $error_description )
					? sanitize_text_field( (string) $error_description )
					: sanitize_text_field( (string) $error );
				wp_safe_redirect(
					add_query_arg(
						[ 'google_oauth_error' => rawurlencode( $error_message ) ],
						$redirect_base
					)
				);
				exit;
			}

			// Require authorization code.
			$code = sanitize_text_field( (string) $request->get_param( 'code' ) );
			if ( empty( $code ) ) {
				wp_safe_redirect(
					add_query_arg(
						[ 'google_oauth_error' => rawurlencode( 'No authorization code received from Google.' ) ],
						$redirect_base
					)
				);
				exit;
			}

			// Load saved credentials.
			$settings = self::get_settings();
			if ( empty( $settings['google_drive_client_id'] ) || empty( $settings['google_drive_client_secret'] ) ) {
				wp_safe_redirect(
					add_query_arg(
						[ 'google_oauth_error' => rawurlencode( 'Google Drive credentials not configured.' ) ],
						$redirect_base
					)
				);
				exit;
			}

			// Exchange the authorization code for tokens.
			$api = new StorageProviders\GoogleDriveAPI();
			$api->set_credentials( [
				'client_id'     => $settings['google_drive_client_id'],
				'client_secret' => $settings['google_drive_client_secret'],
				'access_token'  => '',
				'refresh_token' => '',
			] );

			$redirect_uri = rest_url( 'backupease/v1/google/callback' );
			$result       = $api->exchange_code( $code, $redirect_uri );

			if ( is_wp_error( $result ) ) {
				wp_safe_redirect(
					add_query_arg(
						[ 'google_oauth_error' => rawurlencode( $result->get_error_message() ) ],
						$redirect_base
					)
				);
				exit;
			}

			// Persist tokens and clear any stale auth error.
			$settings['google_drive_token']   = $result['access_token'];
			$settings['google_drive_refresh'] = $result['refresh_token'] ?? '';
			$settings['google_drive_expires'] = time() + ( $result['expires_in'] ?? 3600 );
			unset( $settings['google_drive_auth_error'], $settings['google_drive_auth_error_time'] );
			self::save_settings( $settings );

			set_transient( 'backupease_oauth_success_' . get_current_user_id(), 1, 120 );
			wp_safe_redirect( $redirect_base . '#settings' );
			exit;

		} catch ( \Exception $e ) {
			wp_safe_redirect(
				add_query_arg(
					[ 'google_oauth_error' => rawurlencode( 'Error: ' . $e->getMessage() ) ],
					$redirect_base
				)
			);
			exit;
		}
	}

	/**
	 * Handle Google OAuth callback
	 *
	 * @return void
	 */
	public function handle_google_oauth_callback(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth redirect callback; CSRF is mitigated by the signed `state` transient validated below (see get_transient( 'backupease_oauth_state_' . $state )) and current_user_can('manage_options').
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
			// Verify OAuth state via transient (same mechanism as the REST callback handler).
			$state   = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
			$user_id = (int) get_transient( 'backupease_oauth_state_' . $state );

			if ( empty( $state ) || ! $user_id ) {
				wp_safe_redirect( add_query_arg( [
					'page'               => 'backupease',
					'google_oauth_error' => urlencode( 'Invalid or expired OAuth state. Please try connecting again.' ),
				], admin_url( 'admin.php' ) ) );
				exit;
			}

			delete_transient( 'backupease_oauth_state_' . $state );
			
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
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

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
			unset( $settings['google_drive_auth_error'], $settings['google_drive_auth_error_time'] );
			self::save_settings( $settings );

			set_transient( 'backupease_oauth_success_' . get_current_user_id(), 1, 120 );
			wp_safe_redirect( admin_url( 'admin.php?page=backupease' ) . '#settings' );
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

		// Cache-bust the plugins-list icon separately from the stylesheet itself,
		// since the CSS file's own filemtime() doesn't change when only the logo does.
		$logo_url = BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png?ver=' . filemtime( BACKUPEASE_DIR . 'assets/img/backupease-logo.png' );

		wp_add_inline_style(
			BACKUPEASE_NAME . 'Global',
			'tr[data-plugin="backupease/backupease.php"] .plugin-title strong::before,
			tr[data-plugin="backupease-pro/backupease-pro.php"] .plugin-title strong::before {
				background-image: url(' . esc_url( $logo_url ) . ');
			}'
		);

		// Plugin-specific page
		if ( 'toplevel_page_backupease' === $hook ) {
			$precisionwp_handle = BACKUPEASE_NAME . 'PrecisionWP';

			// Shared PrecisionWP design-system framework (must load first).
			wp_enqueue_style(
				$precisionwp_handle,
				BACKUPEASE_PLUGIN_URL . 'assets/css/PrecisionWP.css',
				[],
				filemtime( BACKUPEASE_DIR . 'assets/css/PrecisionWP.css' )
			);

			// Plugin-specific (bespoke) components, including --be-* token aliases (--be-* -> --pwp-*).
			wp_enqueue_style(
				BACKUPEASE_NAME,
				BACKUPEASE_PLUGIN_URL . 'assets/css/BackupEase.css',
				[ $precisionwp_handle ],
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
					'oauthRedirectUri'  => rest_url( 'backupease/v1/google/callback' ),
					'oauthNonce'        => self::generate_oauth_state(),
					'security'     => [
						'saveSettings'         => wp_create_nonce( 'save_settings' ),
						'saveGdCreds'          => wp_create_nonce( 'save_gd_creds' ),
						'startBackup'          => wp_create_nonce( 'start_backup' ),
						'checkProgress'        => wp_create_nonce( 'check_progress' ),
						'testStorage'          => wp_create_nonce( 'test_storage' ),
						'testGoogleCredentials' => wp_create_nonce( 'test_google_credentials' ),
						'getSizes'             => wp_create_nonce( 'get_sizes' ),
						'getFileTree'          => wp_create_nonce( 'get_file_tree' ),
						'createSchedule'       => wp_create_nonce( 'create_schedule' ),
						'updateSchedule'       => wp_create_nonce( 'update_schedule' ),
						'deleteSchedule'       => wp_create_nonce( 'delete_schedule' ),
						'toggleSchedule'       => wp_create_nonce( 'toggle_schedule' ),
						'getSchedule'          => wp_create_nonce( 'get_schedule' ),
						'saveScheduleSettings' => wp_create_nonce( 'save_schedule_settings' ),
						'runScheduleNow'       => wp_create_nonce( 'run_schedule_now' ),
						'recalculateSizes'     => wp_create_nonce( 'recalculate_sizes' ),
						'redetectWpcli'        => wp_create_nonce( 'redetect_wpcli' ),
						'processStep'          => wp_create_nonce( 'process_step' ),
						'runFullBackup'        => wp_create_nonce( 'run_full_backup' ),
						'cancelBackup'         => wp_create_nonce( 'cancel_backup' ),
						'downloadBackup'       => wp_create_nonce( 'download_backup' ),
						'deleteBackup'         => wp_create_nonce( 'delete_backup' ),
						'getRecentBackups'     => wp_create_nonce( 'get_recent_backups' ),
						'getBackupLogHistory'  => wp_create_nonce( 'get_backup_log_history' ),
						'getBackupLog'         => wp_create_nonce( 'get_backup_log' ),
						'downloadBackupLog'    => wp_create_nonce( 'download_backup_log' ),
						'runCleanup'           => wp_create_nonce( 'run_cleanup' ),
						'getCleanupPreview'    => wp_create_nonce( 'get_cleanup_preview' ),
						'clearBackupLog'       => wp_create_nonce( 'clear_backup_log' ),
						'browseLocalPath'       => wp_create_nonce( 'browse_local_path' ),
						'retryUpload'           => wp_create_nonce( 'backupease_security' ),
						'getUploadProgress'     => wp_create_nonce( 'backupease_security' ),
						'saveTheme'             => wp_create_nonce( 'save_theme' ),
					],
					'theme'             => self::get_admin_theme(),
					'initialSizes'      => $this->get_cached_dashboard_sizes(),
					'defaultExclusions' => \BackupEase\Features\Exclusions::get_default_exclusions(),
					// Site-root prefix the JS strips to display file-tree paths as
					// relative. realpath() matches how ajax_get_file_tree() builds
					// node paths; forward slashes + trailing slash for clean prefix
					// matching. The JS also falls back to wp-content/ if this prefix
					// does not match (symlinked docroots).
					'abspath'           => trailingslashit( str_replace( '\\', '/', realpath( ABSPATH ) ?: ABSPATH ) ),
					'schedules'    => [
						'isPro'      => self::is_pro_active(),
						'maxAllowed' => self::$features->get_scheduler()->get_max_schedules(),
						'upsellUrl'  => 'https://precisionwp.net/product/backupease/'
					],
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
						'scheduleActive'    => esc_html__( 'Active', 'backupease' ),
						'schedulePaused'    => esc_html__( 'Paused', 'backupease' ),
						'runningSchedule'   => esc_html__( 'Running:', 'backupease' ),
						'runningBackup'     => esc_html__( 'Running backup...', 'backupease' ),
						'exportingDatabase' => esc_html__( 'Exporting database', 'backupease' ),
						'databaseExported'  => esc_html__( 'Database exported', 'backupease' ),
						'excluding'         => esc_html__( 'Excluding', 'backupease' ),
						'tables'            => esc_html__( 'tables', 'backupease' ),
						/* translators: 1: current wizard step number, 2: total step count */
						'gdWizardRail'      => esc_html__( 'Step %1$d of %2$d', 'backupease' ),
						'gdCopied'          => esc_html__( 'Copied!', 'backupease' ),
						'gdCopy'            => esc_html__( 'Copy', 'backupease' ),
						'gdTesting'         => esc_html__( 'Testing…', 'backupease' ),
						'gdTestOk'          => esc_html__( 'Credentials valid. Continue to the next step to authorize.', 'backupease' ),
						'gdTestInvalidClient' => __( 'Client ID or Client Secret is wrong. Re-copy them from Google Cloud → APIs & Services → Credentials.', 'backupease' ),
						'gdTestRedirect'    => esc_html__( 'Your credentials work, but Google Cloud does not have this redirect URI registered. Go back to Step 4 and copy the URI into your OAuth Client\'s "Authorized redirect URIs" list.', 'backupease' ),
						'gdTestUnknown'     => esc_html__( 'Google returned an unexpected response. Please try again in a moment.', 'backupease' ),
						'gdTestNetworkError' => esc_html__( 'Could not reach Google. Check the site\'s outbound network access and try again.', 'backupease' ),
						'gdTestMissingCreds' => esc_html__( 'Enter both a Client ID and a Client Secret before testing.', 'backupease' ),
					],
				]
			);
		}
	}
	
	/**
	 * Return cached dashboard sizes for initial page load, or null if no cache exists.
	 * Never triggers a size scan - only reads existing transients.
	 *
	 * @return array{database_size: string, files_size: string}|null
	 */
	private function get_cached_dashboard_sizes(): ?array {
		$db_cached     = get_transient( 'backupease_db_size' );
		$exclusions    = self::$features->get_exclusions()->get_exclusions();
		$dir_cache_key = 'backupease_dir_size_' . md5( ABSPATH . wp_json_encode( $exclusions ) );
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
			if ( null !== $decoded ) {
				$parsed_data['backupease']['exclusions'] = $decoded;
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
	 * AJAX handler: Persist the admin colour-theme preference to user meta.
	 *
	 * Stored per user so the choice survives reloads and follows the user across
	 * devices. The browser also mirrors the value to localStorage for an instant,
	 * flash-free first paint.
	 *
	 * @return void
	 */
	public function ajax_save_theme(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save_theme' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}

		$theme = isset( $_POST['theme'] ) ? sanitize_key( wp_unslash( $_POST['theme'] ) ) : '';

		if ( ! in_array( $theme, [ 'light', 'dark', 'auto' ], true ) ) {
			wp_send_json_error( new WP_Error( 'theme', esc_html__( 'Invalid theme value', 'backupease' ) ) );
		}

		update_user_meta( get_current_user_id(), 'backupease_admin_theme', $theme );

		wp_send_json_success( [ 'theme' => $theme ] );
	}

	/**
	 * AJAX handler: Save Google Drive OAuth credentials from the inline Manual Backup setup panel.
	 *
	 * Persists the Client ID/Secret into the plugin settings option so the OAuth callback
	 * can retrieve them after the user is redirected back from Google.
	 *
	 * @return void
	 */
	public function ajax_save_gd_creds(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save_gd_creds' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Security check failed. Refresh the page and try again.', 'backupease' ) ], 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have sufficient permissions to perform this action.', 'backupease' ) ], 403 );
		}

		$client_id     = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$client_secret = isset( $_POST['client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) : '';

		if ( '' === $client_id || '' === $client_secret ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Both Client ID and Client Secret are required.', 'backupease' ) ] );
		}

		$existing_settings = self::get_settings();
		$merged_settings   = array_merge(
			$existing_settings,
			[
				'google_drive_client_id'     => $client_id,
				'google_drive_client_secret' => $client_secret,
			]
		);

		self::save_settings( $merged_settings );

		Logger::info( 'Google Drive credentials saved via inline Manual Backup setup' );

		wp_send_json_success( [ 'message' => esc_html__( 'Credentials saved.', 'backupease' ) ] );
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
		if ( ! empty( $_POST['storage_local'] ) && 'true' === $_POST['storage_local'] ) {
			$storage_destinations[] = 'local';
		}
		if ( ! empty( $_POST['storage_googledrive'] ) && 'true' === $_POST['storage_googledrive'] ) {
			$storage_destinations[] = 'googledrive';
		}
		
		// Allow Pro/extensions to add their own storage destinations from POST data.
		// Pass a sanitized snapshot of $_POST so extension callbacks never receive raw input.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$sanitized_post       = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$storage_destinations = apply_filters( 'backupease_parse_storage_destinations', $storage_destinations, $sanitized_post );
		
		// Validate at least one destination selected
		if ( empty( $storage_destinations ) ) {
			wp_send_json_error( new WP_Error( 'no_storage', esc_html__( 'At least one storage destination is required', 'backupease' ) ) );
		}
		
		$include_db    = ! isset( $_POST['include_db'] ) || filter_var( wp_unslash( $_POST['include_db'] ), FILTER_VALIDATE_BOOLEAN );
		$include_files = ! isset( $_POST['include_files'] ) || filter_var( wp_unslash( $_POST['include_files'] ), FILTER_VALIDATE_BOOLEAN );

		$label = isset( $_POST['label'] )
			? sanitize_text_field( wp_unslash( $_POST['label'] ) )
			: '';

		// Per-run file exclusions chosen in the Manual Backup UI. These are NOT
		// persisted to global settings - they apply to this backup only. The list
		// the browser sends starts from the default safety paths (re-rendered on
		// every page load) plus anything the user added for this run. Passing an
		// explicit 'exclusions' key makes BackupEngine use this list instead of the
		// saved settings; the engine still re-merges the default safety paths, so
		// the plugin's own working directories are always excluded.
		$run_exclusions = [];
		if ( isset( $_POST['exclusions'] ) && is_array( $_POST['exclusions'] ) ) {
			$exclusions_feature = self::$features->get_exclusions();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified at the top of this handler.
			$raw_exclusions = map_deep( wp_unslash( $_POST['exclusions'] ), 'sanitize_text_field' );
			foreach ( $raw_exclusions as $raw_path ) {
				// Drop empty, absolute, or traversal paths; keep valid relatives only.
				if ( true === $exclusions_feature->validate_exclusion( $raw_path ) ) {
					$run_exclusions[] = trim( $raw_path, '/\\' );
				}
			}
			$run_exclusions = array_values( array_unique( $run_exclusions ) );
		}

		$options = [ 'exclusions' => $run_exclusions ];

		$engine = BackupEngine::get_instance();
		$result = $engine->start_backup( $storage_destinations, $include_db, $include_files, 'manual', $label, $options );
		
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

		// Release the PHP session write lock before entering the long-running SSE loop.
		// Without this, concurrent admin-ajax.php requests from the same browser that
		// touch $_SESSION (most WP admin AJAX handlers do) block for the entire backup
		// duration waiting to acquire the lock.
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		// Prevent gzip buffering from swallowing the stream - must be before headers.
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

		// Best-effort time limit - some hosts cap this lower.
		// Browser auto-reconnect handles the case where the host kills the process.
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 1200 );
		ignore_user_abort( false ); // Exit loop immediately if client disconnects.

		$engine = BackupEngine::get_instance();

		// Force proxy/CDN buffers past their minimum flush threshold.
		// Many proxies buffer SSE until they accumulate 4–16 KB before forwarding to
		// the browser, causing all messages to arrive in one burst. 16 KB of SSE
		// comment padding (valid per spec, ignored by EventSource) blows past the
		// threshold on the first write so subsequent messages stream in real-time.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo ':' . str_repeat( ' ', 16381 ) . "\n\n";
		flush();

		$last_checksum = '';

		while ( true ) {
			if ( connection_aborted() ) {
				break;
			}

			$status = $engine->get_backup_status();

			// Checksum over full JSON so any field change triggers a real data send.
			// wp_json_encode(null) = "null" - consistent, so null state is safe.
			$current_checksum = md5( wp_json_encode( $status ) );

			if ( $current_checksum !== $last_checksum ) {
				// State changed: send the full data event for the browser to update its UI.
				echo 'data: ' . wp_json_encode( $status ) . "\n\n";
				$last_checksum = $current_checksum;
			} else {
				// State unchanged: send a padded SSE comment as keepalive.
				// Each heartbeat must be >= the proxy's buffer threshold to flush immediately.
				// The initial 16 KB burst forces the first flush, but proxies re-buffer
				// subsequent small writes until their threshold fills again (typically 4 KB),
				// causing ~20-second burst batches at 2-second intervals. 4 KB per tick
				// ensures every write exceeds the most common fastcgi_buffer_size default.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo ': hb' . str_repeat( ' ', 4089 ) . "\n\n";
			}

			// Guard: some hosts re-enable buffering between loop iterations.
			if ( ob_get_level() > 0 ) {
				ob_flush();
			}
			flush();

			if ( in_array( $status['status'] ?? '', [ 'complete', 'error', 'idle' ], true ) ) {
				break;
			}

			sleep( 2 );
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
			$staging_dir  = Paths::get_staging_dir();

			if ( ! is_dir( $staging_dir ) ) {
				$file_handler->create_staging_dir();
			}

			global $wp_filesystem;
			if ( empty( $wp_filesystem ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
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
	 * AJAX handler: pre-flight Google Drive OAuth credentials.
	 *
	 * Verifies a pasted Client ID + Client Secret pair by posting a deliberately
	 * invalid authorization code to Google's token endpoint and interpreting
	 * the returned error. Google always fails the exchange (the code is fake)
	 * but the *shape* of the failure tells us exactly which piece is wrong:
	 *
	 * - `invalid_grant`         → credentials + redirect URI are valid; only
	 *                             the (fake) code is bad - this is a PASS.
	 * - `invalid_client`        → Client ID or Client Secret is wrong.
	 * - `redirect_uri_mismatch` → credentials are right but Google Cloud has
	 *                             not registered this site's redirect URI.
	 * - anything else           → unknown; surface the raw message.
	 *
	 * @return void
	 */
	public function ajax_test_google_credentials(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'test_google_credentials' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}

		$client_id     = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$client_secret = isset( $_POST['client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) : '';

		if ( '' === $client_id || '' === $client_secret ) {
			wp_send_json_error(
				new WP_Error(
					'missing_credentials',
					esc_html__( 'Enter both a Client ID and a Client Secret before testing.', 'backupease' )
				)
			);
		}

		$redirect_uri = rest_url( 'backupease/v1/google/callback' );

		$response = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			[
				'timeout' => 15,
				'body'    => [
					'code'          => 'backupease_probe_invalid_code',
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
					'redirect_uri'  => $redirect_uri,
					'grant_type'    => 'authorization_code',
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error(
				new WP_Error(
					'network_error',
					esc_html__( 'Could not reach Google. Check the site\'s outbound network access and try again.', 'backupease' )
				)
			);
		}

		$data  = json_decode( wp_remote_retrieve_body( $response ), true );
		$error = is_array( $data ) && isset( $data['error'] ) ? (string) $data['error'] : '';

		// `invalid_grant` is the expected happy-path failure: creds + redirect valid,
		// only the (fake) code was rejected.
		if ( 'invalid_grant' === $error ) {
			wp_send_json_success(
				[
					'verdict' => 'ok',
					'message' => esc_html__( 'Credentials valid. Continue to the next step to authorize.', 'backupease' ),
				]
			);
		}

		if ( 'invalid_client' === $error ) {
			wp_send_json_success(
				[
					'verdict' => 'error',
					'message' => __( 'Client ID or Client Secret is wrong. Re-copy them from Google Cloud → APIs & Services → Credentials.', 'backupease' ),
				]
			);
		}

		if ( 'redirect_uri_mismatch' === $error ) {
			wp_send_json_success(
				[
					'verdict' => 'warn',
					'message' => esc_html__( 'Your credentials work, but Google Cloud does not have this redirect URI registered. Go back to Step 4 and copy the URI into your OAuth Client\'s "Authorized redirect URIs" list.', 'backupease' ),
				]
			);
		}

		$description = is_array( $data ) && isset( $data['error_description'] ) ? (string) $data['error_description'] : '';

		wp_send_json_success(
			[
				'verdict' => 'unknown',
				'message' => '' !== $description ? sanitize_text_field( $description ) : esc_html__( 'Google returned an unexpected response. Please try again in a moment.', 'backupease' ),
			]
		);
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
		$files_size = $file_handler->get_directory_size( ABSPATH, $exclusions );
		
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
		
		$path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : ABSPATH;
		
		// Remove trailing slashes for consistent comparison
		$path = untrailingslashit( $path );
		
		// Security: ensure path is within ABSPATH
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
		$normalized_abspath   = untrailingslashit( str_replace( '\\', '/', ABSPATH ) );
		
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
		
		// Normalise to an absolute Unix path without relying on realpath() - realpath() can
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
	public function wp_recursive_sanitize( $value, array $context = [] ) {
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

		// Validate the email notification theme
		if ( ! empty( $sanitized_settings['schedule_email_theme'] ) ) {
			$valid_themes = [ 'auto', 'light', 'dark' ];
			if ( ! in_array( $sanitized_settings['schedule_email_theme'], $valid_themes, true ) ) {
				return new WP_Error( 'schedule_email_theme', esc_html__( 'Invalid email notification theme', 'backupease' ) );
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

		// Validate the WP-CLI path. This value is handed to the shell, so every
		// execution site escapes it with escapeshellarg(); rejecting shell
		// metacharacters here is defence in depth, keeping a hostile value out of the
		// options table entirely. sanitize_text_field() leaves ; | && ` and $() intact.
		if ( ! empty( $sanitized_settings['wpcli_path'] ) ) {
			$wpcli_path = (string) $sanitized_settings['wpcli_path'];

			if ( 1 !== preg_match( '#^[A-Za-z0-9 _./\\\\:-]+$#', $wpcli_path ) ) {
				return new WP_Error( 'wpcli_path', esc_html__( 'The WP-CLI path may only contain letters, numbers, spaces, and the characters / \\ : . _ -', 'backupease' ) );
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
	public static function get_settings( string $key = '' ) {
		if ( ! empty( $key ) ) {
			return self::$settings[ $key ] ?? null;
		}

		return self::$settings;
	}
	
	// -------------------------------------------------------------------------
	// Settings persistence - encryption helpers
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
		// Already encrypted - do not double-encrypt
		if ( 0 === strpos( $value, 'backupease_enc:' ) ) {
			return $value;
		}
		$key    = self::get_encryption_key();
		$iv_len = openssl_cipher_iv_length( 'AES-256-CBC' );
		$iv     = random_bytes( $iv_len );
		$cipher = openssl_encrypt( $value, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return $value; // Encryption failed - store as plaintext (best effort)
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
			return $value; // Not encrypted - legacy / plaintext migration path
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
	 * Read and sanitise schedule fields from $_POST.
	 *
	 * Returns the raw associative array expected by Scheduler::create_schedule()
	 * / update_schedule(). Validation (frequency / time / storage allow-list) is
	 * performed inside Scheduler::normalise_entry().
	 *
	 * @return array<string,mixed>
	 */
	private function read_schedule_input_from_post(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce + capability verified in callers ajax_create_schedule() / ajax_update_schedule() before invoking this private helper.
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each $_POST array is wp_unslash()'d then array_map( 'sanitize_text_field', ... )'d below; PHPCS cannot follow the local $raw variable.
		$data = [];

		if ( isset( $_POST['name'] ) ) {
			$data['name'] = sanitize_text_field( wp_unslash( $_POST['name'] ) );
		}
		if ( isset( $_POST['frequency'] ) ) {
			$data['frequency'] = sanitize_text_field( wp_unslash( $_POST['frequency'] ) );
		}
		if ( isset( $_POST['time'] ) ) {
			$data['time'] = sanitize_text_field( wp_unslash( $_POST['time'] ) );
		}
		if ( isset( $_POST['day_of_week'] ) ) {
			$data['day_of_week'] = (int) sanitize_text_field( wp_unslash( $_POST['day_of_week'] ) );
		}
		if ( isset( $_POST['include_db'] ) ) {
			$data['include_db'] = filter_var( wp_unslash( $_POST['include_db'] ), FILTER_VALIDATE_BOOLEAN );
		}
		if ( isset( $_POST['include_files'] ) ) {
			$data['include_files'] = filter_var( wp_unslash( $_POST['include_files'] ), FILTER_VALIDATE_BOOLEAN );
		}
		if ( isset( $_POST['enabled'] ) ) {
			$data['enabled'] = filter_var( wp_unslash( $_POST['enabled'] ), FILTER_VALIDATE_BOOLEAN );
		}
		if ( isset( $_POST['retention_count'] ) ) {
			$retention               = absint( wp_unslash( $_POST['retention_count'] ) );
			$data['retention_count'] = max( 0, min( 365, $retention ) );
		}
		if ( isset( $_POST['storage_destinations'] ) && is_array( $_POST['storage_destinations'] ) ) {
			$raw                          = wp_unslash( $_POST['storage_destinations'] );
			$data['storage_destinations'] = array_values( array_map( 'sanitize_text_field', (array) $raw ) );
		}

		// Per-schedule file path exclusions (relative paths). Deeper validation
		// (traversal / absolute-path filtering, dedupe) happens in Scheduler::normalise_entry().
		if ( isset( $_POST['excluded_files'] ) && is_array( $_POST['excluded_files'] ) ) {
			$raw                    = wp_unslash( $_POST['excluded_files'] );
			$sanitised              = array_map( 'sanitize_text_field', (array) $raw );
			$data['excluded_files'] = array_values( array_filter( $sanitised, static function ( $value ) {
				return '' !== $value;
			} ) );
		}

		// Per-schedule excluded DB tables.
		if ( isset( $_POST['excluded_tables'] ) && is_array( $_POST['excluded_tables'] ) ) {
			$raw                     = wp_unslash( $_POST['excluded_tables'] );
			$sanitised               = array_map( 'sanitize_text_field', (array) $raw );
			$data['excluded_tables'] = array_values( array_filter( $sanitised, static function ( $value ) {
				return '' !== $value;
			} ) );
		}

		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $data;
	}

	/**
	 * Build the JSON-friendly view of a schedule for client-side rendering.
	 *
	 * @param array<string,mixed> $schedule Schedule entry.
	 *
	 * @return array<string,mixed>
	 */
	private function format_schedule_for_response( array $schedule ): array {
		$scheduler = self::$features->get_scheduler();
		$id        = isset( $schedule['id'] ) ? (string) $schedule['id'] : '';
		$next_run  = '' !== $id ? $scheduler->get_next_run( $id ) : false;

		$excluded_files  = isset( $schedule['excluded_files'] ) ? array_values( (array) $schedule['excluded_files'] ) : [];
		$excluded_tables = isset( $schedule['excluded_tables'] ) ? array_values( (array) $schedule['excluded_tables'] ) : [];

		return [
			'id'                    => $id,
			'name'                  => isset( $schedule['name'] ) ? (string) $schedule['name'] : '',
			'frequency'             => isset( $schedule['frequency'] ) ? (string) $schedule['frequency'] : 'daily',
			'time'                  => isset( $schedule['time'] ) ? (string) $schedule['time'] : '02:00',
			'day_of_week'           => isset( $schedule['day_of_week'] ) ? (int) $schedule['day_of_week'] : 1,
			'include_db'            => ! empty( $schedule['include_db'] ),
			'include_files'         => ! empty( $schedule['include_files'] ),
			'storage_destinations'  => isset( $schedule['storage_destinations'] ) ? array_values( (array) $schedule['storage_destinations'] ) : [ 'local' ],
			'retention_count'       => isset( $schedule['retention_count'] ) ? (int) $schedule['retention_count'] : 0,
			'enabled'               => ! empty( $schedule['enabled'] ),
			'excluded_files'        => $excluded_files,
			'excluded_tables'       => $excluded_tables,
			'excluded_files_count'  => count( $excluded_files ),
			'excluded_tables_count' => count( $excluded_tables ),
			'next_run_ts'           => $next_run ? (int) $next_run : 0,
			'next_run_display'      => $next_run ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next_run ) : '',
		];
	}

	/**
	 * AJAX handler: Create a new schedule.
	 *
	 * @return void
	 */
	public function ajax_create_schedule(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'create_schedule' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}

		$scheduler = self::$features->get_scheduler();
		$data      = $this->read_schedule_input_from_post();
		$result    = $scheduler->create_schedule( $data );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result );
		}

		$entry = $scheduler->get_schedule( $result );

		wp_send_json_success( [
			'message'  => esc_html__( 'Schedule created successfully', 'backupease' ),
			'schedule' => null === $entry ? null : $this->format_schedule_for_response( $entry ),
		] );
	}

	/**
	 * AJAX handler: Update an existing schedule.
	 *
	 * @return void
	 */
	public function ajax_update_schedule(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'update_schedule' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( new WP_Error( 'missing_id', esc_html__( 'Schedule id is required.', 'backupease' ) ) );
		}

		$scheduler = self::$features->get_scheduler();
		$data      = $this->read_schedule_input_from_post();
		$result    = $scheduler->update_schedule( $id, $data );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result );
		}

		$entry = $scheduler->get_schedule( $id );

		wp_send_json_success( [
			'message'  => esc_html__( 'Schedule updated successfully', 'backupease' ),
			'schedule' => null === $entry ? null : $this->format_schedule_for_response( $entry ),
		] );
	}

	/**
	 * AJAX handler: Delete a schedule.
	 *
	 * @return void
	 */
	public function ajax_delete_schedule(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'delete_schedule' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( new WP_Error( 'missing_id', esc_html__( 'Schedule id is required.', 'backupease' ) ) );
		}

		self::$features->get_scheduler()->delete_schedule( $id );

		wp_send_json_success( [
			'message' => esc_html__( 'Schedule deleted successfully', 'backupease' ),
			'id'      => $id,
		] );
	}

	/**
	 * AJAX handler: Toggle a schedule enabled/disabled.
	 *
	 * @return void
	 */
	public function ajax_toggle_schedule(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'toggle_schedule' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( new WP_Error( 'missing_id', esc_html__( 'Schedule id is required.', 'backupease' ) ) );
		}

		$enabled   = isset( $_POST['enabled'] ) && filter_var( wp_unslash( $_POST['enabled'] ), FILTER_VALIDATE_BOOLEAN );
		$scheduler = self::$features->get_scheduler();
		$result    = $scheduler->toggle_schedule( $id, $enabled );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result );
		}

		$entry = $scheduler->get_schedule( $id );

		wp_send_json_success( [
			'message'  => esc_html__( 'Schedule updated', 'backupease' ),
			'schedule' => null === $entry ? null : $this->format_schedule_for_response( $entry ),
		] );
	}

	/**
	 * AJAX handler: Get a single schedule (for the edit form).
	 *
	 * @return void
	 */
	public function ajax_get_schedule(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'get_schedule' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ) );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( new WP_Error( 'missing_id', esc_html__( 'Schedule id is required.', 'backupease' ) ) );
		}

		$entry = self::$features->get_scheduler()->get_schedule( $id );
		if ( null === $entry ) {
			wp_send_json_error( new WP_Error( 'schedule_not_found', esc_html__( 'Schedule not found.', 'backupease' ) ) );
		}

		wp_send_json_success( [
			'schedule' => $this->format_schedule_for_response( $entry ),
		] );
	}

	/**
	 * One-shot migration: convert the legacy single-schedule settings keys
	 * into a `backupease_schedules` entry, then unschedule the legacy cron.
	 *
	 * Idempotent: gated by `backupease_schedules_migrated`.
	 *
	 * @return void
	 */
	public function maybe_migrate_schedules(): void {
		if ( true === (bool) get_option( 'backupease_schedules_migrated', false ) ) {
			return;
		}

		$settings = self::get_settings();

		$has_legacy_schedule = ! empty( $settings['schedule_enabled'] );
		$scheduler           = self::$features->get_scheduler();
		$existing            = $scheduler->get_all_schedules();

		if ( $has_legacy_schedule && empty( $existing ) ) {
			$frequency = isset( $settings['schedule_frequency'] ) ? (string) $settings['schedule_frequency'] : 'daily';

			$data = [
				'name'                 => esc_html__( 'Default Schedule', 'backupease' ),
				'frequency'            => $frequency,
				'time'                 => isset( $settings['schedule_time'] ) ? (string) $settings['schedule_time'] : '02:00',
				'day_of_week'          => isset( $settings['schedule_day_of_week'] ) ? (int) $settings['schedule_day_of_week'] : 1,
				'include_db'           => ! isset( $settings['schedule_include_db'] ) || (bool) $settings['schedule_include_db'],
				'include_files'        => ! isset( $settings['schedule_include_files'] ) || (bool) $settings['schedule_include_files'],
				'storage_destinations' => [],
				'enabled'              => true,
			];

			if ( ! isset( $settings['schedule_storage_local'] ) || (bool) $settings['schedule_storage_local'] ) {
				$data['storage_destinations'][] = 'local';
			}
			if ( ! empty( $settings['schedule_storage_googledrive'] ) ) {
				$data['storage_destinations'][] = 'googledrive';
			}
			if ( empty( $data['storage_destinations'] ) ) {
				$data['storage_destinations'] = [ 'local' ];
			}

			$result = $scheduler->create_schedule( $data );
			if ( is_wp_error( $result ) ) {
				Logger::error( 'Schedule migration failed: ' . $result->get_error_message() );
			} else {
				Logger::info( sprintf( 'Migrated legacy schedule into id %s', (string) $result ) );
			}
		}

		// Always clear the legacy global cron event regardless of migration outcome.
		wp_clear_scheduled_hook( 'backupease_scheduled_backup' );

		update_option( 'backupease_schedules_migrated', true );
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
	 * AJAX handler: Run a schedule immediately.
	 *
	 * @return void
	 */
	public function ajax_run_schedule_now(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'run_schedule_now' ) ) {
			wp_send_json_error( new WP_Error( 'security', esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( new WP_Error( 'permissions', esc_html__( 'You do not have sufficient permissions.', 'backupease' ) ) );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		if ( '' === $id ) {
			wp_send_json_error( new WP_Error( 'missing_id', esc_html__( 'Schedule id is required.', 'backupease' ) ) );
		}

		self::$features->get_scheduler()->run_schedule( $id );

		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();

		// run_schedule() exits early (disabled/missing schedule) without writing state.
		if ( null === $state ) {
			wp_send_json_error( new WP_Error( 'not_started', esc_html__( 'Backup did not start. The schedule may be disabled or misconfigured.', 'backupease' ) ) );
		}

		wp_send_json_success( [
			'message' => esc_html__( 'Schedule is running.', 'backupease' ),
			'method'  => ! empty( $state['use_wpcli'] ) ? 'wpcli' : 'php',
			'state'   => $state,
		] );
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
		$files_size = $file_handler->get_directory_size( ABSPATH, $exclusions, true );
		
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
			// Provide diagnostic info. The checks below mirror detect_wpcli()'s gate
			// order so the reported reason names the actual blocker - otherwise a host
			// where `wp` exists but exec() is disabled would misleadingly report
			// "executable not found", contradicting the admin's own `which wp`.
			$disabled_functions = ini_get( 'disable_functions' );
			$found_path         = ServerCapabilities::find_wp_cli();

			if ( !function_exists( 'shell_exec' ) ) {
				$blocker = esc_html__( 'shell_exec() is disabled on this server (required to detect and run WP-CLI).', 'backupease' );
			} elseif ( $disabled_functions && false !== stripos( $disabled_functions, 'shell_exec' ) ) {
				$blocker = esc_html__( 'shell_exec() is disabled in php.ini (required to detect and run WP-CLI).', 'backupease' );
			} elseif ( ! ServerCapabilities::wpcli_db_dump_supported() ) {
				$blocker = esc_html__( "PHP exec() is disabled on this server (required by WP-CLI's `wp db export`). WP-CLI mode is unavailable; backups will use PHP mode instead.", 'backupease' );
			} elseif ( empty( self::resolve_php_cli_binary() ) ) {
				$blocker = esc_html__( 'No CLI-SAPI PHP binary found on this server (CGI/FastCGI PHP cannot run WP-CLI).', 'backupease' );
			} elseif ( ! empty( $found_path ) ) {
				$blocker = esc_html__( 'The file was found but did not report a WP-CLI version when run.', 'backupease' );
			} else {
				$blocker = esc_html__( 'WP-CLI executable not found in any common install path or the system PATH.', 'backupease' );
			}

			// Name the binary when it is demonstrably on disk. Reporting "not found" on
			// a host where the admin's own `which wp` succeeds sends them down the wrong
			// debugging path - the blocker is a disabled function, not a missing file.
			if ( ! empty( $found_path ) ) {
				$reason = sprintf(
					/* translators: 1: WP-CLI absolute path, 2: reason WP-CLI cannot be used */
					esc_html__( 'WP-CLI was found at %1$s but it cannot be used. %2$s', 'backupease' ),
					esc_html( $found_path ),
					$blocker
				);
			} else {
				$reason = $blocker;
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
		$file_path = Paths::resolve_backup_file_path( get_post_meta( $backup_id, $file_key, true ) );

		if ( !$file_path || ! file_exists( $file_path ) ) {
			wp_die( esc_html__( 'Backup file not found', 'backupease' ), '', [ 'response' => 404 ] );
		}

		// Security: ensure the file is within the staging directory to prevent arbitrary file reads
		$staging_dir      = Paths::get_staging_dir();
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
			// Full file: stream until EOF (no byte counter - safe for files > 2 GB on 32-bit PHP)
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

		// The exact byte count was sent via Content-Length above, so browsers stop
		// reading the response at the file boundary. Any output emitted by WordPress
		// or third-party shutdown hooks after this point is dropped by the client.
		// We therefore do NOT open an output buffer here (which previously had no
		// matching ob_end_*); we simply close the connection and exit.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		exit;
	}

	/**
	 * Generate an ETag for a file based on its size and modification time.
	 *
	 * Used for cache validation and If-Range header matching during
	 * resumable downloads. No content hashing - would be too slow for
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

		// Reject non-negative bounds and inverted ranges. Start must lie inside
		// the file; end must be >= start. Clamp only end values that overshoot.
		if ( $start < 0 || $end < 0 || $start >= $file_size || $end < $start ) {
			return null;
		}

		if ( $end >= $file_size ) {
			$end = $file_size - 1;
		}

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

		$html = '<nav class="backupease-pagination pwp-pagination" aria-label="' . esc_attr__( 'Backup history pages', 'backupease' ) . '">';

		// First button
		$html .= '<button type="button" class="button backupease-page-btn pwp-page-btn backupease-page-nav" data-page="1"';
		if ( $is_first ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'First page', 'backupease' ) . '">&laquo;</button>';

		// Previous button
		$prev_page = max( 1, $current_page - 1 );
		$html .= '<button type="button" class="button backupease-page-btn pwp-page-btn backupease-page-nav" data-page="' . esc_attr( $prev_page ) . '"';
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
				$page_classes = 'button backupease-page-btn pwp-page-btn' . ( $is_current ? ' active' : '' );
				$html .= '<button type="button" class="' . esc_attr( $page_classes ) . '" data-page="' . esc_attr( $page ) . '"';
				if ( $is_current ) {
					$html .= ' aria-current="page" disabled';
				}
				// translators: %d is the page number.
				$html .= ' aria-label="' . esc_attr( sprintf( __( 'Page %d', 'backupease' ), $page ) ) . '">' . esc_html( $page ) . '</button>';
			}
		}

		// Next button
		$next_page = min( $total_pages, $current_page + 1 );
		$html .= '<button type="button" class="button backupease-page-btn pwp-page-btn backupease-page-nav" data-page="' . esc_attr( $next_page ) . '"';
		if ( $is_last ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'Next page', 'backupease' ) . '">&rsaquo;</button>';

		// Last button
		$html .= '<button type="button" class="button backupease-page-btn pwp-page-btn backupease-page-nav" data-page="' . esc_attr( $total_pages ) . '"';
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

		$settings                   = self::get_settings();
		$available_remote_providers = [];
		if ( ! empty( $settings['google_drive_token'] ) && ! empty( $settings['google_drive_refresh'] ) ) {
			$available_remote_providers[] = 'googledrive';
		}
		$available_remote_providers = apply_filters( 'backupease_available_remote_providers', $available_remote_providers );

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
	 * The loopback runs `ajax_do_retry_upload()` server-to-server - no browser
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

		$db_file  = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_db_file', true ) );
		$zip_file = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_zip_file', true ) );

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
	 * as JSON. Each call completes in <50ms - no long-lived connection, no proxy timeout.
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
	 * AJAX: Background worker - performs the actual retry upload without a browser connection.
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

		$db_file  = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_db_file', true ) );
		$zip_file = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_zip_file', true ) );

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
		// delivers it to the browser in a single event - no extra AJAX round-trip needed.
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
				<button type="button" class="pwp-act-btn danger backupease-delete-from-provider"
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

	/**
	 * Return paginated backup history with stats and filter support for the Backup Log tab.
	 *
	 * Accepted POST params:
	 *   filter_type    (string) 'all' | 'full' | 'database' | 'files'
	 *   filter_status  (string) 'all' | 'success' | 'warning' | 'failed'
	 *   filter_storage (string) 'all' | <provider-slug>
	 *   page           (int)
	 *   per_page       (int)   10 | 20 | 50
	 */
	public function ajax_get_backup_log_history(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'get_backup_log_history' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Security check failed.', 'backupease' ) ] );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Insufficient permissions.', 'backupease' ) ] );
		}

		$filter_type    = isset( $_POST['filter_type'] ) ? sanitize_key( wp_unslash( $_POST['filter_type'] ) ) : 'all';
		$filter_status  = isset( $_POST['filter_status'] ) ? sanitize_key( wp_unslash( $_POST['filter_status'] ) ) : 'all';
		$filter_storage = isset( $_POST['filter_storage'] ) ? sanitize_key( wp_unslash( $_POST['filter_storage'] ) ) : 'all';
		$per_page       = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 20;
		if ( ! in_array( $per_page, [ 10, 20, 50 ], true ) ) {
			$per_page = 20;
		}
		$page = max( 1, isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1 );

		// Fetch all backup posts in one query (primes meta cache).
		$all_posts = get_posts(
			[
				'post_type'              => BackupHistory::POST_TYPE,
				'posts_per_page'         => -1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'post_status'            => 'publish',
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			]
		);

		$storage_labels = [
			'local'       => __( 'Local Server', 'backupease' ),
			'googledrive' => __( 'Google Drive', 'backupease' ),
		];
		$storage_labels = apply_filters( 'backupease_storage_labels', $storage_labels );

		// Process every record.
		$all_backups   = [];
		$storage_slugs = [];

		foreach ( $all_posts as $post ) {
			$meta     = get_post_meta( $post->ID );
			$db_file  = Paths::resolve_backup_file_path( $meta['_backupease_db_file'][0] ?? '' );
			$zip_file = Paths::resolve_backup_file_path( $meta['_backupease_zip_file'][0] ?? '' );
			$db_size  = (int) ( $meta['_backupease_db_size'][0] ?? 0 );
			$zip_size = (int) ( $meta['_backupease_zip_size'][0] ?? 0 );
			$status   = $meta['_backupease_status'][0] ?? '';
			$error    = $meta['_backupease_error'][0] ?? '';
			$method   = $meta['_backupease_method'][0] ?? 'php';

			$storage_locations_raw = isset( $meta['_backupease_storage_locations'][0] )
				? maybe_unserialize( $meta['_backupease_storage_locations'][0] )
				: [ 'local' ];
			$storage_locations = is_array( $storage_locations_raw ) ? $storage_locations_raw : [ 'local' ];

			$failed_destinations_raw = isset( $meta['_backupease_failed_destinations'][0] )
				? maybe_unserialize( $meta['_backupease_failed_destinations'][0] )
				: [];
			$failed_destinations = is_array( $failed_destinations_raw ) ? $failed_destinations_raw : [];

			// Backup type.
			$has_db  = ! empty( $db_file );
			$has_zip = ! empty( $zip_file );
			if ( $has_db && $has_zip ) {
				$type = 'full';
			} elseif ( $has_db ) {
				$type = 'database';
			} else {
				$type = 'files';
			}

			// Resolved status key.
			if ( 'complete' === $status && empty( $failed_destinations ) ) {
				$status_key = 'success';
			} elseif ( 'complete' === $status ) {
				$status_key = 'warning';
			} else {
				$status_key = 'failed';
			}

			// Duration.
			$started_at   = $meta['_backupease_started_at'][0] ?? '';
			$completed_at = $meta['_backupease_completed_at'][0] ?? '';

			$duration_formatted = '-';
			if ( $started_at && $completed_at ) {
				$secs = max( 0, (int) strtotime( $completed_at ) - (int) strtotime( $started_at ) );
				if ( $secs > 0 ) {
					$mins = (int) floor( $secs / 60 );
					$rem  = $secs % 60;
					$duration_formatted = $mins > 0 ? $mins . 'm ' . $rem . 's' : $rem . 's';
				}
			}

			// Size.
			$total_size     = $db_size + $zip_size;
			$size_formatted = $total_size > 0 ? BackupHistory::format_size( $total_size ) : '-';

			// Collect unique storage slugs for filter dropdown.
			foreach ( $storage_locations as $slug ) {
				$storage_slugs[ $slug ] = true;
			}

			$all_backups[] = [
				'id'                 => $post->ID,
				'started_at'         => $started_at,
				'type'               => $type,
				'size_formatted'     => $size_formatted,
				'duration_formatted' => $duration_formatted,
				'method'             => $method,
				'storage_locations'  => $storage_locations,
				'status_key'         => $status_key,
				'error'              => $error,
				'can_download_zip'   => $has_zip && file_exists( $zip_file ),
				'can_download_db'    => $has_db && file_exists( $db_file ),
			];
		}

		// Stats (always unfiltered).
		$stats = [
			'total'      => count( $all_backups ),
			'successful' => 0,
			'warnings'   => 0,
			'failed'     => 0,
		];
		foreach ( $all_backups as $b ) {
			if ( 'success' === $b['status_key'] ) {
				$stats['successful']++;
			} elseif ( 'warning' === $b['status_key'] ) {
				$stats['warnings']++;
			} else {
				$stats['failed']++;
			}
		}

		// Storage options for dropdown (derived from actual data).
		$storage_options = [];
		foreach ( array_keys( $storage_slugs ) as $slug ) {
			$storage_options[] = [
				'slug'  => $slug,
				'label' => $storage_labels[ $slug ] ?? ucfirst( $slug ),
			];
		}

		// Apply filters.
		$filtered = [];
		foreach ( $all_backups as $b ) {
			if ( 'all' !== $filter_type && $b['type'] !== $filter_type ) {
				continue;
			}
			if ( 'all' !== $filter_status && $b['status_key'] !== $filter_status ) {
				continue;
			}
			if ( 'all' !== $filter_storage && ! in_array( $filter_storage, $b['storage_locations'], true ) ) {
				continue;
			}
			$filtered[] = $b;
		}

		// Paginate.
		$total_filtered = count( $filtered );
		$total_pages    = max( 1, (int) ceil( $total_filtered / $per_page ) );
		$page           = min( $page, $total_pages );
		$backups        = array_slice( $filtered, ( $page - 1 ) * $per_page, $per_page );

		// Render partial.
		ob_start();
		// Variables used by the partial.
		$current_page = $page; // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		include BACKUPEASE_DIR . 'partials/backup-log-table.php';
		$html = ob_get_clean();

		wp_send_json_success(
			[
				'stats'           => $stats,
				'html'            => $html,
				'current_page'    => $page,
				'total_pages'     => $total_pages,
				'per_page'        => $per_page,
				'total_filtered'  => $total_filtered,
				'storage_options' => $storage_options,
			]
		);
	}
}