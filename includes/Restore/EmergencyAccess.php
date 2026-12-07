<?php
namespace BackupEase\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Shared with the emergency restore page, which runs when WordPress cannot load, so only plain PHP is available.

defined( 'ABSPATH' ) || exit;

/**
 * EmergencyAccess Class
 *
 * The one record that lets someone into the emergency restore page.
 *
 * WordPress writes it when a link is made, and the emergency page reads it on every
 * request, without WordPress. It holds hashes only: the link token and the session
 * id are both random 32 byte values handed to the person, and what is stored is
 * their sha256, so reading the file does not let anyone in.
 *
 * There is only ever one record. Making a new link replaces it, signing in spends
 * the link, and five wrong passwords through a link delete it.
 */
final class EmergencyAccess {

	/**
	 * File name of the record, inside the staging directory.
	 */
	public const FILE_NAME = 'emergency-access.php';

	/**
	 * File name of the lock every change to the record is made under.
	 */
	public const LOCK_NAME = 'emergency-access.lock';

	/**
	 * First line of the file. Everything after it is JSON.
	 */
	public const GUARD = "<?php exit; ?>\n";

	/**
	 * Seconds a link stays usable before it is used.
	 */
	public const LINK_LIFETIME = 86400;

	/**
	 * Wrong passwords allowed through one link before the link is deleted.
	 */
	public const MAX_ATTEMPTS = 5;

	/**
	 * Seconds a signed in session survives without a request.
	 */
	public const SESSION_IDLE = 1800;

	/**
	 * Seconds a signed in session lasts at most.
	 */
	public const SESSION_MAX = 14400;

	/**
	 * Name of the session cookie.
	 */
	public const COOKIE_NAME = 'backupease_emergency';

	/**
	 * Absolute path to the record.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Absolute path to the lock file.
	 *
	 * @var string
	 */
	private string $lock_file;

	/**
	 * Lock handle while the lock is held.
	 *
	 * @var resource|null
	 */
	private $lock = null;

	/**
	 * Constructor.
	 *
	 * @param string $staging_dir Absolute path to the staging directory.
	 */
	public function __construct( string $staging_dir ) {
		$staging_dir     = rtrim( str_replace( '\\', '/', $staging_dir ), '/' );
		$this->file      = $staging_dir . '/' . self::FILE_NAME;
		$this->lock_file = $staging_dir . '/' . self::LOCK_NAME;
	}

	/**
	 * Absolute path to the record.
	 *
	 * @return string
	 */
	public function get_path(): string {
		return $this->file;
	}

	/**
	 * Make a new link, replacing any record there was.
	 *
	 * @param int      $backup_id Backup the link was made for, or 0 for any.
	 * @param int|null $now       Current time, for tests.
	 * @param int|null $lifetime  Seconds the link stays usable, or null for LINK_LIFETIME. Never longer than that.
	 *
	 * @return string|null The token to put in the link, or null when the record could not be written.
	 */
	public function create( int $backup_id = 0, ?int $now = null, ?int $lifetime = null ): ?string {
		$now      = $now ?? time();
		$lifetime = null === $lifetime ? self::LINK_LIFETIME : max( 1, min( $lifetime, self::LINK_LIFETIME ) );
		$token    = self::random_token();

		$record = [
			'version'         => 1,
			'created'         => $now,
			'expires'         => $now + $lifetime,
			'backup_id'       => $backup_id,
			'token_hash'      => hash( 'sha256', $token ),
			'attempts'        => 0,
			'session_hash'    => '',
			'session_started' => 0,
			'session_seen'    => 0,
		];

		$this->lock();
		$written = $this->write( $record );
		$this->unlock();

		return $written ? $token : null;
	}

	/**
	 * The record, when there is a well formed one.
	 *
	 * @return array|null
	 */
	public function read(): ?array {
		clearstatcache( true, $this->file );

		if ( ! is_file( $this->file ) ) {
			return null;
		}

		$contents = file_get_contents( $this->file );

		if ( false === $contents || 0 !== strpos( $contents, self::GUARD ) ) {
			return null;
		}

		$record = json_decode( substr( $contents, strlen( self::GUARD ) ), true );

		if ( ! is_array( $record ) || 1 !== ( $record['version'] ?? null ) || ! isset( $record['token_hash'], $record['expires'], $record['session_hash'] ) ) {
			return null;
		}

		return $record;
	}

