<?php
/**
 * Template: Recent Backups Table
 *
 * Displays a table of recent backups with actions and pagination.
 *
 * Variables:
 * - $backups: array of backup records
 * - $storage_labels: array of storage provider labels
 *
 * @package BackupEase
 */

defined( 'ABSPATH' ) || exit;

use BackupEase\BackupHistory;
use BackupEase\Icons;
use BackupEase\UiIcons;
?>
<div class="pwp-table-wrap" style="overflow-x:auto;">
	<table class="backupease-backups-table pwp-data-table">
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
		<?php foreach ( $backups as $backup ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
			<tr>
				<td>
					<div class="cell-datetime">
						<div class="date"><?php echo esc_html( ! empty( $backup['completed_at'] ) ? date_i18n( get_option( 'date_format' ), strtotime( $backup['completed_at'] ) ) : '-' ); ?></div>
						<div class="time"><?php echo esc_html( ! empty( $backup['completed_at'] ) ? date_i18n( get_option( 'time_format' ), strtotime( $backup['completed_at'] ) ) : '' ); ?></div>
					</div>
					<?php if ( ! empty( $backup['label'] ) ) { ?>
						<div class="backup-label-badge"><?php echo esc_html( $backup['label'] ); ?></div>
					<?php } ?>
				</td>
				<td class="file-icons">
					<div class="file-icons-inner">
						<?php if ( $backup['db_exists'] ) { ?>
							<span class="file-icon-btn" title="<?php esc_attr_e( 'Database', 'backupease' ); ?>"><?php UiIcons::render( 'database' ); ?></span>
						<?php } ?>
						<?php if ( $backup['zip_exists'] ) { ?>
							<span class="file-icon-btn" title="<?php esc_attr_e( 'Files', 'backupease' ); ?>"><?php UiIcons::render( 'archive' ); ?></span>
						<?php } ?>
					</div>
				</td>
				<td class="cell-size">
					<?php if ( $backup['db_exists'] ) { ?>
						<span class="size-row"><?php UiIcons::render( 'database' ); ?> <?php echo esc_html( BackupHistory::format_size( (int) ( $backup['db_size'] ?? 0 ) ) ); ?></span>
					<?php } ?>
					<?php if ( $backup['zip_exists'] ) { ?>
						<span class="size-row"><?php UiIcons::render( 'archive' ); ?> <?php echo esc_html( BackupHistory::format_size( (int) ( $backup['zip_size'] ?? 0 ) ) ); ?></span>
					<?php } ?>
				</td>
				<td>
					<span class="backupease-method-badge backupease-method-<?php echo esc_attr( $backup['method'] ); ?> pwp-pill pwp-pill-muted">
						<?php echo esc_html( strtoupper( $backup['method'] ?? 'PHP' ) ); ?>
					</span>
				</td>
				<td>
					<?php if ( 'scheduled' === ( $backup['trigger'] ?? 'manual' ) ) { ?>
						<span class="backupease-trigger-badge backupease-trigger-scheduled pwp-pill pwp-pill-citron">
							<?php UiIcons::render( 'schedule' ); ?>
							<?php esc_html_e( 'Scheduled', 'backupease' ); ?>
						</span>
					<?php } else { ?>
						<span class="backupease-trigger-badge backupease-trigger-manual pwp-pill pwp-pill-moss">
							<?php UiIcons::render( 'play' ); ?>
							<?php esc_html_e( 'Manual', 'backupease' ); ?>
						</span>
					<?php } ?>
				</td>
				<td>
					<div class="backupease-storage-locations">
						<?php foreach ( $backup['storage_locations'] as $location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
							<?php
							$loc_label     = $storage_labels[ $location ] ?? ucfirst( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_slug      = sanitize_html_class( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_icon      = Icons::get( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_icon_html = '' !== $loc_icon ? $loc_icon : UiIcons::get( 'cloud' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							echo '<span class="backupease-storage-badge pwp-pill backupease-storage-' . esc_attr( $loc_slug ) . '">';
							echo wp_kses( $loc_icon_html, Icons::get_allowed_svg_tags() );
							echo esc_html( $loc_label );
							echo '</span>';
							?>
						<?php } ?>
					</div>
				</td>
				<td class="backupease-backup-actions">
					<div class="pwp-action-group">
					<?php if ( $backup['db_exists'] ) { ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backup['id'] . '&file_type=db' ), 'download_backup', 'security' ) ); ?>" class="pwp-act-btn backupease-download-db" title="<?php esc_attr_e( 'Download Database (SQL)', 'backupease' ); ?>">
							<?php UiIcons::render( 'download' ); ?>
							<?php esc_html_e( 'SQL', 'backupease' ); ?>
						</a>
					<?php } ?>
					<?php if ( $backup['zip_exists'] ) { ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backup['id'] . '&file_type=zip' ), 'download_backup', 'security' ) ); ?>" class="pwp-act-btn backupease-download-zip" title="<?php esc_attr_e( 'Download Files (ZIP)', 'backupease' ); ?>">
							<?php UiIcons::render( 'download' ); ?>
							<?php esc_html_e( 'ZIP', 'backupease' ); ?>
						</a>
					<?php } ?>
					<?php if ( $backup['zip_exists'] || $backup['db_exists'] ) { ?>
						<button type="button" class="pwp-act-btn backupease-copy-path"
								data-db-path="<?php echo esc_attr( $backup['db_file'] ?? '' ); ?>"
								data-zip-path="<?php echo esc_attr( $backup['zip_file'] ?? '' ); ?>"
								title="<?php esc_attr_e( 'Copy file path for FTP/File Manager download', 'backupease' ); ?>">
							<?php UiIcons::render( 'copy' ); ?>
							<?php esc_html_e( 'Copy Path', 'backupease' ); ?>
						</button>
					<?php } ?>
					<?php
					$storage_locations = $backup['storage_locations'] ?? [ 'local' ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					foreach ( $storage_locations as $location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						$location_label = $storage_labels[ $location ] ?? ucfirst( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						/* translators: %s: storage location label (e.g. "Local Server", "Google Drive") */
						$label = sprintf( __( 'Delete %s', 'backupease' ), $location_label ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						?>
						<button type="button" class="pwp-act-btn danger backupease-delete-from-provider"
								data-backup-id="<?php echo esc_attr( $backup['id'] ); ?>"
								data-provider="<?php echo esc_attr( $location ); ?>"
								title="<?php echo esc_attr( $label ); ?>">
							<?php UiIcons::render( 'trash' ); ?>
							<?php echo esc_html( $label ); ?>
						</button>
					<?php } ?>
					<?php
					$failed_destinations = $backup['failed_destinations'] ?? []; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					foreach ( $failed_destinations as $location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						$location_label = $storage_labels[ $location ] ?? ucfirst( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						/* translators: %s: storage location label (e.g. "Google Drive") */
						$retry_label = sprintf( __( 'Upload to %s', 'backupease' ), $location_label ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						?>
						<button type="button" class="pwp-act-btn backupease-retry-upload"
								data-backup-id="<?php echo esc_attr( $backup['id'] ); ?>"
								data-provider="<?php echo esc_attr( $location ); ?>"
								title="<?php echo esc_attr( $retry_label ); ?>">
							<?php UiIcons::render( 'upload' ); ?>
							<?php echo esc_html( $retry_label ); ?>
						</button>
					<?php } ?>
					<?php
					$uploadable_providers = array_diff( $available_remote_providers ?? [], $storage_locations, $failed_destinations ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					foreach ( $uploadable_providers as $location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						$location_label = $storage_labels[ $location ] ?? ucfirst( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						/* translators: %s: storage location label (e.g. "Google Drive") */
						$upload_label = sprintf( __( 'Upload to %s', 'backupease' ), $location_label ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						?>
						<button type="button" class="pwp-act-btn backupease-retry-upload"
								data-backup-id="<?php echo esc_attr( $backup['id'] ); ?>"
								data-provider="<?php echo esc_attr( $location ); ?>"
								title="<?php echo esc_attr( $upload_label ); ?>">
							<?php UiIcons::render( 'upload' ); ?>
							<?php echo esc_html( $upload_label ); ?>
						</button>
					<?php } ?>
					</div>
				</td>
			</tr>
		<?php } ?>
		</tbody>
	</table>
</div>
