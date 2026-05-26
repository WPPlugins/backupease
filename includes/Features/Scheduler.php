<?php
namespace BackupEase\Features;

use BackupEase\BackupEngine;
use BackupEase\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler Feature Class - Singleton Pattern
 * Handles automated backup scheduling via WordPress cron
 */
final class Scheduler {
	private static ?Scheduler $instance = null;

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

		// Register cron callback
		add_action( 'backupease_scheduled_backup', [ $this, 'handle_scheduled_backup' ] );

		// Send notification + run cleanup after the backup actually completes
		add_action( 'backupease_after_backup_complete', [ $this, 'handle_backup_complete_notification' ], 20, 2 );

		// Send notification for fatal backup failures
		add_action( 'backupease_backup_failed', [ $this, 'handle_backup_failed_notification' ], 20, 2 );

		// Cleanup expired temporary download links
		add_action( 'backupease_cleanup_downloads', [ \BackupEase\FileHandler::get_instance(), 'cleanup_download_links' ] );

		if ( ! wp_next_scheduled( 'backupease_cleanup_downloads' ) ) {
			wp_schedule_event( time(), 'twicedaily', 'backupease_cleanup_downloads' );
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

	/**
	 * Schedule a backup
	 *
	 * @param string $frequency Frequency: daily, weekly, monthly
	 * @param string $time      Time of day in 24h format (e.g., '02:00')
	 *
	 * @return bool True on success, false on failure
	 */
	public function schedule_backup( string $frequency = 'daily', string $time = '02:00', ?int $day = null ): bool {
		// Unschedule any existing backup first
		$this->unschedule_backup();

		// Validate frequency — allow Pro/extensions to register additional frequencies
		$valid_frequencies = apply_filters( 'backupease_valid_schedule_frequencies', [ 'daily', 'weekly', 'monthly' ] );
		if ( ! in_array( $frequency, $valid_frequencies, true ) ) {
			return false;
		}

		// Calculate first run timestamp
		$timestamp = $this->calculate_next_run( $time, $frequency, $day );

		// Schedule the event
		$scheduled = wp_schedule_event( $timestamp, $frequency, 'backupease_scheduled_backup' );

		if ( false !== $scheduled ) {
			\BackupEase\Logger::info( sprintf( 'Scheduled backup created: %s at %s', $frequency, $time ) );
		}

		return false !== $scheduled;
	}

	/**
	 * Unschedule all backups
	 *
	 * @return void
	 */
	public function unschedule_backup(): void {
		wp_clear_scheduled_hook( 'backupease_scheduled_backup' );
		\BackupEase\Logger::info( 'Scheduled backup removed' );
	}

	/**
	 * Handle scheduled backup execution
	 *
	 * @return void
	 */
	public function handle_scheduled_backup(): void {
		\BackupEase\Logger::info( 'Scheduled backup triggered' );

		// Get BackupEngine instance
		$engine = BackupEngine::get_instance();

		// Get storage destinations from schedule-specific settings (fall back to global)
		$settings             = Plugin::get_settings();
		$storage_destinations = [];

		$use_local = isset( $settings['schedule_storage_local'] )
			? (bool) $settings['schedule_storage_local']
			: ! empty( $settings['storage_local'] );

		$use_gd = isset( $settings['schedule_storage_googledrive'] )
			? (bool) $settings['schedule_storage_googledrive']
			: ! empty( $settings['storage_googledrive'] );

		if ( $use_local ) {
			$storage_destinations[] = 'local';
		}
		if ( $use_gd ) {
			$storage_destinations[] = 'googledrive';
		}

		// Default to local if no destinations configured
		if ( empty( $storage_destinations ) ) {
			$storage_destinations = [ 'local' ];
		}

		$include_db    = isset( $settings['schedule_include_db'] )    ? (bool) $settings['schedule_include_db']    : true;
		$include_files = isset( $settings['schedule_include_files'] ) ? (bool) $settings['schedule_include_files'] : true;

		// Start backup with configured destinations and content flags.
		// For WP-CLI mode this only launches the background process — the backup
		// has not completed yet. Notification and cleanup are deferred to the
		// backupease_after_backup_complete action (see handle_backup_complete_notification).
		$result = $engine->start_backup( $storage_destinations, $include_db, $include_files, 'scheduled' );

		if ( is_wp_error( $result ) ) {
			\BackupEase\Logger::error( 'Scheduled backup failed to start: ' . $result->get_error_message() );

			// Send failure notification immediately since the backup never started
			$this->send_notification( $result );
		}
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
	 * Get next scheduled backup time
	 *
	 * @return int|false Timestamp of next scheduled backup or false if not scheduled
	 */
	public function get_next_scheduled() {
		return wp_next_scheduled( 'backupease_scheduled_backup' );
	}

	/**
	 * Check if scheduled backups are enabled
	 *
	 * @return bool
	 */
	public function is_scheduled(): bool {
		return false !== $this->get_next_scheduled();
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
		$this->send_notification( new \WP_Error( 'backup_failed', $error_message ) );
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
}
