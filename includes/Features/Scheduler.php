<?php
namespace BackupEase\Features;

use BackupEase\BackupEngine;
use BackupEase\Msg;
use BackupEase\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler Feature Class - Singleton Pattern
 * Handles automated backup scheduling via WordPress cron.
 *
 * Multi-schedule model: schedules are stored as an array under the
 * `backupease_schedules` option, keyed by id. Each schedule gets its
 * own cron event hook `backupease_scheduled_backup_{id}`.
 *
 * Cap is 1 schedule on Free; lifted when the Pro plugin defines
 * BACKUPEASE_PRO_VERSION (or via the `backupease_max_schedules` filter).
 */
final class Scheduler {
	private static ?Scheduler $instance = null;

	/**
	 * Option name for the schedules collection.
	 */
	private const OPTION_KEY = 'backupease_schedules';

	/**
	 * Cron hook prefix; the schedule id is appended.
	 */
	private const HOOK_PREFIX = 'backupease_scheduled_backup_';

	/**
	 * Cron hook for the daily storage connection health check.
	 */
	public const CONNECTION_CHECK_HOOK = 'backupease_check_connections';

	/**
	 * Cron hook for one more try of a run that landed while another backup or a restore was
	 * running. Args: schedule id, try number. A separate hook, so the schedule's own event
	 * (same hook, no args) is never moved, found or cleared by mistake.
	 */
	public const RETRY_HOOK = 'backupease_scheduled_retry';

	/**
	 * Wait before trying a blocked run again.
	 */
	private const RETRY_DELAY = 15 * MINUTE_IN_SECONDS;

	/**
	 * Tries after the first, before the run is reported as failed.
	 */
	private const RETRY_MAX = 3;

	/**
	 * Local retention policies a schedule can use. 'global' follows Settings > Retention.
	 */
	public const LOCAL_RETENTION_POLICIES = [ 'global', 'count', 'days', 'both' ];

	/**
	 * Option holding the destination slugs already reported as broken, so the daily
	 * check emails once per breakage instead of once per day.
	 */
	private const CONNECTION_ALERTS_OPTION = 'backupease_connection_alerts';

	/**
	 * Single cron event (arg: schedule id) that tries a failed scheduled run once more.
	 */
	public const FAILED_RETRY_HOOK = 'backupease_retry_failed_backup';

	/**
	 * Wait before the one retry of a failed scheduled run.
	 */
	private const FAILED_RETRY_DELAY = 30 * MINUTE_IN_SECONDS;

	/**
	 * Option holding the id of the schedule whose retry run is going and when it started
	 * (`[ 'id' => string, 'at' => int ]`), so that run is never retried.
	 */
	private const RETRY_RUN_OPTION = 'backupease_schedule_retry';

