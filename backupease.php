<?php
/**
 * Plugin Name: BackupEase - Scheduled Backup, Restore & Site Migration
 * Plugin URI: https://precisionwp.net/product/backupease/
 * Description: WordPress backups that finish on large sites - WP-CLI and chunked processing mean no more server timeouts.
 * Version: 2.3.0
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
define( 'BACKUPEASE_VERSION', '2.3.0' );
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
	// Plugin activation
	register_activation_hook( __FILE__, function() {
		BackupEase\Plugin::activate();
	} );
	
	// Plugin deactivation
	register_deactivation_hook( __FILE__, function() {
		BackupEase\Plugin::deactivate();
	} );
	
	// Initialize plugin
	add_action( 'plugins_loaded', function() {
		// Runs before anything resolves a path, so the rest of the request sees
		// one directory name. A no-op on every request after the first.
		BackupEase\FileHandler::maybe_randomize_base_dir();

		BackupEase\Plugin::get_instance();
		BackupEase\BackupHistory::init();
		
		// Not a settings-tab feature - a one-off marketing touchpoint, so it's
		// bootstrapped directly instead of going through Features.php.
		if ( is_admin() ) {
			new BackupEase\Features\ReviewRequest();
		}
	} );
	
	// Load WP-CLI command
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once BACKUPEASE_DIR . 'includes/CLI/BackupCommand.php';
		WP_CLI::add_command( 'backupease', 'BackupEase\CLI\BackupCommand' );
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