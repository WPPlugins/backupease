<?php
/**
 * Plugin Name: BackupEase - Scheduled Backup, Restore & Site Migration
 * Plugin URI: https://precisionwp.net/product/backupease/
 * Description: WordPress backups that finish on large sites - WP-CLI and chunked processing mean no more server timeouts.
 * Version: 2.8.0
 * Author: PrecisionWP
 * Author URI: https://precisionwp.net/
 * License: GPL2
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: backupease
 * Domain Path: /languages
 * Requires PHP: 7.4
 * Requires at least: 5.3
 */

defined( 'ABSPATH' ) || exit;

// Plugin constants
define( 'BACKUPEASE_VERSION', '2.8.0' );
define( 'BACKUPEASE_NAME', 'BackupEase' );
define( 'BACKUPEASE_SLUG', 'backupease' );
define( 'BACKUPEASE_FILE', __FILE__ );
define( 'BACKUPEASE_DIR', plugin_dir_path( __FILE__ ) );
define( 'BACKUPEASE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BACKUPEASE_BASENAME', plugin_basename( __FILE__ ) );

// Autoloader
spl_autoload_register( function( $class ) {
	$prefix   = 'BackupEase\\';
	$base_dir = BACKUPEASE_DIR . 'includes/';
	
	$len = strlen( $prefix );
	if ( 0 !== strncmp( $prefix, $class, $len ) ) {
		return;
	}
	
	$relative_class = substr( $class, $len );
	$file           = $base_dir . str_replace( '\\', '/', $relative_class ) . '.php';
	
	if ( file_exists( $file ) ) {
		require $file;
	}
} );

if ( ! version_compare( PHP_VERSION, '7.4', '>=' ) ) {
	add_action( 'admin_notices', 'backupease_fail_php_version' );
} elseif ( ! version_compare( get_bloginfo( 'version' ), '5.3', '>=' ) ) {
	add_action( 'admin_notices', 'backupease_fail_wp_version' );
} else {
	// The link in the recovery email, and keeping BackupEase first in the list of active
	// plugins so it is loaded before anything that can crash. Both are added here, at file
	// scope, rather than on plugins_loaded, which only fires once every plugin has loaded.
	// Nothing in this block may depend on anything that can fail.
	add_filter( 'recovery_mode_email', [ 'BackupEase\Restore\RecoveryEmail', 'filter' ], 10, 2 );
	add_filter( 'pre_update_option_active_plugins', [ 'BackupEase\Restore\RecoveryEmail', 'load_first' ] );
	add_action( 'admin_init', [ 'BackupEase\Restore\RecoveryEmail', 'maybe_reorder_once' ] );

	// Plugin activation
	register_activation_hook( __FILE__, function() {
		BackupEase\Plugin::activate();
	} );
	
	// Plugin deactivation
	register_deactivation_hook( __FILE__, function() {
		BackupEase\Plugin::deactivate();
	} );
	
	// The translations bundled with the plugin are not found on their own: WordPress
	// looks in wp-content/languages, where the wordpress.org language pack lands, and
	// in whatever folder a plugin registers for itself, and nowhere else. Registering
	// ours means a locale is translated from the moment the plugin is installed rather
	// than whenever the language pack turns up. On init rather than plugins_loaded,
	// because WordPress 6.7 and later warn about a text domain loaded any earlier.
	add_action( 'init', function() {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Loads the translations bundled in /languages, which WordPress does not look for on its own.
		load_plugin_textdomain( 'backupease', false, dirname( BACKUPEASE_BASENAME ) . '/languages' );
	} );

	// Initialize plugin
	add_action( 'plugins_loaded', function() {
		BackupEase\FileHandler::maybe_randomize_base_dir();

		BackupEase\Plugin::get_instance();
		BackupEase\BackupHistory::init();
		
		if ( is_admin() ) {
			new BackupEase\Features\ReviewRequest();

			new BackupEase\PrivacyPolicy();

			add_action( 'wp_ajax_backupease_revoke_google_drive', [ BackupEase\StorageProviders\GoogleDrive::class, 'ajax_revoke' ] );

			add_action( 'wp_ajax_backupease_list_google_drive_folders', [ BackupEase\StorageProviders\GoogleDrive::class, 'ajax_list_folders' ] );
			add_action( 'wp_ajax_backupease_create_google_drive_folder', [ BackupEase\StorageProviders\GoogleDrive::class, 'ajax_create_folder' ] );
			add_action( 'admin_enqueue_scripts', 'backupease_gd_folder_picker_i18n', 20 );
		}
	} );
	
	// Load WP-CLI command
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once BACKUPEASE_DIR . 'includes/CLI/BackupCommand.php';
		WP_CLI::add_command( 'backupease', 'BackupEase\CLI\BackupCommand' );

		require_once BACKUPEASE_DIR . 'includes/CLI/ScheduleCommand.php';
		WP_CLI::add_command( 'backupease schedule', 'BackupEase\CLI\ScheduleCommand' );
	}
}

