<?php
/**
 * Backup Log Table Partial
 *
 * Variables injected from ajax_get_backup_log_history():
 *
 * @var array  $backups          Processed backup records for the current page.
 * @var int    $current_page     Current page number.
 * @var int    $total_pages      Total number of pages.
 * @var int    $per_page         Records per page.
 * @var int    $total_filtered   Total records after filters.
 * @var array  $storage_labels   Slug → human label map.
 */

defined( 'ABSPATH' ) || exit;

use BackupEase\Icons;
use BackupEase\Msg;
use BackupEase\Restore\BackupVerifier;
use BackupEase\UiIcons;

// ── Static SVG icons ─────────────────────────────────────────────────────────
$backupease_svg_download = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>';
$backupease_svg_trash    = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/></svg>';
$backupease_svg_server   = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6H4a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2zm0 8H4a2 2 0 0 0-2 2v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a2 2 0 0 0-2-2z"/></svg>';
$backupease_svg_gdrive   = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2L2 19h20L12 2z"/><path d="M2 19h8.5M21.5 19h-8.5M12 2l4.25 7.5M12 2L7.75 9.5M7.75 9.5H16.25"/></svg>';

$backupease_storage_icons = [
	'local'       => $backupease_svg_server,
	'googledrive' => $backupease_svg_gdrive,
];

$backupease_type_labels = [
	'full'     => __( 'Full', 'backupease' ),
	'database' => __( 'Database', 'backupease' ),
	'files'    => __( 'Files', 'backupease' ),
];

