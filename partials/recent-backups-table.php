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
?>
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
		<?php foreach ( $backups as $backup ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
			<tr>
				<td>
					<?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $backup['completed_at'] ) ) ); ?>
				</td>
				<td>
					<?php if ( $backup['db_exists'] ) { ?>
						<span class="dashicons dashicons-database" title="<?php esc_attr_e( 'Database', 'backupease' ); ?>"></span>
					<?php } ?>
					<?php if ( $backup['zip_exists'] ) { ?>
						<span class="dashicons dashicons-media-archive" title="<?php esc_attr_e( 'Files', 'backupease' ); ?>"></span>
					<?php } ?>
				</td>
				<td>
					<?php if ( $backup['db_exists'] ) { ?>
						<span class="dashicons dashicons-database"></span>
						<?php echo esc_html( BackupHistory::format_size( (int) ( $backup['db_size'] ?? 0 ) ) ); ?>
						<?php if ( $backup['zip_exists'] ) { ?>
							<br />
						<?php } ?>
					<?php } ?>
					<?php if ( $backup['zip_exists'] ) { ?>
						<span class="dashicons dashicons-media-archive"></span>
						<?php echo esc_html( BackupHistory::format_size( (int) ( $backup['zip_size'] ?? 0 ) ) ); ?>
					<?php } ?>
				</td>
				<td>
					<span class="backupease-method-badge backupease-method-<?php echo esc_attr( $backup['method'] ); ?>">
						<?php echo esc_html( strtoupper( $backup['method'] ?? 'PHP' ) ); ?>
					</span>
				</td>
				<td>
					<?php if ( 'scheduled' === ( $backup['trigger'] ?? 'manual' ) ) { ?>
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
						<?php foreach ( $backup['storage_locations'] as $location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
							<?php
							$loc_label     = $storage_labels[ $location ] ?? ucfirst( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_slug      = sanitize_html_class( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_icon      = Icons::get( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_icon_html = '' !== $loc_icon ? $loc_icon : '<span class="dashicons dashicons-cloud"></span>'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							echo '<span class="backupease-storage-badge backupease-storage-' . esc_attr( $loc_slug ) . '">';
							echo wp_kses_post( $loc_icon_html );
							echo esc_html( $loc_label );
							echo '</span>';
							?>
						<?php } ?>
					</div>
				</td>
				<td class="backupease-backup-actions">
					<?php if ( $backup['db_exists'] ) { ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backup['id'] . '&file_type=db' ), 'download_backup', 'security' ) ); ?>" class="button button-small" title="<?php esc_attr_e( 'Download Database (SQL)', 'backupease' ); ?>">
							<span class="dashicons dashicons-database"></span>
							<?php esc_html_e( 'SQL', 'backupease' ); ?>
						</a>
					<?php } ?>
					<?php if ( $backup['zip_exists'] ) { ?>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backup['id'] . '&file_type=zip' ), 'download_backup', 'security' ) ); ?>" class="button button-small" title="<?php esc_attr_e( 'Download Files (ZIP)', 'backupease' ); ?>">
							<span class="dashicons dashicons-archive"></span>
							<?php esc_html_e( 'ZIP', 'backupease' ); ?>
						</a>
					<?php } ?>
					<?php
					$storage_locations = $backup['storage_locations'] ?? [ 'local' ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					foreach ( $storage_locations as $location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						$location_label = $storage_labels[ $location ] ?? ucfirst( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						/* translators: %s: storage location label (e.g. "Local Server", "Google Drive") */
						$label = sprintf( __( 'Delete %s', 'backupease' ), $location_label ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						?>
						<button type="button" class="button button-small button-link-delete backupease-delete-from-provider"
								data-backup-id="<?php echo esc_attr( $backup['id'] ); ?>"
								data-provider="<?php echo esc_attr( $location ); ?>"
								title="<?php echo esc_attr( $label ); ?>">
							<span class="dashicons dashicons-trash"></span>
							<?php echo esc_html( $label ); ?>
						</button>
					<?php } ?>
				</td>
			</tr>
		<?php } ?>
		</tbody>
	</table>
</div>
