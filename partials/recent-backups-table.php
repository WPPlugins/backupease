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
use BackupEase\Features\UpdatePrompt;
use BackupEase\Icons;
use BackupEase\Restore\ForeignBackup;
use BackupEase\Restore\RestorePoints;
use BackupEase\UiIcons;
?>
<div class="backupease-bulk-bar" style="margin:0 0 8px;">
	<button type="button" class="button button-secondary button-small backupease-delete-selected" disabled>
		<?php esc_html_e( 'Delete selected', 'backupease' ); ?>
		<span class="backupease-selected-count"></span>
	</button>
</div>
<div class="pwp-table-wrap" style="overflow-x:auto;">
	<table class="backupease-backups-table pwp-data-table">
		<thead>
		<tr>
			<th class="pwp-check-col" style="width:32px;">
				<input type="checkbox" class="backupease-select-all" aria-label="<?php esc_attr_e( 'Select all backups on this page', 'backupease' ); ?>" />
			</th>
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
		<?php
		foreach ( $backups as $backup ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$storage_locations = $backup['storage_locations'] ?? [ 'local' ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

			// A backup whose local copy has been reclaimed by retention still exists on
			// its remote destination, so the row must describe the Drive copy rather
			// than render blank. Gating the file icons, the size and the Download menu
			// on file_exists() alone left three complete Google Drive backups looking
			// like empty rows with no way to retrieve them.
			$drive_db_id  = $backup['googledrive_db_file_id'] ?? ''; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$drive_zip_id = $backup['googledrive_zip_file_id'] ?? ''; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			// An add-on destination (S3, for one) can also hand the browser a direct link.
			$remote_db_provider  = RestorePoints::direct_download_provider( $backup, 'db' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$remote_zip_provider = RestorePoints::direct_download_provider( $backup, 'zip' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$has_db              = $backup['db_exists'] || '' !== $drive_db_id || '' !== $remote_db_provider; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$has_zip             = $backup['zip_exists'] || '' !== $drive_zip_id || '' !== $remote_zip_provider; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$zip_format   = BackupHistory::archive_format_label( (string) ( $backup['zip_file'] ?? '' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			?>
			<tr>
				<td class="pwp-check-col">
					<input type="checkbox" class="backupease-select-row" value="<?php echo esc_attr( $backup['id'] ); ?>" aria-label="<?php esc_attr_e( 'Select this backup', 'backupease' ); ?>" />
				</td>
				<td>
					<div class="cell-datetime">
						<div class="date"><?php echo esc_html( ! empty( $backup['completed_at'] ) ? date_i18n( get_option( 'date_format' ), strtotime( $backup['completed_at'] ) ) : '-' ); ?></div>
						<div class="time"><?php echo esc_html( ! empty( $backup['completed_at'] ) ? date_i18n( get_option( 'time_format' ), strtotime( $backup['completed_at'] ) ) : '' ); ?></div>
					</div>
					<?php $is_imported = ForeignBackup::TRIGGER === ( $backup['trigger'] ?? '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
					<div class="backup-label-edit" data-backup-id="<?php echo esc_attr( $backup['id'] ); ?>" data-label="<?php echo esc_attr( $backup['label'] ?? '' ); ?>" data-imported="<?php echo esc_attr( $is_imported ? '1' : '0' ); ?>">
						<?php if ( ! empty( $backup['label'] ) && $is_imported ) { ?>
							<div class="backupease-point-source"><?php echo esc_html( $backup['label'] ); ?></div>
						<?php } elseif ( ! empty( $backup['label'] ) ) { ?>
							<div class="backup-label-badge"><?php echo esc_html( $backup['label'] ); ?></div>
						<?php } ?>
						<button type="button" class="backup-label-edit-btn" title="<?php esc_attr_e( 'Edit label', 'backupease' ); ?>" aria-label="<?php esc_attr_e( 'Edit label', 'backupease' ); ?>"><span class="dashicons dashicons-edit"></span></button>
					</div>
				</td>
				<td class="file-icons">
					<div class="file-icons-inner">
						<?php if ( $has_db ) { ?>
							<span class="file-icon-btn" title="<?php esc_attr_e( 'Database', 'backupease' ); ?>"><?php UiIcons::render( 'database' ); ?></span>
						<?php } ?>
						<?php if ( $has_zip ) { ?>
							<span class="file-icon-btn" title="<?php esc_attr_e( 'Files', 'backupease' ); ?>"><?php UiIcons::render( 'archive' ); ?></span>
						<?php } ?>
					</div>
				</td>
				<td class="cell-size">
					<?php if ( $has_db ) { ?>
						<span class="size-row"><?php UiIcons::render( 'database' ); ?> <?php echo esc_html( BackupHistory::format_size( (int) ( $backup['db_size'] ?? 0 ) ) ); ?></span>
					<?php } ?>
					<?php if ( $has_zip ) { ?>
						<span class="size-row"><?php UiIcons::render( 'archive' ); ?> <?php echo esc_html( BackupHistory::format_size( (int) ( $backup['zip_size'] ?? 0 ) ) ); ?></span>
					<?php } ?>
				</td>
				<td>
					<span class="backupease-method-badge backupease-method-<?php echo esc_attr( $backup['method'] ); ?> pwp-pill pwp-pill-muted">
						<?php echo esc_html( strtoupper( $backup['method'] ?? 'PHP' ) ); ?>
					</span>
				</td>
				<td>
					<?php if ( UpdatePrompt::TRIGGER === ( $backup['trigger'] ?? '' ) ) { ?>
							<span class="backupease-trigger-badge backupease-trigger-pre-update pwp-pill pwp-pill-muted">
								<?php UiIcons::render( 'restore' ); ?>
								<?php esc_html_e( 'Before update', 'backupease' ); ?>
							</span>
						<?php } elseif ( 'scheduled' === ( $backup['trigger'] ?? 'manual' ) ) { ?>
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
						<?php foreach ( $storage_locations as $location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
							<?php
							$loc_label     = $storage_labels[ $location ] ?? ucfirst( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_slug      = sanitize_html_class( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_icon      = Icons::get( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$loc_icon_html = '' !== $loc_icon ? $loc_icon : UiIcons::get( 'cloud' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							/* translators: %s: storage location label (e.g. "Local Server", "Google Drive") */
							$loc_delete = sprintf( __( 'Delete this backup from %s', 'backupease' ), $loc_label ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							echo '<span class="pwp-pill pwp-pill-muted backupease-storage-badge backupease-storage-' . esc_attr( $loc_slug ) . '">';
							echo wp_kses( $loc_icon_html, Icons::get_allowed_svg_tags() );
							echo esc_html( $loc_label );
							echo '<button type="button" class="backupease-storage-remove backupease-delete-from-provider"';
							echo ' data-backup-id="' . esc_attr( $backup['id'] ) . '"';
							echo ' data-provider="' . esc_attr( $location ) . '"';
							echo ' title="' . esc_attr( $loc_delete ) . '"';
							echo ' aria-label="' . esc_attr( $loc_delete ) . '">';
							UiIcons::render( 'x' );
							echo '</button>';
							echo '</span>';
							?>
						<?php } ?>
						<?php
						// A destination that failed in this run is shown with why, so the owner can fix it.
						$failed_reasons = \BackupEase\Features\Scheduler::get_failure_reasons( (int) $backup['id'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
						foreach ( array_diff( (array) ( $backup['failed_destinations'] ?? [] ), $storage_locations ) as $failed_location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							$failed_label = $storage_labels[ $failed_location ] ?? ucfirst( (string) $failed_location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
							echo '<span class="pwp-pill pwp-pill-warn backupease-storage-badge backupease-storage-failed">';
							UiIcons::render( 'x' );
							/* translators: %s: storage location label (e.g. "FTP") */
							echo esc_html( sprintf( __( '%s: upload failed', 'backupease' ), $failed_label ) );
							echo '</span>';
							if ( ! empty( $failed_reasons[ $failed_location ] ) ) {
								echo '<div class="backupease-upload-error">' . esc_html( $failed_reasons[ $failed_location ] ) . '</div>';
							}
						}
						?>
					</div>
				</td>
				<td class="backupease-backup-actions">
					<div class="pwp-action-group">
					<?php if ( $has_db || $has_zip ) { ?>
						<div class="pwp-menu">
							<button type="button" class="pwp-act-btn pwp-menu-toggle" aria-haspopup="true" aria-expanded="false">
								<?php UiIcons::render( 'download' ); ?>
								<?php esc_html_e( 'Download', 'backupease' ); ?>
								<?php UiIcons::render( 'chevron-d', 'pwp-menu-caret' ); ?>
							</button>
							<div class="pwp-menu-panel" role="menu" hidden>
								<?php if ( $backup['db_exists'] || '' !== $remote_db_provider ) { ?>
									<a role="menuitem" class="pwp-menu-item backupease-download-db" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backup['id'] . '&file_type=db' ), 'download_backup', 'security' ) ); ?>" title="<?php esc_attr_e( 'Download Database (SQL)', 'backupease' ); ?>">
										<?php UiIcons::render( 'database' ); ?>
										<?php esc_html_e( 'Database (SQL)', 'backupease' ); ?>
									</a>
								<?php } elseif ( '' !== $drive_db_id ) { ?>
									<a role="menuitem" class="pwp-menu-item backupease-download-db" href="<?php echo esc_url( 'https://drive.google.com/file/d/' . $drive_db_id . '/view' ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open the database dump in Google Drive', 'backupease' ); ?>">
										<?php UiIcons::render( 'database' ); ?>
										<?php esc_html_e( 'Database (SQL) on Google Drive', 'backupease' ); ?>
									</a>
								<?php } ?>
								<?php if ( $backup['zip_exists'] || '' !== $remote_zip_provider ) { ?>
									<a role="menuitem" class="pwp-menu-item backupease-download-zip" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=backupease_download_backup&backup_id=' . $backup['id'] . '&file_type=zip' ), 'download_backup', 'security' ) ); ?>" title="<?php /* translators: %s: archive format, e.g. ZIP or TAR.ZST */ echo esc_attr( sprintf( __( 'Download Files (%s)', 'backupease' ), $zip_format ) ); ?>">
										<?php UiIcons::render( 'files' ); ?>
										<?php /* translators: %s: archive format, e.g. ZIP or TAR.ZST */ echo esc_html( sprintf( __( 'Files (%s)', 'backupease' ), $zip_format ) ); ?>
									</a>
								<?php } elseif ( '' !== $drive_zip_id ) { ?>
									<a role="menuitem" class="pwp-menu-item backupease-download-zip" href="<?php echo esc_url( 'https://drive.google.com/file/d/' . $drive_zip_id . '/view' ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open the files archive in Google Drive', 'backupease' ); ?>">
										<?php UiIcons::render( 'files' ); ?>
										<?php /* translators: %s: archive format, e.g. ZIP or TAR.ZST */ echo esc_html( sprintf( __( 'Files (%s) on Google Drive', 'backupease' ), $zip_format ) ); ?>
									</a>
								<?php } ?>
							</div>
						</div>
					<?php } ?>
					<?php
					$failed_destinations  = $backup['failed_destinations'] ?? []; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					$uploadable_providers = array_diff( $available_remote_providers ?? [], $storage_locations, $failed_destinations ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					$upload_targets       = array_values( array_unique( array_merge( $failed_destinations, $uploadable_providers ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					$has_orphan_local     = ( $backup['db_exists'] || $backup['zip_exists'] ) && ! in_array( 'local', $storage_locations, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					?>
					<?php
					// An upload reads the backup from this server, so a row whose files are gone
					// has nothing to send. A row with no copy anywhere is a dead record: it can
					// only be removed.
					$has_local_files = $backup['db_exists'] || $backup['zip_exists']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					$is_dead_record  = ! $has_db && ! $has_zip && empty( $storage_locations ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
					?>
					<?php if ( $has_local_files && ! empty( $upload_targets ) ) { ?>
						<div class="pwp-menu">
							<button type="button" class="pwp-act-btn pwp-menu-toggle" aria-haspopup="true" aria-expanded="false">
								<?php UiIcons::render( 'upload' ); ?>
								<?php esc_html_e( 'Upload to', 'backupease' ); ?>
								<?php UiIcons::render( 'chevron-d', 'pwp-menu-caret' ); ?>
							</button>
							<div class="pwp-menu-panel" role="menu" hidden>
								<?php
								foreach ( $upload_targets as $location ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
									$location_label = $storage_labels[ $location ] ?? ucfirst( $location ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
									/* translators: %s: storage location label (e.g. "Google Drive") */
									$upload_label = sprintf( __( 'Upload to %s', 'backupease' ), $location_label ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
									?>
									<button type="button" role="menuitem" class="pwp-menu-item backupease-retry-upload"
											data-backup-id="<?php echo esc_attr( $backup['id'] ); ?>"
											data-provider="<?php echo esc_attr( $location ); ?>"
											title="<?php echo esc_attr( $upload_label ); ?>">
										<?php UiIcons::render( 'upload' ); ?>
										<?php echo esc_html( $location_label ); ?>
									</button>
								<?php } ?>
							</div>
						</div>
					<?php } ?>
					<?php if ( $backup['db_exists'] || $backup['zip_exists'] ) { ?>
						<button type="button" class="pwp-act-btn backupease-copy-path"
								data-db-path="<?php echo esc_attr( $backup['db_file'] ?? '' ); ?>"
								data-zip-path="<?php echo esc_attr( $backup['zip_file'] ?? '' ); ?>"
								title="<?php esc_attr_e( 'Copy file path for FTP/File Manager download', 'backupease' ); ?>">
							<?php UiIcons::render( 'copy' ); ?>
							<?php esc_html_e( 'Copy Path', 'backupease' ); ?>
						</button>
					<?php } ?>
					<?php if ( $is_dead_record ) { ?>
						<button type="button" class="pwp-act-btn danger backupease-delete-from-provider"
								data-backup-id="<?php echo esc_attr( $backup['id'] ); ?>"
								data-provider="all"
								data-label="<?php esc_attr_e( 'the backup list', 'backupease' ); ?>"
								title="<?php esc_attr_e( 'This backup has no files left anywhere. Remove it from the list.', 'backupease' ); ?>">
							<?php UiIcons::render( 'trash' ); ?>
							<?php esc_html_e( 'Remove', 'backupease' ); ?>
						</button>
					<?php } ?>
					<?php if ( $has_orphan_local ) { ?>
						<button type="button" class="pwp-act-btn danger backupease-delete-from-provider"
								data-backup-id="<?php echo esc_attr( $backup['id'] ); ?>"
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
