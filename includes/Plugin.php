<?php
namespace BackupEase;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Main Plugin Class - Singleton Pattern
 * Handles admin UI, AJAX requests, and settings management
 */
final class Plugin {
	/**
	 * URL fragment that opens the Settings tab on its Storage panel.
	 *
	 * `initTabs()` in `assets/js/BackupEase.js` parses `#tab:subtab`, and `storage`
	 * is the `data-settings-panel` value of that panel's nav button. Public because
	 * the Pro add-on's OAuth callbacks land on the same panel and must not carry a
	 * second copy of the string.
	 */
	public const STORAGE_SETTINGS_HASH = '#settings:storage';

	/**
	 * Option holding the in-flight upload registry: `{backup_id}:{provider}` => start timestamp.
	 */
	private const ACTIVE_UPLOADS_OPTION = 'backupease_active_uploads';

	/**
	 * Option holding uploads waiting for a free slot, in dispatch order.
	 */
	private const UPLOAD_QUEUE_OPTION = 'backupease_upload_queue';

	/**
	 * Lifetime of an upload slot and of its progress transient, in seconds.
	 */
	private const UPLOAD_SLOT_TTL = 7200;

	/**
	 * Seconds an upload may sit at "Starting upload..." with no worker heartbeat
	 * before it is reported as never started.
	 */
	private const UPLOAD_START_SECONDS = 60;

	/**
	 * How long an upload may report the same byte count before it counts as dead.
	 *
	 * Must exceed the slowest single chunk a live worker can take: a connection
	 * dropped after 120 s without movement over HttpRetry's five attempts plus
	 * backoff is about 11 minutes. Workers that send a heartbeat are judged by
	 * UPLOAD_BEAT_SECONDS long before this.
	 */
	private const UPLOAD_STALL_SECONDS = 900;

	/**
	 * How long a worker's heartbeat may go quiet before it counts as dead.
	 *
	 * cURL calls the worker about once a second while any request is open, even
	 * one that is waiting, so silence means the process is gone. The longest
	 * quiet stretch of a live worker is a 30 s retry backoff.
	 */
	private const UPLOAD_BEAT_SECONDS = 180;

	/**
	 * How many times a stopped upload is started again before it is shown as failed.
	 */
	private const UPLOAD_AUTO_RESUMES = 3;

	/**
	 * How long a cancelled upload may go on reporting 'uploading' before its
	 * worker counts as dead. A live worker checks the flag before every chunk.
	 */
	private const UPLOAD_CANCEL_GRACE_SECONDS = 120;

	/**
	 * The upload this request is running as the background worker, if any:
	 * backup_id, provider and the attempt ID it was started with.
	 *
	 * @var array|null
	 */
	private static ?array $upload_worker = null;

	/**
	 * Called with the bytes sent so far while a provider has a chunk in flight.
	 *
	 * @var callable|null
	 */
	private static $upload_reporter = null;

	/**
	 * When the worker last wrote its heartbeat and last reported bytes.
	 *
	 * @var int
	 */
	private static int $upload_beat_at     = 0;
	private static int $upload_reported_at = 0;

	/**
	 * Whether the last provider request gave up on a network or server failure
	 * after all its retries.
	 *
	 * @var bool
	 */
	private static bool $upload_network_failure = false;

	private static ?Plugin $instance = null;
	private static array $settings = [];
	public static ?FileHandler $file_handler = null;
	public static ?Features $features = null;

	/**
	 * Encrypted settings fields whose saved value could not be decrypted on the last load, mapped to that stored value.
	 *
	 * @var array<string, string>
	 */
	private static array $unreadable_fields = [];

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
		self::reload_settings();

		if ( is_admin() ) {
			self::$file_handler = FileHandler::get_instance();
		}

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
	 * Whether a user may use the backup, restore, download, schedule and settings features.
	 *
	 * On a single site that is `manage_options`. On a multisite network a site administrator
	 * also has `manage_options`, but a backup holds the whole network (every table and the
	 * site root, `wp-config.php` included), so only a super admin passes there.
	 *
	 * @param int $user_id User to check. 0 (default) means the current user.
	 *
	 * @return bool
	 */
	public static function can_manage_backups( int $user_id = 0 ): bool {
		if ( is_multisite() ) {
			if ( 0 < $user_id ) {
				return is_super_admin( $user_id );
			}

			return is_super_admin();
		}

		if ( 0 < $user_id ) {
			return user_can( $user_id, 'manage_options' );
		}

		return current_user_can( 'manage_options' );
	}

	/**
	 * Render the Pro-only storage destinations as locked upsell cards.
	 *
	 * Called from the Settings -> Storage grid only when Pro is inactive; the
	 * same five destinations are rendered as real checkboxes by Pro's
	 * `backupease_settings_storage_destinations` handler when it is active.
	 *
	 * Each card is an anchor rather than a checkbox card, so it carries no
	 * `backupease[storage_*]` input at all - nothing to post, nothing to
	 * sanitize, and `handleStorageCardClick()` already bails on a settings
	 * card with no checkbox in it.
	 *
	 * @return void
	 */
	public static function render_locked_storage_destinations(): void {
		$providers = [
			'ftp'          => __( 'FTP', 'backupease' ),
			'sftp'         => __( 'SFTP', 'backupease' ),
			'onedrive'     => __( 'OneDrive', 'backupease' ),
			'dropbox'      => __( 'Dropbox', 'backupease' ),
		];

		$upsell_url = apply_filters( 'backupease_pro_upsell_url', 'https://precisionwp.net/product/backupease/' );

		foreach ( $providers as $slug => $label ) {
			$aria_label = sprintf(
				/* translators: %s: storage destination name, e.g. Dropbox */
				__( '%s backups are available in BackupEase Pro', 'backupease' ),
				$label
			);
			?>
			<a class="storage-card storage-card--locked"
			   href="<?php echo esc_url( $upsell_url ); ?>"
			   target="_blank"
			   rel="noopener noreferrer"
			   data-storage="<?php echo esc_attr( $slug ); ?>"
			   aria-label="<?php echo esc_attr( $aria_label ); ?>">
				<span class="storage-card-pro"><?php esc_html_e( 'Pro', 'backupease' ); ?></span>
				<span class="storage-card-icon"><?php echo wp_kses( Icons::get( $slug ), Icons::get_allowed_svg_tags() ); ?></span>
				<span class="storage-card-label"><?php echo esc_html( $label ); ?></span>
				<span class="storage-card-locked-note">
					<?php UiIcons::render( 'lock' ); ?>
					<?php esc_html_e( 'Upgrade', 'backupease' ); ?>
				</span>
			</a>
			<?php
		}
	}

	/**
	 * Plugin activation hook
	 *
	 * @return void
	 */
	public static function activate(): void {
		FileHandler::maybe_randomize_base_dir();

		ServerCapabilities::detect_and_store();

		$wpcli_path   = self::detect_wpcli();
		$php_cli_path = self::resolve_php_cli_binary();

		$default_settings = [
			'aggressiveness'       => 'medium',
			'wpcli_enabled'        => false,
			'wpcli_path'           => '',
			'php_cli_path'         => '',
			'storage_provider'     => 'local',
			'google_drive_token'   => '',
			'google_drive_account' => '',
			'exclusions'           => \BackupEase\Features\Exclusions::get_default_exclusions(),
			'retention_enabled'    => true,
			'retention_policy'     => 'count',
			'retention_count'      => 5,
			'retention_days'       => 30,
			'schedule_email_theme' => 'auto',
			'update_prompt'        => '1',
			'update_prompt_scope'  => 'code',
			'update_prompt_remote' => '0',
			'update_prompt_keep'   => Features\UpdatePrompt::DEFAULT_KEEP,
			'update_prompt_hold'   => '0',
			'emergency_email_link' => '1',
			'missed_backup_notice' => '1',
			'delete_on_uninstall'  => '0',
		];

		$existing_settings = get_option( 'backupease_settings', [] );
		$merged_settings   = is_array( $existing_settings ) ? array_merge( $default_settings, $existing_settings ) : $default_settings;
		$merged_settings   = self::merge_detected_cli_paths( $merged_settings, $wpcli_path, $php_cli_path );

		$backupease_base_dir_relative = Paths::relative_to_site_root( Paths::get_base_dir()['basedir'] );
		if ( ! isset( $merged_settings['exclusions'] ) || ! is_array( $merged_settings['exclusions'] ) ) {
			$merged_settings['exclusions'] = [];
		}
		if ( ! in_array( $backupease_base_dir_relative, $merged_settings['exclusions'], true ) ) {
			$merged_settings['exclusions'][] = $backupease_base_dir_relative;
		}

		update_option( 'backupease_settings', $merged_settings );

		set_transient( 'backupease_pending_wpcli_recheck', 1, HOUR_IN_SECONDS );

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

		delete_transient( 'backupease_pending_wpcli_recheck' );

		ServerCapabilities::detect_and_store();
		$wpcli_path   = self::detect_wpcli();
		$php_cli_path = self::resolve_php_cli_binary();

		$settings = self::merge_detected_cli_paths( self::get_settings(), $wpcli_path, $php_cli_path );
		self::save_settings( $settings );
	}
	
	/**
	 * Plugin deactivation hook
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'backupease_scheduled_backup' );

		$schedules = get_option( 'backupease_schedules', [] );
		if ( is_array( $schedules ) ) {
			foreach ( array_keys( $schedules ) as $id ) {
				wp_clear_scheduled_hook( 'backupease_scheduled_backup_' . (string) $id );
			}
		}

		wp_clear_scheduled_hook( 'backupease_cleanup_downloads' );
		wp_unschedule_hook( FileHandler::EXPIRE_LINK_HOOK );
		wp_clear_scheduled_hook( Features\Scheduler::CONNECTION_CHECK_HOOK );
		wp_unschedule_hook( Features\Scheduler::FAILED_RETRY_HOOK );
		wp_clear_scheduled_hook( BackupEngine::DRIVER_HOOK );
		wp_clear_scheduled_hook( Restore\RestoreEngine::DRIVER_HOOK );
		wp_clear_scheduled_hook( Restore\RestorePointIndex::HASH_HOOK );
		wp_clear_scheduled_hook( Restore\RestoreEngine::CLEANUP_HOOK );

		Restore\EmergencyLink::close();

		FileHandler::get_instance()->cleanup_downloads_dir( true );
	}
	
	/**
	 * Detect if WP-CLI is available and return its absolute path.
	 *
	 * @return string Absolute path to WP-CLI executable, or empty string if not found.
	 */
	private static function detect_wpcli(): string {
		if ( ! function_exists( 'shell_exec' ) ) {
			return '';
		}

		$disabled_functions = ini_get( 'disable_functions' );
		if ( $disabled_functions && false !== stripos( $disabled_functions, 'shell_exec' ) ) {
			return '';
		}

		if ( ! ServerCapabilities::wpcli_db_dump_supported() ) {
			return '';
		}

		$php_cli = self::resolve_php_cli_binary();
		if ( empty( $php_cli ) ) {
			return '';
		}

		foreach ( ServerCapabilities::get_wp_cli_candidates() as $path ) {
			if ( self::wpcli_path_runs( $path, $php_cli ) ) {
				return $path;
			}
		}

		return '';
	}

	/**
	 * Whether a WP-CLI path actually runs and reports its version.
	 *
	 * Invoked through the CLI PHP binary, because WP-CLI rejects a CGI/FastCGI SAPI.
	 * Looks for 'WP-CLI version' specifically - that rejection message also contains
	 * 'WP-CLI', which used to cause false-positive detection on CGI servers.
	 *
	 * @param string $path    Absolute path to the WP-CLI executable.
	 * @param string $php_cli Absolute path to a CLI-SAPI PHP binary.
	 *
	 * @return bool True when the binary reports a WP-CLI version.
	 */
	private static function wpcli_path_runs( string $path, string $php_cli ): bool {
		if ( '' === $path || '' === $php_cli || ! function_exists( 'shell_exec' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
		$output = (string) @shell_exec( escapeshellarg( $php_cli ) . ' ' . escapeshellarg( $path ) . ' --info --allow-root 2>&1' );

		return false !== strpos( $output, 'WP-CLI version' );
	}

	/**
	 * Re-derive wpcli_enabled from the WP-CLI path currently held in the settings.
	 *
	 * wpcli_enabled used to be written only by automatic detection, so a correct
	 * path typed into Settings -> General was saved and then ignored - the plugin
	 * kept running in PHP mode with no indication why. Saving the field now verifies
	 * the path the same way detection does and switches WP-CLI mode on or off to
	 * match, which is the whole point of the field being editable.
	 *
	 * @param array $settings Settings array to update.
	 *
	 * @return array Settings array with wpcli_enabled reflecting the stored path.
	 */
	private static function verify_configured_wpcli_path( array $settings ): array {
		$wpcli_path = isset( $settings['wpcli_path'] ) ? (string) $settings['wpcli_path'] : '';

		if ( '' === $wpcli_path ) {
			$settings['wpcli_enabled'] = false;

			return $settings;
		}

		$php_cli = ! empty( $settings['php_cli_path'] ) ? (string) $settings['php_cli_path'] : self::resolve_php_cli_binary();

		$settings['wpcli_enabled'] = self::wpcli_path_runs( $wpcli_path, $php_cli );

		return $settings;
	}

	/**
	 * Likely paths of the PHP CLI binary for one PHP version on Linux hosts.
	 *
	 * Covers the Debian/Ubuntu, cPanel (EasyApache), CloudLinux and Plesk layouts.
	 * Paths that do not exist are skipped by the caller.
	 *
	 * @param string $version Major.minor PHP version, e.g. "8.3".
	 *
	 * @return string[] Candidate binary paths, most specific first.
	 */
	public static function versioned_php_cli_candidates( string $version ): array {
		if ( 1 !== preg_match( '/^\d+\.\d+\z/', $version ) ) {
			return [];
		}

		$digits = str_replace( '.', '', $version );

		return [
			PHP_BINDIR . '/php' . $version,
			'/usr/local/bin/php' . $version,
			'/usr/bin/php' . $version,
			'/usr/local/bin/ea-php' . $digits,
			'/opt/cpanel/ea-php' . $digits . '/root/usr/bin/php',
			'/opt/alt/php' . $digits . '/usr/bin/php',
			'/opt/plesk/php/' . $version . '/bin/php',
			'/usr/local/php' . $digits . '/bin/php',
		];
	}

	/**
	 * PHP major.minor version a CLI binary runs, or an empty string when it cannot be read.
	 *
	 * @param string $php_cli Absolute path to a PHP binary.
	 *
	 * @return string Version such as "8.3", or empty string.
	 */
	private static function php_cli_version( string $php_cli ): string {
		if ( '' === $php_cli || ! function_exists( 'shell_exec' ) ) {
			return '';
		}

		$null_device = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) ) ? 'nul' : '/dev/null';

		// phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
		$out = trim( (string) @shell_exec( escapeshellarg( $php_cli ) . ' -n -r "echo PHP_MAJOR_VERSION . \'.\' . PHP_MINOR_VERSION;" 2>' . $null_device ) );

		return 1 === preg_match( '/^\d+\.\d+\z/', $out ) ? $out : '';
	}

	/**
	 * The PHP CLI binary a backup launch should use.
	 *
	 * The stored path is written once, at activation or on Re-detect, so a site whose
	 * stored binary runs an older PHP than the site itself keeps failing after an update
	 * (another plugin's Composer platform check fatals in the child). When the stored
	 * binary's version differs from the site's and detection finds one that matches, that
	 * one is used for this launch. The stored setting is left alone.
	 *
	 * @param string $stored Stored php_cli_path setting, possibly empty.
	 *
	 * @return string Absolute path, or empty string when none is available.
	 */
	public static function php_cli_for_launch( string $stored ): string {
		if ( '' === $stored ) {
			return self::resolve_php_cli_binary();
		}

		$site_version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

		if ( self::php_cli_version( $stored ) === $site_version ) {
			return $stored;
		}

		$resolved = self::resolve_php_cli_binary();

		if ( '' !== $resolved && self::php_cli_version( $resolved ) === $site_version ) {
			return $resolved;
		}

		return $stored;
	}

