<?php
/**
 * BackupEase Admin Dashboard Template
 *
 * @package BackupEase
 */

defined( 'ABSPATH' ) || exit;

$backupease_settings        = BackupEase\Plugin::get_settings();
$backupease_aggressiveness  = $backupease_settings['aggressiveness'] ?? 'medium';
$backupease_wpcli_available = $backupease_settings['wpcli_enabled'] ?? false;

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$backupease_all_db_tables   = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
$backupease_excluded_tables = $backupease_settings['excluded_tables'] ?? [];

// Split tables into available (not excluded) and excluded lists for the shuttle widget UI
$backupease_available_tables   = array_diff( $backupease_all_db_tables, $backupease_excluded_tables );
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

// Build list of connected remote (non-local) providers available for on-demand upload
$backupease_available_remote_providers = [];
if ( ! empty( $backupease_settings['google_drive_token'] ) && ! empty( $backupease_settings['google_drive_refresh'] ) ) {
	$backupease_available_remote_providers[] = 'googledrive';
}
$backupease_available_remote_providers = apply_filters( 'backupease_available_remote_providers', $backupease_available_remote_providers );
?>

<div class="wrap backupease-dashboard">
    <div class="backupease-header">
        <div class="backupease-header-content">
            <div class="backupease-logo">
                <img src="<?php echo esc_url( BACKUPEASE_PLUGIN_URL . 'assets/img/backupease-logo.png' ); ?>" alt="<?php echo esc_attr( BACKUPEASE_NAME ); ?>"/>
                <h1><?php echo esc_html( BACKUPEASE_NAME ); ?></h1>
                <span class="backupease-version">v<?php echo esc_html( BACKUPEASE_VERSION ); ?></span>
            </div>
            <div class="backupease-header-actions">
				<?php if ( $backupease_wpcli_available ) { ?>
                    <span class="backupease-badge backupease-badge-success">
						<span class="dashicons dashicons-yes-alt"></span>
						<?php esc_html_e( 'WP-CLI Enabled', 'backupease' ); ?>
					</span>
				<?php } else { ?>
                    <span class="backupease-badge backupease-badge-warning">
						<span class="dashicons dashicons-warning"></span>
						<?php esc_html_e( 'PHP Fallback Mode', 'backupease' ); ?>
					</span>
				<?php } ?>
            </div>
        </div>
    </div>

    <?php
    $backupease_gd_auth_error = $backupease_settings['google_drive_auth_error'] ?? '';
    if ( ! empty( $backupease_gd_auth_error ) ) {
        ?>
    <div class="notice notice-error is-dismissible persistent-error below-h2">
        <p>
            <strong><?php esc_html_e( 'Google Drive Authentication Error', 'backupease' ); ?></strong>
        </p>
        <p><?php echo esc_html( $backupease_gd_auth_error ); ?></p>
        <p><?php esc_html_e( 'Please reconnect your Google Drive account in the Settings tab.', 'backupease' ); ?></p>
    </div>
    <?php } ?>

	<?php
	// Display Google OAuth success/error messages
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect param from nonce-verified OAuth callback
	if ( isset( $_GET['google_oauth_success'] ) ) {
		?>
        <div class="notice notice-success is-dismissible below-h2">
            <p>
                <strong><?php esc_html_e( 'Successfully connected to Google Drive!', 'backupease' ); ?></strong>
				<?php esc_html_e( 'You can now use Google Drive as your backup storage provider.', 'backupease' ); ?>
            </p>
        </div>
	<?php } ?>
	
	<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect param from nonce-verified OAuth callback
	if ( isset( $_GET['google_oauth_error'] ) ) { ?>
        <div class="notice notice-error is-dismissible below-h2">
            <p>
                <strong><?php esc_html_e( 'Google Drive Connection Failed', 'backupease' ); ?></strong><br/>
				<?php echo esc_html( urldecode( sanitize_text_field( wp_unslash( $_GET['google_oauth_error'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
            </p>
        </div>
	<?php } ?>

    <!-- Global Progress Bar (visible across all tabs) -->
    <div id="backup-progress" class="backupease-progress" style="display: none;">
        <div class="backupease-progress-header">
            <h3 id="progress-status"><?php esc_html_e( 'Initializing...', 'backupease' ); ?></h3>
            <div class="backupease-progress-actions">
                <span id="progress-timer" class="backupease-progress-timer">00:00</span>
                <span id="progress-percentage">0%</span>
                <button type="button" id="cancel-backup-btn" class="button button-secondary button-small">
                    <span class="dashicons dashicons-no"></span>
					<?php esc_html_e( 'Cancel', 'backupease' ); ?>
                </button>
            </div>
        </div>
        <div class="backupease-progress-bar">
            <div class="backupease-progress-fill" id="progress-fill" style="width: 0%;"></div>
        </div>
        <div class="backupease-progress-details">
            <p id="progress-details"><?php esc_html_e( 'Starting backup process...', 'backupease' ); ?></p>
        </div>
    </div>

    <div class="backupease-tabs">
        <nav class="backupease-tabs-nav">
            <a href="#dashboard" class="backupease-tab-link active" data-tab="dashboard">
                <span class="dashicons dashicons-dashboard"></span>
				<?php esc_html_e( 'Dashboard', 'backupease' ); ?>
            </a>
            <a href="#manual-backup" class="backupease-tab-link" data-tab="manual-backup">
                <span class="dashicons dashicons-backup"></span>
				<?php esc_html_e( 'Manual Backup', 'backupease' ); ?>
            </a>
            <a href="#scheduled-backups" class="backupease-tab-link" data-tab="scheduled-backups">
                <span class="dashicons dashicons-clock"></span>
				<?php esc_html_e( 'Scheduled Backups', 'backupease' ); ?>
            </a>
            <a href="#backup-log" class="backupease-tab-link" data-tab="backup-log">
                <span class="dashicons dashicons-text-page"></span>
				<?php esc_html_e( 'Backup Log', 'backupease' ); ?>
            </a>
			<?php do_action( 'backupease_tabs_nav' ); ?>
            <a href="#settings" class="backupease-tab-link" data-tab="settings">
                <span class="dashicons dashicons-admin-settings"></span>
				<?php esc_html_e( 'Settings', 'backupease' ); ?>
            </a>
        </nav>

        <div class="backupease-tabs-content">
            <!-- Dashboard Tab -->
            <div id="dashboard" class="backupease-tab-content active">
                <div class="backupease-section">
                    <h2><?php esc_html_e( 'Backup Overview', 'backupease' ); ?></h2>

                    <div class="backupease-grid">
                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-backup"></span>
                                <h3><?php esc_html_e( 'Last Backup', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
								<?php
								$backupease_last_backups = \BackupEase\BackupHistory::get_recent_backups( 1 );
								$backupease_last_backup  = ! empty( $backupease_last_backups ) ? $backupease_last_backups[0] : null;
								?>
                                <p class="backupease-card-value">
									<?php if ( $backupease_last_backup && ! empty( $backupease_last_backup['completed_at'] ) ) { ?>
										<?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $backupease_last_backup['completed_at'] ) ) ); ?>
									<?php } else { ?>
										<?php esc_html_e( 'Never', 'backupease' ); ?>
									<?php } ?>
                                </p>
                                <p class="backupease-card-description">
									<?php if ( $backupease_last_backup ) { ?>
										<?php
										$backupease_status_label = 'complete' === $backupease_last_backup['status']
											? esc_html__( 'Completed successfully', 'backupease' )
											: esc_html__( 'Failed', 'backupease' );
										echo esc_html( $backupease_status_label );
										?>
									<?php } else { ?>
										<?php esc_html_e( 'No backups have been created yet', 'backupease' ); ?>
									<?php } ?>
                                </p>
                            </div>
                        </div>

                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-database"></span>
                                <h3><?php esc_html_e( 'Database Size', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <p class="backupease-card-value" id="database-size">
                                    <span class="spinner is-active" style="float: none; margin: 0;"></span>
									<?php esc_html_e( 'Calculating...', 'backupease' ); ?>
                                </p>
                                <p class="backupease-card-description">
									<?php esc_html_e( 'Current database size', 'backupease' ); ?>
                                </p>
                                <p class="backupease-card-meta" id="size-timestamp">
									<?php
									$backupease_last_calc = get_option( 'backupease_last_size_calc', 0 );
									if ( $backupease_last_calc ) {
										?>
                                        <small>
											<?php
											/* translators: %s: human-readable time difference */
											printf( esc_html__( 'Last calculated: %s ago', 'backupease' ), esc_html( human_time_diff( $backupease_last_calc ) ) );
											?>
                                        </small>
									<?php } ?>
                                </p>
                            </div>
                        </div>

                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-admin-media"></span>
                                <h3><?php esc_html_e( 'Files Size', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <p class="backupease-card-value" id="files-size">
                                    <span class="spinner is-active" style="float: none; margin: 0;"></span>
									<?php esc_html_e( 'Calculating...', 'backupease' ); ?>
                                </p>
                                <p class="backupease-card-description">
									<?php esc_html_e( 'WordPress files size', 'backupease' ); ?>
                                </p>
                                <p class="backupease-card-meta">
                                    <button type="button" id="recalculate-sizes-btn" class="button button-secondary button-small">
                                        <span class="dashicons dashicons-update"></span>
										<?php esc_html_e( 'Recalculate Now', 'backupease' ); ?>
                                    </button>
                                </p>
                            </div>
                        </div>

                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-cloud"></span>
                                <h3><?php esc_html_e( 'Storage', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <p class="backupease-card-value">
									<?php
									$backupease_active_destinations = [];
									if ( ! empty( $backupease_settings['storage_local'] ) ) {
										$backupease_active_destinations[] = wp_kses_post( \BackupEase\Icons::get( 'local' ) ) . esc_html__( 'Local Server', 'backupease' );
									}
									if ( ! empty( $backupease_settings['storage_googledrive'] ) ) {
										$backupease_active_destinations[] = wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ) . esc_html__( 'Google Drive', 'backupease' );
									}
									if ( empty( $backupease_active_destinations ) ) {
										$backupease_active_destinations[] = wp_kses_post( \BackupEase\Icons::get( 'local' ) ) . esc_html__( 'Local Server', 'backupease' );
									}
									$backupease_active_destinations = apply_filters( 'backupease_active_storage_destinations', $backupease_active_destinations, $backupease_settings );
									echo wp_kses_post( implode( ', ', $backupease_active_destinations ) );
									?>
                                </p>
                                <p class="backupease-card-description">
									<?php esc_html_e( 'Configured storage destinations', 'backupease' ); ?>
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="backupease-section">
                    <div class="backupease-card">
                        <div class="backupease-card-header">
                            <span class="dashicons dashicons-backup"></span>
                            <h3><?php esc_html_e( 'Recent Backups', 'backupease' ); ?></h3>
                            <div class="backupease-card-actions">
                                <label for="backups-per-page-select" style="display: flex; align-items: center; gap: 6px; margin: 0;">
                                    <span style="font-size: 13px; color: var(--be-muted-grey);"><?php esc_html_e( 'Per page:', 'backupease' ); ?></span>
                                    <select id="backups-per-page-select" class="backupease-per-page-select" style="max-width: 80px;">
                                        <option value="10"><?php esc_html_e( '10', 'backupease' ); ?></option>
                                        <option value="20"><?php esc_html_e( '20', 'backupease' ); ?></option>
                                        <option value="50"><?php esc_html_e( '50', 'backupease' ); ?></option>
                                    </select>
                                </label>
                            </div>
                        </div>
                        <div class="backupease-card-body" id="backupease-recent-backups-container">
							<?php
							$backupease_per_page = 10;
							$backupease_total = \BackupEase\BackupHistory::get_backup_count();
							$backupease_total_pages = (int) ceil( $backupease_total / $backupease_per_page );
							$backupease_backups = \BackupEase\BackupHistory::get_recent_backups( $backupease_per_page, 1 );
							
							if ( empty( $backupease_backups ) ) {
								?>
                                <p class="backupease-empty-state">
                                    <span class="dashicons dashicons-info"></span>
									<?php esc_html_e( 'No backups found. Create your first backup from the Manual Backup tab.', 'backupease' ); ?>
                                </p>
							<?php } else { ?>
                                <div style="overflow-x:auto;">
                                    <table class="backupease-backups-table">
                                        <thead>
                                        <tr>
                                            <th><?php esc_html_e( 'Date & Time', 'backupease' ); ?></th>
                                            <th><?php esc_html_e( 'Files', 'backupease' ); ?></th>
                                            <th><?php esc_html_e( 'Size', 'backupease' ); ?></th>
                                            <th><?php esc_html_e( 'Method', 'backupease' ); ?></th>
                                            <th><?php esc_html_e( 'Type', 'backupease' ); ?></th>
                                            <th><?php esc_html_e( 'Storage', 'backupease' ); ?></th>
                                            <th><?php esc_html_e( 'Actions', 'backupease' ); ?></th>
                                        </tr>
                                        </thead>
                                        <tbody>
										<?php foreach ( $backupease_backups as $backupease_backup ) { ?>
                                            <tr>
                                                <td>
													<?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $backupease_backup['completed_at'] ) ) ); ?>
                                                </td>
                                                <td>
													<?php if ( $backupease_backup['db_exists'] ) { ?>
                                                        <span class="dashicons dashicons-database" title="<?php esc_attr_e( 'Database', 'backupease' ); ?>"></span>
													<?php } ?>
													<?php if ( $backupease_backup['zip_exists'] ) { ?>
                                                        <span class="dashicons dashicons-media-archive" title="<?php esc_attr_e( 'Files', 'backupease' ); ?>"></span>
													<?php } ?>
                                                </td>
                                                <td>
													<?php if ( $backupease_backup['db_exists'] ) { ?>
														<span class="dashicons dashicons-database"></span>
														<?php echo esc_html( \BackupEase\BackupHistory::format_size( (int) ( $backupease_backup['db_size'] ?? 0 ) ) ); ?>
														<?php if ( $backupease_backup['zip_exists'] ) { ?>
															<br />
														<?php } ?>
													<?php } ?>
													<?php if ( $backupease_backup['zip_exists'] ) { ?>
														<span class="dashicons dashicons-media-archive"></span>
														<?php echo esc_html( \BackupEase\BackupHistory::format_size( (int) ( $backupease_backup['zip_size'] ?? 0 ) ) ); ?>
													<?php } ?>
                                                </td>
                                                <td>
													<span class="backupease-method-badge backupease-method-<?php echo esc_attr( $backupease_backup['method'] ); ?>">
														<?php echo esc_html( strtoupper( $backupease_backup['method'] ?? 'PHP' ) ); ?>
													</span>
                                                </td>
                                                <td>
													<?php if ( 'scheduled' === ( $backupease_backup['trigger'] ?? 'manual' ) ) { ?>
                                                        <span class="backupease-trigger-badge backupease-trigger-scheduled">
														<span class="dashicons dashicons-clock"></span>
														<?php esc_html_e( 'Scheduled', 'backupease' ); ?>
													</span>
													<?php } else { ?>
                                                        <span class="backupease-trigger-badge backupease-trigger-manual">
														<span class="dashicons dashicons-admin-users"></span>
														<?php esc_html_e( 'Manual', 'backupease' ); ?>
													</span>
													<?php } ?>
                                                </td>
                                                <td>
                                                    <div class="backupease-storage-locations">
														<?php foreach ( $backupease_backup['storage_locations'] as $backupease_location ) { ?>
															<?php
															$backupease_loc_label     = $backupease_storage_labels[ $backupease_location ] ?? ucfirst( $backupease_location );
															$backupease_loc_slug      = sanitize_html_class( $backupease_location );
															$backupease_loc_icon      = \BackupEase\Icons::get( $backupease_location );
															$backupease_loc_icon_html = '' !== $backupease_loc_icon ? $backupease_loc_icon : '<span class="dashicons dashicons-cloud"></span>';
															echo '<span class="backupease-storage-badge backupease-storage-' . esc_attr( $backupease_loc_slug ) . '">';
															echo wp_kses_post( $backupease_loc_icon_html );
															echo esc_html( $backupease_loc_label );
															echo '</span>';
															?>
														<?php } ?>
                                                    </div>
                                                </td>
                                                <td class="backupease-backup-actions">
													<?php if ( $backupease_backup['db_exists'] ) { ?>
                                                        <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backupease_backup['id'] . '&file_type=db' ), 'download_backup', 'security' ) ); ?>" class="button button-small" title="<?php esc_attr_e( 'Download Database (SQL)', 'backupease' ); ?>">
                                                            <span class="dashicons dashicons-database"></span>
															<?php esc_html_e( 'SQL', 'backupease' ); ?>
                                                        </a>
													<?php } ?>
													<?php if ( $backupease_backup['zip_exists'] ) { ?>
                                                        <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backupease_backup['id'] . '&file_type=zip' ), 'download_backup', 'security' ) ); ?>" class="button button-small" title="<?php esc_attr_e( 'Download Files (ZIP)', 'backupease' ); ?>">
                                                            <span class="dashicons dashicons-archive"></span>
															<?php esc_html_e( 'ZIP', 'backupease' ); ?>
                                                        </a>
													<?php } ?>
													<?php if ( $backupease_backup['zip_exists'] || $backupease_backup['db_exists'] ) { ?>
                                                        <button type="button" class="button button-small backupease-copy-path" 
                                                                data-db-path="<?php echo esc_attr( $backupease_backup['db_file'] ); ?>"
                                                                data-zip-path="<?php echo esc_attr( $backupease_backup['zip_file'] ); ?>"
                                                                title="<?php esc_attr_e( 'Copy file path for FTP/File Manager download', 'backupease' ); ?>">
                                                            <span class="dashicons dashicons-clipboard"></span>
															<?php esc_html_e( 'Copy Path', 'backupease' ); ?>
                                                        </button>
													<?php } ?>
													<?php
													$backupease_storage_locations = $backupease_backup['storage_locations'] ?? [];
													$backupease_failed_destinations = $backupease_backup['failed_destinations'] ?? [];
													
													// Show separate delete button for each storage location
													foreach ( $backupease_storage_locations as $backupease_location ) {
														$backupease_location_label = $backupease_storage_labels[ $backupease_location ] ?? ucfirst( $backupease_location );
														/* translators: %s: storage location label (e.g. "Local Server", "Google Drive") */
														$backupease_label = sprintf( __( 'Delete %s', 'backupease' ), $backupease_location_label );
														?>
                                                        <button type="button" class="button button-small button-link-delete backupease-delete-from-provider"
                                                                data-backup-id="<?php echo esc_attr( $backupease_backup['id'] ); ?>"
                                                                data-provider="<?php echo esc_attr( $backupease_location ); ?>"
                                                                title="<?php echo esc_attr( $backupease_label ); ?>">
                                                            <span class="dashicons dashicons-trash"></span>
															<?php echo esc_html( $backupease_label ); ?>
                                                        </button>
													<?php } ?>

													<?php
													// Show retry upload buttons for failed destinations
													foreach ( $backupease_failed_destinations as $backupease_location ) {
														$backupease_location_label = $backupease_storage_labels[ $backupease_location ] ?? ucfirst( $backupease_location );
														/* translators: %s: storage location label (e.g. "Google Drive") */
														$backupease_label = sprintf( __( 'Upload to %s', 'backupease' ), $backupease_location_label );
														?>
	                                                        <button type="button" class="button button-small backupease-retry-upload"
	                                                                data-backup-id="<?php echo esc_attr( $backupease_backup['id'] ); ?>"
	                                                                data-provider="<?php echo esc_attr( $backupease_location ); ?>"
	                                                                title="<?php echo esc_attr( $backupease_label ); ?>">
	                                                            <span class="dashicons dashicons-cloud-upload"></span>
																<?php echo esc_html( $backupease_label ); ?>
	                                                        </button>
													<?php } ?>

													<?php
													// Show "Upload to X" buttons for connected remote providers not yet used for this backup
													$backupease_uploadable_providers = array_diff(
														$backupease_available_remote_providers,
														$backupease_storage_locations,
														$backupease_failed_destinations
													);
													foreach ( $backupease_uploadable_providers as $backupease_location ) {
														$backupease_location_label = $backupease_storage_labels[ $backupease_location ] ?? ucfirst( $backupease_location );
														/* translators: %s: storage location label (e.g. "Google Drive") */
														$backupease_label = sprintf( __( 'Upload to %s', 'backupease' ), $backupease_location_label );
														?>
	                                                        <button type="button" class="button button-small backupease-retry-upload"
	                                                                data-backup-id="<?php echo esc_attr( $backupease_backup['id'] ); ?>"
	                                                                data-provider="<?php echo esc_attr( $backupease_location ); ?>"
	                                                                title="<?php echo esc_attr( $backupease_label ); ?>">
	                                                            <span class="dashicons dashicons-cloud-upload"></span>
																<?php echo esc_html( $backupease_label ); ?>
	                                                        </button>
													<?php } ?>

													<?php
													// Show "Delete Local Server" button if local files exist but local is not a storage location
													if ( ( $backupease_backup['db_exists'] || $backupease_backup['zip_exists'] ) && ! in_array( 'local', $backupease_storage_locations, true ) ) {
														$backupease_label = __( 'Delete Local Server', 'backupease' );
														?>
	                                                        <button type="button" class="button button-small button-link-delete backupease-delete-from-provider"
	                                                                data-backup-id="<?php echo esc_attr( $backupease_backup['id'] ); ?>"
	                                                                data-provider="local"
	                                                                title="<?php echo esc_attr( $backupease_label ); ?>">
	                                                            <span class="dashicons dashicons-trash"></span>
																<?php echo esc_html( $backupease_label ); ?>
	                                                        </button>
													<?php } ?>
                                                </td>
                                            </tr>
										<?php } ?>
                                        </tbody>
                                    </table>
                                </div>
								<?php
								// Render pagination controls
								echo wp_kses_post( \BackupEase\Plugin::get_instance()->render_pagination_html( 1, $backupease_total_pages ) );
								?>
							<?php } ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Manual Backup Tab -->
            <div id="manual-backup" class="backupease-tab-content">
                <div class="backupease-section">
                    <h2><?php esc_html_e( 'Create Manual Backup', 'backupease' ); ?></h2>

                    <div class="backupease-card">
                        <div class="backupease-card-body">
                            <div class="backupease-backup-options">
                                <h4><?php esc_html_e( 'Backup Content', 'backupease' ); ?></h4>
                                <label class="backupease-checkbox-label">
                                    <input type="checkbox" id="backup-database"/>
                                    <span><?php esc_html_e( 'Include Database', 'backupease' ); ?></span>
                                </label>

                                <label class="backupease-checkbox-label">
                                    <input type="checkbox" id="backup-files"/>
                                    <span><?php esc_html_e( 'Include Files', 'backupease' ); ?></span>
                                </label>
                            </div>

                            <div class="backupease-storage-selection" style="margin-top: 20px;">
                                <h4><?php esc_html_e( 'Storage Destinations', 'backupease' ); ?></h4>
                                <p class="description" style="margin-top: 0;">
									<?php esc_html_e( 'Choose where to store this backup. You can select multiple destinations.', 'backupease' ); ?>
                                </p>
								<?php
								$backupease_google_drive_connected = ! empty( $backupease_settings['google_drive_token'] ) && ! empty( $backupease_settings['google_drive_refresh'] );
								?>
                                <label class="backupease-checkbox-label">
                                    <input type="checkbox" id="backup-storage-local"/>
									<?php echo wp_kses_post( \BackupEase\Icons::get( 'local' ) ); ?>
                                    <span><?php esc_html_e( 'Local Server', 'backupease' ); ?></span>
                                </label>

                                <label class="backupease-checkbox-label">
                                    <input type="checkbox" id="backup-storage-googledrive" <?php echo $backupease_google_drive_connected ? '' : 'disabled'; ?>/>
									<?php echo wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ); ?>
                                    <span>
										<?php esc_html_e( 'Google Drive', 'backupease' ); ?>
										<?php if ( ! $backupease_google_drive_connected ) { ?>
                                            <em style="color: #999;"><?php esc_html_e( '(Connect in Settings first)', 'backupease' ); ?></em>
										<?php } ?>
                                    </span>
                                </label>
								<?php do_action( 'backupease_manual_backup_storage_destinations', $backupease_settings ); ?>
                            </div>

                            <div class="backupease-exclusions-section">
                                <button type="button" class="button button-secondary" id="toggle-exclusions">
                                    <span class="dashicons dashicons-admin-generic"></span>
									<?php esc_html_e( 'Configure Exclusions', 'backupease' ); ?>
                                </button>
                            </div>

                            <div id="exclusions-panel" class="backupease-exclusions-panel" style="display: none;">
                                <hr/>

                                <div id="exclusions-files-section">
                                    <h3><?php esc_html_e( 'Select Files &amp; Folders to Exclude', 'backupease' ); ?></h3>
                                    <p class="description"><?php esc_html_e( 'Choose which files and folders should be excluded from your backup. Click folders to expand and use checkboxes to select items.', 'backupease' ); ?></p>

                                    <div class="backupease-exclusions-container">
                                        <div class="backupease-exclusions-browser">
                                            <h4><?php esc_html_e( 'WordPress Directory', 'backupease' ); ?></h4>
                                            <div id="file-tree-browser" class="backupease-file-tree">
                                                <div class="backupease-loading"><?php esc_html_e( 'Loading...', 'backupease' ); ?></div>
                                            </div>
                                        </div>

                                        <div class="backupease-exclusions-actions">
                                            <button type="button" class="button button-secondary" id="move-files-right-btn">
                                                <span class="dashicons dashicons-arrow-right-alt2"></span>
                                            </button>
                                            <button type="button" class="button button-secondary" id="move-files-left-btn">
                                                <span class="dashicons dashicons-arrow-left-alt2"></span>
                                            </button>
                                        </div>

                                        <div class="backupease-exclusions-list">
                                            <h4><?php esc_html_e( 'Currently Excluded Paths', 'backupease' ); ?></h4>
                                            <div id="excluded-paths-list" class="backupease-excluded-list">
												<?php
												$backupease_current_exclusions = $backupease_settings['exclusions'] ?? [ 'wp-content/cache', 'wp-content/backupease-staging' ];
												if ( ! empty( $backupease_current_exclusions ) ) {
													foreach ( $backupease_current_exclusions as $backupease_exclusion ) {
														?>
                                                        <div class="backupease-excluded-item" data-path="<?php echo esc_attr( $backupease_exclusion ); ?>">
                                                            <input type="checkbox" class="exclude-path-checkbox" />
                                                            <span class="dashicons dashicons-category"></span>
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

                                <div id="exclusions-tables-section">
                                    <h3><?php esc_html_e( 'Select Tables to Exclude', 'backupease' ); ?></h3>
                                    <p class="description"><?php esc_html_e( 'Choose which database tables should be excluded from your backup.', 'backupease' ); ?></p>

                                    <div class="backupease-exclusions-container">
                                        <!-- Left: Available Tables -->
                                        <div class="backupease-exclusions-browser">
                                            <h4><?php esc_html_e( 'Database Tables', 'backupease' ); ?></h4>
                                            <div id="available-tables-list" class="backupease-tables-checkboxes">
												<?php foreach ( $backupease_available_tables as $backupease_db_table ) { ?>
                                                    <label class="backupease-checkbox-label">
                                                        <input type="checkbox" class="exclude-table-checkbox" value="<?php echo esc_attr( $backupease_db_table ); ?>" />
														<?php echo esc_html( $backupease_db_table ); ?>
                                                    </label>
												<?php } ?>
                                            </div>
                                        </div>

                                        <!-- Center: Move Buttons -->
                                        <div class="backupease-exclusions-actions">
                                            <button type="button" class="button button-secondary" id="move-tables-right-btn">
                                                <span class="dashicons dashicons-arrow-right-alt2"></span>
                                            </button>
                                            <button type="button" class="button button-secondary" id="move-tables-left-btn">
                                                <span class="dashicons dashicons-arrow-left-alt2"></span>
                                            </button>
                                        </div>

                                        <!-- Right: Excluded Tables -->
                                        <div class="backupease-exclusions-list">
                                            <h4><?php esc_html_e( 'Currently Excluded Tables', 'backupease' ); ?></h4>
                                            <div id="excluded-tables-list" class="backupease-excluded-list">
												<?php if ( ! empty( $backupease_excluded_tables_list ) ) { ?>
													<?php foreach ( $backupease_excluded_tables_list as $backupease_db_table ) { ?>
                                                        <div class="backupease-excluded-item" data-table="<?php echo esc_attr( $backupease_db_table ); ?>">
                                                            <input type="checkbox" class="excluded-table-item-checkbox" />
                                                            <span class="dashicons dashicons-database"></span>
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

                            <div class="backupease-backup-actions">
                                <button type="button" id="start-backup-btn" class="button button-primary button-large">
                                    <span class="dashicons dashicons-backup"></span>
									<?php esc_html_e( 'Start Backup', 'backupease' ); ?>
                                </button>
                            </div>
                        </div>
                    </div>
					
					<?php if ( ! $backupease_wpcli_available ) { ?>
                        <div class="notice notice-info inline backupease-wpcli-notice">
                            <p>
                                <strong><?php esc_html_e( 'PHP Fallback Mode Active', 'backupease' ); ?></strong><br/>
								<?php
								// Diagnostic information
								$backupease_diagnostic = '';
								if ( ! function_exists( 'shell_exec' ) ) {
									$backupease_diagnostic = esc_html__( 'Reason: shell_exec() function does not exist.', 'backupease' );
								} else {
									$backupease_disabled_functions = ini_get( 'disable_functions' );
									if ( $backupease_disabled_functions && false !== stripos( $backupease_disabled_functions, 'shell_exec' ) ) {
										$backupease_diagnostic = esc_html__( 'Reason: shell_exec() is disabled in php.ini (disable_functions).', 'backupease' );
									} else {
										$backupease_diagnostic = esc_html__( 'Reason: WP-CLI executable not found in system PATH.', 'backupease' );
									}
								}
								
								echo esc_html__( 'WP-CLI is not available on this server. Backups will use chunked PHP processing.', 'backupease' );
								echo '<br /><small>' . esc_html( $backupease_diagnostic ) . '</small>';
								?>
                            </p>
                            <p>
                                <button type="button" class="button button-primary" id="redetect-wpcli-btn">
                                    <span class="dashicons dashicons-update"></span>
									<?php esc_html_e( 'Re-detect WP-CLI', 'backupease' ); ?>
                                </button>
                                <button type="button" class="button button-secondary" id="toggle-wpcli-instructions">
                                    <span class="dashicons dashicons-info"></span>
									<?php esc_html_e( 'How to Enable WP-CLI', 'backupease' ); ?>
                                </button>
                            </p>
                            <div id="wpcli-instructions" style="display: none;">
                                <hr/>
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
                                <p><?php esc_html_e( 'If you have SSH access to your server, you can install WP-CLI manually:', 'backupease' ); ?></p>
                                <pre><code>curl -O https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
php wp-cli.phar --info
chmod +x wp-cli.phar
sudo mv wp-cli.phar /usr/local/bin/wp
wp --info</code></pre>
                                <p>
									<?php
									printf(
									/* translators: %s: WP-CLI handbook URL */
										esc_html__( 'For detailed installation instructions, visit the %s.', 'backupease' ),
										'<a href="https://make.wordpress.org/cli/handbook/guides/installing/" target="_blank" rel="noopener">' . esc_html__( 'official WP-CLI installation guide', 'backupease' ) . '</a>'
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
                            </div>
                        </div>
					<?php } ?>
                </div>
            </div>

            <!-- Scheduled Backups Tab -->
            <div id="scheduled-backups" class="backupease-tab-content">
				<?php
				$backupease_features                     = \BackupEase\Features::get_instance();
				$backupease_scheduler                    = $backupease_features->get_scheduler();
				$backupease_next_scheduled               = $backupease_scheduler->get_next_scheduled();
				$backupease_is_scheduled                 = $backupease_scheduler->is_scheduled();
				$backupease_schedule_enabled             = $backupease_settings['schedule_enabled'] ?? false;
				$backupease_schedule_freq                = $backupease_settings['schedule_frequency'] ?? 'daily';
				$backupease_schedule_time                = $backupease_settings['schedule_time'] ?? '02:00';
				$backupease_schedule_email               = $backupease_settings['schedule_email'] ?? get_option( 'admin_email' );
				$backupease_schedule_notify              = $backupease_settings['schedule_notifications'] ?? true;
				$backupease_schedule_notify_failure_only = $backupease_settings['schedule_notifications_failure_only'] ?? false;
				$backupease_schedule_include_db          = $backupease_settings['schedule_include_db'] ?? true;
				$backupease_schedule_include_files       = $backupease_settings['schedule_include_files'] ?? true;
				$backupease_schedule_storage_local       = $backupease_settings['schedule_storage_local'] ?? ( $backupease_settings['storage_local'] ?? true );
				$backupease_schedule_storage_googledrive = $backupease_settings['schedule_storage_googledrive'] ?? ( $backupease_settings['storage_googledrive'] ?? false );
				$backupease_schedule_day_of_week = (int) ( $backupease_settings['schedule_day_of_week'] ?? 1 );
				?>

                <div class="backupease-section">
                    <h2><?php esc_html_e( 'Automated Backup Schedule', 'backupease' ); ?></h2>
                    <p class="description">
						<?php esc_html_e( 'Configure automatic backups to run on a regular schedule. Scheduled backups will run in the background via WordPress cron.', 'backupease' ); ?>
                    </p>
                    <div class="notice notice-warning inline" style="margin-top: 10px;">
                        <p>
                            <strong><?php esc_html_e( 'Note about WordPress Cron reliability:', 'backupease' ); ?></strong>
							<?php esc_html_e( 'WordPress cron jobs only trigger when a visitor loads your site. On low-traffic sites, scheduled backups may be delayed or skipped.', 'backupease' ); ?>
                        </p>
                        <p>
							<?php
							printf(
							/* translators: %s: WP-CLI command example */
								esc_html__( 'For reliable scheduling on servers with WP-CLI, add a real system cron entry instead: %s', 'backupease' ),
								'<code>*/5 * * * * ' . esc_html( \BackupEase\Plugin::get_settings( 'wpcli_path' ) ? : 'wp' ) . ' cron event run --due-now --path=' . esc_html( \BackupEase\Paths::get_site_root() ) . '</code>'
							);
							?>
                        </p>
                    </div>
                </div>
				
				<?php if ( $backupease_is_scheduled ) { ?>
                    <div class="backupease-section">
                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-yes-alt"></span>
                                <h3><?php esc_html_e( 'Schedule Active', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <p>
                                    <strong><?php esc_html_e( 'Next Scheduled Backup:', 'backupease' ); ?></strong>
									<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $backupease_next_scheduled ) ); ?>
                                </p>
                                <p>
                                    <strong><?php esc_html_e( 'Frequency:', 'backupease' ); ?></strong>
									<?php echo esc_html( ucfirst( $backupease_schedule_freq ) ); ?>
                                </p>
								<?php
								$backupease_current_exclusions = $backupease_settings['exclusions'] ?? [ 'wp-content/cache', 'wp-content/backupease-staging' ];
								$backupease_excluded_count     = ! empty( $backupease_current_exclusions ) ? count( $backupease_current_exclusions ) : 0;
								$backupease_excluded_tables_count = ! empty( $backupease_excluded_tables ) ? count( $backupease_excluded_tables ) : 0;
								?>
								<?php if ( $backupease_excluded_count > 0 || $backupease_excluded_tables_count > 0 ) { ?>
									<p>
										<strong><?php esc_html_e( 'Exclusions:', 'backupease' ); ?></strong>
										<?php
										$backupease_exclusion_parts = [];
										if ( $backupease_excluded_count > 0 ) {
											$backupease_exclusion_parts[] = sprintf(
												/* translators: %d: number of excluded files/folders */
												esc_html( _n( '%d file/folder', '%d files/folders', $backupease_excluded_count, 'backupease' ) ),
												$backupease_excluded_count
											);
										}
										if ( $backupease_excluded_tables_count > 0 ) {
											$backupease_exclusion_parts[] = sprintf(
												/* translators: %d: number of excluded tables */
												esc_html( _n( '%d table', '%d tables', $backupease_excluded_tables_count, 'backupease' ) ),
												$backupease_excluded_tables_count
											);
										}
										echo esc_html( implode( ', ', $backupease_exclusion_parts ) );
										?>
									</p>
								<?php } ?>
                                <p>
                                    <button type="button" id="unschedule-backup-btn" class="button button-secondary">
                                        <span class="dashicons dashicons-dismiss"></span>
										<?php esc_html_e( 'Disable Schedule', 'backupease' ); ?>
                                    </button>
                                </p>
                            </div>
                        </div>
                    </div>
				<?php } ?>

                <div class="backupease-section">
                    <form id="schedule-backup-form">
                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-calendar-alt"></span>
                                <h3><?php esc_html_e( 'Schedule Configuration', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">

                                <div class="backupease-backup-options">
                                    <h4><?php esc_html_e( 'Backup Content', 'backupease' ); ?></h4>
                                    <label class="backupease-checkbox-label">
                                        <input type="checkbox" id="schedule-backup-database"/>
                                        <span><?php esc_html_e( 'Include Database', 'backupease' ); ?></span>
                                    </label>

                                    <label class="backupease-checkbox-label">
                                        <input type="checkbox" id="schedule-backup-files"/>
                                        <span><?php esc_html_e( 'Include Files', 'backupease' ); ?></span>
                                    </label>
                                </div>

                                <div class="backupease-storage-selection" style="margin-top: 20px;">
                                    <h4><?php esc_html_e( 'Storage Destinations', 'backupease' ); ?></h4>
                                    <p class="description" style="margin-top: 0;">
										<?php esc_html_e( 'Choose where to store this backup. You can select multiple destinations.', 'backupease' ); ?>
                                    </p>
                                    <label class="backupease-checkbox-label">
                                        <input type="checkbox" id="schedule-storage-local"/>
                                        <span><?php echo wp_kses_post( \BackupEase\Icons::get( 'local' ) ); ?><?php esc_html_e( 'Local Server', 'backupease' ); ?></span>
                                    </label>

                                    <label class="backupease-checkbox-label">
                                        <input type="checkbox" id="schedule-storage-googledrive" <?php echo $backupease_google_drive_connected ? '' : 'disabled'; ?> />
                                        <span>
											<?php echo wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ); ?>
											<?php esc_html_e( 'Google Drive', 'backupease' ); ?>
											<?php if ( ! $backupease_google_drive_connected ) { ?>
                                                <em style="color: #999;"><?php esc_html_e( '(Connect in Settings first)', 'backupease' ); ?></em>
											<?php } ?>
                                        </span>
                                    </label>
									<?php do_action( 'backupease_schedule_storage_destinations', $backupease_settings ); ?>
                                </div>

                                <div class="backupease-exclusions-section" style="margin-top: 20px;">
                                    <button type="button" class="button button-secondary" id="toggle-exclusions-scheduled">
                                        <span class="dashicons dashicons-admin-generic"></span>
										<?php esc_html_e( 'Configure Exclusions', 'backupease' ); ?>
                                    </button>
                                </div>

                                <div id="exclusions-panel-scheduled" class="backupease-exclusions-panel" style="display: none;">
                                    <hr/>

                                    <div id="exclusions-files-section-scheduled">
                                        <h3><?php esc_html_e( 'Select Files &amp; Folders to Exclude', 'backupease' ); ?></h3>
                                        <p class="description"><?php esc_html_e( 'Choose which files and folders should be excluded from your backup. Click folders to expand and use checkboxes to select items.', 'backupease' ); ?></p>

                                        <div class="backupease-exclusions-container">
                                            <div class="backupease-exclusions-browser">
                                                <h4><?php esc_html_e( 'WordPress Directory', 'backupease' ); ?></h4>
                                                <div id="file-tree-browser-scheduled" class="backupease-file-tree">
                                                    <div class="backupease-loading"><?php esc_html_e( 'Loading...', 'backupease' ); ?></div>
                                                </div>
                                            </div>

                                            <div class="backupease-exclusions-actions">
                                                <button type="button" class="button button-secondary" id="move-files-right-btn-scheduled">
                                                    <span class="dashicons dashicons-arrow-right-alt2"></span>
                                                </button>
                                                <button type="button" class="button button-secondary" id="move-files-left-btn-scheduled">
                                                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                                                </button>
                                            </div>

                                            <div class="backupease-exclusions-list">
                                                <h4><?php esc_html_e( 'Currently Excluded Paths', 'backupease' ); ?></h4>
                                                <div id="excluded-paths-list-scheduled" class="backupease-excluded-list">
													<?php
													if ( ! empty( $backupease_current_exclusions ) ) {
														foreach ( $backupease_current_exclusions as $backupease_exclusion ) {
															?>
                                                            <div class="backupease-excluded-item" data-path="<?php echo esc_attr( $backupease_exclusion ); ?>">
                                                                <input type="checkbox" class="exclude-path-checkbox" />
                                                                <span class="dashicons dashicons-category"></span>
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

                                    <div id="exclusions-tables-section-scheduled">
                                        <h3><?php esc_html_e( 'Select Tables to Exclude', 'backupease' ); ?></h3>
                                        <p class="description"><?php esc_html_e( 'Choose which database tables should be excluded from your backup.', 'backupease' ); ?></p>

                                        <div class="backupease-exclusions-container">
                                            <!-- Left: Available Tables -->
                                            <div class="backupease-exclusions-browser">
                                                <h4><?php esc_html_e( 'Database Tables', 'backupease' ); ?></h4>
                                                <div id="available-tables-list-scheduled" class="backupease-tables-checkboxes">
													<?php foreach ( $backupease_available_tables as $backupease_db_table ) { ?>
                                                        <label class="backupease-checkbox-label">
                                                            <input type="checkbox" class="exclude-table-checkbox-scheduled" value="<?php echo esc_attr( $backupease_db_table ); ?>" />
															<?php echo esc_html( $backupease_db_table ); ?>
                                                        </label>
													<?php } ?>
                                                </div>
                                            </div>

                                            <!-- Center: Move Buttons -->
                                            <div class="backupease-exclusions-actions">
                                                <button type="button" class="button button-secondary" id="move-tables-right-btn-scheduled">
                                                    <span class="dashicons dashicons-arrow-right-alt2"></span>
                                                </button>
                                                <button type="button" class="button button-secondary" id="move-tables-left-btn-scheduled">
                                                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                                                </button>
                                            </div>

                                            <!-- Right: Excluded Tables -->
                                            <div class="backupease-exclusions-list">
                                                <h4><?php esc_html_e( 'Currently Excluded Tables', 'backupease' ); ?></h4>
                                                <div id="excluded-tables-list-scheduled" class="backupease-excluded-list">
												<?php if ( ! empty( $backupease_excluded_tables_list ) ) { ?>
													<?php foreach ( $backupease_excluded_tables_list as $backupease_db_table ) { ?>
                                                            <div class="backupease-excluded-item" data-table="<?php echo esc_attr( $backupease_db_table ); ?>">
                                                                <input type="checkbox" class="excluded-table-item-checkbox" />
                                                                <span class="dashicons dashicons-database"></span>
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

                                <hr style="margin-top: 20px;"/>

                                <table class="form-table">
                                    <tr>
                                        <th scope="row">
                                            <label for="schedule-frequency">
												<?php esc_html_e( 'Backup Frequency', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <select id="schedule-frequency" name="schedule_frequency">
                                                <option value="daily" <?php selected( $backupease_schedule_freq, 'daily' ); ?>>
													<?php esc_html_e( 'Daily', 'backupease' ); ?>
                                                </option>
                                                <option value="weekly" <?php selected( $backupease_schedule_freq, 'weekly' ); ?>>
													<?php esc_html_e( 'Weekly', 'backupease' ); ?>
                                                </option>
                                                <option value="monthly" <?php selected( $backupease_schedule_freq, 'monthly' ); ?>>
													<?php esc_html_e( 'Monthly', 'backupease' ); ?>
                                                </option>
                                            </select>
                                            <p class="description">
												<?php esc_html_e( 'How often should automated backups run?', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>
                                    <?php
									$backupease_show_day_row = in_array( $backupease_schedule_freq, [ 'weekly', 'monthly' ], true );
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
                                    <tr id="schedule-day-row" style="<?php echo $backupease_show_day_row ? '' : 'display:none;'; ?>">
                                        <th scope="row">
                                            <label for="schedule-day-of-week">
												<?php esc_html_e( 'Day', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <select id="schedule-day-of-week" name="schedule_day_of_week">
												<?php foreach ( $backupease_days_of_week as $backupease_day_num => $backupease_day_label ) { ?>
                                                    <option value="<?php echo esc_attr( $backupease_day_num ); ?>" <?php selected( $backupease_schedule_day_of_week, $backupease_day_num ); ?>>
														<?php echo esc_html( $backupease_day_label ); ?>
                                                    </option>
												<?php } ?>
                                            </select>
                                            <p class="description">
												<?php esc_html_e( 'Which day of the week should the backup run?', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">
                                            <label for="schedule-time">
												<?php esc_html_e( 'Time of Day', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="time" id="schedule-time" name="schedule_time" value="<?php echo esc_attr( $backupease_schedule_time ); ?>" class="regular-text"/>
                                            <p class="description">
												<?php esc_html_e( 'What time should the backup run? Use 24-hour format (e.g., 02:00 for 2 AM).', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>
                                </table>

                                <p>
                                    <button type="submit" class="button button-primary button-large">
                                        <span class="dashicons dashicons-clock"></span>
										<?php esc_html_e( 'Schedule Backup', 'backupease' ); ?>
                                    </button>
                                </p>
                            </div>
                        </div>
                    </form>
                </div>

				<?php do_action( 'backupease_after_schedule_sections', $backupease_settings ); ?>
            </div>

            <!-- Backup Log Tab -->
            <div id="backup-log" class="backupease-tab-content">
                <div class="backupease-section">
                    <h2><?php esc_html_e( 'Backup Log', 'backupease' ); ?></h2>
                    <div class="backupease-card">
                        <div class="backupease-card-header">
                            <span class="dashicons dashicons-text-page"></span>
                            <h3><?php esc_html_e( 'Activity Log', 'backupease' ); ?></h3>
                            <div class="backupease-log-actions">
                                <button type="button" id="refresh-log-btn" class="button button-secondary button-small">
                                    <span class="dashicons dashicons-update"></span>
									<?php esc_html_e( 'Refresh', 'backupease' ); ?>
                                </button>
                                <button type="button" id="copy-log-btn" class="button button-secondary button-small" title="<?php esc_attr_e( 'Copy to clipboard', 'backupease' ); ?>">
                                    <span class="dashicons dashicons-clipboard"></span>
									<?php esc_html_e( 'Copy', 'backupease' ); ?>
                                </button>
                                <a id="download-log-btn" class="button button-secondary button-small" href="#">
                                    <span class="dashicons dashicons-download"></span>
									<?php esc_html_e( 'Download', 'backupease' ); ?>
                                </a>
                                <button type="button" id="clear-log-btn" class="button button-secondary button-small">
                                    <span class="dashicons dashicons-trash"></span>
									<?php esc_html_e( 'Clear Log', 'backupease' ); ?>
                                </button>
                            </div>
                        </div>
                        <div class="backupease-card-body backupease-log-container">
                            <div id="backupease-log-loading">
                                <span class="spinner is-active" style="float: none; margin: 0 5px 0 0;"></span>
								<?php esc_html_e( 'Loading log...', 'backupease' ); ?>
                            </div>
                            <textarea id="backupease-log-textarea" class="backupease-log-textarea" readonly style="display: none;"></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Settings Tab -->
            <div id="settings" class="backupease-tab-content">
                <form id="backupease-settings-form" method="post">
                    <div class="backupease-section">
                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-admin-settings"></span>
                                <h3><?php esc_html_e( 'General Settings', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <table class="form-table">
                                    <tr>
                                        <th scope="row">
                                            <label for="aggressiveness">
												<?php esc_html_e( 'Server Resource Aggressiveness', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <select name="backupease[aggressiveness]" id="aggressiveness" class="regular-text">
                                                <option value="low" <?php selected( $backupease_aggressiveness, 'low' ); ?>>
													<?php esc_html_e( 'Low - Minimal Server Load', 'backupease' ); ?>
                                                </option>
                                                <option value="medium" <?php selected( $backupease_aggressiveness, 'medium' ); ?>>
													<?php esc_html_e( 'Medium - Balanced Performance', 'backupease' ); ?>
                                                </option>
                                                <option value="high" <?php selected( $backupease_aggressiveness, 'high' ); ?>>
													<?php esc_html_e( 'High - Maximum Speed', 'backupease' ); ?>
                                                </option>
                                            </select>
                                            <p class="description">
												<?php esc_html_e( 'Controls batch sizes, AJAX delays, and chunk sizes. Use "Low" for shared hosting with strict resource limits.', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>

                                    <tr>
                                        <th scope="row">
                                            <label for="log-max-size-mb">
												<?php esc_html_e( 'Max Log File Size', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="number" name="backupease[log_max_size_mb]" id="log-max-size-mb" value="<?php echo esc_attr( $backupease_settings['log_max_size_mb'] ?? 2 ); ?>" min="1" max="50" class="small-text"/>
                                            <span><?php esc_html_e( 'MB', 'backupease' ); ?></span>
                                            <p class="description">
												<?php esc_html_e( 'Maximum log file size before it is rotated (1–50 MB). Default: 2 MB.', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>
									
									<?php if ( $backupease_wpcli_available ) { ?>
                                        <tr>
                                            <th scope="row">
                                                <label for="wpcli-path">
													<?php esc_html_e( 'WP-CLI Path', 'backupease' ); ?>
                                                </label>
                                            </th>
                                            <td>
                                                <input type="text" name="backupease[wpcli_path]" id="wpcli-path" value="<?php echo esc_attr( $backupease_settings['wpcli_path'] ?? '' ); ?>" class="large-text" placeholder="/usr/local/bin/wp"/>
                                                <button type="button" class="button backupease-wpcli-browse" style="margin-top:4px;">
                                                    <span class="dashicons dashicons-search"></span>
													<?php esc_html_e( 'Browse', 'backupease' ); ?>
                                                </button>
                                                <div id="backupease-wpcli-browser" style="display:none; margin-top:8px; padding:8px; background:#f9f9f9; border:1px solid #ddd; max-height:200px; overflow-y:auto;"></div>
                                                <p class="description">
													<?php esc_html_e( 'Absolute path to the WP-CLI executable on this server (e.g. /usr/local/bin/wp).', 'backupease' ); ?>
                                                </p>
                                            </td>
                                        </tr>
									<?php } ?>

                                    <tr>
                                        <th scope="row">
                                            <label>
												<?php esc_html_e( 'Storage Destinations', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <label class="backupease-checkbox-label">
                                                <input type="checkbox" name="backupease[storage_local]" id="storage-local" value="1" <?php checked( $backupease_settings['storage_local'] ?? true, true ); ?> />
												<?php echo wp_kses_post( \BackupEase\Icons::get( 'local' ) ); ?>
												<?php esc_html_e( 'Local Server', 'backupease' ); ?>
                                            </label>
                                            <label class="backupease-checkbox-label">
                                                <input type="checkbox" name="backupease[storage_googledrive]" id="storage-googledrive" value="1" <?php checked( $backupease_settings['storage_googledrive'] ?? false, true ); ?> />
												<?php echo wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ); ?>
												<?php esc_html_e( 'Google Drive', 'backupease' ); ?>
                                            </label>
											<?php do_action( 'backupease_settings_storage_destinations', $backupease_settings ); ?>
                                            <p class="description">
												<?php esc_html_e( 'Select one or more storage destinations for your backups. You can store backups in multiple locations simultaneously.', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="backupease-section">
                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-email"></span>
                                <h3><?php esc_html_e( 'Email Notifications', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <table class="form-table">
                                    <tr>
                                        <th scope="row">
                                            <label for="schedule-notifications">
                                                <?php esc_html_e( 'Enable Notifications', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <label class="backupease-checkbox-label">
                                                <input type="checkbox" id="schedule-notifications" name="schedule_notifications" value="1" <?php checked( $backupease_schedule_notify, true ); ?> />
                                                <?php esc_html_e( 'Send email notification when any backup completes (or fails)', 'backupease' ); ?>
                                            </label>
                                        </td>
                                    </tr>
                                    <tr id="schedule-notifications-failure-only-row" style="display: none;">
                                        <th scope="row">
                                            <label for="schedule-notifications-failure-only">
                                                <?php esc_html_e( 'Notify On', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <label class="backupease-checkbox-label">
                                                <input type="checkbox" id="schedule-notifications-failure-only" name="schedule_notifications_failure_only" value="1" <?php checked( $backupease_schedule_notify_failure_only, true ); ?> />
                                                <?php esc_html_e( 'Send notifications on failure only (skip successful backups)', 'backupease' ); ?>
                                            </label>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">
                                            <label for="schedule-email">
                                                <?php esc_html_e( 'Notification Email', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="email" id="schedule-email" name="schedule_email" value="<?php echo esc_attr( $backupease_schedule_email ); ?>" class="regular-text"/>
                                            <p class="description">
                                                <?php esc_html_e( 'Email address to receive backup notifications.', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>
                                </table>

                                <p>
                                    <button type="button" id="save-schedule-settings-btn" class="button button-secondary">
                                        <span class="dashicons dashicons-saved"></span>
                                        <?php esc_html_e( 'Save Notification Settings', 'backupease' ); ?>
                                    </button>
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="backupease-section" id="googledrive-settings" style="display: none;">
                        <div class="backupease-card">
                            <div class="backupease-card-header">
								<?php echo wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ); ?>
                                <h3><?php esc_html_e( 'Google Drive Settings', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <p class="description">
									<?php esc_html_e( 'To connect BackupEase with Google Drive, you need to create OAuth 2.0 credentials in Google Cloud Console.', 'backupease' ); ?>
                                </p>

                                <table class="form-table">
                                    <tr>
                                        <th scope="row">
                                            <label for="google-drive-redirect-uri">
												<?php esc_html_e( 'Authorized redirect URI', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="text" id="google-drive-redirect-uri" value="<?php echo esc_attr( admin_url( 'admin.php?page=backupease&google_oauth_callback=1' ) ); ?>" class="large-text" readonly="readonly" onclick="this.select();"/>
                                            <p class="description">
												<?php esc_html_e( 'Copy this value into the "Authorized redirect URIs" field when creating your OAuth 2.0 Client ID in Google Cloud Console.', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>

                                    <tr>
                                        <th scope="row">
                                            <label for="google-drive-client-id">
												<?php esc_html_e( 'Client ID', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="text" name="backupease[google_drive_client_id]" id="google-drive-client-id" value="<?php echo esc_attr( $backupease_settings['google_drive_client_id'] ?? '' ); ?>" class="large-text" placeholder="123456789-abcdefghijk.apps.googleusercontent.com"/>
                                            <p class="description">
												<?php esc_html_e( 'OAuth 2.0 Client ID from Google Cloud Console', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>

                                    <tr>
                                        <th scope="row">
                                            <label for="google-drive-client-secret">
												<?php esc_html_e( 'Client Secret', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="password" name="backupease[google_drive_client_secret]" id="google-drive-client-secret" value="<?php echo esc_attr( $backupease_settings['google_drive_client_secret'] ?? '' ); ?>" class="large-text" placeholder="GOCSPX-..."/>
                                            <p class="description">
												<?php esc_html_e( 'OAuth 2.0 Client Secret from Google Cloud Console', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>

                                    <tr>
                                        <th scope="row">
                                            <label for="google-drive-folder-id">
												<?php esc_html_e( 'Folder ID (Optional)', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="text" name="backupease[google_drive_folder_id]" id="google-drive-folder-id" value="<?php echo esc_attr( $backupease_settings['google_drive_folder_id'] ?? '' ); ?>" class="large-text" placeholder="1a2B3c4D5e6F7g8H9i0J"/>
                                            <p class="description">
												<?php esc_html_e( 'Google Drive folder ID where backups should be stored. Leave empty to store in root folder.', 'backupease' ); ?><br/>
                                                <strong><?php esc_html_e( 'How to find folder ID:', 'backupease' ); ?></strong>
												<?php esc_html_e( 'Open the folder in Google Drive, look at the URL:', 'backupease' ); ?>
                                                <code>https://drive.google.com/drive/folders/<strong>1a2B3c4D5e6F7g8H9i0J</strong></code><br/>
												<?php esc_html_e( 'Copy the ID part (after /folders/) - it should be 20+ alphanumeric characters.', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>
                                </table>

                                <div class="notice notice-info inline">
                                    <p>
                                        <strong><?php esc_html_e( 'How to get Google OAuth credentials:', 'backupease' ); ?></strong>
                                    </p>
                                    <ol>
                                        <li><?php esc_html_e( 'Go to', 'backupease' ); ?> <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud Console</a></li>
                                        <li><?php esc_html_e( 'Create a new project or select an existing one', 'backupease' ); ?></li>
                                        <li><?php esc_html_e( 'Enable the Google Drive API for your project', 'backupease' ); ?></li>
                                        <li><?php esc_html_e( 'Go to "Credentials" → "Create Credentials" → "OAuth client ID"', 'backupease' ); ?></li>
                                        <li><?php esc_html_e( 'Select "Web application" as application type', 'backupease' ); ?></li>
                                        <li>
											<?php
											printf(
											/* translators: %s: redirect URI */
												esc_html__( 'Add this as an authorized redirect URI: %s', 'backupease' ),
												'<code>' . esc_html( admin_url( 'admin.php?page=backupease&google_oauth_callback=1' ) ) . '</code>'
											);
											?>
                                        </li>
                                        <li><?php esc_html_e( 'Copy the Client ID and Client Secret to the fields above', 'backupease' ); ?></li>
                                        <li><?php esc_html_e( 'Click "Save Settings" below', 'backupease' ); ?></li>
                                        <li><?php esc_html_e( 'Click "Connect to Google Drive" to authorize access', 'backupease' ); ?></li>
                                    </ol>
                                </div>
								
								<?php if ( ! empty( $backupease_settings['google_drive_token'] ) ) { ?>
									<?php if ( ! empty( $backupease_settings['google_drive_auth_error'] ) ) { ?>
                                        <div class="notice notice-error inline">
                                            <p>
                                                <span class="dashicons dashicons-warning"></span>
												<?php echo wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ); ?>
                                                <strong><?php esc_html_e( 'Google Drive Authentication Error', 'backupease' ); ?></strong>
                                            </p>
                                            <p><?php echo esc_html( $backupease_settings['google_drive_auth_error'] ); ?></p>
                                            <p>
                                                <button type="button" id="connect-googledrive-btn" class="button button-primary">
													<?php echo wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ); ?>
													<?php esc_html_e( 'Reconnect Google Drive', 'backupease' ); ?>
                                                </button>
                                                <button type="button" id="disconnect-googledrive-btn" class="button button-secondary">
                                                    <span class="dashicons dashicons-no"></span>
													<?php esc_html_e( 'Disconnect', 'backupease' ); ?>
                                                </button>
                                            </p>
                                        </div>
									<?php } else { ?>
                                        <div class="notice notice-success inline">
                                            <p>
                                                <span class="dashicons dashicons-yes-alt"></span>
												<?php echo wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ); ?>
                                                <strong><?php esc_html_e( 'Connected to Google Drive', 'backupease' ); ?></strong>
                                            </p>
                                            <p>
                                                <button type="button" id="disconnect-googledrive-btn" class="button button-secondary">
                                                    <span class="dashicons dashicons-no"></span>
													<?php esc_html_e( 'Disconnect', 'backupease' ); ?>
                                                </button>
                                            </p>
                                        </div>
									<?php } ?>
								<?php } else { ?>
                                    <p>
                                        <button type="button" id="connect-googledrive-btn" class="button button-primary" disabled>
											<?php echo wp_kses_post( \BackupEase\Icons::get( 'google-drive' ) ); ?>
											<?php esc_html_e( 'Connect to Google Drive', 'backupease' ); ?>
                                        </button>
                                        <span class="description"><?php esc_html_e( '(Save settings first to enable)', 'backupease' ); ?></span>
                                    </p>
								<?php } ?>

								<hr />

								<h4><?php esc_html_e( 'Storage Retention', 'backupease' ); ?></h4>
								<table class="form-table">
									<tr>
										<th scope="row">
											<label for="retention-googledrive-enabled">
												<?php esc_html_e( 'Automatic Cleanup', 'backupease' ); ?>
											</label>
										</th>
										<td>
											<label class="backupease-checkbox-label">
												<input type="checkbox" name="backupease[retention_googledrive_enabled]" id="retention-googledrive-enabled" value="1" <?php checked( $backupease_settings['retention_googledrive_enabled'] ?? true, true ); ?> />
												<?php esc_html_e( 'Automatically delete old backups from Google Drive', 'backupease' ); ?>
											</label>
											<p class="description">
												<?php esc_html_e( 'Enable automatic cleanup to save space in your Google Drive.', 'backupease' ); ?>
											</p>
										</td>
									</tr>

									<tr id="retention-googledrive-policy-row">
										<th scope="row">
											<label for="retention-googledrive-policy">
												<?php esc_html_e( 'Retention Policy', 'backupease' ); ?>
											</label>
										</th>
										<td>
											<select name="backupease[retention_googledrive_policy]" id="retention-googledrive-policy" class="regular-text">
												<option value="count" <?php selected( $backupease_settings['retention_googledrive_policy'] ?? 'count', 'count' ); ?>>
													<?php esc_html_e( 'Keep by Count', 'backupease' ); ?>
												</option>
												<option value="days" <?php selected( $backupease_settings['retention_googledrive_policy'] ?? 'count', 'days' ); ?>>
													<?php esc_html_e( 'Keep by Age (Days)', 'backupease' ); ?>
												</option>
												<option value="both" <?php selected( $backupease_settings['retention_googledrive_policy'] ?? 'count', 'both' ); ?>>
													<?php esc_html_e( 'Keep by Count AND Age', 'backupease' ); ?>
												</option>
											</select>
											<p class="description">
												<?php esc_html_e( 'Choose how to manage old Google Drive backups.', 'backupease' ); ?>
											</p>
										</td>
									</tr>

									<tr id="retention-googledrive-count-row">
										<th scope="row">
											<label for="retention-googledrive-count">
												<?php esc_html_e( 'Number of Backups to Keep', 'backupease' ); ?>
											</label>
										</th>
										<td>
											<input type="number" name="backupease[retention_googledrive_count]" id="retention-googledrive-count" value="<?php echo esc_attr( $backupease_settings['retention_googledrive_count'] ?? 10 ); ?>" min="1" max="100" class="small-text"/>
											<p class="description">
												<?php esc_html_e( 'Keep only the most recent N backups (1-100).', 'backupease' ); ?>
											</p>
										</td>
									</tr>

									<tr id="retention-googledrive-days-row">
										<th scope="row">
											<label for="retention-googledrive-days">
												<?php esc_html_e( 'Maximum Age (Days)', 'backupease' ); ?>
											</label>
										</th>
										<td>
											<input type="number" name="backupease[retention_googledrive_days]" id="retention-googledrive-days" value="<?php echo esc_attr( $backupease_settings['retention_googledrive_days'] ?? 90 ); ?>" min="1" max="365" class="small-text"/>
											<p class="description">
												<?php esc_html_e( 'Delete backups older than N days (1-365).', 'backupease' ); ?>
											</p>
										</td>
									</tr>
								</table>
                            </div>
                        </div>
                    </div>
					<?php do_action( 'backupease_settings_sections', $backupease_settings ); ?>

                    <!-- Local Storage Retention -->
                    <div class="backupease-section" id="local-retention-settings">
                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-database"></span>
                                <h3><?php esc_html_e( 'Local Storage Retention', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <table class="form-table">
                                    <tr>
                                        <th scope="row">
                                            <label for="retention-local-enabled">
												<?php esc_html_e( 'Automatic Cleanup', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <label class="backupease-checkbox-label">
                                                <input type="checkbox" name="backupease[retention_local_enabled]" id="retention-local-enabled" value="1" <?php checked( $backupease_settings['retention_local_enabled'] ?? true, true ); ?> />
												<?php esc_html_e( 'Automatically delete old backups from local storage', 'backupease' ); ?>
                                            </label>
                                            <p class="description">
												<?php esc_html_e( 'Enable automatic cleanup to save disk space on your server.', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>

                                    <tr id="retention-local-policy-row">
                                        <th scope="row">
                                            <label for="retention-local-policy">
												<?php esc_html_e( 'Retention Policy', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <select name="backupease[retention_local_policy]" id="retention-local-policy" class="regular-text">
                                                <option value="count" <?php selected( $backupease_settings['retention_local_policy'] ?? 'count', 'count' ); ?>>
													<?php esc_html_e( 'Keep by Count', 'backupease' ); ?>
                                                </option>
                                                <option value="days" <?php selected( $backupease_settings['retention_local_policy'] ?? 'count', 'days' ); ?>>
													<?php esc_html_e( 'Keep by Age (Days)', 'backupease' ); ?>
                                                </option>
                                                <option value="both" <?php selected( $backupease_settings['retention_local_policy'] ?? 'count', 'both' ); ?>>
													<?php esc_html_e( 'Keep by Count AND Age', 'backupease' ); ?>
                                                </option>
                                            </select>
                                            <p class="description">
												<?php esc_html_e( 'Choose how to manage old local backups.', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>

                                    <tr id="retention-local-count-row">
                                        <th scope="row">
                                            <label for="retention-local-count">
												<?php esc_html_e( 'Number of Backups to Keep', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="number" name="backupease[retention_local_count]" id="retention-local-count" value="<?php echo esc_attr( $backupease_settings['retention_local_count'] ?? 5 ); ?>" min="1" max="100" class="small-text"/>
                                            <p class="description">
												<?php esc_html_e( 'Keep only the most recent N backups (1-100).', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>

                                    <tr id="retention-local-days-row">
                                        <th scope="row">
                                            <label for="retention-local-days">
												<?php esc_html_e( 'Maximum Age (Days)', 'backupease' ); ?>
                                            </label>
                                        </th>
                                        <td>
                                            <input type="number" name="backupease[retention_local_days]" id="retention-local-days" value="<?php echo esc_attr( $backupease_settings['retention_local_days'] ?? 30 ); ?>" min="1" max="365" class="small-text"/>
                                            <p class="description">
												<?php esc_html_e( 'Delete backups older than N days (1-365).', 'backupease' ); ?>
                                            </p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="backupease-section">
                        <div class="backupease-card">
                            <div class="backupease-card-header">
                                <span class="dashicons dashicons-trash"></span>
                                <h3><?php esc_html_e( 'Cleanup', 'backupease' ); ?></h3>
                            </div>
                            <div class="backupease-card-body">
                                <p class="description">
									<?php esc_html_e( 'Manually apply your retention policy now to remove old backups. This runs the same cleanup that is triggered automatically after each scheduled backup.', 'backupease' ); ?>
                                </p>
                                <p>
                                    <button type="button" id="run-cleanup-btn" class="button button-secondary">
                                        <span class="dashicons dashicons-trash"></span>
										<?php esc_html_e( 'Run Cleanup Now', 'backupease' ); ?>
                                    </button>
                                </p>
                                <p id="cleanup-preview" class="description" style="display: none;"></p>
                                <p id="run-cleanup-result" style="display: none;"></p>
                            </div>
                        </div>
                    </div>

                    <div class="backupease-section">
                        <button type="submit" class="button button-primary button-large">
                            <span class="dashicons dashicons-saved"></span>
							<?php esc_html_e( 'Save Settings', 'backupease' ); ?>
                        </button>
                    </div>
                </form>
				<?php do_action( 'backupease_after_settings_form', $backupease_settings ); ?>
            </div>
			<?php do_action( 'backupease_tabs_content' ); ?>
        </div>
    </div>
</div>