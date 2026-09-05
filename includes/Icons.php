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
	 * Read an SVG file and inline it with provider icon styling.
	 *
	 * Strips existing width/height/class attributes from the root <svg> element
	 * and injects:
	 * - class="provider-icon provider-icon--{slug}"
	 * - aria-hidden="true" focusable="false" role="img"
	 *
	 * The result is filtered through {@see wp_kses()} with {@see self::get_allowed_svg_tags()},
	 * so the returned markup is safe to print directly and matches what get_icons()
	 * documents its values to be.
	 *
	 * @param string $file_path Absolute path to the SVG file.
	 * @param string $slug      Provider slug for the icon class.
	 *
	 * @return string Inlined SVG markup, or empty string if file not found/unreadable.
	 */
	public static function get_svg( string $file_path, string $slug ): string {
		if ( ! file_exists( $file_path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content = file_get_contents( $file_path );
		if ( false === $content ) {
			return '';
		}

		$class = 'provider-icon provider-icon--' . sanitize_html_class( $slug );

		// Rewrite the opening <svg> tag: strip width/height/class, inject ours.
		$svg = preg_replace_callback(
			'/<svg\b([^>]*)>/i',
			static function ( array $m ) use ( $class ): string {
				$attrs = preg_replace( '/\s+(?:width|height|class)="[^"]*"/', '', $m[1] );
				return '<svg' . $attrs
					. ' aria-hidden="true" focusable="false" role="img"'
					. ' class="' . esc_attr( $class ) . '">';
			},
			$content,
			1
		);

		if ( null === $svg ) {
			return '';
		}

		return wp_kses( $svg, self::get_allowed_svg_tags() );
	}

	/**
	 * Build and return the full icons array.
	 *
	 * The array is keyed by provider slug (e.g. 'google-drive') and each value
	 * is the complete, already-escaped <svg> HTML string ready for output.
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

		// The five Pro provider icons are bundled here as well as in Pro, because
		// the Storage tab renders a locked card for each of them when Pro is
		// inactive. Pro re-registers the same slugs from its own copies, so an
		// active Pro install is unchanged.
		$icons = [
			'local'        => self::get_svg( BACKUPEASE_DIR . 'assets/img/icon-local-server.svg', 'local' ),
			'google-drive' => self::get_svg( BACKUPEASE_DIR . 'assets/img/icon-google-drive.svg', 'google-drive' ),
			'googledrive'  => self::get_svg( BACKUPEASE_DIR . 'assets/img/icon-google-drive.svg', 'google-drive' ),
			'ftp'          => self::get_svg( BACKUPEASE_DIR . 'assets/img/icon-ftp.svg', 'ftp' ),
			'sftp'         => self::get_svg( BACKUPEASE_DIR . 'assets/img/icon-sftp.svg', 'sftp' ),
			'onedrive'     => self::get_svg( BACKUPEASE_DIR . 'assets/img/icon-microsoft-onedrive.svg', 'onedrive' ),
			'dropbox'      => self::get_svg( BACKUPEASE_DIR . 'assets/img/icon-dropbox.svg', 'dropbox' ),
			's3compatible' => self::get_svg( BACKUPEASE_DIR . 'assets/img/icon-s3.svg', 's3compatible' ),
		];

		/**
		 * Filter the provider icons array.
		 *
		 * Add-ons (e.g. BackupEase Pro) can hook here to register icons for
		 * additional storage destinations they introduce.
		 *
		 * @param array<string, string> $icons Associative array of provider slug => escaped <svg> HTML.
		 */
		self::$icons = apply_filters( 'backupease_provider_icons', $icons );

		return self::$icons;
	}

	/**
	 * Return the icon HTML for a single provider key.
	 *
	 * @param string $key Provider slug (e.g. 'google-drive').
	 *
	 * @return string Escaped <svg> HTML, or an empty string if the key is not registered.
	 */
	public static function get( string $key ): string {
		$icons = self::get_icons();

		return isset( $icons[ $key ] ) ? $icons[ $key ] : '';
	}

	/**
	 * Allowed tag/attribute map for inline SVG output via {@see wp_kses()}.
	 *
	 * Covers every element and attribute used by the bundled provider SVGs
	 * (Icons class) and the UI icon library (UiIcons class) so that templates
	 * can safely escape icon markup before printing.
	 *
	 * Usage:
	 *     echo wp_kses( \BackupEase\Icons::get( 'google-drive' ), \BackupEase\Icons::get_allowed_svg_tags() );
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function get_allowed_svg_tags(): array {
		$shared_attrs = [
			'class'             => true,
			'id'                => true,
			'fill'              => true,
			'fill-opacity'      => true,
			'fill-rule'         => true,
			'stroke'            => true,
			'stroke-width'      => true,
			'stroke-linecap'    => true,
			'stroke-linejoin'   => true,
			'stroke-miterlimit' => true,
			'stroke-dasharray'  => true,
			'opacity'           => true,
			'transform'         => true,
			'clip-path'         => true,
			'aria-hidden'       => true,
			'aria-label'        => true,
			'role'              => true,
			'focusable'         => true,
		];

		return [
			'svg'      => array_merge(
				$shared_attrs,
				[
					'xmlns'               => true,
					'xmlns:xlink'         => true,
					'viewbox'             => true,
					'width'               => true,
					'height'              => true,
					'preserveaspectratio' => true,
					'version'             => true,
				]
			),
			'g'        => $shared_attrs,
			'defs'     => [
				'id' => true,
			],
			'title'    => [
				'id' => true,
			],
			'desc'     => [
				'id' => true,
			],
			'path'     => array_merge(
				$shared_attrs,
				[
					'd' => true,
				]
			),
			'rect'     => array_merge(
				$shared_attrs,
				[
					'x'      => true,
					'y'      => true,
					'width'  => true,
					'height' => true,
					'rx'     => true,
					'ry'     => true,
				]
			),
			'circle'   => array_merge(
				$shared_attrs,
				[
					'cx' => true,
					'cy' => true,
					'r'  => true,
				]
			),
			'ellipse'  => array_merge(
				$shared_attrs,
				[
					'cx' => true,
					'cy' => true,
					'rx' => true,
					'ry' => true,
				]
			),
			'line'     => array_merge(
				$shared_attrs,
				[
					'x1' => true,
					'y1' => true,
					'x2' => true,
					'y2' => true,
				]
			),
			'polyline' => array_merge(
				$shared_attrs,
				[
					'points' => true,
				]
			),
			'polygon'  => array_merge(
				$shared_attrs,
				[
					'points' => true,
				]
			),
			'use'      => array_merge(
				$shared_attrs,
				[
					'href'       => true,
					'xlink:href' => true,
					'x'          => true,
					'y'          => true,
					'width'      => true,
					'height'     => true,
				]
			),
			'clippath' => [
				'id' => true,
			],
			'lineargradient' => [
				'id'            => true,
				'x1'            => true,
				'y1'            => true,
				'x2'            => true,
				'y2'            => true,
				'gradientunits' => true,
			],
			'radialgradient' => [
				'id'            => true,
				'cx'            => true,
				'cy'            => true,
				'r'             => true,
				'fx'            => true,
				'fy'            => true,
				'gradientunits' => true,
			],
			'stop'     => [
				'offset'       => true,
				'stop-color'   => true,
				'stop-opacity' => true,
			],
		];
	}
}
