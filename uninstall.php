<?php
/**
 * Runs when BackupEase is deleted from the Plugins screen.
 *
 * Scheduled events are always removed. Backups, settings and the stored Google
 * Drive connection are removed only when "Delete backups and settings when the
 * plugin is deleted" is switched on, which it is not by default.
 *
 * This file is deliberately self-contained. WordPress loads it without the
 * plugin, so none of the plugin's classes or constants exist here.
 *
 * @package BackupEase
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove every scheduled event the plugin created on the current site.
 *
 * Walks the cron array instead of naming hooks, because schedules use a hook per
 * schedule id and single events carry arguments, which a plain clear does not match.
 *
 * @return void
 */
function backupease_uninstall_clear_cron() {
	$crons = _get_cron_array();

	if ( ! is_array( $crons ) ) {
		return;
	}

	$hooks = [];

	foreach ( $crons as $events ) {
		if ( ! is_array( $events ) ) {
			continue;
		}

		foreach ( array_keys( $events ) as $hook ) {
			if ( 0 === strpos( (string) $hook, 'backupease_' ) ) {
				$hooks[ $hook ] = true;
			}
		}
	}

	foreach ( array_keys( $hooks ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
}

/**
 * Delete a directory tree without ever following a link out of it.
 *
 * A symbolic link, junction or hard link is removed as a link and never entered,
 * and every real path is checked to still sit under the directory being deleted.
 *
 * @param string $dir Real path of the directory to empty and remove.
 *
 * @return void
 */
function backupease_uninstall_remove_tree( $dir ) {
	$prefix  = trailingslashit( wp_normalize_path( $dir ) );
	$entries = scandir( $dir );

	if ( false === $entries ) {
		return;
	}

	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		$path = $dir . DIRECTORY_SEPARATOR . $entry;

		if ( is_link( $path ) ) {
			if ( ! unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}

			continue;
		}

		$real = realpath( $path );

		if ( false === $real || 0 !== strpos( wp_normalize_path( $real ), $prefix ) ) {
			continue;
		}

		if ( is_dir( $real ) ) {
			backupease_uninstall_remove_tree( $real );
			rmdir( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		} else {
			unlink( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
}

/**
 * Delete the working directory of the current site, uploads/backupease-<secret>.
 *
 * @return void
 */
function backupease_uninstall_remove_backups_dir() {
	$secret = get_option( 'backupease_dir_secret', '' );
	$name   = ( is_string( $secret ) && 1 === preg_match( '/^[A-Za-z0-9]{32}$/', $secret ) ) ? 'backupease-' . $secret : 'backupease';

	$uploads = wp_upload_dir( null, false );
	$root    = realpath( $uploads['basedir'] );

	if ( false === $root ) {
		return;
	}

	$target = $root . DIRECTORY_SEPARATOR . $name;

	if ( is_link( $target ) ) {
		if ( ! unlink( $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			rmdir( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}

		return;
	}

	$real = realpath( $target );

	if ( false === $real || ! is_dir( $real ) ) {
		return;
	}

	if ( wp_normalize_path( dirname( $real ) ) !== wp_normalize_path( $root ) ) {
		return;
	}

	backupease_uninstall_remove_tree( $real );
	rmdir( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}

/**
 * Delete the backup history records, which are a custom post type.
 *
 * @return void
 */
function backupease_uninstall_remove_history() {
	do {
		$ids = get_posts(
			[
				'post_type'        => 'backupease_backup',
				'post_status'      => 'any',
				'numberposts'      => 100,
				'fields'           => 'ids',
				'no_found_rows'    => true,
			]
		);

		$deleted = 0;

		foreach ( $ids as $id ) {
			if ( false !== wp_delete_post( (int) $id, true ) ) {
				++$deleted;
			}
		}
	} while ( 0 < $deleted );
}

/**
 * Whether an option or transient belongs to BackupEase Pro, which can stay installed
 * after this plugin's data is removed.
 *
 * Pro keeps its settings, schedules and OAuth transients under "backupease_pro_", its
 * migration keys under "backupease_migration_", and two single keys of its own. Pro
 * stores no user meta. Add a name here whenever Pro starts using a new backupease_ key.
 *
 * @param string $name Option name, including the transient prefixes when it is one.
 *
 * @return bool
 */
function backupease_uninstall_is_pro_option( $name ) {
	$name = (string) preg_replace( '/^_transient_(?:timeout_)?/', '', (string) $name );

	if ( in_array( $name, [ 'backupease_local_wp_cli_path', 'backupease_bg_step_secret' ], true ) ) {
		return true;
	}

	return 0 === strpos( $name, 'backupease_pro_' ) || 0 === strpos( $name, 'backupease_migration_' );
}

/**
 * Delete every option and transient the plugin created on the current site,
 * which includes the directory secret and the encrypted Google Drive tokens.
 * Whatever BackupEase Pro owns is left alone, see backupease_uninstall_is_pro_option().
 *
 * @return void
 */
function backupease_uninstall_remove_options() {
	global $wpdb;

	$names = [];

	foreach ( [ 'backupease_', '_transient_backupease_', '_transient_timeout_backupease_' ] as $prefix ) {
		$pattern = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) );

		if ( ! is_array( $found ) ) {
			continue;
		}

		foreach ( $found as $name ) {
			if ( backupease_uninstall_is_pro_option( $name ) ) {
				continue;
			}

			$names[] = $name;
		}
	}

	foreach ( array_unique( $names ) as $name ) {
		if ( 0 === strpos( $name, '_transient_timeout_' ) ) {
			continue;
		}

		if ( 0 === strpos( $name, '_transient_' ) ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		} else {
			delete_option( $name );
		}
	}

	foreach ( array_unique( $names ) as $name ) {
		if ( 0 === strpos( $name, '_transient_timeout_' ) ) {
			delete_option( $name );
		}
	}
}

/**
 * Handle one site: always clear its events, and remove its data if asked.
 *
 * @return bool True when the site's data was removed.
 */
function backupease_uninstall_site() {
	backupease_uninstall_clear_cron();

	$settings = get_option( 'backupease_settings', [] );

	if ( ! is_array( $settings ) || empty( $settings['delete_on_uninstall'] ) || ! filter_var( $settings['delete_on_uninstall'], FILTER_VALIDATE_BOOLEAN ) ) {
		return false;
	}

	backupease_uninstall_remove_backups_dir();
	backupease_uninstall_remove_history();
	backupease_uninstall_remove_options();

	return true;
}

/**
 * Remove a Restore Guard left behind by a restore that stopped badly.
 *
 * It is code, not user data, so it goes whatever the "delete data" setting says. The
 * must-use folder is shared by a network, so this runs once. Only a regular file whose
 * header names the guard is removed.
 *
 * @return void
 */
function backupease_uninstall_remove_restore_guard() {
	if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
		return;
	}

	$path = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/backupease-restore-guard.php';

	if ( is_link( $path ) || ! is_file( $path ) ) {
		return;
	}

	$head = file_get_contents( $path, false, null, 0, 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

	if ( ! is_string( $head ) || false === strpos( $head, 'Plugin Name: BackupEase Restore Guard' ) ) {
		return;
	}

	unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
}

$backupease_removed = false;

if ( is_multisite() ) {
	$backupease_page = 0;

	do {
		$backupease_site_ids = get_sites(
			[
				'fields' => 'ids',
				'number' => 100,
				'offset' => $backupease_page * 100,
			]
		);

		foreach ( $backupease_site_ids as $backupease_site_id ) {
			switch_to_blog( (int) $backupease_site_id );

			if ( backupease_uninstall_site() ) {
				$backupease_removed = true;
			}

			restore_current_blog();
		}

		++$backupease_page;
	} while ( 100 === count( $backupease_site_ids ) );
} elseif ( backupease_uninstall_site() ) {
	$backupease_removed = true;
}

backupease_uninstall_remove_restore_guard();

// Per-user preferences are shared across a network, so they go once, and only when
// some site asked for its data to be removed.
if ( $backupease_removed ) {
	delete_metadata( 'user', 0, 'backupease_admin_theme', '', true );
	delete_metadata( 'user', 0, 'backupease_update_prompt_until', '', true );
}