	/**
	 * Whether a record exists that can still let someone in.
	 *
	 * @param int|null $now Current time, for tests.
	 *
	 * @return bool
	 */
	public function is_live( ?int $now = null ): bool {
		$record = $this->read();

		return null !== $record && self::record_is_live( $record, $now ?? time() );
	}

	/**
	 * Delete the record, which ends any session and kills any link.
	 *
	 * @return void
	 */
	public function delete(): void {
		$this->lock();

		if ( is_file( $this->file ) ) {
			unlink( $this->file );
		}

		$this->unlock();
	}

	/**
	 * Check a link token.
	 *
	 * Expired records are deleted on sight, so every caller treats them exactly like a
	 * wrong token.
	 *
	 * @param string   $token Token from the link.
	 * @param int|null $now   Current time, for tests.
	 *
	 * @return bool True when the token opens a live, unspent link.
	 */
	public function check_token( string $token, ?int $now = null ): bool {
		$now = $now ?? time();

		if ( ! self::is_token_shaped( $token ) ) {
			return false;
		}

		$record = $this->read();

		if ( null === $record || '' === (string) $record['token_hash'] ) {
			return false;
		}

		if ( ! hash_equals( (string) $record['token_hash'], hash( 'sha256', $token ) ) ) {
			return false;
		}

		if ( ! self::record_is_live( $record, $now ) ) {
			$this->delete();

			return false;
		}

		return true;
	}

	/**
	 * Take one try from a link, before its password is checked.
	 *
	 * Counting the try first, under the lock, means sign ins sent all at once cannot
	 * each pass the link check before any of them is counted: a link allows
	 * MAX_ATTEMPTS password checks however the requests arrive. Signing in resets
	 * the count.
	 *
	 * @param string   $token Token from the link.
	 * @param int|null $now   Current time, for tests.
	 *
	 * @return int|null Tries left if this one is wrong, or null when the link has none left, is spent, expired or gone.
	 */
	public function begin_attempt( string $token, ?int $now = null ): ?int {
		$now = $now ?? time();

		if ( ! self::is_token_shaped( $token ) ) {
			return null;
		}

		$this->lock();

		$record = $this->read();

		if (
			null === $record
			|| '' === (string) $record['token_hash']
			|| ! hash_equals( (string) $record['token_hash'], hash( 'sha256', $token ) )
			|| ! self::record_is_live( $record, $now )
			|| (int) $record['attempts'] >= self::MAX_ATTEMPTS
		) {
			$this->unlock();

			return null;
		}

		$record['attempts'] = (int) $record['attempts'] + 1;

		if ( ! $this->write( $record ) ) {
			$this->unlock();

			return null;
		}

		$this->unlock();

		return self::MAX_ATTEMPTS - $record['attempts'];
	}

	/**
	 * Delete the record after the last try of a link was wrong.
	 *
	 * Only while the record still holds that link, so a session that another request
	 * started in the meantime, or a newer link, is left alone.
	 *
	 * @param string $token Token from the link.
	 *
	 * @return void
	 */
	public function close_link( string $token ): void {
		$this->lock();

		$record = $this->read();

		if (
			null !== $record
			&& '' !== (string) $record['token_hash']
			&& hash_equals( (string) $record['token_hash'], hash( 'sha256', $token ) )
			&& is_file( $this->file )
		) {
			unlink( $this->file );
		}

		$this->unlock();
	}

	/**
	 * Spend the link and start a session.
	 *
	 * @param int|null $now Current time, for tests.
	 *
	 * @return string|null Session id for the cookie, or null when the record is gone.
	 */
	public function start_session( ?int $now = null ): ?string {
		$now = $now ?? time();

		$this->lock();

		$record = $this->read();

		if ( null === $record ) {
			$this->unlock();

			return null;
		}

		$session = self::random_token();

		$record['token_hash']      = '';
		$record['attempts']        = 0;
		$record['session_hash']    = hash( 'sha256', $session );
		$record['session_started'] = $now;
		$record['session_seen']    = $now;

		$written = $this->write( $record );

		$this->unlock();

		return $written ? $session : null;
	}

