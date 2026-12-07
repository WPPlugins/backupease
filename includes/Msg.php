<?php
/**
 * Status text that is translated again for whoever is reading it.
 *
 * A backup is written by whichever process happens to be running it. A WP-CLI child, a
 * loopback request and WP-Cron have no logged-in user, so they translate into the site
 * language; a request from the dashboard translates into the language of the admin who
 * clicked. The words are then stored and shown unchanged, so a Hebrew site with an
 * English-speaking admin gets a progress log that is half one language and half the other.
 *
 * Msg::t() keeps the stored text exactly as it always was, in the site language, so every
 * reader that never learned about this (the log file, emails, WP-CLI, older add-ons) behaves
 * as before. Next to it, whatever stores the text also stores a recipe: the original English
 * string, its text domain and the values that went into it. The read then builds the same
 * sentence again in the language of the request that is asking.
 *
 * The recipe is only trusted while the text it was made for is still the stored text. A write
 * that changes the words without going through Msg::t() therefore falls back to what it wrote.
 *
 * The emergency restore page loads this class without WordPress. There is nobody to translate
 * for, so Msg::t() hands back the text its closure produced and records nothing.
 *
 * @package BackupEase
 */

namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Builds status text that can be re-translated when it is read.
 */
final class Msg {

	/**
	 * Fields of a stored state or transient that carry a message. The recipe for each one sits
	 * beside it under the same name with "_msg" added.
	 *
	 * @var string[]
	 */
	public const FIELDS = [ 'phase', 'error', 'message', 'undo_error' ];

	/**
	 * Text domains a recipe may name. Anything else in a stored recipe is ignored.
	 *
	 * @var string[]
	 */
	private const DOMAINS = [ 'backupease', 'backupease-pro' ];

	/**
	 * How many recent messages are remembered between building one and storing it.
	 *
	 * @var int
	 */
	private const REMEMBER = 256;

	/**
	 * A value longer than this is not worth storing twice, so its message stays plain text.
	 *
	 * @var int
	 */
	private const MAX_VALUE_LENGTH = 1000;

	/**
	 * How deep a message made of messages is followed when it is read back.
	 *
	 * @var int
	 */
	private const MAX_DEPTH = 4;

	/**
	 * Recipes of the messages built in this request, keyed by the exact text they produced.
	 *
	 * @var array<string,array|false> False marks a text two different messages produced.
	 */
	private static $recent = [];

	/**
	 * Translates a message into the language of this request and remembers how it was made.
	 *
	 * The closure holds one ordinary translation call, so WordPress extracts the string and
	 * its translator comment the way it always did:
	 *
	 *     Msg::t( static fn() => __( 'Uploading to %s...', 'backupease' ), $label );
	 *
	 * The result is plain text, the same sentence `sprintf( __( ... ), $label )` gives. Values
	 * are inserted exactly as sprintf() would; wrap a byte count in Msg::bytes() so it can be
	 * written out again in the reader's language.
	 *
	 * @param callable $translate Closure that makes one translation call and returns its result.
	 * @param mixed    ...$args   Values for the placeholders in the string.
	 *
	 * @return string The message in the language of this request.
	 */
	public static function t( callable $translate, ...$args ): string {
		if ( ! function_exists( 'add_filter' ) ) {
			$format = (string) $translate();

			return self::format( $format, self::values( $args ), $format );
		}

		$calls = [];

		$on_text = static function ( $translation, $text, $domain ) use ( &$calls ) {
			$calls[] = [
				'id' => $text,
				'd'  => $domain,
			];

			return $translation;
		};

		add_filter( 'gettext', $on_text, PHP_INT_MAX, 3 );

		try {
			$format = (string) $translate();
		} finally {
			remove_filter( 'gettext', $on_text, PHP_INT_MAX );
		}

		$text = self::format( $format, self::values( $args ), $format );

		if ( 1 === count( $calls ) && self::fits( $args ) ) {
			self::remember(
				$text,
				$calls[0] + [
					'a' => self::recipe_args( $args ),
					'r' => $text,
				]
			);
		}

		return $text;
	}

