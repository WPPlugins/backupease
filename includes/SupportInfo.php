<?php
namespace BackupEase;

use BackupEase\Backup\ArchiveBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Plain-text environment summary a user can paste into a support ticket.
 *
 * Holds versions, limits and backup-method details only. No URLs, paths,
 * credentials or other secrets are included.
 */
final class SupportInfo {

	/**
	 * Build the summary text.
	 *
	 * @return string One "Label: value" per line.
	 */
	public static function get_text(): string {
		global $wpdb;

		$settings = Plugin::get_settings();
		$yes_no   = static function ( $value ): string {
			return $value ? 'yes' : 'no';
		};

		$free_space = '';
		if ( function_exists( 'disk_free_space' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir makes this warn instead of returning false.
			$free = @disk_free_space( Paths::get_staging_dir() );
			if ( false !== $free && null !== $free ) {
				$free_space = size_format( (int) $free );
			}
		}

		$rows = [
			'BackupEase'           => defined( 'BACKUPEASE_VERSION' ) ? BACKUPEASE_VERSION : '',
			'WordPress'            => get_bloginfo( 'version' ),
			'Multisite'            => $yes_no( is_multisite() ),
			'PHP'                  => PHP_VERSION . ' (' . PHP_SAPI . ')',
			'Database'             => $wpdb->db_server_info(),
			'Web server'           => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'Memory limit'         => (string) ini_get( 'memory_limit' ),
			'Max execution time'   => (string) ini_get( 'max_execution_time' ),
			'Free disk space'      => $free_space,
			'Zip extension'        => $yes_no( class_exists( 'ZipArchive' ) ),
			'System zip'           => $yes_no( ArchiveBuilder::is_system_zip_available() ),
			'WP-CLI backups'       => $yes_no( ! empty( $settings['wpcli_enabled'] ) ),
			'Speed setting'        => (string) ( $settings['aggressiveness'] ?? '' ),
			'Storage'              => (string) ( $settings['storage_provider'] ?? '' ),
			'proc_open available'  => $yes_no( ServerCapabilities::function_available( 'proc_open' ) ),
			'WP cron disabled'     => $yes_no( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
			'Locale'               => get_locale(),
		];

		$lines = [];
		foreach ( $rows as $label => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			$lines[] = $label . ': ' . $value;
		}

		return implode( "\n", $lines );
	}
}
