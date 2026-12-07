<?php
namespace BackupEase\Features;

use BackupEase\BackupEngine;
use BackupEase\Logger;
use BackupEase\Msg;
use BackupEase\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * UpdateHold Feature Class - Singleton Pattern
 *
 * Optional. While it is on, WordPress's own background updates (the twice daily run
 * that updates core, plugins and themes with nobody watching) wait until a restore
 * point younger than FRESH_FOR exists, and one is started the first time they are
 * held. The next run then goes ahead.
 *
 * It only ever turns an update OFF: a filter that returns `false` here can never
 * switch on an update that was off, which also means a site where another plugin
 * (AdminEase, for one) already stops automatic updates sees no change at all.
 *
 * It always lets go: after GIVE_UP_AFTER, or the moment the restore point fails or
 * is cancelled, updates carry on and the admin gets one email saying why. Holding a
 * security release for ever is a bigger risk than updating without a backup.
 */
final class UpdateHold {
	/**
	 * Option holding the hold's progress: `since`, `started`, and after letting go
	 * `cooldown_until`.
	 */
	public const OPTION = 'backupease_update_hold';

	/**
	 * Age under which a restore point counts as fresh.
	 */
	public const FRESH_FOR = 12 * HOUR_IN_SECONDS;

	/**
	 * Longest the updates are held for.
	 */
	public const GIVE_UP_AFTER = DAY_IN_SECONDS;

	/**
	 * After letting go, how long before the hold may start again.
	 */
	public const COOLDOWN = 12 * HOUR_IN_SECONDS;

	private static ?UpdateHold $instance = null;

	/**
	 * Answer for this request, so the restore point is started once however many
	 * updates the updater asks about.
	 */
	private ?bool $decision = null;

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
		foreach ( [ 'auto_update_core', 'auto_update_plugin', 'auto_update_theme' ] as $hook ) {
			add_filter( $hook, [ $this, 'maybe_hold' ], 10000 );
		}

