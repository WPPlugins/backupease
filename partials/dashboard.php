<?php
/**
 * BackupEase Admin Dashboard Template
 *
 * @package BackupEase
 */

use BackupEase\Icons;
use BackupEase\Plugin;
use BackupEase\UiIcons;

defined( 'ABSPATH' ) || exit;

$backupease_settings        = BackupEase\Plugin::get_settings();
$backupease_aggressiveness  = $backupease_settings['aggressiveness'] ?? 'medium';
$backupease_wpcli_available = $backupease_settings['wpcli_enabled'] ?? false;

// A /usr/local/bin/wp hint is meaningless on Windows, where WP-CLI is a .phar run
// through PHP and there is no conventional install directory to point at.
$backupease_is_windows      = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) );
$backupease_wpcli_path_hint = $backupease_is_windows ? 'C:\\wp-cli\\wp-cli.phar' : '/usr/local/bin/wp';

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$backupease_all_db_tables   = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
$backupease_excluded_tables = $backupease_settings['excluded_tables'] ?? [];
$backupease_suggested_exclusions = \BackupEase\Features\Exclusions::get_suggested_exclusions();

// Split tables into available (not excluded) and excluded lists for the shuttle widget UI
$backupease_available_tables     = array_diff( $backupease_all_db_tables, $backupease_excluded_tables );
$backupease_excluded_tables_list = array_filter(
	$backupease_all_db_tables,
	function( $table ) use ( $backupease_excluded_tables ) {
		return in_array( $table, $backupease_excluded_tables, true );
	}
);

$backupease_storage_labels = [
	'local'       => __( 'Local Server', 'backupease' ),
	'googledrive' => __( 'Google Drive', 'backupease' ),
];
$backupease_storage_labels = apply_filters( 'backupease_storage_labels', $backupease_storage_labels );

$backupease_schedule_notify              = $backupease_settings['schedule_notifications'] ?? false;
$backupease_schedule_notify_failure_only = $backupease_settings['schedule_notifications_failure_only'] ?? false;
$backupease_schedule_email               = $backupease_settings['schedule_email'] ?? get_option( 'admin_email' );
$backupease_schedule_email_theme         = $backupease_settings['schedule_email_theme'] ?? 'auto';

// Build list of connected remote (non-local) providers available for on-demand upload
$backupease_available_remote_providers = [];
if ( ! empty( $backupease_settings['google_drive_token'] ) && ! empty( $backupease_settings['google_drive_refresh'] ) ) {
	$backupease_available_remote_providers[] = 'googledrive';
}
$backupease_available_remote_providers = apply_filters( 'backupease_available_remote_providers', $backupease_available_remote_providers );
?>

