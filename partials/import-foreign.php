<?php
/**
 * Template: Import from another plugin
 *
 * The box under the restore list that finds UpdraftPlus backups and turns them into
 * BackupEase backups. Rendered by ForeignBackup::render() on the
 * backupease_restore_tab_after_list action.
 *
 * @package BackupEase
 */

defined( 'ABSPATH' ) || exit;

use BackupEase\Paths;
use BackupEase\Restore\ForeignBackup;
use BackupEase\UiIcons;

$backupease_updraft_dir = Paths::relative_to_site_root( ForeignBackup::get_updraft_dir() ) . '/';
?>
<div class="pwp-form-card" id="backupease-foreign-import"
	data-nonce="<?php echo esc_attr( wp_create_nonce( 'backupease_foreign_import' ) ); ?>"
	data-import-label="<?php esc_attr_e( 'Import', 'backupease' ); ?>"
	data-none-label="<?php esc_attr_e( 'No UpdraftPlus backups were found in that folder.', 'backupease' ); ?>"
	data-other-label="<?php esc_attr_e( 'Found, but not supported yet:', 'backupease' ); ?>"
	data-failed-label="<?php esc_attr_e( 'The import stopped. Please try again.', 'backupease' ); ?>">
	<div class="pwp-form-card-head">
		<?php UiIcons::render( 'upload' ); ?>
		<h3><?php esc_html_e( 'Import from another plugin', 'backupease' ); ?></h3>
	</div>
	<div class="pwp-form-card-body">
		<p>
			<?php
			printf(
				/* translators: %s: folder path such as wp-content/updraft/ */
				esc_html__( 'Restore a backup made by UpdraftPlus. Copy its backup files into %s (its usual folder), then scan. The database and the uploads are imported as a new backup in the list above, which you can test and restore like any other, with the same undo.', 'backupease' ),
				'<code>' . esc_html( $backupease_updraft_dir ) . '</code>'
			);
			?>
		</p>
		<p class="backupease-restore-note"><?php esc_html_e( 'Plugins, themes and other files are not restored in this version. Imported backups follow your local retention setting, like manual backups, so they can be removed by it.', 'backupease' ); ?></p>
		<div class="pwp-action-group">
			<button type="button" class="pwp-btn pwp-btn-secondary button" id="backupease-foreign-scan">
				<?php UiIcons::render( 'search' ); ?>
				<?php esc_html_e( 'Scan for backups', 'backupease' ); ?>
			</button>
		</div>
		<p id="backupease-foreign-status" role="status" aria-live="polite"></p>
		<div class="pwp-table-wrap" id="backupease-foreign-list"></div>
	</div>
</div>