/**
 * Outputs an error message informing the user that the PHP version is outdated.
 * @return void
 */
function backupease_fail_php_version(): void {
	$html_message = sprintf(
		'<div class="error"><h3>%1$s</h3><p>%2$s</p></div>',
		esc_html__( "BackupEase isn't running because PHP is outdated.", 'backupease' ),
		sprintf(
		/* translators: %s: PHP version. */
			esc_html__( 'Update to version %s and get back to creating!', 'backupease' ),
			'7.4'
		),
	);
	
	echo wp_kses_post( $html_message );
}

/**
 * Adds the Google Drive folder picker labels to the script's translated strings.
 *
 * The strings are plain text: the browser shows them with .text().
 *
 * @param string $hook Current admin page hook.
 *
 * @return void
 */
function backupease_gd_folder_picker_i18n( string $hook ): void {
	if ( 'toplevel_page_backupease' !== $hook || ! wp_script_is( BACKUPEASE_NAME, 'enqueued' ) ) {
		return;
	}

	$strings = [
		'gdChooseFolder'     => __( 'Choose folder', 'backupease' ),
		'gdFolderListLabel'  => __( 'Google Drive folders', 'backupease' ),
		'gdFolderRoot'       => __( 'My Drive (root)', 'backupease' ),
		'gdFolderLoading'    => __( 'Loading folders…', 'backupease' ),
		'gdFolderNone'       => __( 'No folders yet. Create one below.', 'backupease' ),
		'gdFolderHelp'       => __( 'Only folders made by BackupEase are listed. Google does not let BackupEase use a folder you made yourself in Drive, so create the folder here.', 'backupease' ),
		'gdNewFolderLabel'   => __( 'New folder name', 'backupease' ),
		'gdCreateFolder'     => __( 'Create folder', 'backupease' ),
		'gdFolderCreated'    => __( 'Folder created. Click Save Settings to use it.', 'backupease' ),
		'gdFolderChosen'     => __( 'Folder chosen. Click Save Settings to use it.', 'backupease' ),
		'gdFolderNameNeeded' => __( 'Enter a folder name.', 'backupease' ),
		'gdTestConnection'   => __( 'Test connection', 'backupease' ),
		'gdTestSaveFirst'    => __( 'Save Settings first, then test.', 'backupease' ),
		'gdFolderFilter'     => __( 'Filter folders', 'backupease' ),
		'gdFolderMore'       => __( 'Only the newest 1,000 folders are listed.', 'backupease' ),
	];

	wp_add_inline_script(
		BACKUPEASE_NAME,
		'if ( window.BackupEaseAjaxObj ) { BackupEaseAjaxObj.i18n = Object.assign( BackupEaseAjaxObj.i18n || {}, ' . wp_json_encode( $strings ) . ' ); }',
		'before'
	);
}

/**
 * Outputs an error message notifying the user that BackupEase cannot run due to an outdated WordPress version.
 * @return void
 */
function backupease_fail_wp_version(): void {
	$html_message = sprintf(
		'<div class="error"><h3>%1$s</h3><p>%2$s</p></div>',
		esc_html__( "BackupEase isn't running because WordPress is outdated.", 'backupease' ),
		sprintf(
		/* translators: %s: WordPress version. */
			esc_html__( 'Update to version %s and get back to creating!', 'backupease' ),
			'5.3'
		),
	);
	
	echo wp_kses_post( $html_message );
}