<?php
// Render the resolved theme onto the app root before first paint so there is no
// flash of the wrong theme. 'auto' prints an empty attribute and is resolved
// client-side from localStorage / prefers-color-scheme by BackupEase.js.
$backupease_theme      = BackupEase\Plugin::get_admin_theme();
$backupease_theme_attr = ( 'auto' === $backupease_theme ) ? '' : $backupease_theme;
?>
<div class="wrap backupease-dashboard plugin-wrap backupease-admin-page pwp-app" data-theme="<?php echo esc_attr( $backupease_theme_attr ); ?>">
    <div class="backupease-admin-notices">
        <div class="wp-header-end"></div>
        <?php BackupEase\Features\ReviewRequest::maybe_show_notice(); ?>
	<?php
	// Warn when a schedule has stopped producing backups (for example WP-Cron is off).
	// Switchable in Settings.
	$backupease_missed_schedules = BackupEase\Features\Scheduler::is_missed_notice_enabled()
		? BackupEase\Features\Scheduler::get_instance()->get_missed_schedules()
		: [];
	if ( ! empty( $backupease_missed_schedules ) ) {
		?>
        <div class="notice notice-warning below-h2">
            <p><strong><?php esc_html_e( 'A scheduled backup was missed', 'backupease' ); ?></strong></p>
            <ul>
				<?php foreach ( $backupease_missed_schedules as $backupease_missed ) { ?>
                    <li>
						<?php
						echo esc_html(
							! empty( $backupease_missed['late'] )
								/* translators: %s: schedule name */
								? sprintf( __( '%s: its last backup ran late. Check that WP-Cron is running on time.', 'backupease' ), $backupease_missed['name'] )
							: ( $backupease_missed['last'] > 0
								/* translators: 1: schedule name, 2: how long ago the last good backup was, e.g. "3 days" */
								? sprintf( __( '%1$s: the last successful backup was %2$s ago.', 'backupease' ), $backupease_missed['name'], human_time_diff( $backupease_missed['last'] ) )
								/* translators: %s: schedule name */
								: sprintf( __( '%s: no successful backup yet and it is overdue.', 'backupease' ), $backupease_missed['name'] ) )
						);
						?>
                    </li>
				<?php } ?>
            </ul>
            <p><?php esc_html_e( 'This can mean WP-Cron is turned off or blocked on this site, or that the backups are failing: check the Backup Log. Run the schedule now from the Scheduled Backups tab, or set up a real server cron job. You can turn this notice off in Settings.', 'backupease' ); ?></p>
        </div>
		<?php
	}

	$backupease_gd_auth_error = $backupease_settings['google_drive_auth_error'] ?? '';
	if ( ! empty( $backupease_gd_auth_error ) ) {
		?>
        <div class="notice notice-error is-dismissible persistent-error below-h2">
            <p>
                <strong><?php esc_html_e( 'Google Drive Authentication Error', 'backupease' ); ?></strong>
            </p>
            <p><?php echo esc_html( $backupease_gd_auth_error ); ?></p>
            <p>
				<?php esc_html_e( 'To fix this, go to the Settings tab → Storage and click "Reconnect Google Drive". If the problem persists, verify the following:', 'backupease' ); ?>
            </p>
            <ol>
                <li><?php esc_html_e( 'The Authorized redirect URI in your Google Cloud Console OAuth client matches the value shown in the Settings tab.', 'backupease' ); ?></li>
                <li><?php esc_html_e( 'Your Google account has not revoked access to the app (check Google Account → Security → Third-party apps with account access).', 'backupease' ); ?></li>
                <li><?php esc_html_e( 'The Client ID and Client Secret saved in Settings are still valid and have not been regenerated in Google Cloud Console.', 'backupease' ); ?></li>
            </ol>
        </div>
	<?php } ?>
	
	<?php
	// Display Google OAuth success message — shown exactly once via transient (not URL param)
	// so refreshing the page does not re-display it.
	if ( get_transient( 'backupease_oauth_success_' . get_current_user_id() ) ) {
		delete_transient( 'backupease_oauth_success_' . get_current_user_id() );
		?>
        <div class="notice notice-success is-dismissible below-h2">
            <p>
                <strong><?php esc_html_e( 'Successfully connected to Google Drive!', 'backupease' ); ?></strong>
				<?php esc_html_e( 'You can now use Google Drive as your backup storage provider.', 'backupease' ); ?>
            </p>
        </div>
	<?php } ?>

	<?php
	// An upload failed after every automatic restart while nobody watched its
	// card. Shown once; the progress poll clears it when the card shows the tip.
	$backupease_upload_hint_key      = 'backupease_upload_hint_' . get_current_user_id();
	$backupease_upload_hint_provider = get_transient( $backupease_upload_hint_key );
	$backupease_upload_hint          = '';
	if ( false !== $backupease_upload_hint_provider ) {
		delete_transient( $backupease_upload_hint_key );
		$backupease_upload_hint = BackupEase\Plugin::upload_aggressiveness_hint();
	}
	if ( '' !== $backupease_upload_hint ) {
		$backupease_upload_hint_label = $backupease_storage_labels[ $backupease_upload_hint_provider ] ?? ucfirst( (string) $backupease_upload_hint_provider );
		?>
        <div class="notice notice-warning is-dismissible below-h2">
            <p>
                <strong>
					<?php
					/* translators: %s: storage provider name, e.g. OneDrive */
					echo esc_html( sprintf( __( 'An upload to %s kept stopping and did not finish.', 'backupease' ), $backupease_upload_hint_label ) );
					?>
                </strong>
				<?php echo esc_html( $backupease_upload_hint ); ?>
            </p>
        </div>
	<?php } ?>

	<?php
	if ( isset( $_GET['google_oauth_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect param from nonce-verified OAuth callback
		$backupease_oauth_error_raw = sanitize_text_field( urldecode( wp_unslash( $_GET['google_oauth_error'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Display-only redirect param from nonce-verified OAuth callback; value is sanitize_text_field()'d above and esc_html()'d at line 119, but PHPCS cannot trace through urldecode().
		$backupease_oauth_code = isset( $_GET['google_oauth_code'] ) ? sanitize_key( wp_unslash( $_GET['google_oauth_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect param from nonce-verified OAuth callback
		?>
        <div class="notice notice-error is-dismissible below-h2">
            <p>
                <strong><?php esc_html_e( 'Google Drive Connection Failed', 'backupease' ); ?></strong><br/>
				<?php echo esc_html( $backupease_oauth_error_raw ); ?>
            </p>
			<?php if ( 'state' === $backupease_oauth_code ) { ?>
                <p>
                    <strong><?php esc_html_e( 'How to fix:', 'backupease' ); ?></strong>
					<?php esc_html_e( 'The connection request timed out or the page was refreshed mid-flow. Return to the Settings tab, click "Connect to Google Drive" again and complete the Google authorization within 10 minutes without refreshing the page.', 'backupease' ); ?>
                </p>
			<?php } elseif ( 'permissions' === $backupease_oauth_code ) { ?>
                <p>
                    <strong><?php esc_html_e( 'How to fix:', 'backupease' ); ?></strong>
					<?php esc_html_e( 'Your WordPress login session could not be verified during the Google redirect. Please log out, log back in to WordPress as an Administrator, then return to the Settings tab and reconnect Google Drive.', 'backupease' ); ?>
                </p>
			<?php } elseif ( false !== strpos( $backupease_oauth_error_raw, 'redirect_uri_mismatch' ) || false !== strpos( $backupease_oauth_error_raw, 'redirect URI' ) ) { ?>
                <p>
                    <strong><?php esc_html_e( 'How to fix:', 'backupease' ); ?></strong>
					<?php esc_html_e( 'The redirect URI registered in Google Cloud Console does not match the one used by this plugin. Copy the Authorized redirect URI shown in the Settings tab below, then go to Google Cloud Console → APIs & Services → Credentials → your OAuth 2.0 Client ID → Authorized redirect URIs and replace the old value with it. Save and retry.', 'backupease' ); ?>
                </p>
			<?php } elseif ( false !== strpos( $backupease_oauth_error_raw, 'expired' ) || false !== strpos( $backupease_oauth_error_raw, 'revoked' ) ) { ?>
                <p>
                    <strong><?php esc_html_e( 'How to fix:', 'backupease' ); ?></strong>
					<?php esc_html_e( 'Your authorization has been revoked. This typically happens after changing your Google password or manually revoking app access. Click "Reconnect Google Drive" in the Settings tab to re-authorize. If the error reappears, go to Google Account → Security → Third-party apps with account access, remove the old BackupEase entry, then reconnect.', 'backupease' ); ?>
                </p>
			<?php } else { ?>
                <p>
                    <strong><?php esc_html_e( 'How to fix:', 'backupease' ); ?></strong>
					<?php esc_html_e( 'Return to the Settings tab and click "Connect to Google Drive" to try again. If the error persists, verify your Client ID, Client Secret, and the Authorized redirect URI are correctly configured in Google Cloud Console.', 'backupease' ); ?>
                </p>
			<?php } ?>
        </div>
	<?php } ?>
    </div>

    <div class="backupease-header pwp-header">
        <div class="backupease-header-content">
            <div class="backupease-logo pwp-brand">
                <img src="<?php echo esc_url( BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png?ver=' . \BackupEase\Plugin::asset_version( 'assets/img/backupease-logo.png' ) ); ?>" alt="<?php echo esc_attr( BACKUPEASE_NAME ); ?>"/>
                <h1><?php echo esc_html( BACKUPEASE_NAME ); ?></h1>
                <span class="backupease-version pwp-version">v<?php echo esc_html( BACKUPEASE_VERSION ); ?></span>
            </div>
            <div class="backupease-header-actions pwp-header-actions">
                <button type="button" class="backupease-theme-toggle" id="backupease-theme-toggle" aria-label="<?php esc_attr_e( 'Toggle light / dark theme', 'backupease' ); ?>" title="<?php esc_attr_e( 'Toggle light / dark theme', 'backupease' ); ?>">
                    <svg class="be-theme-icon be-theme-icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <circle cx="12" cy="12" r="4"/>
                        <line x1="12" y1="2" x2="12" y2="5"/>
                        <line x1="12" y1="19" x2="12" y2="22"/>
                        <line x1="2" y1="12" x2="5" y2="12"/>
                        <line x1="19" y1="12" x2="22" y2="12"/>
                        <line x1="4.9" y1="4.9" x2="7" y2="7"/>
                        <line x1="17" y1="17" x2="19.1" y2="19.1"/>
                        <line x1="4.9" y1="19.1" x2="7" y2="17"/>
                        <line x1="17" y1="7" x2="19.1" y2="4.9"/>
                    </svg>
                    <svg class="be-theme-icon be-theme-icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                    </svg>
                </button>
				<?php if ( $backupease_wpcli_available ) { ?>
                    <span class="pwp-badge pwp-badge-success wpcli-badge wpcli-badge-on">
						<span class="badge-wpcli-dot" aria-hidden="true"></span>
						<?php esc_html_e( 'WP-CLI Enabled', 'backupease' ); ?>
					</span>
				<?php } else { ?>
                    <span class="pwp-badge wpcli-badge wpcli-badge-off">
						<?php esc_html_e( 'PHP Backup Runner', 'backupease' ); ?>
					</span>
                    <button type="button" class="pwp-badge backupease-redetect-btn" id="redetect-wpcli-btn">
						<?php esc_html_e( 'Re-detect WP-CLI', 'backupease' ); ?>
                    </button>
				<?php } ?>
            </div>
        </div>
    </div>


    <div class="backupease-tabs plugin-tabs-wrap">
        <nav class="backupease-tabs-nav pwp-tabs">
            <a href="#dashboard" class="backupease-tab-link pwp-tab active" data-tab="dashboard">
				<?php echo wp_kses( (string) file_get_contents( BACKUPEASE_DIR . 'assets/img/icon-dashboard.svg' ), Icons::get_allowed_svg_tags() ); ?>
				<?php esc_html_e( 'Dashboard', 'backupease' ); ?>
            </a>
            <a href="#manual-backup" class="backupease-tab-link pwp-tab" data-tab="manual-backup">
				<?php echo wp_kses( (string) file_get_contents( BACKUPEASE_DIR . 'assets/img/icon-manual-backup.svg' ), Icons::get_allowed_svg_tags() ); ?>
				<?php esc_html_e( 'Manual Backup', 'backupease' ); ?>
            </a>
            <a href="#scheduled-backups" class="backupease-tab-link pwp-tab" data-tab="scheduled-backups">
				<?php echo wp_kses( (string) file_get_contents( BACKUPEASE_DIR . 'assets/img/icon-scheduled-backups.svg' ), Icons::get_allowed_svg_tags() ); ?>
				<?php esc_html_e( 'Scheduled Backups', 'backupease' ); ?>
            </a>
            <a href="#restore" class="backupease-tab-link pwp-tab" data-tab="restore">
				<?php UiIcons::render( 'restore' ); ?>
				<?php esc_html_e( 'Restore', 'backupease' ); ?>
            </a>
            <a href="#backup-log" class="backupease-tab-link pwp-tab" data-tab="backup-log">
				<?php echo wp_kses( (string) file_get_contents( BACKUPEASE_DIR . 'assets/img/icon-backup-log.svg' ), Icons::get_allowed_svg_tags() ); ?>
				<?php esc_html_e( 'Backup Log', 'backupease' ); ?>
            </a>
			<?php do_action( 'backupease_tabs_nav' ); ?>
            <a href="#license" class="backupease-tab-link pwp-tab" data-tab="license">
				<?php UiIcons::render( 'license' ); ?>
				<?php esc_html_e( 'License', 'backupease' ); ?>
            </a>
            <a href="#settings" class="backupease-tab-link pwp-tab" data-tab="settings">
				<?php echo wp_kses( (string) file_get_contents( BACKUPEASE_DIR . 'assets/img/icon-settings.svg' ), Icons::get_allowed_svg_tags() ); ?>
				<?php esc_html_e( 'Settings', 'backupease' ); ?>
            </a>
        </nav>

        <div class="backupease-tabs-content">
            <!-- Dashboard Tab -->
            <div id="dashboard" class="pwp-tab-content active">
                <!-- Backup In Progress Indicator -->
                <div id="dashboard-progress" class="progress-wrap" style="display: none;">
                    <div class="progress-label">
                        <span class="dashboard-progress-start">
                            <span id="dashboard-progress-status"><?php esc_html_e( 'Running backup...', 'backupease' ); ?></span>
                            <span id="dashboard-progress-badge-scheduled" class="backupease-trigger-badge pwp-pill pwp-pill-citron backupease-trigger-scheduled" style="display: none;">
                                <?php UiIcons::render( 'schedule' ); ?>
                                <?php esc_html_e( 'Scheduled', 'backupease' ); ?>
                            </span>
                            <span id="dashboard-progress-badge-manual" class="backupease-trigger-badge pwp-pill pwp-pill-moss backupease-trigger-manual" style="display: none;">
                                <?php UiIcons::render( 'play' ); ?>
                                <?php esc_html_e( 'Manual', 'backupease' ); ?>
                            </span>
                        </span>
                        <div class="progress-label-end">
                            <span id="dashboard-progress-percentage" class="pct">0%</span>
                            <button type="button" id="dashboard-progress-cancel-btn" class="pwp-btn-sm be-cancel-btn">
                                <?php UiIcons::render( 'x' ); ?>
                                <?php esc_html_e( 'Cancel', 'backupease' ); ?>
                            </button>
                            <button type="button" id="dashboard-progress-view-btn" class="pwp-btn-sm">
                                <?php esc_html_e( 'View', 'backupease' ); ?>
                            </button>
                        </div>
                    </div>
                    <div class="progress-bar-track" id="dashboard-progress-track">
                        <div class="progress-bar-fill" id="dashboard-progress-fill" style="width: 0%;"></div>
                    </div>
                    <div class="progress-log" id="dashboard-progress-log"></div>
                </div>

                <div class="backupease-section">
                    <div class="backupease-grid overview-grid">
						<?php
						$backupease_last_backups = \BackupEase\BackupHistory::get_recent_backups( 1 );
						$backupease_last_backup  = ! empty( $backupease_last_backups ) ? $backupease_last_backups[0] : null;
						?>

                        <!-- Last Backup -->
                        <div class="backupease-card overview-card">
                            <div class="card-label">
								<?php UiIcons::render( 'clock' ); ?>
								<?php esc_html_e( 'Last Backup', 'backupease' ); ?>
                            </div>
                            <div class="card-value large-date">
								<?php if ( $backupease_last_backup && ! empty( $backupease_last_backup['completed_at'] ) ) { ?>
									<?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $backupease_last_backup['completed_at'] ) ) ); ?><br/>
									<?php echo esc_html( date_i18n( get_option( 'time_format' ), strtotime( $backupease_last_backup['completed_at'] ) ) ); ?>
								<?php } else { ?>
									<?php esc_html_e( 'Never', 'backupease' ); ?>
								<?php } ?>
                            </div>
							<?php if ( $backupease_last_backup ) { ?>
								<?php if ( 'complete' === $backupease_last_backup['status'] && ! empty( $backupease_last_backup['failed_destinations'] ) ) { ?>
                                    <div class="card-status-err"><?php esc_html_e( 'Completed with upload errors', 'backupease' ); ?></div>
								<?php } elseif ( 'complete' === $backupease_last_backup['status'] ) { ?>
                                    <div class="card-status-ok"><?php esc_html_e( 'Completed successfully', 'backupease' ); ?></div>
								<?php } else { ?>
                                    <div class="card-status-err"><?php esc_html_e( 'Failed', 'backupease' ); ?></div>
								<?php } ?>
							<?php } else { ?>
                                <div class="card-sub"><?php esc_html_e( 'No backups have been created yet', 'backupease' ); ?></div>
							<?php } ?>
                        </div>

                        <!-- Database Size -->
                        <div class="backupease-card overview-card">
                            <div class="card-label">
								<?php UiIcons::render( 'database' ); ?>
								<?php esc_html_e( 'Database Size', 'backupease' ); ?>
                            </div>
                            <div class="card-value" id="database-size">
                                <span class="spinner is-active" style="float: none; margin: 0;"></span>
								<?php esc_html_e( 'Calculating...', 'backupease' ); ?>
                            </div>
                            <div class="card-sub"><?php esc_html_e( 'Current database size', 'backupease' ); ?></div>
                        </div>

                        <!-- Files Size -->
                        <div class="backupease-card overview-card">
                            <div class="card-label">
								<?php UiIcons::render( 'files' ); ?>
								<?php esc_html_e( 'Files Size', 'backupease' ); ?>
                            </div>
                            <div class="card-value" id="files-size">
                                <span class="spinner is-active" style="float: none; margin: 0;"></span>
								<?php esc_html_e( 'Calculating...', 'backupease' ); ?>
                            </div>
                            <div class="card-sub"><?php esc_html_e( 'WordPress files size', 'backupease' ); ?></div>
                            <div class="card-actions">
                                <button type="button" id="recalculate-sizes-btn" class="pwp-btn-sm">
									<?php UiIcons::render( 'refresh' ); ?>
									<?php esc_html_e( 'Recalculate', 'backupease' ); ?>
                                </button>
                            </div>
                        </div>

                        <!-- Storage -->
                        <div class="backupease-card overview-card">
                            <div class="card-label">
								<?php UiIcons::render( 'cloud' ); ?>
								<?php esc_html_e( 'Storage', 'backupease' ); ?>
                            </div>
							<?php
							$backupease_active_destinations = [];
							if ( ! empty( $backupease_settings['storage_local'] ) ) {
								$backupease_active_destinations[] = [
									'icon'  => \BackupEase\Icons::get( 'local' ),
									'label' => __( 'Local Server', 'backupease' ),
								];
							}
							if ( ! empty( $backupease_settings['storage_googledrive'] ) ) {
								$backupease_active_destinations[] = [
									'icon'  => \BackupEase\Icons::get( 'google-drive' ),
									'label' => __( 'Google Drive', 'backupease' ),
								];
							}
							if ( empty( $backupease_active_destinations ) ) {
								$backupease_active_destinations[] = [
									'icon'  => \BackupEase\Icons::get( 'local' ),
									'label' => __( 'Local Server', 'backupease' ),
								];
							}
							$backupease_active_destinations = apply_filters( 'backupease_active_storage_destinations', $backupease_active_destinations, $backupease_settings );
							foreach ( $backupease_active_destinations as $backupease_dest ) {
								if ( is_array( $backupease_dest ) ) {
									echo '<div class="storage-badge">';
									echo wp_kses( (string) ( $backupease_dest['icon'] ?? '' ), Icons::get_allowed_svg_tags() );
									echo esc_html( $backupease_dest['label'] );
									echo '</div>';
								} else {
									// Legacy string format from third-party filters.
									echo '<div class="storage-badge">' . wp_kses_post( (string) $backupease_dest ) . '</div>';
								}
							}
							?>
                            <div class="card-sub"><?php esc_html_e( 'Configured storage destinations', 'backupease' ); ?></div>
                        </div>
                    </div>

                </div>

                <div class="backupease-section">
                    <div class="backupease-card">
                        <div class="pwp-table-header">
                            <div class="pwp-section-title">
								<?php UiIcons::render( 'clock' ); ?>
								<?php esc_html_e( 'Recent Backups', 'backupease' ); ?>
                            </div>
                            <div class="per-page-ctrl">
								<?php esc_html_e( 'Per page:', 'backupease' ); ?>
                                <select id="backups-per-page-select" class="per-page-select">
                                    <option value="10">10</option>
                                    <option value="20">20</option>
                                    <option value="50">50</option>
                                </select>
                            </div>
                        </div>
                        <div class="backupease-card-body" id="backupease-recent-backups-container">
							<?php
							$backupease_per_page    = 10;
							$backupease_total       = \BackupEase\BackupHistory::get_backup_count();
							$backupease_total_pages = (int) ceil( $backupease_total / $backupease_per_page );
							$backupease_backups     = \BackupEase\BackupHistory::get_recent_backups( $backupease_per_page, 1 );
							
							if ( empty( $backupease_backups ) ) {
								?>
                                <p class="backupease-empty-state empty-tab">
                                    <span class="empty-icon"><?php UiIcons::render( 'info' ); ?></span>
									<?php esc_html_e( 'No backups found. Create your first backup from the Manual Backup tab.', 'backupease' ); ?>
                                </p>
							<?php } else { ?>
                                <div class="backupease-bulk-bar" style="margin:0 0 8px;">
                                    <button type="button" class="button button-secondary button-small backupease-delete-selected" disabled>
										<?php esc_html_e( 'Delete selected', 'backupease' ); ?>
                                        <span class="backupease-selected-count"></span>
                                    </button>
                                </div>
                                <div class="pwp-table-wrap" style="overflow-x:auto;">
                                    <table class="pwp-data-table backupease-backups-table">
                                        <thead>
                                        <tr>
                                            <th class="pwp-check-col" style="width:32px;">
                                                <input type="checkbox" class="backupease-select-all" aria-label="<?php esc_attr_e( 'Select all backups on this page', 'backupease' ); ?>" />
                                            </th>
                                            <th class="col-datetime"><?php esc_html_e( 'Date & Time', 'backupease' ); ?></th>
                                            <th class="col-files"><?php esc_html_e( 'Files', 'backupease' ); ?></th>
                                            <th class="col-size"><?php esc_html_e( 'Size', 'backupease' ); ?></th>
                                            <th class="col-method"><?php esc_html_e( 'Method', 'backupease' ); ?></th>
                                            <th class="col-type"><?php esc_html_e( 'Type', 'backupease' ); ?></th>
                                            <th class="col-storage"><?php esc_html_e( 'Storage', 'backupease' ); ?></th>
                                            <th class="col-actions"><?php esc_html_e( 'Actions', 'backupease' ); ?></th>
                                        </tr>
                                        </thead>
                                        <tbody>
										<?php
										foreach ( $backupease_backups as $backupease_backup ) {
											$backupease_storage_locations = $backupease_backup['storage_locations'] ?? [ 'local' ];

											// A backup whose local copy has been reclaimed by retention still exists
											// on its remote destination, so the row must describe the Drive copy
											// rather than render blank. This mirrors partials/recent-backups-table.php,
											// which replaces this markup on every refresh.
											$backupease_drive_db_id  = $backupease_backup['googledrive_db_file_id'] ?? '';
											$backupease_drive_zip_id = $backupease_backup['googledrive_zip_file_id'] ?? '';
											// An add-on destination (S3, for one) can also hand the browser a direct link.
											$backupease_remote_db_provider  = \BackupEase\Restore\RestorePoints::direct_download_provider( $backupease_backup, 'db' );
											$backupease_remote_zip_provider = \BackupEase\Restore\RestorePoints::direct_download_provider( $backupease_backup, 'zip' );
											$backupease_has_db              = $backupease_backup['db_exists'] || '' !== $backupease_drive_db_id || '' !== $backupease_remote_db_provider;
											$backupease_has_zip             = $backupease_backup['zip_exists'] || '' !== $backupease_drive_zip_id || '' !== $backupease_remote_zip_provider;
											?>
                                            <tr>
                                                <td class="pwp-check-col">
                                                    <input type="checkbox" class="backupease-select-row" value="<?php echo esc_attr( $backupease_backup['id'] ); ?>" aria-label="<?php esc_attr_e( 'Select this backup', 'backupease' ); ?>" />
                                                </td>
                                                <td>
                                                    <div class="cell-datetime">
                                                        <div class="date"><?php echo esc_html( ! empty( $backupease_backup['completed_at'] ) ? date_i18n( get_option( 'date_format' ), strtotime( $backupease_backup['completed_at'] ) ) : '-' ); ?></div>
                                                        <div class="time"><?php echo esc_html( ! empty( $backupease_backup['completed_at'] ) ? date_i18n( get_option( 'time_format' ), strtotime( $backupease_backup['completed_at'] ) ) : '' ); ?></div>
                                                    </div>
													<?php $backupease_is_imported = \BackupEase\Restore\ForeignBackup::TRIGGER === ( $backupease_backup['trigger'] ?? '' ); ?>
                                                    <div class="backup-label-edit" data-backup-id="<?php echo esc_attr( $backupease_backup['id'] ); ?>" data-label="<?php echo esc_attr( $backupease_backup['label'] ?? '' ); ?>" data-imported="<?php echo esc_attr( $backupease_is_imported ? '1' : '0' ); ?>">
													<?php if ( ! empty( $backupease_backup['label'] ) && $backupease_is_imported ) { ?>
                                                        <div class="backupease-point-source"><?php echo esc_html( $backupease_backup['label'] ); ?></div>
													<?php } elseif ( ! empty( $backupease_backup['label'] ) ) { ?>
                                                        <div class="backup-label-badge"><?php echo esc_html( $backupease_backup['label'] ); ?></div>
													<?php } ?>
                                                        <button type="button" class="backup-label-edit-btn" title="<?php esc_attr_e( 'Edit label', 'backupease' ); ?>" aria-label="<?php esc_attr_e( 'Edit label', 'backupease' ); ?>"><span class="dashicons dashicons-edit"></span></button>
                                                    </div>
                                                </td>
                                                <td class="file-icons">
                                                    <div class="file-icons-inner">
														<?php if ( $backupease_has_db ) { ?>
                                                            <div class="file-icon-btn" title="<?php esc_attr_e( 'Database', 'backupease' ); ?>"><?php UiIcons::render( 'database' ); ?></div>
														<?php } ?>
														<?php if ( $backupease_has_zip ) { ?>
                                                            <div class="file-icon-btn" title="<?php esc_attr_e( 'Files', 'backupease' ); ?>"><?php UiIcons::render( 'archive' ); ?></div>
														<?php } ?>
                                                    </div>
                                                </td>
                                                <td class="cell-size">
													<?php if ( $backupease_has_db ) { ?>
                                                        <div class="size-row"><?php UiIcons::render( 'database' ); ?><?php echo esc_html( \BackupEase\BackupHistory::format_size( (int) ( $backupease_backup['db_size'] ?? 0 ) ) ); ?></div>
													<?php } ?>
													<?php if ( $backupease_has_zip ) { ?>
                                                        <div class="size-row"><?php UiIcons::render( 'archive' ); ?><?php echo esc_html( \BackupEase\BackupHistory::format_size( (int) ( $backupease_backup['zip_size'] ?? 0 ) ) ); ?></div>
													<?php } ?>
                                                </td>
                                                <td>
											<span class="backupease-method-badge pwp-pill pwp-pill-citron backupease-method-<?php echo esc_attr( $backupease_backup['method'] ); ?>">
												<?php echo esc_html( strtoupper( $backupease_backup['method'] ?? 'PHP' ) ); ?>
											</span>
                                                </td>
                                                <td>
													<?php if ( \BackupEase\Features\UpdatePrompt::TRIGGER === ( $backupease_backup['trigger'] ?? '' ) ) { ?>
                                                        <span class="backupease-trigger-badge pwp-pill pwp-pill-muted backupease-trigger-pre-update">
														<?php UiIcons::render( 'restore' ); ?>
														<?php esc_html_e( 'Before update', 'backupease' ); ?>
													</span>
													<?php } elseif ( 'scheduled' === ( $backupease_backup['trigger'] ?? 'manual' ) ) { ?>
                                                        <span class="backupease-trigger-badge pwp-pill pwp-pill-citron backupease-trigger-scheduled">
													<?php UiIcons::render( 'schedule' ); ?>
													<?php esc_html_e( 'Scheduled', 'backupease' ); ?>
												</span>
													<?php } else { ?>
                                                        <span class="backupease-trigger-badge pwp-pill pwp-pill-moss backupease-trigger-manual">
													<?php UiIcons::render( 'play' ); ?>
													<?php esc_html_e( 'Manual', 'backupease' ); ?>
												</span>
													<?php } ?>
                                                </td>
                                                <td>
                                                    <div class="backupease-storage-locations">
														<?php foreach ( $backupease_storage_locations as $backupease_location ) { ?>
															<?php
															$backupease_loc_label     = $backupease_storage_labels[ $backupease_location ] ?? ucfirst( $backupease_location );
															$backupease_loc_slug      = sanitize_html_class( $backupease_location );
															$backupease_loc_icon      = \BackupEase\Icons::get( $backupease_location );
															$backupease_loc_icon_html = '' !== $backupease_loc_icon ? $backupease_loc_icon : UiIcons::get( 'cloud' );
															/* translators: %s: storage location label (e.g. "Local Server", "Google Drive") */
															$backupease_loc_delete = sprintf( __( 'Delete this backup from %s', 'backupease' ), $backupease_loc_label );
															echo '<span class="pwp-pill pwp-pill-muted backupease-storage-badge backupease-storage-' . esc_attr( $backupease_loc_slug ) . '">';
															echo wp_kses( $backupease_loc_icon_html, Icons::get_allowed_svg_tags() );
															echo esc_html( $backupease_loc_label );
															echo '<button type="button" class="backupease-storage-remove backupease-delete-from-provider"';
															echo ' data-backup-id="' . esc_attr( $backupease_backup['id'] ) . '"';
															echo ' data-provider="' . esc_attr( $backupease_location ) . '"';
															echo ' title="' . esc_attr( $backupease_loc_delete ) . '"';
															echo ' aria-label="' . esc_attr( $backupease_loc_delete ) . '">';
															UiIcons::render( 'x' );
															echo '</button>';
															echo '</span>';
															?>
														<?php } ?>
														<?php
														// Same as partials/recent-backups-table.php: a failed destination and why.
														$backupease_failed_reasons = \BackupEase\Features\Scheduler::get_failure_reasons( (int) $backupease_backup['id'] );
														foreach ( array_diff( (array) ( $backupease_backup['failed_destinations'] ?? [] ), $backupease_storage_locations ) as $backupease_failed_location ) {
															$backupease_failed_label = $backupease_storage_labels[ $backupease_failed_location ] ?? ucfirst( (string) $backupease_failed_location );
															echo '<span class="pwp-pill pwp-pill-warn backupease-storage-badge backupease-storage-failed">';
															UiIcons::render( 'x' );
															/* translators: %s: storage location label (e.g. "FTP") */
															echo esc_html( sprintf( __( '%s: upload failed', 'backupease' ), $backupease_failed_label ) );
															echo '</span>';
															if ( ! empty( $backupease_failed_reasons[ $backupease_failed_location ] ) ) {
																echo '<div class="backupease-upload-error">' . esc_html( $backupease_failed_reasons[ $backupease_failed_location ] ) . '</div>';
															}
														}
														?>
                                                    </div>
                                                </td>
                                                <td class="backupease-backup-actions">
                                                    <div class="pwp-action-group">
														<?php if ( $backupease_has_db || $backupease_has_zip ) { ?>
                                                            <div class="pwp-menu">
                                                                <button type="button" class="pwp-act-btn pwp-menu-toggle" aria-haspopup="true" aria-expanded="false">
																	<?php UiIcons::render( 'download' ); ?>
																	<?php esc_html_e( 'Download', 'backupease' ); ?>
																	<?php UiIcons::render( 'chevron-d', 'pwp-menu-caret' ); ?>
                                                                </button>
                                                                <div class="pwp-menu-panel" role="menu" hidden>
																	<?php if ( $backupease_backup['db_exists'] || '' !== $backupease_remote_db_provider ) { ?>
                                                                        <a role="menuitem" class="pwp-menu-item backupease-download-db" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backupease_backup['id'] . '&file_type=db' ), 'download_backup', 'security' ) ); ?>" title="<?php esc_attr_e( 'Download Database (SQL)', 'backupease' ); ?>">
																			<?php UiIcons::render( 'database' ); ?>
																			<?php esc_html_e( 'Database (SQL)', 'backupease' ); ?>
                                                                        </a>
																	<?php } elseif ( '' !== $backupease_drive_db_id ) { ?>
                                                                        <a role="menuitem" class="pwp-menu-item backupease-download-db" href="<?php echo esc_url( 'https://drive.google.com/file/d/' . $backupease_drive_db_id . '/view' ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open the database dump in Google Drive', 'backupease' ); ?>">
																			<?php UiIcons::render( 'database' ); ?>
																			<?php esc_html_e( 'Database (SQL) on Google Drive', 'backupease' ); ?>
                                                                        </a>
																	<?php } ?>
																	<?php if ( $backupease_backup['zip_exists'] || '' !== $backupease_remote_zip_provider ) { ?>
                                                                        <a role="menuitem" class="pwp-menu-item backupease-download-zip" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backupease_backup['id'] . '&file_type=zip' ), 'download_backup', 'security' ) ); ?>" title="<?php /* translators: %s: archive format, e.g. ZIP or TAR.ZST */ echo esc_attr( sprintf( __( 'Download Files (%s)', 'backupease' ), \BackupEase\BackupHistory::archive_format_label( (string) ( $backupease_backup['zip_file'] ?? '' ) ) ) ); ?>">
																			<?php UiIcons::render( 'files' ); ?>
																			<?php /* translators: %s: archive format, e.g. ZIP or TAR.ZST */ echo esc_html( sprintf( __( 'Files (%s)', 'backupease' ), \BackupEase\BackupHistory::archive_format_label( (string) ( $backupease_backup['zip_file'] ?? '' ) ) ) ); ?>
                                                                        </a>
																	<?php } elseif ( '' !== $backupease_drive_zip_id ) { ?>
                                                                        <a role="menuitem" class="pwp-menu-item backupease-download-zip" href="<?php echo esc_url( 'https://drive.google.com/file/d/' . $backupease_drive_zip_id . '/view' ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open the files archive in Google Drive', 'backupease' ); ?>">
																			<?php UiIcons::render( 'files' ); ?>
																			<?php /* translators: %s: archive format, e.g. ZIP or TAR.ZST */ echo esc_html( sprintf( __( 'Files (%s) on Google Drive', 'backupease' ), \BackupEase\BackupHistory::archive_format_label( (string) ( $backupease_backup['zip_file'] ?? '' ) ) ) ); ?>
                                                                        </a>
																	<?php } ?>
                                                                </div>
                                                            </div>
														<?php } ?>
														<?php
														$backupease_failed_destinations  = $backupease_backup['failed_destinations'] ?? [];
														$backupease_uploadable_providers = array_diff(
															$backupease_available_remote_providers,
															$backupease_storage_locations,
															$backupease_failed_destinations
														);
														$backupease_upload_targets   = array_values( array_unique( array_merge( $backupease_failed_destinations, $backupease_uploadable_providers ) ) );
														$backupease_has_orphan_local = ( $backupease_backup['db_exists'] || $backupease_backup['zip_exists'] ) && ! in_array( 'local', $backupease_storage_locations, true );
														?>
														<?php
														// See partials/recent-backups-table.php: no files on this server means nothing to upload,
														// and a row with no copy anywhere can only be removed.
														$backupease_has_local_files = $backupease_backup['db_exists'] || $backupease_backup['zip_exists'];
														$backupease_is_dead_record  = ! $backupease_has_db && ! $backupease_has_zip && empty( $backupease_storage_locations );
														?>
														<?php if ( $backupease_has_local_files && ! empty( $backupease_upload_targets ) ) { ?>
                                                            <div class="pwp-menu">
                                                                <button type="button" class="pwp-act-btn pwp-menu-toggle" aria-haspopup="true" aria-expanded="false">
																	<?php UiIcons::render( 'upload' ); ?>
																	<?php esc_html_e( 'Upload to', 'backupease' ); ?>
																	<?php UiIcons::render( 'chevron-d', 'pwp-menu-caret' ); ?>
                                                                </button>
                                                                <div class="pwp-menu-panel" role="menu" hidden>
																	<?php
																	foreach ( $backupease_upload_targets as $backupease_location ) {
																		$backupease_location_label = $backupease_storage_labels[ $backupease_location ] ?? ucfirst( $backupease_location );
																		/* translators: %s: storage location label (e.g. "Google Drive") */
																		$backupease_label = sprintf( __( 'Upload to %s', 'backupease' ), $backupease_location_label );
																		?>
                                                                        <button type="button" role="menuitem" class="pwp-menu-item backupease-retry-upload"
                                                                                data-backup-id="<?php echo esc_attr( $backupease_backup['id'] ); ?>"
                                                                                data-provider="<?php echo esc_attr( $backupease_location ); ?>"
                                                                                title="<?php echo esc_attr( $backupease_label ); ?>">
																			<?php UiIcons::render( 'upload' ); ?>
																			<?php echo esc_html( $backupease_location_label ); ?>
                                                                        </button>
																	<?php } ?>
                                                                </div>
                                                            </div>
														<?php } ?>
														<?php if ( $backupease_backup['db_exists'] || $backupease_backup['zip_exists'] ) { ?>
                                                            <button type="button" class="pwp-act-btn backupease-copy-path"
                                                                    data-db-path="<?php echo esc_attr( $backupease_backup['db_file'] ); ?>"
                                                                    data-zip-path="<?php echo esc_attr( $backupease_backup['zip_file'] ); ?>"
                                                                    title="<?php esc_attr_e( 'Copy file path for FTP/File Manager download', 'backupease' ); ?>">
																<?php UiIcons::render( 'copy' ); ?>
																<?php esc_html_e( 'Copy Path', 'backupease' ); ?>
                                                            </button>
														<?php } ?>
														<?php if ( $backupease_is_dead_record ) { ?>
                                                            <button type="button" class="pwp-act-btn danger backupease-delete-from-provider"
                                                                    data-backup-id="<?php echo esc_attr( $backupease_backup['id'] ); ?>"
                                                                    data-provider="all"
                                                                    data-label="<?php esc_attr_e( 'the backup list', 'backupease' ); ?>"
                                                                    title="<?php esc_attr_e( 'This backup has no files left anywhere. Remove it from the list.', 'backupease' ); ?>">
																<?php UiIcons::render( 'trash' ); ?>
																<?php esc_html_e( 'Remove', 'backupease' ); ?>
                                                            </button>
														<?php } ?>
														<?php if ( $backupease_has_orphan_local ) { ?>
                                                            <button type="button" class="pwp-act-btn danger backupease-delete-from-provider"
                                                                    data-backup-id="<?php echo esc_attr( $backupease_backup['id'] ); ?>"
                                                                    data-provider="local"
                                                                    title="<?php esc_attr_e( 'Delete the copy still on this server', 'backupease' ); ?>">
																<?php UiIcons::render( 'trash' ); ?>
																<?php esc_html_e( 'Delete Local Server', 'backupease' ); ?>
                                                            </button>
														<?php } ?>
                                                    </div>
                                                </td>
                                            </tr>
										<?php } ?>
                                        </tbody>
                                    </table>
                                </div>
								
								<?php
								// Render pagination controls. All attribute values inside render_pagination_html()
								// are individually escaped; wp_kses() here enforces the allowed tag/attribute set
								// at the output boundary as defence-in-depth.
								echo wp_kses(
									\BackupEase\Plugin::get_instance()->render_pagination_html( 1, $backupease_total_pages ),
									[
										'nav'    => [
											'class'      => true,
											'aria-label' => true,
										],
										'button' => [
											'type'          => true,
											'class'         => true,
											'data-page'     => true,
											'disabled'      => true,
											'aria-disabled' => true,
											'aria-label'    => true,
											'aria-current'  => true,
										],
										'span'   => [
											'class'       => true,
											'aria-hidden' => true,
										],
									]
								);
								?>
							<?php } ?>
                        </div>
                    </div>
                </div>

                <!--
                    Upload progress stack. One card per in-flight upload, appended by
                    BackupEase.js from the template below. Several destinations can be
                    uploading at once, so a single shared card is not enough - the second
                    click used to reset the first upload's bar, log and timer.
                -->
                <div id="backupease-upload-progress-stack"></div>

                <template id="backupease-upload-card-template">
                    <div class="progress-wrap backupease-upload-card" style="display: none;">
                        <div class="progress-label">
                            <span class="be-upload-card-title"><?php esc_html_e( 'Uploading...', 'backupease' ); ?></span>
                            <div class="progress-label-end">
                                <span class="ts be-upload-card-timer">00:00</span>
                                <span class="pct">0%</span>
                                <button type="button" class="pwp-btn-sm be-cancel-btn backupease-upload-cancel">
									<?php UiIcons::render( 'x' ); ?>
									<span class="be-upload-cancel-label"><?php esc_html_e( 'Cancel', 'backupease' ); ?></span>
                                </button>
                            </div>
                        </div>
                        <div class="progress-bar-track">
                            <div class="progress-bar-fill" style="width: 0%;"></div>
                        </div>
                        <div class="progress-log"></div>
                    </div>
                </template>

            </div>


            <!-- Manual Backup Tab -->
            <div id="manual-backup" class="pwp-tab-content">
                <div class="backupease-section">
                
					<?php
					$backupease_google_drive_connected   = ! empty( $backupease_settings['google_drive_token'] ) && ! empty( $backupease_settings['google_drive_refresh'] );
					$backupease_last_backups_for_summary = \BackupEase\BackupHistory::get_recent_backups( 1 );
					$backupease_last_backup_for_summary  = ! empty( $backupease_last_backups_for_summary ) ? $backupease_last_backups_for_summary[0] : null;
					?>

                    <div class="tab-layout">

                        <!-- Left column -->
                        <div class="tab-main">

                            <!-- Backup Type card -->
                            <div class="pwp-form-card">
                                <div class="pwp-form-card-head">
									<?php UiIcons::render( 'archive' ); ?>
                                    <h3><?php esc_html_e( 'Backup Type', 'backupease' ); ?></h3>
                                </div>
                                <div class="pwp-form-card-body">
                                    <div class="type-grid">
                                        <div class="type-card selected" data-type="full">
                                            <div class="type-card-icon"><?php UiIcons::render( 'archive' ); ?></div>
                                            <div class="type-card-label"><?php esc_html_e( 'Full Backup', 'backupease' ); ?></div>
                                            <div class="type-card-desc"><?php esc_html_e( 'Database + all WordPress files', 'backupease' ); ?></div>
                                        </div>
                                        <div class="type-card" data-type="db">
                                            <div class="type-card-icon"><?php UiIcons::render( 'database' ); ?></div>
                                            <div class="type-card-label"><?php esc_html_e( 'Database Only', 'backupease' ); ?></div>
                                            <div class="type-card-desc"><?php esc_html_e( 'All tables, no files', 'backupease' ); ?></div>
                                        </div>
                                        <div class="type-card" data-type="files">
                                            <div class="type-card-icon"><?php UiIcons::render( 'files' ); ?></div>
                                            <div class="type-card-label"><?php esc_html_e( 'Files Only', 'backupease' ); ?></div>
                                            <div class="type-card-desc"><?php esc_html_e( 'Themes, plugins, uploads', 'backupease' ); ?></div>
                                        </div>
                                    </div>
                                    <input type="checkbox" id="backup-database" checked style="display:none;"/>
                                    <input type="checkbox" id="backup-files" checked style="display:none;"/>
                                </div>
                            </div>

                            <!-- Backup Label card -->
                            <div class="pwp-form-card">
                                <div class="pwp-form-card-head">
									<?php UiIcons::render( 'edit' ); ?>
                                    <h3><?php esc_html_e( 'Backup Label', 'backupease' ); ?></h3>
                                </div>
                                <div class="pwp-form-card-body">
                                    <div class="pwp-field-group">
                                        <label for="backup-label-input" class="pwp-field-label"><?php esc_html_e( 'Label', 'backupease' ); ?><span class="field-label-optional">(<?php esc_html_e( 'optional', 'backupease' ); ?>)</span></label>
                                        <input type="text" id="backup-label-input" class="pwp-field-input" placeholder="<?php esc_attr_e( 'e.g. pre-update-snapshot', 'backupease' ); ?>" maxlength="255" autocomplete="off"/>
                                    </div>
                                </div>
                            </div>

                            <!-- Storage Destinations card -->
                            <div class="pwp-form-card">
                                <div class="pwp-form-card-head">
									<?php UiIcons::render( 'cloud' ); ?>
                                    <h3><?php esc_html_e( 'Storage Destinations', 'backupease' ); ?></h3>
                                </div>
                                <div class="pwp-form-card-body">
                                    <p class="backupease-local-usage"><span class="backupease-badge backupease-badge-success"><?php echo esc_html( \BackupEase\LocalUsage::get_line() ); ?></span></p>
                                    <div class="storage-grid" id="backupease-manual-storage-grid">

                                        <div class="storage-card selected" data-storage="local">
                                            <div class="storage-card-check"><?php UiIcons::render( 'check' ); ?></div>
                                            <div class="storage-card-icon"><?php echo wp_kses( \BackupEase\Icons::get( 'local' ), Icons::get_allowed_svg_tags() ); ?></div>
                                            <div class="storage-card-label"><?php esc_html_e( 'Local Server', 'backupease' ); ?></div>
                                            <input type="checkbox" id="backup-storage-local" style="display:none;" checked/>
                                        </div>

                                        <div class="<?php echo esc_attr( 'storage-card' . ( $backupease_google_drive_connected ? '' : ' needs-setup' ) ); ?>" data-storage="googledrive">
                                            <div class="storage-card-check"><?php UiIcons::render( 'check' ); ?></div>
                                            <div class="storage-card-icon"><?php echo wp_kses( \BackupEase\Icons::get( 'google-drive' ), Icons::get_allowed_svg_tags() ); ?></div>
                                            <div class="storage-card-label"><?php esc_html_e( 'Google Drive', 'backupease' ); ?></div>
											<?php if ( ! $backupease_google_drive_connected ) { ?>
                                            <div class="storage-card-warn" role="img" title="<?php esc_attr_e( 'Not connected', 'backupease' ); ?>" aria-label="<?php esc_attr_e( 'Not connected', 'backupease' ); ?>"><?php UiIcons::render( 'unplug' ); ?></div>
											<?php } ?>
                                            <input type="checkbox" id="backup-storage-googledrive" style="display:none;" <?php disabled( ! $backupease_google_drive_connected ); ?> />
                                        </div>
										
										<?php do_action( 'backupease_manual_backup_storage_destinations', $backupease_settings ); ?>
                                    </div>
                                </div>
                            </div>

                            <!-- Exclusions card -->
                            <div class="pwp-form-card">
                                <div class="pwp-form-card-head">
									<?php UiIcons::render( 'trash' ); ?>
                                    <h3><?php esc_html_e( 'Exclusions', 'backupease' ); ?></h3>
                                </div>
                                <div class="excl-tab-bar">
                                    <button type="button" class="excl-tab active" data-excl-tab="files"><?php esc_html_e( 'Files & Folders', 'backupease' ); ?></button>
                                    <button type="button" class="excl-tab" data-excl-tab="tables"><?php esc_html_e( 'Database Tables', 'backupease' ); ?></button>
                                </div>
                                <div class="pwp-form-card-body">
                                    <div id="exclusions-files-section" class="excl-pane active">
                                        <p><?php esc_html_e( 'Choose which files and folders should be excluded from your backup. Click folders to expand and use checkboxes to select items.', 'backupease' ); ?></p>

                                        <div class="backupease-exclusions-container">
                                            <div class="backupease-exclusions-browser">
                                                <h4><?php esc_html_e( 'WordPress Directory', 'backupease' ); ?></h4>
                                                <div id="file-tree-browser" class="backupease-file-tree">
                                                    <div class="backupease-loading"><?php esc_html_e( 'Loading...', 'backupease' ); ?></div>
                                                </div>
                                            </div>

                                            <div class="backupease-exclusions-actions">
                                                <button type="button" class="button button-secondary pwp-btn-sm" id="move-files-right-btn">
                                                    <span class="dashicons dashicons-arrow-right-alt2"></span>
                                                </button>
                                                <button type="button" class="button button-secondary pwp-btn-sm" id="move-files-left-btn">
                                                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                                                </button>
                                            </div>

                                            <div class="backupease-exclusions-list">
                                                <h4><?php esc_html_e( 'Currently Excluded Paths', 'backupease' ); ?></h4>
                                                <?php if ( ! empty( $backupease_suggested_exclusions ) ) { ?>
                                                <p class="backupease-suggested-exclusions">
                                                    <button type="button" class="button button-secondary pwp-btn-sm backupease-suggest-exclusions-btn" data-target="#excluded-paths-list" data-paths="<?php echo esc_attr( wp_json_encode( $backupease_suggested_exclusions ) ); ?>"><?php esc_html_e( 'Add suggested exclusions', 'backupease' ); ?></button>
                                                    <span class="description"><?php esc_html_e( 'Adds the cache, log and temp folders this site has. You can remove any of them.', 'backupease' ); ?></span>
                                                </p>
                                                <?php } ?>
                                                <p class="backupease-suggested-exclusions backupease-pattern-exclusions">
                                                    <span class="backupease-pattern-row">
                                                        <input type="text" class="backupease-pattern-input" placeholder="<?php esc_attr_e( '*.log or node_modules', 'backupease' ); ?>" aria-label="<?php esc_attr_e( 'File or folder name to exclude', 'backupease' ); ?>" />
                                                        <button type="button" class="button button-secondary pwp-btn-sm backupease-add-pattern-btn" data-target="#excluded-paths-list" data-error="<?php esc_attr_e( 'Type a name such as *.log or node_modules, without a folder path.', 'backupease' ); ?>"><?php esc_html_e( 'Add', 'backupease' ); ?></button>
                                                    </span>
                                                    <span class="description"><?php esc_html_e( 'Skips every file or folder with this name, in any folder. Use * as a wildcard.', 'backupease' ); ?></span>
                                                </p>
                                                <div id="excluded-paths-list" class="backupease-excluded-list">
													<?php
													// Manual-backup exclusions are per-run, not persisted. The list
													// always resets to the default safety paths on every page load;
													// the user adds/removes paths for THIS backup only (sent with the
													// Start Backup request, never saved to global settings).
													$backupease_current_exclusions = \BackupEase\Features\Exclusions::get_default_exclusions();
													if ( ! empty( $backupease_current_exclusions ) ) {
														foreach ( $backupease_current_exclusions as $backupease_exclusion ) {
															?>
                                                            <div class="backupease-excluded-item" data-path="<?php echo esc_attr( $backupease_exclusion ); ?>">
                                                                <input type="checkbox" class="exclude-path-checkbox"/>
																<?php UiIcons::render( 'archive', 'be-icon' ); ?>
                                                                <span class="exclusion-path"><?php echo esc_html( $backupease_exclusion ); ?></span>
                                                            </div>
															<?php
														}
													} else {
														?>
                                                        <p class="backupease-empty-state"><?php esc_html_e( 'No exclusions configured', 'backupease' ); ?></p>
													<?php } ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div id="exclusions-tables-section" class="excl-pane" style="display:none;">
                                        <p class="description"><?php esc_html_e( 'Choose which database tables should be excluded from your backup.', 'backupease' ); ?></p>

                                        <div class="backupease-exclusions-container">
                                            <div class="backupease-exclusions-browser">
                                                <h4><?php esc_html_e( 'Database Tables', 'backupease' ); ?></h4>
                                                <div id="available-tables-list" class="backupease-tables-checkboxes">
													<?php foreach ( $backupease_available_tables as $backupease_db_table ) { ?>
                                                        <label class="backupease-checkbox-label pwp-checkbox-label">
                                                            <input type="checkbox" class="exclude-table-checkbox" value="<?php echo esc_attr( $backupease_db_table ); ?>"/>
															<?php UiIcons::render( 'database', 'be-icon' ); ?>
                                                            <span class="exclusion-path"><?php echo esc_html( $backupease_db_table ); ?></span>
                                                        </label>
													<?php } ?>
                                                </div>
                                            </div>

                                            <div class="backupease-exclusions-actions">
                                                <button type="button" class="button button-secondary pwp-btn-sm" id="move-tables-right-btn">
                                                    <span class="dashicons dashicons-arrow-right-alt2"></span>
                                                </button>
                                                <button type="button" class="button button-secondary pwp-btn-sm" id="move-tables-left-btn">
                                                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                                                </button>
                                            </div>

                                            <div class="backupease-exclusions-list">
                                                <h4><?php esc_html_e( 'Currently Excluded Tables', 'backupease' ); ?></h4>
                                                <div id="excluded-tables-list" class="backupease-excluded-list">
													<?php if ( ! empty( $backupease_excluded_tables_list ) ) { ?>
														<?php foreach ( $backupease_excluded_tables_list as $backupease_db_table ) { ?>
                                                            <div class="backupease-excluded-item" data-table="<?php echo esc_attr( $backupease_db_table ); ?>">
                                                                <input type="checkbox" class="excluded-table-item-checkbox"/>
																<?php UiIcons::render( 'database', 'be-icon' ); ?>
                                                                <span class="exclusion-path"><?php echo esc_html( $backupease_db_table ); ?></span>
                                                            </div>
														<?php } ?>
													<?php } else { ?>
                                                        <p class="backupease-empty-state"><?php esc_html_e( 'No tables excluded', 'backupease' ); ?></p>
													<?php } ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Progress bar (shown when backup is running) -->
                            <div id="backup-progress" class="progress-wrap" style="display: none;">
                                <div class="progress-label">
                                    <span id="progress-status"><?php esc_html_e( 'Running backup...', 'backupease' ); ?></span>
                                    <div class="progress-label-end">
                                        <span id="progress-timer" class="ts">00:00</span>
                                        <span id="progress-percentage" class="pct">0%</span>
                                        <button type="button" id="cancel-backup-btn" class="pwp-btn-sm be-cancel-btn">
											<?php UiIcons::render( 'x' ); ?>
											<?php esc_html_e( 'Cancel', 'backupease' ); ?>
                                        </button>
                                    </div>
                                </div>
                                <div class="progress-bar-track">
                                    <div class="progress-bar-fill" id="progress-fill" style="width: 0%;"></div>
                                </div>
                                <div class="progress-log" id="progress-log"></div>
                            </div>

                            <button type="button" id="start-backup-btn" class="pwp-btn pwp-btn-primary">
								<?php UiIcons::render( 'play' ); ?>
                                <span class="be-btn-label"><?php esc_html_e( 'Start Backup', 'backupease' ); ?></span>
                            </button>

                        </div><!-- .tab-main -->

                        <!-- Right column: summary sidebar -->
                        <aside class="summary-card">
                            <div class="summary-title"><?php esc_html_e( 'Backup Summary', 'backupease' ); ?></div>

                            <div class="summary-row">
                                <span class="sk"><?php esc_html_e( 'Type', 'backupease' ); ?></span>
                                <span class="sv accent" id="summary-type"><?php esc_html_e( 'Full Backup', 'backupease' ); ?></span>
                            </div>
                            <div class="summary-row">
                                <span class="sk"><?php esc_html_e( 'Database', 'backupease' ); ?></span>
                                <span class="sv" id="summary-db-size"><?php esc_html_e( '-', 'backupease' ); ?></span>
                            </div>
                            <div class="summary-row">
                                <span class="sk"><?php esc_html_e( 'Files', 'backupease' ); ?></span>
                                <span class="sv" id="summary-files-size"><?php esc_html_e( '-', 'backupease' ); ?></span>
                            </div>

                            <div class="summary-divider"></div>

                            <div class="summary-row">
                                <span class="sk"><?php esc_html_e( 'Estimated size', 'backupease' ); ?></span>
                                <span class="sv" id="summary-estimated"><?php esc_html_e( '-', 'backupease' ); ?></span>
                            </div>
                            <div class="summary-row">
                                <span class="sk"><?php esc_html_e( 'Destination', 'backupease' ); ?></span>
                                <span class="sv" id="summary-destination"><?php esc_html_e( '-', 'backupease' ); ?></span>
                            </div>
                            <div class="summary-row">
                                <span class="sk"><?php esc_html_e( 'Method', 'backupease' ); ?></span>
                                <span class="sv"><?php echo esc_html( $backupease_wpcli_available ? 'WP-CLI' : 'PHP' ); ?></span>
                            </div>
							
							<?php if ( $backupease_last_backup_for_summary ) { ?>
                                <div class="summary-divider"></div>
                                <div class="summary-row">
                                    <span class="sk"><?php esc_html_e( 'Last backup', 'backupease' ); ?></span>
                                    <span class="sv">
										<?php echo esc_html( ! empty( $backupease_last_backup_for_summary['completed_at'] ) ? date_i18n( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), strtotime( $backupease_last_backup_for_summary['completed_at'] ) ) : '-' ); ?>
									</span>
                                </div>
                                <div class="summary-row">
                                    <span class="sk"><?php esc_html_e( 'Status', 'backupease' ); ?></span>
									<?php if ( 'complete' === $backupease_last_backup_for_summary['status'] ) { ?>
                                        <span class="sv accent">&#10003; <?php esc_html_e( 'Completed', 'backupease' ); ?></span>
									<?php } else { ?>
                                        <span class="sv"><?php esc_html_e( 'Failed', 'backupease' ); ?></span>
									<?php } ?>
                                </div>
							<?php } ?>

                        </aside>

                    </div><!-- .tab-layout -->
					
					<?php if ( ! $backupease_wpcli_available ) { ?>
                        <div class="notice notice-info inline backupease-wpcli-notice">
                            <p>
                                <strong><?php esc_html_e( 'PHP Backup Runner', 'backupease' ); ?></strong><br/>
								<?php
								// Diagnostic information - explanatory, not a warning.
								$backupease_diagnostic = '';
								if ( ! function_exists( 'shell_exec' ) ) {
									$backupease_diagnostic = __( 'Detected: shell_exec() is not available on this host.', 'backupease' );
								} else {
									$backupease_disabled_functions = ini_get( 'disable_functions' );
									if ( $backupease_disabled_functions && false !== stripos( $backupease_disabled_functions, 'shell_exec' ) ) {
										$backupease_diagnostic = __( 'Detected: shell_exec() is disabled in php.ini (disable_functions).', 'backupease' );
									} else {
										$backupease_diagnostic = __( 'Detected: WP-CLI executable not found in system PATH.', 'backupease' );
									}
								}
								
								echo esc_html__( 'This site runs backups in pure PHP - no WP-CLI or shell access required. Backups complete reliably using chunked processing.', 'backupease' );
								echo '<br /><small>' . esc_html( $backupease_diagnostic ) . '</small>';
								?>
                            </p>
                            <p>
                                <button type="button" class="pwp-btn pwp-btn-primary button button-primary" id="redetect-wpcli-btn">
                                    <span class="dashicons dashicons-update"></span>
									<?php esc_html_e( 'Re-detect WP-CLI', 'backupease' ); ?>
                                </button>
                            </p>
                            <details class="backupease-wpcli-advanced">
                                <summary><?php esc_html_e( 'Advanced: drive backups from system cron with WP-CLI', 'backupease' ); ?></summary>
                                <hr/>
                                <p>
									<?php esc_html_e( 'BackupEase already ships native WP-CLI commands. If you have SSH access, you can schedule any backup schedule directly from your server\'s crontab - bypassing WP-Cron and PHP request timeouts entirely. Each schedule in the Scheduled Backups tab shows a ready-to-paste crontab line under "Run from system cron".', 'backupease' ); ?>
                                </p>
                                <h4><?php esc_html_e( 'Enabling WP-CLI on Your Server', 'backupease' ); ?></h4>

                                <h5><?php esc_html_e( 'Shared Hosting Users', 'backupease' ); ?></h5>
                                <p><?php esc_html_e( 'If you\'re using shared hosting, WP-CLI availability depends on your hosting provider. Many popular hosts include WP-CLI by default:', 'backupease' ); ?></p>
                                <ul>
                                    <li><strong><?php esc_html_e( 'SiteGround:', 'backupease' ); ?></strong> <?php esc_html_e( 'WP-CLI pre-installed, accessible via SSH', 'backupease' ); ?></li>
                                    <li><strong><?php esc_html_e( 'Kinsta:', 'backupease' ); ?></strong> <?php esc_html_e( 'WP-CLI available in MyKinsta dashboard', 'backupease' ); ?></li>
                                    <li><strong><?php esc_html_e( 'WP Engine:', 'backupease' ); ?></strong> <?php esc_html_e( 'WP-CLI included with all plans', 'backupease' ); ?></li>
                                    <li><strong><?php esc_html_e( 'Bluehost, HostGator, DreamHost:', 'backupease' ); ?></strong> <?php esc_html_e( 'Contact support to request WP-CLI access', 'backupease' ); ?></li>
                                </ul>
                                <p><?php esc_html_e( 'Contact your hosting provider\'s support team and ask: "Can you enable WP-CLI access for my account?"', 'backupease' ); ?></p>

                                <h5><?php esc_html_e( 'VPS/Dedicated Server Users', 'backupease' ); ?></h5>
                                <p><?php esc_html_e( 'If you have SSH access to your server, you can install WP-CLI manually by following the official installation guide.', 'backupease' ); ?></p>
                                <p>
									<?php
									echo wp_kses(
										sprintf(
										/* translators: %s: WP-CLI handbook URL */
											__( 'For detailed installation instructions, visit the %s.', 'backupease' ),
											'<a href="https://make.wordpress.org/cli/handbook/guides/installing/" target="_blank" rel="noopener">' . esc_html__( 'official WP-CLI installation guide', 'backupease' ) . '</a>'
										),
										[ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ] ]
									);
									?>
                                </p>

                                <h5><?php esc_html_e( 'Verifying WP-CLI Installation', 'backupease' ); ?></h5>
                                <p><?php esc_html_e( 'After installation, verify WP-CLI is working:', 'backupease' ); ?></p>
                                <pre><code>wp --info</code></pre>
                                <p><?php esc_html_e( 'You should see WP-CLI version information. Once installed, refresh this page to see if BackupEase detects it.', 'backupease' ); ?></p>

                                <h5><?php esc_html_e( 'Benefits of WP-CLI for Backups', 'backupease' ); ?></h5>
                                <ul>
                                    <li><?php esc_html_e( '⚡ Significantly faster backup creation', 'backupease' ); ?></li>
                                    <li><?php esc_html_e( '🚀 No PHP timeout limitations', 'backupease' ); ?></li>
                                    <li><?php esc_html_e( '💾 Better memory management for large sites', 'backupease' ); ?></li>
                                    <li><?php esc_html_e( '🔄 Background processing capability', 'backupease' ); ?></li>
                                    <li><?php esc_html_e( '☁️ Works smoothly with Cloudflare and other proxies', 'backupease' ); ?></li>
                                </ul>
                            </details>
                        </div>
					<?php } ?>
                </div>
            </div>

            <!-- Scheduled Backups Tab -->
            <div id="scheduled-backups" class="pwp-tab-content">
				<?php
				$backupease_features      = \BackupEase\Features::get_instance();
				$backupease_scheduler     = $backupease_features->get_scheduler();
				$backupease_schedules     = $backupease_scheduler->get_all_schedules();
				$backupease_max_schedules = $backupease_scheduler->get_max_schedules();
				$backupease_is_pro_active = \BackupEase\Plugin::is_pro_active();
				$backupease_can_create    = count( $backupease_schedules ) < $backupease_max_schedules;
				
				$backupease_storage_labels = (array) apply_filters(
					'backupease_storage_labels',
					[
						'local'       => __( 'Local Server', 'backupease' ),
						'googledrive' => __( 'Google Drive', 'backupease' ),
					]
				);
				
				$backupease_allowed_storage = (array) apply_filters(
					'backupease_allowed_storage_destinations',
					[ 'local', 'googledrive' ]
				);
				
				$backupease_valid_frequencies = (array) apply_filters(
					'backupease_valid_schedule_frequencies',
					[
						'twicedaily'  => __( 'Every 12 hours', 'backupease' ),
						'daily'       => __( 'Daily', 'backupease' ),
						'weekly'      => __( 'Weekly', 'backupease' ),
						'fortnightly' => __( 'Every two weeks', 'backupease' ),
						'monthly'     => __( 'Monthly', 'backupease' ),
					]
				);
				
				$backupease_days_of_week = [
					0 => __( 'Sunday', 'backupease' ),
					1 => __( 'Monday', 'backupease' ),
					2 => __( 'Tuesday', 'backupease' ),
					3 => __( 'Wednesday', 'backupease' ),
					4 => __( 'Thursday', 'backupease' ),
					5 => __( 'Friday', 'backupease' ),
					6 => __( 'Saturday', 'backupease' ),
				];
				?>

                <div class="backupease-section">

					<?php if ( \BackupEase\SiteHealth::schedules_wait_for_server_cron() ) { ?>
                        <div class="notice notice-warning inline is-dismissible backupease-server-cron-notice">
                            <p><?php echo esc_html( \BackupEase\SiteHealth::server_cron_fix() ); ?></p>
                        </div>
					<?php } ?>

					<?php if ( ! $backupease_can_create && ! $backupease_is_pro_active ) { ?>
                        <div class="be-pro-upsell" id="backupease-schedule-upsell">
							<?php UiIcons::render( 'shield', 'be-pro-upsell-icon' ); ?>
                            <div class="be-pro-upsell-body">
                                <strong><?php esc_html_e( 'Need more than one schedule?', 'backupease' ); ?></strong>
                                <p>
									<?php esc_html_e( 'The Free plugin allows a single backup schedule. Upgrade to BackupEase Pro for unlimited schedules, hourly frequencies, and additional cloud destinations.', 'backupease' ); ?>
                                </p>
                            </div>
                            <a href="https://precisionwp.net/product/backupease/"
                               class="pwp-btn pwp-btn-primary button button-primary"
                               target="_blank"
                               rel="noopener noreferrer">
								<?php esc_html_e( 'Upgrade to Pro', 'backupease' ); ?>
                            </a>
                        </div>
					<?php } ?>

                    <div class="backupease-section" id="backupease-schedule-form-section" hidden>
                        <div class="new-schedule-panel pwp-form-card">
                            <div class="new-schedule-head pwp-form-card-head">
                                <h3 id="backupease-schedule-form-title">
									<?php esc_html_e( 'Create New Schedule', 'backupease' ); ?>
                                </h3>
                                <button type="button"
                                        id="backupease-schedule-cancel"
                                        class="pwp-act-btn pwp-btn-sm">
									<?php UiIcons::render( 'trash' ); ?>
									<?php esc_html_e( 'Discard', 'backupease' ); ?>
                                </button>
                            </div>
                            <div class="new-schedule-body pwp-form-card-body">
                                <form id="backupease-schedule-form" class="backupease-schedule-form">
                                    <input type="hidden" id="backupease-schedule-id" name="id" value=""/>
                                    <input type="hidden"
                                           id="backupease-schedule-include-db"
                                           name="include_db"
                                           value="1"/>
                                    <input type="hidden"
                                           id="backupease-schedule-include-files"
                                           name="include_files"
                                           value="1"/>

                                    <div class="pwp-field-group">
                                        <label class="pwp-field-label" for="backupease-schedule-name">
											<?php esc_html_e( 'Schedule Name', 'backupease' ); ?>
                                        </label>
                                        <input type="text"
                                               id="backupease-schedule-name"
                                               name="name"
                                               class="pwp-field-input"
                                               maxlength="120"
                                               placeholder="<?php esc_attr_e( 'e.g. Nightly DB Backup', 'backupease' ); ?>"
                                               required/>
                                    </div>

                                    <div class="form-row form-row-3">
                                        <div class="pwp-field-group">
                                            <label class="pwp-field-label" for="backupease-schedule-frequency">
												<?php esc_html_e( 'Frequency', 'backupease' ); ?>
                                            </label>
                                            <select id="backupease-schedule-frequency"
                                                    name="frequency"
                                                    class="pwp-field-select">
                                                <option value="twicedaily"><?php esc_html_e( 'Every 12 hours', 'backupease' ); ?></option>
                                                <option value="daily"><?php esc_html_e( 'Daily', 'backupease' ); ?></option>
                                                <option value="weekly"><?php esc_html_e( 'Weekly', 'backupease' ); ?></option>
                                                <option value="fortnightly"><?php esc_html_e( 'Every two weeks', 'backupease' ); ?></option>
                                                <option value="monthly"><?php esc_html_e( 'Monthly', 'backupease' ); ?></option>
                                            </select>
                                        </div>
                                        <div class="pwp-field-group" id="backupease-schedule-day-row">
                                            <label class="pwp-field-label" for="backupease-schedule-day-of-week">
												<?php esc_html_e( 'Day of Week', 'backupease' ); ?>
                                            </label>
                                            <select id="backupease-schedule-day-of-week"
                                                    name="day_of_week"
                                                    class="pwp-field-select">
												<?php foreach ( $backupease_days_of_week as $backupease_day_num => $backupease_day_label ) { ?>
                                                    <option value="<?php echo esc_attr( $backupease_day_num ); ?>">
														<?php echo esc_html( $backupease_day_label ); ?>
                                                    </option>
												<?php } ?>
                                            </select>
                                        </div>
                                        <div class="pwp-field-group" id="backupease-schedule-day-of-month-row" style="display:none;">
                                            <label class="pwp-field-label" for="backupease-schedule-day-of-month">
												<?php esc_html_e( 'Day of Month', 'backupease' ); ?>
                                            </label>
                                            <select id="backupease-schedule-day-of-month"
                                                    name="day_of_month"
                                                    class="pwp-field-select">
												<?php for ( $backupease_dom = 1; $backupease_dom <= 28; $backupease_dom++ ) { ?>
                                                    <option value="<?php echo esc_attr( $backupease_dom ); ?>"><?php echo esc_html( $backupease_dom ); ?></option>
												<?php } ?>
                                                <option value="31"><?php esc_html_e( 'Last day', 'backupease' ); ?></option>
                                            </select>
                                        </div>
                                        <div class="pwp-field-group">
                                            <label class="pwp-field-label" for="backupease-schedule-time">
												<?php esc_html_e( 'Time', 'backupease' ); ?>
                                            </label>
                                            <input type="time"
                                                   id="backupease-schedule-time"
                                                   name="time"
                                                   value="02:00"
                                                   class="pwp-field-input"
                                                   required/>
                                        </div>
                                    </div>

                                    <div class="form-row">
                                        <div class="pwp-field-group">
                                            <label class="pwp-field-label" for="backupease-schedule-backup-type">
												<?php esc_html_e( 'Backup Type', 'backupease' ); ?>
                                            </label>
                                            <select id="backupease-schedule-backup-type"
                                                    name="backup_type"
                                                    class="pwp-field-select">
                                                <option value="full"><?php esc_html_e( 'Full', 'backupease' ); ?></option>
                                                <option value="database"><?php esc_html_e( 'Database Only', 'backupease' ); ?></option>
                                                <option value="files"><?php esc_html_e( 'Files Only', 'backupease' ); ?></option>
                                            </select>
                                        </div>

                                        <div class="pwp-field-group">
                                            <label class="pwp-field-label" for="backupease-schedule-local-retention-policy">
												<?php esc_html_e( 'Local Retention', 'backupease' ); ?>
                                            </label>
                                            <select id="backupease-schedule-local-retention-policy"
                                                    name="local_retention_policy"
                                                    class="pwp-field-select">
                                                <option value="global"><?php esc_html_e( 'Use global setting', 'backupease' ); ?></option>
                                                <option value="count"><?php esc_html_e( 'Keep by Count', 'backupease' ); ?></option>
                                                <option value="days"><?php esc_html_e( 'Keep by Age (Days)', 'backupease' ); ?></option>
                                                <option value="both"><?php esc_html_e( 'Keep by Count AND Age', 'backupease' ); ?></option>
                                            </select>
                                            <p class="description"><?php esc_html_e( 'Applies only to this schedule\'s backups on this server. Remote destinations use their own rules in Settings > Retention.', 'backupease' ); ?></p>
                                        </div>
                                    </div>

                                    <div class="form-row" id="backupease-schedule-local-retention-values" style="display: none;">
                                        <div class="pwp-field-group" id="backupease-schedule-local-count-row">
                                            <label class="pwp-field-label" for="backupease-schedule-local-retention-count">
												<?php esc_html_e( 'Local Backups to Keep', 'backupease' ); ?>
                                            </label>
                                            <input type="number"
                                                   id="backupease-schedule-local-retention-count"
                                                   name="local_retention_count"
                                                   class="pwp-field-input"
                                                   min="1"
                                                   max="100"
                                                   step="1"
                                                   value="<?php echo esc_attr( $backupease_settings['retention_local_count'] ?? 5 ); ?>"
                                                   data-default="<?php echo esc_attr( $backupease_settings['retention_local_count'] ?? 5 ); ?>"/>
                                        </div>

                                        <div class="pwp-field-group" id="backupease-schedule-local-days-row">
                                            <label class="pwp-field-label" for="backupease-schedule-local-retention-days">
												<?php esc_html_e( 'Maximum Local Age (Days)', 'backupease' ); ?>
                                            </label>
                                            <input type="number"
                                                   id="backupease-schedule-local-retention-days"
                                                   name="local_retention_days"
                                                   class="pwp-field-input"
                                                   min="1"
                                                   max="365"
                                                   step="1"
                                                   value="<?php echo esc_attr( $backupease_settings['retention_local_days'] ?? 30 ); ?>"
                                                   data-default="<?php echo esc_attr( $backupease_settings['retention_local_days'] ?? 30 ); ?>"/>
                                        </div>
                                    </div>

                                    <div class="pwp-field-group">
                                        <label class="pwp-field-label">
											<?php esc_html_e( 'Storage Destinations', 'backupease' ); ?>
                                        </label>
                                        <div class="storage-grid" id="backupease-schedule-storage-grid">
											<?php foreach ( $backupease_allowed_storage as $backupease_storage_slug ) { ?>
												<?php
												$backupease_is_gd      = ( 'googledrive' === $backupease_storage_slug );
												$backupease_disabled   = $backupease_is_gd && ! $backupease_google_drive_connected;
												// Let add-ons (Pro) grey out their own destinations - e.g. OneDrive/Dropbox
												// before they are connected, FTP/SFTP/S3 before their credentials validate -
												// without this plugin having to know their slugs.
												$backupease_disabled   = (bool) apply_filters( 'backupease_storage_destination_needs_setup', $backupease_disabled, $backupease_storage_slug, $backupease_settings );
												$backupease_label_text = $backupease_storage_labels[ $backupease_storage_slug ] ?? ucfirst( $backupease_storage_slug );
												$backupease_icon_slug  = ( 'googledrive' === $backupease_storage_slug ) ? 'google-drive' : $backupease_storage_slug;
												$backupease_is_default = ( 'local' === $backupease_storage_slug );
												$backupease_card_class = 'storage-card';
												if ( $backupease_is_default ) {
													$backupease_card_class .= ' selected';
												}
												if ( $backupease_disabled ) {
													$backupease_card_class .= ' needs-setup';
												}
												?>
                                                <div class="<?php echo esc_attr( $backupease_card_class ); ?>"
                                                     data-storage="<?php echo esc_attr( $backupease_storage_slug ); ?>">
                                                    <div class="storage-card-check"><?php UiIcons::render( 'check' ); ?></div>
                                                    <div class="storage-card-icon"><?php echo wp_kses( \BackupEase\Icons::get( $backupease_icon_slug ), Icons::get_allowed_svg_tags() ); ?></div>
                                                    <div class="storage-card-label"><?php echo esc_html( $backupease_label_text ); ?></div>
                                                    <input type="checkbox"
                                                           class="backupease-schedule-storage"
                                                           name="storage_destinations[]"
                                                           value="<?php echo esc_attr( $backupease_storage_slug ); ?>"
                                                           style="display:none;"
														<?php checked( $backupease_is_default ); ?>
														<?php disabled( $backupease_disabled ); ?> />
                                                </div>
											<?php } ?>
                                        </div>
                                    </div>

                                    <!-- Per-schedule exclusions (always visible). Shuttle picker for files & tables; values are submitted with the schedule form, NOT auto-saved to global settings. -->
                                    <div class="pwp-form-card" id="backupease-schedule-exclusions-section" data-all-tables="<?php echo esc_attr( wp_json_encode( array_values( $backupease_all_db_tables ) ) ); ?>">
                                        <div class="pwp-form-card-head">
											<?php UiIcons::render( 'trash' ); ?>
                                            <h3><?php esc_html_e( 'Exclusions (this schedule only)', 'backupease' ); ?></h3>
                                        </div>
                                        <div class="pwp-form-card-body" id="backupease-schedule-exclusions-body">
                                            <p class="description"><?php esc_html_e( 'These exclusions apply ONLY to this scheduled backup. The Manual Backup global exclusions are NOT used. Default safety paths (wp-content/cache, staging directory, and the plugin\'s own backup folder under wp-content/uploads/backupease) are always excluded.', 'backupease' ); ?></p>

                                            <div class="excl-tab-bar">
                                                <button type="button" class="excl-tab active" data-excl-tab="files-schedule"><?php esc_html_e( 'Files & Folders', 'backupease' ); ?></button>
                                                <button type="button" class="excl-tab" data-excl-tab="tables-schedule"><?php esc_html_e( 'Database Tables', 'backupease' ); ?></button>
                                            </div>

                                            <div id="exclusions-files-section-schedule" class="excl-pane active">
                                                <div class="backupease-exclusions-container">
                                                    <div class="backupease-exclusions-browser">
                                                        <h4><?php esc_html_e( 'WordPress Directory', 'backupease' ); ?></h4>
                                                        <div id="file-tree-browser-schedule" class="backupease-file-tree">
                                                            <div class="backupease-loading"><?php esc_html_e( 'Loading...', 'backupease' ); ?></div>
                                                        </div>
                                                    </div>

                                                    <div class="backupease-exclusions-actions">
                                                        <button type="button" class="button button-secondary pwp-btn-sm" id="move-files-right-btn-schedule">
                                                            <span class="dashicons dashicons-arrow-right-alt2"></span>
                                                        </button>
                                                        <button type="button" class="button button-secondary pwp-btn-sm" id="move-files-left-btn-schedule">
                                                            <span class="dashicons dashicons-arrow-left-alt2"></span>
                                                        </button>
                                                    </div>

                                                    <div class="backupease-exclusions-list">
                                                        <h4><?php esc_html_e( 'Excluded Paths (this schedule)', 'backupease' ); ?></h4>
                                                        <?php if ( ! empty( $backupease_suggested_exclusions ) ) { ?>
                                                        <p class="backupease-suggested-exclusions">
                                                            <button type="button" class="button button-secondary pwp-btn-sm backupease-suggest-exclusions-btn" data-target="#excluded-paths-list-schedule" data-paths="<?php echo esc_attr( wp_json_encode( $backupease_suggested_exclusions ) ); ?>"><?php esc_html_e( 'Add suggested exclusions', 'backupease' ); ?></button>
                                                            <span class="description"><?php esc_html_e( 'Adds the cache, log and temp folders this site has. You can remove any of them.', 'backupease' ); ?></span>
                                                        </p>
                                                        <?php } ?>
                                                        <p class="backupease-suggested-exclusions backupease-pattern-exclusions">
                                                            <span class="backupease-pattern-row">
                                                                <input type="text" class="backupease-pattern-input" placeholder="<?php esc_attr_e( '*.log or node_modules', 'backupease' ); ?>" aria-label="<?php esc_attr_e( 'File or folder name to exclude', 'backupease' ); ?>" />
                                                                <button type="button" class="button button-secondary pwp-btn-sm backupease-add-pattern-btn" data-target="#excluded-paths-list-schedule" data-error="<?php esc_attr_e( 'Type a name such as *.log or node_modules, without a folder path.', 'backupease' ); ?>"><?php esc_html_e( 'Add', 'backupease' ); ?></button>
                                                            </span>
                                                            <span class="description"><?php esc_html_e( 'Skips every file or folder with this name, in any folder. Use * as a wildcard.', 'backupease' ); ?></span>
                                                        </p>
                                                        <div id="excluded-paths-list-schedule" class="backupease-excluded-list">
                                                            <p class="backupease-empty-state"><?php esc_html_e( 'No exclusions configured', 'backupease' ); ?></p>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div id="exclusions-tables-section-schedule" class="excl-pane" style="display:none;">
                                                <div class="backupease-exclusions-container">
                                                    <div class="backupease-exclusions-browser">
                                                        <h4><?php esc_html_e( 'Database Tables', 'backupease' ); ?></h4>
                                                        <div id="available-tables-list-schedule" class="backupease-tables-checkboxes">
															<?php foreach ( $backupease_all_db_tables as $backupease_sched_db_table ) { ?>
                                                                <label class="backupease-checkbox-label pwp-checkbox-label">
                                                                    <input type="checkbox" class="exclude-table-checkbox-schedule" value="<?php echo esc_attr( $backupease_sched_db_table ); ?>"/>
																	<?php UiIcons::render( 'database', 'be-icon' ); ?>
                                                                    <span class="exclusion-path"><?php echo esc_html( $backupease_sched_db_table ); ?></span>
                                                                </label>
															<?php } ?>
                                                        </div>
                                                    </div>

                                                    <div class="backupease-exclusions-actions">
                                                        <button type="button" class="button button-secondary pwp-btn-sm" id="move-tables-right-btn-schedule">
                                                            <span class="dashicons dashicons-arrow-right-alt2"></span>
                                                        </button>
                                                        <button type="button" class="button button-secondary pwp-btn-sm" id="move-tables-left-btn-schedule">
                                                            <span class="dashicons dashicons-arrow-left-alt2"></span>
                                                        </button>
                                                    </div>

                                                    <div class="backupease-exclusions-list">
                                                        <h4><?php esc_html_e( 'Excluded Tables (this schedule)', 'backupease' ); ?></h4>
                                                        <div id="excluded-tables-list-schedule" class="backupease-excluded-list">
                                                            <p class="backupease-empty-state"><?php esc_html_e( 'No tables excluded', 'backupease' ); ?></p>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="pwp-action-group">
                                        <button type="submit"
                                                id="backupease-schedule-submit"
                                                class="pwp-btn pwp-btn-primary button button-primary">
											<?php UiIcons::render( 'check' ); ?>
                                            <span class="be-submit-label"><?php esc_html_e( 'Save Schedule', 'backupease' ); ?></span>
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <div class="schedules-grid" id="backupease-schedule-list-body">
						<?php if ( empty( $backupease_schedules ) ) { ?>
                            <div class="schedules-empty-state">
								<?php UiIcons::render( 'schedule', 'be-empty-icon' ); ?>
                                <p><?php esc_html_e( 'No backup schedules configured yet.', 'backupease' ); ?></p>
                                <p class="description"><?php esc_html_e( 'Click "New Schedule" below to create your first automated backup.', 'backupease' ); ?></p>
                            </div>
						<?php } else { ?>
							<?php foreach ( $backupease_schedules as $backupease_sched_id => $backupease_sched ) { ?>
								<?php
								$backupease_sched_id         = (string) $backupease_sched_id;
								$backupease_sched_enabled    = ! empty( $backupease_sched['enabled'] );
								$backupease_sched_freq       = isset( $backupease_sched['frequency'] ) ? (string) $backupease_sched['frequency'] : 'daily';
								$backupease_sched_freq_label = $backupease_valid_frequencies[ $backupease_sched_freq ] ?? ucfirst( $backupease_sched_freq );
								$backupease_sched_time       = isset( $backupease_sched['time'] ) ? (string) $backupease_sched['time'] : '02:00';
								$backupease_sched_storage    = isset( $backupease_sched['storage_destinations'] ) ? (array) $backupease_sched['storage_destinations'] : [ 'local' ];
								$backupease_sched_next       = $backupease_scheduler->get_next_run( $backupease_sched_id );
								$backupease_sched_inc_db     = ! empty( $backupease_sched['include_db'] );
								$backupease_sched_inc_files  = ! empty( $backupease_sched['include_files'] );
								
								if ( $backupease_sched_inc_db && $backupease_sched_inc_files ) {
									$backupease_sched_content_label = __( 'Database & Files', 'backupease' );
								} elseif ( $backupease_sched_inc_db ) {
									$backupease_sched_content_label = __( 'Database', 'backupease' );
								} elseif ( $backupease_sched_inc_files ) {
									$backupease_sched_content_label = __( 'Files', 'backupease' );
								} else {
									$backupease_sched_content_label = __( 'Nothing selected', 'backupease' );
								}
								
								$backupease_sched_storage_labels_display = array_map(
									fn( $slug ) => $backupease_storage_labels[ $slug ] ?? ucfirst( $slug ),
									$backupease_sched_storage
								);
								$backupease_sched_storage_label          = implode( ', ', $backupease_sched_storage_labels_display );
								
								if ( false !== $backupease_sched_next && $backupease_sched_enabled ) {
									$backupease_sched_next_label = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $backupease_sched_next );
								} else {
									$backupease_sched_next_label = __( 'Not scheduled', 'backupease' );
								}
								
								// Result of the newest finished run, from the Backup Log history.
								$backupease_sched_last = $backupease_scheduler->get_last_run( $backupease_sched_id );
								
								// Local retention is this schedule's own rule (or the global one).
								// Remote copies always follow each destination's rule in
								// Settings > Retention, so the card only points there.
								$backupease_sched_local = \BackupEase\Features\Scheduler::get_local_retention( $backupease_sched );

								if ( 'count' === $backupease_sched_local['policy'] ) {
									/* translators: %d: number of local backup copies to keep */
									$backupease_sched_local_label = sprintf( _n( 'Local: keep %d copy', 'Local: keep %d copies', $backupease_sched_local['count'], 'backupease' ), $backupease_sched_local['count'] );
								} elseif ( 'days' === $backupease_sched_local['policy'] ) {
									/* translators: %d: number of days local backups are kept */
									$backupease_sched_local_label = sprintf( _n( 'Local: keep %d day', 'Local: keep %d days', $backupease_sched_local['days'], 'backupease' ), $backupease_sched_local['days'] );
								} elseif ( 'both' === $backupease_sched_local['policy'] ) {
									$backupease_sched_local_label = sprintf(
										/* translators: 1: number of copies, e.g. "5 copies", 2: number of days, e.g. "30 days" */
										__( 'Local: keep %1$s for up to %2$s', 'backupease' ),
										/* translators: %d: number of local backup copies to keep */
										sprintf( _n( '%d copy', '%d copies', $backupease_sched_local['count'], 'backupease' ), $backupease_sched_local['count'] ),
										/* translators: %d: number of days local backups are kept */
										sprintf( _n( '%d day', '%d days', $backupease_sched_local['days'], 'backupease' ), $backupease_sched_local['days'] )
									);
								} else {
									$backupease_sched_local_label = __( 'Local: global setting', 'backupease' );
								}

								$backupease_sched_has_remote = ! empty( array_diff( (array) ( $backupease_sched['storage_destinations'] ?? [ 'local' ] ), [ 'local' ] ) );
								
								// Compose the crontab snippet for this schedule.
								$backupease_cron_time_parts = explode( ':', $backupease_sched_time );
								$backupease_cron_hour       = isset( $backupease_cron_time_parts[0] ) ? (int) $backupease_cron_time_parts[0] : 2;
								$backupease_cron_min        = isset( $backupease_cron_time_parts[1] ) ? (int) $backupease_cron_time_parts[1] : 0;
								$backupease_cron_dow        = isset( $backupease_sched['day_of_week'] ) ? (int) $backupease_sched['day_of_week'] : 1;
								
								if ( 'weekly' === $backupease_sched_freq ) {
									$backupease_cron_fields = sprintf( '%d %d * * %d', $backupease_cron_min, $backupease_cron_hour, $backupease_cron_dow );
									$backupease_cron_caveat = '';
								} elseif ( 'fortnightly' === $backupease_sched_freq ) {
									$backupease_cron_fields = sprintf( '%d %d * * %d', $backupease_cron_min, $backupease_cron_hour, $backupease_cron_dow );
									$backupease_cron_caveat = __( 'Crontab cannot repeat every other week, so the line above runs every week on this day. BackupEase itself runs every two weeks.', 'backupease' );
								} elseif ( 'twicedaily' === $backupease_sched_freq ) {
									$backupease_cron_fields = sprintf( '%d %d,%d * * *', $backupease_cron_min, $backupease_cron_hour % 12, $backupease_cron_hour % 12 + 12 );
									$backupease_cron_caveat = '';
								} elseif ( 'monthly' === $backupease_sched_freq ) {
									if ( isset( $backupease_sched['day_of_month'] ) ) {
										$backupease_cron_dom    = 31 === (int) $backupease_sched['day_of_month'] ? '28-31' : (int) $backupease_sched['day_of_month'];
										$backupease_cron_fields = sprintf( '%d %d %s * *', $backupease_cron_min, $backupease_cron_hour, $backupease_cron_dom );
										$backupease_cron_caveat = 31 === (int) $backupease_sched['day_of_month'] ? __( 'The crontab line above runs on the 28th to the 31st. BackupEase itself runs once, on the last day of each month.', 'backupease' ) : '';
									} else {
										$backupease_cron_fields = sprintf( '%d %d 1 * *', $backupease_cron_min, $backupease_cron_hour );
										$backupease_cron_caveat = __( 'BackupEase runs monthly schedules every 30 days from the last run. The crontab line above approximates that as the 1st of each calendar month.', 'backupease' );
									}
								} else {
									$backupease_cron_fields = sprintf( '%d %d * * *', $backupease_cron_min, $backupease_cron_hour );
									$backupease_cron_caveat = '';
								}
								
								$backupease_cron_php  = \BackupEase\Plugin::resolve_php_cli_binary();
								$backupease_cron_wp   = ! empty( $backupease_settings['wpcli_path'] ) ? (string) $backupease_settings['wpcli_path'] : 'wp';
								$backupease_cron_path = untrailingslashit( \BackupEase\Paths::get_site_root() );
								
								$backupease_cron_command = ( '' !== $backupease_cron_php ? $backupease_cron_php . ' ' : '' )
								                           . $backupease_cron_wp
								                           . ' backupease run'
								                           . ' --schedule=' . $backupease_sched_id
								                           . ' --path=' . $backupease_cron_path
								                           . ' --quiet';
								$backupease_cron_line    = $backupease_cron_fields . ' ' . $backupease_cron_command;
								?>
                                <div class="<?php echo esc_attr( 'schedule-card' . ( $backupease_sched_enabled ? '' : ' disabled' ) ); ?>"
                                     data-id="<?php echo esc_attr( $backupease_sched_id ); ?>">
                                    <div class="schedule-info">
                                        <div class="schedule-name">
											<?php echo esc_html( $backupease_sched['name'] ?? __( 'Untitled', 'backupease' ) ); ?>
                                            <span class="<?php echo esc_attr( 'pwp-pill ' . ( $backupease_sched_enabled ? 'pwp-pill-moss' : 'pwp-pill-muted' ) ); ?>">
															<?php echo $backupease_sched_enabled ? esc_html__( 'Active', 'backupease' ) : esc_html__( 'Paused', 'backupease' ); ?>
														</span>
                                        </div>
                                        <div class="schedule-meta">
                                            <div class="schedule-meta-item">
												<?php UiIcons::render( 'clock' ); ?>
												<?php echo esc_html( $backupease_sched_freq_label . ' · ' . $backupease_sched_time ); ?>
                                            </div>
                                            <div class="schedule-meta-item">
												<?php UiIcons::render( 'archive' ); ?>
												<?php echo esc_html( $backupease_sched_content_label ); ?>
                                            </div>
                                            <div class="schedule-meta-item">
												<?php UiIcons::render( 'server' ); ?>
												<?php echo esc_html( $backupease_sched_storage_label ); ?>
                                            </div>
                                            <div class="schedule-meta-item">
												<?php UiIcons::render( 'copy' ); ?>
												<?php echo esc_html( $backupease_sched_local_label ); ?>
                                            </div>
											<?php if ( $backupease_sched_has_remote ) { ?>
                                            <div class="schedule-meta-item">
												<?php UiIcons::render( 'cloud' ); ?>
												<?php esc_html_e( 'Remote: each destination\'s own rule', 'backupease' ); ?>
                                            </div>
											<?php } ?>
											<?php
											$backupease_sched_excl_files  = isset( $backupease_sched['excluded_files'] ) ? (array) $backupease_sched['excluded_files'] : [];
											$backupease_sched_excl_tables = isset( $backupease_sched['excluded_tables'] ) ? (array) $backupease_sched['excluded_tables'] : [];
											if ( ! empty( $backupease_sched_excl_files ) || ! empty( $backupease_sched_excl_tables ) ) {
												?>
                                                <div class="schedule-meta-item">
													<?php UiIcons::render( 'trash' ); ?>
													<?php
													printf(
													/* translators: 1: number of file paths, 2: number of database tables */
														esc_html__( '%1$d files / %2$d tables excluded', 'backupease' ),
														count( $backupease_sched_excl_files ),
														count( $backupease_sched_excl_tables )
													);
													?>
                                                </div>
												<?php
											}
											?>
                                            <div class="schedule-meta-item schedule-last-run">
												<?php UiIcons::render( 'log' ); ?>
												<?php if ( null === $backupease_sched_last ) { ?>
													<?php esc_html_e( 'Last: Never', 'backupease' ); ?>
												<?php } else { ?>
													<?php
													printf(
													/* translators: %s: date and time of the last run */
														esc_html__( 'Last: %s', 'backupease' ),
														esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $backupease_sched_last['time'] ) )
													);
													// Same status pills and wording as the Backup Log.
													$backupease_last_tip = '';
													if ( 'complete' === $backupease_sched_last['status'] && empty( $backupease_sched_last['failed_destinations'] ) ) {
														$backupease_last_class = 'pwp-pill-success';
														$backupease_last_label = '&#10003; ' . __( 'Success', 'backupease' );
													} elseif ( 'complete' === $backupease_sched_last['status'] ) {
														$backupease_last_class = 'pwp-pill-warn';
														$backupease_last_label = '&#9888; ' . __( 'Warning', 'backupease' );
														$backupease_last_tip   = sprintf(
															/* translators: %s: comma-separated list of storage destinations */
															__( 'Not saved to: %s', 'backupease' ),
															implode(
																', ',
																array_map(
																	fn( $slug ) => $backupease_storage_labels[ $slug ] ?? ucfirst( $slug ),
																	$backupease_sched_last['failed_destinations']
																)
															)
														);
													} else {
														$backupease_last_class = 'pwp-pill-fail';
														$backupease_last_label = '&#10007; ' . __( 'Failed', 'backupease' );
														$backupease_last_tip   = $backupease_sched_last['error'];
													}
													?>
													<?php if ( '' !== $backupease_last_tip ) { ?>
                                                    <span class="<?php echo esc_attr( 'pwp-pill ' . $backupease_last_class ); ?>" title="<?php echo esc_attr( $backupease_last_tip ); ?>"><?php echo esc_html( $backupease_last_label ); ?></span>
													<?php } else { ?>
                                                    <span class="<?php echo esc_attr( 'pwp-pill ' . $backupease_last_class ); ?>"><?php echo esc_html( $backupease_last_label ); ?></span>
													<?php } ?>
												<?php } ?>
                                            </div>
                                            <div class="schedule-meta-item schedule-next-run"
                                                 data-next-format="<?php /* translators: %s: next run date */ echo esc_attr__( 'Next: %s', 'backupease' ); ?>"
                                                 data-paused-label="<?php /* translators: %s: next run date */ echo esc_attr( sprintf( __( 'Next: %s', 'backupease' ), __( 'Not scheduled', 'backupease' ) ) ); ?>">
												<?php UiIcons::render( 'schedule' ); ?>
												<?php
												printf(
												/* translators: %s: next run date */
													esc_html__( 'Next: %s', 'backupease' ),
													esc_html( $backupease_sched_next_label )
												);
												?>
                                            </div>
                                        </div>

                                        <details class="schedule-cron-snippet">
                                            <summary>
												<?php UiIcons::render( 'wp-cli' ); ?>
												<?php esc_html_e( 'Run from system cron', 'backupease' ); ?>
                                            </summary>
                                            <p class="schedule-cron-help">
												<?php esc_html_e( 'If your server has WP-CLI and SSH access, paste this line into your crontab to run this schedule directly from system cron. This bypasses WP-Cron and PHP request timeouts.', 'backupease' ); ?>
                                            </p>
                                            <div class="schedule-cron-snippet-row">
                                                <pre class="schedule-cron-code"><code><?php echo esc_html( $backupease_cron_line ); ?></code></pre>
                                                <button type="button"
                                                        class="pwp-act-btn backupease-copy-cron"
                                                        data-cron-line="<?php echo esc_attr( $backupease_cron_line ); ?>"
                                                        aria-label="<?php esc_attr_e( 'Copy crontab line', 'backupease' ); ?>">
													<?php UiIcons::render( 'copy' ); ?>
													<?php esc_html_e( 'Copy', 'backupease' ); ?>
                                                </button>
                                            </div>
                                            <p class="schedule-cron-caveat description">
												<?php esc_html_e( 'Verify the PHP and wp paths above match what the cron user sees on this server.', 'backupease' ); ?>
												<?php if ( '' !== $backupease_cron_caveat ) { ?>
                                                    <br/>
													<?php echo esc_html( $backupease_cron_caveat ); ?>
												<?php } ?>
                                            </p>
                                        </details>
                                    </div>
                                    <div class="schedule-actions-row">
                                        <button type="button"
                                                class="pwp-act-btn backupease-schedule-run"
                                                data-id="<?php echo esc_attr( $backupease_sched_id ); ?>"
                                                aria-label="<?php esc_attr_e( 'Run schedule now', 'backupease' ); ?>">
											<?php UiIcons::render( 'play' ); ?>
											<?php esc_html_e( 'Run Now', 'backupease' ); ?>
                                        </button>
                                        <button type="button"
                                                class="pwp-act-btn backupease-schedule-edit"
                                                data-id="<?php echo esc_attr( $backupease_sched_id ); ?>"
                                                aria-label="<?php esc_attr_e( 'Edit schedule', 'backupease' ); ?>">
											<?php UiIcons::render( 'edit' ); ?>
											<?php esc_html_e( 'Edit', 'backupease' ); ?>
                                        </button>
                                        <button type="button"
                                                class="pwp-act-btn danger backupease-schedule-delete"
                                                data-id="<?php echo esc_attr( $backupease_sched_id ); ?>"
                                                aria-label="<?php esc_attr_e( 'Delete schedule', 'backupease' ); ?>">
											<?php UiIcons::render( 'trash' ); ?>
                                        </button>
                                        <div class="toggle-wrap backupease-schedule-toggle"
                                             role="switch"
                                             tabindex="0"
                                             aria-checked="<?php echo esc_attr( $backupease_sched_enabled ? 'true' : 'false' ); ?>"
                                             aria-label="<?php esc_attr_e( 'Toggle schedule', 'backupease' ); ?>"
                                             title="<?php esc_attr_e( 'Enable/disable schedule', 'backupease' ); ?>"
                                             data-id="<?php echo esc_attr( $backupease_sched_id ); ?>">
                                            <div class="<?php echo esc_attr( 'toggle-track' . ( $backupease_sched_enabled ? ' on' : '' ) ); ?>"
                                                 aria-hidden="true">
                                                <div class="toggle-thumb"></div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
							<?php } ?>
						<?php } ?>
                    </div>

                    <div class="pwp-section-head">
                        <button type="button"
                                id="backupease-new-schedule-btn"
                                class="pwp-btn pwp-btn-primary button button-primary"
							<?php disabled( ! $backupease_can_create ); ?>>
							<?php UiIcons::render( 'schedule' ); ?>
							<?php esc_html_e( 'New Schedule', 'backupease' ); ?>
                        </button>
                    </div>
                </div>

            </div>

            <!-- Restore Tab -->
            <div id="restore" class="pwp-tab-content">
                <div class="backupease-section">

                    <div class="pwp-form-card">
                        <div class="pwp-form-card-head">
							<?php UiIcons::render( 'restore' ); ?>
                            <h3><?php esc_html_e( 'Restore Your Site', 'backupease' ); ?></h3>
                        </div>
                        <div class="pwp-form-card-body">
                            <p><?php esc_html_e( 'Put your site back to how it was when a backup was taken. Your current database is kept aside during the restore, so you can undo it afterwards if the result is not what you expected.', 'backupease' ); ?></p>
                            <p class="backupease-restore-note"><?php esc_html_e( 'Restoring replaces your files and database. Nothing is changed until the restore is ready to swap everything over, and if it fails halfway your site is put back the way it was.', 'backupease' ); ?></p>
                        </div>
                    </div>

                    <div id="backupease-restore-progress" class="pwp-form-card" style="display: none;">
                        <div class="pwp-form-card-head">
							<?php UiIcons::render( 'refresh' ); ?>
                            <h3><?php esc_html_e( 'Restore In Progress', 'backupease' ); ?></h3>
                        </div>
                        <div class="pwp-form-card-body">
                            <div class="progress-wrap">
                                <div class="progress-label">
                                    <span id="backupease-restore-phase"><?php esc_html_e( 'Getting ready', 'backupease' ); ?></span>
                                    <span id="backupease-restore-percent">0%</span>
                                </div>
                                <div class="progress-bar-track">
                                    <div class="progress-bar-fill" id="backupease-restore-bar" style="width: 0%;"></div>
                                </div>
                            </div>
                            <p id="backupease-restore-detail" class="backupease-restore-detail"></p>
                            <button type="button" class="pwp-btn pwp-btn-secondary button" id="backupease-restore-cancel">
								<?php UiIcons::render( 'stop' ); ?>
								<?php esc_html_e( 'Stop and put my site back', 'backupease' ); ?>
                            </button>
                        </div>
                    </div>

                    <div id="backupease-restore-result" class="pwp-form-card" style="display: none;">
                        <div class="pwp-form-card-head">
							<?php UiIcons::render( 'check' ); ?>
                            <h3 id="backupease-restore-result-title"><?php esc_html_e( 'Restore Finished', 'backupease' ); ?></h3>
                        </div>
                        <div class="pwp-form-card-body">
                            <p id="backupease-restore-result-message"></p>
                            <div id="backupease-restore-result-actions" class="pwp-action-group" style="display: none;">
                                <button type="button" class="pwp-btn pwp-btn-primary button button-primary" id="backupease-restore-keep">
									<?php UiIcons::render( 'check' ); ?>
									<?php esc_html_e( 'Keep this restore', 'backupease' ); ?>
                                </button>
                                <button type="button" class="pwp-btn pwp-btn-secondary button" id="backupease-restore-undo">
									<?php UiIcons::render( 'refresh' ); ?>
									<?php esc_html_e( 'Undo the restore', 'backupease' ); ?>
                                </button>
                            </div>
                            <button type="button" class="pwp-btn pwp-btn-secondary button" id="backupease-restore-dismiss" style="display: none;">
								<?php esc_html_e( 'Close', 'backupease' ); ?>
                            </button>
                        </div>
                    </div>

                    <div id="backupease-restore-confirm" class="pwp-form-card" style="display: none;">
                        <div class="pwp-form-card-head">
							<?php UiIcons::render( 'warning' ); ?>
                            <h3><?php esc_html_e( 'Confirm Restore', 'backupease' ); ?></h3>
                        </div>
                        <div class="pwp-form-card-body">
                            <p id="backupease-restore-confirm-target"></p>
                            <div class="pwp-field-group">
                                <label class="pwp-field-label">
                                    <input type="checkbox" id="backupease-restore-include-db" checked />
									<?php esc_html_e( 'Restore the database', 'backupease' ); ?>
                                </label>
                            </div>
                            <div class="pwp-field-group">
                                <label class="pwp-field-label">
                                    <input type="checkbox" id="backupease-restore-include-files" checked />
									<?php esc_html_e( 'Restore the files', 'backupease' ); ?>
                                </label>
                            </div>
                            <div class="pwp-action-group">
                                <button type="button" class="pwp-btn pwp-btn-primary button button-primary" id="backupease-restore-go">
									<?php UiIcons::render( 'restore' ); ?>
									<?php esc_html_e( 'Start the restore', 'backupease' ); ?>
                                </button>
                                <button type="button" class="pwp-btn pwp-btn-secondary button" id="backupease-restore-abort">
									<?php esc_html_e( 'Cancel', 'backupease' ); ?>
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="pwp-form-card">
                        <div class="pwp-form-card-head">
							<?php UiIcons::render( 'archive' ); ?>
                            <h3><?php esc_html_e( 'Available Backups', 'backupease' ); ?></h3>
                        </div>
                        <div class="pwp-form-card-body">
                            <div class="pwp-table-wrap" id="backupease-restore-list">
                                <span class="spinner is-active" style="float: none; margin: 0;"></span>
                            </div>
                        </div>
                    </div>

					<?php do_action( 'backupease_restore_tab_after_list' ); ?>

                </div>
            </div>

            <!-- Backup Log Tab -->
            <div id="backup-log" class="pwp-tab-content">

                <!-- Stats cards -->
                <div class="log-stats" id="backupease-log-stats">
                    <div class="log-stat">
                        <div class="log-stat-val" id="log-stat-total">
                            <span class="spinner is-active" style="float: none; margin: 0;"></span>
                        </div>
                        <div class="log-stat-lbl"><?php esc_html_e( 'Total Backups', 'backupease' ); ?></div>
                    </div>
                    <div class="log-stat">
                        <div class="log-stat-val" id="log-stat-successful" style="color: var(--be-moss);">-</div>
                        <div class="log-stat-lbl"><?php esc_html_e( 'Successful', 'backupease' ); ?></div>
                    </div>
                    <div class="log-stat">
                        <div class="log-stat-val" id="log-stat-warnings" style="color: var(--be-amber);">-</div>
                        <div class="log-stat-lbl"><?php esc_html_e( 'Warnings', 'backupease' ); ?></div>
                    </div>
                    <div class="log-stat">
                        <div class="log-stat-val" id="log-stat-failed" style="color: var(--be-danger);">-</div>
                        <div class="log-stat-lbl"><?php esc_html_e( 'Failed', 'backupease' ); ?></div>
                    </div>
                </div>

                <!-- Filter bar (no search per design) -->
                <div class="log-filter-bar" id="backupease-log-filter-bar">
                    <select id="backuplog-filter-type" class="pwp-field-select">
                        <option value="all"><?php esc_html_e( 'All Types', 'backupease' ); ?></option>
                        <option value="full"><?php esc_html_e( 'Full', 'backupease' ); ?></option>
                        <option value="database"><?php esc_html_e( 'Database', 'backupease' ); ?></option>
                        <option value="files"><?php esc_html_e( 'Files', 'backupease' ); ?></option>
                    </select>
                    <select id="backuplog-filter-status" class="pwp-field-select">
                        <option value="all"><?php esc_html_e( 'All Statuses', 'backupease' ); ?></option>
                        <option value="success"><?php esc_html_e( 'Success', 'backupease' ); ?></option>
                        <option value="warning"><?php esc_html_e( 'Warning', 'backupease' ); ?></option>
                        <option value="failed"><?php esc_html_e( 'Failed', 'backupease' ); ?></option>
                    </select>
                    <select id="backuplog-filter-storage" class="pwp-field-select">
                        <option value="all"><?php esc_html_e( 'All Storage', 'backupease' ); ?></option>
                    </select>
                </div>

                <!-- Backup history table -->
                <div id="backupease-log-table-container">
                    <div class="pwp-table-wrap" style="position: relative;">
                        <table class="pwp-data-table">
                            <thead>
                            <tr>
                                <th><?php esc_html_e( 'Date & Time', 'backupease' ); ?></th>
                                <th><?php esc_html_e( 'Type', 'backupease' ); ?></th>
                                <th><?php esc_html_e( 'Size', 'backupease' ); ?></th>
                                <th><?php esc_html_e( 'Duration', 'backupease' ); ?></th>
                                <th><?php esc_html_e( 'Method', 'backupease' ); ?></th>
                                <th><?php esc_html_e( 'Storage', 'backupease' ); ?></th>
                                <th><?php esc_html_e( 'Status', 'backupease' ); ?></th>
                                <th><?php esc_html_e( 'Actions', 'backupease' ); ?></th>
                            </tr>
                            </thead>
                            <tbody id="backupease-log-tbody">
                            <tr>
                                <td colspan="8" style="text-align: center; padding: 40px 16px;">
                                    <span class="spinner is-active" style="float: none; margin: 0 8px 0 0;"></span>
									<?php esc_html_e( 'Loading backups…', 'backupease' ); ?>
                                </td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Activity Log (general plugin log, kept below the table) -->
                <div class="backupease-card" style="margin-top: 28px;">
                    <div class="backupease-card-header">
                        <h3 class="card-label"><?php UiIcons::render( 'log' );
							esc_html_e( 'Activity Log', 'backupease' ); ?></h3>
                        <div class="backupease-log-actions">
                            <button type="button" id="refresh-log-btn" class="button button-secondary button-small pwp-btn-sm">
								<?php UiIcons::render( 'refresh' ); ?>
								<?php esc_html_e( 'Refresh', 'backupease' ); ?>
                            </button>
                            <button type="button" id="copy-log-btn" class="button button-secondary button-small pwp-btn-sm" title="<?php esc_attr_e( 'Copy to clipboard', 'backupease' ); ?>">
								<?php UiIcons::render( 'copy' ); ?>
								<?php esc_html_e( 'Copy', 'backupease' ); ?>
                            </button>
                            <button type="button" id="copy-system-info-btn" class="button button-secondary button-small pwp-btn-sm" title="<?php esc_attr_e( 'Copy PHP, WordPress and backup details for a support ticket', 'backupease' ); ?>">
								<?php UiIcons::render( 'copy' ); ?>
								<?php esc_html_e( 'Copy system info', 'backupease' ); ?>
                            </button>
                            <a id="download-log-btn" class="button button-secondary button-small pwp-btn-sm" href="#">
								<?php UiIcons::render( 'download' ); ?>
								<?php esc_html_e( 'Download', 'backupease' ); ?>
                            </a>
                            <button type="button" id="clear-log-btn" class="button button-secondary button-small pwp-btn-sm">
								<?php UiIcons::render( 'trash' ); ?>
								<?php esc_html_e( 'Clear Log', 'backupease' ); ?>
                            </button>
                        </div>
                    </div>
                    <div class="backupease-card-body backupease-log-container">
                        <div id="backupease-log-loading">
                            <span class="spinner is-active" style="float: none; margin: 0 5px 0 0;"></span>
							<?php esc_html_e( 'Loading log...', 'backupease' ); ?>
                        </div>
                        <textarea id="backupease-system-info-text" class="backupease-log-textarea" rows="8" readonly style="display: none;"></textarea>
                        <textarea id="backupease-log-textarea" class="backupease-log-textarea" readonly style="display: none;"></textarea>
                    </div>
                </div>

            </div>

            <!-- Settings Tab -->
            <div id="settings" class="pwp-tab-content">
                <form id="backupease-settings-form" method="post">

                    <div class="pwp-settings-layout">

                        <nav class="pwp-settings-sidebar">
                            <button type="button" class="pwp-settings-nav-btn active" data-settings-panel="general">
                                <span class="settings-nav-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm7.94-2.06a7.5 7.5 0 0 0 .06-1 7.5 7.5 0 0 0-.06-.94l2.03-1.58a.48.48 0 0 0 .12-.62l-1.92-3.32a.5.5 0 0 0-.61-.22l-2.39.96a7 7 0 0 0-1.62-.94l-.36-2.54A.48.48 0 0 0 15 3h-3.84a.48.48 0 0 0-.48.41l-.36 2.54a7 7 0 0 0-1.62.94l-2.39-.96a.5.5 0 0 0-.61.22L3.78 9.47a.48.48 0 0 0 .12.62l2.03 1.58A7.5 7.5 0 0 0 5.87 12a7.5 7.5 0 0 0 .06.94l-2.03 1.58a.48.48 0 0 0-.12.62l1.92 3.32a.5.5 0 0 0 .61.22l2.39-.96a7 7 0 0 0 1.62.94l.36 2.54c.07.24.28.41.48.41H15a.48.48 0 0 0 .48-.41l.36-2.54a7 7 0 0 0 1.62-.94l2.39.96a.5.5 0 0 0 .61-.22l1.92-3.32a.48.48 0 0 0-.12-.62z"/>
                                    </svg>
                                </span>
								<?php esc_html_e( 'General', 'backupease' ); ?>
                            </button>
                            <button type="button" class="pwp-settings-nav-btn" data-settings-panel="storage">
                                <span class="settings-nav-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 0 1 0 9z"/>
                                    </svg>
                                </span>
								<?php esc_html_e( 'Storage', 'backupease' ); ?>
                            </button>
                            <button type="button" class="pwp-settings-nav-btn" data-settings-panel="retention">
                                <span class="settings-nav-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M21 8v13H3V8M1 3h22v5H1zM10 12h4"/>
                                    </svg>
                                </span>
								<?php esc_html_e( 'Retention', 'backupease' ); ?>
                            </button>
                            <button type="button" class="pwp-settings-nav-btn" data-settings-panel="notifications">
                                <span class="settings-nav-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>
                                    </svg>
                                </span>
								<?php esc_html_e( 'Notifications', 'backupease' ); ?>
                            </button>
                            <button type="button" class="pwp-settings-nav-btn" data-settings-panel="compression">
                                <span class="settings-nav-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7zm0 0v5h5M9 13h6M9 17h4"/>
                                    </svg>
                                </span>
								<?php esc_html_e( 'Compression', 'backupease' ); ?>
                            </button>
                            <button type="button" class="pwp-settings-nav-btn" data-settings-panel="cleanup">
                                <span class="settings-nav-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/>
                                    </svg>
                                </span>
								<?php esc_html_e( 'Cleanup', 'backupease' ); ?>
                            </button>
                            <button type="button" class="pwp-settings-nav-btn" data-settings-panel="safety">
                                <span class="settings-nav-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                                    </svg>
                                </span>
								<?php esc_html_e( 'Safety', 'backupease' ); ?>
                            </button>
                            <button type="button" class="pwp-settings-nav-btn" data-settings-panel="emergency">
                                <span class="settings-nav-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="4"/><path d="M4.93 4.93l4.24 4.24M14.83 14.83l4.24 4.24M14.83 9.17l4.24-4.24M4.93 19.07l4.24-4.24"/>
                                    </svg>
                                </span>
								<?php esc_html_e( 'Emergency restore', 'backupease' ); ?>
                            </button>
                        </nav>

                        <div class="pwp-settings-panels">

                            <!-- General Panel -->
                            <div id="settings-panel-general" class="pwp-settings-panel active">
                                <div class="backupease-card pwp-form-card">
                                    <div class="backupease-card-header pwp-form-card-head">
										<?php UiIcons::render( 'settings' ); ?>
                                        <h3 class="card-label"><?php esc_html_e( 'General Settings', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body pwp-form-card-body">

                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Server Resource Aggressiveness', 'backupease' ); ?></div>
                                            <select name="backupease[aggressiveness]" id="aggressiveness" class="pwp-field-select">
                                                <option value="low" <?php selected( $backupease_aggressiveness, 'low' ); ?>><?php esc_html_e( 'Low - Minimal Server Load', 'backupease' ); ?></option>
                                                <option value="medium" <?php selected( $backupease_aggressiveness, 'medium' ); ?>><?php esc_html_e( 'Medium - Balanced Performance', 'backupease' ); ?></option>
                                                <option value="high" <?php selected( $backupease_aggressiveness, 'high' ); ?>><?php esc_html_e( 'High - Maximum Speed', 'backupease' ); ?></option>
                                            </select>
                                            <p class="description"><?php esc_html_e( 'Controls batch sizes, chunk sizes, and how much disk activity the backup is allowed. "Low" holds reading and writing together to 8 MB/s, which suits shared hosting with strict resource limits. A backup will take longer on "Low".', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Max Log File Size', 'backupease' ); ?></div>
                                            <div class="field-input-row">
                                                <input type="number" name="backupease[log_max_size_mb]" id="log-max-size-mb" value="<?php echo esc_attr( $backupease_settings['log_max_size_mb'] ?? 2 ); ?>" min="1" max="50" class="pwp-field-input"/>
                                                <span class="field-suffix"><?php esc_html_e( 'MB', 'backupease' ); ?></span>
                                            </div>
                                            <p class="description"><?php esc_html_e( 'Maximum log file size before it is rotated (1–50 MB). Default: 2 MB.', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'WP-CLI Path', 'backupease' ); ?></div>
                                            <div class="field-input-row">
                                                <input type="text" name="backupease[wpcli_path]" id="wpcli-path" value="<?php echo esc_attr( $backupease_settings['wpcli_path'] ?? '' ); ?>" class="pwp-field-input field-input--mono" placeholder="<?php echo esc_attr( $backupease_wpcli_path_hint ); ?>"/>
                                                <button type="button" class="pwp-btn-sm backupease-wpcli-browse" style="white-space: nowrap; flex-shrink: 0;">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.35-4.35"/>
                                                    </svg>
													<?php esc_html_e( 'Browse', 'backupease' ); ?>
                                                </button>
                                            </div>
                                            <div id="backupease-wpcli-browser"></div>
                                            <p class="description">
												<?php
												echo esc_html( sprintf(
												/* translators: %s: example WP-CLI path for this server's platform */
													__( 'Absolute path to the WP-CLI executable on this server (e.g. %s).', 'backupease' ),
													$backupease_wpcli_path_hint
												) );
												?>
                                            </p>
											<?php if ( $backupease_wpcli_available ) { ?>
                                                <div class="field-status-ok">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M20 6L9 17l-5-5"/>
                                                    </svg>
													<?php
													echo esc_html( sprintf(
													/* translators: %s: WP-CLI absolute path */
														__( 'WP-CLI detected at %s', 'backupease' ),
														$backupease_settings['wpcli_path'] ?? ''
													) );
													?>
                                                </div>
											<?php } else { ?>
                                                <div style="margin-top: 4px;">
                                                    <button type="button" id="backupease-redetect-wpcli-btn" class="pwp-btn-sm">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                            <path d="M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.35-4.35"/>
                                                        </svg>
														<?php esc_html_e( 'Redetect WP-CLI', 'backupease' ); ?>
                                                    </button>
                                                    <span id="backupease-redetect-result" style="display: none;"></span>
                                                </div>
											<?php } ?>
                                        </div>

										<?php if ( current_user_can( 'manage_privacy_options' ) ) { ?>
                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Privacy Policy', 'backupease' ); ?></div>
                                            <p class="description"><?php esc_html_e( 'BackupEase adds suggested text about backups to the WordPress Privacy Policy Guide.', 'backupease' ); ?></p>
                                            <div>
                                                <a href="<?php echo esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ); ?>" class="pwp-btn-sm"><?php esc_html_e( 'View suggested text', 'backupease' ); ?></a>
                                            </div>
                                        </div>
										<?php } ?>

                                    </div>
                                </div>
                            </div>

                            <!-- Storage Panel -->
                            <div id="settings-panel-storage" class="pwp-settings-panel">
                                <div class="backupease-card pwp-form-card">
                                    <div class="backupease-card-header pwp-form-card-head">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="be-icon">
                                            <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 0 1 0 9z"/>
                                        </svg>
                                        <h3 class="card-label"><?php esc_html_e( 'Storage Destinations', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body pwp-form-card-body">
                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Storage Destinations', 'backupease' ); ?></div>
                                            <div class="storage-grid">
                                                <div class="storage-card <?php echo ( $backupease_settings['storage_local'] ?? true ) ? 'selected' : ''; ?>" data-storage="local">
                                                    <div class="storage-card-check">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                                            <polyline points="5 12 10 17 19 7"/>
                                                        </svg>
                                                    </div>
                                                    <div class="storage-card-icon">
														<?php echo wp_kses( \BackupEase\Icons::get( 'local' ), Icons::get_allowed_svg_tags() ); ?>
                                                    </div>
                                                    <div class="storage-card-label"><?php esc_html_e( 'Local Server', 'backupease' ); ?></div>
                                                    <input type="checkbox" id="storage-local" name="backupease[storage_local]" value="1" data-show-section="#local-retention-settings" style="display: none;" <?php checked( $backupease_settings['storage_local'] ?? true, true ); ?> />
                                                </div>
                                                <div class="storage-card <?php echo ( $backupease_settings['storage_googledrive'] ?? false ) ? 'selected' : ''; ?>" data-storage="googledrive">
                                                    <div class="storage-card-check">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                                            <polyline points="5 12 10 17 19 7"/>
                                                        </svg>
                                                    </div>
                                                    <div class="storage-card-icon">
														<?php echo wp_kses( \BackupEase\Icons::get( 'google-drive' ), Icons::get_allowed_svg_tags() ); ?>
                                                    </div>
                                                    <div class="storage-card-label"><?php esc_html_e( 'Google Drive', 'backupease' ); ?></div>
                                                    <input type="checkbox" id="storage-googledrive" name="backupease[storage_googledrive]" value="1" data-show-section="#googledrive-retention-settings" style="display: none;" <?php checked( $backupease_settings['storage_googledrive'] ?? false, true ); ?> />
                                                </div>
												<?php do_action( 'backupease_settings_storage_destinations', $backupease_settings ); ?>
												<?php
												if ( ! Plugin::is_pro_active() ) {
													Plugin::render_locked_storage_destinations();
												}
												?>
                                            </div>
                                            <p class="description"><?php esc_html_e( 'Select one or more storage destinations for your backups. You can store backups in multiple locations simultaneously.', 'backupease' ); ?></p>
											<?php if ( ! Plugin::is_pro_active() ) { ?>
                                                <p class="description"><?php esc_html_e( 'FTP, SFTP, OneDrive and Dropbox destinations are part of BackupEase Pro.', 'backupease' ); ?></p>
											<?php } ?>
                                        </div>
                                    </div>
                                </div>

                                <div id="googledrive-settings" style="display: none;">
									<?php
									$backupease_gd_redirect_uri      = rest_url( 'backupease/v1/google/callback' );
									$backupease_gd_client_id_val     = $backupease_settings['google_drive_client_id'] ?? '';
									$backupease_gd_client_secret_val = $backupease_settings['google_drive_client_secret'] ?? '';
									$backupease_gd_folder_id_val     = $backupease_settings['google_drive_folder_id'] ?? '';
									$backupease_gd_has_token         = ! empty( $backupease_settings['google_drive_token'] );
									$backupease_gd_auth_error        = $backupease_settings['google_drive_auth_error'] ?? '';
									$backupease_gd_has_creds         = '' !== $backupease_gd_client_id_val && '' !== $backupease_gd_client_secret_val;
									$backupease_gd_connected         = $backupease_gd_has_token && '' === $backupease_gd_auth_error;
									$backupease_gd_error_state       = $backupease_gd_has_token && '' !== $backupease_gd_auth_error;
									// Jump past the Cloud Console walkthrough once credentials are
									// stored. Both remaining unhealthy states are fixed at step 6 - no
									// account authorized yet, or a stored token the provider rejected -
									// and neither is helped by re-reading how to create a project.
									$backupease_gd_start_step        = ( $backupease_gd_has_creds && ! $backupease_gd_connected ) ? 6 : 1;

									// Same five-state vocabulary every Pro provider card uses, so the
									// banner reads identically across the whole Storage tab. Only four
									// states are reachable here: Google Drive proves itself with a live
									// OAuth token, so "saved" (complete but unverified credentials) - the
									// state that exists for FTP/SFTP/S3 - can never apply.
									if ( ! empty( \BackupEase\Plugin::get_unreadable_secret_fields() ) ) {
										$backupease_gd_status = [
											'state'       => 'error',
											'title'       => __( 'Google Drive is not working', 'backupease' ),
											'description' => __( 'Your Google Drive connection could not be read, probably because the site security keys changed. Enter your Client Secret again below if it is empty, then reconnect.', 'backupease' ),
										];
									} elseif ( $backupease_gd_connected ) {
										// Naming the account is the whole point of the connected banner
										// on a site whose owner has more than one Google login: without
										// it the only way to find out which one is holding the backups
										// is to disconnect and watch the consent screen. Sites that
										// connected before the account was recorded fall back to the
										// original wording until the next health check fills it in.
										$backupease_gd_account = $backupease_settings['google_drive_account'] ?? '';

										if ( '' !== $backupease_gd_account ) {
											$backupease_gd_description = sprintf(
												/* translators: %s: email address of the connected Google account */
												__( 'Signed in as %s. Backups will be uploaded to this account after each run.', 'backupease' ),
												$backupease_gd_account
											);
										} else {
											$backupease_gd_description = __( 'Backups will be uploaded to your Google Drive after each run.', 'backupease' );
										}

										$backupease_gd_status = [
											'state'       => 'connected',
											'title'       => __( 'Connected to Google Drive', 'backupease' ),
											'description' => $backupease_gd_description,
										];
									} elseif ( $backupease_gd_error_state ) {
										$backupease_gd_status = [
											'state'       => 'error',
											'title'       => __( 'Google Drive is not working', 'backupease' ),
											'description' => $backupease_gd_auth_error,
										];
									} elseif ( $backupease_gd_has_creds ) {
										$backupease_gd_status = [
											'state'       => 'not_connected',
											'title'       => __( 'Not connected to Google Drive', 'backupease' ),
											'description' => __( 'Your Client ID and Client Secret are saved, but no Google account has authorized access. Finish the setup below to sign in and grant permission.', 'backupease' ),
										];
									} else {
										$backupease_gd_status = [
											'state'       => 'unconfigured',
											'title'       => __( 'Setup not finished', 'backupease' ),
											'description' => __( 'Google Drive needs an OAuth Client ID and Client Secret from a Google Cloud project. The guided setup below walks through creating them.', 'backupease' ),
										];
									}
									$backupease_gd_site_name         = get_bloginfo( 'name' );
									$backupease_gd_admin_email       = get_option( 'admin_email' );
									$backupease_gd_site_host         = wp_parse_url( home_url(), PHP_URL_HOST );
									$backupease_gd_app_name_value    = sprintf(
									/* translators: %s: WordPress site name */
										esc_html__( 'BackupEase Backup for %s', 'backupease' ),
										$backupease_gd_site_name
									);
									?>
                                    <div class="backupease-card gd-wizard-card pwp-form-card" data-mode="wizard" data-current-step="<?php echo esc_attr( (string) $backupease_gd_start_step ); ?>">
                                        <div class="backupease-card-header gd-wizard-header pwp-form-card-head">
                                            <div class="gd-wizard-heading">
												<?php echo wp_kses( \BackupEase\Icons::get( 'google-drive' ), Icons::get_allowed_svg_tags() ); ?>
                                                <h3><?php esc_html_e( 'Google Drive Settings', 'backupease' ); ?></h3>
                                            </div>
											<?php if ( ! $backupease_gd_connected ) { ?>
                                                <button type="button" class="gd-mode-toggle" data-target="advanced">
													<?php \BackupEase\UiIcons::render( 'settings' ); ?>
													<?php esc_html_e( 'Skip to advanced form', 'backupease' ); ?>
                                                </button>
                                                <button type="button" class="gd-mode-toggle" data-target="wizard">
													<?php \BackupEase\UiIcons::render( 'chevron-l' ); ?>
													<?php esc_html_e( 'Return to guided setup', 'backupease' ); ?>
                                                </button>
											<?php } ?>
                                        </div>
                                        <div class="backupease-card-body pwp-form-card-body">

											<?php
											// Shared renderer, so this card carries the same tint, glyph and
											// layout as every Pro provider card below it in this panel.
											//
											// No Reconnect button here, unlike Dropbox: the wizard still
											// renders in the error state (it is not "connected") and its
											// step 6 already holds #connect-googledrive-btn. A second copy
											// would duplicate an id that BackupEase.js binds directly.
											\BackupEase\Plugin::render_provider_status_banner(
												$backupease_gd_status,
												function ( array $status ) {
													if ( 'connected' !== $status['state'] && 'error' !== $status['state'] ) {
														return;
													}
													if ( 'connected' === $status['state'] ) {
														?>
                                                    <button type="button" class="pwp-btn-sm gd-settings-toggle" aria-expanded="false" aria-controls="googledrive-connected-settings-panel">
														<?php \BackupEase\UiIcons::render( 'settings' ); ?>
														<?php esc_html_e( 'Settings', 'backupease' ); ?>
                                                    </button>
														<?php
													}
													?>
                                                    <button type="button" id="disconnect-googledrive-btn" class="pwp-btn-sm">
														<?php \BackupEase\UiIcons::render( 'x' ); ?>
														<?php esc_html_e( 'Disconnect', 'backupease' ); ?>
                                                    </button>
													<?php
												}
											);

											// The wizard is the setup UI, so it stays visible for every
											// unhealthy state - a rejected token is repaired by walking back
											// to the authorize step, not by a separate error panel.
											//
											// is-active and the rail state are emitted here rather than left
											// to the JS controller: it only runs on a click, so a card that
											// opens on step 6 would otherwise render step 1.
											if ( 'connected' !== $backupease_gd_status['state'] ) {
												?>

                                                <div class="gd-wizard-rail" aria-hidden="true">
                                                    <div class="gd-rail-track">
														<?php for ( $backupease_gd_pill = 1; $backupease_gd_pill <= 6; $backupease_gd_pill++ ) { ?>
                                                            <span class="gd-rail-pill<?php echo ( $backupease_gd_pill === $backupease_gd_start_step ) ? ' is-active' : ( ( $backupease_gd_pill < $backupease_gd_start_step ) ? ' is-past' : '' ); ?>" data-step="<?php echo esc_attr( (string) $backupease_gd_pill ); ?>"><?php echo esc_html( (string) $backupease_gd_pill ); ?></span>
														<?php } ?>
                                                    </div>
                                                    <div class="gd-rail-label">
                                                        <span class="gd-rail-current"><?php echo esc_html( (string) $backupease_gd_start_step ); ?></span>
                                                        <span class="gd-rail-of"> / 6</span>
                                                    </div>
                                                </div>

                                                <div class="gd-steps">

                                                    <section class="gd-step<?php echo ( 1 === $backupease_gd_start_step ) ? ' is-active' : ''; ?>" data-step="1">
                                                        <div class="gd-step-eyebrow"><?php esc_html_e( 'Step 1', 'backupease' ); ?></div>
                                                        <h4 class="gd-step-title"><?php esc_html_e( 'Create a Google Cloud project', 'backupease' ); ?></h4>
                                                        <p class="gd-step-body"><?php esc_html_e( 'Head over to Google Cloud Console and create a new project. This is where BackupEase gets its API access.', 'backupease' ); ?></p>
                                                        <a class="pwp-btn-sm gd-step-cta" href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener noreferrer">
															<?php \BackupEase\UiIcons::render( 'upload' ); ?>
															<?php esc_html_e( 'Open Google Cloud Console', 'backupease' ); ?>
                                                        </a>
                                                        <div class="gd-step-actions">
                                                            <span></span>
                                                            <button type="button" class="pwp-btn-sm gd-step-next" data-next="2">
																<?php esc_html_e( 'I created a project', 'backupease' ); ?>
																<?php \BackupEase\UiIcons::render( 'chevron-r' ); ?>
                                                            </button>
                                                        </div>
                                                    </section>

                                                    <section class="gd-step<?php echo ( 2 === $backupease_gd_start_step ) ? ' is-active' : ''; ?>" data-step="2">
                                                        <div class="gd-step-eyebrow"><?php esc_html_e( 'Step 2', 'backupease' ); ?></div>
                                                        <h4 class="gd-step-title"><?php esc_html_e( 'Enable the Google Drive API', 'backupease' ); ?></h4>
                                                        <p class="gd-step-body"><?php esc_html_e( 'Turn on the Drive API for the project you just created so BackupEase can upload files.', 'backupease' ); ?></p>
                                                        <a class="pwp-btn-sm gd-step-cta" href="https://console.cloud.google.com/apis/library/drive.googleapis.com" target="_blank" rel="noopener noreferrer">
															<?php \BackupEase\UiIcons::render( 'upload' ); ?>
															<?php esc_html_e( 'Open Drive API Library', 'backupease' ); ?>
                                                        </a>
                                                        <div class="gd-step-actions">
                                                            <button type="button" class="pwp-btn-sm gd-step-back" data-prev="1">
																<?php \BackupEase\UiIcons::render( 'chevron-l' ); ?>
																<?php esc_html_e( 'Back', 'backupease' ); ?>
                                                            </button>
                                                            <button type="button" class="pwp-btn-sm gd-step-next" data-next="3">
																<?php esc_html_e( 'I enabled the Drive API', 'backupease' ); ?>
																<?php \BackupEase\UiIcons::render( 'chevron-r' ); ?>
                                                            </button>
                                                        </div>
                                                    </section>

                                                    <section class="gd-step<?php echo ( 3 === $backupease_gd_start_step ) ? ' is-active' : ''; ?>" data-step="3">
                                                        <div class="gd-step-eyebrow"><?php esc_html_e( 'Step 3', 'backupease' ); ?></div>
                                                        <h4 class="gd-step-title"><?php esc_html_e( 'Configure the OAuth consent screen', 'backupease' ); ?></h4>
                                                        <p class="gd-step-body"><?php esc_html_e( 'Google needs a consent screen configured before it will hand out credentials. Copy the values below into the matching fields.', 'backupease' ); ?></p>
                                                        <a class="pwp-btn-sm gd-step-cta" href="https://console.cloud.google.com/auth/branding" target="_blank" rel="noopener noreferrer">
															<?php \BackupEase\UiIcons::render( 'upload' ); ?>
															<?php esc_html_e( 'Open Consent Screen Config', 'backupease' ); ?>
                                                        </a>

                                                        <p class="gd-step-tip gd-step-tip--warn"><strong><?php esc_html_e( 'Important: publish your app.', 'backupease' ); ?></strong> <?php esc_html_e( 'While the app is in "Testing" mode, Google disconnects it every 7 days and your backups stop uploading. On the consent screen page, open Audience and click "Publish app" so the status reads "In production". BackupEase only asks for permission to manage the files it creates, so Google does not require a review for this.', 'backupease' ); ?></p>
                                                        <a class="pwp-btn-sm gd-step-cta" href="https://console.cloud.google.com/auth/audience" target="_blank" rel="noopener noreferrer">
															<?php \BackupEase\UiIcons::render( 'upload' ); ?>
															<?php esc_html_e( 'Open Audience Page', 'backupease' ); ?>
                                                        </a>

                                                        <div class="gd-copy-list">
                                                            <div class="gd-copy-row">
                                                                <label class="gd-copy-label"><?php esc_html_e( 'App name', 'backupease' ); ?></label>
                                                                <input type="text" id="gd-consent-app-name" class="gd-copy-value" value="<?php echo esc_attr( $backupease_gd_app_name_value ); ?>" readonly/>
                                                                <button type="button" class="pwp-btn-sm backupease-copy-value" data-target="#gd-consent-app-name">
																	<?php \BackupEase\UiIcons::render( 'copy' ); ?>
                                                                    <span class="gd-copy-btn-label"><?php esc_html_e( 'Copy', 'backupease' ); ?></span>
                                                                </button>
                                                            </div>
                                                            <div class="gd-copy-row">
                                                                <label class="gd-copy-label"><?php esc_html_e( 'User support email', 'backupease' ); ?></label>
                                                                <input type="text" id="gd-consent-support-email" class="gd-copy-value" value="<?php echo esc_attr( $backupease_gd_admin_email ); ?>" readonly/>
                                                                <button type="button" class="pwp-btn-sm backupease-copy-value" data-target="#gd-consent-support-email">
																	<?php \BackupEase\UiIcons::render( 'copy' ); ?>
                                                                    <span class="gd-copy-btn-label"><?php esc_html_e( 'Copy', 'backupease' ); ?></span>
                                                                </button>
                                                            </div>
                                                            <div class="gd-copy-row">
                                                                <label class="gd-copy-label"><?php esc_html_e( 'Authorized domain', 'backupease' ); ?></label>
                                                                <input type="text" id="gd-consent-domain" class="gd-copy-value" value="<?php echo esc_attr( $backupease_gd_site_host ); ?>" readonly/>
                                                                <button type="button" class="pwp-btn-sm backupease-copy-value" data-target="#gd-consent-domain">
																	<?php \BackupEase\UiIcons::render( 'copy' ); ?>
                                                                    <span class="gd-copy-btn-label"><?php esc_html_e( 'Copy', 'backupease' ); ?></span>
                                                                </button>
                                                            </div>
                                                            <div class="gd-copy-row">
                                                                <label class="gd-copy-label"><?php esc_html_e( 'Scope', 'backupease' ); ?></label>
                                                                <input type="text" id="gd-consent-scope" class="gd-copy-value" value="https://www.googleapis.com/auth/drive.file" readonly/>
                                                                <button type="button" class="pwp-btn-sm backupease-copy-value" data-target="#gd-consent-scope">
																	<?php \BackupEase\UiIcons::render( 'copy' ); ?>
                                                                    <span class="gd-copy-btn-label"><?php esc_html_e( 'Copy', 'backupease' ); ?></span>
                                                                </button>
                                                            </div>
                                                        </div>

                                                        <div class="gd-step-actions">
                                                            <button type="button" class="pwp-btn-sm gd-step-back" data-prev="2">
																<?php \BackupEase\UiIcons::render( 'chevron-l' ); ?>
																<?php esc_html_e( 'Back', 'backupease' ); ?>
                                                            </button>
                                                            <button type="button" class="pwp-btn-sm gd-step-next" data-next="4">
																<?php esc_html_e( 'I configured the consent screen', 'backupease' ); ?>
																<?php \BackupEase\UiIcons::render( 'chevron-r' ); ?>
                                                            </button>
                                                        </div>
                                                    </section>

                                                    <section class="gd-step<?php echo ( 4 === $backupease_gd_start_step ) ? ' is-active' : ''; ?>" data-step="4">
                                                        <div class="gd-step-eyebrow"><?php esc_html_e( 'Step 4', 'backupease' ); ?></div>
                                                        <h4 class="gd-step-title"><?php esc_html_e( 'Create the OAuth credentials', 'backupease' ); ?></h4>
                                                        <p class="gd-step-body"><?php esc_html_e( 'Create an OAuth 2.0 Client ID. Choose "Web application" as the type. Then paste the redirect URI below into the "Authorized redirect URIs" list.', 'backupease' ); ?></p>
                                                        <a class="pwp-btn-sm gd-step-cta" href="https://console.cloud.google.com/apis/credentials/oauthclient" target="_blank" rel="noopener noreferrer">
															<?php \BackupEase\UiIcons::render( 'upload' ); ?>
															<?php esc_html_e( 'Open Credentials Page', 'backupease' ); ?>
                                                        </a>

                                                        <div class="gd-copy-row is-highlight">
                                                            <label class="gd-copy-label"><?php esc_html_e( 'Authorized redirect URI', 'backupease' ); ?></label>
                                                            <input type="text" id="gd-redirect-uri-copy" class="gd-copy-value" value="<?php echo esc_attr( $backupease_gd_redirect_uri ); ?>" readonly/>
                                                            <button type="button" class="pwp-btn-sm backupease-copy-value" data-target="#gd-redirect-uri-copy">
																<?php \BackupEase\UiIcons::render( 'copy' ); ?>
                                                                <span class="gd-copy-btn-label"><?php esc_html_e( 'Copy URI', 'backupease' ); ?></span>
                                                            </button>
                                                        </div>

                                                        <div class="gd-step-actions">
                                                            <button type="button" class="pwp-btn-sm gd-step-back" data-prev="3">
																<?php \BackupEase\UiIcons::render( 'chevron-l' ); ?>
																<?php esc_html_e( 'Back', 'backupease' ); ?>
                                                            </button>
                                                            <button type="button" class="pwp-btn-sm gd-step-next" data-next="5">
																<?php esc_html_e( 'I have my Client ID and Secret', 'backupease' ); ?>
																<?php \BackupEase\UiIcons::render( 'chevron-r' ); ?>
                                                            </button>
                                                        </div>
                                                    </section>

                                                    <section class="gd-step<?php echo ( 5 === $backupease_gd_start_step ) ? ' is-active' : ''; ?>" data-step="5">
                                                        <div class="gd-step-eyebrow"><?php esc_html_e( 'Step 5', 'backupease' ); ?></div>
                                                        <h4 class="gd-step-title"><?php esc_html_e( 'Paste your credentials', 'backupease' ); ?></h4>
                                                        <p class="gd-step-body gd-step-body-wizard-only"><?php esc_html_e( 'Copy the Client ID and Client Secret from Google Cloud, then click Test to verify they work.', 'backupease' ); ?></p>

                                                        <div class="gd-redirect-reminder">
                                                            <label class="gd-copy-label"><?php esc_html_e( 'Authorized redirect URI (paste this into Google Cloud):', 'backupease' ); ?></label>
                                                            <div class="gd-copy-row">
                                                                <input type="text" id="gd-redirect-uri-advanced" class="gd-copy-value" value="<?php echo esc_attr( $backupease_gd_redirect_uri ); ?>" readonly/>
                                                                <button type="button" class="pwp-btn-sm backupease-copy-value" data-target="#gd-redirect-uri-advanced">
																	<?php \BackupEase\UiIcons::render( 'copy' ); ?>
                                                                    <span class="gd-copy-btn-label"><?php esc_html_e( 'Copy', 'backupease' ); ?></span>
                                                                </button>
                                                            </div>
                                                        </div>

                                                        <div class="pwp-field-group">
                                                            <div class="pwp-field-label"><?php esc_html_e( 'Client ID', 'backupease' ); ?></div>
                                                            <input type="text" name="backupease[google_drive_client_id]" id="google-drive-client-id" value="<?php echo esc_attr( $backupease_gd_client_id_val ); ?>" class="pwp-field-input" placeholder="<?php esc_attr_e( 'Your OAuth Client ID', 'backupease' ); ?>" autocomplete="off" spellcheck="false"/>
                                                        </div>

                                                        <div class="pwp-field-group">
                                                            <div class="pwp-field-label"><?php esc_html_e( 'Client Secret', 'backupease' ); ?></div>
                                                            <input type="password" name="backupease[google_drive_client_secret]" id="google-drive-client-secret" value="" class="pwp-field-input" placeholder="<?php echo '' !== $backupease_gd_client_secret_val ? esc_attr__( 'Saved, leave blank to keep it', 'backupease' ) : 'GOCSPX-...'; ?>" data-saved="<?php echo '' !== $backupease_gd_client_secret_val ? '1' : '0'; ?>" autocomplete="new-password" spellcheck="false"/>
                                                        </div>

                                                        <div class="pwp-field-group gd-folder-id-group">
                                                            <div class="pwp-field-label">
																<?php esc_html_e( 'Folder ID (Optional)', 'backupease' ); ?>
                                                                <button type="button" class="gd-help-tooltip" aria-label="<?php esc_attr_e( 'What is a folder ID?', 'backupease' ); ?>">
																	<?php \BackupEase\UiIcons::render( 'help' ); ?>
                                                                    <span class="gd-tooltip" role="tooltip"><?php esc_html_e( 'Open the target folder in Google Drive and copy the ID from the URL after /folders/. Leave empty to store backups in the Drive root.', 'backupease' ); ?></span>
                                                                </button>
                                                            </div>
                                                            <input type="text" name="backupease[google_drive_folder_id]" id="google-drive-folder-id" value="<?php echo esc_attr( $backupease_gd_folder_id_val ); ?>" class="pwp-field-input" placeholder="1a2B3c4D5e6F7g8H9i0J" autocomplete="off" spellcheck="false"/>
                                                        </div>

                                                        <div class="gd-test-block">
                                                            <button type="button" class="pwp-btn-sm gd-test-creds-btn">
																<?php \BackupEase\UiIcons::render( 'shield' ); ?>
                                                                <span class="gd-test-label"><?php esc_html_e( 'Test credentials', 'backupease' ); ?></span>
                                                            </button>
                                                            <div class="gd-test-verdict" role="status" aria-live="polite"></div>
                                                        </div>

                                                        <div class="gd-step-actions">
                                                            <button type="button" class="pwp-btn-sm gd-step-back" data-prev="4">
																<?php \BackupEase\UiIcons::render( 'chevron-l' ); ?>
																<?php esc_html_e( 'Back', 'backupease' ); ?>
                                                            </button>
                                                            <button type="button" class="pwp-btn-sm gd-step-next" data-next="6">
																<?php esc_html_e( 'Next: Authorize', 'backupease' ); ?>
																<?php \BackupEase\UiIcons::render( 'chevron-r' ); ?>
                                                            </button>
                                                        </div>
                                                    </section>

                                                    <section class="gd-step<?php echo ( 6 === $backupease_gd_start_step ) ? ' is-active' : ''; ?>" data-step="6">
                                                        <div class="gd-step-eyebrow"><?php esc_html_e( 'Step 6', 'backupease' ); ?></div>
                                                        <h4 class="gd-step-title"><?php esc_html_e( 'Authorize BackupEase', 'backupease' ); ?></h4>
                                                        <p class="gd-step-body"><?php esc_html_e( 'You are all set. Click Connect to open Google\'s consent screen and authorize BackupEase to upload backups to your Drive.', 'backupease' ); ?></p>

                                                        <div class="gd-authorize-block">
                                                            <button type="button" id="connect-googledrive-btn" class="pwp-btn pwp-btn-primary button button-primary" <?php disabled( ! $backupease_gd_has_creds, true ); ?>>
																<?php echo wp_kses( \BackupEase\Icons::get( 'google-drive' ), Icons::get_allowed_svg_tags() ); ?>
																<?php esc_html_e( 'Connect to Google Drive', 'backupease' ); ?>
                                                            </button>
                                                            <p class="description gd-authorize-hint"><?php esc_html_e( 'This will save your settings and redirect you to Google to grant access. You will be brought back here automatically.', 'backupease' ); ?></p>
                                                        </div>

                                                        <div class="gd-step-actions">
                                                            <button type="button" class="pwp-btn-sm gd-step-back" data-prev="5">
																<?php \BackupEase\UiIcons::render( 'chevron-l' ); ?>
																<?php esc_html_e( 'Back', 'backupease' ); ?>
                                                            </button>
                                                            <span></span>
                                                        </div>
                                                    </section>

                                                </div>

												<?php
											} else {
												?>

                                                <div id="googledrive-connected-settings-panel" class="gd-settings-panel" hidden>
                                                    <div class="pwp-field-group gd-folder-id-group">
                                                        <div class="pwp-field-label">
															<?php esc_html_e( 'Folder ID (Optional)', 'backupease' ); ?>
                                                            <button type="button" class="gd-help-tooltip" aria-label="<?php esc_attr_e( 'What is a folder ID?', 'backupease' ); ?>">
																<?php \BackupEase\UiIcons::render( 'help' ); ?>
                                                                <span class="gd-tooltip" role="tooltip"><?php esc_html_e( 'Open the target folder in Google Drive and copy the ID from the URL after /folders/. Leave empty to store backups in the Drive root.', 'backupease' ); ?></span>
                                                            </button>
                                                        </div>
                                                        <input type="text" name="backupease[google_drive_folder_id]" id="google-drive-folder-id-connected" value="<?php echo esc_attr( $backupease_gd_folder_id_val ); ?>" class="pwp-field-input" placeholder="1a2B3c4D5e6F7g8H9i0J" autocomplete="off" spellcheck="false"/>
                                                        <p class="description"><?php esc_html_e( 'Backups will be uploaded here instead of the Drive root. Save Settings after changing this.', 'backupease' ); ?></p>
                                                    </div>
                                                </div>

												<?php
											}
											?>

                                        </div>
                                    </div>
                                </div>

								<?php do_action( 'backupease_settings_storage_sections', $backupease_settings ); ?>
                            </div>

                            <!-- Retention Panel -->
                            <div id="settings-panel-retention" class="pwp-settings-panel">
                                <div class="backupease-card pwp-form-card" id="googledrive-retention-settings" style="<?php echo ( $backupease_settings['storage_googledrive'] ?? false ) ? '' : 'display: none;'; ?>">
                                    <div class="backupease-card-header pwp-form-card-head">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="be-icon">
                                            <path d="M21 8v13H3V8M1 3h22v5H1zM10 12h4"/>
                                        </svg>
                                        <h3 class="card-label"><?php esc_html_e( 'Google Drive Retention', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body pwp-form-card-body">

                                        <p><?php esc_html_e( 'Settings apply when Google Drive is selected as a storage destination.', 'backupease' ); ?></p>

                                        <div class="pwp-field-group">
                                            <label class="backupease-checkbox-label pwp-checkbox-label">
                                                <input type="checkbox" name="backupease[retention_googledrive_enabled]" id="retention-googledrive-enabled" value="1" <?php checked( $backupease_settings['retention_googledrive_enabled'] ?? true, true ); ?> />
												<?php esc_html_e( 'Automatically delete old backups from Google Drive', 'backupease' ); ?>
                                            </label>
                                            <p class="description"><?php esc_html_e( 'Enable automatic cleanup to save space in your Google Drive.', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group" id="retention-googledrive-policy-row">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Retention Policy', 'backupease' ); ?></div>
                                            <select name="backupease[retention_googledrive_policy]" id="retention-googledrive-policy" class="pwp-field-select">
                                                <option value="count" <?php selected( $backupease_settings['retention_googledrive_policy'] ?? 'count', 'count' ); ?>><?php esc_html_e( 'Keep by Count', 'backupease' ); ?></option>
                                                <option value="days" <?php selected( $backupease_settings['retention_googledrive_policy'] ?? 'count', 'days' ); ?>><?php esc_html_e( 'Keep by Age (Days)', 'backupease' ); ?></option>
                                                <option value="both" <?php selected( $backupease_settings['retention_googledrive_policy'] ?? 'count', 'both' ); ?>><?php esc_html_e( 'Keep by Count AND Age', 'backupease' ); ?></option>
                                            </select>
                                            <p class="description"><?php esc_html_e( 'Choose how to manage old Google Drive backups.', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group" id="retention-googledrive-count-row">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Number of Backups to Keep', 'backupease' ); ?></div>
                                            <input type="number" name="backupease[retention_googledrive_count]" id="retention-googledrive-count" value="<?php echo esc_attr( $backupease_settings['retention_googledrive_count'] ?? 10 ); ?>" min="1" max="100" class="pwp-field-input"/>
                                            <p class="description"><?php esc_html_e( 'Keep only the most recent N backups (1-100).', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group" id="retention-googledrive-days-row">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Maximum Age (Days)', 'backupease' ); ?></div>
                                            <input type="number" name="backupease[retention_googledrive_days]" id="retention-googledrive-days" value="<?php echo esc_attr( $backupease_settings['retention_googledrive_days'] ?? 90 ); ?>" min="1" max="365" class="pwp-field-input"/>
                                            <p class="description"><?php esc_html_e( 'Delete backups older than N days (1-365).', 'backupease' ); ?></p>
                                        </div>

                                    </div>
                                </div>

                                <!-- Local Storage Retention -->
                                <div class="backupease-card pwp-form-card" id="local-retention-settings" style="<?php echo ( $backupease_settings['storage_local'] ?? true ) ? '' : 'display: none;'; ?>">
                                    <div class="backupease-card-header pwp-form-card-head">
										<?php UiIcons::render( 'database', 'be-icon' ); ?>
                                        <h3 class="card-label"><?php esc_html_e( 'Local Storage Retention', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body pwp-form-card-body">

                                        <p class="backupease-local-usage"><span class="backupease-badge backupease-badge-success"><?php echo esc_html( \BackupEase\LocalUsage::get_line() ); ?></span></p>

                                        <p><?php esc_html_e( 'This is the rule for manual backups, and the default for schedules set to "Use global setting". Each schedule counts only its own backups, so schedules never delete each other\'s copies. A schedule can set its own rule in its settings.', 'backupease' ); ?></p>

                                        <div class="pwp-field-group">
                                            <label class="backupease-checkbox-label pwp-checkbox-label">
                                                <input type="checkbox" name="backupease[retention_local_enabled]" id="retention-local-enabled" value="1" <?php checked( $backupease_settings['retention_local_enabled'] ?? true, true ); ?> />
												<?php esc_html_e( 'Automatically delete old backups from local storage', 'backupease' ); ?>
                                            </label>
                                            <p class="description"><?php esc_html_e( 'Enable automatic cleanup to save disk space on your server.', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group" id="retention-local-policy-row">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Retention Policy', 'backupease' ); ?></div>
                                            <select name="backupease[retention_local_policy]" id="retention-local-policy" class="pwp-field-select">
                                                <option value="count" <?php selected( $backupease_settings['retention_local_policy'] ?? 'count', 'count' ); ?>><?php esc_html_e( 'Keep by Count', 'backupease' ); ?></option>
                                                <option value="days" <?php selected( $backupease_settings['retention_local_policy'] ?? 'count', 'days' ); ?>><?php esc_html_e( 'Keep by Age (Days)', 'backupease' ); ?></option>
                                                <option value="both" <?php selected( $backupease_settings['retention_local_policy'] ?? 'count', 'both' ); ?>><?php esc_html_e( 'Keep by Count AND Age', 'backupease' ); ?></option>
                                            </select>
                                            <p class="description"><?php esc_html_e( 'Choose how to manage old local backups.', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group" id="retention-local-count-row">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Number of Backups to Keep', 'backupease' ); ?></div>
                                            <input type="number" name="backupease[retention_local_count]" id="retention-local-count" value="<?php echo esc_attr( $backupease_settings['retention_local_count'] ?? 5 ); ?>" min="1" max="100" class="pwp-field-input"/>
                                            <p class="description"><?php esc_html_e( 'Keep only the most recent N backups (1-100).', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group" id="retention-local-days-row">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Maximum Age (Days)', 'backupease' ); ?></div>
                                            <input type="number" name="backupease[retention_local_days]" id="retention-local-days" value="<?php echo esc_attr( $backupease_settings['retention_local_days'] ?? 30 ); ?>" min="1" max="365" class="pwp-field-input"/>
                                            <p class="description"><?php esc_html_e( 'Delete backups older than N days (1-365).', 'backupease' ); ?></p>
                                        </div>

                                    </div>
                                </div>

								<?php do_action( 'backupease_settings_retention_sections', $backupease_settings ); ?>
                            </div>

                            <!-- Notifications Panel -->
                            <div id="settings-panel-notifications" class="pwp-settings-panel">
                                <div class="backupease-card pwp-form-card">
                                    <div class="backupease-card-header pwp-form-card-head">
                                        <span class="dashicons dashicons-email be-icon"></span>
                                        <h3 class="card-label"><?php esc_html_e( 'Email Notifications', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body pwp-form-card-body">

                                        <div class="pwp-field-group">
                                            <label class="toggle-wrap">
                                                <div class="toggle-track <?php echo $backupease_schedule_notify ? 'on' : ''; ?>">
                                                    <div class="toggle-thumb"></div>
                                                </div>
                                                <input type="checkbox" id="schedule-notifications" name="backupease[schedule_notifications]" value="1" <?php checked( $backupease_schedule_notify, true ); ?> />
												<?php esc_html_e( 'Send email notification when any backup completes (or fails)', 'backupease' ); ?>
                                            </label>
                                        </div>

                                        <div class="pwp-field-children<?php echo $backupease_schedule_notify ? '' : ' is-off'; ?>" id="schedule-notifications-children">

                                        <div class="pwp-field-group" id="schedule-notifications-failure-only-row">
                                            <label class="toggle-wrap">
                                                <div class="toggle-track <?php echo $backupease_schedule_notify_failure_only ? 'on' : ''; ?>">
                                                    <div class="toggle-thumb"></div>
                                                </div>
                                                <input type="checkbox" id="schedule-notifications-failure-only" name="backupease[schedule_notifications_failure_only]" value="1" <?php checked( $backupease_schedule_notify_failure_only, true ); ?> />
												<?php esc_html_e( 'Send notifications on failure only (skip successful backups)', 'backupease' ); ?>
                                            </label>
                                        </div>

                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Notification Email', 'backupease' ); ?></div>
                                            <input type="email" multiple id="schedule-email" name="backupease[schedule_email]" value="<?php echo esc_attr( $backupease_schedule_email ); ?>" class="pwp-field-input"/>
                                            <p class="description"><?php esc_html_e( 'Email address to receive backup notifications. Separate several addresses with commas.', 'backupease' ); ?></p>
                                            <p>
                                                <button type="button" class="button" id="send-test-email-btn" data-nonce="<?php echo esc_attr( wp_create_nonce( 'backupease_send_test_email' ) ); ?>"><?php esc_html_e( 'Send test email', 'backupease' ); ?></button>
                                                <span id="send-test-email-result" class="description" role="status"></span>
                                            </p>
                                        </div>

                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Email Appearance', 'backupease' ); ?></div>
                                            <select name="backupease[schedule_email_theme]" id="schedule-email-theme" class="pwp-field-select">
                                                <option value="auto" <?php selected( $backupease_schedule_email_theme, 'auto' ); ?>><?php esc_html_e( 'Auto - match the mail app\'s theme', 'backupease' ); ?></option>
                                                <option value="light" <?php selected( $backupease_schedule_email_theme, 'light' ); ?>><?php esc_html_e( 'Light', 'backupease' ); ?></option>
                                                <option value="dark" <?php selected( $backupease_schedule_email_theme, 'dark' ); ?>><?php esc_html_e( 'Dark', 'backupease' ); ?></option>
                                            </select>
                                            <p class="description"><?php esc_html_e( 'Color theme for backup notification emails. "Auto" follows the recipient\'s WordPress admin theme when known, otherwise the mail app\'s own dark mode setting.', 'backupease' ); ?></p>
                                        </div>

                                        </div>

                                        <div class="pwp-field-group missed-backup-notice-field">
                                            <label class="toggle-wrap">
												<?php $backupease_missed_on = BackupEase\Features\Scheduler::is_missed_notice_enabled(); ?>
                                                <div class="toggle-track <?php echo $backupease_missed_on ? 'on' : ''; ?>">
                                                    <div class="toggle-thumb"></div>
                                                </div>
                                                <input type="checkbox" id="missed-backup-notice" name="backupease[missed_backup_notice]" value="1" <?php checked( $backupease_missed_on, true ); ?> />
												<?php esc_html_e( 'Warn me on this page when a scheduled backup was missed', 'backupease' ); ?>
                                            </label>
                                            <p class="description"><?php esc_html_e( 'On by default. Shows a notice when a schedule has not produced a backup for twice its interval, or WP-Cron runs it more than 15 minutes late.', 'backupease' ); ?></p>
                                        </div>

                                    </div>
                                </div>
                            </div>

                            <!-- Compression Panel -->
                            <div id="settings-panel-compression" class="pwp-settings-panel">
                                <div class="backupease-card pwp-form-card">
                                    <div class="backupease-card-header pwp-form-card-head">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7zm0 0v5h5M9 13h6M9 17h4"/>
                                        </svg>
                                        <h3 class="card-label"><?php esc_html_e( 'Compression Format', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body pwp-form-card-body">
                                        <p><?php esc_html_e( 'Choose the archive format for backups. Zstandard (zstd) offers faster compression and smaller archives than ZIP, but requires the zstd binary or PHP extension on the server.', 'backupease' ); ?></p>
                                        <?php
                                        // A format the server cannot build is shown greyed out and cannot be picked, so the
                                        // saved choice never silently falls back to ZIP. This plugin only writes ZIP, so a tar
                                        // format is offered only when Pro is there to build it and answers for the format.
                                        $backupease_has_tar_builder = false !== has_filter( 'backupease_compression_format_available' );
                                        $backupease_zstd_available  = $backupease_has_tar_builder && (bool) apply_filters( 'backupease_compression_format_available', false, 'zstd' );
                                        $backupease_format_saved   = is_string( $backupease_settings['compression_format'] ?? null ) ? $backupease_settings['compression_format'] : 'zip';
                                        if ( 'zstd' === $backupease_format_saved && ! $backupease_zstd_available ) {
                                            $backupease_format_saved = 'zip';
                                        } elseif ( ! in_array( $backupease_format_saved, [ 'zip', 'zstd' ], true ) && ! (bool) apply_filters( 'backupease_compression_format_available', false, $backupease_format_saved ) ) {
                                            $backupease_format_saved = 'zip';
                                        }
                                        ?>
                                        <div class="pwp-field-group">
                                            <div class="type-card-radio-list">
                                                <label class="type-card type-card-radio <?php echo ( 'zip' === $backupease_format_saved ) ? 'selected' : ''; ?>">
                                                    <span class="type-radio"><span class="type-radio-dot"></span></span>
                                                    <span class="type-card-radio-body">
                                                        <span class="type-card-radio-title">ZIP</span>
                                                        <span class="type-card-radio-desc"><?php esc_html_e( 'Default. Compatible with all servers and extraction tools.', 'backupease' ); ?></span>
                                                    </span>
                                                    <input type="radio" name="backupease[compression_format]" value="zip" <?php checked( $backupease_format_saved, 'zip' ); ?> />
                                                </label>
                                                <label class="type-card type-card-radio <?php echo ( 'zstd' === $backupease_format_saved ) ? 'selected' : ''; ?> <?php echo $backupease_zstd_available ? '' : 'is-disabled'; ?>">
                                                    <span class="type-radio"><span class="type-radio-dot"></span></span>
                                                    <span class="type-card-radio-body">
                                                        <span class="type-card-radio-title">Zstandard (zstd) &mdash; .tar.zst</span>
                                                        <span class="type-card-radio-desc"><?php esc_html_e( 'Faster compression, smaller archives. Requires system zstd binary or PHP zstd extension.', 'backupease' ); ?></span>
                                                        <?php if ( ! $backupease_zstd_available ) { ?>
                                                            <span class="field-status-err">
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                                                                <?php
                                                                if ( $backupease_has_tar_builder ) {
                                                                    esc_html_e( 'Not available on this server.', 'backupease' );
                                                                } else {
                                                                    esc_html_e( 'Requires BackupEase Pro.', 'backupease' );
                                                                }
                                                                ?>
                                                            </span>
                                                        <?php } ?>
                                                    </span>
                                                    <input type="radio" name="backupease[compression_format]" value="zstd" <?php checked( $backupease_format_saved, 'zstd' ); ?> <?php disabled( ! $backupease_zstd_available ); ?> />
                                                </label>
                                                <?php do_action( 'backupease_compression_formats', array_merge( $backupease_settings, [ 'compression_format' => $backupease_format_saved ] ) ); ?>
                                            </div>
                                            <?php if ( $backupease_zstd_available ) { ?>
                                                <div class="field-status-ok" style="margin-top: 4px;">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M20 6L9 17l-5-5"/>
                                                    </svg>
                                                    <?php esc_html_e( 'System zstd binary detected. fast system path will be used.', 'backupease' ); ?>
                                                </div>
                                            <?php } ?>
                                        </div>
										<?php do_action( 'backupease_compression_options', $backupease_settings ); ?>
                                    </div>
                                </div>
								<?php do_action( 'backupease_settings_sections', $backupease_settings ); ?>
                            </div>

                            <!-- Cleanup Panel -->
                            <div id="settings-panel-cleanup" class="pwp-settings-panel">
                                <div class="backupease-card pwp-form-card">
                                    <div class="backupease-card-header pwp-form-card-head">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="be-icon">
                                            <path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/>
                                        </svg>
                                        <h3 class="card-label"><?php esc_html_e( 'Cleanup', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body pwp-form-card-body">
                                        <p>
											<?php esc_html_e( 'Manually apply your retention policy now to remove old backups. This runs the same cleanup that is triggered automatically after each scheduled backup.', 'backupease' ); ?>
                                        </p>
                                        <p>
                                            <button type="button" id="run-cleanup-btn" class="pwp-btn pwp-btn-ghost button button-secondary">
                                                <span class="dashicons dashicons-trash"></span>
												<?php esc_html_e( 'Run Cleanup Now', 'backupease' ); ?>
                                            </button>
                                        </p>
                                        <p id="cleanup-preview" class="description" style="display: none;"></p>
                                        <p id="run-cleanup-result" style="display: none;"></p>

                                        <div class="pwp-field-group delete-on-uninstall-field">
											<?php $backupease_delete_on_uninstall = filter_var( Plugin::get_settings( 'delete_on_uninstall' ), FILTER_VALIDATE_BOOLEAN ); ?>
                                            <label class="toggle-wrap">
                                                <div class="toggle-track <?php echo $backupease_delete_on_uninstall ? 'on' : ''; ?>">
                                                    <div class="toggle-thumb"></div>
                                                </div>
                                                <input type="checkbox" id="delete-on-uninstall" name="backupease[delete_on_uninstall]" value="1" <?php checked( $backupease_delete_on_uninstall, true ); ?> />
												<?php esc_html_e( 'Delete backups and settings when the plugin is deleted', 'backupease' ); ?>
                                            </label>
                                            <p class="description"><?php esc_html_e( 'Off by default. When on, deleting BackupEase from the Plugins page also removes every backup stored on this server, your settings and the saved Google Drive connection. Backups already on Google Drive are not touched.', 'backupease' ); ?></p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Safety Panel -->
                            <div id="settings-panel-safety" class="pwp-settings-panel">
								<?php
								$backupease_update_prompt_on     = \BackupEase\Features\UpdatePrompt::is_enabled();
								$backupease_update_prompt_scope  = \BackupEase\Features\UpdatePrompt::get_scope();
								$backupease_update_prompt_remote = \BackupEase\Features\UpdatePrompt::sends_remote();
								$backupease_update_prompt_keep   = \BackupEase\Features\UpdatePrompt::get_keep();
								$backupease_update_hold_on       = \BackupEase\Features\UpdateHold::is_enabled();
								?>
                                <div class="backupease-card pwp-form-card">
                                    <div class="backupease-card-header pwp-form-card-head">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="be-icon">
                                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                                        </svg>
                                        <h3 class="card-label"><?php esc_html_e( 'Restore point before updates', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body pwp-form-card-body">

                                        <p><?php esc_html_e( 'Before you update WordPress, a plugin or a theme from the Updates, Plugins or Themes screen, BackupEase can offer to make a quick backup first. If the update breaks something, you can go back to it. Automatic updates, WP-CLI and remote dashboards are not covered.', 'backupease' ); ?></p>

                                        <div class="pwp-field-group">
                                            <label class="toggle-wrap">
                                                <div class="toggle-track <?php echo $backupease_update_prompt_on ? 'on' : ''; ?>">
                                                    <div class="toggle-thumb"></div>
                                                </div>
                                                <input type="checkbox" id="update-prompt" name="backupease[update_prompt]" value="1" <?php checked( $backupease_update_prompt_on, true ); ?> />
												<?php esc_html_e( 'Offer a restore point before updates', 'backupease' ); ?>
                                            </label>
                                        </div>

                                        <div class="pwp-field-children<?php echo $backupease_update_prompt_on ? '' : ' is-off'; ?>" id="update-prompt-children">
                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'What to include', 'backupease' ); ?></div>
                                            <select name="backupease[update_prompt_scope]" id="update-prompt-scope" class="pwp-field-select">
                                                <option value="db" <?php selected( $backupease_update_prompt_scope, 'db' ); ?>><?php esc_html_e( 'Database only (seconds)', 'backupease' ); ?></option>
                                                <option value="items" <?php selected( $backupease_update_prompt_scope, 'items' ); ?>><?php esc_html_e( 'Database and only what is being updated (fast, misses other changes)', 'backupease' ); ?></option>
                                                <option value="code" <?php selected( $backupease_update_prompt_scope, 'code' ); ?>><?php esc_html_e( 'Database and code, without uploads (fast, recommended)', 'backupease' ); ?></option>
                                                <option value="full" <?php selected( $backupease_update_prompt_scope, 'full' ); ?>><?php esc_html_e( 'Full backup (slowest)', 'backupease' ); ?></option>
                                            </select>
                                            <p class="description"><?php esc_html_e( 'The recommended choice covers WordPress, plugins and themes, and skips the uploads folder, which is usually most of the size. A database only restore point cannot bring back a plugin\'s files.', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group">
                                            <div class="pwp-field-label"><?php esc_html_e( 'Restore points to keep', 'backupease' ); ?></div>
                                            <input type="number" name="backupease[update_prompt_keep]" id="update-prompt-keep" value="<?php echo esc_attr( $backupease_update_prompt_keep ); ?>" min="1" max="<?php echo esc_attr( \BackupEase\Features\UpdatePrompt::MAX_KEEP ); ?>" class="pwp-field-input"/>
                                            <p class="description"><?php esc_html_e( 'Older restore points are deleted. They are counted on their own, so they never push your scheduled or manual backups out.', 'backupease' ); ?></p>
                                        </div>

                                        <div class="pwp-field-group">
                                            <label class="toggle-wrap">
                                                <div class="toggle-track <?php echo $backupease_update_prompt_remote ? 'on' : ''; ?>">
                                                    <div class="toggle-thumb"></div>
                                                </div>
                                                <input type="checkbox" id="update-prompt-remote" name="backupease[update_prompt_remote]" value="1" <?php checked( $backupease_update_prompt_remote, true ); ?> />
												<?php esc_html_e( 'Also send restore points to my remote destinations', 'backupease' ); ?>
                                            </label>
                                            <p class="description"><?php esc_html_e( 'Off by default. A copy always stays on this server, because the emergency restore page can only use those.', 'backupease' ); ?></p>
                                        </div>
                                        </div>

                                        <div class="pwp-field-group update-hold-field">
                                            <h4><?php esc_html_e( 'Automatic updates', 'backupease' ); ?></h4>
											<?php if ( \BackupEase\Features\UpdateHold::auto_updates_are_off() ) { ?>
                                                <p class="description"><?php esc_html_e( 'Automatic updates are switched off on this site, so there is nothing to hold.', 'backupease' ); ?></p>
											<?php } else { ?>
                                                <label class="toggle-wrap">
                                                    <div class="toggle-track <?php echo $backupease_update_hold_on ? 'on' : ''; ?>">
                                                        <div class="toggle-thumb"></div>
                                                    </div>
                                                    <input type="checkbox" id="update-prompt-hold" name="backupease[update_prompt_hold]" value="1" <?php checked( $backupease_update_hold_on, true ); ?> />
													<?php esc_html_e( 'Hold automatic updates until a restore point exists', 'backupease' ); ?>
                                                </label>
                                                <p class="description"><?php esc_html_e( 'Off by default. When WordPress is about to update something by itself, BackupEase waits, makes a restore point, and lets the next update run go ahead. It never waits more than a day: if the restore point fails, updates go ahead and you get an email.', 'backupease' ); ?></p>
											<?php } ?>
                                        </div>

                                    </div>
                                </div>
                            </div>

                            <!-- Emergency Restore Panel -->
                            <div id="settings-panel-emergency" class="pwp-settings-panel">
                                <div class="backupease-card pwp-form-card">
                                    <div class="backupease-card-header pwp-form-card-head">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="be-icon">
                                            <circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="4"/><path d="M4.93 4.93l4.24 4.24M14.83 14.83l4.24 4.24M14.83 9.17l4.24-4.24M4.93 19.07l4.24-4.24"/>
                                        </svg>
                                        <h3 class="card-label"><?php esc_html_e( 'Emergency restore', 'backupease' ); ?></h3>
                                    </div>
                                    <div class="backupease-card-body">
                                        <p>
											<?php esc_html_e( 'If an update or a change breaks your site so badly that WordPress will not load, the emergency restore page can still put back a backup kept on this server.', 'backupease' ); ?>
                                        </p>
                                        <p class="description">
											<?php esc_html_e( 'Make a link before a risky change and keep it somewhere safe. If your site breaks, open the link, sign in with an administrator username and password, and choose the backup to put back. The link works once and expires after 24 hours. Making a new link replaces the old one. With WP-CLI: wp backupease emergency-link', 'backupease' ); ?>
                                        </p>
                                        <div class="pwp-field-group emergency-link-field">
                                            <label for="emergency-link-password" class="pwp-field-label"><?php esc_html_e( 'Your WordPress password', 'backupease' ); ?></label>
                                            <input type="password" id="emergency-link-password" class="pwp-field-input" autocomplete="new-password" />
                                            <p class="description">
												<?php esc_html_e( 'Type the password you use to log in to this site. It only confirms that it is you before the link is made, and it is not saved.', 'backupease' ); ?>
                                            </p>
                                        </div>
                                        <p>
                                            <button type="button" id="create-emergency-link-btn" class="pwp-btn pwp-btn-ghost button button-secondary">
                                                <span class="dashicons dashicons-admin-links"></span>
												<?php esc_html_e( 'Create emergency restore link', 'backupease' ); ?>
                                            </button>
                                        </p>
                                        <div id="emergency-link-result" style="display: none;">
                                            <p>
                                                <input type="text" id="emergency-link-url" class="large-text code" readonly />
                                            </p>
                                            <p>
                                                <button type="button" id="copy-emergency-link-btn" class="pwp-btn pwp-btn-ghost button button-secondary"><?php esc_html_e( 'Copy link', 'backupease' ); ?></button>
                                            </p>
                                            <p id="emergency-link-expires" class="description"></p>
                                        </div>
                                        <p id="emergency-link-message" style="display: none;"></p>

                                        <div class="pwp-field-group emergency-email-field">
											<?php
											$backupease_email_link_on = \BackupEase\Restore\RecoveryEmail::is_enabled();
											$backupease_blocking      = $backupease_email_link_on ? \BackupEase\Restore\RecoveryEmail::get_blocking_plugin() : '';
											?>
                                            <label class="toggle-wrap">
                                                <div class="toggle-track <?php echo $backupease_email_link_on ? 'on' : ''; ?>">
                                                    <div class="toggle-thumb"></div>
                                                </div>
                                                <input type="checkbox" id="emergency-email-link" name="backupease[emergency_email_link]" value="1" <?php checked( $backupease_email_link_on, true ); ?> />
												<?php esc_html_e( 'Add an emergency restore link to the email WordPress sends when a plugin or theme breaks the site', 'backupease' ); ?>
                                            </label>
                                            <p class="description"><?php esc_html_e( 'On by default. The link works once, expires after a day, and still asks for an administrator password. Nothing is added when there is no backup on this server.', 'backupease' ); ?></p>
											<?php if ( '' !== $backupease_blocking ) { ?>
                                                <p class="description">
													<?php
													echo wp_kses(
														sprintf(
															/* translators: %s: plugin name. */
															esc_html__( '%s loads before BackupEase. If it is the one that breaks the site, the email will not carry the link, so keep an emergency restore link made above somewhere safe.', 'backupease' ),
															'<strong>' . esc_html( $backupease_blocking ) . '</strong>'
														),
														[ 'strong' => [] ]
													);
													?>
                                                </p>
											<?php } ?>
                                        </div>
                                    </div>
                                </div>
                            </div>

                        </div><!-- /.settings-panels -->

                        <div class="pwp-section-head" style="margin-top: 24px;">
                            <button type="submit" class="pwp-btn pwp-btn-primary">
								<?php UiIcons::render( 'save' ); ?>
								<?php esc_html_e( 'Save Settings', 'backupease' ); ?>
                            </button>
                        </div>

                    </div><!-- /.settings-layout -->

                </form>
				<?php do_action( 'backupease_after_settings_form', $backupease_settings ); ?>
            </div>

            <!-- License Tab -->
            <div id="license" class="pwp-tab-content">
				<?php if ( Plugin::is_pro_active() ) { ?>
					<?php do_action( 'backupease_license_tab_content' ); ?>
				<?php } else { ?>
					<?php include BACKUPEASE_DIR . 'partials/license-upsell.php'; ?>
				<?php } ?>
            </div>
			<?php do_action( 'backupease_tabs_content' ); ?>
        </div>
    </div>
    <div id="backupease-notices-container" class="backupease-notices-container" style="position: fixed; bottom: 20px; inset-inline-end: 20px; max-width: 400px; z-index: 9999;"></div>
</div>