	/**
	 * Marks a byte count so the reader sees it in the units of their own language.
	 *
	 * @param int $bytes    Size in bytes.
	 * @param int $decimals Digits after the point, as size_format() takes them.
	 *
	 * @return array Marker understood by Msg::t().
	 */
	public static function bytes( int $bytes, int $decimals = 2 ): array {
		if ( 2 === $decimals ) {
			return [ 'b' => $bytes ];
		}

		return [
			'b' => $bytes,
			'p' => max( 0, $decimals ),
		];
	}

	/**
	 * Joins messages into one text that is still translated for the reader.
	 *
	 * implode() would leave the joined text with no recipe, so a run that was blocked for two
	 * reasons would be stored in whichever language wrote it. The result is the same text
	 * implode() gives, and each part keeps its own recipe.
	 *
	 * @param array  $messages Messages built by Msg::t(), or plain text.
	 * @param string $glue     Text put between them.
	 *
	 * @return string The messages in the language of this request.
	 */
	public static function join( array $messages, string $glue = ' ' ): string {
		$parts = [];

		foreach ( $messages as $message ) {
			$parts[] = (string) self::plain( $message );
		}

		$text = implode( $glue, $parts );

		if ( count( $parts ) < 2 || ! function_exists( 'add_filter' ) || ! self::fits( $parts ) ) {
			return $text;
		}

		self::remember(
			$text,
			[
				'id' => implode( str_replace( '%', '%%', $glue ), array_fill( 0, count( $parts ), '%s' ) ),
				'd'  => 'backupease',
				'a'  => self::recipe_args( $parts ),
				'r'  => $text,
			]
		);

		return $text;
	}

	/**
	 * The recipe of a message built in this request, for something that stores one string.
	 *
	 * @param string $text A message returned by Msg::t().
	 *
	 * @return array|null The recipe, or null when the text was not built by Msg::t().
	 */
	public static function recipe_for( string $text ): ?array {
		return self::lookup( $text );
	}

	/**
	 * Gives a stored string back in the language of this request.
	 *
	 * @param string $text   The text as it was stored.
	 * @param mixed  $recipe What recipe_for() returned when it was stored.
	 *
	 * @return string The message for this reader, or $text when the recipe no longer fits it.
	 */
	public static function render_stored( string $text, $recipe ): string {
		if ( is_array( $recipe ) && isset( $recipe['r'] ) && $recipe['r'] === $text ) {
			return self::render( $recipe, 0 );
		}

		return $text;
	}

	/**
	 * Makes a message read back from storage count as built in this request.
	 *
	 * A text taken from a stored state has no recipe in this request, so a new message that
	 * quotes it would store it as plain words. Adopting it first lets the new message keep
	 * the stored one as a part that is still translated for the reader.
	 *
	 * @param string $text   The text as it was stored.
	 * @param mixed  $recipe What was stored beside it.
	 *
	 * @return string The same text, so the call can sit inside the message that quotes it.
	 */
	public static function adopt( string $text, $recipe ): string {
		if ( ! is_array( $recipe ) || ! isset( $recipe['id'], $recipe['d'], $recipe['r'] ) ) {
			return $text;
		}

		if ( ! is_string( $recipe['id'] ) || ! in_array( $recipe['d'], self::DOMAINS, true ) || $recipe['r'] !== $text ) {
			return $text;
		}

		self::remember( $text, $recipe );

		return $text;
	}

	/**
	 * Stores a recipe beside every message field that has one.
	 *
	 * A recipe is kept when it still matches the text next to it, which is the normal case of
	 * a worker reading the state, changing something else and writing it back. A text copied
	 * from one field into another brings its recipe along.
	 *
	 * @param array    $data   State or transient about to be written.
	 * @param string[] $fields Message fields to look at.
	 *
	 * @return array The data with its recipes brought up to date.
	 */
	public static function attach( array $data, array $fields = self::FIELDS ): array {
		$known = [];

		foreach ( $fields as $field ) {
			$kept = $data[ $field . '_msg' ] ?? null;

			if ( is_array( $kept ) && isset( $kept['r'] ) && is_string( $kept['r'] ) ) {
				$known[ $kept['r'] ] = $kept;
			}
		}

		foreach ( $fields as $field ) {
			$text = $data[ $field ] ?? null;

			if ( ! is_string( $text ) || '' === $text ) {
				unset( $data[ $field . '_msg' ] );
				continue;
			}

			$recipe = self::lookup( $text ) ?? $known[ $text ] ?? null;

			if ( null === $recipe ) {
				unset( $data[ $field . '_msg' ] );
			} else {
				$data[ $field . '_msg' ] = $recipe;
			}
		}

		return $data;
	}