	/**
	 * Resolve the PHP CLI binary path.
	 *
	 * On CGI/FastCGI servers the default PHP binary uses the wrong SAPI for WP-CLI.
	 * This method probes common PHP binary locations and returns the first one that
	 * reports the 'cli' SAPI, or an empty string if none is found. When several
	 * do, the first one that has the mysqli extension wins.
	 *
	 * @return string Absolute path to a CLI PHP binary, or empty string.
	 */
	public static function resolve_php_cli_binary(): string {
		if ( ! function_exists( 'shell_exec' ) ) {
			return '';
		}

		$is_windows = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) );

		if ( $is_windows ) {
			$candidates = [];

			if ( '' !== PHP_BINARY ) {
				$candidates[] = wp_normalize_path( dirname( PHP_BINARY ) ) . '/php.exe';
			}

			$candidates[] = PHP_BINDIR . '/php.exe';

			$null_device = 'nul';
		} else {
			$candidates = array_merge(
				[ PHP_BINDIR . '/php' ],
				self::versioned_php_cli_candidates( PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION ),
				[
					'/usr/local/bin/php',
					'/usr/bin/php',
				]
			);

			$null_device = '/dev/null';
		}

		$candidates = array_unique( $candidates );

		$cli_binaries = [];

		foreach ( $candidates as $php ) {
			if ( ! @file_exists( $php ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir warns for paths outside it.
				continue;
			}
			$sapi = @shell_exec( escapeshellarg( $php ) . ' -n -r "echo PHP_SAPI;" 2>' . $null_device ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

			$lines = preg_split( '/\R/', trim( (string) $sapi ) );

			if ( 'cli' === trim( (string) end( $lines ) ) ) {
				$real = realpath( $php );

				if ( false === $real || ! in_array( $real, array_map( 'realpath', $cli_binaries ), true ) ) {
					$cli_binaries[] = $php;
				}
			}
		}

		if ( count( $cli_binaries ) > 1 ) {
			foreach ( $cli_binaries as $php ) {
				$has_mysqli = @shell_exec( escapeshellarg( $php ) . ' -r "echo extension_loaded(\'mysqli\') ? \'mysqli\' : \'no\';" 2>' . $null_device ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
				$lines      = preg_split( '/\R/', trim( (string) $has_mysqli ) );

				if ( 'mysqli' === trim( (string) end( $lines ) ) ) {
					return $php;
				}
			}
		}

		return $cli_binaries[0] ?? '';
	}

	/**
	 * Merge freshly detected CLI binary paths into a settings array.
	 *
	 * Detection wins whenever it finds something. When it finds nothing, a stored
	 * path that still points at a file on disk is left alone, along with the
	 * wpcli_enabled flag that goes with it. Detection is environment-sensitive -
	 * a stripped PATH, a CGI worker whose environment differs from the admin
	 * request, a Windows layout the probe does not know - and an administrator can
	 * set the WP-CLI path by hand under Settings. A single failed probe must not
	 * erase a working configuration, which is what "Re-detect WP-CLI" used to do.
	 *
	 * @param array  $settings     Settings array to update.
	 * @param string $wpcli_path   Freshly detected WP-CLI path, or empty string.
	 * @param string $php_cli_path Freshly detected PHP CLI path, or empty string.
	 *
	 * @return array Settings array with the detection-derived keys applied.
	 */
	private static function merge_detected_cli_paths( array $settings, string $wpcli_path, string $php_cli_path ): array {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors
		$keep_wpcli = ( '' === $wpcli_path && ! empty( $settings['wpcli_path'] ) && @is_file( (string) $settings['wpcli_path'] ) );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors
		$keep_php_cli = ( '' === $php_cli_path && ! empty( $settings['php_cli_path'] ) && @is_file( (string) $settings['php_cli_path'] ) );

		if ( ! $keep_wpcli ) {
			$settings['wpcli_path']    = $wpcli_path;
			$settings['wpcli_enabled'] = ( '' !== $wpcli_path );
		}

		if ( ! $keep_php_cli ) {
			$settings['php_cli_path'] = $php_cli_path;
		}

		return $settings;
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
		
		add_action( 'wp_ajax_backupease_save_settings', [ $this, 'ajax_save_settings' ] );
		add_action( 'wp_ajax_backupease_save_gd_creds', [ $this, 'ajax_save_gd_creds' ] );
		add_action( 'wp_ajax_backupease_start_backup', [ $this, 'ajax_start_backup' ] );
		add_action( 'wp_ajax_backupease_system_info', [ $this, 'ajax_system_info' ] );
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
		add_action( 'wp_ajax_backupease_run_schedule_now', [ $this, 'ajax_run_schedule_now' ] );

		add_action( 'plugins_loaded', [ $this, 'maybe_migrate_schedules' ], 20 );
		add_action( 'wp_ajax_backupease_recalculate_sizes', [ $this, 'ajax_recalculate_sizes' ] );
		add_action( 'wp_ajax_backupease_redetect_wpcli', [ $this, 'ajax_redetect_wpcli' ] );
		add_action( 'wp_ajax_backupease_process_step', [ $this, 'ajax_process_step' ] );
		add_action( 'wp_ajax_backupease_run_full_backup', [ $this, 'ajax_run_full_backup' ] );

		add_action( 'wp_ajax_' . BackupEngine::DRIVER_ACTION, [ $this, 'ajax_drive_backup' ] );
		add_action( 'wp_ajax_nopriv_' . BackupEngine::DRIVER_ACTION, [ $this, 'ajax_drive_backup' ] );
		add_action( BackupEngine::DRIVER_HOOK, [ $this, 'run_backup_driver_watchdog' ] );
		add_action( 'wp_ajax_backupease_cancel_backup', [ $this, 'ajax_cancel_backup' ] );
		add_action( 'wp_ajax_backupease_download_backup', [ $this, 'ajax_download_backup' ] );
		add_action( 'wp_ajax_backupease_delete_backup', [ $this, 'ajax_delete_backup' ] );
		add_action( 'wp_ajax_backupease_delete_backups_bulk', [ $this, 'ajax_delete_backups_bulk' ] );
		add_action( 'wp_ajax_backupease_edit_backup_label', [ $this, 'ajax_edit_backup_label' ] );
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
		add_action( 'wp_ajax_backupease_cancel_upload', [ $this, 'ajax_cancel_upload' ] );
		add_action( 'wp_ajax_backupease_do_retry_upload', [ $this, 'ajax_do_retry_upload' ] );
		add_action( 'wp_ajax_backupease_get_backup_log_history', [ $this, 'ajax_get_backup_log_history' ] );
		add_action( 'wp_ajax_backupease_save_theme', [ $this, 'ajax_save_theme' ] );

		add_action( 'wp_ajax_backupease_get_restore_points', [ $this, 'ajax_get_restore_points' ] );
		add_action( 'wp_ajax_backupease_start_restore', [ $this, 'ajax_start_restore' ] );
		add_action( 'wp_ajax_backupease_verify_backup', [ $this, 'ajax_verify_backup' ] );
		add_action( 'wp_ajax_backupease_restore_status', [ $this, 'ajax_restore_status' ] );
		add_action( 'wp_ajax_backupease_process_restore_step', [ $this, 'ajax_process_restore_step' ] );
		add_action( 'wp_ajax_backupease_cancel_restore', [ $this, 'ajax_cancel_restore' ] );
		add_action( 'wp_ajax_backupease_confirm_restore', [ $this, 'ajax_confirm_restore' ] );
		add_action( 'wp_ajax_backupease_dismiss_restore', [ $this, 'ajax_dismiss_restore' ] );
		add_action( 'wp_ajax_backupease_undo_restore', [ $this, 'ajax_undo_restore' ] );
		add_action( 'wp_ajax_backupease_create_emergency_link', [ $this, 'ajax_create_emergency_link' ] );
		add_action( 'admin_init', [ $this, 'adopt_emergency_restore' ] );

		add_action( 'wp_ajax_' . Restore\RestoreEngine::DRIVER_ACTION, [ $this, 'ajax_drive_restore' ] );
		add_action( 'wp_ajax_nopriv_' . Restore\RestoreEngine::DRIVER_ACTION, [ $this, 'ajax_drive_restore' ] );
		add_action( Restore\RestoreEngine::DRIVER_HOOK, [ $this, 'run_restore_driver_watchdog' ] );
		add_action( Restore\RestoreEngine::CLEANUP_HOOK, [ $this, 'run_restore_undo_cleanup' ] );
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
			$classes .= ' backupease-admin-page pwp-app';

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
		if ( ! self::can_manage_backups() ) {
			return;
		}

		add_menu_page(
			BACKUPEASE_NAME,
			BACKUPEASE_NAME,
			'manage_options',
			BACKUPEASE_SLUG,
			function() {
				if ( ! self::can_manage_backups() ) {
					wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'backupease' ) );
				}
				
				include BACKUPEASE_DIR . 'partials/dashboard.php';
			},
			BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png?ver=' . self::asset_version( 'assets/img/backupease-logo.png' ),
			100
		);

		$submenu_tabs = [
			''                  => __( 'Dashboard', 'backupease' ),
			'manual-backup'     => __( 'Manual Backup', 'backupease' ),
			'scheduled-backups' => __( 'Scheduled Backups', 'backupease' ),
			'restore'           => __( 'Restore', 'backupease' ),
			'backup-log'        => __( 'Backup Log', 'backupease' ),
		];
		if ( self::is_pro_active() ) {
			$submenu_tabs['migration'] = __( 'Migration', 'backupease' );
		}
		$submenu_tabs['license']  = __( 'License', 'backupease' );
		$submenu_tabs['settings'] = __( 'Settings', 'backupease' );
		foreach ( $submenu_tabs as $tab => $label ) {
			add_submenu_page(
				BACKUPEASE_SLUG,
				BACKUPEASE_NAME,
				$label,
				'manage_options',
				'' === $tab ? BACKUPEASE_SLUG : 'admin.php?page=' . BACKUPEASE_SLUG . '#' . $tab
			);
		}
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
		$redirect_base = add_query_arg( [ 'page' => 'backupease' ], admin_url( 'admin.php' ) ) . self::STORAGE_SETTINGS_HASH;

		try {
			$state   = sanitize_text_field( (string) $request->get_param( 'state' ) );
			$user_id = (int) get_transient( 'backupease_oauth_state_' . $state );

			if ( empty( $state ) || ! $user_id ) {
				wp_safe_redirect(
					add_query_arg(
						[
							'google_oauth_error' => rawurlencode( __( 'Invalid or expired OAuth state. Please try connecting again.', 'backupease' ) ),
							'google_oauth_code'  => 'state',
						],
						$redirect_base
					)
				);
				exit;
			}

			delete_transient( 'backupease_oauth_state_' . $state );

			if ( ! self::can_manage_backups( $user_id ) ) {
				wp_safe_redirect(
					add_query_arg(
						[
							'google_oauth_error' => rawurlencode( __( 'You do not have sufficient permissions.', 'backupease' ) ),
							'google_oauth_code'  => 'permissions',
						],
						$redirect_base
					)
				);
				exit;
			}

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

			$code = sanitize_text_field( (string) $request->get_param( 'code' ) );
			if ( empty( $code ) ) {
				wp_safe_redirect(
					add_query_arg(
						[
							'google_oauth_error' => rawurlencode( __( 'No authorization code received from Google.', 'backupease' ) ),
							'google_oauth_code'  => 'no_code',
						],
						$redirect_base
					)
				);
				exit;
			}

			$settings = self::get_settings();
			if ( empty( $settings['google_drive_client_id'] ) || empty( $settings['google_drive_client_secret'] ) ) {
				wp_safe_redirect(
					add_query_arg(
						[
							'google_oauth_error' => rawurlencode( __( 'Google Drive credentials not configured.', 'backupease' ) ),
							'google_oauth_code'  => 'no_credentials',
						],
						$redirect_base
					)
				);
				exit;
			}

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

			$finalized = self::finalize_google_connection( $api, $settings, $result );
			self::save_settings( $finalized['settings'] );

			if ( '' !== $finalized['error'] ) {
				wp_safe_redirect(
					add_query_arg(
						[ 'google_oauth_error' => rawurlencode( $finalized['error'] ) ],
						$redirect_base
					)
				);
				exit;
			}

			set_transient( 'backupease_oauth_success_' . get_current_user_id(), 1, 120 );
			wp_safe_redirect( $redirect_base );
			exit;

		} catch ( \Exception $e ) {
			wp_safe_redirect(
				add_query_arg(
					[ 'google_oauth_error' => rawurlencode( sprintf(
						/* translators: %s: error message */
						__( 'Error: %s', 'backupease' ),
						$e->getMessage()
					) ) ],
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
		if ( ! isset( $_GET['page'] ) || 'backupease' !== $_GET['page'] ) {
			return;
		}

		if ( ! isset( $_GET['google_oauth_callback'] ) ) {
			return;
		}

		if ( ! self::can_manage_backups() ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'backupease' ) );
		}

		$redirect_base = add_query_arg( [ 'page' => 'backupease' ], admin_url( 'admin.php' ) ) . self::STORAGE_SETTINGS_HASH;

		try {
			$state   = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
			$user_id = (int) get_transient( 'backupease_oauth_state_' . $state );

			if ( empty( $state ) || ! $user_id ) {
				wp_safe_redirect( add_query_arg( [
					'google_oauth_error' => urlencode( __( 'Invalid or expired OAuth state. Please try connecting again.', 'backupease' ) ),
					'google_oauth_code'  => 'state',
				], $redirect_base ) );
				exit;
			}

			delete_transient( 'backupease_oauth_state_' . $state );
			
			if ( isset( $_GET['error'] ) ) {
				$error_message = isset( $_GET['error_description'] )
					? sanitize_text_field( wp_unslash( $_GET['error_description'] ) )
					: sanitize_text_field( wp_unslash( $_GET['error'] ) );
				
				wp_safe_redirect( add_query_arg( [
					'google_oauth_error' => urlencode( $error_message ),
				], $redirect_base ) );
				exit;
			}

			if ( ! isset( $_GET['code'] ) ) {
				wp_safe_redirect( add_query_arg( [
					'google_oauth_error' => urlencode( __( 'No authorization code received from Google.', 'backupease' ) ),
					'google_oauth_code'  => 'no_code',
				], $redirect_base ) );
				exit;
			}
			
			$code = sanitize_text_field( wp_unslash( $_GET['code'] ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			$settings = self::get_settings();
			
			if ( empty( $settings['google_drive_client_id'] ) || empty( $settings['google_drive_client_secret'] ) ) {
				wp_safe_redirect( add_query_arg( [
					'google_oauth_error' => urlencode( __( 'Google Drive credentials not configured.', 'backupease' ) ),
					'google_oauth_code'  => 'no_credentials',
				], $redirect_base ) );
				exit;
			}
			
			$api = new StorageProviders\GoogleDriveAPI();
			$api->set_credentials( [
				'client_id'     => $settings['google_drive_client_id'],
				'client_secret' => $settings['google_drive_client_secret'],
				'access_token'  => '',
				'refresh_token' => '',
			] );
			
			$redirect_uri = admin_url( 'admin.php?page=backupease&google_oauth_callback=1' );
			$result       = $api->exchange_code( $code, $redirect_uri );
			
			if ( is_wp_error( $result ) ) {
				wp_safe_redirect( add_query_arg( [
					'google_oauth_error' => urlencode( $result->get_error_message() ),
				], $redirect_base ) );
				exit;
			}

			$finalized = self::finalize_google_connection( $api, $settings, $result );
			self::save_settings( $finalized['settings'] );

			if ( '' !== $finalized['error'] ) {
				wp_safe_redirect( add_query_arg( [
					'google_oauth_error' => urlencode( $finalized['error'] ),
				], $redirect_base ) );
				exit;
			}

			set_transient( 'backupease_oauth_success_' . get_current_user_id(), 1, 120 );
			wp_safe_redirect( $redirect_base );
			exit;

		} catch( \Exception $e ) {
			wp_safe_redirect( add_query_arg( [
				'google_oauth_error' => urlencode( sprintf(
					/* translators: %s: error message */
					__( 'Error: %s', 'backupease' ),
					$e->getMessage()
				) ),
			], $redirect_base ) );
			exit;
		}
	}

	/**
	 * Persist the freshly issued token, then prove the connection actually works
	 * before the Storage panel is allowed to call it green.
	 *
	 * A valid token only means the OAuth consent screen was completed; it is not
	 * proof the Drive API can be reached. A Google Cloud project with the Drive
	 * API left disabled completes authorization normally and only fails once a
	 * real backup tries to use it - which is why a prior version of this method
	 * saved the token unconditionally and read the account email through a call
	 * (`get_about()`) whose own failure was swallowed as "cosmetic". Routing
	 * through `GoogleDrive::test_connection()` here instead - the same check used
	 * by the Settings "Test connection" button, which now also performs a round
	 * trip upload/download of a tiny file - means that failure is caught at
	 * connect time and surfaced as `google_oauth_error`, instead of showing
	 * "Connected" until the next scheduled backup fails against it.
	 *
	 * Tokens are kept even when verification fails, rather than discarded: once
	 * the underlying problem is fixed (e.g. the Drive API enabled in Cloud
	 * Console), the existing refresh token lets the next test or backup succeed
	 * without sending the user through the Google consent screen again.
	 *
	 * @param StorageProviders\GoogleDriveAPI $api      API instance used for the exchange.
	 * @param array                           $settings Current settings, holding the client credentials.
	 * @param array                           $token    Token payload returned by exchange_code().
	 *
	 * @return array{settings: array, error: string} Updated settings to save, plus an
	 *                                                error message (empty when the connection verified).
	 */
	private static function finalize_google_connection( StorageProviders\GoogleDriveAPI $api, array $settings, array $token ): array {
		$settings['google_drive_token']   = $token['access_token'];
		$settings['google_drive_refresh'] = $token['refresh_token'] ?? '';
		$settings['google_drive_expires'] = time() + ( $token['expires_in'] ?? 3600 );

		$drive = new StorageProviders\GoogleDrive();
		$auth  = $drive->authenticate( [
			'client_id'     => $settings['google_drive_client_id'],
			'client_secret' => $settings['google_drive_client_secret'],
			'access_token'  => $settings['google_drive_token'],
			'refresh_token' => $settings['google_drive_refresh'],
			'folder_id'     => $settings['google_drive_folder_id'] ?? '',
		] );

		$verify = is_wp_error( $auth ) ? $auth : $drive->test_connection();

		if ( is_wp_error( $verify ) ) {
			$settings['google_drive_auth_error']      = $verify->get_error_message();
			$settings['google_drive_auth_error_time'] = time();
			return [
				'settings' => $settings,
				'error'    => $verify->get_error_message(),
			];
		}

		$settings['google_drive_account'] = self::read_google_account( $api, $settings, $token );
		unset( $settings['google_drive_auth_error'], $settings['google_drive_auth_error_time'] );

		return [
			'settings' => $settings,
			'error'    => '',
		];
	}

	/**
	 * Read the email address of the Google account that just authorized us.
	 *
	 * Called from both OAuth callbacks with the freshly issued token, because the
	 * settings array in hand has not been saved yet and the API object still holds
	 * the empty pre-exchange credentials. Failure is deliberately silent: Google has
	 * already granted the connection at this point, and losing it over a hiccup on
	 * a cosmetic lookup would be a far worse outcome than an unlabelled account.
	 *
	 * @param StorageProviders\GoogleDriveAPI $api      API instance used for the exchange.
	 * @param array                           $settings Current settings, holding the client credentials.
	 * @param array                           $token    Token payload returned by exchange_code().
	 *
	 * @return string Account email, or an empty string when it cannot be read.
	 */
	private static function read_google_account( StorageProviders\GoogleDriveAPI $api, array $settings, array $token ): string {
		$api->set_credentials( [
			'client_id'     => $settings['google_drive_client_id'],
			'client_secret' => $settings['google_drive_client_secret'],
			'access_token'  => $token['access_token'],
			'refresh_token' => $token['refresh_token'] ?? '',
		] );

		$about = $api->get_about();

		if ( is_wp_error( $about ) || ! is_array( $about ) ) {
			return '';
		}

		return sanitize_text_field( (string) ( $about['user']['emailAddress'] ?? '' ) );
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
	 * Cache-busting version string for a bundled asset.
	 *
	 * Falls back to the plugin version when the file cannot be stat'd, so a
	 * half-finished upload produces a stale but valid ?ver= instead of a PHP
	 * warning printed into the page - or into the body of an AJAX response.
	 *
	 * @param string $relative_path Asset path relative to the plugin root.
	 *
	 * @return string Version string.
	 */
	public static function asset_version( string $relative_path ): string {
		$absolute_path = BACKUPEASE_DIR . ltrim( $relative_path, '/' );

		if ( ! file_exists( $absolute_path ) ) {
			return BACKUPEASE_VERSION;
		}

		$mtime = filemtime( $absolute_path );

		if ( false === $mtime ) {
			return BACKUPEASE_VERSION;
		}

		return (string) $mtime;
	}

	/**
	 * Enqueue admin scripts and styles
	 *
	 * @param string $hook Current admin page hook
	 *
	 * @return void
	 */
	public function admin_enqueue_scripts( string $hook ): void {
		wp_enqueue_style(
			BACKUPEASE_NAME . 'Global',
			BACKUPEASE_PLUGIN_URL . 'assets/css/BackupEaseGlobal.css',
			[],
			self::asset_version( 'assets/css/BackupEaseGlobal.css' )
		);

		$logo_url = BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png?ver=' . self::asset_version( 'assets/img/backupease-logo.png' );

		wp_add_inline_style(
			BACKUPEASE_NAME . 'Global',
			'tr[data-plugin="backupease/backupease.php"] .plugin-title strong::before,
			tr[data-plugin="backupease-pro/backupease-pro.php"] .plugin-title strong::before {
				background-image: url(' . esc_url( $logo_url ) . ');
			}'
		);

		if ( 'toplevel_page_backupease' === $hook ) {
			$precisionwp_handle = BACKUPEASE_NAME . 'PrecisionWP';

			wp_enqueue_style(
				$precisionwp_handle,
				BACKUPEASE_PLUGIN_URL . 'assets/css/PrecisionWP.css',
				[],
				self::asset_version( 'assets/css/PrecisionWP.css' )
			);

			wp_enqueue_style(
				BACKUPEASE_NAME,
				BACKUPEASE_PLUGIN_URL . 'assets/css/BackupEase.css',
				[ $precisionwp_handle ],
				self::asset_version( 'assets/css/BackupEase.css' )
			);

			if ( is_rtl() ) {
				wp_enqueue_style(
					BACKUPEASE_NAME . '-rtl',
					BACKUPEASE_PLUGIN_URL . 'assets/css/BackupEaseRTL.css',
					[ BACKUPEASE_NAME ],
					self::asset_version( 'assets/css/BackupEaseRTL.css' )
				);
			}

			wp_enqueue_script(
				BACKUPEASE_NAME,
				BACKUPEASE_PLUGIN_URL . 'assets/js/BackupEase.js',
				[ 'jquery' ],
				self::asset_version( 'assets/js/BackupEase.js' ),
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
						'saveExcludedTables'   => wp_create_nonce( 'save_excluded_tables' ),
						'saveGdCreds'          => wp_create_nonce( 'save_gd_creds' ),
						'startBackup'          => wp_create_nonce( 'start_backup' ),
						'systemInfo'           => wp_create_nonce( 'system_info' ),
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
						'runScheduleNow'       => wp_create_nonce( 'run_schedule_now' ),
						'recalculateSizes'     => wp_create_nonce( 'recalculate_sizes' ),
						'redetectWpcli'        => wp_create_nonce( 'redetect_wpcli' ),
						'processStep'          => wp_create_nonce( 'process_step' ),
						'runFullBackup'        => wp_create_nonce( 'run_full_backup' ),
						'cancelBackup'         => wp_create_nonce( 'cancel_backup' ),
						'downloadBackup'       => wp_create_nonce( 'download_backup' ),
						'deleteBackup'         => wp_create_nonce( 'delete_backup' ),
						'editBackupLabel'      => wp_create_nonce( 'edit_backup_label' ),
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
						'cancelUpload'          => wp_create_nonce( 'backupease_security' ),
						'saveTheme'             => wp_create_nonce( 'save_theme' ),
					'getRestorePoints'      => wp_create_nonce( 'get_restore_points' ),
					'startRestore'          => wp_create_nonce( 'start_restore' ),
					'verifyBackup'          => wp_create_nonce( 'verify_backup' ),
					'restoreStatus'         => wp_create_nonce( 'restore_status' ),
					'processRestoreStep'    => wp_create_nonce( 'process_restore_step' ),
					'cancelRestore'         => wp_create_nonce( 'cancel_restore' ),
					'confirmRestore'        => wp_create_nonce( 'confirm_restore' ),
					'dismissRestore'        => wp_create_nonce( 'dismiss_restore' ),
					'undoRestore'           => wp_create_nonce( 'undo_restore' ),
					'createEmergencyLink'   => wp_create_nonce( 'create_emergency_link' ),
					],
					'theme'             => self::get_admin_theme(),
					'initialSizes'      => $this->get_cached_dashboard_sizes(),
					'defaultExclusions' => \BackupEase\Features\Exclusions::get_default_exclusions(),
					'abspath'           => trailingslashit( str_replace( '\\', '/', realpath( ABSPATH ) ?: ABSPATH ) ),
					'schedules'    => [
						'isPro'      => self::is_pro_active(),
						'maxAllowed' => self::$features->get_scheduler()->get_max_schedules(),
						'upsellUrl'  => 'https://precisionwp.net/product/backupease/'
					],
					'storageLabels' => self::get_storage_labels(),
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
						'uploadingTo'       => esc_html__( 'Uploading to', 'backupease' ),
						'uploadedTo'        => esc_html__( 'Uploaded to', 'backupease' ),
						/* translators: %1$s: storage destination name */
						'uploadToFailed'    => esc_html__( 'Upload to %1$s failed', 'backupease' ),
						'backupCompleteErrors' => esc_html__( 'Backup completed with errors', 'backupease' ),
						'startingUploadTo'  => esc_html__( 'Starting upload to', 'backupease' ),
						'uploadQueued'      => esc_html__( 'Queued - waiting for a free upload slot...', 'backupease' ),
						'cancelUpload'      => esc_html__( 'Cancel', 'backupease' ),
						'cancellingUpload'  => esc_html__( 'Cancelling...', 'backupease' ),
						'uploadCancelled'   => esc_html__( 'Upload cancelled', 'backupease' ),
						'uploadCancelFailed' => esc_html__( 'Could not cancel the upload. Please try again.', 'backupease' ),
						'confirmCancelUpload' => esc_html__( 'Stop this upload? The transfer is abandoned and no file is left at the destination.', 'backupease' ),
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
						'emergencyPasswordNeeded' => esc_html__( 'Enter the password you use to log in to this site.', 'backupease' ),
						'emergencyExpires'  => esc_html__( 'Works once. Expires:', 'backupease' ),
						'initializingBackup'          => __( 'Initializing backup process…', 'backupease' ),
						'startBackup'                 => __( 'Start Backup', 'backupease' ),
						'runAgain'                    => __( 'Run Again', 'backupease' ),
						'running'                     => __( 'Running…', 'backupease' ),
						'loading'                     => __( 'Loading…', 'backupease' ),
						'saving'                      => __( 'Saving...', 'backupease' ),
						'canceling'                   => __( 'Canceling...', 'backupease' ),
						'disconnecting'               => __( 'Disconnecting...', 'backupease' ),
						'error'                       => __( 'Error', 'backupease' ),
						'selectBackupOption'          => __( 'Please select at least one backup option', 'backupease' ),
						'selectStorage'               => __( 'Please select at least one storage destination', 'backupease' ),
						'fillClientCreds'             => __( 'Please fill in both Client ID and Client Secret before connecting.', 'backupease' ),
						'gdNotConnected'              => __( 'Google Drive is not connected yet. Set it up in Settings, Storage, then come back.', 'backupease' ),
						'typeFull'                    => __( 'Full Backup', 'backupease' ),
						'typeDb'                      => __( 'Database Only', 'backupease' ),
						'typeFiles'                   => __( 'Files Only', 'backupease' ),
						'loadTreeFailed'              => __( 'Failed to load directory tree', 'backupease' ),
						'noItems'                     => __( 'No items found', 'backupease' ),
						'selectFolderExclude'         => __( 'Please select at least one folder to exclude', 'backupease' ),
						'selectItemRemove'            => __( 'Please select at least one item to remove', 'backupease' ),
						/* translators: 1: number of folders */
						'foldersMoved'                => __( '%1$d folder(s) moved to excluded paths.', 'backupease' ),
						'noExclusions'                => __( 'No exclusions configured', 'backupease' ),
						'suggestedAlreadyAdded'       => __( 'The suggested exclusions are already in the list.', 'backupease' ),
						'noTablesExcluded'            => __( 'No tables excluded', 'backupease' ),
						'selectTableExclude'          => __( 'Please select at least one table to exclude', 'backupease' ),
						'selectTableRemove'           => __( 'Please select at least one table to remove', 'backupease' ),
						'addSchedule'                 => __( 'Add New Schedule', 'backupease' ),
						'saveSchedule'                => __( 'Save Schedule', 'backupease' ),
						'editSchedule'                => __( 'Edit Schedule', 'backupease' ),
						'updateSchedule'              => __( 'Update Schedule', 'backupease' ),
						'confirmDeleteSchedule'       => __( 'Are you sure you want to delete this schedule?', 'backupease' ),
						'confirmYes'                  => __( 'Yes, continue', 'backupease' ),
						'confirmNo'                   => __( 'Cancel', 'backupease' ),
						'scheduleNameRequired'        => __( 'Please enter a schedule name', 'backupease' ),
						'scheduleTimeRequired'        => __( 'Please select a time for the backup', 'backupease' ),
						'scheduleOptionRequired'      => __( 'Please select at least one backup option (Database or Files)', 'backupease' ),
						'lastCalculatedNow'           => __( 'Last calculated: just now', 'backupease' ),
						'sizeCalcDone'                => __( 'Size calculation complete!', 'backupease' ),
						/* translators: 1: number of files, 2: size on disk */
						'orphansFound'                => __( '%1$s orphaned file(s) using <strong>%2$s</strong> found. Click <em>Run Cleanup Now</em> to remove them.', 'backupease' ),
						'noOrphans'                   => __( 'No orphaned files found. Your backup folder is clean.', 'backupease' ),
						/* translators: 1: result message, 2: file path */
						'backupPath'                  => __( '%1$s Path: %2$s', 'backupease' ),
						/* translators: 1: files done, 2: files total */
						'filesProgress'               => __( '(%1$d/%2$d files)', 'backupease' ),
						'confirmCancelBackup'         => __( 'Are you sure you want to cancel the backup? All progress will be lost.', 'backupease' ),
						'backupCanceled'              => __( 'Backup canceled', 'backupease' ),
						'restoreListFailed'           => __( 'The list of backups could not be loaded.', 'backupease' ),
						'restoreNone'                 => __( 'There are no backups to restore yet. Create one from the Manual Backup tab.', 'backupease' ),
						'colBackup'                   => __( 'Backup', 'backupease' ),
						'colContains'                 => __( 'Contains', 'backupease' ),
						'colStored'                   => __( 'Stored', 'backupease' ),
						'colActions'                  => __( 'Actions', 'backupease' ),
						/* translators: 1: database size */
						'containsDb'                  => __( 'Database (%1$s)', 'backupease' ),
						/* translators: 1: files size */
						'containsFiles'               => __( 'Files (%1$s)', 'backupease' ),
						'restore'                     => __( 'Restore', 'backupease' ),
						'verify'                      => __( 'Test', 'backupease' ),
						'thisBackup'                  => __( 'this backup', 'backupease' ),
						/* translators: 1: backup date or label */
						'restoreConfirmTarget'        => __( 'You are about to restore the backup from %1$s. Your current site will be replaced.', 'backupease' ),
						'confirmRestore'              => __( 'This replaces your site with the contents of this backup. Continue?', 'backupease' ),
						/* translators: 1: files done, 2: files total */
						'restoreFilesProgress'        => __( '%1$d of %2$d files', 'backupease' ),
						'restoreStopped'              => __( 'Restore stopped', 'backupease' ),
						'restoreFailedDefault'        => __( 'The restore could not be completed.', 'backupease' ),
						'verifyOk'                    => __( 'This backup can be restored', 'backupease' ),
						/* translators: 1: number of files */
						'verifyFiles'                 => __( 'Checked %1$d files. The archive is readable and complete.', 'backupease' ),
						/* translators: 1: number of tables */
						'verifyPartial'               => __( 'Checked %1$d database tables. This backup holds part of a database rather than a whole site, so restoring it replaces those tables and leaves the rest of your database alone.', 'backupease' ),
						/* translators: 1: number of tables, 2: number of settings */
						'verifyDb'                    => __( 'Checked %1$d database tables and %2$d settings. The backup is readable and complete.', 'backupease' ),
						'restoreDone'                 => __( 'Your site has been restored. Check that everything looks right, then keep the restore. The old copy is cleared away automatically after a day.', 'backupease' ),
						/* translators: 1: number of addresses */
						'restoreUrlsChanged'          => __( 'This backup came from a different web address, so %1$d saved addresses were updated to this one.', 'backupease' ),
						'restoreFinished'             => __( 'Restore finished', 'backupease' ),
						'confirmStopRestore'          => __( 'Stop the restore and put your site back the way it was?', 'backupease' ),
						'confirmUndoRestore'          => __( 'Undo the restore and go back to how your site was before it?', 'backupease' ),
						/* translators: 1: storage location name */
						'confirmDeleteFromProvider'   => __( 'Are you sure you want to delete this backup from %1$s? This action cannot be undone.', 'backupease' ),
						'editLabel'                   => __( 'Edit label', 'backupease' ),
						'labelSaveFailed'             => __( 'Could not save the label.', 'backupease' ),
						/* translators: 1: storage location name */
						'deletedFromProvider'         => __( 'Backup deleted from %1$s', 'backupease' ),
						'noBackupsFound'              => __( 'No backups found. Create your first backup from the Manual Backup tab.', 'backupease' ),
						'deleteFailed'                => __( 'Failed to delete backup', 'backupease' ),
						/* translators: %d: number of selected backups */
						'confirmDeleteSelected'       => __( 'Delete %d selected backups from all storage locations? This action cannot be undone.', 'backupease' ),
						/* translators: 1: number of backups deleted, 2: number that failed */
						'bulkDeleteDone'              => __( '%1$d backups deleted, %2$d failed.', 'backupease' ),
						'confirmDeleteAll'            => __( 'Are you sure you want to delete this backup from all storage locations? This action cannot be undone.', 'backupease' ),
						'deletedAll'                  => __( 'Backup deleted from all storage locations', 'backupease' ),
						'backupDeleted'               => __( 'Backup deleted.', 'backupease' ),
						'noSavedGdCreds'              => __( 'No saved Google Drive credentials were found. Run the guided setup again.', 'backupease' ),
						'confirmDisconnectGd'         => __( 'Are you sure you want to disconnect from Google Drive? You will need to reconnect to upload backups.', 'backupease' ),
						'disconnectedGd'              => __( 'Disconnected from Google Drive successfully', 'backupease' ),
						'logLoadFailed'               => __( '(Failed to load log)', 'backupease' ),
						/* translators: 1: file path */
						'filesBackupPath'             => __( 'Files backup: %1$s', 'backupease' ),
						/* translators: 1: file path */
						'dbBackupPath'                => __( 'Database backup: %1$s', 'backupease' ),
						'pathCopied'                  => __( 'Path copied! Download via FTP or File Manager', 'backupease' ),
						'copyPathTitle'               => __( 'Copy file path for FTP/File Manager download', 'backupease' ),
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
		$db_cached     = get_transient( FileHandler::get_instance()->get_database_size_cache_key() );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$parsed_data = [];
		if ( isset( $_POST['data'] ) && is_string( $_POST['data'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			parse_str( wp_unslash( $_POST['data'] ), $parsed_data );
		}

		if ( empty( $parsed_data['backupease'] ) ) {
			wp_send_json_error( [ 'code' => 'data', 'message' => esc_html__( 'No data was provided', 'backupease' ) ] );
		}
		
		if ( isset( $parsed_data['backupease']['exclusions'] ) && is_string( $parsed_data['backupease']['exclusions'] ) ) {
			$decoded = json_decode( $parsed_data['backupease']['exclusions'], true );
			if ( null !== $decoded ) {
				$parsed_data['backupease']['exclusions'] = $decoded;
			}
		}
		
		$sanitized_settings = $this->wp_recursive_sanitize( $parsed_data['backupease'] );

		if ( isset( $sanitized_settings['google_drive_client_secret'] ) && '' === $sanitized_settings['google_drive_client_secret'] ) {
			unset( $sanitized_settings['google_drive_client_secret'] );
		}
		
		if ( isset( $sanitized_settings['google_drive_token'] ) && '' === $sanitized_settings['google_drive_token'] ) {
			self::forget_unreadable_secret_fields();
		}

		$existing_settings = self::get_settings();
		$merged_settings   = array_merge( $existing_settings, $sanitized_settings );
		
		$validated_settings = $this->validate_settings( $merged_settings );
		
		if ( is_wp_error( $validated_settings ) ) {
			wp_send_json_error( [ 'code' => $validated_settings->get_error_code(), 'message' => $validated_settings->get_error_message() ] );
		}

		$validated_settings = self::verify_configured_wpcli_path( $validated_settings );

		self::save_settings( $validated_settings );

		do_action( 'backupease_settings_saved', $validated_settings, $parsed_data );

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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$theme = isset( $_POST['theme'] ) ? sanitize_key( wp_unslash( $_POST['theme'] ) ) : '';

		if ( ! in_array( $theme, [ 'light', 'dark', 'auto' ], true ) ) {
			wp_send_json_error( [ 'code' => 'theme', 'message' => esc_html__( 'Invalid theme value', 'backupease' ) ] );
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

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have sufficient permissions to perform this action.', 'backupease' ) ], 403 );
		}

		$client_id     = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$client_secret = isset( $_POST['client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) : '';

		$existing_settings = self::get_settings();

		if ( '' === $client_secret ) {
			$client_secret = (string) ( $existing_settings['google_drive_client_secret'] ?? '' );
		}

		if ( '' === $client_id || '' === $client_secret ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Both Client ID and Client Secret are required.', 'backupease' ) ] );
		}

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
	 * AJAX: return the plain-text system info for the support ticket button.
	 *
	 * @return void
	 */
	public function ajax_system_info(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'system_info' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		wp_send_json_success( [ 'text' => SupportInfo::get_text() ] );
	}

	/**
	 * AJAX handler: Start backup
	 *
	 * @return void
	 */
	public function ajax_start_backup(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'start_backup' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$storage_destinations = [];
		if ( isset( $_POST['storage_local'] ) && filter_var( wp_unslash( $_POST['storage_local'] ), FILTER_VALIDATE_BOOLEAN ) ) {
			$storage_destinations[] = 'local';
		}
		if ( isset( $_POST['storage_googledrive'] ) && filter_var( wp_unslash( $_POST['storage_googledrive'] ), FILTER_VALIDATE_BOOLEAN ) ) {
			$storage_destinations[] = 'googledrive';
		}
		
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$sanitized_post       = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$storage_destinations = apply_filters( 'backupease_parse_storage_destinations', $storage_destinations, $sanitized_post );
		
		if ( empty( $storage_destinations ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'At least one storage destination is required', 'backupease' ) ] );
		}
		
		$include_db    = ! isset( $_POST['include_db'] ) || filter_var( wp_unslash( $_POST['include_db'] ), FILTER_VALIDATE_BOOLEAN );
		$include_files = ! isset( $_POST['include_files'] ) || filter_var( wp_unslash( $_POST['include_files'] ), FILTER_VALIDATE_BOOLEAN );

		$label = isset( $_POST['label'] )
			? sanitize_text_field( wp_unslash( $_POST['label'] ) )
			: '';

		$run_exclusions = [];
		if ( isset( $_POST['exclusions'] ) && is_array( $_POST['exclusions'] ) ) {
			$exclusions_feature = self::$features->get_exclusions();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified at the top of this handler.
			$raw_exclusions = map_deep( wp_unslash( $_POST['exclusions'] ), 'sanitize_text_field' );
			foreach ( $raw_exclusions as $raw_path ) {
				if ( true === $exclusions_feature->validate_exclusion( $raw_path ) ) {
					$run_exclusions[] = trim( $raw_path, '/\\' );
				}
			}
			$run_exclusions = array_values( array_unique( $run_exclusions ) );
		}

		$preflight = self::preflight_destinations( $storage_destinations );

		if ( empty( $preflight['usable'] ) ) {
			wp_send_json_error( [ 'message' => implode( ' ', $preflight['blocked'] ) ] );
		}

		if ( ! empty( $preflight['blocked'] ) ) {
			Logger::warning(
				sprintf(
					'MANUAL backup continuing without %s: %s | Still using: %s',
					implode( ', ', array_keys( $preflight['blocked'] ) ),
					implode( ' ', $preflight['blocked'] ),
					implode( ', ', $preflight['usable'] )
				)
			);
		}

		$options = [
			'exclusions'           => $run_exclusions,
			'skipped_destinations' => $preflight['blocked'],
		];

		$engine = BackupEngine::get_instance();
		$result = $engine->start_backup( $preflight['usable'], $include_db, $include_files, 'manual', $label, $options );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$engine = BackupEngine::get_instance();
		$status = $engine->get_backup_status();

		if ( is_array( $status ) ) {
			$terminal_states = [ BackupEngine::STATE_COMPLETE, BackupEngine::STATE_ERROR ];
			$last_updated_at = (int) ( $status['last_updated_at'] ?? 0 );

			if (
				in_array( $status['status'] ?? '', $terminal_states, true ) &&
				$last_updated_at > 0 &&
				( time() - $last_updated_at ) > 600
			) {
				wp_send_json_success( null );
			}
		}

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
		if ( ! isset( $_GET['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['security'] ) ), 'check_progress' ) ) {
			header( 'Content-Type: text/event-stream' );
			echo 'data: ' . wp_json_encode( [ 'status' => 'error', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] ) . "\n\n";
			die();
		}

		if ( ! self::can_manage_backups() ) {
			header( 'Content-Type: text/event-stream' );
			echo 'data: ' . wp_json_encode( [ 'status' => 'error', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] ) . "\n\n";
			die();
		}

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- required to flush SSE stream; no buffering allowed.
		@ini_set( 'zlib.output_compression', 'Off' );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: text/event-stream' );
		header( 'Cache-Control: no-cache' );
		header( 'X-Accel-Buffering: no' );

		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 1200 );
		ignore_user_abort( false );

		$engine = BackupEngine::get_instance();

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo ':' . str_repeat( ' ', 16381 ) . "\n\n";
		flush();

		$last_checksum = '';

		while ( true ) {
			if ( connection_aborted() ) {
				break;
			}

			$status = $engine->get_backup_status();

			$current_checksum = md5( wp_json_encode( $status ) );

			if ( $current_checksum !== $last_checksum ) {
				echo 'data: ' . wp_json_encode( $status ) . "\n\n";
				$last_checksum = $current_checksum;
			} else {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo ': hb' . str_repeat( ' ', 4089 ) . "\n\n";
			}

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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'local';
		
		if ( 'local' === $provider ) {
			$file_handler = FileHandler::get_instance();
			$staging_dir  = Paths::get_staging_dir();

			$file_handler->create_staging_dir();

			global $wp_filesystem;
			if ( empty( $wp_filesystem ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}

			if ( $wp_filesystem && ! $wp_filesystem->is_writable( $staging_dir ) ) {
				wp_send_json_error(
					[
						'code'    => 'not_writable',
						'message' => sprintf(
						/* translators: %s: directory path */
							esc_html__( 'Staging directory is not writable: %s', 'backupease' ),
							$staging_dir
						),
					]
				);
			}
			
			wp_send_json_success( [ 'message' => esc_html__( 'Local storage is available and writable.', 'backupease' ) ] );
		} elseif ( 'googledrive' === $provider ) {
			$settings = self::get_settings();
			
			if ( empty( $settings['google_drive_token'] ) ) {
				wp_send_json_error( [ 'code' => 'not_connected', 'message' => esc_html__( 'Google Drive is not connected. Please authorize access in Settings first.', 'backupease' ) ] );
			}
			
			$folder_error = StorageProviders\GoogleDrive::folder_id_error( (string) ( $settings['google_drive_folder_id'] ?? '' ) );

			if ( null !== $folder_error ) {
				wp_send_json_error(
					[
						'code'    => $folder_error->get_error_code(),
						'message' => esc_html( $folder_error->get_error_message() ),
					]
				);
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
				wp_send_json_error( [ 'code' => $auth->get_error_code(), 'message' => $auth->get_error_message() ] );
			}
			
			$result = $drive->test_connection();
			
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
			}
			
			wp_send_json_success( [ 'message' => esc_html__( 'Google Drive connection is working correctly.', 'backupease' ) ] );
		} else {
			try {
				$handled = apply_filters( 'backupease_handle_test_storage', false, $provider );
			} catch ( \Throwable $e ) {
				Logger::error( sprintf( 'Storage test for %s failed: %s', $provider, $e->getMessage() ) );
				wp_send_json_error( [ 'code' => 'test_failed', 'message' => esc_html( $e->getMessage() ) ] );
			}
			if ( $handled ) {
				wp_send_json_error( [ 'code' => 'no_result', 'message' => esc_html__( 'Connection test did not return a result.', 'backupease' ) ] );
			}
			if ( ! $handled ) {
				wp_send_json_error( [ 'code' => 'unknown_provider', 'message' => esc_html__( 'Unknown storage provider.', 'backupease' ) ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => __( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => __( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$client_id     = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$client_secret = isset( $_POST['client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) : '';

		if ( '' === $client_secret ) {
			$client_secret = (string) ( self::get_settings()['google_drive_client_secret'] ?? '' );
		}

		if ( '' === $client_id || '' === $client_secret ) {
			wp_send_json_error(
				[
					'code'    => 'missing_credentials',
					'message' => __( 'Enter both a Client ID and a Client Secret before testing.', 'backupease' ),
				]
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
				[
					'code'    => 'network_error',
					'message' => __( 'Could not reach Google. Check the site\'s outbound network access and try again.', 'backupease' ),
				]
			);
		}

		$data  = json_decode( wp_remote_retrieve_body( $response ), true );
		$error = is_array( $data ) && isset( $data['error'] ) ? (string) $data['error'] : '';

		if ( 'invalid_grant' === $error ) {
			wp_send_json_success(
				[
					'verdict' => 'ok',
					'message' => __( 'Credentials valid. Continue to the next step to authorize.', 'backupease' ),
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
					'message' => __( 'Your credentials work, but Google Cloud does not have this redirect URI registered. Go back to Step 4 and copy the URI into your OAuth Client\'s "Authorized redirect URIs" list.', 'backupease' ),
				]
			);
		}

		$description = is_array( $data ) && isset( $data['error_description'] ) ? html_entity_decode( (string) $data['error_description'], ENT_QUOTES, 'UTF-8' ) : '';

		wp_send_json_success(
			[
				'verdict' => 'unknown',
				'message' => '' !== $description ? trim( wp_strip_all_tags( $description ) ) : __( 'Google returned an unexpected response. Please try again in a moment.', 'backupease' ),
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$file_handler = FileHandler::get_instance();
		
		$db_size = $file_handler->get_database_size();
		if ( is_wp_error( $db_size ) ) {
			$db_size_formatted = __( 'Unable to calculate', 'backupease' );
		} else {
			$db_size_formatted = $file_handler->format_bytes( $db_size );
		}
		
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : ABSPATH;
		
		$path = untrailingslashit( $path );
		
		if ( false !== strpos( $path, "\0" ) ) {
			wp_send_json_error( [ 'code' => 'invalid_path', 'message' => esc_html__( 'Invalid path', 'backupease' ) ] );
		}
		
		$real_path = realpath( $path );
		if ( false === $real_path ) {
			if ( 1 !== preg_match( '#(^|/)\.[. ]*(/|$)#', wp_normalize_path( $path ) ) && is_dir( $path ) ) {
				$real_path = $path;
			} else {
				wp_send_json_error( [ 'code' => 'invalid_path', 'message' => esc_html__( 'Invalid path', 'backupease' ) ] );
			}
		}
		
		$normalized_real_path = untrailingslashit( str_replace( '\\', '/', $real_path ) );
		$normalized_abspath   = untrailingslashit( str_replace( '\\', '/', ABSPATH ) );
		
		$abspath_prefix    = trailingslashit( $normalized_abspath );
		$is_within_abspath = ( DIRECTORY_SEPARATOR === '\\' )
			? ( 0 === strcasecmp( $normalized_real_path, $normalized_abspath ) || 0 === stripos( $normalized_real_path, $abspath_prefix ) )
			: ( $normalized_real_path === $normalized_abspath || 0 === strpos( $normalized_real_path, $abspath_prefix ) );
		
		if ( ! $is_within_abspath ) {
			wp_send_json_error( [ 'code' => 'invalid_path', 'message' => esc_html__( 'Invalid path', 'backupease' ) ] );
		}
		
		if ( ! is_readable( $real_path ) ) {
			wp_send_json_error( [ 'code' => 'not_readable', 'message' => esc_html__( 'Directory is not readable', 'backupease' ) ] );
		}
		
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$items = @scandir( $real_path );
		
		if ( false === $items ) {
			wp_send_json_error( [ 'code' => 'scandir_failed', 'message' => esc_html__( 'Failed to read directory', 'backupease' ) ] );
		}
		
		$folders = [];
		$files   = [];
		
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			
			$item_path = trailingslashit( $real_path ) . $item;
			
			if ( is_dir( $item_path ) ) {
				$folders[] = [
					'text'     => $item,
					'path'     => $item_path,
					'children' => true,
					'type'     => 'folder',
				];
			} else {
				$files[] = [
					'text'     => $item,
					'path'     => $item_path,
					'children' => false,
					'type'     => 'file',
				];
			}
		}
		
		usort( $folders, function( $a, $b ) {
			return strcasecmp( $a['text'], $b['text'] );
		} );
		
		usort( $files, function( $a, $b ) {
			return strcasecmp( $a['text'], $b['text'] );
		} );
		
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$raw_path   = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$is_windows = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) );

		if ( '' === $raw_path ) {
			$raw_path = self::get_default_browse_path( $is_windows );
		}

		$normalized = wp_normalize_path( $raw_path );
		$drive      = '';

		if ( $is_windows && 1 === preg_match( '#^([A-Za-z]:)#', $normalized, $drive_match ) ) {
			$drive      = strtoupper( $drive_match[1] );
			$normalized = substr( $normalized, 2 );
		}

		$segments = explode( '/', $normalized );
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

		if ( $is_windows && '' === $drive ) {
			wp_send_json_success( [
				'path'              => '',
				'dirs'              => [],
				'files'             => [],
				'parent_accessible' => false,
				'roots'             => self::get_windows_drive_roots(),
			] );
		}

		$clean_path = $drive . '/' . implode( '/', $resolved );

		if ( ! is_dir( $clean_path ) ) {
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
			wp_send_json_error( [ 'code' => 'invalid_path', 'message' => esc_html__( 'Invalid or inaccessible path.', 'backupease' ) ] );
		}
		
		if ( ! is_readable( $clean_path ) ) {
			wp_send_json_error( [ 'code' => 'not_readable', 'message' => esc_html__( 'Directory is not readable.', 'backupease' ) ] );
		}
		
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$items = @scandir( $clean_path );
		if ( false === $items ) {
			wp_send_json_error( [ 'code' => 'scandir_failed', 'message' => esc_html__( 'Failed to read directory.', 'backupease' ) ] );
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
			} elseif ( self::is_browsable_wpcli_file( $item_path, $is_windows ) ) {
				$files[] = $item;
			}
		}
		sort( $dirs );
		sort( $files );

		$parent_path       = rtrim( wp_normalize_path( dirname( $clean_path ) ), '/' );
		$parent_accessible = ( '' !== $parent_path ) && ( $parent_path !== $clean_path ) && is_dir( $parent_path );

		if ( $is_windows && $clean_path === $drive . '/' ) {
			$parent_accessible = false;
		}

		wp_send_json_success( [
			'path'              => trailingslashit( $clean_path ),
			'dirs'              => $dirs,
			'files'             => $files,
			'parent_accessible' => $parent_accessible,
		] );
	}
	
	/**
	 * Pick the directory the WP-CLI path browser opens on.
	 *
	 * The directory of the best discovery candidate is the most useful answer on
	 * either platform: it is where WP-CLI actually is. Failing that, POSIX gets the
	 * conventional install directory and Windows gets the drive picker, since it has
	 * no equivalent convention worth guessing at.
	 *
	 * @param bool $is_windows Whether this server is Windows.
	 *
	 * @return string Starting path, or empty string to offer the drive roots.
	 */
	private static function get_default_browse_path( bool $is_windows ): string {
		$candidates = ServerCapabilities::get_wp_cli_candidates();

		if ( ! empty( $candidates[0] ) ) {
			return dirname( (string) $candidates[0] );
		}

		return $is_windows ? '' : '/usr/local/bin';
	}

	/**
	 * List the drive roots readable by the web-server user.
	 *
	 * @return array Drive roots, e.g. [ 'C:/', 'D:/' ].
	 */
	private static function get_windows_drive_roots(): array {
		$roots = [];

		foreach ( range( 'A', 'Z' ) as $letter ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( @is_dir( $letter . ':/' ) ) {
				$roots[] = $letter . ':/';
			}
		}

		return $roots;
	}

	/**
	 * Whether a file should appear in the WP-CLI path browser.
	 *
	 * Windows is_executable() recognises only .exe/.com/.bat/.cmd, so it hides the
	 * two things actually worth picking here - wp-cli.phar and an extensionless wp -
	 * and offers batch shims no call site can run. The Windows branch therefore
	 * matches the same set ServerCapabilities::get_wp_cli_candidates() accepts, so
	 * the browser cannot offer a file that detection would then reject.
	 *
	 * @param string $path       Absolute path to the file.
	 * @param bool   $is_windows Whether this server is Windows.
	 *
	 * @return bool True when the file should be listed.
	 */
	private static function is_browsable_wpcli_file( string $path, bool $is_windows ): bool {
		if ( ! $is_windows ) {
			return is_executable( $path );
		}

		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

		return in_array( $extension, [ '', 'phar' ], true );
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
		if ( ! empty( $sanitized_settings['aggressiveness'] ) ) {
			$valid_levels = [ 'low', 'medium', 'high' ];
			if ( ! in_array( $sanitized_settings['aggressiveness'], $valid_levels, true ) ) {
				return new WP_Error( 'aggressiveness', esc_html__( 'Invalid aggressiveness level', 'backupease' ) );
			}
		}

		if ( ! empty( $sanitized_settings['schedule_email_theme'] ) ) {
			$valid_themes = [ 'auto', 'light', 'dark' ];
			if ( ! in_array( $sanitized_settings['schedule_email_theme'], $valid_themes, true ) ) {
				return new WP_Error( 'schedule_email_theme', esc_html__( 'Invalid email notification theme', 'backupease' ) );
			}
		}

		$stored_email = self::get_settings()['schedule_email'] ?? '';
		if (
			! empty( $sanitized_settings['schedule_email'] )
			&& is_string( $sanitized_settings['schedule_email'] )
			&& $sanitized_settings['schedule_email'] !== $stored_email
			&& get_option( 'admin_email' ) !== $sanitized_settings['schedule_email']
		) {
			$clean_emails = [];
			$bad_emails   = [];
			foreach ( explode( ',', $sanitized_settings['schedule_email'] ) as $candidate ) {
				$candidate = trim( $candidate );
				if ( '' === $candidate ) {
					continue;
				}
				if ( is_email( $candidate ) ) {
					$clean_emails[ strtolower( $candidate ) ] = $clean_emails[ strtolower( $candidate ) ] ?? sanitize_email( $candidate );
				} else {
					$bad_emails[] = $candidate;
				}
			}
			if ( ! empty( $bad_emails ) ) {
				return new WP_Error(
					'schedule_email',
					sprintf(
						/* translators: %s: comma separated list of invalid email addresses */
						__( 'Notification email is not valid: %s. Nothing was saved.', 'backupease' ),
						implode( ', ', $bad_emails )
					)
				);
			}
			$sanitized_settings['schedule_email'] = implode( ', ', $clean_emails );
		}

		if ( ! empty( $sanitized_settings['storage_provider'] ) ) {
			$valid_providers = apply_filters( 'backupease_valid_storage_providers', [ 'local', 'googledrive' ] );
			if ( ! in_array( $sanitized_settings['storage_provider'], $valid_providers, true ) ) {
				return new WP_Error( 'storage_provider', esc_html__( 'Invalid storage provider', 'backupease' ) );
			}
		}

		if ( ! empty( $sanitized_settings['retention_policy'] ) ) {
			$valid_policies = [ 'count', 'days', 'both' ];
			if ( ! in_array( $sanitized_settings['retention_policy'], $valid_policies, true ) ) {
				return new WP_Error( 'retention_policy', esc_html__( 'Invalid retention policy', 'backupease' ) );
			}
		}

		if ( isset( $sanitized_settings['retention_count'] ) ) {
			$count = (int) $sanitized_settings['retention_count'];
			if ( $count < 1 || $count > 100 ) {
				return new WP_Error( 'retention_count', esc_html__( 'Retention count must be between 1 and 100', 'backupease' ) );
			}
		}

		if ( isset( $sanitized_settings['retention_days'] ) ) {
			$days = (int) $sanitized_settings['retention_days'];
			if ( $days < 1 || $days > 365 ) {
				return new WP_Error( 'retention_days', esc_html__( 'Retention days must be between 1 and 365', 'backupease' ) );
			}
		}

		if ( ! empty( $sanitized_settings['update_prompt_scope'] ) ) {
			if ( ! in_array( $sanitized_settings['update_prompt_scope'], Features\UpdatePrompt::SCOPES, true ) ) {
				return new WP_Error( 'update_prompt_scope', esc_html__( 'Invalid restore point contents', 'backupease' ) );
			}
		}

		if ( isset( $sanitized_settings['update_prompt_keep'] ) ) {
			$keep = (int) $sanitized_settings['update_prompt_keep'];
			if ( $keep < 1 || $keep > Features\UpdatePrompt::MAX_KEEP ) {
				return new WP_Error( 'update_prompt_keep', esc_html__( 'Restore points to keep must be between 1 and 20', 'backupease' ) );
			}
		}

		if ( ! empty( $sanitized_settings['wpcli_path'] ) ) {
			$wpcli_path = (string) $sanitized_settings['wpcli_path'];

			if ( 1 !== preg_match( '#^[A-Za-z0-9 _.()+~/\\\\:-]+$#', $wpcli_path ) ) {
				return new WP_Error( 'wpcli_path', esc_html__( 'The WP-CLI path may only contain letters, numbers, spaces, and the characters / \\ : . _ - + ( ) ~', 'backupease' ) );
			}
		}

		if ( ! empty( $sanitized_settings['php_cli_path'] ) ) {
			$php_cli_path = (string) $sanitized_settings['php_cli_path'];

			if ( 1 !== preg_match( '#^[A-Za-z0-9 _.()+~/\\\\:-]+$#', $php_cli_path ) ) {
				return new WP_Error( 'php_cli_path', esc_html__( 'The PHP CLI path may only contain letters, numbers, spaces, and the characters / \\ : . _ - + ( ) ~', 'backupease' ) );
			}
		}

		if ( isset( $sanitized_settings['delete_on_uninstall'] ) ) {
			$sanitized_settings['delete_on_uninstall'] = filter_var( $sanitized_settings['delete_on_uninstall'], FILTER_VALIDATE_BOOLEAN ) ? '1' : '0';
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
		if ( 0 === strpos( $value, 'backupease_enc:' ) ) {
			return $value;
		}
		$key    = self::get_encryption_key();
		$iv_len = openssl_cipher_iv_length( 'AES-256-CBC' );
		$iv     = random_bytes( $iv_len );
		$cipher = openssl_encrypt( $value, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return $value;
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
			return $value;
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
		self::$unreadable_fields = [];

		foreach ( self::ENCRYPTED_FIELDS as $field ) {
			if ( ! empty( $settings[ $field ] ) ) {
				$stored             = (string) $settings[ $field ];
				$settings[ $field ] = self::decrypt_value( $stored );

				if ( '' === $settings[ $field ] && 0 === strpos( $stored, 'backupease_enc:' ) ) {
					self::$unreadable_fields[ $field ] = $stored;
				}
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
		$to_store = self::encrypt_sensitive_settings( $settings );

		foreach ( self::$unreadable_fields as $field => $stored ) {
			if ( '' === (string) ( $settings[ $field ] ?? '' ) ) {
				$to_store[ $field ] = $stored;
			} else {
				unset( self::$unreadable_fields[ $field ] );
			}
		}

		update_option( 'backupease_settings', $to_store );
		self::$settings = $settings;
	}

	/**
	 * Read the settings option back into the in-memory cache.
	 *
	 * The cache is filled once, in the constructor, and everything else in the plugin
	 * reads it rather than the option. A caller that has to write the option directly -
	 * to avoid running the already-encrypted credential fields through encryption a
	 * second time - therefore leaves every later read in that request stale, and has to
	 * say so by calling this.
	 *
	 * @return void
	 */
	public static function reload_settings(): void {
		$stored = get_option( 'backupease_settings', [] );

		self::$settings = is_array( $stored ) ? $stored : [];

		if ( isset( self::$settings['exclusions'] ) && is_string( self::$settings['exclusions'] ) ) {
			$decoded = json_decode( self::$settings['exclusions'], true );
			if ( null !== $decoded && is_array( $decoded ) ) {
				self::$settings['exclusions'] = $decoded;
			}
		}

		self::$settings = self::decrypt_sensitive_settings( self::$settings );

		if ( ! empty( self::$unreadable_fields ) && ! get_transient( 'backupease_unreadable_keys_logged' ) ) {
			set_transient( 'backupease_unreadable_keys_logged', 1, DAY_IN_SECONDS );
			Logger::warning( sprintf( 'Saved Google Drive keys could not be decrypted (%s), probably because the site security keys changed. Reconnect Google Drive.', implode( ', ', array_keys( self::$unreadable_fields ) ) ) );
		}
	}

	/**
	 * Encrypted settings fields whose saved value could not be decrypted, for example after the site's security keys changed.
	 *
	 * @return string[]
	 */
	public static function get_unreadable_secret_fields(): array {
		return array_keys( self::$unreadable_fields );
	}

	/**
	 * Let the next save blank the keys that could not be decrypted, as Disconnect expects.
	 *
	 * @return void
	 */
	public static function forget_unreadable_secret_fields(): void {
		self::$unreadable_fields = [];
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
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce + capability verified in callers ajax_create_schedule() / ajax_update_schedule() before invoking this private helper; each $_POST array is wp_unslash()'d then array_map( 'sanitize_text_field', ... )'d below, which PHPCS cannot follow through the local $raw variable.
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
		if ( isset( $_POST['day_of_month'] ) ) {
			$data['day_of_month'] = (int) sanitize_text_field( wp_unslash( $_POST['day_of_month'] ) );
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
		if ( isset( $_POST['local_retention_policy'] ) ) {
			$data['local_retention_policy'] = sanitize_key( wp_unslash( $_POST['local_retention_policy'] ) );
		}
		if ( isset( $_POST['local_retention_count'] ) ) {
			$data['local_retention_count'] = absint( wp_unslash( $_POST['local_retention_count'] ) );
		}
		if ( isset( $_POST['local_retention_days'] ) ) {
			$data['local_retention_days'] = absint( wp_unslash( $_POST['local_retention_days'] ) );
		}
		if ( isset( $_POST['storage_destinations'] ) && is_array( $_POST['storage_destinations'] ) ) {
			$raw                          = wp_unslash( $_POST['storage_destinations'] );
			$data['storage_destinations'] = array_values( array_map( 'sanitize_text_field', (array) $raw ) );
		}

		if ( isset( $_POST['excluded_files'] ) && is_array( $_POST['excluded_files'] ) ) {
			$raw                    = wp_unslash( $_POST['excluded_files'] );
			$sanitised              = array_map( 'sanitize_text_field', (array) $raw );
			$data['excluded_files'] = array_values( array_filter( $sanitised, static function ( $value ) {
				return '' !== $value;
			} ) );
		}

		if ( isset( $_POST['excluded_tables'] ) && is_array( $_POST['excluded_tables'] ) ) {
			$raw                     = wp_unslash( $_POST['excluded_tables'] );
			$sanitised               = array_map( 'sanitize_text_field', (array) $raw );
			$data['excluded_tables'] = array_values( array_filter( $sanitised, static function ( $value ) {
				return '' !== $value;
			} ) );
		}

		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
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
		$local_retention = Features\Scheduler::get_local_retention( $schedule );

		return [
			'id'                     => $id,
			'name'                   => isset( $schedule['name'] ) ? (string) $schedule['name'] : '',
			'frequency'              => isset( $schedule['frequency'] ) ? (string) $schedule['frequency'] : 'daily',
			'time'                   => isset( $schedule['time'] ) ? (string) $schedule['time'] : '02:00',
			'day_of_week'            => isset( $schedule['day_of_week'] ) ? (int) $schedule['day_of_week'] : 1,
			'day_of_month'           => isset( $schedule['day_of_month'] ) ? (int) $schedule['day_of_month'] : 1,
			'include_db'             => ! empty( $schedule['include_db'] ),
			'include_files'          => ! empty( $schedule['include_files'] ),
			'storage_destinations'   => isset( $schedule['storage_destinations'] ) ? array_values( (array) $schedule['storage_destinations'] ) : [ 'local' ],
			'retention_count'        => isset( $schedule['retention_count'] ) ? (int) $schedule['retention_count'] : 0,
			'local_retention_policy' => $local_retention['policy'],
			'local_retention_count'  => $local_retention['count'],
			'local_retention_days'   => $local_retention['days'],
			'enabled'                => ! empty( $schedule['enabled'] ),
			'excluded_files'         => $excluded_files,
			'excluded_tables'        => $excluded_tables,
			'excluded_files_count'   => count( $excluded_files ),
			'excluded_tables_count'  => count( $excluded_tables ),
			'next_run_ts'            => $next_run ? (int) $next_run : 0,
			'next_run_display'       => $next_run ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next_run ) : '',
		];
	}

	/**
	 * AJAX handler: Create a new schedule.
	 *
	 * @return void
	 */
	public function ajax_create_schedule(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'create_schedule' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$scheduler = self::$features->get_scheduler();
		$data      = $this->read_schedule_input_from_post();
		$result    = $scheduler->create_schedule( $data );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( [ 'code' => 'missing_id', 'message' => esc_html__( 'Schedule id is required.', 'backupease' ) ] );
		}

		$scheduler = self::$features->get_scheduler();
		$data      = $this->read_schedule_input_from_post();
		$result    = $scheduler->update_schedule( $id, $data );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( [ 'code' => 'missing_id', 'message' => esc_html__( 'Schedule id is required.', 'backupease' ) ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( [ 'code' => 'missing_id', 'message' => esc_html__( 'Schedule id is required.', 'backupease' ) ] );
		}

		$enabled   = isset( $_POST['enabled'] ) && filter_var( wp_unslash( $_POST['enabled'] ), FILTER_VALIDATE_BOOLEAN );
		$scheduler = self::$features->get_scheduler();
		$result    = $scheduler->toggle_schedule( $id, $enabled );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( [ 'code' => 'missing_id', 'message' => esc_html__( 'Schedule id is required.', 'backupease' ) ] );
		}

		$entry = self::$features->get_scheduler()->get_schedule( $id );
		if ( null === $entry ) {
			wp_send_json_error( [ 'code' => 'schedule_not_found', 'message' => esc_html__( 'Schedule not found.', 'backupease' ) ] );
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

		wp_clear_scheduled_hook( 'backupease_scheduled_backup' );

		update_option( 'backupease_schedules_migrated', true );
	}
	
	/**
	 * AJAX handler: Run a schedule immediately.
	 *
	 * @return void
	 */
	public function ajax_run_schedule_now(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'run_schedule_now' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have sufficient permissions.', 'backupease' ) ] );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		if ( '' === $id ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Schedule id is required.', 'backupease' ) ] );
		}

		$result = self::$features->get_scheduler()->run_schedule( $id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		$engine = BackupEngine::get_instance();
		$state  = $engine->get_state();

		if ( null === $state ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Backup did not start. Check the Backup Log for details.', 'backupease' ) ] );
		}

		wp_send_json_success( [
			'message' => esc_html__( 'Schedule is running.', 'backupease' ),
			'method'  => ! empty( $state['use_wpcli'] ) ? 'wpcli' : 'php',
			'state'   => $state,
		] );
	}

	/**
	 * Verify every remote destination of a run is usable before the engine starts.
	 *
	 * Only the destinations this plugin owns are checked here; add-on providers
	 * hook `backupease_preflight_destination` to report their own readiness.
	 *
	 * Public so `Scheduler::run_schedule()` can call it, which puts the check on
	 * the WP-Cron path as well as the "Run Now" button.
	 *
	 * Kept as a thin wrapper over {@see self::preflight_destinations()} for callers
	 * that only need a yes/no answer, add-ons included. Note the changed meaning: it
	 * now reports an error only when *nothing* is usable. A run with one dead
	 * destination and one working one is no longer blocked, because cancelling an
	 * entire backup - including its local copy - over a single expired remote token
	 * leaves the site with no backup at all, which is the worse outcome.
	 *
	 * @param array<int,string> $destinations Destination slugs for the run.
	 *
	 * @return WP_Error|null WP_Error when no destination can be used, null otherwise.
	 */
	public static function check_destinations_ready( array $destinations ): ?WP_Error {
		$preflight = self::preflight_destinations( $destinations );

		if ( ! empty( $preflight['usable'] ) ) {
			return null;
		}

		if ( empty( $preflight['blocked'] ) ) {
			return null;
		}

		return new WP_Error(
			'destinations_unavailable',
			implode( ' ', $preflight['blocked'] )
		);
	}

	/**
	 * Check every destination of a run and report each one separately.
	 *
	 * @param array<int,string> $destinations Destination slugs for the run.
	 *
	 * @return array{usable:array<int,string>,blocked:array<string,string>} Usable slugs, and
	 *                                                                     blocked slugs mapped to their reason.
	 */
	public static function preflight_destinations( array $destinations ): array {
		$settings = self::get_settings();
		$usable   = [];
		$blocked  = [];

		foreach ( $destinations as $destination ) {
			$destination = (string) $destination;

			if ( 'local' === $destination ) {
				$usable[] = $destination;
				continue;
			}

			if ( 'googledrive' === $destination ) {
				if ( empty( $settings['google_drive_client_id'] ) || empty( $settings['google_drive_client_secret'] ) ) {
					$blocked[ $destination ] = esc_html__( 'Google Drive is not configured. Add your Client ID and Client Secret in Settings → Storage, then authorize the connection.', 'backupease' );
					continue;
				}

				if ( empty( $settings['google_drive_refresh'] ) ) {
					$blocked[ $destination ] = esc_html__( 'Google Drive is not connected. Go to Settings → Storage and click Connect Google Drive.', 'backupease' );
					continue;
				}

				$folder_error = StorageProviders\GoogleDrive::folder_id_error( (string) ( $settings['google_drive_folder_id'] ?? '' ) );

				if ( null !== $folder_error ) {
					$blocked[ $destination ] = esc_html( $folder_error->get_error_message() );
					continue;
				}

				$drive = new StorageProviders\GoogleDrive();
				$auth  = $drive->authenticate( [
					'access_token'  => $settings['google_drive_token'] ?? '',
					'refresh_token' => $settings['google_drive_refresh'],
					'client_id'     => $settings['google_drive_client_id'],
					'client_secret' => $settings['google_drive_client_secret'],
					'folder_id'     => $settings['google_drive_folder_id'] ?? '',
				] );

				if ( is_wp_error( $auth ) ) {
					Logger::error( 'Pre-flight failed: Google Drive authentication - ' . $auth->get_error_message() );

					$blocked[ $destination ] = sprintf(
						/* translators: %s: error message returned by Google. */
						esc_html__( 'Google Drive authentication failed: %s Go to Settings → Storage and reconnect Google Drive.', 'backupease' ),
						$auth->get_error_message()
					);

					self::record_google_drive_auth_error( $blocked[ $destination ] );

					continue;
				}

				if ( isset( $settings['google_drive_auth_error'] ) ) {
					unset( $settings['google_drive_auth_error'], $settings['google_drive_auth_error_time'] );
					self::save_settings( $settings );
				}

				$usable[] = $destination;
				continue;
			}

			/**
			 * Filter: report whether an add-on destination is ready to receive a backup.
			 *
			 * @param WP_Error|null $error       WP_Error when the destination cannot be used, null when it can.
			 * @param string        $destination Destination slug.
			 */
			$error = apply_filters( 'backupease_preflight_destination', null, $destination );

			if ( is_wp_error( $error ) ) {
				$blocked[ $destination ] = $error->get_error_message();
				continue;
			}

			$usable[] = $destination;
		}

		return [
			'usable'  => $usable,
			'blocked' => $blocked,
		];
	}

	/**
	 * Persist a Google Drive authentication failure so the admin banner can show it.
	 *
	 * @param string $message Failure message to display.
	 *
	 * @return void
	 */
	public static function record_google_drive_auth_error( string $message ): void {
		$settings                                 = self::get_settings();
		$settings['google_drive_auth_error']      = $message;
		$settings['google_drive_auth_error_time'] = time();
		self::save_settings( $settings );
	}

	/**
	 * AJAX handler: Recalculate sizes
	 *
	 * @return void
	 */
	public function ajax_recalculate_sizes(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'recalculate_sizes' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$file_handler = FileHandler::get_instance();
		
		$file_handler->clear_size_cache();
		
		$db_size = $file_handler->get_database_size( true );
		if ( is_wp_error( $db_size ) ) {
			$db_size_formatted = __( 'Unable to calculate', 'backupease' );
		} else {
			$db_size_formatted = $file_handler->format_bytes( $db_size );
		}
		
		$exclusions = self::$features->get_exclusions()->get_exclusions();
		$files_size = $file_handler->get_directory_size( ABSPATH, $exclusions, true );
		
		if ( is_wp_error( $files_size ) ) {
			$files_size_formatted = __( 'Unable to calculate', 'backupease' );
		} else {
			$files_size_formatted = $file_handler->format_bytes( $files_size );
		}
		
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
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'redetect_wpcli' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		ServerCapabilities::detect_and_store();
		
		$wpcli_path = self::detect_wpcli();

		$php_cli_path = self::resolve_php_cli_binary();

		$settings = self::merge_detected_cli_paths( self::get_settings(), $wpcli_path, $php_cli_path );
		self::save_settings( $settings );

		$kept_path = ( empty( $wpcli_path ) && ! empty( $settings['wpcli_path'] ) );

		if ( ! empty( $wpcli_path ) ) {
			wp_send_json_success( [
				'message'   => esc_html__( 'WP-CLI detected successfully!', 'backupease' ),
				'available' => true,
				'path'      => $wpcli_path,
			] );
		} elseif ( $kept_path ) {
			wp_send_json_success( [
				'message'   => esc_html__( 'WP-CLI was not detected automatically, so the path already saved on this site was kept.', 'backupease' ),
				'available' => ! empty( $settings['wpcli_enabled'] ),
				'path'      => (string) $settings['wpcli_path'],
				'reason'    => esc_html__( 'Check the WP-CLI path below if backups do not start in WP-CLI mode.', 'backupease' ),
			] );
		} else {
			$disabled_functions = ini_get( 'disable_functions' );
			$found_path         = ServerCapabilities::find_wp_cli();

			if ( ! function_exists( 'shell_exec' ) ) {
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
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'run_full_backup' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 900 );
		ignore_user_abort( true );

		$engine = BackupEngine::get_instance();
		$result = $engine->run_full_backup();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler for processing backup steps
	 *
	 * @return void
	 */
	public function ajax_process_step(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'process_step' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$engine = BackupEngine::get_instance();
		$config = $engine->get_aggressiveness_config();
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( (int) $config['max_execution_time'] + 10 );
		$result = $engine->process_backup_step();
		
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}
		
		wp_send_json_success( $result );
	}
	
	/**
	 * AJAX handler that advances an unattended PHP backup.
	 *
	 * Called by the site itself, through a non-blocking loopback request, so there is no
	 * logged in user and no nonce to check. Authentication is the one-time key generated
	 * when the run started and kept in the state file, which lives in the protected staging
	 * directory. Nothing is returned: the caller hung up as soon as the request was sent.
	 *
	 * @return void
	 */
	public function ajax_drive_backup(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authenticated by the per-run driver key below (a loopback request has no session for a nonce to bind to); preg_replace() whitelists to alphanumerics only, which phpcs does not recognize as sanitization.
		$key = isset( $_POST['driver_key'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['driver_key'] ) ) : '';

		$engine = BackupEngine::get_instance();

		if ( '' === $key || ! $engine->verify_driver_key( $key ) ) {
			wp_die( '', '', [ 'response' => 403 ] );
		}

		$engine->run_self_driven_steps();

		wp_die( '', '', [ 'response' => 200 ] );
	}

	/**
	 * WP-Cron callback that advances an unattended PHP backup when the loopback driver
	 * never arrives, which is what happens on a host that blocks requests to itself.
	 *
	 * @return void
	 */
	public function run_backup_driver_watchdog(): void {
		BackupEngine::get_instance()->handle_driver_watchdog();
	}

	/**
	 * AJAX handler for canceling backup
	 *
	 * @return void
	 */
	public function ajax_cancel_backup(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'cancel_backup' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
		
		$engine = BackupEngine::get_instance();
		$result = $engine->cancel_backup();
		
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}
		
		wp_send_json_success( $result );
	}

	/**
	 * Check the nonce and capability shared by every restore action.
	 *
	 * @param string $action Nonce action name.
	 *
	 * @return void
	 */
	private function verify_restore_request( string $action ): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), $action ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}
	}

	/**
	 * AJAX handler listing the backups that can be restored.
	 *
	 * @return void
	 */
	public function ajax_get_restore_points(): void {
		$this->verify_restore_request( 'get_restore_points' );

		wp_send_json_success(
			[
				'points' => Restore\RestorePoints::get_all(),
				'state'  => Restore\RestoreEngine::get_instance()->get_status(),
			]
		);
	}

	/**
	 * AJAX handler that starts a restore.
	 *
	 * @return void
	 */
	public function ajax_start_restore(): void {
		$this->verify_restore_request( 'start_restore' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce and capability verified in verify_restore_request() above.
		$backup_id     = isset( $_POST['backup_id'] ) ? absint( $_POST['backup_id'] ) : 0;
		$include_db    = isset( $_POST['include_db'] ) && 'true' === sanitize_key( wp_unslash( $_POST['include_db'] ) );
		$include_files = isset( $_POST['include_files'] ) && 'true' === sanitize_key( wp_unslash( $_POST['include_files'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! $backup_id ) {
			wp_send_json_error( [ 'code' => 'invalid_backup', 'message' => esc_html__( 'Choose a backup to restore.', 'backupease' ) ] );
		}

		$result = Restore\RestoreEngine::get_instance()->start( $backup_id, Restore\RestoreEngine::MODE_RESTORE, $include_db, $include_files );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler that checks a backup without changing anything.
	 *
	 * @return void
	 */
	public function ajax_verify_backup(): void {
		$this->verify_restore_request( 'verify_backup' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce and capability verified in verify_restore_request() above.
		$backup_id = isset( $_POST['backup_id'] ) ? absint( $_POST['backup_id'] ) : 0;

		if ( ! $backup_id ) {
			wp_send_json_error( [ 'code' => 'invalid_backup', 'message' => esc_html__( 'Choose a backup to check.', 'backupease' ) ] );
		}

		$result = Restore\RestoreEngine::get_instance()->start( $backup_id, Restore\RestoreEngine::MODE_VERIFY );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler reporting how a restore is getting on.
	 *
	 * @return void
	 */
	public function ajax_restore_status(): void {
		$this->verify_restore_request( 'restore_status' );

		wp_send_json_success( Restore\RestoreEngine::get_instance()->get_status() );
	}

	/**
	 * AJAX handler that advances a restore from the browser.
	 *
	 * @return void
	 */
	public function ajax_process_restore_step(): void {
		$this->verify_restore_request( 'process_restore_step' );

		$result = Restore\RestoreEngine::get_instance()->process_step();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler that stops a running restore.
	 *
	 * @return void
	 */
	public function ajax_cancel_restore(): void {
		$this->verify_restore_request( 'cancel_restore' );

		wp_send_json_success( Restore\RestoreEngine::get_instance()->cancel() );
	}

	/**
	 * AJAX handler that keeps a finished restore and clears the undo copy.
	 *
	 * @return void
	 */
	public function ajax_confirm_restore(): void {
		$this->verify_restore_request( 'confirm_restore' );

		wp_send_json_success( Restore\RestoreEngine::get_instance()->confirm() );
	}

	/**
	 * AJAX handler that clears a finished or failed run off the Restore tab.
	 *
	 * @return void
	 */
	public function ajax_dismiss_restore(): void {
		$this->verify_restore_request( 'dismiss_restore' );

		wp_send_json_success( [ 'cleared' => Restore\RestoreEngine::get_instance()->dismiss() ] );
	}

	/**
	 * AJAX handler that puts the site back to how it was before a restore.
	 *
	 * @return void
	 */
	public function ajax_undo_restore(): void {
		$this->verify_restore_request( 'undo_restore' );

		$result = Restore\RestoreEngine::get_instance()->undo();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler that makes a link to the emergency restore page.
	 *
	 * Asks for the administrator's password again, because the link opens a way to
	 * replace the whole site from outside WordPress.
	 *
	 * @return void
	 */
	public function ajax_create_emergency_link(): void {
		$this->verify_restore_request( 'create_emergency_link' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing -- A password is compared as typed, never stored or shown; sanitizing would change it. Nonce checked in verify_restore_request().
		$password = isset( $_POST['password'] ) && is_string( $_POST['password'] ) ? trim( $_POST['password'] ) : '';
		$user     = wp_get_current_user();

		$matches = '' !== $password && ( wp_check_password( $password, $user->user_pass, $user->ID ) || ( wp_unslash( $password ) !== $password && wp_check_password( wp_unslash( $password ), $user->user_pass, $user->ID ) ) );

		if ( ! $matches ) {
			wp_send_json_error( [ 'code' => 'password', 'message' => esc_html__( 'That is not the password for the account you are logged in with. Enter the password you use to log in to this site.', 'backupease' ) ] );
		}

		$result = Restore\EmergencyLink::create();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success(
			[
				'url'     => esc_url_raw( $result['url'] ),
				'expires' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $result['expires'] ),
				'problem' => $result['problem'],
			]
		);
	}

	/**
	 * Give a finished restore its one day undo window when it has no cleanup job: one
	 * finished from the emergency page, or any after the plugin was reactivated.
	 *
	 * @return void
	 */
	public function adopt_emergency_restore(): void {
		if ( self::can_manage_backups() ) {
			Restore\RestoreEngine::get_instance()->adopt_emergency_restore();
		}
	}

	/**
	 * Loopback driver that advances an unattended restore.
	 *
	 * @return void
	 */
	public function ajax_drive_restore(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authenticated by the per-run driver key below (a loopback request has no session for a nonce to bind to); preg_replace() whitelists to alphanumerics only, which phpcs does not recognize as sanitization.
		$key = isset( $_POST['driver_key'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['driver_key'] ) ) : '';

		$engine = Restore\RestoreEngine::get_instance();

		if ( '' === $key || ! $engine->verify_driver_key( $key ) ) {
			wp_die( '', '', [ 'response' => 403 ] );
		}

		$engine->run_self_driven_steps();

		wp_die( '', '', [ 'response' => 200 ] );
	}

	/**
	 * WP-Cron callback that advances a restore the loopback driver never reached.
	 *
	 * @return void
	 */
	public function run_restore_driver_watchdog(): void {
		Restore\RestoreEngine::get_instance()->handle_driver_watchdog();
	}

	/**
	 * WP-Cron callback that clears the undo copy left by a finished restore.
	 *
	 * @return void
	 */
	public function run_restore_undo_cleanup(): void {
		Restore\RestoreEngine::get_instance()->handle_undo_cleanup();
	}

	/**
	 * AJAX handler for downloading backup files
	 */
	public function ajax_download_backup(): void {
		if ( ! isset( $_GET['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_GET['security'] ) ), 'download_backup' ) ) {
			wp_die( esc_html__( 'Security check failed', 'backupease' ), '', [ 'response' => 403 ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_die( esc_html__( 'You do not have sufficient permissions', 'backupease' ), '', [ 'response' => 403 ] );
		}

		$backup_id = isset( $_GET['backup_id'] ) ? absint( $_GET['backup_id'] ) : 0;
		$file_type = isset( $_GET['file_type'] ) ? sanitize_key( wp_unslash( $_GET['file_type'] ) ) : 'zip';

		if ( ! $backup_id ) {
			wp_die( esc_html__( 'Invalid backup ID', 'backupease' ), '', [ 'response' => 400 ] );
		}

		$file_key  = 'db' === $file_type ? '_backupease_db_file' : '_backupease_zip_file';
		$file_path = Paths::resolve_backup_file_path( get_post_meta( $backup_id, $file_key, true ) );

		if ( ! $file_path || ! file_exists( $file_path ) ) {
			$backup   = Restore\RestorePoints::get( $backup_id );
			$provider = null !== $backup ? Restore\RestorePoints::direct_download_provider( $backup, $file_type ) : '';

			if ( '' !== $provider ) {
				/**
				 * Filters the direct download link for a backup file held only on a storage destination.
				 *
				 * @param string|WP_Error $url      Empty until a destination supplies one.
				 * @param array           $backup   Backup record.
				 * @param string          $type     Either 'db' or 'zip'.
				 * @param string          $provider Destination slug.
				 */
				$remote_url = apply_filters( 'backupease_remote_download_url', '', $backup, $file_type, $provider );

				if ( is_wp_error( $remote_url ) ) {
					wp_die( esc_html( $remote_url->get_error_message() ), '', [ 'response' => 502 ] );
				}

				if ( '' !== $remote_url ) {
					// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the link points at the user's own storage host.
					wp_redirect( $remote_url );
					exit;
				}
			}

			wp_die( esc_html__( 'Backup file not found', 'backupease' ), '', [ 'response' => 404 ] );
		}

		$staging_dir      = Paths::get_staging_dir();
		$real_file_path   = realpath( $file_path );
		$real_staging_dir = realpath( $staging_dir );
		if ( false === $real_file_path || false === $real_staging_dir || 0 !== strpos( wp_normalize_path( $real_file_path ), trailingslashit( wp_normalize_path( $real_staging_dir ) ) ) ) {
			wp_die( esc_html__( 'Invalid backup file path', 'backupease' ), '', [ 'response' => 403 ] );
		}

		if ( ! is_readable( $file_path ) ) {
			wp_die( esc_html__( 'Backup file is not readable', 'backupease' ), '', [ 'response' => 403 ] );
		}

		$file_size = filesize( $file_path );
		if ( false === $file_size ) {
			wp_die( esc_html__( 'Cannot determine file size', 'backupease' ), '', [ 'response' => 500 ] );
		}

		if ( 'db' !== $file_type ) {
			$direct_url = FileHandler::get_instance()->create_direct_download_link( $file_path );

			if ( ! is_wp_error( $direct_url ) ) {
				FileHandler::get_instance()->cleanup_download_links();

				// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
				wp_redirect( $direct_url );
				exit;
			}
		}


		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 0 );
		
		// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- required for chunked file download streaming.
		@ini_set( 'zlib.output_compression', 'Off' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- required for chunked file download streaming.
		@ini_set( 'implicit_flush', 1 );
		
		ignore_user_abort( false );
		
		$etag = $this->generate_etag( $file_path, $file_size );

		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . basename( $file_path ) . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Pragma: public' );
		header( 'Expires: 0' );
		header( 'X-Accel-Buffering: no' );
		header( 'Accept-Ranges: bytes' );
		header( 'ETag: ' . $etag );

		$range            = null;
		$is_range_request = isset( $_SERVER['HTTP_RANGE'] );

		if ( $is_range_request ) {
			$if_range_valid = true;

			if ( isset( $_SERVER['HTTP_IF_RANGE'] ) ) {
				$if_range = sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_RANGE'] ) );
				if ( $etag !== $if_range ) {
					$if_range_valid = false;
				}
			}

			if ( $if_range_valid ) {
				$range = $this->parse_range_header( $file_size );

				if ( null === $range ) {
					header( 'Content-Range: bytes */' . $file_size );
					status_header( 416 );
					exit;
				}
			}
		}

		if ( null !== $range ) {
			status_header( 206 );
			header( 'Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $file_size );
			header( 'Content-Length: ' . $range['length'] );
		} else {
			header( 'Content-Length: ' . $file_size );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file_path, 'rb' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'Cannot open backup file', 'backupease' ), '', [ 'response' => 500 ] );
		}

		if ( null !== $range && 0 < $range['start'] ) {
			fseek( $handle, $range['start'] );
		}

		$chunk_size = 8 * 1024 * 1024;

		if ( null !== $range ) {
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

		if ( 0 !== strpos( $range_header, 'bytes=' ) ) {
			return null;
		}

		$range_spec = substr( $range_header, 6 );

		if ( false !== strpos( $range_spec, ',' ) ) {
			return null;
		}

		if ( ! preg_match( '/^(\d*)-(\d*)$/', $range_spec, $matches ) ) {
			return null;
		}

		$start_str = $matches[1];
		$end_str   = $matches[2];

		if ( '' === $start_str && '' === $end_str ) {
			return null;
		}

		if ( '' === $start_str ) {
			$suffix_length = (int) $end_str;
			if ( 0 >= $suffix_length ) {
				return null;
			}
			$start = max( 0, $file_size - $suffix_length );
			$end   = $file_size - 1;
		} elseif ( '' === $end_str ) {
			$start = (int) $start_str;
			$end   = $file_size - 1;
		} else {
			$start = (int) $start_str;
			$end   = (int) $end_str;
		}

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
	 * AJAX handler: rename the label of an existing backup (up to 255 characters like the Manual Backup field, empty clears it).
	 *
	 * @return void
	 */
	public function ajax_edit_backup_label(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'edit_backup_label' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Security check failed', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions', 'backupease' ) ] );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? absint( $_POST['backup_id'] ) : 0;

		if ( ! $backup_id || BackupHistory::POST_TYPE !== get_post_type( $backup_id ) ) {
			wp_send_json_error( [ 'code' => 'invalid_id', 'message' => esc_html__( 'Invalid backup ID', 'backupease' ) ] );
		}

		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$label = trim( mb_substr( $label, 0, 255 ) );

		if ( '' === $label ) {
			delete_post_meta( $backup_id, '_backupease_label' );
		} else {
			update_post_meta( $backup_id, '_backupease_label', wp_slash( $label ) );
		}
		\BackupEase\Restore\RestorePointIndex::refresh();

		wp_send_json_success( [ 'label' => $label ] );
	}

	/**
	 * AJAX handler for deleting backup
	 */
	public function ajax_delete_backup(): void {
		if ( ! isset( $_POST['security'] ) || !wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'delete_backup' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Security check failed', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions', 'backupease' ) ] );
		}
		
		$backup_id = isset( $_POST['backup_id'] ) ? absint( $_POST['backup_id'] ) : 0;
		
		if ( ! $backup_id ) {
			wp_send_json_error( [ 'code' => 'invalid_id', 'message' => esc_html__( 'Invalid backup ID', 'backupease' ) ] );
		}
		
		$provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : 'all';
		
		if ( 'all' === $provider ) {
			if ( Restore\RestoreEngine::is_restore_running() ) {
				wp_send_json_error( [ 'code' => 'restore_running', 'message' => esc_html__( 'A restore is running. Try again when it has finished.', 'backupease' ) ] );
			}

			$result = BackupHistory::delete_backup( $backup_id );
			
			if ( ! $result ) {
				wp_send_json_error( [ 'code' => 'delete_failed', 'message' => esc_html__( 'Failed to delete backup', 'backupease' ) ] );
			}
			
			Logger::info( sprintf( 'Backup #%d deleted from all storage locations', $backup_id ) );
			
			wp_send_json_success( [
				'message'            => __( 'Backup deleted successfully from all storage locations', 'backupease' ),
				'removed_completely' => true,
			] );
		} else {
			$result = BackupHistory::delete_backup_from_provider( $backup_id, $provider );
			
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
			}
			
			if ( ! $result ) {
				/* translators: %s: storage provider name */
				wp_send_json_error( [ 'code' => 'delete_failed', 'message' => sprintf( __( 'Failed to delete backup from %s', 'backupease' ), $provider ) ] );
			}
			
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
	 * AJAX handler: delete several backups at once (all storage locations each).
	 *
	 * Uses the same nonce as the single delete and loops the same
	 * BackupHistory::delete_backup(). At most 100 ids per request.
	 */
	public function ajax_delete_backups_bulk(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'delete_backup' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Security check failed', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions', 'backupease' ) ] );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is cast with absint() below.
		$raw_ids = isset( $_POST['backup_ids'] ) && is_array( $_POST['backup_ids'] ) ? wp_unslash( $_POST['backup_ids'] ) : [];
		$ids     = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) ), 0, 100 );

		if ( empty( $ids ) ) {
			wp_send_json_error( [ 'code' => 'invalid_id', 'message' => esc_html__( 'No backups selected', 'backupease' ) ] );
		}

		if ( Restore\RestoreEngine::is_restore_running() ) {
			wp_send_json_error( [ 'code' => 'restore_running', 'message' => esc_html__( 'A restore is running. Try again when it has finished.', 'backupease' ) ] );
		}

		$deleted = 0;
		$failed  = 0;
		foreach ( $ids as $backup_id ) {
			if ( BackupHistory::delete_backup( $backup_id ) ) {
				++$deleted;
			} else {
				++$failed;
			}
		}

		Logger::info( sprintf( 'Bulk delete: %d backup(s) deleted, %d failed', $deleted, $failed ) );

		wp_send_json_success( [
			'deleted' => $deleted,
			'failed'  => $failed,
		] );
	}

	/**
	 * Render the status banner at the top of a storage provider's settings card.
	 *
	 * Presentation only - it takes a status array that the caller has already
	 * computed, because the rules for "is this provider usable?" differ per
	 * plugin: this plugin reads `backupease_settings` while Pro reads
	 * `backupease_pro_settings` through its own validator. Sharing the renderer
	 * is what makes every card in the Storage tab look identical; sharing the
	 * derivation would mean this class knowing about credentials it cannot see.
	 *
	 * Lives here rather than in Pro for a load-bearing reason: Pro's stylesheet
	 * is only enqueued when Pro is active, so a Google Drive card emitting
	 * Pro-owned classes would lose its tint and border on a free-only site. The
	 * `.be-provider-status--*` colours ship with this plugin's CSS.
	 *
	 * Actions are supplied as a callback rather than a markup string so the
	 * caller escapes its own output in place and nothing is echoed raw here. The
	 * callback receives the status array so it can offer different buttons per
	 * state - Disconnect when healthy, Reconnect when authentication broke.
	 *
	 * @param array         $status         Status array: state, title, description.
	 *                                      State is one of unconfigured, not_connected,
	 *                                      error, connected, saved.
	 * @param callable|null $render_actions Optional callback that echoes the action buttons.
	 *
	 * @return void
	 */
	public static function render_provider_status_banner( array $status, ?callable $render_actions = null ): void {
		$state = (string) ( $status['state'] ?? 'unconfigured' );

		$icon_key = in_array( $state, [ 'connected', 'saved' ], true ) ? 'success' : 'warning';
		?>
		<div class="be-provider-status be-provider-status--<?php echo esc_attr( $state ); ?> gd-status-connected">
			<?php UiIcons::render( $icon_key, 'gd-status-icon' ); ?>
			<div class="gd-status-copy">
				<strong><?php echo esc_html( (string) ( $status['title'] ?? '' ) ); ?></strong>
				<p class="description"><?php echo esc_html( (string) ( $status['description'] ?? '' ) ); ?></p>
			</div>
			<?php if ( null !== $render_actions ) { ?>
				<div class="gd-status-actions"><?php call_user_func( $render_actions, $status ); ?></div>
			<?php } ?>
		</div>
		<?php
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

		$max_visible = 7;

		if ( $total_pages <= $max_visible ) {
			$pages_to_show = range( 1, $total_pages );
		} elseif ( $current_page <= 4 ) {
			$pages_to_show = [ 1, 2, 3, 4, 5, '...', $total_pages ];
		} elseif ( $current_page >= $total_pages - 3 ) {
			$pages_to_show = [ 1, '...', $total_pages - 4, $total_pages - 3, $total_pages - 2, $total_pages - 1, $total_pages ];
		} else {
			$pages_to_show = [ 1, '...', $current_page - 1, $current_page, $current_page + 1, '...', $total_pages ];
		}

		$is_first = ( 1 === $current_page );
		$is_last = ( $total_pages === $current_page );

		$html = '<nav class="backupease-pagination pwp-pagination" aria-label="' . esc_attr__( 'Backup history pages', 'backupease' ) . '">';

		$html .= '<button type="button" class="backupease-page-btn pwp-page-btn backupease-page-nav" data-page="1"';
		if ( $is_first ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'First page', 'backupease' ) . '">&laquo;</button>';

		$prev_page = max( 1, $current_page - 1 );
		$html .= '<button type="button" class="backupease-page-btn pwp-page-btn backupease-page-nav" data-page="' . esc_attr( $prev_page ) . '"';
		if ( $is_first ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'Previous page', 'backupease' ) . '">&lsaquo;</button>';

		foreach ( $pages_to_show as $page ) {
			if ( '...' === $page ) {
				$html .= '<span class="backupease-page-ellipsis" aria-hidden="true">&hellip;</span>';
			} else {
				$is_current = ( $page === $current_page );
				$page_classes = 'backupease-page-btn pwp-page-btn' . ( $is_current ? ' active' : '' );
				$html .= '<button type="button" class="' . esc_attr( $page_classes ) . '" data-page="' . esc_attr( $page ) . '"';
				if ( $is_current ) {
					$html .= ' aria-current="page" disabled';
				}
				// translators: %d is the page number.
				$html .= ' aria-label="' . esc_attr( sprintf( __( 'Page %d', 'backupease' ), $page ) ) . '">' . esc_html( $page ) . '</button>';
			}
		}

		$next_page = min( $total_pages, $current_page + 1 );
		$html .= '<button type="button" class="backupease-page-btn pwp-page-btn backupease-page-nav" data-page="' . esc_attr( $next_page ) . '"';
		if ( $is_last ) {
			$html .= ' disabled aria-disabled="true"';
		}
		$html .= ' aria-label="' . esc_attr__( 'Next page', 'backupease' ) . '">&rsaquo;</button>';

		$html .= '<button type="button" class="backupease-page-btn pwp-page-btn backupease-page-nav" data-page="' . esc_attr( $total_pages ) . '"';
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Security check failed.', 'backupease' ) ] );
		}

		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions.', 'backupease' ) ] );
		}

		$per_page = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 10;
		if ( ! in_array( $per_page, [ 10, 20, 50 ], true ) ) {
			$per_page = 10;
		}
		$page = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
		if ( $page < 1 ) {
			$page = 1;
		}

		$total = BackupHistory::get_backup_count();
		$total_pages = (int) ceil( $total / $per_page );
		$page = min( $page, max( 1, $total_pages ) );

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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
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
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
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
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save_excluded_tables' ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}
		
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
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

		if ( ! self::can_manage_backups() ) {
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
	 * Build the transient key carrying live progress for one upload.
	 *
	 * Keyed by provider as well as backup, because a single backup can be uploaded
	 * to several destinations at once. A backup-only key let two concurrent workers
	 * write to the same record, so whichever finished first marked the other one
	 * complete while it was still transferring.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return string Transient key.
	 */
	public static function upload_progress_key( int $backup_id, string $provider ): string {
		return 'backupease_upload_progress_' . $backup_id . '_' . sanitize_key( $provider );
	}

	/**
	 * Human-readable names for every storage destination, add-ons included.
	 *
	 * Add-ons register their slugs through `backupease_storage_labels`, so this is
	 * the only way to name a destination that the free plugin does not implement
	 * itself. ucfirst() on the slug is not a substitute - it renders "Ftp",
	 * "Sftp" and "S3compatible", which is what the upload log used to show.
	 *
	 * @return array Slug => label.
	 */
	public static function get_storage_labels(): array {
		return apply_filters(
			'backupease_storage_labels',
			[
				'local'       => __( 'Local Server', 'backupease' ),
				'googledrive' => __( 'Google Drive', 'backupease' ),
			]
		);
	}

	/**
	 * Name one storage destination, falling back to its slug when unregistered.
	 *
	 * @param string $slug Destination slug.
	 *
	 * @return string Display label.
	 */
	public static function get_storage_label( string $slug ): string {
		$labels = self::get_storage_labels();

		return (string) ( $labels[ $slug ] ?? $slug );
	}

	/**
	 * Path of the flag file carrying the cancel request for one upload.
	 *
	 * A file rather than a transient, and this is not a style choice. The upload
	 * worker is a single long-lived request that has to notice a flag raised by a
	 * *different* request while it is still running, and the options API cannot
	 * deliver that: get_option() records every miss in the request-local
	 * `notoptions` cache (wp-includes/option.php) and short-circuits there for the
	 * rest of the request. The worker's own pre-flight check is a miss, so it
	 * poisons that cache before the first chunk is even sent and every later check
	 * answers false without touching the database. An external object cache does
	 * not save it either - drop-ins memoise reads in-process too.
	 *
	 * The staging directory is already this plugin's cross-process channel:
	 * BackupEngine cancels a running backup through backup-state.json, and the
	 * slot registry is guarded by upload-slots.lock. clearstatcache() gives an
	 * honest answer every time.
	 *
	 * Kept separate from the progress transient for a second reason: the worker
	 * rewrites that record on every chunk, so a `cancelled` flag written into it
	 * by the cancel request would be wiped by the very next progress write - the
	 * same read-modify-write race BackupEngine defends against with its sticky
	 * cancellation guard (see BackupEngine::save_state()).
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return string Absolute path to the flag file.
	 */
	public static function upload_cancel_flag_file( int $backup_id, string $provider ): string {
		return BackupEngine::get_instance()->get_staging_dir()
			. '/upload-cancel-' . $backup_id . '-' . sanitize_key( $provider ) . '.flag';
	}

	/**
	 * Whether the user has asked for this upload to stop.
	 *
	 * Called from inside each storage provider's chunk loop, in both this plugin
	 * and Pro, so it is public API. Providers must treat a true return as a hard
	 * stop: close handles, abort the remote session where the protocol supports
	 * it, and return a `backupease_upload_cancelled` WP_Error.
	 *
	 * @param int    $backup_id Backup post ID. 0 during a normal backup run, where
	 *                          cancellation is handled by BackupEngine instead.
	 * @param string $provider  Destination provider slug.
	 *
	 * A worker that a newer attempt has taken over also gets true, so it stops at
	 * its next chunk instead of sending alongside the new one.
	 *
	 * @return bool True if a cancel request is pending.
	 */
	public static function is_upload_cancelled( int $backup_id, string $provider ): bool {
		if ( $backup_id <= 0 ) {
			return false;
		}

		$flag_file = self::upload_cancel_flag_file( $backup_id, $provider );

		clearstatcache( true, $flag_file );

		return file_exists( $flag_file ) || self::is_upload_superseded( $backup_id, $provider );
	}

	/**
	 * Path of the file holding the ID of the newest attempt at one upload.
	 *
	 * A file for the same reason as the cancel flag: an option read by a
	 * long-running worker would be answered from its own cache.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return string Absolute path to the file.
	 */
	private static function upload_attempt_file( int $backup_id, string $provider ): string {
		return BackupEngine::get_instance()->get_staging_dir()
			. '/upload-attempt-' . $backup_id . '-' . sanitize_key( $provider ) . '.txt';
	}

	/**
	 * Claim this worker's attempt ID so only one request can run it.
	 *
	 * A loopback delivered twice (a proxy or web server retrying the request)
	 * gives two workers the same attempt ID, so neither sees itself replaced
	 * and both upload and write progress. The first to create the claim file
	 * wins; the second gets false and must stop.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 * @param string $attempt   Attempt ID sent with the loopback.
	 *
	 * @return bool True if this request now owns the attempt, or no ID was sent.
	 */
	private static function claim_upload_attempt( int $backup_id, string $provider, string $attempt ): bool {
		if ( '' === $attempt ) {
			return true;
		}

		$claim = self::upload_claim_file( $backup_id, $provider, $attempt );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors
		$handle = @fopen( $claim, 'x' );

		if ( false === $handle ) {
			return ! file_exists( $claim );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return true;
	}

	/**
	 * Path of the file that marks one attempt ID as taken by a worker.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 * @param string $attempt   Attempt ID.
	 *
	 * @return string Absolute path to the file.
	 */
	private static function upload_claim_file( int $backup_id, string $provider, string $attempt ): string {
		return BackupEngine::get_instance()->get_staging_dir()
			. '/upload-claim-' . $backup_id . '-' . sanitize_key( $provider ) . '-' . sanitize_key( $attempt ) . '.txt';
	}

	/**
	 * Delete the claim files of earlier attempts at one upload.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return void
	 */
	private static function clear_upload_claims( int $backup_id, string $provider ): void {
		$files = glob( BackupEngine::get_instance()->get_staging_dir() . '/upload-claim-' . $backup_id . '-' . sanitize_key( $provider ) . '-*.txt' );

		foreach ( is_array( $files ) ? $files : [] as $file ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Whether this worker's upload has been started again by a newer attempt.
	 *
	 * Only a worker knows its own attempt ID, so every other request gets false.
	 * A missing or unreadable file also gets false: stopping a worker on a
	 * guess would be worse than two of them overlapping for one chunk.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return bool
	 */
	private static function is_upload_superseded( int $backup_id, string $provider ): bool {
		$worker = self::$upload_worker;

		if ( null === $worker || $worker['backup_id'] !== $backup_id || $worker['provider'] !== $provider || '' === $worker['attempt'] ) {
			return false;
		}

		$file = self::upload_attempt_file( $backup_id, $provider );

		clearstatcache( true, $file );

		if ( ! is_readable( $file ) ) {
			return false;
		}

		$newest = trim( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return '' !== $newest && $newest !== $worker['attempt'];
	}

	/**
	 * Remember whether the last provider request gave up after all its retries.
	 *
	 * Called by HttpRetry after every request, so the flag always describes the
	 * request that ended the upload.
	 *
	 * @param bool $gave_up True when a network or server failure outlasted the retries.
	 *
	 * @return void
	 */
	public static function record_request_outcome( bool $gave_up ): void {
		self::$upload_network_failure = $gave_up;
	}

	/**
	 * Report the bytes of a chunk while it is still being sent.
	 *
	 * Providers set this before a chunk request and clear it with null after,
	 * so the card moves during a long chunk instead of only between chunks.
	 * Only the background upload worker calls it back.
	 *
	 * @param callable|null $reporter Receives the bytes of the request body sent so far.
	 *
	 * @return void
	 */
	public static function report_upload_bytes( ?callable $reporter ): void {
		self::$upload_reporter = $reporter;
	}

	/**
	 * http_api_curl callback: watch every request the upload worker makes.
	 *
	 * @param resource|\CurlHandle $handle cURL handle about to be executed.
	 *
	 * @return void
	 */
	public static function watch_upload_request( $handle ): void {
		curl_setopt( $handle, CURLOPT_NOPROGRESS, false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		curl_setopt( $handle, CURLOPT_PROGRESSFUNCTION, [ __CLASS__, 'on_upload_request_progress' ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
	}

	/**
	 * cURL progress callback for the upload worker's requests.
	 *
	 * Writes the heartbeat that tells the progress poll this worker is alive,
	 * and passes the bytes sent to the provider's reporter. Both are throttled,
	 * because cURL calls this many times a second.
	 *
	 * @param resource|\CurlHandle $handle        cURL handle.
	 * @param int|float            $download_size Bytes expected to download.
	 * @param int|float            $downloaded    Bytes downloaded so far.
	 * @param int|float            $upload_size   Bytes expected to upload.
	 * @param int|float            $uploaded      Bytes uploaded so far.
	 *
	 * @return int Always 0: returning anything else aborts the request.
	 */
	public static function on_upload_request_progress( $handle, $download_size, $downloaded, $upload_size, $uploaded ): int {
		$now = time();

		if ( $now - self::$upload_beat_at >= 10 ) {
			self::write_upload_beat();
		}

		if ( null !== self::$upload_reporter && $uploaded > 0 && $now - self::$upload_reported_at >= 3 ) {
			self::$upload_reported_at = $now;
			call_user_func( self::$upload_reporter, (int) $uploaded );
		}

		return 0;
	}

	/**
	 * Write the worker's heartbeat.
	 *
	 * @return void
	 */
	private static function write_upload_beat(): void {
		if ( null === self::$upload_worker ) {
			return;
		}

		self::$upload_beat_at = time();
		set_transient( self::upload_progress_key( self::$upload_worker['backup_id'], self::$upload_worker['provider'] ) . '_beat', self::$upload_beat_at, self::UPLOAD_SLOT_TTL );
	}

	/**
	 * Raise the cancel flag for one upload.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return bool True if the flag is now in place.
	 */
	private static function raise_upload_cancel_flag( int $backup_id, string $provider ): bool {
		$flag_file = self::upload_cancel_flag_file( $backup_id, $provider );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors
		$written = @file_put_contents( $flag_file, (string) time(), LOCK_EX );

		if ( false === $written ) {
			Logger::error( sprintf( 'Could not write upload cancel flag for backup #%d (%s)', $backup_id, $provider ) );

			return false;
		}

		return true;
	}

	/**
	 * Clear the cancel flag for one upload.
	 *
	 * Safe to call unconditionally; every terminal path of the worker does, so a
	 * cancel that lost the race to a finishing upload cannot survive to kill the
	 * next upload to the same destination.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return void
	 */
	private static function clear_upload_cancel_flag( int $backup_id, string $provider ): void {
		$flag_file = self::upload_cancel_flag_file( $backup_id, $provider );

		clearstatcache( true, $flag_file );

		if ( file_exists( $flag_file ) ) {
			wp_delete_file( $flag_file );
		}
	}

	/**
	 * Record a cancelled upload as terminal and hand the slot to the next in line.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return void
	 */
	private static function finish_cancelled_upload( int $backup_id, string $provider ): void {
		self::clear_upload_cancel_flag( $backup_id, $provider );

		set_transient( self::upload_progress_key( $backup_id, $provider ), [
			'status'   => 'cancelled',
			'progress' => 0,
			'phase'    => __( 'Upload cancelled', 'backupease' ),
		], 60 );

		self::release_slot_and_drain( $backup_id, $provider );
	}

	/**
	 * Shutdown handler for the upload worker: fail an upload that never finished.
	 *
	 * Runs after every worker exit. The normal paths have already replaced the
	 * 'uploading' record with a final status, so this only acts when PHP stopped
	 * the worker part way, for example on a time limit or memory fatal. A worker
	 * killed outright by the server never reaches shutdown; that case is caught
	 * by the stall check in ajax_get_upload_progress().
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return void
	 */
	public static function fail_abandoned_upload( int $backup_id, string $provider ): void {
		if ( self::is_upload_superseded( $backup_id, $provider ) ) {
			return;
		}

		$state = get_transient( self::upload_progress_key( $backup_id, $provider ) );
		if ( ! is_array( $state ) || 'uploading' !== ( $state['status'] ?? '' ) ) {
			return;
		}

		$last_error = error_get_last();
		$fatal      = is_array( $last_error ) && in_array( $last_error['type'], [ E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ], true );

		Logger::error( sprintf(
			'Upload to %s for backup #%d stopped before finishing%s',
			$provider,
			$backup_id,
			$fatal ? ': ' . $last_error['message'] : ''
		) );

		self::resume_stopped_upload( $backup_id, $provider );
	}

	/**
	 * Start a stopped upload again, or fail it once it has been started again
	 * UPLOAD_AUTO_RESUMES times.
	 *
	 * The new worker gets a new attempt ID, so if the old one is alive after all
	 * it stops at its next chunk. OneDrive picks up from the bytes Microsoft
	 * already has; the other providers send the file again. The slot stays held
	 * throughout, so nothing queued jumps in between.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 * @param string $message   Error to show if it is not started again. Empty for the generic one.
	 *
	 * @return void
	 */
	private static function resume_stopped_upload( int $backup_id, string $provider, string $message = '' ): void {
		$key = self::upload_progress_key( $backup_id, $provider );

		if ( self::is_upload_cancelled( $backup_id, $provider ) ) {
			self::finish_cancelled_upload( $backup_id, $provider );
			return;
		}

		$resumes = (int) get_transient( $key . '_resumes' );

		if ( $resumes >= self::UPLOAD_AUTO_RESUMES ) {
			Logger::error( sprintf( 'Upload to %s for backup #%d stopped again after %d automatic restarts; giving up', $provider, $backup_id, $resumes ) );
			self::fail_stopped_upload( $backup_id, $provider, $message, true );
			return;
		}

		++$resumes;
		set_transient( $key . '_resumes', $resumes, self::UPLOAD_SLOT_TTL );
		delete_transient( $key . '_seen' );
		delete_transient( $key . '_beat' );

		Logger::warning( sprintf( 'Upload to %s for backup #%d stopped; starting it again (%d of %d)', $provider, $backup_id, $resumes, self::UPLOAD_AUTO_RESUMES ) );

		$state = get_transient( $key );
		$state = is_array( $state ) ? $state : [];

		set_transient( $key, [
			'status'   => 'uploading',
			'progress' => $state['progress'] ?? 0,
			'phase'    => sprintf(
				/* translators: 1: this restart, 2: most restarts allowed */
				__( 'The upload stopped. Starting it again (%1$d of %2$d)...', 'backupease' ),
				$resumes,
				self::UPLOAD_AUTO_RESUMES
			),
			'uploaded' => $state['uploaded'] ?? 0,
			'total'    => $state['total'] ?? 0,
		], self::UPLOAD_SLOT_TTL );

		$acquired = self::acquire_upload_lock();

		try {
			$active = self::get_active_uploads();
			$active[ $backup_id . ':' . $provider ] = time();
			update_option( self::ACTIVE_UPLOADS_OPTION, $active, false );
		} finally {
			self::release_upload_lock( $acquired );
		}

		if ( ! self::fire_upload_loopback( $backup_id, $provider ) ) {
			self::fail_stopped_upload( $backup_id, $provider, $message, true );
		}
	}

	/**
	 * The tip shown when uploads keep stopping, or '' when it would not help.
	 *
	 * @return string
	 */
	public static function upload_aggressiveness_hint(): string {
		$settings = self::get_settings();

		if ( 'low' === ( $settings['aggressiveness'] ?? 'medium' ) ) {
			return '';
		}

		return __( 'If this keeps happening, lower "Server Resource Aggressiveness" under Settings > General. Uploads then send smaller pieces and fewer run at once, which suits slower or busier servers.', 'backupease' );
	}

	/**
	 * Mark an upload whose worker is gone as failed and free its slot.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 * @param string $message   Error to show. Empty for the generic one.
	 * @param bool   $with_hint Whether to suggest lowering the aggressiveness setting.
	 *
	 * @return void
	 */
	private static function fail_stopped_upload( int $backup_id, string $provider, string $message = '', bool $with_hint = false ): void {
		if ( '' === $message ) {
			$message = __( 'The upload stopped before it finished. Your server may have ended it early. Please try again.', 'backupease' );
		}

		delete_transient( self::upload_progress_key( $backup_id, $provider ) . '_seen' );
		set_transient( self::upload_progress_key( $backup_id, $provider ), [
			'status' => 'error',
			'phase'  => $message,
			'hint'   => $with_hint ? self::upload_aggressiveness_hint() : '',
		], 60 );

		if ( $with_hint && '' !== self::upload_aggressiveness_hint() ) {
			set_transient( 'backupease_upload_hint_' . get_current_user_id(), $provider, WEEK_IN_SECONDS );
		}

		self::clear_upload_cancel_flag( $backup_id, $provider );
		self::release_slot_and_drain( $backup_id, $provider );
	}

	/**
	 * Maximum number of provider uploads allowed to run at the same time.
	 *
	 * Derived from the existing `aggressiveness` setting rather than a dedicated
	 * field. Each upload is a loopback PHP worker running with no time limit and
	 * no memory cap, so on a small FPM pool an uncapped fan-out can starve the
	 * site of the very workers needed to serve the progress polls.
	 *
	 * @return int Concurrency cap, never below 1.
	 */
	private static function max_concurrent_uploads(): int {
		$settings = self::get_settings();
		$level    = $settings['aggressiveness'] ?? 'medium';

		$caps = [
			'low'    => 1,
			'medium' => 2,
			'high'   => 3,
		];

		$cap = $caps[ $level ] ?? $caps['medium'];

		return max( 1, (int) apply_filters( 'backupease_max_concurrent_uploads', $cap, $level ) );
	}

	/**
	 * Acquire the advisory lock guarding the upload slot registry and queue.
	 *
	 * Mirrors the atomic `save-history.lock` pattern in CLI\BackupCommand: an
	 * `x`-mode fopen is O_CREAT|O_EXCL, so exactly one process wins. Unlike that
	 * one this spins briefly rather than giving up, because two near-simultaneous
	 * button clicks must both end up dispatched or queued - dropping one would
	 * silently lose the user's click.
	 *
	 * @return bool True if the lock is held by this process.
	 */
	private static function acquire_upload_lock(): bool {
		$lock_file = BackupEngine::get_instance()->get_staging_dir() . '/upload-slots.lock';

		if ( file_exists( $lock_file ) && ( time() - (int) @filemtime( $lock_file ) ) > 30 ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			Logger::warning( 'Removing stale upload-slots.lock left by a previous request' );
			wp_delete_file( $lock_file );
		}

		for ( $attempt = 0; $attempt < 20; $attempt++ ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors
			$handle = @fopen( $lock_file, 'x' );
			if ( false !== $handle ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				return true;
			}
			usleep( 50000 );
		}

		Logger::warning( 'Could not acquire upload-slots.lock within 1s; proceeding without it' );

		return false;
	}

	/**
	 * Release the upload slot lock.
	 *
	 * @param bool $acquired Whether this process actually holds the lock.
	 *
	 * @return void
	 */
	private static function release_upload_lock( bool $acquired ): void {
		if ( ! $acquired ) {
			return;
		}

		$lock_file = BackupEngine::get_instance()->get_staging_dir() . '/upload-slots.lock';
		if ( file_exists( $lock_file ) ) {
			wp_delete_file( $lock_file );
		}
	}

	/**
	 * Read the in-flight upload registry, pruning slots whose worker never returned.
	 *
	 * A worker killed by a fatal or an OOM never releases its slot, which would
	 * wedge the queue permanently. Entries are pruned on the same 2 hour horizon
	 * as the progress transients they correspond to.
	 *
	 * @return array<string,int> Map of `{backup_id}:{provider}` to start timestamp.
	 */
	private static function get_active_uploads(): array {
		$active = get_option( self::ACTIVE_UPLOADS_OPTION, [] );
		if ( ! is_array( $active ) ) {
			return [];
		}

		$now    = time();
		$living = array_filter(
			$active,
			static function ( $started_at ) use ( $now ) {
				return ( $now - (int) $started_at ) < self::UPLOAD_SLOT_TTL;
			}
		);

		if ( count( $living ) !== count( $active ) ) {
			update_option( self::ACTIVE_UPLOADS_OPTION, $living, false );
		}

		return $living;
	}

	/**
	 * Fire the non-blocking loopback that performs one upload server-to-server.
	 *
	 * Because it is server-to-server no Cloudflare/nginx gateway timeout applies.
	 * WordPress core uses the same pattern for spawning WP-Cron (see spawn_cron()).
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $provider  Destination provider slug.
	 *
	 * @return bool True if the request was dispatched.
	 */
	private static function fire_upload_loopback( int $backup_id, string $provider ): bool {
		$attempt = strtolower( wp_generate_password( 16, false ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors
		if ( false === @file_put_contents( self::upload_attempt_file( $backup_id, $provider ), $attempt, LOCK_EX ) ) {
			Logger::warning( sprintf( 'Could not write upload attempt file for backup #%d (%s)', $backup_id, $provider ) );
		}

		self::clear_upload_claims( $backup_id, $provider );

		$cookies = [];
		foreach ( $_COOKIE as $cookie_name => $cookie_value ) {
			$cookies[] = new \WP_Http_Cookie(
				[
					'name'  => sanitize_text_field( $cookie_name ),
					'value' => sanitize_text_field( wp_unslash( $cookie_value ) ),
				]
			);
		}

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
					'attempt'   => $attempt,
				],
			]
		);

		return ! is_wp_error( $loopback_result );
	}

	/**
	 * Release this upload's slot and start the next queued upload, if any.
	 *
	 * Called on every exit path of the background worker - success and failure
	 * alike - so a failed upload can never strand the queue. Draining by chaining
	 * from the finishing worker avoids any dependency on cron.
	 *
	 * @param int    $backup_id Backup post ID that just finished.
	 * @param string $provider  Provider slug that just finished.
	 *
	 * @return void
	 */
	private static function release_slot_and_drain( int $backup_id, string $provider ): void {
		delete_transient( self::upload_progress_key( $backup_id, $provider ) . '_seen' );
		delete_transient( self::upload_progress_key( $backup_id, $provider ) . '_beat' );

		$acquired = self::acquire_upload_lock();

		try {
			$active = self::get_active_uploads();
			unset( $active[ $backup_id . ':' . $provider ] );

			$queue = get_option( self::UPLOAD_QUEUE_OPTION, [] );
			if ( ! is_array( $queue ) ) {
				$queue = [];
			}

			$next = null;
			if ( count( $active ) < self::max_concurrent_uploads() ) {
				$next = array_shift( $queue );
			}

			if ( is_array( $next ) && ! empty( $next['provider'] ) ) {
				$active[ (int) $next['backup_id'] . ':' . $next['provider'] ] = time();
			}

			update_option( self::ACTIVE_UPLOADS_OPTION, $active, false );
			update_option( self::UPLOAD_QUEUE_OPTION, array_values( $queue ), false );
		} finally {
			self::release_upload_lock( $acquired );
		}

		if ( is_array( $next ) && ! empty( $next['provider'] ) ) {
			$next_id       = (int) $next['backup_id'];
			$next_provider = (string) $next['provider'];

			set_transient( self::upload_progress_key( $next_id, $next_provider ), [
				'status'   => 'uploading',
				'progress' => 0,
				'phase'    => __( 'Starting upload...', 'backupease' ),
				'uploaded' => 0,
				'total'    => 0,
				'started'  => time(),
			], self::UPLOAD_SLOT_TTL );

			if ( ! self::fire_upload_loopback( $next_id, $next_provider ) ) {
				set_transient( self::upload_progress_key( $next_id, $next_provider ), [
					'status' => 'error',
					'phase'  => __( 'Failed to start background upload. Please try again.', 'backupease' ),
				], 60 );
				self::release_slot_and_drain( $next_id, $next_provider );
			}
		}
	}

	/**
	 * AJAX: Upload a backup to a storage destination (on-demand or retry).
	 *
	 * Returns immediately, either after firing a non-blocking loopback request or
	 * after queueing the upload behind the concurrency cap, so that reverse-proxy
	 * gateway timeouts (Cloudflare 504 etc.) never affect the upload. The loopback
	 * runs `ajax_do_retry_upload()` server-to-server - no browser connection is
	 * held open. Progress is polled from a per-provider transient, so several
	 * destinations can run at once without their progress records colliding.
	 *
	 * @return void
	 */
	public function ajax_retry_upload(): void {
		check_ajax_referer( 'backupease_security', 'security' );
		if ( ! self::can_manage_backups() ) {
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

		self::clear_upload_cancel_flag( $backup_id, $provider );

		delete_transient( self::upload_progress_key( $backup_id, $provider ) . '_seen' );
		delete_transient( self::upload_progress_key( $backup_id, $provider ) . '_beat' );
		delete_transient( self::upload_progress_key( $backup_id, $provider ) . '_resumes' );

		$slot_key = $backup_id . ':' . $provider;
		$acquired = self::acquire_upload_lock();
		$dispatch = false;

		try {
			$active = self::get_active_uploads();

			if ( isset( $active[ $slot_key ] ) ) {
				self::release_upload_lock( $acquired );
				wp_send_json_success( [ 'status' => 'already_running' ] );
			}

			$queue = get_option( self::UPLOAD_QUEUE_OPTION, [] );
			if ( ! is_array( $queue ) ) {
				$queue = [];
			}

			foreach ( $queue as $queued ) {
				if ( (int) ( $queued['backup_id'] ?? 0 ) === $backup_id && ( $queued['provider'] ?? '' ) === $provider ) {
					self::release_upload_lock( $acquired );
					wp_send_json_success( [ 'status' => 'queued' ] );
				}
			}

			if ( count( $active ) < self::max_concurrent_uploads() ) {
				$active[ $slot_key ] = time();
				update_option( self::ACTIVE_UPLOADS_OPTION, $active, false );
				$dispatch = true;
			} else {
				$queue[] = [
					'backup_id' => $backup_id,
					'provider'  => $provider,
				];
				update_option( self::UPLOAD_QUEUE_OPTION, array_values( $queue ), false );
			}
		} finally {
			self::release_upload_lock( $acquired );
		}

		if ( ! $dispatch ) {
			set_transient( self::upload_progress_key( $backup_id, $provider ), [
				'status'   => 'queued',
				'progress' => 0,
				'phase'    => __( 'Queued - waiting for a free upload slot...', 'backupease' ),
				'uploaded' => 0,
				'total'    => 0,
			], self::UPLOAD_SLOT_TTL );

			wp_send_json_success( [ 'status' => 'queued' ] );
		}

		set_transient( self::upload_progress_key( $backup_id, $provider ), [
			'status'   => 'uploading',
			'progress' => 0,
			'phase'    => __( 'Starting upload...', 'backupease' ),
			'uploaded' => 0,
			'total'    => 0,
			'started'  => time(),
		], self::UPLOAD_SLOT_TTL );

		if ( ! self::fire_upload_loopback( $backup_id, $provider ) ) {
			set_transient( self::upload_progress_key( $backup_id, $provider ), [
				'status' => 'error',
				'phase'  => __( 'Failed to start background upload. Please try again.', 'backupease' ),
			], 60 );
			self::release_slot_and_drain( $backup_id, $provider );
			wp_send_json_error( [ 'message' => __( 'Failed to start background upload. Please try again.', 'backupease' ) ] );
		}

		wp_send_json_success( [ 'status' => 'started' ] );
	}
	
	/**
	 * AJAX: Return the current upload progress for a specific on-demand / retry upload.
	 *
	 * Reads the `backupease_upload_progress_{backup_id}_{provider}` transient and
	 * returns it as JSON. Each call completes in <50ms - no long-lived connection,
	 * no proxy timeout.
	 *
	 * @return void
	 */
	public function ajax_get_upload_progress(): void {
		check_ajax_referer( 'backupease_security', 'security' );
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions', 'backupease' ) ] );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? (int) $_POST['backup_id'] : 0;
		$provider  = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';

		if ( ! $backup_id || ! $provider ) {
			wp_send_json_error( [ 'message' => __( 'Invalid backup ID or provider', 'backupease' ) ] );
		}

		$state = get_transient( self::upload_progress_key( $backup_id, $provider ) );

		if ( is_array( $state ) && 'uploading' === ( $state['status'] ?? '' ) && ! empty( $state['total'] ) && self::is_upload_cancelled( $backup_id, $provider ) ) {
			$flag_age = time() - (int) filemtime( self::upload_cancel_flag_file( $backup_id, $provider ) );

			if ( $flag_age > self::UPLOAD_CANCEL_GRACE_SECONDS ) {
				Logger::warning( sprintf(
					'Upload to %s for backup #%d did not respond to cancel within %d seconds; treating it as stopped',
					$provider,
					$backup_id,
					self::UPLOAD_CANCEL_GRACE_SECONDS
				) );

				delete_transient( self::upload_progress_key( $backup_id, $provider ) . '_seen' );
				set_transient( self::upload_progress_key( $backup_id, $provider ), [
					'status'   => 'cancelled',
					'progress' => 0,
					'phase'    => __( 'Upload cancelled', 'backupease' ),
				], 60 );
				self::release_slot_and_drain( $backup_id, $provider );
				$state = get_transient( self::upload_progress_key( $backup_id, $provider ) );
			}
		}

		$beat_key = self::upload_progress_key( $backup_id, $provider ) . '_beat';

		if ( is_array( $state ) && 'uploading' === ( $state['status'] ?? '' ) && empty( $state['total'] ) && ! empty( $state['started'] )
			&& time() - (int) $state['started'] > self::UPLOAD_START_SECONDS
			&& false === get_transient( $beat_key )
		) {
			$acquired = self::acquire_upload_lock();
			$state    = get_transient( self::upload_progress_key( $backup_id, $provider ) );

			if ( is_array( $state ) && 'uploading' === ( $state['status'] ?? '' ) && empty( $state['total'] ) && false === get_transient( $beat_key ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors
				@file_put_contents( self::upload_attempt_file( $backup_id, $provider ), strtolower( wp_generate_password( 16, false ) ), LOCK_EX );

				Logger::error( sprintf( 'Upload to %s for backup #%d never started: the background request did not reach the site', $provider, $backup_id ) );
				set_transient( self::upload_progress_key( $backup_id, $provider ), [
					'status' => 'error',
					'phase'  => __( 'The upload did not start. BackupEase runs uploads through a request your site sends to itself, and that request did not arrive. Check Tools > Site Health for a loopback error, then try again.', 'backupease' ),
				], 60 );
				self::release_upload_lock( $acquired );
				self::release_slot_and_drain( $backup_id, $provider );
			} else {
				self::release_upload_lock( $acquired );
			}

			$state = get_transient( self::upload_progress_key( $backup_id, $provider ) );
		}

		if ( is_array( $state ) && 'uploading' === ( $state['status'] ?? '' ) && ! empty( $state['total'] ) ) {
			$seen_key = self::upload_progress_key( $backup_id, $provider ) . '_seen';
			$seen     = get_transient( $seen_key );
			$uploaded = (int) ( $state['uploaded'] ?? 0 );

			$beat = get_transient( self::upload_progress_key( $backup_id, $provider ) . '_beat' );

			if ( false !== $beat && time() - (int) $beat > self::UPLOAD_BEAT_SECONDS ) {
				Logger::error( sprintf(
					'Upload to %s for backup #%d stopped responding at %s; treating it as stopped',
					$provider,
					$backup_id,
					size_format( $uploaded, 2 )
				) );
				self::resume_stopped_upload( $backup_id, $provider );
				$state = get_transient( self::upload_progress_key( $backup_id, $provider ) );
			} elseif ( ! is_array( $seen ) || (int) ( $seen['uploaded'] ?? -1 ) !== $uploaded ) {
				set_transient( $seen_key, [
					'uploaded' => $uploaded,
					'time'     => time(),
				], self::UPLOAD_SLOT_TTL );
			} elseif ( time() - (int) $seen['time'] > self::UPLOAD_STALL_SECONDS ) {
				Logger::error( sprintf(
					'Upload to %s for backup #%d made no progress for %d minutes at %s; treating it as stopped',
					$provider,
					$backup_id,
					(int) ( self::UPLOAD_STALL_SECONDS / MINUTE_IN_SECONDS ),
					size_format( $uploaded, 2 )
				) );
				self::resume_stopped_upload( $backup_id, $provider );
				$state = get_transient( self::upload_progress_key( $backup_id, $provider ) );
			}
		}

		if ( is_array( $state ) && ! empty( $state['hint'] ) ) {
			delete_transient( 'backupease_upload_hint_' . get_current_user_id() );
		}

		if ( false === $state ) {
			$state = [
				'status'   => 'not_found',
				'progress' => 0,
			];
		}

		wp_send_json_success( $state );
	}

	/**
	 * AJAX: Stop an on-demand / retry upload.
	 *
	 * Three cases, and they are genuinely different:
	 *
	 * - Still queued behind the concurrency cap. Nothing has been transferred, so
	 *   the queue entry is simply dropped and the upload is cancelled outright.
	 *   No slot is held, so release_slot_and_drain() must NOT run here - it would
	 *   promote an unrelated queued upload a second time.
	 * - Running. The worker owns the slot and is mid-transfer, so all this request
	 *   can do is raise the cancel flag; the worker notices it at its next chunk
	 *   boundary, aborts, and releases its own slot. Reported as 'cancelling'.
	 * - Neither. It already finished, failed, or its worker died. Clear the leftover
	 *   progress record so the card stops polling.
	 *
	 * Chunked uploads (Google Drive, S3, OneDrive, Dropbox) only become visible at
	 * the destination when the final chunk commits the session, so abandoning one
	 * mid-flight leaves no file behind. FTP and SFTP transfer in a single blocking
	 * call and cannot be interrupted once started - see ajax_do_retry_upload().
	 *
	 * @return void
	 */
	public function ajax_cancel_upload(): void {
		check_ajax_referer( 'backupease_security', 'security' );
		if ( ! self::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions', 'backupease' ) ] );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? (int) $_POST['backup_id'] : 0;
		$provider  = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';

		if ( ! $backup_id || ! $provider ) {
			wp_send_json_error( [ 'message' => __( 'Invalid backup ID or provider', 'backupease' ) ] );
		}

		$slot_key = $backup_id . ':' . $provider;
		$acquired = self::acquire_upload_lock();
		$status   = 'cancelled';

		try {
			$queue = get_option( self::UPLOAD_QUEUE_OPTION, [] );
			if ( ! is_array( $queue ) ) {
				$queue = [];
			}

			$remaining = [];
			$was_queued = false;

			foreach ( $queue as $queued ) {
				if ( (int) ( $queued['backup_id'] ?? 0 ) === $backup_id && ( $queued['provider'] ?? '' ) === $provider ) {
					$was_queued = true;
					continue;
				}
				$remaining[] = $queued;
			}

			if ( $was_queued ) {
				update_option( self::UPLOAD_QUEUE_OPTION, array_values( $remaining ), false );
				delete_transient( self::upload_progress_key( $backup_id, $provider ) );
				self::clear_upload_cancel_flag( $backup_id, $provider );
				Logger::info( sprintf( 'Upload to %s for backup #%d cancelled while queued', $provider, $backup_id ) );
			} else {
				$active = self::get_active_uploads();

				if ( isset( $active[ $slot_key ] ) ) {
					if ( ! self::raise_upload_cancel_flag( $backup_id, $provider ) ) {
						self::release_upload_lock( $acquired );
						$acquired = false;
						wp_send_json_error( [ 'message' => __( 'Could not signal the upload to stop.', 'backupease' ) ] );
					}

					$status = 'cancelling';
					Logger::info( sprintf( 'Cancel requested for in-flight upload to %s for backup #%d', $provider, $backup_id ) );
				} else {
					delete_transient( self::upload_progress_key( $backup_id, $provider ) );
					self::clear_upload_cancel_flag( $backup_id, $provider );
				}
			}
		} finally {
			self::release_upload_lock( $acquired );
		}

		wp_send_json_success( [ 'status' => $status ] );
	}

	/**
	 * AJAX: Background worker - performs the actual retry upload without a browser connection.
	 *
	 * Called via a non-blocking loopback from ajax_retry_upload(). Because there is no
	 * browser-facing HTTP connection, reverse-proxy gateway timeouts (Cloudflare 504, nginx)
	 * never apply. Progress is written to the per-provider
	 * backupease_upload_progress_{id}_{provider} transient, which the client polls.
	 *
	 * Every exit path below must release this upload's concurrency slot via
	 * release_slot_and_drain(), or the queue stalls and the cap leaks.
	 *
	 * @return void
	 */
	public function ajax_do_retry_upload(): void {
		check_ajax_referer( 'backupease_security', 'security' );
		if ( ! self::can_manage_backups() ) {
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

		self::$upload_worker = [
			'backup_id' => $backup_id,
			'provider'  => $provider,
			'attempt'   => isset( $_POST['attempt'] ) ? sanitize_key( wp_unslash( $_POST['attempt'] ) ) : '',
		];

		if ( ! self::claim_upload_attempt( $backup_id, $provider, self::$upload_worker['attempt'] ) ) {
			Logger::info( sprintf( 'Upload to %s for backup #%d was delivered twice; the duplicate request is not starting', $provider, $backup_id ) );
			die();
		}

		if ( self::is_upload_superseded( $backup_id, $provider ) ) {
			Logger::info( sprintf( 'Upload to %s for backup #%d was already handed to a newer attempt; not starting', $provider, $backup_id ) );
			die();
		}

		if ( '' !== self::$upload_worker['attempt'] ) {
			$claimed = self::$upload_worker['attempt'] . '-' . strtolower( wp_generate_password( 8, false ) );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors
			$handle = @fopen( self::upload_attempt_file( $backup_id, $provider ), 'c+' );

			if ( $handle && flock( $handle, LOCK_EX ) ) {
				$newest = trim( (string) stream_get_contents( $handle ) );

				if ( '' !== $newest && $newest !== self::$upload_worker['attempt'] ) {
					flock( $handle, LOCK_UN );
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					Logger::info( sprintf( 'Upload to %s for backup #%d was already handed to a newer attempt; not starting', $provider, $backup_id ) );
					die();
				}

				ftruncate( $handle, 0 );
				rewind( $handle );
				fwrite( $handle, $claimed ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fflush( $handle );
				flock( $handle, LOCK_UN );
				self::$upload_worker['attempt'] = sanitize_key( $claimed );
			}

			if ( $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}

		self::write_upload_beat();
		add_action( 'http_api_curl', [ __CLASS__, 'watch_upload_request' ] );

		register_shutdown_function( [ __CLASS__, 'fail_abandoned_upload' ], $backup_id, $provider );

		if ( self::is_upload_cancelled( $backup_id, $provider ) ) {
			self::finish_cancelled_upload( $backup_id, $provider );
			die();
		}

		$backup = get_post( $backup_id );
		if ( ! $backup || 'backupease_backup' !== $backup->post_type ) {
			set_transient( self::upload_progress_key( $backup_id, $provider ), [
				'status' => 'error',
				'phase'  => __( 'Backup not found', 'backupease' ),
			], 60 );
			self::clear_upload_cancel_flag( $backup_id, $provider );
			self::release_slot_and_drain( $backup_id, $provider );
			die();
		}

		$db_file  = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_db_file', true ) );
		$zip_file = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_zip_file', true ) );

		if ( ( empty( $db_file ) || ! file_exists( $db_file ) ) && ( empty( $zip_file ) || ! file_exists( $zip_file ) ) ) {
			set_transient( self::upload_progress_key( $backup_id, $provider ), [
				'status' => 'error',
				'phase'  => __( 'Backup files not found', 'backupease' ),
			], 60 );
			self::clear_upload_cancel_flag( $backup_id, $provider );
			self::release_slot_and_drain( $backup_id, $provider );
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

		self::report_upload_bytes( null );

		if ( ! $upload_success ) {
			if ( self::is_upload_superseded( $backup_id, $provider ) ) {
				Logger::info( sprintf( 'Upload to %s for backup #%d handed over to a newer attempt', $provider, $backup_id ) );
				die();
			}

			if ( self::is_upload_cancelled( $backup_id, $provider ) ) {
				Logger::info( sprintf( 'Upload to %s for backup #%d cancelled by user', $provider, $backup_id ) );
				self::finish_cancelled_upload( $backup_id, $provider );
				die();
			}

			if ( self::$upload_network_failure ) {
				Logger::error( sprintf( 'Upload to %s for backup #%d failed: %s', $provider, $backup_id, $error_message ) );
				self::resume_stopped_upload( $backup_id, $provider, $error_message );
				die();
			}

			set_transient( self::upload_progress_key( $backup_id, $provider ), [
				'status' => 'error',
				'phase'  => $error_message,
			], 60 );
			self::clear_upload_cancel_flag( $backup_id, $provider );
			self::release_slot_and_drain( $backup_id, $provider );
			die();
		}

		$superseded = self::is_upload_superseded( $backup_id, $provider );

		if ( ! $superseded ) {
			self::clear_upload_cancel_flag( $backup_id, $provider );
		}

		$meta_lock = self::acquire_upload_lock();

		try {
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
		} finally {
			self::release_upload_lock( $meta_lock );
		}

		if ( $superseded ) {
			Logger::info( sprintf( 'Upload to %s for backup #%d finished after a newer attempt took over', $provider, $backup_id ) );
			die();
		}

		if ( 'googledrive' === $provider ) {
			$current_settings = self::get_settings();
			if ( isset( $current_settings['google_drive_auth_error'] ) ) {
				unset( $current_settings['google_drive_auth_error'], $current_settings['google_drive_auth_error_time'] );
				self::save_settings( $current_settings );
			}
		}

		$storage_labels = apply_filters( 'backupease_storage_labels', [
			'local'       => __( 'Local Server', 'backupease' ),
			'googledrive' => __( 'Google Drive', 'backupease' ),
		] );

		set_transient( self::upload_progress_key( $backup_id, $provider ), [
			'status'   => 'complete',
			'progress' => 100,
			'phase'    => __( 'Upload complete', 'backupease' ),
			'message'  => sprintf(
				/* translators: %s: storage provider name (e.g. Google Drive, Dropbox) */
				__( 'Upload to %s completed', 'backupease' ),
				$storage_labels[ $provider ] ?? ucfirst( $provider )
			),
		], 60 );

		self::release_slot_and_drain( $backup_id, $provider );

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
		
		$folder_error = StorageProviders\GoogleDrive::folder_id_error( (string) ( $settings['google_drive_folder_id'] ?? '' ) );
		if ( null !== $folder_error ) {
			$error_message = $folder_error->get_error_message();
			Logger::error( $error_message );

			return false;
		}
		$folder_id = $settings['google_drive_folder_id'] ?? '';
		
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
		
		$db_exists  = ! empty( $db_file )  && file_exists( $db_file );
		$zip_exists = ! empty( $zip_file ) && file_exists( $zip_file );
		$db_size    = $db_exists  ? (int) @filesize( $db_file )  : 0;
		$zip_size   = $zip_exists ? (int) @filesize( $zip_file ) : 0;
		$total_size = $db_size + $zip_size;
		$db_end_pct = ( $db_size > 0 && $total_size > 0 ) ? round( ( $db_size / $total_size ) * 100.0, 1 ) : 100.0;

		if ( $db_exists ) {
			$result = $drive->upload_file( $db_file, basename( $db_file ), [
				'progress_start' => 0.0,
				'progress_end'   => $db_end_pct,
				'backup_id'      => $backup_id,
				'room_bytes'     => $zip_exists ? $total_size : 0,
			] );
			if ( is_wp_error( $result ) ) {
				// translators: %s is the upload error message.
				$error_message = sprintf( __( 'Failed to upload database: %s', 'backupease' ), $result->get_error_message() );
				Logger::error( $error_message );

				return false;
			}

			if ( isset( $result['id'] ) ) {
				update_post_meta( $backup_id, '_backupease_googledrive_db_file_id', $result['id'] );
			}
		}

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

		if ( ! self::can_manage_backups() ) {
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

			$has_db  = ! empty( $db_file );
			$has_zip = ! empty( $zip_file );

			$type_db  = isset( $meta['_backupease_include_db'][0] ) ? '1' === $meta['_backupease_include_db'][0] : $has_db;
			$type_zip = isset( $meta['_backupease_include_files'][0] ) ? '1' === $meta['_backupease_include_files'][0] : $has_zip;
			if ( $type_db && $type_zip ) {
				$type = 'full';
			} elseif ( $type_db ) {
				$type = 'database';
			} else {
				$type = 'files';
			}

			if ( 'complete' === $status && empty( $failed_destinations ) ) {
				$status_key = 'success';
			} elseif ( 'complete' === $status ) {
				$status_key = 'warning';
			} else {
				$status_key = 'failed';
			}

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

			$total_size     = $db_size + $zip_size;
			$size_formatted = $total_size > 0 ? BackupHistory::format_size( $total_size ) : '-';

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
				'zip_file'           => $zip_file,
				'zip_format'         => BackupHistory::archive_format_label( (string) $zip_file ),
				'db_file'            => $db_file,
			];
		}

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

		$storage_options = [];
		foreach ( array_keys( $storage_slugs ) as $slug ) {
			$storage_options[] = [
				'slug'  => $slug,
				'label' => $storage_labels[ $slug ] ?? ucfirst( $slug ),
			];
		}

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

		$total_filtered = count( $filtered );
		$total_pages    = max( 1, (int) ceil( $total_filtered / $per_page ) );
		$page           = min( $page, $total_pages );
		$backups        = array_slice( $filtered, ( $page - 1 ) * $per_page, $per_page );

		foreach ( $backups as $i => $b ) {
			$backups[ $i ]['can_download_zip'] = '' !== $b['zip_file'] && file_exists( $b['zip_file'] );
			$backups[ $i ]['can_download_db']  = '' !== $b['db_file'] && file_exists( $b['db_file'] );
		}

		ob_start();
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