if ( empty( $backups ) ) {
	?>
	<tr>
		<td colspan="8" style="text-align: center; padding: 40px 16px; color: var(--be-muted);">
			<?php esc_html_e( 'No backups found matching your filters.', 'backupease' ); ?>
		</td>
	</tr>
	<?php
} else {
	foreach ( $backups as $backupease_backup ) {
		$backupease_ts       = ! empty( $backupease_backup['started_at'] ) ? strtotime( $backupease_backup['started_at'] ) : 0;
		$backupease_date_str = $backupease_ts ? date_i18n( get_option( 'date_format' ), $backupease_ts ) : '-';
		$backupease_time_str = $backupease_ts ? date_i18n( get_option( 'time_format' ), $backupease_ts ) : '';

		$backupease_type_label   = $backupease_type_labels[ $backupease_backup['type'] ] ?? esc_html__( 'Full', 'backupease' );
		$backupease_method_label = ( 'wpcli' === $backupease_backup['method'] ) ? 'WP-CLI' : 'PHP';

		// Status pill class + label.
		$backupease_status_class = 'pwp-pill-muted';
		$backupease_status_label = '-';
		if ( 'success' === $backupease_backup['status_key'] ) {
			$backupease_status_class = 'pwp-pill-success';
			$backupease_status_label = '&#10003; ' . __( 'Success', 'backupease' );
		} elseif ( 'warning' === $backupease_backup['status_key'] ) {
			$backupease_status_class = 'pwp-pill-warn';
			$backupease_status_label = '&#9888; ' . __( 'Warning', 'backupease' );
		} elseif ( 'failed' === $backupease_backup['status_key'] ) {
			$backupease_status_class = 'pwp-pill-fail';
			$backupease_status_label = '&#10007; ' . __( 'Failed', 'backupease' );
		}

		// Checksums recorded when the backup finished, and the last Verify result.
		$backupease_is_complete = in_array( $backupease_backup['status_key'], [ 'success', 'warning' ], true );
		$backupease_checksums   = [];
		foreach ( [ 'db', 'zip' ] as $backupease_part ) {
			$backupease_hash = (string) get_post_meta( (int) $backupease_backup['id'], '_backupease_' . $backupease_part . '_sha256', true );
			if ( '' !== $backupease_hash ) {
				$backupease_checksums[ $backupease_part ] = $backupease_hash;
			}
		}

		$backupease_verify       = get_post_meta( (int) $backupease_backup['id'], BackupVerifier::RESULT_META, true );
		$backupease_verify_label = '';
		$backupease_verify_class = 'pwp-pill-muted';
		$backupease_verify_when  = '';
		if ( is_array( $backupease_verify ) && ! empty( $backupease_verify['status'] ) ) {
			$backupease_verify_when = sprintf(
				/* translators: %s: date and time of the last check */
				__( 'Last checked: %s', 'backupease' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $backupease_verify['time'] ?? 0 ) )
			);
			if ( 'passed' === $backupease_verify['status'] ) {
				$backupease_verify_class = 'pwp-pill-success';
				$backupease_verify_label = '&#10003; ' . __( 'Verified', 'backupease' );
			} elseif ( 'failed' === $backupease_verify['status'] ) {
				$backupease_verify_class = 'pwp-pill-fail';
				$backupease_verify_label = '&#10007; ' . __( 'Verification failed', 'backupease' );
			} elseif ( 'unchecked' === $backupease_verify['status'] ) {
				$backupease_verify_label = __( 'Not checked', 'backupease' );
			}
		}

		// Build separate download URLs for DB and ZIP files.
		$backupease_download_db_url  = '';
		$backupease_download_zip_url = '';
		if ( $backupease_backup['can_download_db'] ) {
			$backupease_download_db_url = add_query_arg(
				[
					'action'    => 'backupease_download_backup',
					'security'  => wp_create_nonce( 'download_backup' ),
					'backup_id' => $backupease_backup['id'],
					'file_type' => 'db',
				],
				admin_url( 'admin-ajax.php' )
			);
		}
		if ( $backupease_backup['can_download_zip'] ) {
			$backupease_download_zip_url = add_query_arg(
				[
					'action'    => 'backupease_download_backup',
					'security'  => wp_create_nonce( 'download_backup' ),
					'backup_id' => $backupease_backup['id'],
					'file_type' => 'zip',
				],
				admin_url( 'admin-ajax.php' )
			);
		}
		?>
		<tr>
			<td>
				<div class="cell-datetime">
					<div class="date"><?php echo esc_html( $backupease_date_str ); ?></div>
					<?php if ( $backupease_time_str ) { ?>
						<div class="time"><?php echo esc_html( $backupease_time_str ); ?></div>
					<?php } ?>
				</div>
			</td>
			<td>
				<span class="pwp-pill pwp-pill-citron"><?php echo esc_html( $backupease_type_label ); ?></span>
			</td>
			<td>
				<span class="be-log-duration"><?php echo esc_html( $backupease_backup['size_formatted'] ); ?></span>
			</td>
			<td>
				<span class="be-log-duration"><?php echo esc_html( $backupease_backup['duration_formatted'] ); ?></span>
			</td>
			<td>
				<span class="pwp-pill pwp-pill-citron"><?php echo esc_html( $backupease_method_label ); ?></span>
			</td>
			<td>
				<?php foreach ( $backupease_backup['storage_locations'] as $backupease_loc ) { ?>
					<span class="pwp-pill pwp-pill-muted" style="margin: 1px 2px;">
						<?php echo wp_kses( $backupease_storage_icons[ $backupease_loc ] ?? $backupease_svg_server, Icons::get_allowed_svg_tags() ); ?>
						<?php echo esc_html( $storage_labels[ $backupease_loc ] ?? ucfirst( $backupease_loc ) ); ?>
					</span>
				<?php } ?>
			</td>
			<td>
				<span class="pwp-pill <?php echo esc_attr( $backupease_status_class ); ?>"><?php echo esc_html( $backupease_status_label ); ?></span>
				<?php if ( ! empty( $backupease_backup['error'] ) ) { ?>
					<div class="be-log-error-hint"><?php echo esc_html( Msg::render_stored( (string) $backupease_backup['error'], $backupease_backup['error_msg'] ?? null ) ); ?></div>
				<?php } ?>
				<?php if ( $backupease_is_complete ) { ?>
					<div class="be-log-checksums">
						<?php if ( empty( $backupease_checksums ) ) { ?>
							<span class="be-log-checksum-none"><?php esc_html_e( 'No checksum recorded', 'backupease' ); ?></span>
						<?php } ?>
						<?php foreach ( $backupease_checksums as $backupease_part => $backupease_hash ) { ?>
							<div class="be-log-checksum">
								<span>
									<?php
									/* translators: %s: Database or Files */
									echo esc_html( sprintf( __( '%s SHA-256:', 'backupease' ), 'db' === $backupease_part ? __( 'Database', 'backupease' ) : __( 'Files', 'backupease' ) ) );
									?>
								</span>
								<code title="<?php echo esc_attr( $backupease_hash ); ?>"><?php echo esc_html( substr( $backupease_hash, 0, 12 ) . '…' ); ?></code>
								<button type="button" class="pwp-act-btn backupease-copy-value be-log-checksum-copy" data-copy="<?php echo esc_attr( $backupease_hash ); ?>" aria-label="<?php esc_attr_e( 'Copy the full checksum', 'backupease' ); ?>"><?php esc_html_e( 'Copy', 'backupease' ); ?></button>
							</div>
						<?php } ?>
						<?php if ( $backupease_verify_label ) { ?>
							<span class="pwp-pill <?php echo esc_attr( $backupease_verify_class ); ?>" title="<?php echo esc_attr( $backupease_verify_when ); ?>"><?php echo esc_html( $backupease_verify_label ); ?></span>
						<?php } ?>
					</div>
				<?php } ?>
			</td>
			<td>
				<div class="pwp-action-group">
					<?php if ( $backupease_download_db_url || $backupease_download_zip_url ) { ?>
						<div class="pwp-menu">
							<button type="button" class="pwp-act-btn pwp-menu-toggle" aria-haspopup="true" aria-expanded="false">
								<?php echo wp_kses( $backupease_svg_download, Icons::get_allowed_svg_tags() ); ?>
								<?php esc_html_e( 'Download', 'backupease' ); ?>
								<?php UiIcons::render( 'chevron-d', 'pwp-menu-caret' ); ?>
							</button>
							<div class="pwp-menu-panel" role="menu" hidden>
								<?php if ( $backupease_download_db_url ) { ?>
									<a role="menuitem" class="pwp-menu-item backupease-log-download-db" href="<?php echo esc_url( $backupease_download_db_url ); ?>" title="<?php esc_attr_e( 'Download Database (SQL)', 'backupease' ); ?>">
										<?php UiIcons::render( 'database' ); ?>
										<?php esc_html_e( 'Database (SQL)', 'backupease' ); ?>
									</a>
								<?php } ?>
								<?php if ( $backupease_download_zip_url ) { ?>
									<a role="menuitem" class="pwp-menu-item backupease-log-download-zip" href="<?php echo esc_url( $backupease_download_zip_url ); ?>" title="<?php /* translators: %s: archive format, e.g. ZIP or TAR.ZST */ echo esc_attr( sprintf( __( 'Download Files (%s)', 'backupease' ), $backupease_backup['zip_format'] ?? 'ZIP' ) ); ?>">
										<?php UiIcons::render( 'files' ); ?>
										<?php /* translators: %s: archive format, e.g. ZIP or TAR.ZST */ echo esc_html( sprintf( __( 'Files (%s)', 'backupease' ), $backupease_backup['zip_format'] ?? 'ZIP' ) ); ?>
									</a>
								<?php } ?>
							</div>
						</div>
					<?php } ?>
					<?php if ( $backupease_is_complete && ! empty( $backupease_checksums ) ) { ?>
						<button
							type="button"
							class="pwp-act-btn backupease-log-verify"
							data-backup-id="<?php echo esc_attr( (string) $backupease_backup['id'] ); ?>"
							data-nonce="<?php echo esc_attr( wp_create_nonce( BackupVerifier::ACTION ) ); ?>"
							data-busy="<?php esc_attr_e( 'Verifying…', 'backupease' ); ?>"
							data-timeout="<?php esc_attr_e( 'The check could not finish. The file may be too large to check in one go. This does not mean the backup is damaged.', 'backupease' ); ?>"
							title="<?php esc_attr_e( 'Check the stored copies against their checksums', 'backupease' ); ?>"
						><?php esc_html_e( 'Verify', 'backupease' ); ?></button>
					<?php } ?>
					<button
						type="button"
						class="pwp-act-btn pwp-act-btn-icon danger backupease-log-delete"
						data-backup-id="<?php echo esc_attr( (string) $backupease_backup['id'] ); ?>"
						title="<?php esc_attr_e( 'Delete this log entry and its files', 'backupease' ); ?>"
						aria-label="<?php esc_attr_e( 'Delete this log entry and its files', 'backupease' ); ?>"
					><?php echo wp_kses( $backupease_svg_trash, Icons::get_allowed_svg_tags() ); ?></button>
				</div>
			</td>
		</tr>
		<?php
	}
}

