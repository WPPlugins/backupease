<?php
namespace BackupEase\Features;

use BackupEase\BackupEngine;
use BackupEase\BackupHistory;
use BackupEase\FileHandler;
use BackupEase\Paths;
use BackupEase\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * UpdatePrompt Feature Class - Singleton Pattern
 *
 * Offers a restore point before an administrator updates WordPress, a plugin or a
 * theme by hand. The browser side (assets/js/BackupEaseUpdatePrompt.js) stops the
 * click, asks, runs a backup through the normal engine with the `pre_update`
 * trigger, and then carries on with the update. Nothing here can block an update:
 * skipping is a client side choice, so there is no server side check to bypass.
 */
final class UpdatePrompt {
	/**
	 * Backup trigger written to the history record of a restore point.
	 */
	public const TRIGGER = 'pre_update';

	/**
	 * What a restore point contains: the database only, the database plus only what
	 * is being updated, the database plus everything except the uploads folder, or a
	 * full backup.
	 */
	public const SCOPES = [ 'db', 'items', 'code', 'full' ];

	/**
	 * Restore points kept when the setting is missing.
	 */
	public const DEFAULT_KEEP = 2;

	/**
	 * Most restore points a site can ask to keep.
	 */
	public const MAX_KEEP = 20;

	/**
	 * User meta holding the time until which this user is not asked again.
	 */
	private const SNOOZE_META = 'backupease_update_prompt_until';

	/**
	 * Seconds the "Don't ask again" box silences the prompt for.
	 */
	private const SNOOZE_SECONDS = 1800;

	/**
	 * Admin screens that show the prompt, with the capabilities that allow it
	 * (any one of them is enough).
	 */
	private const SCREEN_CAPS = [
		'update-core.php' => [ 'update_core', 'update_plugins', 'update_themes' ],
		'plugins.php'     => [ 'update_plugins' ],
		'themes.php'      => [ 'update_themes' ],
		'update.php'      => [ 'update_plugins', 'update_themes' ],
	];

