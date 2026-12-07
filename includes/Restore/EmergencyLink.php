<?php
namespace BackupEase\Restore;

use BackupEase\Logger;
use BackupEase\Paths;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * EmergencyLink Class
 *
 * Makes the link to the emergency restore page, from Settings or from WP-CLI.
 *
 * The link opens a sign in, not the page itself: the person still signs in as an
 * administrator once they get there. It works once, for one day, and making a new
 * one replaces it.
 */
final class EmergencyLink {

	/**
	 * The emergency page, relative to the plugin folder.
	 */
	public const SCRIPT = 'emergency/backupease-restore.php';

	/**
	 * What the page prints so the check below knows it answered, not something else.
	 */
	private const MARKER = '<meta name="backupease-emergency" content="1"';

	/**
	 * Make a new link, replacing any there was.
	 *
	 * @param int $backup_id Backup to preselect on the page, or 0 for the newest.
	 *
	 * @return array|WP_Error url, expires (timestamp) and problem ('' when the page answered).
	 */
	public static function create( int $backup_id = 0 ) {
		if ( is_multisite() ) {
			return new WP_Error( 'multisite', __( 'The emergency restore page does not support multisite networks yet.', 'backupease' ) );
		}

		$staging = Paths::get_staging_dir();

		if ( ! is_dir( $staging ) && ! wp_mkdir_p( $staging ) ) {
			return new WP_Error( 'no_staging', __( 'The BackupEase working folder could not be created. Please check folder permissions.', 'backupease' ) );
		}

		RestorePointIndex::refresh();

		$token = ( new EmergencyAccess( $staging ) )->create( $backup_id );

		if ( null === $token ) {
			return new WP_Error( 'not_written', __( 'The emergency link could not be saved. Please check folder permissions.', 'backupease' ) );
		}

		$url     = self::build_url( $token );
		$problem = self::check( $url );

		Logger::info( sprintf( 'Emergency restore link made by user #%d. It works once and expires in 24 hours.', get_current_user_id() ) );

		if ( '' !== $problem ) {
			Logger::warning( 'Emergency restore link check: ' . $problem );
		}

		return [
			'url'     => $url,
			'expires' => time() + EmergencyAccess::LINK_LIFETIME,
			'problem' => $problem,
		];
	}

	/**
	 * The address that opens the emergency page with a token.
	 *
	 * @param string $token Token from EmergencyAccess::create().
	 *
	 * @return string
	 */
	public static function build_url( string $token ): string {
		$scheme = is_ssl() ? 'https' : wp_parse_url( (string) get_option( 'siteurl' ), PHP_URL_SCHEME );

		return set_url_scheme( BACKUPEASE_PLUGIN_URL . self::SCRIPT, $scheme ) . '?token=' . $token;
	}

	/**
	 * Close any link and any session on the emergency page.
	 *
	 * @return void
	 */
	public static function close(): void {
		$staging = Paths::get_staging_dir();

		if ( is_dir( $staging ) ) {
			( new EmergencyAccess( $staging ) )->delete();
		}
	}

	/**
	 * Open the link from the server to see that the page answers.
	 *
	 * Opening it changes nothing: the link is only spent by signing in.
	 *
	 * @param string $url Link.
	 *
	 * @return string '' when the page answered, otherwise what went wrong.
	 */
	private static function check( string $url ): string {
		$response = wp_remote_get(
			$url,
			[
				'timeout'     => 15,
				'redirection' => 0,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPressVIPMinimum.Performance.RemoteRequestTimeout -- WordPress core filter, consumed here (matches spawn_cron()); request to this same site, see above.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return __( 'The link was made, but this server could not open it to check it. It may still work from your browser.', 'backupease' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code && false !== strpos( wp_remote_retrieve_body( $response ), self::MARKER ) ) {
			return '';
		}

		if ( in_array( $code, [ 401, 403 ], true ) ) {
			return __( 'The link was made, but the server blocks it. A security plugin or a server rule may be stopping direct access to plugin files. Allow access to backupease/emergency/backupease-restore.php, then make a new link.', 'backupease' );
		}

		return __( 'The link was made, but the page did not answer as expected when checked from this server. Try opening it in your browser to confirm it works.', 'backupease' );
	}
}