// ── Table footer: count + pagination ─────────────────────────────────────────
$backupease_offset_start = ( ( $current_page - 1 ) * $per_page ) + 1;
$backupease_offset_end   = min( $current_page * $per_page, $total_filtered );
?>
<tr class="backupease-log-footer-row" data-footer="1">
	<td colspan="8" style="padding: 0;">
		<div class="table-footer">
			<div class="table-count">
				<?php
				if ( $total_filtered > 0 ) {
					echo esc_html(
						sprintf(
							/* translators: 1: first entry number, 2: last entry number, 3: total */
							__( 'Showing %1$d–%2$d of %3$d entries', 'backupease' ),
							$backupease_offset_start,
							$backupease_offset_end,
							$total_filtered
						)
					);
				} else {
					esc_html_e( 'No entries', 'backupease' );
				}
				?>
			</div>
			<?php if ( $total_pages > 1 ) { ?>
				<div class="pwp-pagination">
					<button
						type="button"
						class="pwp-page-btn backupease-log-page-btn"
						data-page="<?php echo esc_attr( (string) max( 1, $current_page - 1 ) ); ?>"
						<?php if ( 1 === $current_page ) { ?>
							disabled
						<?php } ?>
					>
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
					</button>
					<?php for ( $backupease_p = 1; $backupease_p <= $total_pages; $backupease_p++ ) { ?>
						<button
							type="button"
							class="pwp-page-btn backupease-log-page-btn<?php echo ( $backupease_p === $current_page ) ? ' active' : ''; ?>"
							data-page="<?php echo esc_attr( (string) $backupease_p ); ?>"
						><?php echo esc_html( (string) $backupease_p ); ?></button>
					<?php } ?>
					<button
						type="button"
						class="pwp-page-btn backupease-log-page-btn"
						data-page="<?php echo esc_attr( (string) min( $total_pages, $current_page + 1 ) ); ?>"
						<?php if ( $current_page === $total_pages ) { ?>
							disabled
						<?php } ?>
					>
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg>
					</button>
				</div>
			<?php } ?>
		</div>
	</td>
</tr>