		add_action( 'backupease_backup_failed', [ $this, 'handle_backup_failed' ], 10, 2 );
		add_action( 'backupease_after_backup_complete', [ $this, 'handle_backup_complete' ], 10, 2 );
	}

	/**
	 * Get singleton instance
	 *
	 * @return UpdateHold
	 */
	public static function get_instance(): UpdateHold {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Whether the hold is switched on. Off until the site turns it on.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return filter_var( Plugin::get_settings( 'update_prompt_hold' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Whether automatic updates are already off for this site, so there is nothing to hold.
	 *
	 * Only the usual ways are recognised: the constant, or another plugin switching off
	 * all three kinds with `__return_false`.
	 *
	 * @return bool
	 */
	public static function auto_updates_are_off(): bool {
		if ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ) {
			return true;
		}

		foreach ( [ 'auto_update_core', 'auto_update_plugin', 'auto_update_theme' ] as $hook ) {
			if ( false === has_filter( $hook, '__return_false' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Filter callback for `auto_update_core`, `auto_update_plugin` and `auto_update_theme`.
	 *
	 * @param bool|null $update Whether this update is going ahead.
	 *
	 * @return bool|null
	 */
	public function maybe_hold( $update ) {
		if ( ! $update || ! doing_action( 'wp_maybe_auto_update' ) || ! self::is_enabled() ) {
			return $update;
		}

		if ( is_multisite() || ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ) {
			return $update;
		}

		if ( null === $this->decision ) {
			$this->decision = $this->decide();
		}

		return $this->decision ? false : $update;
	}

	/**
	 * Decide whether this run of the updater waits.
	 *
	 * @return bool True to hold.
	 */
	private function decide(): bool {
		$now   = time();
		$state = get_option( self::OPTION, [] );
		$state = is_array( $state ) ? $state : [];

		if ( (int) ( $state['cooldown_until'] ?? 0 ) > $now ) {
			return false;
		}

		if ( self::has_fresh_restore_point() ) {
			delete_option( self::OPTION );

			return false;
		}

		if ( isset( $state['cooldown_until'] ) || empty( $state['since'] ) ) {
			$state = [ 'since' => $now ];
		}

		if ( $now - (int) $state['since'] >= self::GIVE_UP_AFTER ) {
			$this->let_go( __( 'It took longer than a day.', 'backupease' ) );

			return false;
		}

		if ( empty( $state['started'] ) ) {
			$result = UpdatePrompt::get_instance()->start_restore_point( __( 'Before automatic update', 'backupease' ) );

			if ( is_wp_error( $result ) ) {
				if ( in_array( $result->get_error_code(), [ 'backup_running', 'restore_running' ], true ) ) {
					update_option( self::OPTION, $state, false );

					return true;
				}

				$this->let_go( $result->get_error_message() );

				return false;
			}

			$state['started'] = $now;
			update_option( self::OPTION, $state, false );

			Logger::info( 'Automatic updates held: a restore point was started first.' );

			return true;
		}

		update_option( self::OPTION, $state, false );

		if ( $this->backup_is_running() ) {
			return true;
		}

		$this->let_go( __( 'The restore point was cancelled or did not finish.', 'backupease' ) );

		return false;
	}

	/**
	 * Whether a backup is running right now.
	 *
	 * @return bool
	 */
	private function backup_is_running(): bool {
		$status = BackupEngine::get_instance()->get_backup_status();

		return is_array( $status )
			&& in_array( $status['status'] ?? '', BackupEngine::get_running_statuses(), true )
			&& empty( $status['cancelled'] );
	}

	/**
	 * Whether a completed restore point younger than FRESH_FOR exists.
	 *
	 * @return bool
	 */
	public static function has_fresh_restore_point(): bool {
		return self::fresh_restore_point_time() > 0;
	}

	/**
	 * When the newest completed restore point younger than FRESH_FOR was made.
	 *
	 * @return int Unix time, or 0 when there is none.
	 */
	public static function fresh_restore_point_time(): int {
		$ids = get_posts(
			[
				'post_type'              => \BackupEase\BackupHistory::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					[
						'key'   => '_backupease_trigger',
						'value' => UpdatePrompt::TRIGGER,
					],
					[
						'key'   => '_backupease_status',
						'value' => 'complete',
					],
				],
			]
		);

		if ( empty( $ids ) ) {
			return 0;
		}

		$made = (int) get_post_time( 'U', true, $ids[0] );

		return $made > 0 && ( time() - $made ) < self::FRESH_FOR ? $made : 0;
	}

	/**
	 * Stop holding, remember not to start again for a while, and tell the admin.
	 *
	 * @param string $reason Plain sentence, already translated.
	 *
	 * @return void
	 */
	private function let_go( string $reason ): void {
		update_option(
			self::OPTION,
			[
				'cooldown_until' => time() + self::COOLDOWN,
				'let_go_at'      => time(),
			],
			false
		);

		Logger::warning( 'Automatic updates are no longer held: ' . $reason );

		$settings = Plugin::get_settings();
		$to       = ! empty( $settings['schedule_email'] ) ? $settings['schedule_email'] : get_option( 'admin_email' );

		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] Automatic updates went ahead without a restore point', 'backupease' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);

		$message = sprintf(
			/* translators: 1: why the restore point was not made, 2: settings page address */
			__( "BackupEase held your automatic updates until it had made a restore point, but could not make one in time, so the updates are going ahead without it.\n\nWhy: %1\$s\n\nYou can turn the hold off in BackupEase, Settings, Safety:\n%2\$s", 'backupease' ),
			wp_strip_all_tags( $reason ),
			admin_url( 'admin.php?page=backupease' )
		);

		wp_mail( $to, $subject, $message );
	}

	/**
	 * A restore point started by the hold has failed: let the updates go.
	 *
	 * @param string $error Error text from the engine.
	 * @param array  $state Backup state at the time.
	 *
	 * @return void
	 */
	public function handle_backup_failed( $error, $state ): void {
		if ( ! is_array( $state ) || UpdatePrompt::TRIGGER !== ( $state['trigger'] ?? '' ) ) {
			return;
		}

		$held = get_option( self::OPTION, [] );

		if ( ! is_array( $held ) || empty( $held['started'] ) || isset( $held['cooldown_until'] ) ) {
			return;
		}

		$state['error'] = (string) $error;
		$text           = Msg::localize( $state, [ 'error' ] );

		$this->let_go( (string) ( $text['error'] ?? $error ) );
	}

	/**
	 * A restore point has finished: the next updater run goes ahead on its own, so
	 * the hold's bookkeeping is cleared.
	 *
	 * @param int   $backup_id Backup history record.
	 * @param array $state     Backup state at the time.
	 *
	 * @return void
	 */
	public function handle_backup_complete( $backup_id, $state ): void {
		if ( is_array( $state ) && UpdatePrompt::TRIGGER === ( $state['trigger'] ?? '' ) ) {
			delete_option( self::OPTION );
		}
	}
}
