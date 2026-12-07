<?php
/**
 * BackupEase emergency restore page.
 *
 * Restores a backup kept on this server when WordPress itself cannot load. It is
 * opened directly, never through WordPress, and answers 404 to anyone without a
 * live emergency link made from BackupEase settings or WP-CLI.
 *
 * ABSPATH points at a folder whose wp-settings.php only returns. The plugin's own
 * classes check that ABSPATH is defined before running, and wp-config.php ends by
 * loading wp-settings.php from ABSPATH, so a config that has to be run to be read
 * loads nothing else.
 *
 * @package BackupEase
 */

// phpcs:disable WordPress.PHP.IniSet.display_errors_Disallowed, PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors, Squiz.PHP.DiscouragedFunctions.Discouraged -- Errors must never be shown to a visitor of this page.
ini_set( 'display_errors', '0' );
// phpcs:enable WordPress.PHP.IniSet.display_errors_Disallowed, PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors, Squiz.PHP.DiscouragedFunctions.Discouraged

// Opened directly there is no ABSPATH yet: run the page. Loaded from inside WordPress ABSPATH is set, so nothing runs.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/stub/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Stands in for WordPress's own constant, see above.

	$backupease_plugin_dir = dirname( __DIR__ );

	require_once __DIR__ . '/includes/wordpress-stand-ins.php';
	require_once __DIR__ . '/includes/wp-error.php';
	require_once $backupease_plugin_dir . '/includes/Logger.php';
	require_once $backupease_plugin_dir . '/includes/Restore/StandaloneDatabase.php';
	require_once $backupease_plugin_dir . '/includes/Restore/SqlImporter.php';
	require_once $backupease_plugin_dir . '/includes/Restore/TarReader.php';
	require_once $backupease_plugin_dir . '/includes/Restore/FileRestorer.php';
	require_once $backupease_plugin_dir . '/includes/Restore/RestorePointIndex.php';
	require_once $backupease_plugin_dir . '/includes/Restore/RestoreGuard.php';
	require_once $backupease_plugin_dir . '/includes/Restore/EmergencyAccess.php';
	require_once $backupease_plugin_dir . '/includes/Restore/PasswordCheck.php';
	require_once __DIR__ . '/includes/EmergencySite.php';
	require_once __DIR__ . '/includes/EmergencyRunner.php';
	require_once __DIR__ . '/includes/EmergencyPage.php';

	BackupEase\Restore\EmergencyPage::handle( $backupease_plugin_dir );

	exit;
}
