<?php
namespace BackupEase\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * PasswordCheck Class
 *
 * Checks a password against a WordPress password hash, without WordPress.
 *
 * The emergency restore page signs people in when WordPress cannot load, so it
 * cannot call wp_check_password(). This follows it shape for shape, for the four
 * kinds of hash a users table can hold:
 *
 * - $wp$2y$...: WordPress 6.8 and later, bcrypt over a sha384 HMAC of the password.
 * - $P$...: phpass, every WordPress before 6.8.
 * - 32 characters or fewer: plain md5, from very old installs and some imports.
 * - Anything else: password_verify(), for plain bcrypt or argon2 hashes that
 *   plugins replacing the hasher leave behind.
 *
 * The phpass check is a private copy rather than core's class-phpass.php, because
 * core's files may be the very thing that is broken.
 */
final class PasswordCheck {

	/**
	 * Characters phpass encodes with.
	 */
	private const ITOA64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

	/**
	 * A bcrypt hash of nothing anyone types, checked when there is no user, so a
	 * wrong name takes as long to refuse as a wrong password.
	 */
	private const DUMMY_HASH = '$2y$10$IhVRXX8zWCrwbDwjcMfRwOjPYkYNwDo/.0WP7L0xRVpIJcrKF38DK';

	/**
	 * Whether a password matches a stored WordPress hash.
	 *
	 * @param string $password Password as typed.
	 * @param string $hash     Hash from the users table.
	 *
	 * @return bool
	 */
	public static function matches( string $password, string $hash ): bool {
		if ( '' === $hash ) {
			return false;
		}

		if ( strlen( $hash ) <= 32 ) {
			return hash_equals( $hash, md5( $password ) );
		}

		if ( strlen( $password ) > 4096 ) {
			return false;
		}

		if ( 0 === strpos( $hash, '$wp' ) ) {
			$prehashed = base64_encode( hash_hmac( 'sha384', $password, 'wp-sha384', true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Same encoding wp_check_password() uses.

			return password_verify( $prehashed, substr( $hash, 3 ) );
		}

		if ( 0 === strpos( $hash, '$P$' ) || 0 === strpos( $hash, '$H$' ) ) {
			$computed = self::phpass( $password, $hash );

			return '' !== $computed && hash_equals( $hash, $computed );
		}

		return password_verify( $password, $hash );
	}

	/**
	 * Whether a typed password matches a stored hash the way wp-login.php would accept it.
	 *
	 * wp_authenticate() trims the password, and the profile and reset screens store the
	 * slashed text (a quote becomes \'), so the slashed form is tried first, then the raw
	 * form that WP-CLI or code writes.
	 *
	 * @param string $password Password as typed.
	 * @param string $hash     Hash from the users table.
	 *
	 * @return bool
	 */
	public static function matches_wordpress( string $password, string $hash ): bool {
		$trimmed = trim( $password );

		if ( '' === $trimmed ) {
			return false;
		}

		$slashed = addslashes( $trimmed );

		if ( $slashed !== $trimmed && self::matches( $slashed, $hash ) ) {
			return true;
		}

		return self::matches( $trimmed, $hash );
	}

	/**
	 * Spend the time a real check would, for a user that does not exist.
	 *
	 * @param string $password Password as typed.
	 *
	 * @return void
	 */
	public static function waste_time( string $password ): void {
		password_verify( $password, self::DUMMY_HASH );
	}

	/**
	 * The phpass portable hash of a password, with the salt and cost of a stored hash.
	 *
	 * @param string $password Password.
	 * @param string $setting  Stored hash, which carries the salt and cost.
	 *
	 * @return string The hash, or '' when the stored hash is not a portable one.
	 */
	private static function phpass( string $password, string $setting ): string {
		if ( strlen( $setting ) < 12 ) {
			return '';
		}

		$count_log2 = strpos( self::ITOA64, $setting[3] );

		if ( false === $count_log2 || $count_log2 < 7 || $count_log2 > 30 ) {
			return '';
		}

		$count = 1 << $count_log2;
		$salt  = substr( $setting, 4, 8 );

		$hash = md5( $salt . $password, true );

		do {
			$hash = md5( $hash . $password, true );
		} while ( --$count );

		return substr( $setting, 0, 12 ) . self::encode64( $hash, 16 );
	}

	/**
	 * Encodes bytes with the base64 variant phpass uses.
	 *
	 * @param string $input Raw bytes.
	 * @param int    $count Number of bytes to encode.
	 *
	 * @return string
	 */
	private static function encode64( string $input, int $count ): string {
		$output = '';
		$i      = 0;

		do {
			$value   = ord( $input[ $i++ ] );
			$output .= self::ITOA64[ $value & 0x3f ];

			if ( $i < $count ) {
				$value |= ord( $input[ $i ] ) << 8;
			}

			$output .= self::ITOA64[ ( $value >> 6 ) & 0x3f ];

			if ( $i++ >= $count ) {
				break;
			}

			if ( $i < $count ) {
				$value |= ord( $input[ $i ] ) << 16;
			}

			$output .= self::ITOA64[ ( $value >> 12 ) & 0x3f ];

			if ( $i++ >= $count ) {
				break;
			}

			$output .= self::ITOA64[ ( $value >> 18 ) & 0x3f ];
		} while ( $i < $count );

		return $output;
	}
}
