<?php
/**
 * UI Icon Library
 *
 * Inline stroke-only SVG icons used across the BackupEase admin UI.
 * Replaces Dashicons for the redesigned dark theme so icon color
 * inherits from `currentColor` and matches the surrounding text.
 *
 * Usage in templates:
 *     <?php echo \BackupEase\UiIcons::get( 'dashboard' ); ?>
 *     <?php \BackupEase\UiIcons::render( 'cloud' ); ?>
 *
 * Each method returns a complete <svg> string with a fixed stroke style
 * (width 1.8, round caps + joins) and `viewBox="0 0 24 24"`. Output is
 * already safe to print - no untrusted data is interpolated.
 *
 * To add a new icon, add an entry to the {@see self::map()} array.
 *
 * @package BackupEase
 */

namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Class UiIcons
 *
 * Centralised registry of inline SVG icon paths.
 */
class UiIcons {
	
	/**
	 * Icons that point in the reading direction and are mirrored on RTL screens.
	 *
	 * @var string[]
	 */
	private const FLIP_IN_RTL = [ 'play' ];

	/**
	 * Cached map of icon name => inner SVG path/shape markup.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $cache = null;
	
	/**
	 * Return the icon name => inner-SVG markup map.
	 *
	 * Inner markup only - the wrapping <svg> is added in {@see self::get()}
	 * so every icon shares the same stroke style and viewBox.
	 *
	 * @return array<string, string>
	 */
	private static function map(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		
		self::$cache = [
			'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
			'backup'    => '<path d="M21 12a9 9 0 1 1-3.5-7.1"/><polyline points="21 4 21 10 15 10"/>',
			'schedule'  => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/>',
			'log'       => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><polyline points="14 3 14 8 19 8"/><line x1="9" y1="13" x2="15" y2="13"/><line x1="9" y1="17" x2="13" y2="17"/>',
			'settings'  => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.9 2.9l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.9-2.9l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1A1.7 1.7 0 0 0 4.6 9a1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.9-2.9l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.9 2.9l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
			'migration' => '<path d="M12 2v20"/><path d="m15 19-3 3-3-3"/><path d="m19 9 3 3-3 3"/><path d="M2 12h20"/><path d="m5 9-3 3 3 3"/><path d="m9 5 3-3 3 3"/>',
			'license'   => '<path d="m15.5 7.5 2.3 2.3a1 1 0 0 0 1.4 0l2.1-2.1a1 1 0 0 0 0-1.4L19 4"/><path d="m21 2-9.6 9.6"/><circle cx="7.5" cy="15.5" r="5.5"/>',
			'star'      => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
			'restore'   => '<path d="M3 12a9 9 0 1 0 3.5-7.1"/><polyline points="3 4 3 10 9 10"/><polyline points="12 8 12 12 15 14"/>',

			'clock'     => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/>',
			'database'  => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v6c0 1.7 4 3 9 3s9-1.3 9-3V5"/><path d="M3 11v6c0 1.7 4 3 9 3s9-1.3 9-3v-6"/>',
			'files'     => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><polyline points="14 3 14 8 19 8"/>',
			'cloud'     => '<path d="M18 18a4 4 0 0 0 .9-7.9 6 6 0 0 0-11.8 1A5 5 0 0 0 7 21h11"/>',
			'server'    => '<rect x="3" y="3" width="18" height="7" rx="2"/><rect x="3" y="14" width="18" height="7" rx="2"/><line x1="7" y1="6.5" x2="7.01" y2="6.5"/><line x1="7" y1="17.5" x2="7.01" y2="17.5"/>',
			'archive'   => '<polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5" rx="1"/><line x1="10" y1="12" x2="14" y2="12"/>',
			'storage'   => '<path d="M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0z"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
			
			'refresh'   => '<polyline points="21 4 21 10 15 10"/><polyline points="3 20 3 14 9 14"/><path d="M3.5 9a9 9 0 0 1 14.9-3.4L21 8"/><path d="M20.5 15a9 9 0 0 1-14.9 3.4L3 16"/>',
			'copy'      => '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
			'trash'     => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/>',
			'download'  => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
			'upload'    => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
			'play'      => '<polygon points="6 4 20 12 6 20 6 4"/>',
			'stop'      => '<rect x="7" y="7" width="10" height="10" rx="1.5" fill="currentColor" stroke="none"/>',
			'plus'      => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
			'check'     => '<polyline points="5 12 10 17 19 7"/>',
			'unplug'    => '<path d="m19 5 3-3"/><path d="m2 22 3-3"/><path d="M6.3 20.3a2.4 2.4 0 0 0 3.4 0L12 18l-6-6-2.3 2.3a2.4 2.4 0 0 0 0 3.4Z"/><path d="M7.5 13.5 10 11"/><path d="M10.5 16.5 13 14"/><path d="m12 6 6 6 2.3-2.3a2.4 2.4 0 0 0 0-3.4l-2.6-2.6a2.4 2.4 0 0 0-3.4 0Z"/>',
			'x'         => '<line x1="6" y1="6" x2="18" y2="18"/><line x1="6" y1="18" x2="18" y2="6"/>',
			'chevron-l' => '<polyline points="15 6 9 12 15 18"/>',
			'chevron-r' => '<polyline points="9 6 15 12 9 18"/>',
			'chevron-d' => '<polyline points="6 9 12 15 18 9"/>',
			'edit'      => '<path d="M11 4H5a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h13a2 2 0 0 0 2-2v-6"/><path d="M18.5 2.5a2.1 2.1 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>',
			'search'    => '<circle cx="11" cy="11" r="7"/><line x1="20" y1="20" x2="16.65" y2="16.65"/>',
			'filter'    => '<polygon points="22 3 2 3 10 12.5 10 19 14 21 14 12.5 22 3"/>',
			'info'      => '<circle cx="12" cy="12" r="9"/><line x1="12" y1="11" x2="12" y2="17"/><line x1="12" y1="7" x2="12.01" y2="7"/>',
			'warning'   => '<path d="M10.3 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
			'error'     => '<circle cx="12" cy="12" r="9"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>',
			'success'   => '<circle cx="12" cy="12" r="9"/><polyline points="8 12 11 15 16 9"/>',
			'key'       => '<path d="m15.5 7.5 2.3 2.3a1 1 0 0 0 1.4 0l2.1-2.1a1 1 0 0 0 0-1.4L19 4"/><path d="m21 2-9.6 9.6"/><circle cx="7.5" cy="15.5" r="5.5"/>',
			'folder'    => '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
			'lock'      => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
			'help'      => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 4.4 1.6c-.7.6-1.4 1-1.4 2"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
			'shield'    => '<path d="M12 2 4 5v6c0 5 3.4 9.5 8 11 4.6-1.5 8-6 8-11V5z"/>',
			'wp-cli'    => '<polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/>',
		];
		
		return self::$cache;
	}
	
