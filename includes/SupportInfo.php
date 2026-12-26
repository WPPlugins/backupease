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
			'BackupEase Pro'       => defined( 'BACKUPEASE_PRO_VERSION' ) ? BACKUPEASE_PRO_VERSION : 'not active',
			'Last backup'          => self::describe_last_backup(),
			'Last complete backup' => self::describe_last_complete_backup(),
			'Schedules on'         => (string) SiteHealth::count_enabled_schedules(),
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

	/**
	 * Status, date and short error of the newest backup record.
	 *
	 * @return string For example "failed 2026-11-25 03:00 UTC (Upload failed)", or "none".
	 */
	private static function describe_last_backup(): string {
		$ids = get_posts(
			[
				'post_type'              => BackupHistory::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'orderby'                => [
					'date' => 'DESC',
					'ID'   => 'DESC',
				],
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			]
		);

		if ( empty( $ids ) ) {
			return 'none';
		}

		$id     = (int) $ids[0];
		$status = (string) get_post_meta( $id, '_backupease_status', true );
		$text   = ( '' !== $status ? $status : 'unknown' ) . ' ' . gmdate( 'Y-m-d H:i', (int) get_post_time( 'U', true, $id ) ) . ' UTC';
		$error  = self::short_error( (string) get_post_meta( $id, '_backupease_error', true ) );

		return '' !== $error ? $text . ' (' . $error . ')' : $text;
	}

	/**
	 * Date and destinations of the newest complete backup.
	 *
	 * @return string For example "2026-11-25 03:00 UTC to local, googledrive", or "none".
	 */
	private static function describe_last_complete_backup(): string {
		$last = SiteHealth::get_last_complete_backup();

		if ( null === $last ) {
			return 'none';
		}

		return gmdate( 'Y-m-d H:i', $last['time'] ) . ' UTC to ' . implode( ', ', $last['locations'] );
	}

	/**
	 * Error text cut short, with anything that could name the site or a login taken out.
	 *
	 * Removes the backup folder name, the site's host and domain slug, email addresses,
	 * paths and web addresses, host and file names, and long key-like words.
	 *
	 * @param string $error Error saved on the backup record.
	 *
	 * @return string
	 */
	private static function short_error( string $error ): string {
		$error = wp_strip_all_tags( $error );

		$secrets = [ Paths::get_base_dir_name(), (string) wp_parse_url( home_url(), PHP_URL_HOST ), Paths::get_domain_slug() ];
		foreach ( $secrets as $secret ) {
			if ( '' !== $secret ) {
				$error = str_ireplace( $secret, '[site]', $error );
			}
		}

		$masks = [
			'/\S+@\S+/'                          => '[email]',
			'#\S*[/\\\\]\S*#'                    => '[path]',
			'/\S*[A-Za-z0-9-]\.[A-Za-z]{2,}\S*/' => '[name]',
			'/\b\d{1,3}(?:\.\d{1,3}){3}\b/'      => '[ip]',
			'/[A-Za-z0-9_+=-]{20,}/'             => '[key]',
		];
		foreach ( $masks as $pattern => $mask ) {
			$error = (string) preg_replace( $pattern, $mask, $error );
		}

		$error = trim( (string) preg_replace( '/\s+/', ' ', $error ) );

		return wp_html_excerpt( $error, 120, '...' );
	}
}
