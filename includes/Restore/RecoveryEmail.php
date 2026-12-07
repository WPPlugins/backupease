<?php
namespace BackupEase\Restore;

use BackupEase\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * RecoveryEmail Class
 *
 * Adds a link to the emergency restore page to the email WordPress sends when a plugin
 * or a theme crashes the site.
 *
 * Everything here runs on a site that is already broken: the filter is called from the
 * fatal error handler, possibly after the request ran out of memory, and the load first
 * filter runs whenever the list of active plugins is saved. So none of it may depend on
 * anything that can fail, it reads settings with get_option() rather than through
 * Plugin, and every path ends in the email exactly as WordPress made it.
 */
final class RecoveryEmail {

	/**
	 * Settings key. Missing means on.
	 */
	public const SETTING = 'emergency_email_link';

	/**
	 * Option that remembers BackupEase has been moved to the front once.
	 */
	public const ORDERED_OPTION = 'backupease_load_first';

	/**
	 * Add the emergency restore link to the recovery mode email.
	 *
	 * @param mixed $email Email WordPress is about to send: to, subject, message, headers, attachments.
	 * @param mixed $url   Recovery mode link in the email.
	 *
	 * @return mixed The email, with a block added when there is something to restore.
	 */
	public static function filter( $email, $url = '' ) {
		try {
			if ( ! is_array( $email ) || ! isset( $email['message'] ) || ! is_string( $email['message'] ) ) {
				return $email;
			}

			if ( is_multisite() || ! self::is_enabled() ) {
				return $email;
			}

			$staging = Paths::get_staging_dir();
			$point   = self::newest_point( $staging );

			if ( null === $point ) {
				return $email;
			}

			$lifetime = self::lifetime();
			$token    = ( new EmergencyAccess( $staging ) )->create( $point['id'], null, $lifetime );

			if ( null === $token ) {
				return $email;
			}

			$block            = self::build_block( $point, EmergencyLink::build_url( $token ), $lifetime );
			$email['message'] = self::place_block( $email['message'], $block, is_string( $url ) ? $url : '' );

			return $email;
		} catch ( \Throwable $e ) {
			return $email;
		}
	}

	/**
	 * Keep BackupEase first in the list of active plugins.
	 *
	 * WordPress loads plugins in the order they are stored. A plugin that sorts before
	 * BackupEase and crashes while loading would otherwise stop the filter above from
	 * ever being added. Only moves BackupEase, and only when it is already in the list.
	 *
	 * @param mixed $plugins Active plugins, as stored.
	 *
	 * @return mixed
	 */
	public static function load_first( $plugins ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}

		$key = array_search( BACKUPEASE_BASENAME, $plugins, true );

		if ( false === $key ) {
			return $plugins;
		}

		unset( $plugins[ $key ] );
		array_unshift( $plugins, BACKUPEASE_BASENAME );