	/**
	 * Allowed storage destination slugs in the Free plugin.
	 *
	 * @var string[]
	 */
	private const ALLOWED_STORAGE = [ 'local', 'googledrive' ];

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
		$this->register_hooks();
	}

	/**
	 * Get singleton instance
	 *
	 * @return Scheduler
	 */
	public static function get_instance(): Scheduler {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register WordPress hooks
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		add_filter( 'cron_schedules', [ $this, 'register_schedules' ] );

		add_action( 'wp_ajax_backupease_send_test_email', [ $this, 'ajax_send_test_email' ] );

		add_action( 'admin_init', [ $this, 'remember_overdue_schedules' ] );
		add_filter( 'pre_unschedule_event', [ $this, 'note_late_event' ], 10, 3 );

		$this->register_cron_callbacks();

		add_action( self::RETRY_HOOK, [ $this, 'run_schedule' ], 10, 2 );

		add_action( 'admin_init', [ $this, 'queue_missing_events' ] );

		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'init', [ $this, 'queue_missing_events' ] );
		}

		add_action( 'update_option_timezone_string', [ $this, 'reschedule_enabled' ] );
		add_action( 'update_option_gmt_offset', [ $this, 'reschedule_enabled' ] );

		add_action( 'backupease_scheduled_backup', [ $this, 'handle_legacy_scheduled_backup' ] );

		add_action( 'backupease_after_backup_complete', [ $this, 'save_failure_reasons' ], 5, 2 );
		add_action( 'backupease_backup_failed', [ $this, 'save_failure_reasons_on_fail' ], 5, 2 );

		add_action( 'backupease_after_backup_complete', [ $this, 'handle_backup_complete_notification' ], 20, 2 );

		add_action( 'backupease_backup_failed', [ $this, 'handle_backup_failed_notification' ], 20, 2 );

		add_action( self::FAILED_RETRY_HOOK, [ $this, 'run_retry' ] );

		add_action( 'backupease_cleanup_downloads', [ \BackupEase\FileHandler::get_instance(), 'cleanup_download_links' ] );

		if ( ! wp_next_scheduled( 'backupease_cleanup_downloads' ) ) {
			wp_schedule_event( time(), 'twicedaily', 'backupease_cleanup_downloads' );
		}

		add_action( \BackupEase\FileHandler::EXPIRE_LINK_HOOK, [ \BackupEase\FileHandler::get_instance(), 'expire_download_link' ] );

		add_action( self::CONNECTION_CHECK_HOOK, [ $this, 'check_storage_connections' ] );

		if ( ! wp_next_scheduled( self::CONNECTION_CHECK_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CONNECTION_CHECK_HOOK );
		}
	}

	/**
	 * Verify the storage connections every enabled schedule depends on.
	 *
	 * Cron callback for {@see self::CONNECTION_CHECK_HOOK}. Alerts on the transition from
	 * working to broken only, so a connection that stays broken produces one email rather
	 * than one a day. Google Drive failures also raise the admin banner, because
	 * Plugin::preflight_destinations() records the error as it finds it.
	 *
	 * @return void
	 */
	public function check_storage_connections(): void {
		$destinations = [];

		foreach ( $this->get_all_schedules() as $schedule ) {
			if ( empty( $schedule['enabled'] ) ) {
				continue;
			}

			foreach ( (array) ( $schedule['storage_destinations'] ?? [] ) as $slug ) {
				$slug = (string) $slug;

				if ( 'local' !== $slug ) {
					$destinations[ $slug ] = $slug;
				}
			}
		}

		if ( empty( $destinations ) ) {
			delete_option( self::CONNECTION_ALERTS_OPTION );

			return;
		}

		$preflight = \BackupEase\Plugin::preflight_destinations( array_values( $destinations ) );
		$blocked   = $preflight['blocked'];
		$alerted   = (array) get_option( self::CONNECTION_ALERTS_OPTION, [] );

		if ( empty( $blocked ) ) {
			delete_option( self::CONNECTION_ALERTS_OPTION );

			return;
		}

		foreach ( $blocked as $slug => $reason ) {
			\BackupEase\Logger::warning(
				sprintf( 'Storage connection check failed for %s: %s', $slug, $reason )
			);
		}

		$newly_broken = array_diff( array_keys( $blocked ), $alerted );

		if ( ! empty( $newly_broken ) ) {
			$this->send_connection_alert( implode( ' ', array_intersect_key( $blocked, array_flip( $newly_broken ) ) ) );
		}

		update_option( self::CONNECTION_ALERTS_OPTION, array_keys( $blocked ), false );
	}

	/**
	 * Email the admin that a storage connection has stopped working.
	 *
	 * Deliberately not routed through send_failure_notification(): no backup failed here,
	 * and labelling the alert as a failed backup would send the admin looking for a run
	 * that never happened.
	 *
	 * @param string $message Combined reason for the broken connections.
	 *
	 * @return void
	 */
	private function send_connection_alert( string $message ): void {
		$settings = Plugin::get_settings();

		if ( empty( $settings['schedule_notifications'] ) ) {
			return;
		}

		$admin_email = ! empty( $settings['schedule_email'] ) ? $settings['schedule_email'] : get_option( 'admin_email' );
		$site_name   = get_option( 'blogname' );

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );
		$domain = is_string( $domain ) ? $domain : '';

		$subject = sprintf(
			/* translators: %s: Site name */
			esc_html__( '[%s] Backup storage disconnected', 'backupease' ),
			wp_specialchars_decode( $site_name, ENT_QUOTES )
		);

		$when = esc_html( wp_date( get_option( 'date_format' ) ) ) . ' &#183; ' . esc_html( wp_date( get_option( 'time_format' ) ) );

		$html_body = $this->build_failure_email_html(
			$site_name,
			$domain,
			$message,
			$when,
			esc_html__( 'Storage connection check', 'backupease' ),
			$this->resolve_notification_theme( $admin_email )
		);

		$this->send_html_mail( $admin_email, $subject, $html_body );
	}

	/**
	 * Wire up the per-schedule cron action handlers.
	 *
	 * @return void
	 */
	private function register_cron_callbacks(): void {
		foreach ( array_keys( $this->get_all_schedules() ) as $id ) {
			$schedule_id = (string) $id;
			add_action(
				self::HOOK_PREFIX . $schedule_id,
				function () use ( $schedule_id ): void {
					$this->run_schedule( $schedule_id );
				}
			);
		}
	}

	/**
	 * Register custom cron schedules
	 *
	 * @param array $schedules Existing schedules
	 *
	 * @return array Modified schedules
	 */
	public function register_schedules( array $schedules ): array {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = [
				'interval' => WEEK_IN_SECONDS,
				'display'  => esc_html__( 'Once Weekly', 'backupease' ),
			];
		}

		if ( ! isset( $schedules['fortnightly'] ) ) {
			$schedules['fortnightly'] = [
				'interval' => 2 * WEEK_IN_SECONDS,
				'display'  => esc_html__( 'Every two weeks', 'backupease' ),
			];
		}

		if ( ! isset( $schedules['monthly'] ) ) {
			$schedules['monthly'] = [
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => esc_html__( 'Once Monthly', 'backupease' ),
			];
		}

		return $schedules;
	}

	// ─────────────────────────────────────────────────────
	// Multi-schedule public API
	// ─────────────────────────────────────────────────────

	/**
	 * Maximum number of schedules permitted.
	 *
	 * Free plugin defaults to 1; lifted when Pro is active or when the
	 * `backupease_max_schedules` filter returns a higher number.
	 *
	 * @return int
	 */
	public function get_max_schedules(): int {
		if ( Plugin::is_pro_active() ) {
			return PHP_INT_MAX;
		}

		$max = (int) apply_filters( 'backupease_max_schedules', 1 );

		return $max < 1 ? 1 : $max;
	}

	/**
	 * Get all saved schedules.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_all_schedules(): array {
		$schedules = get_option( self::OPTION_KEY, [] );

		return is_array( $schedules ) ? $schedules : [];
	}

	/**
	 * Get a single schedule by id.
	 *
	 * @param string $id Schedule id.
	 *
	 * @return array<string,mixed>|null
	 */
	public function get_schedule( string $id ): ?array {
		$schedules = $this->get_all_schedules();

		return $schedules[ $id ] ?? null;
	}

	/**
	 * A schedule's local retention rule, validated.
	 *
	 * Read by normalise_entry() on save, by BackupHistory when it cleans up the
	 * schedule's local backups, and by the schedule card. A missing or unknown
	 * policy reads as 'global', so schedules saved before this setting existed
	 * keep following Settings > Retention > Local.
	 *
	 * @param array<string,mixed> $schedule Schedule entry or raw input.
	 *
	 * @return array{policy: string, count: int, days: int}
	 */
	public static function get_local_retention( array $schedule ): array {
		$policy = isset( $schedule['local_retention_policy'] ) ? (string) $schedule['local_retention_policy'] : 'global';
		if ( ! in_array( $policy, self::LOCAL_RETENTION_POLICIES, true ) ) {
			$policy = 'global';
		}

		$count = isset( $schedule['local_retention_count'] ) ? (int) $schedule['local_retention_count'] : 5;
		$days  = isset( $schedule['local_retention_days'] ) ? (int) $schedule['local_retention_days'] : 30;

		return [
			'policy' => $policy,
			'count'  => max( 1, min( 100, $count ) ),
			'days'   => max( 1, min( 365, $days ) ),
		];
	}

	/**
	 * Create a new schedule.
	 *
	 * @param array<string,mixed> $data Raw schedule data (already capability-checked).
	 *
	 * @return string|WP_Error Newly created schedule id on success.
	 */
	public function create_schedule( array $data ) {
		$schedules = $this->get_all_schedules();

		if ( count( $schedules ) >= $this->get_max_schedules() ) {
			return new WP_Error(
				'schedule_limit_reached',
				esc_html__( 'You have reached the maximum number of schedules. Upgrade to BackupEase Pro for unlimited schedules.', 'backupease' )
			);
		}

		$entry = $this->normalise_entry( $data );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		$id                = $this->generate_id( $schedules );
		$entry['id']         = $id;
		$entry['created_at'] = time();

		$schedules[ $id ] = $entry;
		update_option( self::OPTION_KEY, $schedules );

		add_action(
			self::HOOK_PREFIX . $id,
			function () use ( $id ): void {
				$this->run_schedule( $id );
			}
		);

		if ( $entry['enabled'] ) {
			$this->schedule_cron_event( $id, $entry );
		}

		\BackupEase\Logger::info( sprintf( 'Schedule "%s" created (id %s)', $entry['name'], $id ) );

		return $id;
	}

	/**
	 * Update an existing schedule.
	 *
	 * @param string              $id   Schedule id.
	 * @param array<string,mixed> $data Updated fields.
	 *
	 * @return true|WP_Error
	 */
	public function update_schedule( string $id, array $data ) {
		$schedules = $this->get_all_schedules();
		if ( ! isset( $schedules[ $id ] ) ) {
			return new WP_Error( 'schedule_not_found', esc_html__( 'Schedule not found.', 'backupease' ) );
		}

		$existing = $schedules[ $id ];
		$merged   = array_merge( $existing, $data );

		$entry = $this->normalise_entry( $merged );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		$entry['id']         = $id;
		$entry['created_at'] = (int) ( $existing['created_at'] ?? time() );
		$entry['rescheduled_at'] = time();

		$schedules[ $id ] = $entry;
		update_option( self::OPTION_KEY, $schedules );

		wp_clear_scheduled_hook( self::HOOK_PREFIX . $id );
		$this->clear_retries( $id );
		if ( $entry['enabled'] ) {
			$this->schedule_cron_event( $id, $entry );
		}

		\BackupEase\Logger::info( sprintf( 'Schedule "%s" updated (id %s)', $entry['name'], $id ) );

		return true;
	}

	/**
	 * Delete a schedule and unschedule its cron event.
	 *
	 * @param string $id Schedule id.
	 *
	 * @return void
	 */
	public function delete_schedule( string $id ): void {
		$schedules = $this->get_all_schedules();

		if ( ! isset( $schedules[ $id ] ) ) {
			return;
		}

		wp_clear_scheduled_hook( self::HOOK_PREFIX . $id );
		$this->clear_retries( $id );
		wp_clear_scheduled_hook( self::FAILED_RETRY_HOOK, [ $id ] );

		unset( $schedules[ $id ] );
		update_option( self::OPTION_KEY, $schedules );

		\BackupEase\Logger::info( sprintf( 'Schedule deleted (id %s)', $id ) );
	}

	/**
	 * Toggle a schedule enabled/disabled.
	 *
	 * @param string $id      Schedule id.
	 * @param bool   $enabled Desired state.
	 *
	 * @return true|WP_Error
	 */
	public function toggle_schedule( string $id, bool $enabled ) {
		$schedules = $this->get_all_schedules();
		if ( ! isset( $schedules[ $id ] ) ) {
			return new WP_Error( 'schedule_not_found', esc_html__( 'Schedule not found.', 'backupease' ) );
		}

		$schedules[ $id ]['enabled'] = $enabled;
		if ( $enabled ) {
			$schedules[ $id ]['rescheduled_at'] = time();
		}
		update_option( self::OPTION_KEY, $schedules );

		wp_clear_scheduled_hook( self::HOOK_PREFIX . $id );
		$this->clear_retries( $id );
		if ( $enabled ) {
			$this->schedule_cron_event( $id, $schedules[ $id ] );
		}

		return true;
	}

	/**
	 * Get next-run timestamp for a specific schedule.
	 *
	 * @param string $id Schedule id.
	 *
	 * @return int|false UTC timestamp or false if not scheduled.
	 */
	public function get_next_run( string $id ) {
		return wp_next_scheduled( self::HOOK_PREFIX . $id );
	}

	/**
	 * Setting key for the missed-backup notice.
	 */
	public const MISSED_NOTICE_SETTING = 'missed_backup_notice';

	/**
	 * Whether the missed-backup notice is switched on. On unless it was turned off.
	 *
	 * @return bool
	 */
	public static function is_missed_notice_enabled(): bool {
		$settings = get_option( 'backupease_settings', [] );

		if ( ! is_array( $settings ) || ! isset( $settings[ self::MISSED_NOTICE_SETTING ] ) ) {
			return true;
		}

		return filter_var( $settings[ self::MISSED_NOTICE_SETTING ], FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Option holding when a late cron event was first seen, per schedule id.
	 */
	public const MISSED_SEEN_OPTION = 'backupease_missed_seen';

	/**
	 * How long a remembered late run keeps the notice up, in seconds.
	 */
	public const MISSED_SEEN_TTL = 3 * DAY_IN_SECONDS;

	/**
	 * How far behind its time a cron event must be to count as late, in seconds.
	 */
	public const MISSED_LATE_AFTER = 15 * MINUTE_IN_SECONDS;

	/**
	 * Interval of a frequency in seconds, with a fallback for the built-in ones.
	 *
	 * @param string $frequency Frequency key.
	 * @param array  $cron      Result of wp_get_schedules().
	 *
	 * @return int
	 */
	private function get_interval( string $frequency, array $cron ): int {
		$interval = (int) ( $cron[ $frequency ]['interval'] ?? 0 );
		if ( $interval > 0 ) {
			return $interval;
		}

		return [
			'twicedaily'  => 12 * HOUR_IN_SECONDS,
			'daily'       => DAY_IN_SECONDS,
			'weekly'      => WEEK_IN_SECONDS,
			'fortnightly' => 2 * WEEK_IN_SECONDS,
			'monthly'     => 30 * DAY_IN_SECONDS,
		][ $frequency ] ?? 0;
	}

	/**
	 * Whether a cron event is late enough to count as missed: more than 15 minutes behind.
	 *
	 * @param int|false $next     Scheduled time of the event, or false when it has none.
	 * @param int       $now      Current time.
	 *
	 * @return bool
	 */
	private function is_cron_overdue( $next, int $now ): bool {
		return false !== $next && ( $now - (int) $next ) > self::MISSED_LATE_AFTER;
	}

	/**
	 * Note a schedule's cron event that WP-Cron is about to run late (pre_unschedule_event).
	 *
	 * WP-Cron removes the event just before it runs it, so this is the one place that still knows
	 * the time the event was due, whoever's request runs it (a visitor, a bot, a server cron).
	 *
	 * @param mixed  $pre       Short-circuit value, passed through untouched.
	 * @param int    $timestamp Time the event was due.
	 * @param string $hook      Event hook.
	 *
	 * @return mixed
	 */
	public function note_late_event( $pre, $timestamp, $hook ) {
		if ( null !== $pre || ! wp_doing_cron() || ! is_string( $hook ) || 0 !== strpos( $hook, self::HOOK_PREFIX ) || ! self::is_missed_notice_enabled() ) {
			return $pre;
		}

		$started = isset( $_SERVER['REQUEST_TIME'] ) ? (int) $_SERVER['REQUEST_TIME'] : time(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		if ( ! $this->is_cron_overdue( (int) $timestamp, $started ) ) {
			return $pre;
		}

		$id = substr( $hook, strlen( self::HOOK_PREFIX ) );
		if ( ! isset( $this->get_all_schedules()[ $id ] ) || empty( $this->get_all_schedules()[ $id ]['enabled'] ) ) {
			return $pre;
		}

		$seen        = get_option( self::MISSED_SEEN_OPTION, [] );
		$seen        = is_array( $seen ) ? $seen : [];
		$seen[ $id ] = time();
		update_option( self::MISSED_SEEN_OPTION, $seen, true );

		return $pre;
	}

	/**
	 * Remember schedules whose cron event is late (admin_init).
	 *
	 * WP-Cron runs a late event on the very next page visit, so by the time anyone looks it can
	 * look healthy again. This notes the lateness first, cheaply (the cron queue only), so the
	 * notice stays for three days even after WP-Cron has caught up. Entries for schedules that are gone or
	 * paused are dropped.
	 *
	 * @return void
	 */
	public function remember_overdue_schedules(): void {
		if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) || ! self::is_missed_notice_enabled() ) {
			return;
		}

		$stored = get_option( self::MISSED_SEEN_OPTION, [] );
		$seen   = is_array( $stored ) ? $stored : [];
		$new    = [];
		$now    = time();
		$cron   = wp_get_schedules();

		foreach ( $this->get_all_schedules() as $id => $schedule ) {
			$id = (string) $id;
			if ( empty( $schedule['enabled'] ) ) {
				continue;
			}

			$interval = $this->get_interval( (string) ( $schedule['frequency'] ?? 'daily' ), $cron );
			$next = $this->get_next_run( $id );
			if ( $interval > 0 && $this->is_cron_overdue( $next, $now ) ) {
				$new[ $id ] = isset( $seen[ $id ] ) && (int) $seen[ $id ] >= (int) $next ? (int) $seen[ $id ] : $now;
			} elseif ( isset( $seen[ $id ] ) && ( $now - (int) $seen[ $id ] ) < self::MISSED_SEEN_TTL ) {
				$new[ $id ] = (int) $seen[ $id ];
			}
		}

		if ( $new !== $seen ) {
			update_option( self::MISSED_SEEN_OPTION, $new, true );
		}
	}

	/**
	 * Enabled schedules whose backups have stopped arriving.
	 *
	 * A schedule counts as missed when its cron event is more than 15 minutes late (WP-Cron is
	 * off or blocked, or nobody visited the site), or when its newest successful
	 * backup, or failing that its creation, is more than twice its interval ago. Nothing else changes:
	 * it looks at the schedules, the cron queue and the Backup Log, and only writes the remembered late runs. A late
	 * run seen earlier (see remember_overdue_schedules) keeps counting for three days even after
	 * WP-Cron has caught up, unless the schedule was edited or re-enabled since.
	 *
	 * @return array<int,array{id:string,name:string,last:int,late:bool}> Missed schedules; last is the
	 *                                                          time of the last successful
	 *                                                          backup, or 0 when there is none.
	 */
	public function get_missed_schedules(): array {
		$missed = [];
		$now    = time();
		$cron   = wp_get_schedules();

		$seen_all = get_option( self::MISSED_SEEN_OPTION, [] );
		$seen_all = is_array( $seen_all ) ? $seen_all : [];

		foreach ( $this->get_all_schedules() as $id => $schedule ) {
			$id = (string) $id;

			if ( empty( $schedule['enabled'] ) ) {
				continue;
			}

			$frequency = (string) ( $schedule['frequency'] ?? 'daily' );
			$interval  = $this->get_interval( $frequency, $cron );
			if ( $interval <= 0 ) {
				continue;
			}

			$last = $this->get_last_successful_run( $id );
			$ref  = max( $last, (int) ( $schedule['created_at'] ?? 0 ), (int) ( $schedule['rescheduled_at'] ?? 0 ) );

			$next    = $this->get_next_run( $id );
			$overdue = $this->is_cron_overdue( $next, $now );
			$stale   = $ref > 0 && ( $now - $ref ) > 2 * $interval;
			$seen    = (int) ( $seen_all[ $id ] ?? 0 );
			$late    = $seen > 0 && $seen >= (int) ( $schedule['created_at'] ?? 0 ) && $seen > (int) ( $schedule['rescheduled_at'] ?? 0 ) && ( $now - $seen ) < self::MISSED_SEEN_TTL;
			$overdue = $overdue || $late;

			if ( $overdue || $stale ) {
				$missed[] = [
					'id'   => $id,
					'name' => (string) ( $schedule['name'] ?? $id ),
					'last' => $last,
					'late' => $late && ! $stale && ! $this->is_cron_overdue( $next, $now ),
				];
			}
		}

		return $missed;
	}

	/**
	 * Time of the newest successful backup a schedule made.
	 *
	 * @param string $id Schedule id.
	 *
	 * @return int Unix time, or 0 when it has none.
	 */
	private function get_last_successful_run( string $id ): int {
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
						'key'   => '_backupease_schedule_id',
						'value' => $id,
					],
					[
						'key'   => '_backupease_status',
						'value' => 'complete',
					],
				],
			]
		);

		return empty( $ids ) ? 0 : (int) get_post_time( 'U', true, (int) $ids[0] );
	}

	/**
	 * The newest finished run of a schedule, for its card on the Scheduled Backups tab.
	 *
	 * Read from the Backup Log history. A history entry is only written once a run has ended,
	 * as `complete` or `failed` (a run blocked before it started is recorded as `failed` by
	 * record_blocked_run()), so a run still going is not shown here until it ends.
	 *
	 * Failed records are pruned by BackupHistory::cleanup_failed_records() (the 20 newest are
	 * kept, for up to 90 days), so once a failure is pruned this falls back to an older run.
	 *
	 * @param string $id Schedule id.
	 *
	 * @return array{time:int,status:string,error:string,failed_destinations:string[]}|null Null when the schedule has no finished run.
	 */
	public function get_last_run( string $id ): ?array {
		$ids = get_posts(
			[
				'post_type'              => \BackupEase\BackupHistory::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'orderby'                => [
					'date' => 'DESC',
					'ID'   => 'DESC',
				],
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					[
						'key'   => '_backupease_schedule_id',
						'value' => $id,
					],
					[
						'key'     => '_backupease_status',
						'value'   => [ 'complete', 'failed' ],
						'compare' => 'IN',
					],
				],
			]
		);

		if ( empty( $ids ) ) {
			return null;
		}

		$post_id = (int) $ids[0];
		$failed  = get_post_meta( $post_id, '_backupease_failed_destinations', true );

		return [
			'time'                => (int) get_post_time( 'U', true, $post_id ),
			'status'              => (string) get_post_meta( $post_id, '_backupease_status', true ),
			'error'               => (string) get_post_meta( $post_id, '_backupease_error', true ),
			'failed_destinations' => is_array( $failed ) ? array_values( array_map( 'strval', $failed ) ) : [],
		];
	}

	/**
	 * Run a single schedule by id (cron callback target).
	 *
	 * @param string $id      Schedule id.
	 * @param int    $attempt Try number when fired by {@see self::RETRY_HOOK}, 0 for the schedule's own event.
	 *
	 * @return bool|\WP_Error True when the run was handed to the engine, WP_Error otherwise.
	 */
	public function run_schedule( string $id, int $attempt = 0 ) {
		$schedule = $this->get_schedule( $id );

		if ( null === $schedule ) {
			\BackupEase\Logger::warning( sprintf( 'Schedule cron fired for missing id %s', $id ) );

			return new \WP_Error(
				'schedule_missing',
				__( 'This schedule no longer exists. Refresh the page and try again.', 'backupease' )
			);
		}

		if ( empty( $schedule['enabled'] ) ) {
			\BackupEase\Logger::info( sprintf( 'Schedule "%s" cron fired while disabled - skipping', $schedule['name'] ?? $id ) );

			return new \WP_Error(
				'schedule_disabled',
				__( 'This schedule is paused. Enable it before running a backup.', 'backupease' )
			);
		}

		if ( 0 === $attempt ) {
			if ( null !== $this->get_day_of_month( $schedule ) && false === wp_next_scheduled( self::HOOK_PREFIX . $id ) ) {
				$this->schedule_cron_event( $id, $schedule );
			}

			$this->align_next_run( $id, $schedule );
		}

		\BackupEase\Logger::info( sprintf( 'Scheduled backup triggered: %s (id %s)', $schedule['name'] ?? $id, $id ) );

		$storage_destinations = ! empty( $schedule['storage_destinations'] ) ? (array) $schedule['storage_destinations'] : [ 'local' ];
		$include_db           = ! empty( $schedule['include_db'] );
		$include_files        = ! empty( $schedule['include_files'] );

		if ( ! $include_db && ! $include_files ) {
			\BackupEase\Logger::warning( sprintf( 'Schedule "%s" has no content selected - skipping run', $schedule['name'] ?? $id ) );

			return new \WP_Error(
				'schedule_empty',
				__( 'This schedule backs up neither the database nor the files. Edit it and select at least one.', 'backupease' )
			);
		}

		$preflight            = \BackupEase\Plugin::preflight_destinations( $storage_destinations );
		$usable_destinations  = $preflight['usable'];
		$blocked_destinations = $preflight['blocked'];

		if ( empty( $usable_destinations ) ) {
			$blocked_message = Msg::join( $blocked_destinations );

			\BackupEase\Logger::error(
				sprintf(
					'SCHEDULED [%s] backup FAILED during destination pre-flight: %s | Schedule: %s | Destinations: %s | Nothing was dumped, archived or uploaded.',
					$id,
					$blocked_message,
					$schedule['name'] ?? $id,
					implode( ', ', $storage_destinations )
				)
			);

			$this->record_blocked_run( $schedule, $id, $storage_destinations, $include_db, $include_files, $blocked_message );

			$this->send_failure_notification( $blocked_message, 'scheduled', $id );

			return new \WP_Error( 'destinations_unavailable', $blocked_message );
		}

		if ( ! empty( $blocked_destinations ) ) {
			\BackupEase\Logger::warning(
				sprintf(
					'SCHEDULED [%s] backup continuing without %s: %s | Still using: %s',
					$id,
					implode( ', ', array_keys( $blocked_destinations ) ),
					implode( ' ', $blocked_destinations ),
					implode( ', ', $usable_destinations )
				)
			);
		}

		$engine = BackupEngine::get_instance();

		$options = [
			'exclusions'           => Exclusions::with_detected_backup_dirs( isset( $schedule['excluded_files'] ) ? (array) $schedule['excluded_files'] : [] ),
			'excluded_tables'      => isset( $schedule['excluded_tables'] ) ? (array) $schedule['excluded_tables'] : [],
			'schedule_id'          => $id,
			'skipped_destinations' => $blocked_destinations,
		];

		$result = $engine->start_backup( $usable_destinations, $include_db, $include_files, 'scheduled', '', $options );

		$busy = is_wp_error( $result ) && in_array( $result->get_error_code(), [ 'backup_running', 'restore_running' ], true );
		$running = $busy && \BackupEase\BackupEngine::is_backup_running() ? $engine->get_state() : null;
		$own     = $busy && 'backup_running' === $result->get_error_code() && ( ( null === $running && 0 === $attempt ) || ( null !== $running && (string) ( $running['schedule_id'] ?? '' ) === $id ) );

		if ( $busy && 'backup_running' === $result->get_error_code() && ( $own || wp_doing_ajax() ) ) {
			\BackupEase\Logger::info( 'Scheduled backup skipped: a backup is already in progress' );

			return $result;
		}

		if ( $busy && ! wp_doing_ajax() ) {
			if ( $id !== $this->get_retry_run_id() && $this->retry_later( $id, $attempt, $result ) ) {
				return $result;
			}

			$this->record_blocked_run( $schedule, $id, [], $include_db, $include_files, $result->get_error_message() );

			$this->clear_retries( $id );
		}

		if ( is_wp_error( $result ) ) {
			\BackupEase\Logger::error( 'Scheduled backup failed to start: ' . $result->get_error_message() );

			$this->send_failure_notification( $result->get_error_message(), 'scheduled', $id );

			return $result;
		}

		$this->clear_retries( $id );

		return true;
	}

	/**
	 * Queue one more try of a run that another backup or a restore blocked.
	 *
	 * @param string    $id      Schedule id.
	 * @param int       $attempt Try number of the run that was blocked.
	 * @param \WP_Error $result  Why it was blocked.
	 *
	 * @return bool True when the run is taken care of (a try queued, or the next run comes sooner), false when out of tries.
	 */
	private function retry_later( string $id, int $attempt, \WP_Error $result ): bool {
		$at   = time() + self::RETRY_DELAY;
		$next = wp_next_scheduled( self::HOOK_PREFIX . $id );
		$why  = 'restore_running' === $result->get_error_code() ? 'A restore is running' : 'Another backup is running';

		if ( $attempt >= self::RETRY_MAX ) {
			return false;
		}

		if ( false !== $next && $next <= $at ) {
			\BackupEase\Logger::info( sprintf( 'Scheduled backup %s skipped: %s and its next run is sooner than a retry', $id, $why ) );

			return true;
		}

		if ( false === wp_next_scheduled( self::RETRY_HOOK, [ $id, $attempt + 1 ] ) && false === wp_schedule_single_event( $at, self::RETRY_HOOK, [ $id, $attempt + 1 ] ) ) {
			return false;
		}

		\BackupEase\Logger::info( sprintf( 'Scheduled backup %s: %s, trying again in %d minutes (try %d of %d)', $id, $why, self::RETRY_DELAY / MINUTE_IN_SECONDS, $attempt + 1, self::RETRY_MAX ) );

		return true;
	}

	/**
	 * Remove every try still waiting for a schedule.
	 *
	 * @param string $id Schedule id.
	 *
	 * @return void
	 */
	private function clear_retries( string $id ): void {
		for ( $try = 1; $try <= self::RETRY_MAX; $try++ ) {
			wp_clear_scheduled_hook( self::RETRY_HOOK, [ $id, $try ] );
		}
	}

	/**
	 * Cron callback: run a schedule once more after its run failed.
	 *
	 * The schedule id is stored first, so a failure of this run is not retried again.
	 *
	 * @param string $id Schedule id.
	 *
	 * @return void
	 */
	public function run_retry( string $id ): void {
		\BackupEase\Logger::info( sprintf( 'Retrying failed scheduled backup (id %s)', $id ) );

		update_option(
			self::RETRY_RUN_OPTION,
			[
				'id' => $id,
				'at' => time(),
			],
			false
		);

		if ( is_wp_error( $this->run_schedule( $id ) ) ) {
			delete_option( self::RETRY_RUN_OPTION );
		}
	}

	/**
	 * Id of the schedule whose retry run is going, or '' when none is.
	 *
	 * A mark older than a day is ignored, so a run that died before it could clear the
	 * mark does not cost the schedule its next retry.
	 *
	 * @return string
	 */
	private function get_retry_run_id(): string {
		$mark = get_option( self::RETRY_RUN_OPTION, [] );

		if ( ! is_array( $mark ) || (int) ( $mark['at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
			return '';
		}

		return (string) ( $mark['id'] ?? '' );
	}

	/**
	 * Queue one more try of a scheduled run that failed.
	 *
	 * Skipped for a retry run, a run settled long after it went quiet (a newer run may be
	 * going), a schedule that was deleted or paused, and a schedule whose next run comes
	 * less than one retry delay after the retry would.
	 *
	 * @param string $id    Schedule id.
	 * @param array  $state The failed run's state.
	 *
	 * @return bool True when a retry was queued.
	 */
	private function queue_retry( string $id, array $state ): bool {
		if ( $id === $this->get_retry_run_id() ) {
			delete_option( self::RETRY_RUN_OPTION );

			return false;
		}

		$quiet = ! empty( $state['last_updated_at'] ) && time() - (int) $state['last_updated_at'] > self::FAILED_RETRY_DELAY;

		$schedule = $this->get_schedule( $id );
		$at       = time() + self::FAILED_RETRY_DELAY;
		$next     = wp_next_scheduled( self::HOOK_PREFIX . $id );

		if ( $quiet || null === $schedule || empty( $schedule['enabled'] ) || ( false !== $next && $next <= $at + self::FAILED_RETRY_DELAY ) ) {
			return false;
		}

		if ( false === wp_next_scheduled( self::FAILED_RETRY_HOOK, [ $id ] ) && false === wp_schedule_single_event( $at, self::FAILED_RETRY_HOOK, [ $id ] ) ) {
			return false;
		}

		\BackupEase\Logger::info( sprintf( 'Scheduled backup %s failed, trying once more in %d minutes', $id, self::FAILED_RETRY_DELAY / MINUTE_IN_SECONDS ) );

		return true;
	}

	/**
	 * Record a `wp backupease run --schedule=<id>` that the destination pre-flight blocked.
	 *
	 * Gives a schedule started from system cron the same Backup Log row and failure email
	 * a blocked WP-Cron run gets in run_schedule().
	 *
	 * @param string $id                   Schedule id.
	 * @param array  $storage_destinations Destination slugs the run would have used.
	 * @param array  $blocked              Blocked slugs mapped to their reason.
	 *
	 * @return void
	 */
	public function record_blocked_cli_run( string $id, array $storage_destinations, array $blocked ): void {
		$schedule = $this->get_schedule( $id );

		if ( null === $schedule ) {
			return;
		}

		$blocked_message = Msg::join( $blocked );

		\BackupEase\Logger::error(
			sprintf(
				'SCHEDULED [%s] backup from WP-CLI FAILED during destination pre-flight: %s | Destinations: %s | Nothing was dumped, archived or uploaded.',
				$id,
				$blocked_message,
				implode( ', ', $storage_destinations )
			)
		);

		$this->record_blocked_run( $schedule, $id, $storage_destinations, ! empty( $schedule['include_db'] ), ! empty( $schedule['include_files'] ), $blocked_message );

		$this->send_failure_notification( $blocked_message, 'scheduled', $id );
	}

	/**
	 * Record a scheduled run that was blocked before the engine started.
	 *
	 * A pre-flight failure happens before BackupEngine writes any state, so the normal
	 * failure path (BackupEngine::fail_backup()) never runs and the Backup Log table
	 * would have no row for that night at all.
	 *
	 * @param array  $schedule             The schedule definition.
	 * @param string $id                   Schedule id.
	 * @param array  $storage_destinations Destination slugs the run would have used.
	 * @param bool   $include_db           Whether the run would have dumped the database.
	 * @param bool   $include_files        Whether the run would have archived files.
	 * @param string $error_message        Reason the run was blocked.
	 *
	 * @return void
	 */
	private function record_blocked_run( array $schedule, string $id, array $storage_destinations, bool $include_db, bool $include_files, string $error_message ): void {
		$now = wp_date( 'Y-m-d H:i:s' );

		$backup_id = \BackupEase\BackupHistory::save_backup(
			[
				'started_at'          => $now,
				'completed_at'        => $now,
				'method'              => 'php',
				'trigger'             => 'scheduled',
				'label'               => (string) ( $schedule['name'] ?? $id ),
				'schedule_id'         => $id,
				'include_db'          => $include_db,
				'include_files'       => $include_files,
				'status'              => 'failed',
				'error'               => $error_message,
				'storage_locations'   => [],
				'failed_destinations' => $storage_destinations,
			]
		);

		if ( ! $backup_id ) {
			\BackupEase\Logger::warning( 'Blocked scheduled run could not be written to the Backup Log history.' );
		}
	}

	// ─────────────────────────────────────────────────────
	// Compat shims (legacy single-schedule callers)
	// ─────────────────────────────────────────────────────

	/**
	 * Legacy hook handler - only fires if a stale event survived migration.
	 *
	 * @return void
	 */
	public function handle_legacy_scheduled_backup(): void {
		\BackupEase\Logger::warning( 'Legacy backupease_scheduled_backup event fired; clearing.' );
		wp_clear_scheduled_hook( 'backupease_scheduled_backup' );
	}

	/**
	 * Whether at least one enabled schedule exists.
	 *
	 * @return bool
	 */
	public function is_scheduled(): bool {
		foreach ( $this->get_all_schedules() as $schedule ) {
			if ( ! empty( $schedule['enabled'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Earliest next-run timestamp across all enabled schedules.
	 *
	 * @return int|false
	 */
	public function get_next_scheduled() {
		$earliest = false;

		foreach ( array_keys( $this->get_all_schedules() ) as $id ) {
			$next = wp_next_scheduled( self::HOOK_PREFIX . $id );
			if ( false === $next ) {
				continue;
			}
			if ( false === $earliest || $next < $earliest ) {
				$earliest = $next;
			}
		}

		return $earliest;
	}

	// ─────────────────────────────────────────────────────
	// Internals
	// ─────────────────────────────────────────────────────

	/**
	 * Validate and normalise a schedule entry.
	 *
	 * @param array<string,mixed> $data Raw input.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	private function normalise_entry( array $data ) {
		$name = isset( $data['name'] ) ? sanitize_text_field( (string) $data['name'] ) : '';
		if ( '' === $name ) {
			$name = __( 'Backup Schedule', 'backupease' );
		}

		$valid_frequencies = apply_filters( 'backupease_valid_schedule_frequencies', [ 'twicedaily', 'daily', 'weekly', 'fortnightly', 'monthly' ] );
		$frequency         = isset( $data['frequency'] ) ? (string) $data['frequency'] : 'daily';
		if ( ! in_array( $frequency, $valid_frequencies, true ) ) {
			return new WP_Error( 'invalid_frequency', esc_html__( 'Invalid frequency.', 'backupease' ) );
		}

		$time = isset( $data['time'] ) ? (string) $data['time'] : '02:00';
		if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
			return new WP_Error( 'invalid_time', esc_html__( 'Time must be in HH:MM 24-hour format.', 'backupease' ) );
		}

		$day_of_week = isset( $data['day_of_week'] ) ? (int) $data['day_of_week'] : 1;
		if ( $day_of_week < 0 || $day_of_week > 6 ) {
			$day_of_week = 1;
		}

		$day_of_month = null;
		if ( isset( $data['day_of_month'] ) ) {
			$day_of_month = (int) $data['day_of_month'];
			if ( 31 !== $day_of_month && ( $day_of_month < 1 || $day_of_month > 28 ) ) {
				$day_of_month = 1;
			}
		}

		$include_db    = ! empty( $data['include_db'] );
		$include_files = ! empty( $data['include_files'] );
		if ( ! $include_db && ! $include_files ) {
			return new WP_Error( 'invalid_content', esc_html__( 'Select at least one of Database or Files.', 'backupease' ) );
		}

		$raw_storage = isset( $data['storage_destinations'] ) ? (array) $data['storage_destinations'] : [];
		$allowed     = apply_filters( 'backupease_allowed_storage_destinations', self::ALLOWED_STORAGE );
		$storage     = array_values( array_unique( array_intersect( array_map( 'sanitize_key', $raw_storage ), $allowed ) ) );
		if ( empty( $storage ) ) {
			return new WP_Error( 'invalid_storage', esc_html__( 'Select at least one storage destination.', 'backupease' ) );
		}

		$enabled = array_key_exists( 'enabled', $data ) ? (bool) $data['enabled'] : true;

		$retention_count = isset( $data['retention_count'] ) ? (int) $data['retention_count'] : 7;
		$retention_count = max( 0, min( 365, $retention_count ) );

		$local_retention = self::get_local_retention( $data );

		$raw_excluded_files = isset( $data['excluded_files'] ) ? (array) $data['excluded_files'] : [];
		$excluded_files     = [];
		foreach ( $raw_excluded_files as $raw_path ) {
			$path = sanitize_text_field( (string) $raw_path );
			if ( '' === $path ) {
				continue;
			}
			if ( false !== strpos( $path, '..' ) ) {
				continue;
			}
			if ( '/' === substr( $path, 0, 1 ) || preg_match( '#^[A-Za-z]:[\\\\/]#', $path ) ) {
				continue;
			}
			$excluded_files[] = $path;
		}
		$excluded_files = array_values( array_unique( $excluded_files ) );

		$raw_excluded_tables = isset( $data['excluded_tables'] ) ? (array) $data['excluded_tables'] : [];
		$excluded_tables     = [];
		foreach ( $raw_excluded_tables as $raw_table ) {
			$table = sanitize_text_field( (string) $raw_table );
			if ( '' === $table ) {
				continue;
			}
			$excluded_tables[] = $table;
		}
		$excluded_tables = array_values( array_unique( $excluded_tables ) );

		$entry = [
			'id'                     => '',
			'name'                   => $name,
			'frequency'              => $frequency,
			'time'                   => $time,
			'day_of_week'            => $day_of_week,
			'include_db'             => $include_db,
			'include_files'          => $include_files,
			'storage_destinations'   => $storage,
			'retention_count'        => $retention_count,
			'local_retention_policy' => $local_retention['policy'],
			'local_retention_count'  => $local_retention['count'],
			'local_retention_days'   => $local_retention['days'],
			'enabled'                => $enabled,
			'excluded_files'         => $excluded_files,
			'excluded_tables'        => $excluded_tables,
			'created_at'             => 0,
		];

		if ( null !== $day_of_month ) {
			$entry['day_of_month'] = $day_of_month;
		}

		return $entry;
	}

	/**
	 * Schedule (or re-schedule) the cron event for a given entry.
	 *
	 * @param string              $id    Schedule id.
	 * @param array<string,mixed> $entry Normalised schedule data.
	 *
	 * @return void
	 */
	private function schedule_cron_event( string $id, array $entry ): void {
		$day_of_month = $this->get_day_of_month( $entry );
		$timestamp    = $this->calculate_next_run(
			(string) $entry['time'],
			(string) $entry['frequency'],
			isset( $entry['day_of_week'] ) ? (int) $entry['day_of_week'] : null,
			$day_of_month
		);

		if ( null !== $day_of_month ) {
			wp_schedule_single_event( $timestamp, self::HOOK_PREFIX . $id );
			return;
		}

		wp_schedule_event( $timestamp, (string) $entry['frequency'], self::HOOK_PREFIX . $id );
	}

	/**
	 * Day of the month a monthly schedule runs on, or null when it uses the old 30 day repeat.
	 *
	 * Schedules saved before this setting existed have no day_of_month key and keep repeating.
	 *
	 * @param array<string,mixed> $entry Schedule data.
	 *
	 * @return int|null 1 to 28, or 31 for the last day.
	 */
	private function get_day_of_month( array $entry ): ?int {
		if ( 'monthly' !== ( $entry['frequency'] ?? '' ) || ! isset( $entry['day_of_month'] ) ) {
			return null;
		}

		return (int) $entry['day_of_month'];
	}

	/**
	 * Move the queued run of a schedule back to its chosen clock time.
	 *
	 * Recurring cron events repeat after a fixed number of seconds, so after a daylight
	 * saving change every run lands an hour off. Only a shift of a few hours is corrected,
	 * which keeps the date cron already picked (and the 30 day step of monthly).
	 *
	 * @param string              $id       Schedule id.
	 * @param array<string,mixed> $schedule Saved schedule.
	 *
	 * @return void
	 */
	private function align_next_run( string $id, array $schedule ): void {
		$hook = self::HOOK_PREFIX . $id;
		$next = wp_next_scheduled( $hook );

		if ( false === $next || null !== $this->get_day_of_month( $schedule ) || empty( $schedule['enabled'] ) || ! in_array( $schedule['frequency'] ?? '', [ 'twicedaily', 'daily', 'weekly', 'fortnightly', 'monthly' ], true ) ) {
			return;
		}

		$parts  = explode( ':', (string) ( $schedule['time'] ?? '02:00' ) );
		$wanted = null;

		$hours = 'twicedaily' === $schedule['frequency'] ? [ (int) $parts[0], (int) $parts[0] + 12 ] : [ (int) $parts[0] ];

		foreach ( [ -1, 0, 1 ] as $offset ) {
			foreach ( $hours as $hour ) {
				$candidate = new \DateTime( '@' . $next );
				$candidate->setTimezone( wp_timezone() );
				$candidate->modify( sprintf( '%+d day', $offset ) );
				$candidate->setTime( $hour, isset( $parts[1] ) ? (int) $parts[1] : 0, 0 );
				$stamp = $candidate->getTimestamp();

				if ( null === $wanted || abs( $stamp - (int) $next ) < abs( $wanted - (int) $next ) ) {
					$wanted = $stamp;
				}
			}
		}

		if ( $wanted === (int) $next || abs( $wanted - (int) $next ) > 3 * HOUR_IN_SECONDS || $wanted <= time() ) {
			return;
		}

		wp_unschedule_event( (int) $next, $hook );

		if ( false === wp_schedule_event( $wanted, (string) $schedule['frequency'], $hook ) ) {
			wp_schedule_event( (int) $next, (string) $schedule['frequency'], $hook );
		}
	}

	/**
	 * Queue every enabled schedule again at its chosen time, e.g. after a timezone change.
	 *
	 * @return void
	 */
	public function reschedule_enabled(): void {
		foreach ( $this->get_all_schedules() as $id => $entry ) {
			if ( empty( $entry['enabled'] ) ) {
				continue;
			}

			wp_clear_scheduled_hook( self::HOOK_PREFIX . $id );
			$this->schedule_cron_event( (string) $id, $entry );
		}
	}

	/**
	 * Queue every enabled schedule that has no cron event, for example after the plugin
	 * was deactivated and activated again. A queued schedule is never moved.
	 *
	 * @return void
	 */
	public function queue_missing_events(): void {
		$cron = wp_get_schedules();

		foreach ( $this->get_all_schedules() as $id => $entry ) {
			if ( empty( $entry['enabled'] ) || false !== wp_next_scheduled( self::HOOK_PREFIX . $id ) ) {
				continue;
			}

			if ( null === $this->get_day_of_month( $entry ) && ! isset( $cron[ (string) ( $entry['frequency'] ?? '' ) ] ) ) {
				continue;
			}

			$this->schedule_cron_event( (string) $id, $entry );
		}
	}

	/**
	 * Generate a unique schedule id (collision-resistant for plausible schedule counts).
	 *
	 * @param array<string,mixed> $existing Currently saved schedules.
	 *
	 * @return string
	 */
	private function generate_id( array $existing ): string {
		do {
			$id = 'sched_' . substr( md5( uniqid( '', true ) ), 0, 8 );
		} while ( isset( $existing[ $id ] ) );

		return $id;
	}

	/**
	 * Store why each failed destination failed on the backup record.
	 *
	 * The run keeps the reason under "{slug}_error" in its state only, so without this
	 * Recent Backups and the email could name the destination but not say why.
	 *
	 * @param int|false $backup_id The backup history post ID.
	 * @param array     $state     The final backup state array.
	 *
	 * @return void
	 */
	public function save_failure_reasons( $backup_id, array $state ): void {
		if ( empty( $backup_id ) || empty( $state['failed_destinations'] ) ) {
			return;
		}

		$reasons = [];
		foreach ( (array) $state['failed_destinations'] as $slug ) {
			$slug   = sanitize_key( (string) $slug );
			$reason = sanitize_text_field( wp_specialchars_decode( (string) ( $state[ $slug . '_error' ] ?? '' ), ENT_QUOTES ) );
			if ( '' !== $slug && '' !== $reason ) {
				$reasons[ $slug ] = mb_substr( $reason, 0, 500 );
			}
		}

		if ( ! empty( $reasons ) ) {
			update_post_meta( (int) $backup_id, '_backupease_failed_reasons', $reasons );
		}
	}

	/**
	 * Store the reasons too when every destination failed and the backup was recorded as failed.
	 *
	 * @param string $error_message Error message text (unused).
	 * @param array  $state         The final backup state array.
	 *
	 * @return void
	 */
	public function save_failure_reasons_on_fail( string $error_message, array $state ): void {
		$this->save_failure_reasons( (int) ( $state['backup_history_id'] ?? 0 ), $state );
	}

	/**
	 * Why each destination of a backup failed, as stored by save_failure_reasons().
	 *
	 * @param int $backup_id The backup history post ID.
	 *
	 * @return array<string,string> Reason per destination slug, empty when none was stored.
	 */
	public static function get_failure_reasons( int $backup_id ): array {
		$reasons = $backup_id ? get_post_meta( $backup_id, '_backupease_failed_reasons', true ) : [];

		return is_array( $reasons ) ? array_filter( $reasons, 'is_string' ) : [];
	}

	/**
	 * Handle notification and cleanup after a backup actually completes.
	 *
	 * Hooked to backupease_after_backup_complete which fires from both
	 * BackupCommand::run_background() (WP-CLI) and BackupEngine::process_upload_step() (PHP fallback).
	 *
	 * @param int|false $backup_id The backup history post ID.
	 * @param array     $state     The final backup state array.
	 *
	 * @return void
	 */
	public function handle_backup_complete_notification( $backup_id, array $state ): void {
		$cleanup_result = \BackupEase\BackupHistory::cleanup_old_backups(
			[
				'trigger'     => (string) ( $state['trigger'] ?? 'manual' ),
				'schedule_id' => (string) ( $state['schedule_id'] ?? '' ),
			]
		);

		\BackupEase\Logger::info( 'Retention cleanup after backup: ' . $cleanup_result['message'] );

		$done_id = (string) ( $state['schedule_id'] ?? '' );

		if ( '' !== $done_id ) {
			wp_clear_scheduled_hook( self::FAILED_RETRY_HOOK, [ $done_id ] );

			if ( $done_id === $this->get_retry_run_id() ) {
				delete_option( self::RETRY_RUN_OPTION );
			}
		}

		if ( UpdatePrompt::TRIGGER === ( $state['trigger'] ?? '' ) ) {
			return;
		}

		$has_failures = ! empty( $state['failed_destinations'] );
		if ( 'error' === ( $state['status'] ?? '' ) ) {
			$result = new \WP_Error( 'backup_failed', $state['error'] ?? __( 'Unknown error', 'backupease' ) );
		} else {
			$result = [
				'message'    => $state['phase'] ?? __( 'Backup completed', 'backupease' ),
				'backup_id'  => $backup_id,
				'has_failures' => $has_failures,
			];
		}

		$this->send_notification(
			$result,
			$cleanup_result,
			$backup_id,
			(string) ( $state['trigger'] ?? 'manual' ),
			(string) ( $state['schedule_id'] ?? '' )
		);
	}

	/**
	 * Calculate next run timestamp based on time string
	 *
	 * @param string $time Time in 24h format (e.g., '02:00')
	 *
	 * @return int Timestamp
	 */
	private function calculate_next_run( string $time, string $frequency = 'daily', ?int $day = null, ?int $day_of_month = null ): int {
		$parts = explode( ':', $time );
		$hour  = isset( $parts[0] ) ? intval( $parts[0] ) : 2;
		$min   = isset( $parts[1] ) ? intval( $parts[1] ) : 0;

		$wp_timezone = wp_timezone();
		$now         = new \DateTime( 'now', $wp_timezone );

		$target = clone $now;
		$target->setTime( $hour, $min, 0 );

		if ( 'monthly' === $frequency && null !== $day_of_month ) {
			$this->set_day_of_month( $target, $day_of_month, $hour, $min );
			if ( $target <= $now ) {
				$target->modify( 'first day of next month' );
				$this->set_day_of_month( $target, $day_of_month, $hour, $min );
			}
		} elseif ( in_array( $frequency, [ 'weekly', 'fortnightly', 'monthly' ], true ) && null !== $day ) {
			$current_dow = (int) $target->format( 'w' );
			$diff        = ( $day - $current_dow + 7 ) % 7;

			if ( 0 === $diff && $target <= $now ) {
				$diff = 7;
			}

			$target->modify( "+{$diff} days" );
		} else {
			if ( $target <= $now ) {
				$target->modify( '+1 day' );
			}

			if ( 'twicedaily' === $frequency ) {
				$second = clone $now;
				$second->setTime( ( $hour + 12 ) % 24, $min, 0 );
				if ( $second <= $now ) {
					$second->modify( '+1 day' );
				}
				if ( $second < $target ) {
					$target = $second;
				}
			}
		}

		return $target->getTimestamp();
	}

	/**
	 * Move a date to a day of its month at a clock time, stopping at the last day of short months.
	 *
	 * @param \DateTime $date         Date to change.
	 * @param int       $day_of_month 1 to 28, or 31 for the last day.
	 * @param int       $hour         Hour.
	 * @param int       $min          Minute.
	 *
	 * @return void
	 */
	private function set_day_of_month( \DateTime $date, int $day_of_month, int $hour, int $min ): void {
		$day = min( $day_of_month, (int) $date->format( 't' ) );
		$date->setDate( (int) $date->format( 'Y' ), (int) $date->format( 'n' ), $day );
		$date->setTime( $hour, $min, 0 );
	}

	/**
	 * Handle notification for a fatal backup failure.
	 *
	 * Hooked to backupease_backup_failed which fires when BackupEngine
	 * catches an exception and returns early without reaching the
	 * after_backup_complete action.
	 *
	 * @param string $error_message The error message.
	 * @param array  $state         The backup state at the point of failure.
	 *
	 * @return void
	 */
	public function handle_backup_failed_notification( string $error_message, array $state ): void {
		if ( UpdatePrompt::TRIGGER === ( $state['trigger'] ?? '' ) ) {
			return;
		}

		$plain_error = sanitize_text_field( wp_specialchars_decode( $error_message, ENT_QUOTES ) );
		foreach ( (array) ( $state['failed_destinations'] ?? [] ) as $slug ) {
			$reason = sanitize_text_field( wp_specialchars_decode( (string) ( $state[ $slug . '_error' ] ?? '' ), ENT_QUOTES ) );
			if ( '' !== $reason && false === strpos( $plain_error, $reason ) ) {
				$error_message .= ' ' . $this->get_storage_label( (string) $slug ) . ': ' . mb_substr( $reason, 0, 200 );
			}
		}

		$trigger     = (string) ( $state['trigger'] ?? 'manual' );
		$schedule_id = (string) ( $state['schedule_id'] ?? '' );

		$retry_planned = 'scheduled' === $trigger && '' !== $schedule_id && empty( $state['cancelled'] ) && $this->queue_retry( $schedule_id, $state );

		$this->send_failure_notification( $error_message, $trigger, $schedule_id, $retry_planned );
	}

	/**
	 * Send the full-failure notification email (adaptive light/dark template).
	 *
	 * Kept separate from send_notification()/build_html_email(), which
	 * handle the success and partial-failure states in the same shell.
	 *
	 * @param string $error_message Error message text.
	 * @param string $trigger       'manual' or 'scheduled'.
	 * @param string $schedule_id   Schedule id when $trigger is 'scheduled'.
	 * @param bool   $retry_planned Whether the run will be tried once more.
	 *
	 * @return void
	 */
	private function send_failure_notification( string $error_message, string $trigger, string $schedule_id = '', bool $retry_planned = false ): void {
		$settings = Plugin::get_settings();

		if ( empty( $settings['schedule_notifications'] ) ) {
			return;
		}

		$admin_email = ! empty( $settings['schedule_email'] ) ? $settings['schedule_email'] : get_option( 'admin_email' );
		$site_name   = get_option( 'blogname' );

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );
		$domain = is_string( $domain ) ? $domain : '';

		$subject = sprintf(
			/* translators: %s: Site name */
			esc_html__( '[%s] Backup Failed', 'backupease' ),
			wp_specialchars_decode( $site_name, ENT_QUOTES )
		);

		$when = esc_html( wp_date( get_option( 'date_format' ) ) ) . ' &#183; ' . esc_html( wp_date( get_option( 'time_format' ) ) );

		$trigger_label = $this->get_trigger_label( $trigger, $schedule_id );

		$theme = $this->resolve_notification_theme( $admin_email );

		$html_body = $this->build_failure_email_html( $site_name, $domain, $error_message, $when, $trigger_label, $theme, $retry_planned );

		$this->send_html_mail( $admin_email, $subject, $html_body );
	}

	/**
	 * Send a notification email and log a warning when it does not go out.
	 *
	 * The failed-backup email is often the only alert, so a mail server that
	 * rejects it must leave a trace in the activity log (Backup Log tab). The reason comes from the
	 * wp_mail_failed action (the PHPMailer error); a plugin that blocks mail
	 * through pre_wp_mail fires no action, so that case gets a generic reason.
	 *
	 * @param string $to        Recipient list.
	 * @param string $subject   Subject line.
	 * @param string $html_body HTML body.
	 *
	 * @return void
	 */
	private function send_html_mail( string $to, string $subject, string $html_body ): void {
		$reason  = '';
		$catcher = static function ( $error ) use ( &$reason ): void {
			if ( is_wp_error( $error ) ) {
				$reason = trim( (string) preg_replace( '/\s*[\r\n]+\s*/', ' ', $error->get_error_message() ) );
			}
		};

		add_action( 'wp_mail_failed', $catcher );
		$sent = wp_mail( $to, $subject, $html_body, [ 'Content-Type: text/html; charset=UTF-8' ] );
		remove_action( 'wp_mail_failed', $catcher );

		if ( ! $sent ) {
			\BackupEase\Logger::warning( sprintf( 'Notification email to %s not sent: %s', $to, '' !== $reason ? $reason : 'wp_mail() returned false' ) );
		}
	}

	/**
	 * Cap an error message so a notification email never carries a huge log dump.
	 *
	 * @param string $message Raw error message.
	 * @return string The message, cut to its first 600 characters when longer.
	 */
	public static function shorten_error( string $message ): string {
		$message = trim( $message );

		return mb_strlen( $message ) > 600 ? mb_substr( $message, 0, 600 ) . '...' : $message;
	}

	/**
	 * Resolve which color theme the notification emails should render in.
	 *
	 * The explicit `schedule_email_theme` setting (Settings → Notifications)
	 * wins when set to 'light' or 'dark'. When it's 'auto' (the default),
	 * falls back to matching the recipient address to a WP user and reading
	 * their saved `backupease_admin_theme` preference (the same one the
	 * wp-admin dark toggle writes); if that's unavailable too, 'auto' is
	 * returned and the template lets the mail client's own
	 * `prefers-color-scheme` decide.
	 *
	 * @param string $email Notification recipient address.
	 *
	 * @return string One of 'light', 'dark', or 'auto'.
	 */
	private function resolve_notification_theme( string $email ): string {
		$settings      = Plugin::get_settings();
		$setting_theme = $settings['schedule_email_theme'] ?? 'auto';

		if ( in_array( $setting_theme, [ 'light', 'dark' ], true ) ) {
			return $setting_theme;
		}

		$addresses = explode( ',', $email );
		$user      = get_user_by( 'email', trim( $addresses[0] ) );

		if ( ! $user ) {
			return 'auto';
		}

		$theme = get_user_meta( $user->ID, 'backupease_admin_theme', true );

		return in_array( $theme, [ 'light', 'dark' ], true ) ? $theme : 'auto';
	}

	/**
	 * AJAX: send the normal notification email, marked as a test, to the address in the field.
	 *
	 * @return void
	 */
	public function ajax_send_test_email(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'backupease_send_test_email' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Error occurred. Refresh the page and try again.', 'backupease' ) ] );
		}

		if ( ! Plugin::can_manage_backups() ) {
			wp_send_json_error( [ 'message' => esc_html__( 'You do not have sufficient permissions to perform this action', 'backupease' ) ] );
		}

		$typed     = isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '';
		$addresses = [];
		foreach ( explode( ',', $typed ) as $address ) {
			$address = trim( $address );
			if ( '' === $address ) {
				continue;
			}
			if ( ! is_email( $address ) ) {
				wp_send_json_error(
					[
						/* translators: %s: Email address */
						'message' => sprintf( esc_html__( '%s is not a valid email address.', 'backupease' ), $address ),
					]
				);
			}
			$addresses[] = $address;
		}

		if ( empty( $addresses ) ) {
			$addresses[] = get_option( 'admin_email' );
		}

		$recipients = implode( ', ', $addresses );
		$site_name  = get_option( 'blogname' );
		$subject    = sprintf(
			/* translators: %s: Site name */
			esc_html__( '[%s] Backup Notification Test', 'backupease' ),
			wp_specialchars_decode( $site_name, ENT_QUOTES )
		);
		$html_body  = $this->build_html_email( $site_name, [ 'success' => true, 'test' => true ], [], $this->resolve_notification_theme( $addresses[0] ) );

		$sent = wp_mail( $recipients, $subject, $html_body, [ 'Content-Type: text/html; charset=UTF-8' ] );

		if ( ! $sent ) {
			global $phpmailer;
			$reason = ( isset( $phpmailer ) && is_object( $phpmailer ) && ! empty( $phpmailer->ErrorInfo ) ) ? $phpmailer->ErrorInfo : esc_html__( 'wp_mail() could not send the email.', 'backupease' );
			wp_send_json_error( [ 'message' => $reason ] );
		}

		wp_send_json_success(
			[
				/* translators: %s: Email address(es) */
				'message' => sprintf( esc_html__( 'Sent to %s', 'backupease' ), $recipients ),
			]
		);
	}

	/**
	 * Send email notification about backup result
	 *
	 * @param mixed      $result         Backup result (WP_Error or success array)
	 * @param array|null $cleanup_result Optional cleanup stats
	 * @param int|null   $backup_id      Optional backup post ID for detailed meta
	 * @param string     $trigger        'manual' or 'scheduled'.
	 * @param string     $schedule_id    Schedule id when the trigger is 'scheduled'.
	 *
	 * @return void
	 */
	private function send_notification( $result, $cleanup_result = null, $backup_id = null, string $trigger = 'manual', string $schedule_id = '' ): void {
		$settings = Plugin::get_settings();

		if ( empty( $settings['schedule_notifications'] ) ) {
			return;
		}

		if ( ! is_wp_error( $result ) && empty( $result['has_failures'] ) && ! empty( $settings['schedule_notifications_failure_only'] ) ) {
			return;
		}

		$admin_email = ! empty( $settings['schedule_email'] ) ? $settings['schedule_email'] : get_option( 'admin_email' );
		$site_name   = get_option( 'blogname' );

		if ( is_wp_error( $result ) ) {
			$subject = sprintf(
				/* translators: %s: Site name */
				esc_html__( '[%s] Backup Failed', 'backupease' ),
				wp_specialchars_decode( $site_name, ENT_QUOTES )
			);

			$details = [
				'error'   => $result->get_error_message(),
				'success' => false,
				'trigger_label' => $this->get_trigger_label( $trigger, $schedule_id ),
			];
		} else {
			$has_failures = ! empty( $result['has_failures'] );

			$subject = $has_failures
				? sprintf(
					/* translators: %s: Site name */
					esc_html__( '[%s] Backup Completed (with upload errors)', 'backupease' ),
					wp_specialchars_decode( $site_name, ENT_QUOTES )
				)
				: sprintf(
					/* translators: %s: Site name */
					esc_html__( '[%s] Backup Completed', 'backupease' ),
					wp_specialchars_decode( $site_name, ENT_QUOTES )
				);

			$details = [
				'success'       => true,
				'trigger_label' => $this->get_trigger_label( $trigger, $schedule_id ),
			];

			if ( $backup_id ) {
				$details['label']    = (string) get_post_meta( $backup_id, '_backupease_label', true );
				$details['zip_file'] = (string) get_post_meta( $backup_id, '_backupease_zip_file', true );
				$storage_locations   = get_post_meta( $backup_id, '_backupease_storage_locations', true );
				$failed_destinations = get_post_meta( $backup_id, '_backupease_failed_destinations', true );

				$details['started_at']          = get_post_meta( $backup_id, '_backupease_started_at', true );
				$details['completed_at']        = get_post_meta( $backup_id, '_backupease_completed_at', true );
				$details['method']              = get_post_meta( $backup_id, '_backupease_method', true );
				$details['db_size']             = (int) get_post_meta( $backup_id, '_backupease_db_size', true );
				$details['zip_size']            = (int) get_post_meta( $backup_id, '_backupease_zip_size', true );
				$details['storage_locations']   = is_array( $storage_locations ) ? $storage_locations : [];
				$details['failed_destinations'] = is_array( $failed_destinations ) ? $failed_destinations : [];
				$details['failed_reasons']      = self::get_failure_reasons( (int) $backup_id );
				$details['checksums']           = [];

				foreach ( [ 'db', 'zip' ] as $part ) {
					if ( $details[ $part . '_size' ] > 0 ) {
						$details['checksums'][ $part ] = (string) get_post_meta( $backup_id, '_backupease_' . $part . '_sha256', true );
					}
				}
			}
		}

		$html_body = $this->build_html_email( $site_name, $details, is_array( $cleanup_result ) ? $cleanup_result : [], $this->resolve_notification_theme( $admin_email ) );

		$this->send_html_mail( $admin_email, $subject, $html_body );
	}

	/**
	 * Build an HTML email body for the backup notification.
	 *
	 * @param string $site_name      The site name.
	 * @param array  $details        Backup detail fields.
	 * @param array  $cleanup_result Retention cleanup stats.
	 * @param string $theme          'light', 'dark', or 'auto' (client `prefers-color-scheme` decides).
	 *
	 * @return string
	 */
	private function build_html_email( string $site_name, array $details, array $cleanup_result, string $theme = 'auto' ): string {
		$success          = ! empty( $details['success'] );
		$has_failures     = ! empty( $details['failed_destinations'] );
		$started_at       = $details['started_at'] ?? '';
		$completed_at     = $details['completed_at'] ?? '';
		$method           = $details['method'] ?? '';
		$db_size          = $details['db_size'] ?? 0;
		$zip_size         = $details['zip_size'] ?? 0;
		$storage_locs     = $details['storage_locations'] ?? [];
		$failed_dests     = $details['failed_destinations'] ?? [];
		$error_message    = $details['error'] ?? '';
		$admin_url        = esc_url( admin_url( 'admin.php?page=' . BACKUPEASE_SLUG ) );
		$domain           = wp_parse_url( home_url(), PHP_URL_HOST );
		$domain           = is_string( $domain ) ? $domain : '';
		$colors           = $this->get_failure_email_palette( 'dark' === $theme ? 'dark' : 'light' );

		if ( ! empty( $details['test'] ) ) {
			$status_kind  = 'info';
			$status_label = esc_html__( 'Test Email: notifications work', 'backupease' );
			$status_icon  = '&#10003;';
		} elseif ( ! $success ) {
			$status_kind  = 'error';
			$status_label = esc_html__( 'Backup Failed', 'backupease' );
			$status_icon  = '&#10007;';
		} elseif ( $has_failures ) {
			$status_kind  = 'warn';
			$status_label = esc_html__( 'Backup Completed (with upload errors)', 'backupease' );
			$status_icon  = '&#9888;';
		} else {
			$status_kind  = 'ok';
			$status_label = esc_html__( 'Backup Completed', 'backupease' );
			$status_icon  = '&#10003;';
		}

		$rows = [];

		if ( ! empty( $details['trigger_label'] ) ) {
			$rows[] = [
				esc_html__( 'Trigger', 'backupease' ),
				$details['trigger_label'],
			];
		}

		if ( ! empty( $details['label'] ) ) {
			$rows[] = [
				esc_html__( 'Label', 'backupease' ),
				esc_html( $details['label'] ),
			];
		}

		if ( $started_at ) {
			$started_label = $started_at;
			$started_ts    = strtotime( $started_at );
			if ( $started_ts ) {
				$started_label = date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $started_ts );
			}

			$rows[] = [
				esc_html__( 'Started', 'backupease' ),
				esc_html( $started_label ),
			];
		}

		if ( $started_at && $completed_at ) {
			$rows[] = [
				esc_html__( 'Duration', 'backupease' ),
				esc_html( $this->format_duration( $started_at, $completed_at ) ),
			];
		}

		if ( $method ) {
			$method_label = ( 'wpcli' === $method ) ? 'WP-CLI' : 'PHP';
			$rows[]       = [
				esc_html__( 'Method', 'backupease' ),
				esc_html( $method_label ),
			];
		}

		if ( $db_size > 0 ) {
			$rows[] = [
				esc_html__( 'Database', 'backupease' ),
				esc_html( \BackupEase\BackupHistory::format_size( $db_size ) ),
			];
		}

		if ( $zip_size > 0 ) {
			$rows[] = [
				sprintf(
					/* translators: %s: archive format, e.g. ZIP, TAR.GZ or TAR.ZST */
					esc_html__( 'Files %s', 'backupease' ),
					esc_html( \BackupEase\BackupHistory::archive_format_label( (string) ( $details['zip_file'] ?? '' ) ) )
				),
				esc_html( \BackupEase\BackupHistory::format_size( $zip_size ) ),
			];
		}

		foreach ( (array) ( $details['checksums'] ?? [] ) as $part => $checksum ) {
			$rows[] = [
				'db' === $part
					? esc_html__( 'Database checksum (SHA-256)', 'backupease' )
					: esc_html__( 'Files checksum (SHA-256)', 'backupease' ),
				'' !== $checksum
					? '<code class="be-code" style="font-family:\'Courier New\',Courier,monospace;font-size:12px;font-weight:400;word-break:break-all;padding:2px 4px;border-radius:4px;background:' . $colors['code_bg'] . ';color:' . $colors['code_text'] . ';">' . esc_html( $checksum ) . '</code>'
					: esc_html__( 'pending', 'backupease' ),
			];
		}

		if ( ! empty( $storage_locs ) ) {
			$labels = array_map( [ $this, 'get_storage_label' ], $storage_locs );
			$rows[] = [
				esc_html__( 'Stored at', 'backupease' ),
				esc_html( implode( ', ', $labels ) ),
			];
		}

		$html  = '<tr><td class="px be-card" style="background:' . $colors['card_bg'] . ';padding:28px 30px 30px;">';
		$html .= $this->notice_email_box(
			$status_kind,
			$status_icon . ' ' . $status_label,
			( ! $success && $error_message ) ? '<br />' . esc_html__( 'Error:', 'backupease' ) . ' ' . esc_html( self::shorten_error( $error_message ) ) : '',
			$colors
		);

		if ( $has_failures ) {
			$failed_labels  = array_map( [ $this, 'get_storage_label' ], $failed_dests );
			$failed_reasons = $details['failed_reasons'] ?? [];
			$failure_text   = esc_html( implode( ', ', $failed_labels ) );
			foreach ( $failed_dests as $slug ) {
				if ( ! empty( $failed_reasons[ $slug ] ) ) {
					$failure_text .= '<br />' . esc_html( $this->get_storage_label( (string) $slug ) . ': ' . $failed_reasons[ $slug ] );
				}
			}
			$html .= $this->notice_email_box( 'warn', '&#9888; ' . esc_html__( 'Upload failed:', 'backupease' ), $failure_text, $colors );
		}

		if ( $rows ) {
			$last  = count( $rows ) - 1;
			$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
			foreach ( $rows as $index => $row ) {
				$html .= $this->failure_email_row( $row[0], $row[1], $index !== $last, $colors, 'table_value' );
			}
			$html .= '</table>';
			$html .= '<div style="line-height:20px;font-size:20px;">&nbsp;</div>';
		}

		if ( ! empty( $cleanup_result['deleted'] ) && $cleanup_result['deleted'] > 0 ) {
			$html .= $this->notice_email_box(
				'ok',
				esc_html__( 'Retention Policy:', 'backupease' ),
				sprintf(
					/* translators: 1: number of deleted backups, 2: number of kept backups */
					esc_html__( 'Deleted %1$d old backup(s), kept %2$d backup(s).', 'backupease' ),
					(int) $cleanup_result['deleted'],
					(int) $cleanup_result['kept']
				),
				$colors
			);
		}

		$html .= '<table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0" style="margin:4px auto 0;"><tr>';
		$html .= '<td class="be-button-bg" style="background:' . $colors['button_bg'] . ';border-radius:10px;">';
		$html .= '<a href="' . $admin_url . '" class="be-button-text" style="display:inline-block;padding:12px 28px;font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:600;color:' . $colors['button_text'] . ';text-decoration:none;">' . esc_html__( 'View Backups', 'backupease' ) . ' &rarr;</a>';
		$html .= '</td></tr></table>';
		$html .= '</td></tr>';

		return $this->wrap_notification_email(
			$status_label,
			$status_label,
			$html,
			$site_name . ( '' !== $domain ? ', ' . $domain : '' ),
			$colors,
			$theme
		);
	}

	/**
	 * Build the HTML body for a full-failure backup notification.
	 *
	 * Matches the PrecisionWP light/dark mockups. When $theme is 'light'
	 * or 'dark', that palette is baked into the inline styles directly so
	 * the email renders correctly even in mail clients that ignore
	 * `prefers-color-scheme`. When $theme is 'auto', the light palette is
	 * used inline as the fallback and a `prefers-color-scheme: dark`
	 * block (via `be-*` classes) lets the client decide.
	 *
	 * @param string $site_name     Site name.
	 * @param string $domain        Site host, e.g. "example.com".
	 * @param string $error_message Raw error message text.
	 * @param string $when          Pre-built "When" label, already HTML-safe.
	 * @param string $trigger_label Pre-built "Trigger" label, already HTML-safe.
	 * @param string $theme         'light', 'dark', or 'auto' (client `prefers-color-scheme` decides).
	 * @param bool   $retry_planned Whether the run will be tried once more.
	 *
	 * @return string
	 */
	private function build_failure_email_html( string $site_name, string $domain, string $error_message, string $when, string $trigger_label, string $theme = 'auto', bool $retry_planned = false ): string {
		$colors = $this->get_failure_email_palette( 'dark' === $theme ? 'dark' : 'light' );

		$preheader = sprintf(
			/* translators: %s: Site domain */
			esc_html__( 'A backup for %s failed. Open BackupEase for details.', 'backupease' ),
			esc_html( $domain )
		);

		$html  = '<tr><td class="px be-card" style="background:' . $colors['card_bg'] . ';padding:28px 30px 30px;">';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="be-error-bg" style="background:' . $colors['error_bg'] . ';border-radius:10px;">';
		$html .= '<tr><td class="be-error-border be-error-text" style="padding:14px 18px;border-left:3px solid ' . $colors['error_border'] . ';border-top-left-radius:10px;border-bottom-left-radius:10px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:' . $colors['error_text'] . ';"><span class="be-error-label" style="font-weight:700;color:' . $colors['error_label'] . ';">' . esc_html__( 'Error:', 'backupease' ) . '</span> ' . esc_html( self::shorten_error( $error_message ) ) . '</td></tr>';
		$html .= '</table>';
		$html .= '<div style="line-height:22px;font-size:22px;">&nbsp;</div>';
		$html .= '<p class="be-paragraph" style="margin:0;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:' . $colors['paragraph'] . ';">' . ( $retry_planned ? esc_html__( 'No data was affected. BackupEase will try this backup once more in about 30 minutes.', 'backupease' ) : esc_html__( 'No data was affected. Review the details below, then open BackupEase to retry the backup.', 'backupease' ) ) . '</p>';
		$html .= '<div style="line-height:20px;font-size:20px;">&nbsp;</div>';

		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
		$html .= $this->failure_email_row( esc_html__( 'Site', 'backupease' ), esc_html( $domain ), true, $colors );
		$html .= $this->failure_email_row( esc_html__( 'When', 'backupease' ), $when, true, $colors );
		$html .= $this->failure_email_row( esc_html__( 'Trigger', 'backupease' ), $trigger_label, true, $colors );
		$html .= $this->failure_email_row( esc_html__( 'Result', 'backupease' ), esc_html__( 'Failed', 'backupease' ), false, $colors );
		$html .= '</table>';
		$html .= '</td></tr>';

		return $this->wrap_notification_email( esc_html__( 'Backup Failed', 'backupease' ), $preheader, $html, $site_name, $colors, $theme );
	}

	/**
	 * Wrap a notification email body in the shared light/dark shell.
	 *
	 * Holds the head, the styles (with the `prefers-color-scheme: dark` block
	 * when $theme is 'auto'), the BackupEase header and the footer, so every
	 * notification email looks the same.
	 *
	 * @param string                $title     Title text, already escaped.
	 * @param string                $preheader Inbox preview text, already escaped.
	 * @param string                $body      Body row markup (`<tr>...</tr>`), already escaped.
	 * @param string                $site_name Text shown beside the name in the header (escaped here).
	 * @param array<string, string> $colors    Palette from get_failure_email_palette().
	 * @param string                $theme     'light', 'dark', or 'auto'.
	 *
	 * @return string
	 */
	private function wrap_notification_email( string $title, string $preheader, string $body, string $site_name, array $colors, string $theme ): string {
		$admin_url = esc_url( admin_url( 'admin.php?page=' . BACKUPEASE_SLUG ) . '#settings:notifications' );

		$use_media_override = 'auto' === $theme;

		$color_scheme_meta = $use_media_override ? 'light dark' : $theme;

		$html  = '<!DOCTYPE html>';
		$html .= '<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">';
		$html .= '<head>';
		$html .= '<meta charset="utf-8">';
		$html .= '<meta name="viewport" content="width=device-width, initial-scale=1.0">';
		$html .= '<meta http-equiv="X-UA-Compatible" content="IE=edge">';
		$html .= '<meta name="color-scheme" content="' . esc_attr( $color_scheme_meta ) . '">';
		$html .= '<meta name="supported-color-schemes" content="' . esc_attr( $color_scheme_meta ) . '">';
		$html .= '<title>' . $title . ' &#8212; BackupEase</title>';
		$html .= '<!--[if mso]><noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript><![endif]-->';
		$html .= '<style>
	:root { color-scheme: ' . esc_html( $color_scheme_meta ) . '; supported-color-schemes: ' . esc_html( $color_scheme_meta ) . '; }
	body { margin:0; padding:0; width:100% !important; -webkit-text-size-adjust:100%; -ms-text-size-adjust:100%; }
	table { border-collapse:collapse; mso-table-lspace:0pt; mso-table-rspace:0pt; }
	img { border:0; line-height:100%; outline:none; text-decoration:none; }
	a { text-decoration:none; }
	@media only screen and (max-width:620px){
		.card { width:100% !important; }
		.px { padding-left:20px !important; padding-right:20px !important; }
	}';

		if ( $use_media_override ) {
			$dark = $this->get_failure_email_palette( 'dark' );

			$html .= '
	@media (prefers-color-scheme: dark) {
		.be-bg { background:' . $dark['bg'] . ' !important; color:' . $dark['bg'] . ' !important; }
		.be-card { background:' . $dark['card_bg'] . ' !important; }
		.be-card-border { border-color:' . $dark['card_border'] . ' !important; }
		.be-header-bg { background:' . $dark['header_bg'] . ' !important; }
		.be-hr { border-color:' . $dark['hr'] . ' !important; }
		.be-badge-bg { background:' . $dark['badge_bg'] . ' !important; }
		.be-badge-border { border-color:' . $dark['badge_border'] . ' !important; }
		.be-badge-text { color:' . $dark['badge_text'] . ' !important; }
		.be-heading { color:' . $dark['heading'] . ' !important; }
		.be-muted { color:' . $dark['muted'] . ' !important; }
		.be-error-bg { background:' . $dark['error_bg'] . ' !important; }
		.be-error-border { border-color:' . $dark['error_border'] . ' !important; }
		.be-error-text { color:' . $dark['error_text'] . ' !important; }
		.be-error-label { color:' . $dark['error_label'] . ' !important; }
		.be-paragraph { color:' . $dark['paragraph'] . ' !important; }
		.be-table-divider { border-color:' . $dark['table_divider'] . ' !important; }
		.be-table-value { color:' . $dark['table_value'] . ' !important; }
		.be-result-value { color:' . $dark['result_value'] . ' !important; }
		.be-footer-bg { background:' . $dark['footer_bg'] . ' !important; }
		.be-footer-title { color:' . $dark['footer_title'] . ' !important; }
		.be-footer-link { color:' . $dark['footer_link'] . ' !important; }';

			foreach ( [ 'ok', 'warn', 'info' ] as $kind ) {
				$html .= '
		.be-' . $kind . '-bg { background:' . $dark[ $kind . '_bg' ] . ' !important; }
		.be-' . $kind . '-border { border-color:' . $dark[ $kind . '_border' ] . ' !important; }
		.be-' . $kind . '-text { color:' . $dark[ $kind . '_text' ] . ' !important; }
		.be-' . $kind . '-label { color:' . $dark[ $kind . '_label' ] . ' !important; }';
			}

			$html .= '
		.be-code { background:' . $dark['code_bg'] . ' !important; color:' . $dark['code_text'] . ' !important; }
		.be-button-bg { background:' . $dark['button_bg'] . ' !important; }
		.be-button-text { color:' . $dark['button_text'] . ' !important; }
	}';
		}

		$html .= '
</style>';
		$html .= '</head>';
		$html .= '<body class="be-bg" style="margin:0;padding:0;background:' . $colors['bg'] . ';">';
		$html .= '<div class="be-bg" style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:' . $colors['bg'] . ';opacity:0;">' . $preheader . ' &#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;&#8203;</div>';
		$html .= '<table role="presentation" class="be-bg" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $colors['bg'] . ';">';
		$html .= '<tr><td align="center" style="padding:32px 16px;">';
		$html .= '<table role="presentation" class="card be-card be-card-border" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;background:' . $colors['card_bg'] . ';border:1px solid ' . $colors['card_border'] . ';border-radius:16px;overflow:hidden;">';

		$html .= '<tr><td class="px be-header-bg be-hr" style="background:' . $colors['header_bg'] . ';padding:22px 30px;border-bottom:1px solid ' . $colors['hr'] . ';">';
		$html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>';
		$html .= '<td width="36" valign="middle" style="width:36px;">';
		$html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="36" height="36" align="center" valign="middle" class="be-badge-bg be-badge-border be-badge-text" style="width:36px;height:36px;background:' . $colors['badge_bg'] . ';border:1px solid ' . $colors['badge_border'] . ';border-radius:9px;font-family:Arial,Helvetica,sans-serif;font-size:18px;font-weight:800;color:' . $colors['badge_text'] . ';line-height:36px;text-align:center;">B</td></tr></table>';
		$html .= '</td>';
		$html .= '<td width="12" style="width:12px;">&nbsp;</td>';
		$html .= '<td valign="middle" class="be-heading" style="font-family:Arial,Helvetica,sans-serif;font-size:17px;font-weight:700;letter-spacing:-.02em;color:' . $colors['heading'] . ';">' . esc_html__( 'BackupEase', 'backupease' ) . ' <span class="be-muted" style="font-family:\'Courier New\',Courier,monospace;font-size:12px;font-weight:400;letter-spacing:.04em;color:' . $colors['muted'] . ';">&nbsp;&#183;&nbsp; ' . esc_html( $site_name ) . '</span></td>';
		$html .= '</tr></table>';
		$html .= '</td></tr>';

		$html .= $body;

		$html .= '<tr><td class="px be-footer-bg be-hr" style="background:' . $colors['footer_bg'] . ';padding:20px 30px 24px;border-top:1px solid ' . $colors['hr'] . ';text-align:center;">';
		$html .= '<div class="be-footer-title" style="font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:600;color:' . $colors['footer_title'] . ';">' . esc_html__( 'Sent by BackupEase', 'backupease' ) . '</div>';
		$html .= '<div style="line-height:6px;font-size:6px;">&nbsp;</div>';
		$html .= '<div class="be-muted" style="font-family:\'Courier New\',Courier,monospace;font-size:11px;letter-spacing:.04em;color:' . $colors['muted'] . ';">PrecisionWP &#183; ' . esc_html__( 'Backup notifications', 'backupease' ) . '</div>';
		$html .= '<div style="line-height:12px;font-size:12px;">&nbsp;</div>';
		$html .= '<a href="' . $admin_url . '" class="be-footer-link" style="font-family:Arial,Helvetica,sans-serif;font-size:12px;font-weight:600;color:' . $colors['footer_link'] . ';text-decoration:none;">' . esc_html__( 'Manage backup notifications', 'backupease' ) . '</a>';
		$html .= '</td></tr>';

		$html .= '</table>';
		$html .= '</td></tr></table>';
		$html .= '</body></html>';

		return $html;
	}

	/**
	 * Color palette for the failure email, keyed by theme.
	 *
	 * Single source of truth for both the inline (forced) styles and the
	 * `prefers-color-scheme: dark` override block, so the two can never
	 * drift out of sync.
	 *
	 * @param string $theme 'light' or 'dark'.
	 *
	 * @return array<string, string>
	 */
	private function get_failure_email_palette( string $theme ): array {
		if ( 'dark' === $theme ) {
			return [
				'bg'            => '#0a0f0c',
				'card_bg'       => '#141c18',
				'card_border'   => '#24312b',
				'header_bg'     => '#101915',
				'hr'            => '#24312b',
				'badge_bg'      => '#1a2520',
				'badge_border'  => '#2e3d36',
				'badge_text'    => '#4ade80',
				'heading'       => '#e8f0ea',
				'muted'         => '#8a9b90',
				'error_bg'      => '#251619',
				'error_border'  => '#f87171',
				'error_text'    => '#e7c3c3',
				'error_label'   => '#fca5a5',
				'paragraph'     => '#c4d0c8',
				'table_divider' => '#1f2b25',
				'table_value'   => '#e8f0ea',
				'result_value'  => '#fca5a5',
				'footer_bg'     => '#101915',
				'footer_title'  => '#c4d0c8',
				'footer_link'   => '#4ade80',
				'ok_bg'         => '#13241a',
				'ok_border'     => '#4ade80',
				'ok_text'       => '#c6e9d2',
				'ok_label'      => '#86efac',
				'warn_bg'       => '#2a2112',
				'warn_border'   => '#fbbf24',
				'warn_text'     => '#f1dcb0',
				'warn_label'    => '#fcd34d',
				'info_bg'       => '#131d2c',
				'info_border'   => '#60a5fa',
				'info_text'     => '#c7d7ee',
				'info_label'    => '#93c5fd',
				'code_bg'       => '#1a2520',
				'code_text'     => '#e8f0ea',
				'button_bg'     => '#4ade80',
				'button_text'   => '#0a0f0c',
			];
		}

		return [
			'bg'            => '#e8efe9',
			'card_bg'       => '#ffffff',
			'card_border'   => '#e2ebe4',
			'header_bg'     => '#ffffff',
			'hr'            => '#e6eee8',
			'badge_bg'      => '#e9f9ef',
			'badge_border'  => '#c9e9d5',
			'badge_text'    => '#15803d',
			'heading'       => '#0f1713',
			'muted'         => '#6a7d72',
			'error_bg'      => '#fdf3f3',
			'error_border'  => '#e5484d',
			'error_text'    => '#7c2b2b',
			'error_label'   => '#b42318',
			'paragraph'     => '#45564c',
			'table_divider' => '#eef2ef',
			'table_value'   => '#14201a',
			'result_value'  => '#c0392f',
			'footer_bg'     => '#f4f8f5',
			'footer_title'  => '#3a4a41',
			'footer_link'   => '#16a34a',
			'ok_bg'         => '#ecfdf3',
			'ok_border'     => '#16a34a',
			'ok_text'       => '#14532d',
			'ok_label'      => '#15803d',
			'warn_bg'       => '#fffbeb',
			'warn_border'   => '#d97706',
			'warn_text'     => '#78350f',
			'warn_label'    => '#b45309',
			'info_bg'       => '#eff6ff',
			'info_border'   => '#2563eb',
			'info_text'     => '#1e3a8a',
			'info_label'    => '#1d4ed8',
			'code_bg'       => '#f4f8f5',
			'code_text'     => '#14201a',
			'button_bg'     => '#15803d',
			'button_text'   => '#ffffff',
		];
	}

	/**
	 * Build a single Site/When/Trigger/Result row for the failure email's details table.
	 *
	 * @param string                $label      Row label (already escaped).
	 * @param string                $value      Row value (already escaped).
	 * @param bool                  $has_border Whether this row shows the divider (all rows except the last).
	 * @param array<string, string> $colors     Palette from get_failure_email_palette().
	 * @param string                $last_color Palette key for the value of the last row, 'result_value' (red) or 'table_value'.
	 *
	 * @return string
	 */
	private function failure_email_row( string $label, string $value, bool $has_border, array $colors, string $last_color = 'result_value' ): string {
		if ( $has_border ) {
			$label_class = 'be-muted be-table-divider';
			$value_class = 'be-table-value be-table-divider';
			$border      = '1px solid ' . $colors['table_divider'];
			$value_color = $colors['table_value'];
		} else {
			$label_class = 'be-muted';
			$value_class = 'be-' . str_replace( '_', '-', $last_color );
			$border      = '1px solid transparent';
			$value_color = $colors[ $last_color ];
		}

		return '<tr>'
			. '<td style="padding:9px 0;border-bottom:' . $border . ';font-family:\'Courier New\',Courier,monospace;font-size:11px;letter-spacing:.08em;text-transform:uppercase;color:' . $colors['muted'] . ';white-space:nowrap;" valign="top" class="' . $label_class . '">' . $label . '</td>'
			. '<td style="padding:9px 0;border-bottom:' . $border . ';font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:600;color:' . $value_color . ';text-align:right;" valign="top" align="right" class="' . $value_class . '">' . $value . '</td>'
			. '</tr>';
	}

	/**
	 * Build a coloured notice box for a notification email.
	 *
	 * @param string                $kind   Palette prefix: 'ok', 'warn', 'info' or 'error'.
	 * @param string                $label  Bold label, already escaped.
	 * @param string                $text   Text after the label, already escaped.
	 * @param array<string, string> $colors Palette from get_failure_email_palette().
	 *
	 * @return string
	 */
	private function notice_email_box( string $kind, string $label, string $text, array $colors ): string {
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="be-' . $kind . '-bg" style="background:' . $colors[ $kind . '_bg' ] . ';border-radius:10px;">'
			. '<tr><td class="be-' . $kind . '-border be-' . $kind . '-text" style="padding:14px 18px;border-left:3px solid ' . $colors[ $kind . '_border' ] . ';border-top-left-radius:10px;border-bottom-left-radius:10px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:' . $colors[ $kind . '_text' ] . ';"><span class="be-' . $kind . '-label" style="font-weight:700;color:' . $colors[ $kind . '_label' ] . ';">' . $label . '</span>' . ( '' !== $text ? ' ' . $text : '' ) . '</td></tr>'
			. '</table>'
			. '<div style="line-height:20px;font-size:20px;">&nbsp;</div>';
	}

	/**
	 * Format a backup duration from two MySQL timestamp strings.
	 *
	 * @param string $started_at   MySQL datetime string.
	 * @param string $completed_at MySQL datetime string.
	 *
	 * @return string Human-readable duration, e.g. "3m 12s".
	 */
	private function format_duration( string $started_at, string $completed_at ): string {
		$start = \DateTime::createFromFormat( 'Y-m-d H:i:s', $started_at );
		$end   = \DateTime::createFromFormat( 'Y-m-d H:i:s', $completed_at );

		if ( false === $start || false === $end ) {
			return '';
		}

		$seconds = max( 0, $end->getTimestamp() - $start->getTimestamp() );

		if ( $seconds >= 3600 ) {
			$hours   = (int) floor( $seconds / 3600 );
			$minutes = (int) floor( ( $seconds % 3600 ) / 60 );
			/* translators: 1: hours, 2: minutes */
			return sprintf( esc_html__( '%1$dh %2$02dm', 'backupease' ), $hours, $minutes );
		}

		if ( $seconds >= 60 ) {
			$minutes = (int) floor( $seconds / 60 );
			$secs    = $seconds % 60;
			/* translators: 1: minutes, 2: seconds */
			return sprintf( esc_html__( '%1$dm %2$02ds', 'backupease' ), $minutes, $secs );
		}

		/* translators: %d: seconds */
		return sprintf( esc_html__( '%ds', 'backupease' ), $seconds );
	}

	/**
	 * Convert a storage provider slug to a human-readable label.
	 *
	 * @param string $slug Provider slug (e.g. 'local', 'googledrive').
	 *
	 * @return string
	 */
	private function get_storage_label( string $slug ): string {
		$labels = apply_filters( 'backupease_storage_labels', [
			'local'       => __( 'Local Server', 'backupease' ),
			'googledrive' => __( 'Google Drive', 'backupease' ),
		] );

		return $labels[ $slug ] ?? ucfirst( $slug );
	}

	/**
	 * Build the "Trigger" label for the failure email (e.g. "Scheduled &#183; Daily").
	 *
	 * @param string $trigger     'manual' or 'scheduled'.
	 * @param string $schedule_id Schedule id when $trigger is 'scheduled'.
	 *
	 * @return string
	 */
	private function get_trigger_label( string $trigger, string $schedule_id = '' ): string {
		if ( 'scheduled' !== $trigger ) {
			return esc_html__( 'Manual', 'backupease' );
		}

		$schedule  = '' !== $schedule_id ? $this->get_schedule( $schedule_id ) : null;
		$frequency = null !== $schedule ? (string) ( $schedule['frequency'] ?? '' ) : '';
		$name      = null !== $schedule ? trim( (string) ( $schedule['name'] ?? '' ) ) : '';

		if ( '' !== $name ) {
			return esc_html__( 'Scheduled', 'backupease' ) . ' &#183; ' . esc_html( $name );
		}

		$frequency_labels = [
			'twicedaily'  => esc_html__( 'Every 12 hours', 'backupease' ),
			'daily'       => esc_html__( 'Daily', 'backupease' ),
			'weekly'      => esc_html__( 'Weekly', 'backupease' ),
			'fortnightly' => esc_html__( 'Every two weeks', 'backupease' ),
			'monthly'     => esc_html__( 'Monthly', 'backupease' ),
		];

		if ( ! isset( $frequency_labels[ $frequency ] ) ) {
			return esc_html__( 'Scheduled', 'backupease' );
		}

		return esc_html__( 'Scheduled', 'backupease' ) . ' &#183; ' . $frequency_labels[ $frequency ];
	}
}