	/**
	 * Check a session id from the cookie, and keep the session alive when it matches.
	 *
	 * @param string   $session Session id.
	 * @param int|null $now     Current time, for tests.
	 *
	 * @return bool True when the session is the live one.
	 */
	public function check_session( string $session, ?int $now = null ): bool {
		$now = $now ?? time();

		if ( ! self::is_token_shaped( $session ) ) {
			return false;
		}

		$record = $this->read();

		if ( null === $record || '' === (string) $record['session_hash'] ) {
			return false;
		}

		if ( ! hash_equals( (string) $record['session_hash'], hash( 'sha256', $session ) ) ) {
			return false;
		}

		if ( ! self::record_is_live( $record, $now ) ) {
			$this->delete();

			return false;
		}

		if ( $now - (int) $record['session_seen'] >= 60 ) {
			$this->lock();

			$fresh = $this->read();

			if ( null !== $fresh && hash_equals( (string) $fresh['session_hash'], (string) $record['session_hash'] ) ) {
				$fresh['session_seen'] = $now;
				$this->write( $fresh );
			}

			$this->unlock();
		}

		return true;
	}

	/**
	 * The form token tied to a session.
	 *
	 * Derived from the session id rather than stored, so there is nothing more to keep
	 * in the record, and it changes whenever the session does.
	 *
	 * @param string $session Session id.
	 *
	 * @return string
	 */
	public static function csrf_token( string $session ): string {
		return hash_hmac( 'sha256', 'backupease-emergency-form', $session );
	}

	/**
	 * Whether a value looks like a token this class made.
	 *
	 * Checked before anything is hashed or compared, so whatever arrives in a request
	 * is never more than 43 URL safe characters by the time it is used.
	 *
	 * @param string $value Value to check.
	 *
	 * @return bool
	 */
	public static function is_token_shaped( string $value ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $value );
	}

	/**
	 * Whether a record can still let someone in at a given time.
	 *
	 * @param array $record Record.
	 * @param int   $now    Current time.
	 *
	 * @return bool
	 */
	private static function record_is_live( array $record, int $now ): bool {
		if ( '' !== (string) $record['session_hash'] ) {
			return $now - (int) $record['session_started'] < self::SESSION_MAX
				&& $now - (int) $record['session_seen'] < self::SESSION_IDLE;
		}

		return '' !== (string) $record['token_hash'] && $now < (int) $record['expires'];
	}

	/**
	 * 32 random bytes, URL safe, without padding: 43 characters.
	 *
	 * @return string
	 */
	private static function random_token(): string {
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL safe encoding of random bytes, not obfuscation.
	}

	/**
	 * Write the record atomically. The caller holds the lock.
	 *
	 * @param array $record Record.
	 *
	 * @return bool True when written.
	 */
	private function write( array $record ): bool {
		$directory = dirname( $this->file );

		if ( ! is_dir( $directory ) ) {
			return false;
		}

		$json = json_encode( $record ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress too.

		if ( false === $json ) {
			return false;
		}

		$temp = $this->file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		if ( false === file_put_contents( $temp, self::GUARD . $json ) ) {
			return false;
		}

		if ( ! rename( $temp, $this->file ) ) {
			unlink( $temp );

			return false;
		}

		return true;
	}

	/**
	 * Take the lock every change to the record is made under.
	 *
	 * @return void
	 */
	private function lock(): void {
		if ( null !== $this->lock || ! is_dir( dirname( $this->lock_file ) ) ) {
			return;
		}

		$handle = fopen( $this->lock_file, 'c' );

		if ( false === $handle ) {
			return;
		}

		flock( $handle, LOCK_EX );
		$this->lock = $handle;
	}

	/**
	 * Release the lock.
	 *
	 * @return void
	 */
	private function unlock(): void {
		if ( null === $this->lock ) {
			return;
		}

		flock( $this->lock, LOCK_UN );
		fclose( $this->lock );
		$this->lock = null;
	}
}