		return $plugins;
	}

	/**
	 * Move BackupEase to the front once, for sites that were already running it.
	 *
	 * Once, so a plugin that insists on being first is not fought over on every page.
	 *
	 * @return void
	 */
	public static function maybe_reorder_once(): void {
		if ( '1' === get_option( self::ORDERED_OPTION ) ) {
			return;
		}

		$active  = get_option( 'active_plugins', [] );
		$ordered = self::load_first( $active );

		if ( $ordered !== $active ) {
			update_option( 'active_plugins', $ordered );
		}

		update_option( self::ORDERED_OPTION, '1', false );
	}

	/**
	 * Name of the plugin that is loading before BackupEase, or '' when nothing is.
	 *
	 * @return string
	 */
	public static function get_blocking_plugin(): string {
		$active = get_option( 'active_plugins', [] );

		if ( ! is_array( $active ) || empty( $active ) || ! in_array( BACKUPEASE_BASENAME, $active, true ) ) {
			return '';
		}

		$first = reset( $active );

		if ( ! is_string( $first ) || BACKUPEASE_BASENAME === $first ) {
			return '';
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = get_plugins();

		return isset( $plugins[ $first ]['Name'] ) && '' !== $plugins[ $first ]['Name'] ? (string) $plugins[ $first ]['Name'] : $first;
	}

	/**
	 * Whether the link is added to the email. A site that never saved the setting has it on.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		$settings = get_option( 'backupease_settings', [] );

		if ( ! is_array( $settings ) || ! isset( $settings[ self::SETTING ] ) ) {
			return true;
		}

		return filter_var( $settings[ self::SETTING ], FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * How long the link works: a day, and never longer than WordPress keeps its own link.
	 *
	 * @return int Seconds.
	 */
	public static function lifetime(): int {
		$rate_limit = (int) apply_filters( 'recovery_mode_email_rate_limit', DAY_IN_SECONDS ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress core hook, read the same way core reads it.
		$ttl        = max( (int) apply_filters( 'recovery_mode_email_link_ttl', $rate_limit ), $rate_limit ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress core hook, read the same way core reads it.

		return max( 60, min( EmergencyAccess::LINK_LIFETIME, $ttl ) );
	}

	/**
	 * The newest backup that still has a file on this server.
	 *
	 * Read from the index file rather than the backup records: it is a plain file, so
	 * it costs no queries, and it is the list the emergency page itself shows.
	 *
	 * @param string $staging Absolute path to the staging folder.
	 *
	 * @return array|null id, date and label, or null when there is nothing to restore.
	 */
	private static function newest_point( string $staging ): ?array {
		$index = RestorePointIndex::read( $staging . '/' . RestorePointIndex::FILE_NAME );

		if ( null === $index ) {
			return null;
		}

		foreach ( $index['points'] as $point ) {
			if ( ! is_array( $point ) || (int) ( $point['id'] ?? 0 ) <= 0 ) {
				continue;
			}

			foreach ( [ 'db_file', 'zip_file' ] as $key ) {
				$name = isset( $point[ $key ] ) && is_string( $point[ $key ] ) ? basename( $point[ $key ] ) : '';

				if ( '' !== $name && is_file( $staging . '/' . $name ) ) {
					return [
						'id'    => (int) $point['id'],
						'date'  => isset( $point['date'] ) && is_string( $point['date'] ) ? $point['date'] : '',
						'label' => isset( $point['label'] ) && is_string( $point['label'] ) ? $point['label'] : '',
					];
				}
			}
		}

		return null;
	}

	/**
	 * Put the block where it is seen: right after the recovery mode paragraphs, above the
	 * technical details and the stack trace that can run to pages.
	 *
	 * The recovery mode link is the anchor, because the email text itself is translated
	 * and cannot be searched for. When the link is not there, or nothing follows its
	 * paragraphs, the block goes at the end, as it did before.
	 *
	 * @param string $message Email text as WordPress made it.
	 * @param string $block   Text to add, starting and ending with a line break.
	 * @param string $url     Recovery mode link, as in the email.
	 *
	 * @return string
	 */
	private static function place_block( string $message, string $block, string $url ): string {
		if ( '' !== $url ) {
			$pos = strpos( $message, $url );

			if ( false !== $pos ) {
				$line_end = strpos( $message, "\n", $pos );
				$next     = false === $line_end ? false : strpos( $message, "\n\n", $line_end + 2 );

				if ( false !== $next ) {
					return substr( $message, 0, $next ) . rtrim( $block, "\n" ) . substr( $message, $next );
				}
			}
		}

		return $message . $block;
	}

	/**
	 * The text added to the email. Plain text, like the rest of it.
	 *
	 * @param array  $point    id, date and label of the backup the link names.
	 * @param string $url      Link to the emergency page.
	 * @param int    $lifetime Seconds the link works.
	 *
	 * @return string
	 */
	private static function build_block( array $point, string $url, int $lifetime ): string {
		$text = self::get_text();
		$when = self::format_date( $point['date'] );

		if ( '' === $when ) {
			$when = '#' . $point['id'];
		}

		if ( '' !== $point['label'] ) {
			$when .= ' (' . sanitize_text_field( $point['label'] ) . ')';
		}

		return "\n\n" . $text['heading'] . "\n"
			. sprintf( $text['intro'], $when ) . "\n"
			. $url . "\n"
			. sprintf( $text['terms'], human_time_diff( time(), time() + $lifetime ) ) . "\n";
	}

	/**
	 * The three sentences, translated once the translations can be loaded safely.
	 *
	 * This can run before the text domain is loaded. Asking for a translation that early
	 * would make WordPress 6.7 and later complain, so the site language file is loaded
	 * here by name, and when there is none the English text is used as it is.
	 *
	 * @return array heading, intro and terms.
	 */
	private static function get_text(): array {
		if ( ! is_textdomain_loaded( 'backupease' ) ) {
			$file = BACKUPEASE_DIR . 'languages/backupease-' . get_locale() . '.mo';

			if ( is_file( $file ) ) {
				load_textdomain( 'backupease', $file );
			}
		}

		if ( is_textdomain_loaded( 'backupease' ) ) {
			return [
				'heading' => __( 'BackupEase restore point', 'backupease' ),
				/* translators: %s: date and name of the backup. */
				'intro'   => __( 'If recovery mode does not fix this, you can restore the site to the backup from %s.', 'backupease' ),
				/* translators: %s: how long the link works, for example "1 day". */
				'terms'   => __( 'The link works once and expires in %s. You will be asked for your WordPress password.', 'backupease' ),
			];
		}

		return [
			'heading' => 'BackupEase restore point',
			'intro'   => 'If recovery mode does not fix this, you can restore the site to the backup from %s.',
			'terms'   => 'The link works once and expires in %s. You will be asked for your WordPress password.',
		];
	}

	/**
	 * A backup's date the way the site shows dates.
	 *
	 * Plain DateTime rather than wp_date(), which needs the locale object that may not exist yet.
	 *
	 * @param string $date Date as stored: Y-m-d H:i:s in the site's time zone.
	 *
	 * @return string '' when it cannot be read.
	 */
	private static function format_date( string $date ): string {
		if ( '' === $date ) {
			return '';
		}

		$parsed = date_create( $date, wp_timezone() );

		if ( false === $parsed ) {
			return '';
		}

		$format = trim( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) );

		return $parsed->format( '' !== $format ? $format : 'Y-m-d H:i' );
	}
}