	private static ?UpdatePrompt $instance = null;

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
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'wp_ajax_backupease_start_restore_point', [ $this, 'ajax_start_restore_point' ] );
		add_action( 'wp_ajax_backupease_snooze_update_prompt', [ $this, 'ajax_snooze' ] );
		add_action( 'wp_ajax_backupease_estimate_restore_point', [ $this, 'ajax_estimate' ] );
	}

	/**
	 * Get singleton instance
	 *
	 * @return UpdatePrompt
	 */
	public static function get_instance(): UpdatePrompt {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Whether the prompt is switched on. A site that never saved the setting has it on.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		$value = Plugin::get_settings( 'update_prompt' );

		if ( null === $value ) {
			return true;
		}

		return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * What a restore point contains.
	 *
	 * @return string One of self::SCOPES.
	 */
	public static function get_scope(): string {
		$scope = Plugin::get_settings( 'update_prompt_scope' );

		return in_array( $scope, self::SCOPES, true ) ? $scope : 'code';
	}

	/**
	 * How many restore points to keep.
	 *
	 * @return int
	 */
	public static function get_keep(): int {
		$keep = (int) Plugin::get_settings( 'update_prompt_keep' );

		if ( $keep < 1 || $keep > self::MAX_KEEP ) {
			return self::DEFAULT_KEEP;
		}

		return $keep;
	}

	/**
	 * Whether restore points are also sent to the remote destinations.
	 *
	 * @return bool
	 */
	public static function sends_remote(): bool {
		return filter_var( Plugin::get_settings( 'update_prompt_remote' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Whether the prompt can be offered to the current user at all.
	 *
	 * Off when file changes are disabled (nothing can be updated), on multisite
	 * (updates belong to the network), and for users who cannot manage the plugin.
	 *
	 * @param array<int,string> $caps Update capabilities, any one of which is enough.
	 *
	 * @return bool
	 */
	private function is_available( array $caps ): bool {
		if ( ! self::is_enabled() || is_multisite() ) {
			return false;
		}

		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return false;
		}

		if ( ! Plugin::can_manage_backups() ) {
			return false;
		}

		foreach ( $caps as $cap ) {
			if ( current_user_can( $cap ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Load the script and style on the screens that can update something.
	 *
	 * @param string $hook Current admin page hook.
	 *
	 * @return void
	 */
	public function enqueue_assets( string $hook ): void {
		if ( ! isset( self::SCREEN_CAPS[ $hook ] ) || ! $this->is_available( self::SCREEN_CAPS[ $hook ] ) ) {
			return;
		}

		wp_enqueue_style(
			'backupease-update-prompt',
			BACKUPEASE_PLUGIN_URL . 'assets/css/BackupEaseUpdatePrompt.css',
			[],
			Plugin::asset_version( 'assets/css/BackupEaseUpdatePrompt.css' )
		);

		wp_enqueue_script(
			'backupease-update-prompt',
			BACKUPEASE_PLUGIN_URL . 'assets/js/BackupEaseUpdatePrompt.js',
			[],
			Plugin::asset_version( 'assets/js/BackupEaseUpdatePrompt.js' ),
			true
		);

		wp_localize_script(
			'backupease-update-prompt',
			'BackupEaseUpdatePromptObj',
			[
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'settingsUrl' => admin_url( 'admin.php?page=' . BACKUPEASE_SLUG ),
				'snoozeUntil' => (int) get_user_meta( get_current_user_id(), self::SNOOZE_META, true ),
				'lastBackup'  => $this->get_last_backup_text(),
				'freshLabel'  => $this->get_fresh_point_label(),
				'logoUrl'     => BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png',
				'security'    => [
					'start'         => wp_create_nonce( 'start_restore_point' ),
					'snooze'        => wp_create_nonce( 'snooze_update_prompt' ),
					'estimate'      => wp_create_nonce( 'estimate_restore_point' ),
					'checkProgress' => wp_create_nonce( 'check_progress' ),
					'runFullBackup' => wp_create_nonce( 'run_full_backup' ),
					'processStep'   => wp_create_nonce( 'process_step' ),
					'cancelBackup'  => wp_create_nonce( 'cancel_backup' ),
				],
				'i18n'        => [
					'title'          => __( 'Create a restore point first?', 'backupease' ),
					'intro'          => __( 'A restore point is a quick backup you can go back to if the update breaks your site.', 'backupease' ),
					'updating'       => __( 'About to update:', 'backupease' ),
					'anything'       => __( 'your site', 'backupease' ),
					'wordpress'      => __( 'WordPress', 'backupease' ),
					'uploadedItem'   => __( 'The uploaded plugin or theme', 'backupease' ),
					'noBackups'      => __( 'You have no backups of this site yet.', 'backupease' ),
					'snooze'         => __( 'Don\'t ask again for 30 minutes', 'backupease' ),
					'turnOff'        => __( 'You can turn this off in BackupEase, Settings, Safety.', 'backupease' ),
					'createAndGo'    => __( 'Create restore point, then update', 'backupease' ),
					'skip'           => __( 'Update without one', 'backupease' ),
					'cancel'         => __( 'Cancel', 'backupease' ),
					'tryAgain'       => __( 'Try again', 'backupease' ),
					'working'        => __( 'Creating restore point...', 'backupease' ),
					'done'           => __( 'Restore point created. Updating...', 'backupease' ),
					'failed'         => __( 'The restore point could not be created.', 'backupease' ),
					'busy'           => __( 'A backup or restore is already running. Wait for it to finish, or update without a restore point.', 'backupease' ),
					'lost'           => __( 'The backup stopped reporting progress.', 'backupease' ),
					'dialogLabel'    => __( 'Restore point before updating', 'backupease' ),
				],
			]
		);
	}

	/**
	 * Text of the button that goes ahead with a restore point already made today or
	 * yesterday, for example "Use the one from 1:23 pm". Empty when there is none.
	 *
	 * @return string
	 */
	private function get_fresh_point_label(): string {
		$made = UpdateHold::fresh_restore_point_time();

		if ( $made <= 0 ) {
			return '';
		}

		$format = get_option( 'time_format' );

		if ( wp_date( 'Y-m-d', $made ) !== wp_date( 'Y-m-d' ) ) {
			$format = get_option( 'date_format' ) . ' ' . $format;
		}

		return sprintf(
			/* translators: %s: when the restore point was made, for example "1:23 pm" */
			__( 'Use the one from %s', 'backupease' ),
			wp_date( $format, $made )
		);
	}

	/**
	 * One sentence about the newest finished backup, so the admin can judge whether
	 * a fresh restore point is worth the wait.
	 *
	 * @return string
	 */
	private function get_last_backup_text(): string {
		foreach ( BackupHistory::get_recent_backups( 10 ) as $backup ) {
			if ( 'complete' !== $backup['status'] || empty( $backup['completed_at'] ) ) {
				continue;
			}

			try {
				$completed = ( new \DateTime( $backup['completed_at'], wp_timezone() ) )->getTimestamp();
			} catch ( \Exception $e ) {
				continue;
			}

			return sprintf(
				/* translators: 1: how long ago, for example "3 hours", 2: backup size, for example "118 MB" */
				__( 'Your last backup was %1$s ago (%2$s).', 'backupease' ),
				human_time_diff( $completed ),
				BackupHistory::format_size( (int) ( $backup['db_size'] ?? 0 ) + (int) ( $backup['zip_size'] ?? 0 ) )
			);
		}

		return '';
	}

	/**
	 * Check the nonce and the permissions shared by both AJAX actions.
	 *
	 * @param string $action Nonce action name.
	 *
	 * @return void
	 */
	private function verify_request( string $action ): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), $action ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ], 403 );
		}

		if ( ! Plugin::can_manage_backups() || ! ( current_user_can( 'update_plugins' ) || current_user_can( 'update_themes' ) || current_user_can( 'update_core' ) ) ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ], 403 );
		}
	}

	/**
	 * AJAX handler: start a restore point.
	 *
	 * Runs the same engine as a manual backup, with the `pre_update` trigger. The
	 * browser then drives or follows the run with the existing progress actions.
	 *
	 * @return void
	 */
	public function ajax_start_restore_point(): void {
		$this->verify_request( 'start_restore_point' );

		$result = $this->start_restore_point( $this->build_label(), $this->read_targets() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Start a restore point with the contents, destinations and trigger the settings ask for.
	 *
	 * Shared by the prompt and by the hold on automatic updates, so both make the same thing.
	 *
	 * @param string            $label   Name shown in Recent Backups.
	 * @param array<int,string> $targets What is being updated, as read_targets() returns it. Empty when unknown.
	 *
	 * @return array|\WP_Error The engine's start result, or the reason it could not start.
	 */
	public function start_restore_point( string $label, array $targets = [] ) {
		$contents = $this->plan_contents( $targets );
		$options  = [];

		if ( null !== $contents['exclusions'] ) {
			$options['exclusions'] = $contents['exclusions'];
		}

		$destinations = [ 'local' ];
		if ( self::sends_remote() ) {
			$destinations = array_merge( $destinations, $this->get_remote_providers() );
		}

		$preflight = Plugin::preflight_destinations( $destinations );

		if ( empty( $preflight['usable'] ) ) {
			return new \WP_Error( 'destinations', implode( ' ', $preflight['blocked'] ) );
		}

		$options['skipped_destinations'] = $preflight['blocked'];

		return BackupEngine::get_instance()->start_backup(
			$preflight['usable'],
			true,
			$contents['files'],
			self::TRIGGER,
			$label,
			$options
		);
	}

	/**
	 * AJAX handler: say roughly how much room the restore point will take.
	 *
	 * The size is the files and tables before they are compressed, so it is an upper
	 * bound. It uses the same cached sizes the engine's disk space check uses.
	 *
	 * @return void
	 */
	public function ajax_estimate(): void {
		$this->verify_request( 'estimate_restore_point' );

		$contents = $this->plan_contents( $this->read_targets() );
		$handler  = FileHandler::get_instance();
		$bytes    = 0;
		$db_size  = $handler->get_database_size();
		$db_bytes = is_wp_error( $db_size ) ? 0 : (int) $db_size;
		$bytes   += $db_bytes;

		$saved = array_merge( Exclusions::get_default_exclusions(), (array) Plugin::get_settings( 'exclusions' ) );
		$full  = $handler->get_directory_size( ABSPATH, array_values( array_unique( $saved ) ) );
		$full  = is_wp_error( $full ) ? 0 : (int) $full;
		$ratio = $this->get_compression_ratio( $db_bytes + $full );

		if ( $contents['files'] ) {
			if ( null === $contents['exclusions'] ) {
				$bytes += $full;
			} else {
				$exclusions = array_merge( Exclusions::get_default_exclusions(), $contents['exclusions'] );
				$files_size = $handler->get_directory_size( ABSPATH, array_values( array_unique( $exclusions ) ) );

				if ( ! is_wp_error( $files_size ) ) {
					$bytes += (int) $files_size;
				}
			}
		}

		if ( null === $ratio ) {
			$text = sprintf(
				/* translators: %s: size, for example "118 MB" */
				__( 'It will use up to about %s of space on this server.', 'backupease' ),
				BackupHistory::format_size( $bytes )
			);
		} else {
			$bytes = (int) round( $bytes * $ratio );
			$text  = sprintf(
				/* translators: %s: size, for example "118 MB" */
				__( 'It will use about %s of space on this server.', 'backupease' ),
				BackupHistory::format_size( $bytes )
			);
		}

		wp_send_json_success(
			[
				'bytes' => $bytes,
				'text'  => $text,
			]
		);
	}

	/**
	 * How much smaller the site's last full backup was than the site itself.
	 *
	 * Zip files are well below the size of what they hold, so an estimate in raw bytes
	 * runs high. The newest finished backup that held files, and was not itself a
	 * restore point (those hold only part of the site), gives the ratio.
	 *
	 * @param int $site_bytes Size of the database and files a full backup would hold today.
	 *
	 * @return float|null Between 0.05 and 1, or null when there is no backup to go by.
	 */
	private function get_compression_ratio( int $site_bytes ): ?float {
		if ( $site_bytes <= 0 ) {
			return null;
		}

		foreach ( BackupHistory::get_recent_backups( 10 ) as $backup ) {
			$stored = (int) ( $backup['db_size'] ?? 0 ) + (int) ( $backup['zip_size'] ?? 0 );

			if ( 'complete' !== $backup['status'] || self::TRIGGER === $backup['trigger'] || (int) ( $backup['zip_size'] ?? 0 ) <= 0 || $stored <= 0 ) {
				continue;
			}

			return max( 0.05, min( 1.0, $stored / $site_bytes ) );
		}

		return null;
	}

	/**
	 * What the browser says is being updated: `core`, `plugin:folder/file.php` or `theme:slug`.
	 *
	 * Only a hint for choosing what to save. Each entry is checked against what is
	 * really installed before it is used, so nothing here becomes a path as it stands.
	 *
	 * @return array<int,string>
	 */
	private function read_targets(): array {
		$targets = [];

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		if ( isset( $_POST['targets'] ) && is_array( $_POST['targets'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
			foreach ( map_deep( wp_unslash( $_POST['targets'] ), 'sanitize_text_field' ) as $target ) {
				if ( is_string( $target ) && '' !== $target ) {
					$targets[] = mb_substr( $target, 0, 200 );
				}
			}
		}

		return array_slice( array_values( array_unique( $targets ) ), 0, 50 );
	}

	/**
	 * Work out what a restore point holds: whether it has files, and which paths it leaves out.
	 *
	 * @param array<int,string> $targets What is being updated, from read_targets().
	 *
	 * @return array{files: bool, exclusions: array<int,string>|null} `exclusions` is null when the
	 *                                                                 site's own list should apply.
	 */
	private function plan_contents( array $targets ): array {
		$scope = self::get_scope();
		$saved = Plugin::get_settings( 'exclusions' );
		$saved = is_array( $saved ) ? $saved : [];

		if ( 'items' === $scope ) {
			$left_out = $this->exclusions_for_targets( $targets );

			if ( null !== $left_out ) {
				return [
					'files'      => true,
					'exclusions' => array_values( array_unique( array_merge( $saved, $left_out ) ) ),
				];
			}

			$scope = 'code';
		}

		if ( 'code' === $scope ) {
			$uploads  = wp_upload_dir( null, false );
			$relative = Paths::relative_to_site_root( $uploads['basedir'] );

			return [
				'files'      => true,
				'exclusions' => array_values( array_unique( '' !== $relative ? array_merge( $saved, [ $relative ] ) : $saved ) ),
			];
		}

		return [
			'files'      => 'db' !== $scope,
			'exclusions' => null,
		];
	}

	/**
	 * Paths to leave out so that only what is being updated (and the folders leading to it) is saved.
	 *
	 * The backup only knows what to skip, so this lists every neighbour on the way down to
	 * each thing being updated. Updating WordPress itself replaces wp-admin, wp-includes and
	 * the files in the root, so it keeps all of those and leaves wp-content out.
	 *
	 * @param array<int,string> $targets What is being updated, from read_targets().
	 *
	 * @return array<int,string>|null Paths relative to the site root, or null when any target
	 *                                is unknown or a folder cannot be read.
	 */
	private function exclusions_for_targets( array $targets ): ?array {
		if ( empty( $targets ) ) {
			return null;
		}

		$core = false;
		$keep = [];

		foreach ( $targets as $target ) {
			if ( 'core' === $target ) {
				$core = true;
				continue;
			}

			$path = $this->path_for_target( $target );

			if ( null === $path ) {
				return null;
			}

			$keep[] = $path;
		}

		$chain = [];

		foreach ( $keep as $path ) {
			$dir = '';

			foreach ( explode( '/', $path ) as $part ) {
				$chain[ $dir ][ $part ] = true;
				$dir                    = '' === $dir ? $part : $dir . '/' . $part;
			}
		}

		$exclusions = [];

		if ( $core ) {
			unset( $chain[''] );

			$content = Paths::relative_to_site_root( WP_CONTENT_DIR );

			if ( self::is_inside_root( $content ) && ! isset( $chain[ $content ] ) ) {
				$exclusions[] = $content;
			}
		}

		$root = rtrim( str_replace( '\\', '/', Paths::get_site_root() ), '/' );

		foreach ( $chain as $dir => $kept ) {
			$dir     = (string) $dir;
			$entries = @scandir( '' === $dir ? $root : $root . '/' . $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder that cannot be read returns false, handled below.

			if ( false === $entries ) {
				return null;
			}

			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry || isset( $kept[ $entry ] ) ) {
					continue;
				}

				$exclusions[] = '' === $dir ? $entry : $dir . '/' . $entry;
			}
		}

		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * The folder (or single file) an update to one plugin or theme replaces.
	 *
	 * @param string $target `plugin:folder/file.php` or `theme:slug`.
	 *
	 * @return string|null Path relative to the site root, or null when it is not installed
	 *                     or does not live inside the site root.
	 */
	private function path_for_target( string $target ): ?string {
		if ( 0 === strpos( $target, 'plugin:' ) ) {
			$file = substr( $target, 7 );

			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			if ( ! isset( get_plugins()[ $file ] ) ) {
				return null;
			}

			$folder   = dirname( $file );
			$absolute = WP_PLUGIN_DIR . '/' . ( '.' === $folder ? $file : $folder );
		} elseif ( 0 === strpos( $target, 'theme:' ) ) {
			$slug = substr( $target, 6 );

			if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $slug ) ) {
				return null;
			}

			$theme = wp_get_theme( $slug );

			if ( ! $theme->exists() ) {
				return null;
			}

			$absolute = $theme->get_theme_root() . '/' . $theme->get_stylesheet();
		} else {
			return null;
		}

		$relative = Paths::relative_to_site_root( $absolute );

		if ( ! self::is_inside_root( $relative ) || false !== strpos( $relative, '..' ) ) {
			return null;
		}

		return $relative;
	}

	/**
	 * Whether a result of Paths::relative_to_site_root() really is relative to the site root.
	 *
	 * That method hands the path back whole when it lies outside the root.
	 *
	 * @param string $path Result of relative_to_site_root().
	 *
	 * @return bool
	 */
	private static function is_inside_root( string $path ): bool {
		return '' !== $path && '/' !== $path[0] && ( 1 === strlen( $path ) || ':' !== $path[1] );
	}

	/**
	 * AJAX handler: stop asking this user for half an hour.
	 *
	 * @return void
	 */
	public function ajax_snooze(): void {
		$this->verify_request( 'snooze_update_prompt' );

		$until = time() + self::SNOOZE_SECONDS;

		update_user_meta( get_current_user_id(), self::SNOOZE_META, $until );

		wp_send_json_success( [ 'until' => $until ] );
	}

	/**
	 * Name the restore point after what is being updated.
	 *
	 * The names come from plugin headers and the update API, so they are cleaned
	 * like any other label and escaped wherever the label is printed.
	 *
	 * @return string
	 */
	private function build_label(): string {
		$items = [];

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		if ( isset( $_POST['items'] ) && is_array( $_POST['items'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
			foreach ( map_deep( wp_unslash( $_POST['items'] ), 'sanitize_text_field' ) as $item ) {
				if ( is_string( $item ) && '' !== $item ) {
					$items[] = mb_substr( $item, 0, 60 );
				}
			}
		}

		$items = array_slice( $items, 0, 20 );

		if ( empty( $items ) ) {
			return __( 'Before update', 'backupease' );
		}

		if ( count( $items ) > 3 ) {
			$label = sprintf(
				/* translators: 1: names of the first three things being updated, 2: how many more there are */
				__( 'Before update: %1$s and %2$d more', 'backupease' ),
				implode( ', ', array_slice( $items, 0, 3 ) ),
				count( $items ) - 3
			);
		} else {
			$label = sprintf(
				/* translators: %s: names of the things being updated */
				__( 'Before update: %s', 'backupease' ),
				implode( ', ', $items )
			);
		}

		return sanitize_text_field( mb_substr( $label, 0, 190 ) );
	}

	/**
	 * Remote destinations that are set up and could receive a restore point.
	 *
	 * @return array<int,string>
	 */
	private function get_remote_providers(): array {
		$settings  = Plugin::get_settings();
		$providers = [];

		if ( ! empty( $settings['google_drive_token'] ) && ! empty( $settings['google_drive_refresh'] ) ) {
			$providers[] = 'googledrive';
		}

		$providers = apply_filters( 'backupease_available_remote_providers', $providers );

		if ( ! is_array( $providers ) ) {
			return [];
		}

		return array_values( array_filter( $providers, 'is_string' ) );
	}
}
