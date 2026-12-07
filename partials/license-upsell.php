<?php
/**
 * License tab - upsell view (shown when BackupEase Pro is not active).
 *
 * @package BackupEase
 */

defined( 'ABSPATH' ) || exit;

use BackupEase\Icons;
use BackupEase\UiIcons;

$backupease_purchase_url = apply_filters( 'backupease_pro_upsell_url', 'https://precisionwp.net/product/backupease/' );
?>
<div class="backupease-section">
	<div class="pwp-form-card">
		<div class="pwp-form-card-head">
			<?php UiIcons::render( 'license' ); ?>
			<h3><?php esc_html_e( 'BackupEase Pro', 'backupease' ); ?></h3>
			<span class="pwp-pill pwp-pill-citron" style="margin-left: auto;"><?php esc_html_e( 'Upgrade Available', 'backupease' ); ?></span>
		</div>

		<div class="pwp-form-card-body">
			<p style="margin: 0; font-size: 13px; color: var(--be-ink-2); line-height: 1.6;">
				<?php esc_html_e( 'Unlock the full power of BackupEase with a Pro license. Get advanced scheduling, additional cloud storage providers, site migration, and priority support.', 'backupease' ); ?>
			</p>

			<div class="backupease-grid" style="grid-template-columns: repeat( 2, 1fr );">
				<div class="backupease-card overview-card">
					<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
						<span style="color: var(--be-moss); width: 20px; height: 20px; flex-shrink: 0;">
							<?php echo wp_kses( UiIcons::get( 'schedule' ), Icons::get_allowed_svg_tags() ); ?>
						</span>
						<strong style="font-size: 13px; color: var(--be-ink); font-weight: 600;"><?php esc_html_e( 'Advanced Scheduling', 'backupease' ); ?></strong>
					</div>
					<p style="margin: 0; font-size: 12px; color: var(--be-muted); line-height: 1.5;">
						<?php esc_html_e( 'Create multiple independent schedules with fine-grained frequency control and per-schedule storage destinations.', 'backupease' ); ?>
					</p>
				</div>

				<div class="backupease-card overview-card">
					<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
						<span style="color: var(--be-moss); width: 20px; height: 20px; flex-shrink: 0;">
							<?php echo wp_kses( UiIcons::get( 'cloud' ), Icons::get_allowed_svg_tags() ); ?>
						</span>
						<strong style="font-size: 13px; color: var(--be-ink); font-weight: 600;"><?php esc_html_e( 'Extra Cloud Storage', 'backupease' ); ?></strong>
					</div>
					<p style="margin: 0; font-size: 12px; color: var(--be-muted); line-height: 1.5;">
						<?php esc_html_e( 'Send backups to Amazon S3, Dropbox, OneDrive, SFTP, and FTP in addition to the built-in providers.', 'backupease' ); ?>
					</p>
				</div>

				<div class="backupease-card overview-card">
					<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
						<span style="color: var(--be-moss); width: 20px; height: 20px; flex-shrink: 0;">
							<?php echo wp_kses( UiIcons::get( 'migration' ), Icons::get_allowed_svg_tags() ); ?>
						</span>
						<strong style="font-size: 13px; color: var(--be-ink); font-weight: 600;"><?php esc_html_e( 'Site Migration', 'backupease' ); ?></strong>
					</div>
					<p style="margin: 0; font-size: 12px; color: var(--be-muted); line-height: 1.5;">
						<?php esc_html_e( 'Pull an entire live site - files and database - directly into this install with a guided migration wizard.', 'backupease' ); ?>
					</p>
				</div>

				<div class="backupease-card overview-card">
					<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
						<span style="color: var(--be-moss); width: 20px; height: 20px; flex-shrink: 0;">
							<?php echo wp_kses( UiIcons::get( 'shield' ), Icons::get_allowed_svg_tags() ); ?>
						</span>
						<strong style="font-size: 13px; color: var(--be-ink); font-weight: 600;"><?php esc_html_e( 'Priority Support', 'backupease' ); ?></strong>
					</div>
					<p style="margin: 0; font-size: 12px; color: var(--be-muted); line-height: 1.5;">
						<?php esc_html_e( 'Get faster responses from the dedicated Pro support queue, with direct access to the development team.', 'backupease' ); ?>
					</p>
				</div>
			</div>

			<div>
				<a href="<?php echo esc_url( $backupease_purchase_url ); ?>" class="pwp-btn pwp-btn-primary" target="_blank" rel="noopener noreferrer">
					<?php UiIcons::render( 'license' ); ?>
					<span class="label"><?php esc_html_e( 'Upgrade to Pro', 'backupease' ); ?></span>
				</a>
			</div>
		</div>
	</div>
</div>