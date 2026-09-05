<?php
namespace BackupEase\Features;

use BackupEase\BackupEngine;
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
	 * Option holding the destination slugs already reported as broken, so the daily
	 * check emails once per breakage instead of once per day.
	 */
	private const CONNECTION_ALERTS_OPTION = 'backupease_connection_alerts';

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
		// Register custom cron schedules
		add_filter( 'cron_schedules', [ $this, 'register_schedules' ] );

		// Register a cron callback for each saved schedule.
		$this->register_cron_callbacks();

		// Legacy hook still listens (only fires if a stale event survived migration).
		add_action( 'backupease_scheduled_backup', [ $this, 'handle_legacy_scheduled_backup' ] );

		// Send notification + run cleanup after the backup actually completes
		add_action( 'backupease_after_backup_complete', [ $this, 'handle_backup_complete_notification' ], 20, 2 );

		// Send notification for fatal backup failures
		add_action( 'backupease_backup_failed', [ $this, 'handle_backup_failed_notification' ], 20, 2 );

		// Cleanup expired temporary download links
		add_action( 'backupease_cleanup_downloads', [ \BackupEase\FileHandler::get_instance(), 'cleanup_download_links' ] );

		if ( ! wp_next_scheduled( 'backupease_cleanup_downloads' ) ) {
			wp_schedule_event( time(), 'twicedaily', 'backupease_cleanup_downloads' );
		}

		// Daily health check on the storage connections the schedules rely on. Without it a
		// dead connection is only discovered when a backup tries to use it, which on a weekly
		// schedule can be six days after it broke.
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
			$site_name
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

		wp_mail(
			$admin_email,
			$subject,
			$html_body,
			[ 'Content-Type: text/html; charset=UTF-8' ]
		);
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
		// Add weekly schedule if not exists
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = [
				'interval' => WEEK_IN_SECONDS,
				'display'  => esc_html__( 'Once Weekly', 'backupease' ),
			];
		}

		// Add monthly schedule (30 days)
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

		// Make the cron action callable for this id from now on.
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

		$schedules[ $id ] = $entry;
		update_option( self::OPTION_KEY, $schedules );

		// Always re-schedule cron so frequency/time/day/enabled changes take effect.
		wp_clear_scheduled_hook( self::HOOK_PREFIX . $id );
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
		update_option( self::OPTION_KEY, $schedules );

		wp_clear_scheduled_hook( self::HOOK_PREFIX . $id );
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
	 * Run a single schedule by id (cron callback target).
	 *
	 * @param string $id Schedule id.
	 *
	 * @return bool|\WP_Error True when the run was handed to the engine, WP_Error otherwise.
	 */
	public function run_schedule( string $id ) {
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

		\BackupEase\Logger::info( sprintf( 'Scheduled backup triggered: %s (id %s)', $schedule['name'] ?? $id, $id ) );

		$storage_destinations = ! empty( $schedule['storage_destinations'] ) ? (array) $schedule['storage_destinations'] : [ 'local' ];
		$include_db           = ! empty( $schedule['include_db'] );
		$include_files        = ! empty( $schedule['include_files'] );

		// Safety: never run a backup that excludes both content types.
		if ( ! $include_db && ! $include_files ) {
			\BackupEase\Logger::warning( sprintf( 'Schedule "%s" has no content selected - skipping run', $schedule['name'] ?? $id ) );

			return new \WP_Error(
				'schedule_empty',
				__( 'This schedule backs up neither the database nor the files. Edit it and select at least one.', 'backupease' )
			);
		}

		// Pre-flight the destinations before the engine starts. Remote credentials are
		// otherwise only exercised in the upload phase, so a schedule whose only
		// destination has expired dumps the database and builds the whole archive
		// before discovering it has nowhere to put them. Checking here rather than in
		// the AJAX handler puts it on the WP-Cron path too, which is where a dead
		// token is most likely to go unnoticed.
		//
		// Only a run with *no* usable destination left is abandoned. One dead remote used to
		// cancel the whole backup, which meant an expired Google Drive token also threw away
		// the local copy the site would otherwise still have. A backup stored somewhere beats
		// no backup, so a partly usable run continues with the destinations that work and the
		// skipped ones are carried into the state as failures, which puts them in the Backup
		// Log entry, the completion warning and the failure email.
		$preflight            = \BackupEase\Plugin::preflight_destinations( $storage_destinations );
		$usable_destinations  = $preflight['usable'];
		$blocked_destinations = $preflight['blocked'];

		if ( empty( $usable_destinations ) ) {
			$blocked_message = implode( ' ', $blocked_destinations );

			\BackupEase\Logger::error(
				sprintf(
					'SCHEDULED [%s] backup FAILED during destination pre-flight: %s | Schedule: %s | Destinations: %s | Nothing was dumped, archived or uploaded.',
					$id,
					$blocked_message,
					$schedule['name'] ?? $id,
					implode( ', ', $storage_destinations )
				)
			);

			// No backup ever started, so no state file exists and BackupEngine::fail_backup()
			// never runs - the Backup Log table would show nothing at all for this night.
			// Record the failure directly so the run is visible there, not only in the
			// Activity Log.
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

		// Forward per-schedule exclusions (file paths and DB tables) so this run uses
		// the schedule's own exclusion set instead of the global Manual-Backup settings.
		// Always pass the keys so BackupEngine knows to use per-run mode (an empty list
		// still combines with DEFAULT_EXCLUSIONS for safety).
		$options = [
			'exclusions'           => isset( $schedule['excluded_files'] ) ? (array) $schedule['excluded_files'] : [],
			'excluded_tables'      => isset( $schedule['excluded_tables'] ) ? (array) $schedule['excluded_tables'] : [],
			'schedule_id'          => $id,
			'skipped_destinations' => $blocked_destinations,
		];

		$result = $engine->start_backup( $usable_destinations, $include_db, $include_files, 'scheduled', '', $options );

		if ( is_wp_error( $result ) ) {
			\BackupEase\Logger::error( 'Scheduled backup failed to start: ' . $result->get_error_message() );

			// Send failure notification immediately since the backup never started.
			$this->send_failure_notification( $result->get_error_message(), 'scheduled', $id );

			return $result;
		}

		return true;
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

		$valid_frequencies = apply_filters( 'backupease_valid_schedule_frequencies', [ 'daily', 'weekly', 'monthly' ] );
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

		// Per-schedule file exclusions (relative paths). Drop empties and traversal attempts
		// (`..`) and absolute paths. The dump phase ignores unknown / non-existent paths,
		// so we deliberately do NOT verify each path exists at save time.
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
			// Reject absolute paths - exclusions are relative to ABSPATH.
			if ( '/' === substr( $path, 0, 1 ) || preg_match( '#^[A-Za-z]:[\\\\/]#', $path ) ) {
				continue;
			}
			$excluded_files[] = $path;
		}
		$excluded_files = array_values( array_unique( $excluded_files ) );

		// Per-schedule excluded DB tables. Don't intersect against `SHOW TABLES` here -
		// table list might be momentarily stale; the dump phase will silently ignore unknown names.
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

		return [
			'id'                   => '',
			'name'                 => $name,
			'frequency'            => $frequency,
			'time'                 => $time,
			'day_of_week'          => $day_of_week,
			'include_db'           => $include_db,
			'include_files'        => $include_files,
			'storage_destinations' => $storage,
			'retention_count'      => $retention_count,
			'enabled'              => $enabled,
			'excluded_files'       => $excluded_files,
			'excluded_tables'      => $excluded_tables,
			'created_at'           => 0,
		];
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
		$timestamp = $this->calculate_next_run(
			(string) $entry['time'],
			(string) $entry['frequency'],
			isset( $entry['day_of_week'] ) ? (int) $entry['day_of_week'] : null
		);

		wp_schedule_event( $timestamp, (string) $entry['frequency'], self::HOOK_PREFIX . $id );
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
		// Run retention cleanup now that the backup has actually finished
		$cleanup_result = \BackupEase\BackupHistory::cleanup_old_backups();

		// Build a result object that send_notification() can inspect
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

		$this->send_notification( $result, $cleanup_result, $backup_id );
	}

	/**
	 * Calculate next run timestamp based on time string
	 *
	 * @param string $time Time in 24h format (e.g., '02:00')
	 *
	 * @return int Timestamp
	 */
	private function calculate_next_run( string $time, string $frequency = 'daily', ?int $day = null ): int {
		// Parse time string
		$parts = explode( ':', $time );
		$hour  = isset( $parts[0] ) ? intval( $parts[0] ) : 2;
		$min   = isset( $parts[1] ) ? intval( $parts[1] ) : 0;

		// Get current time in WordPress timezone
		$wp_timezone = wp_timezone();
		$now         = new \DateTime( 'now', $wp_timezone );

		// Create target time for today in WordPress timezone
		$target = clone $now;
		$target->setTime( $hour, $min, 0 );

		if ( in_array( $frequency, [ 'weekly', 'monthly' ], true ) && null !== $day ) {
			// Advance to the next occurrence of the chosen day-of-week (0=Sun … 6=Sat)
			$current_dow = (int) $target->format( 'w' );
			$diff        = ( $day - $current_dow + 7 ) % 7;

			// If same day but time has already passed, push to next week
			if ( 0 === $diff && $target <= $now ) {
				$diff = 7;
			}

			$target->modify( "+{$diff} days" );
		} else {
			// Daily (or no day specified): if today's time has passed, schedule for tomorrow
			if ( $target <= $now ) {
				$target->modify( '+1 day' );
			}
		}

		// Return UTC timestamp for wp_schedule_event
		return $target->getTimestamp();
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
		$this->send_failure_notification(
			$error_message,
			(string) ( $state['trigger'] ?? 'manual' ),
			(string) ( $state['schedule_id'] ?? '' )
		);
	}

	/**
	 * Send the full-failure notification email (adaptive light/dark template).
	 *
	 * Kept separate from send_notification()/build_html_email(), which still
	 * handle the success and partial-failure states unchanged.
	 *
	 * @param string $error_message Error message text.
	 * @param string $trigger       'manual' or 'scheduled'.
	 * @param string $schedule_id   Schedule id when $trigger is 'scheduled'.
	 *
	 * @return void
	 */
	private function send_failure_notification( string $error_message, string $trigger, string $schedule_id = '' ): void {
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
			$site_name
		);

		$when = esc_html( wp_date( get_option( 'date_format' ) ) ) . ' &#183; ' . esc_html( wp_date( get_option( 'time_format' ) ) );

		$trigger_label = $this->get_trigger_label( $trigger, $schedule_id );

		$theme = $this->resolve_notification_theme( $admin_email );

		$html_body = $this->build_failure_email_html( $site_name, $domain, $error_message, $when, $trigger_label, $theme );

		wp_mail(
			$admin_email,
			$subject,
			$html_body,
			[ 'Content-Type: text/html; charset=UTF-8' ]
		);
	}

	/**
	 * Resolve which color theme the failure email should render in.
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

		$user = get_user_by( 'email', $email );

		if ( ! $user ) {
			return 'auto';
		}

		$theme = get_user_meta( $user->ID, 'backupease_admin_theme', true );

		return in_array( $theme, [ 'light', 'dark' ], true ) ? $theme : 'auto';
	}

	/**
	 * Send email notification about backup result
	 *
	 * @param mixed      $result         Backup result (WP_Error or success array)
	 * @param array|null $cleanup_result Optional cleanup stats
	 * @param int|null   $backup_id      Optional backup post ID for detailed meta
	 *
	 * @return void
	 */
	private function send_notification( $result, $cleanup_result = null, $backup_id = null ): void {
		$settings = Plugin::get_settings();

		// Check if notifications are enabled
		if ( empty( $settings['schedule_notifications'] ) ) {
			return;
		}

		// If failure-only mode is on, skip successful backups
		if ( ! is_wp_error( $result ) && ! empty( $settings['schedule_notifications_failure_only'] ) ) {
			return;
		}

		$admin_email = ! empty( $settings['schedule_email'] ) ? $settings['schedule_email'] : get_option( 'admin_email' );
		$site_name   = get_option( 'blogname' );

		if ( is_wp_error( $result ) ) {
			$subject = sprintf(
				/* translators: %s: Site name */
				esc_html__( '[%s] Backup Failed', 'backupease' ),
				$site_name
			);

			$details = [
				'error'   => $result->get_error_message(),
				'success' => false,
			];
		} else {
			$has_failures = ! empty( $result['has_failures'] );

			$subject = $has_failures
				? sprintf(
					/* translators: %s: Site name */
					esc_html__( '[%s] Backup Completed (with upload errors)', 'backupease' ),
					$site_name
				)
				: sprintf(
					/* translators: %s: Site name */
					esc_html__( '[%s] Backup Completed', 'backupease' ),
					$site_name
				);

			$details = [ 'success' => true ];

			// Enrich with post meta when a backup record is available
			if ( $backup_id ) {
				$storage_locations   = get_post_meta( $backup_id, '_backupease_storage_locations', true );
				$failed_destinations = get_post_meta( $backup_id, '_backupease_failed_destinations', true );

				$details['started_at']          = get_post_meta( $backup_id, '_backupease_started_at', true );
				$details['completed_at']        = get_post_meta( $backup_id, '_backupease_completed_at', true );
				$details['method']              = get_post_meta( $backup_id, '_backupease_method', true );
				$details['db_size']             = (int) get_post_meta( $backup_id, '_backupease_db_size', true );
				$details['zip_size']            = (int) get_post_meta( $backup_id, '_backupease_zip_size', true );
				$details['storage_locations']   = is_array( $storage_locations ) ? $storage_locations : [];
				$details['failed_destinations'] = is_array( $failed_destinations ) ? $failed_destinations : [];
			}
		}

		$html_body = $this->build_html_email( $site_name, $details, is_array( $cleanup_result ) ? $cleanup_result : [] );

		wp_mail(
			$admin_email,
			$subject,
			$html_body,
			[ 'Content-Type: text/html; charset=UTF-8' ]
		);
	}

	/**
	 * Build an HTML email body for the backup notification.
	 *
	 * @param string $site_name      The site name.
	 * @param array  $details        Backup detail fields.
	 * @param array  $cleanup_result Retention cleanup stats.
	 *
	 * @return string
	 */
	private function build_html_email( string $site_name, array $details, array $cleanup_result ): string {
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

		// Header color: green = success, orange = partial failure, red = failure
		if ( ! $success ) {
			$header_color = '#ef4444';
			$status_label = esc_html__( 'Backup Failed', 'backupease' );
			$status_icon  = '&#10007;';
		} elseif ( $has_failures ) {
			$header_color = '#f59e0b';
			$status_label = esc_html__( 'Backup Completed (with upload errors)', 'backupease' );
			$status_icon  = '&#9888;';
		} else {
			$header_color = '#22c55e';
			$status_label = esc_html__( 'Backup Completed', 'backupease' );
			$status_icon  = '&#10003;';
		}

		// Build details rows
		$rows = '';

		if ( $started_at ) {
			$rows .= $this->email_row(
				esc_html__( 'Started', 'backupease' ),
				esc_html( $started_at )
			);
		}

		if ( $started_at && $completed_at ) {
			$rows .= $this->email_row(
				esc_html__( 'Duration', 'backupease' ),
				esc_html( $this->format_duration( $started_at, $completed_at ) )
			);
		}

		if ( $method ) {
			$method_label = ( 'wpcli' === $method ) ? 'WP-CLI' : 'PHP';
			$rows        .= $this->email_row(
				esc_html__( 'Method', 'backupease' ),
				esc_html( $method_label )
			);
		}

		if ( $db_size > 0 ) {
			$rows .= $this->email_row(
				esc_html__( 'Database', 'backupease' ),
				esc_html( \BackupEase\BackupHistory::format_size( $db_size ) )
			);
		}

		if ( $zip_size > 0 ) {
			$rows .= $this->email_row(
				esc_html__( 'Files ZIP', 'backupease' ),
				esc_html( \BackupEase\BackupHistory::format_size( $zip_size ) )
			);
		}

		if ( ! empty( $storage_locs ) ) {
			$labels = array_map( [ $this, 'get_storage_label' ], $storage_locs );
			$rows  .= $this->email_row(
				esc_html__( 'Stored at', 'backupease' ),
				esc_html( implode( ', ', $labels ) )
			);
		}

		// Partial-failure warning block
		$failure_block = '';
		if ( $has_failures ) {
			$failed_labels  = array_map( [ $this, 'get_storage_label' ], $failed_dests );
			$failure_block  = '<div style="margin:0 0 20px;padding:12px 16px;background:#fff7ed;border-left:4px solid #f59e0b;border-radius:4px;font-size:14px;color:#92400e;">';
			$failure_block .= '<strong>&#9888; ' . esc_html__( 'Upload failed:', 'backupease' ) . '</strong> ';
			$failure_block .= esc_html( implode( ', ', $failed_labels ) );
			$failure_block .= '</div>';
		}

		// Error block (full failure)
		$error_block = '';
		if ( ! $success && $error_message ) {
			$error_block  = '<div style="margin:0 0 20px;padding:12px 16px;background:#fef2f2;border-left:4px solid #ef4444;border-radius:4px;font-size:14px;color:#991b1b;">';
			$error_block .= '<strong>' . esc_html__( 'Error:', 'backupease' ) . '</strong> ';
			$error_block .= esc_html( $error_message );
			$error_block .= '</div>';
		}

		// Retention block
		$retention_block = '';
		if ( ! empty( $cleanup_result['deleted'] ) && $cleanup_result['deleted'] > 0 ) {
			$retention_block  = '<div style="margin:0 0 20px;padding:12px 16px;background:#f0fdf4;border-left:4px solid #22c55e;border-radius:4px;font-size:14px;color:#166534;">';
			$retention_block .= '<strong>' . esc_html__( 'Retention Policy:', 'backupease' ) . '</strong> ';
			$retention_block .= sprintf(
				/* translators: 1: number of deleted backups, 2: number of kept backups */
				esc_html__( 'Deleted %1$d old backup(s), kept %2$d backup(s).', 'backupease' ),
				(int) $cleanup_result['deleted'],
				(int) $cleanup_result['kept']
			);
			$retention_block .= '</div>';
		}

		// Details table (only when there are rows)
		$details_table = '';
		if ( $rows ) {
			$details_table  = '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:0 0 20px;">';
			$details_table .= $rows;
			$details_table .= '</table>';
		}

		$html  = '<!DOCTYPE html>';
		$html .= '<html><head><meta charset="UTF-8" /></head>';
		$html .= '<body style="margin:0;padding:0;background:#f3f4f6;font-family:Arial,sans-serif;">';
		$html .= '<table width="100%" cellpadding="0" cellspacing="0"><tr><td style="padding:32px 16px;">';
		$html .= '<table width="600" cellpadding="0" cellspacing="0" align="center" style="max-width:600px;width:100%;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.1);">';

		// Header bar
		$html .= '<tr><td style="background:#1e293b;padding:20px 28px;">';
		$html .= '<span style="color:#fff;font-size:18px;font-weight:700;">BackupEase</span>';
		$html .= '<span style="color:#94a3b8;font-size:14px;margin-left:8px;">&middot; ' . esc_html( $site_name ) . '</span>';
		$html .= '</td></tr>';

		// Status badge
		$html .= '<tr><td style="background:' . esc_attr( $header_color ) . ';padding:16px 28px;">';
		$html .= '<span style="color:#fff;font-size:16px;font-weight:600;">' . $status_icon . ' ' . $status_label . '</span>';
		$html .= '</td></tr>';

		// Body
		$html .= '<tr><td style="padding:28px;">';
		$html .= $error_block;
		$html .= $failure_block;
		$html .= $details_table;
		$html .= $retention_block;

		// Admin link button
		$html .= '<div style="text-align:center;margin-top:24px;">';
		$html .= '<a href="' . $admin_url . '" style="display:inline-block;padding:12px 28px;background:#1e293b;color:#fff;text-decoration:none;border-radius:6px;font-size:14px;font-weight:600;">';
		$html .= esc_html__( 'View Backups', 'backupease' ) . ' &rarr;';
		$html .= '</a>';
		$html .= '</div>';

		$html .= '</td></tr>';

		// Footer
		$html .= '<tr><td style="padding:16px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;font-size:12px;color:#94a3b8;text-align:center;">';
		$html .= esc_html__( 'Sent by BackupEase', 'backupease' );
		$html .= '</td></tr>';

		$html .= '</table>';
		$html .= '</td></tr></table>';
		$html .= '</body></html>';

		return $html;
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
	 *
	 * @return string
	 */
	private function build_failure_email_html( string $site_name, string $domain, string $error_message, string $when, string $trigger_label, string $theme = 'auto' ): string {
		$admin_url = esc_url( admin_url( 'admin.php?page=' . BACKUPEASE_SLUG ) . '#backup-log' );

		$colors = $this->get_failure_email_palette( 'dark' === $theme ? 'dark' : 'light' );

		$use_media_override = 'auto' === $theme;

		$preheader = sprintf(
			/* translators: %s: Site domain */
			esc_html__( 'A backup for %s failed. Open BackupEase for details.', 'backupease' ),
			esc_html( $domain )
		);

		$color_scheme_meta = $use_media_override ? 'light dark' : $theme;

		$html  = '<!DOCTYPE html>';
		$html .= '<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">';
		$html .= '<head>';
		$html .= '<meta charset="utf-8">';
		$html .= '<meta name="viewport" content="width=device-width, initial-scale=1.0">';
		$html .= '<meta http-equiv="X-UA-Compatible" content="IE=edge">';
		$html .= '<meta name="color-scheme" content="' . esc_attr( $color_scheme_meta ) . '">';
		$html .= '<meta name="supported-color-schemes" content="' . esc_attr( $color_scheme_meta ) . '">';
		$html .= '<title>' . esc_html__( 'Backup Failed', 'backupease' ) . ' &#8212; BackupEase</title>';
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

		// The recipient has an explicit light/dark preference - bake it into the
		// inline styles below and skip the media query so mail clients that
		// ignore prefers-color-scheme (most webmail) still match it.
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
		.be-footer-link { color:' . $dark['footer_link'] . ' !important; }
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

		// Header.
		$html .= '<tr><td class="px be-header-bg be-hr" style="background:' . $colors['header_bg'] . ';padding:22px 30px;border-bottom:1px solid ' . $colors['hr'] . ';">';
		$html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>';
		$html .= '<td width="36" valign="middle" style="width:36px;">';
		$html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="36" height="36" align="center" valign="middle" class="be-badge-bg be-badge-border be-badge-text" style="width:36px;height:36px;background:' . $colors['badge_bg'] . ';border:1px solid ' . $colors['badge_border'] . ';border-radius:9px;font-family:Arial,Helvetica,sans-serif;font-size:18px;font-weight:800;color:' . $colors['badge_text'] . ';line-height:36px;text-align:center;">B</td></tr></table>';
		$html .= '</td>';
		$html .= '<td width="12" style="width:12px;">&nbsp;</td>';
		$html .= '<td valign="middle" class="be-heading" style="font-family:Arial,Helvetica,sans-serif;font-size:17px;font-weight:700;letter-spacing:-.02em;color:' . $colors['heading'] . ';">' . esc_html__( 'BackupEase', 'backupease' ) . ' <span class="be-muted" style="font-family:\'Courier New\',Courier,monospace;font-size:12px;font-weight:400;letter-spacing:.04em;color:' . $colors['muted'] . ';">&nbsp;&#183;&nbsp; ' . esc_html( $site_name ) . '</span></td>';
		$html .= '</tr></table>';
		$html .= '</td></tr>';

		// Body.
		$html .= '<tr><td class="px be-card" style="background:' . $colors['card_bg'] . ';padding:28px 30px 30px;">';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="be-error-bg" style="background:' . $colors['error_bg'] . ';border-radius:10px;">';
		$html .= '<tr><td class="be-error-border be-error-text" style="padding:14px 18px;border-left:3px solid ' . $colors['error_border'] . ';border-top-left-radius:10px;border-bottom-left-radius:10px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:' . $colors['error_text'] . ';"><span class="be-error-label" style="font-weight:700;color:' . $colors['error_label'] . ';">' . esc_html__( 'Error:', 'backupease' ) . '</span> ' . esc_html( $error_message ) . '</td></tr>';
		$html .= '</table>';
		$html .= '<div style="line-height:22px;font-size:22px;">&nbsp;</div>';
		$html .= '<p class="be-paragraph" style="margin:0;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:' . $colors['paragraph'] . ';">' . esc_html__( 'No data was affected. Review the details below, then open BackupEase to retry the backup.', 'backupease' ) . '</p>';
		$html .= '<div style="line-height:20px;font-size:20px;">&nbsp;</div>';

		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
		$html .= $this->failure_email_row( esc_html__( 'Site', 'backupease' ), esc_html( $domain ), true, $colors );
		$html .= $this->failure_email_row( esc_html__( 'When', 'backupease' ), $when, true, $colors );
		$html .= $this->failure_email_row( esc_html__( 'Trigger', 'backupease' ), $trigger_label, true, $colors );
		$html .= $this->failure_email_row( esc_html__( 'Result', 'backupease' ), esc_html__( 'Failed', 'backupease' ), false, $colors );
		$html .= '</table>';
		$html .= '</td></tr>';

		// Footer.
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
		];
	}

	/**
	 * Build a single Site/When/Trigger/Result row for the failure email's details table.
	 *
	 * @param string                $label      Row label (already escaped).
	 * @param string                $value      Row value (already escaped).
	 * @param bool                  $has_border Whether this row shows the divider (all rows except the last).
	 * @param array<string, string> $colors     Palette from get_failure_email_palette().
	 *
	 * @return string
	 */
	private function failure_email_row( string $label, string $value, bool $has_border, array $colors ): string {
		if ( $has_border ) {
			$label_class = 'be-muted be-table-divider';
			$value_class = 'be-table-value be-table-divider';
			$border      = '1px solid ' . $colors['table_divider'];
			$value_color = $colors['table_value'];
		} else {
			$label_class = 'be-muted';
			$value_class = 'be-result-value';
			$border      = '1px solid transparent';
			$value_color = $colors['result_value'];
		}

		return '<tr>'
			. '<td style="padding:9px 0;border-bottom:' . $border . ';font-family:\'Courier New\',Courier,monospace;font-size:11px;letter-spacing:.08em;text-transform:uppercase;color:' . $colors['muted'] . ';white-space:nowrap;" valign="top" class="' . $label_class . '">' . $label . '</td>'
			. '<td style="padding:9px 0;border-bottom:' . $border . ';font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:600;color:' . $value_color . ';text-align:right;" valign="top" align="right" class="' . $value_class . '">' . $value . '</td>'
			. '</tr>';
	}

	/**
	 * Build a single two-column row for the details table.
	 *
	 * @param string $label The row label.
	 * @param string $value The row value (already escaped).
	 *
	 * @return string
	 */
	private function email_row( string $label, string $value ): string {
		return '<tr>'
			. '<td style="padding:8px 12px 8px 0;width:130px;font-size:14px;color:#64748b;vertical-align:top;border-bottom:1px solid #f1f5f9;">' . $label . '</td>'
			. '<td style="padding:8px 0;font-size:14px;color:#1e293b;vertical-align:top;border-bottom:1px solid #f1f5f9;">' . $value . '</td>'
			. '</tr>';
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

		$frequency_labels = [
			'daily'   => esc_html__( 'Daily', 'backupease' ),
			'weekly'  => esc_html__( 'Weekly', 'backupease' ),
			'monthly' => esc_html__( 'Monthly', 'backupease' ),
		];

		if ( ! isset( $frequency_labels[ $frequency ] ) ) {
			return esc_html__( 'Scheduled', 'backupease' );
		}

		return esc_html__( 'Scheduled', 'backupease' ) . ' &#183; ' . $frequency_labels[ $frequency ];
	}
}