	/**
	 * Render the named icon's <svg> markup.
	 *
	 * Returns an empty string when the name is unknown so callers never
	 * print a stray opening tag. Output is safe to echo - the inner markup
	 * is a static literal and the optional class is escaped.
	 *
	 * @param string $name Icon name (see {@see self::map()} keys).
	 * @param string $class Optional CSS class added to the <svg>.
	 *
	 * @return string Complete <svg> HTML, or empty string when unknown.
	 */
	public static function get( string $name, string $class = '' ): string {
		$map = self::map();
		
		if ( ! isset( $map[ $name ] ) ) {
			return '';
		}
		
		if ( in_array( $name, self::FLIP_IN_RTL, true ) ) {
			$class = trim( $class . ' pwp-icon-flip-rtl' );
		}

		$class_attr = '' !== $class
			? ' class="' . esc_attr( $class ) . '"'
			: '';
		
		return sprintf(
			'<svg%s viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%s</svg>',
			$class_attr,
			$map[ $name ]
		);
	}
	
	/**
	 * Echo the named icon. Convenience wrapper around {@see self::get()}.
	 *
	 * @param string $name Icon name.
	 * @param string $class Optional CSS class.
	 *
	 * @return void
	 */
	public static function render( string $name, string $class = '' ): void {
		echo self::get( $name, $class ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static, pre-escaped SVG markup.
	}
	
	/**
	 * Return a list of all registered icon names.
	 *
	 * Useful for debugging or listing available icons in the documentation.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array_keys( self::map() );
	}
}