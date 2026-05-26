<?php
/**
 * Provider Icons Registry
 *
 * Centralised store for all storage-provider icon markup.
 * Use the `backupease_provider_icons` filter to register icons
 * from add-ons (e.g. the Pro plugin).
 *
 * @package BackupEase
 */

namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Class Icons
 *
 * Returns sanitised <img> markup for each storage-provider icon.
 * Results are cached after the first call so the filter only fires once.
 *
 * Usage:
 *   // Get a single icon (returns '' when the key is not registered).
 *   Icons::get( 'google-drive' );
 *
 *   // Get the full array.
 *   Icons::get_icons();
 *
 * Pro-plugin example (add in the pro plugin's bootstrap):
 *   add_filter( 'backupease_provider_icons', function( array $icons ): array {
 *       $icons['dropbox'] = '<img src="' . esc_url( BACKUPEASE_PRO_PLUGIN_URL . 'assets/img/icon-dropbox.svg' ) . '" class="provider-icon dropbox" alt="" width="16" height="16" />';
 *       return $icons;
 *   } );
 */
class Icons {

	/**
	 * Cached icons array (populated on first access).
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $icons = null;

	/**
	 * Build and return the full icons array.
	 *
	 * The array is keyed by provider slug (e.g. 'google-drive') and each value
	 * is the complete, already-escaped <img> HTML string ready for output.
	 *
	 * Filtered via `backupease_provider_icons` so that add-ons can append
	 * their own provider icons without modifying core plugin files.
	 *
	 * @return array<string, string>
	 */
	public static function get_icons(): array {
		if ( null !== self::$icons ) {
			return self::$icons;
		}

		$icons = [
			'local'        => '<img src="' . esc_url( BACKUPEASE_PLUGIN_URL . 'assets/img/icon-local-server.svg' ) . '" class="provider-icon local" alt="" width="16" height="16" />',
			'google-drive' => '<img src="' . esc_url( BACKUPEASE_PLUGIN_URL . 'assets/img/icon-google-drive.svg' ) . '" class="provider-icon google-drive" alt="" width="16" height="16" />',
		];

		/**
		 * Filter the provider icons array.
		 *
		 * Add-ons (e.g. BackupEase Pro) can hook here to register icons for
		 * additional storage destinations they introduce.
		 *
		 * @param array<string, string> $icons Associative array of provider slug => escaped <img> HTML.
		 */
		self::$icons = apply_filters( 'backupease_provider_icons', $icons );

		return self::$icons;
	}

	/**
	 * Return the icon HTML for a single provider key.
	 *
	 * @param string $key Provider slug (e.g. 'google-drive').
	 *
	 * @return string Escaped <img> HTML, or an empty string if the key is not registered.
	 */
	public static function get( string $key ): string {
		$icons = self::get_icons();

		return isset( $icons[ $key ] ) ? $icons[ $key ] : '';
	}
}