	/**
	 * Rewrites every message field that has a valid recipe in the language of this request.
	 *
	 * The recipe fields are removed from what comes back. Nothing outside this class needs
	 * them, and a caller that writes the result back must not store a recipe for text that
	 * is no longer in the language it was made in.
	 *
	 * @param array    $data   State or transient read from storage.
	 * @param string[] $fields Message fields to look at.
	 *
	 * @return array The data with its messages in the reader's language.
	 */
	public static function localize( array $data, array $fields = self::FIELDS ): array {
		foreach ( $fields as $field ) {
			$key = $field . '_msg';

			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}

			$recipe = $data[ $key ];

			unset( $data[ $key ] );

			if ( isset( $data[ $field ] ) && is_string( $data[ $field ] ) ) {
				$data[ $field ] = self::render_stored( $data[ $field ], $recipe );
			}
		}

		return $data;
	}

	/**
	 * Builds a recipe's sentence again in the language of this request.
	 *
	 * @param array $recipe Recipe made by Msg::t().
	 * @param int   $depth  How many messages inside messages have been followed so far.
	 *
	 * @return string The message, or the text it was made with when the recipe cannot be used.
	 */
	private static function render( array $recipe, int $depth ): string {
		$original = '';
		$id       = $recipe['id'] ?? null;
		$domain   = $recipe['d'] ?? null;

		if ( isset( $recipe['r'] ) && is_string( $recipe['r'] ) ) {
			$original = $recipe['r'];
		}

		if ( $depth > self::MAX_DEPTH || ! is_string( $id ) || ! in_array( $domain, self::DOMAINS, true ) || ! function_exists( 'translate' ) ) {
			return $original;
		}

		$values = [];

		foreach ( (array) ( $recipe['a'] ?? [] ) as $arg ) {
			if ( is_array( $arg ) && isset( $arg['b'] ) ) {
				$values[] = self::size( (int) $arg['b'], (int) ( $arg['p'] ?? 2 ) );
			} elseif ( is_array( $arg ) ) {
				$values[] = self::render( $arg, $depth + 1 );
			} else {
				$values[] = self::plain( $arg );
			}
		}

		// phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- Looks up a string by the text and domain stored with the message.
		$format = translate( $id, $domain );

		return self::format( $format, $values, $original );
	}

	/**
	 * Inserts values into a format string without ever failing the request.
	 *
	 * A translation with more placeholders than there are values would throw on PHP 8 and
	 * warn on PHP 7.4. Either way the answer is the fallback, not an error.
	 *
	 * @param string $format   Format string.
	 * @param array  $values   Values for its placeholders.
	 * @param string $fallback Text to return when the format cannot be filled.
	 *
	 * @return string
	 */
	private static function format( string $format, array $values, string $fallback ): string {
		if ( [] === $values ) {
			return $format;
		}

		if ( self::placeholders( $format ) > count( $values ) ) {
			return $fallback;
		}

		try {
			$text = vsprintf( $format, $values );
		} catch ( \Throwable $e ) {
			return $fallback;
		}

		if ( false === $text ) {
			return $fallback;
		}

		return $text;
	}

	/**
	 * How many values a format string asks for.
	 *
	 * @param string $format Format string.
	 *
	 * @return int
	 */
	private static function placeholders( string $format ): int {
		$needed = 0;
		$next   = 0;

		if ( preg_match_all( '/%(?:(\d+)\$)?[-+ 0]*(?:\'.)?\d*(?:\.\d+)?([a-zA-Z%])/', $format, $found, PREG_SET_ORDER ) ) {
			foreach ( $found as $spec ) {
				if ( '%' === $spec[2] ) {
					continue;
				}

				if ( '' === $spec[1] ) {
					$needed = max( $needed, ++$next );
				} else {
					$needed = max( $needed, (int) $spec[1] );
				}
			}
		}

		return $needed;
	}

	/**
	 * Values for the placeholders, as sprintf() would receive them in this request.
	 *
	 * @param array $args Values given to Msg::t().
	 *
	 * @return array
	 */
	private static function values( array $args ): array {
		$values = [];

		foreach ( $args as $arg ) {
			if ( is_array( $arg ) && isset( $arg['b'] ) ) {
				$values[] = self::size( (int) $arg['b'], (int) ( $arg['p'] ?? 2 ) );
			} else {
				$values[] = self::plain( $arg );
			}
		}

		return $values;
	}

	/**
	 * A byte count written out the way WordPress writes it, in the locale of this request.
	 *
	 * @param int $bytes    Size in bytes.
	 * @param int $decimals Digits after the point.
	 *
	 * @return string
	 */
	private static function size( int $bytes, int $decimals ): string {
		if ( function_exists( 'size_format' ) ) {
			return (string) size_format( $bytes, $decimals );
		}

		$units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		$power = 0;

		if ( $bytes > 0 ) {
			$power = min( count( $units ) - 1, (int) floor( log( $bytes, 1024 ) ) );
		}

		return round( $bytes / ( 1024 ** $power ), $decimals ) . ' ' . $units[ $power ];
	}

	/**
	 * A value in a form sprintf() and JSON both accept.
	 *
	 * @param mixed $value Value given to Msg::t().
	 *
	 * @return mixed
	 */
	private static function plain( $value ) {
		if ( null === $value || is_scalar( $value ) ) {
			return $value;
		}

		if ( is_object( $value ) && method_exists( $value, '__toString' ) ) {
			return (string) $value;
		}

		return '';
	}

	/**
	 * Whether every value is small enough to be stored a second time.
	 *
	 * @param array $args Values given to Msg::t().
	 *
	 * @return bool
	 */
	private static function fits( array $args ): bool {
		foreach ( $args as $arg ) {
			$arg = self::plain( $arg );

			if ( is_string( $arg ) && strlen( $arg ) > self::MAX_VALUE_LENGTH && null === self::lookup( $arg ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Values as they are stored in a recipe.
	 *
	 * A value that is itself a message built by Msg::t() is stored as that message's recipe,
	 * so a failure that wraps another failure is translated all the way down.
	 *
	 * @param array $args Values given to Msg::t().
	 *
	 * @return array
	 */
	private static function recipe_args( array $args ): array {
		$stored = [];

		foreach ( $args as $arg ) {
			if ( is_array( $arg ) && isset( $arg['b'] ) ) {
				$marker = [ 'b' => (int) $arg['b'] ];

				if ( isset( $arg['p'] ) ) {
					$marker['p'] = (int) $arg['p'];
				}

				$stored[] = $marker;
				continue;
			}

			$arg    = self::plain( $arg );
			$nested = null;

			if ( is_string( $arg ) ) {
				$nested = self::lookup( $arg );
			}

			if ( null === $nested ) {
				$stored[] = $arg;
			} else {
				$stored[] = $nested;
			}
		}

		return $stored;
	}

	/**
	 * Remembers a recipe under the text it produced, dropping the oldest when full.
	 *
	 * @param string $text   The finished message.
	 * @param array  $recipe How it was made.
	 *
	 * @return void
	 */
	private static function remember( string $text, array $recipe ): void {
		$earlier = self::$recent[ $text ] ?? null;

		unset( self::$recent[ $text ] );

		if ( false === $earlier || ( is_array( $earlier ) && $earlier['id'] !== $recipe['id'] ) ) {
			self::$recent[ $text ] = false;
		} else {
			self::$recent[ $text ] = $recipe;
		}

		if ( count( self::$recent ) > self::REMEMBER ) {
			unset( self::$recent[ array_key_first( self::$recent ) ] );
		}
	}

	/**
	 * The recipe remembered for a text, if there is exactly one.
	 *
	 * @param string $text A finished message.
	 *
	 * @return array|null The recipe, or null when none is remembered or the text is ambiguous.
	 */
	private static function lookup( string $text ): ?array {
		$recipe = self::$recent[ $text ] ?? null;

		if ( is_array( $recipe ) ) {
			return $recipe;
		}

		return null;
	}
}
