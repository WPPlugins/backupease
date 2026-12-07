<?php
/**
 * Plugin Name: BackupEase - Scheduled Backup, Restore & Site Migration
 * Plugin URI: https://precisionwp.net/product/backupease/
 * Description: WordPress backups that finish on large sites - WP-CLI and chunked processing mean no more server timeouts.
 * Version: 2.7.0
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
define( 'BACKUPEASE_VERSION', '2.7.0' );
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