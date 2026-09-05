<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * ServerCapabilities Class
 *
 * Detects and stores which PHP execution functions are available on the server.
 * This is used to determine the optimal backup method before a backup starts,
 * and to prevent hard failures when functions like exec() are disabled.
 *
 * Key insight: WP-CLI's `wp db export` command calls PHP's exec() function
 * internally (DB_Command.php). Even when WP-CLI is installed and shell_exec()
 * works, if exec() is disabled the database dump will throw a fatal error.
 * This class catches that mismatch at detection time.
 */
class ServerCapabilities {

	const OPTION_KEY = 'backupease_server_capabilities';

	/**
	 * In-request memo for find_wp_cli(). Null until first resolved.
	 */
	private static ?string $wp_cli_path = null;

	/**
	 * PHP functions that affect subprocess / WP-CLI execution capability.
	 * exec() is specifically required by WP-CLI's wp db export command.
	 */
	const EXEC_FUNCTIONS = [
		'exec',
		'shell_exec',
		'proc_open',
		'popen',
		'system',
		'passthru',
	];

	/**
	 * Detect server capabilities and persist them in the options table.
	 *
	 * @return array Detected capabilities array.
	 */
	public static function detect_and_store(): array {
		$capabilities = self::detect();
		update_option( self::OPTION_KEY, $capabilities, false );
		return $capabilities;
	}

	/**
	 * Return stored capabilities, detecting and storing them if not yet saved.
	 *
	 * @return array Capabilities array.
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION_KEY, null );

		if ( null === $stored || ! is_array( $stored ) ) {
			return self::detect_and_store();
		}

		return $stored;
	}

	/**
	 * Check whether a specific PHP function is available on this server.
	 *
	 * @param string $function Function name to check (e.g. 'exec').
	 *
	 * @return bool True if the function exists and is not in disable_functions.
	 */
	public static function function_available( string $function ): bool {
		$capabilities = self::get();
		return ! empty( $capabilities['functions'][ $function ] );
	}

	/**
	 * Check whether WP-CLI's database dump (`wp db export`) can run on this server.
	 *
	 * WP-CLI's DB_Command::export() uses PHP's exec() internally. If exec() is
	 * disabled via php.ini disable_functions, the WP-CLI process will throw a
	 * fatal error even though the WP-CLI binary itself is present.
	 *
	 * @return bool True if exec() is available and WP-CLI DB dump is supported.
	 */
	public static function wpcli_db_dump_supported(): bool {
		$capabilities = self::get();
		return ! empty( $capabilities['wpcli_db_dump_supported'] );
	}

	/**
	 * Locate the WP-CLI executable on this server.
	 *
	 * Discovery only: this reports where the binary lives, NOT whether this server
	 * is allowed to run it. Callers that need a usable WP-CLI must still pass the
	 * exec-function gates - see Plugin::detect_wpcli().
	 *
	 * Memoised per request: the lookup can shell out, and it is consulted up to
	 * three times during a single backup run.
	 *
	 * @return string Absolute path to the WP-CLI executable, or empty string if not found.
	 */
	public static function find_wp_cli(): string {
		if ( null !== self::$wp_cli_path ) {
			return self::$wp_cli_path;
		}

		$candidates        = self::get_wp_cli_candidates();
		self::$wp_cli_path = isset( $candidates[0] ) ? $candidates[0] : '';

		return self::$wp_cli_path;
	}

	/**
	 * Build the list of WP-CLI paths that exist and are executable by the web-server
	 * user, best match first.
	 *
	 * Cascade:
	 * 1. `which wp` - only when shell_exec() is genuinely callable (function_available()
	 *    covers both function_exists() and php.ini disable_functions).
	 * 2. Common install locations - the fallback that matters on shared hosting, where
	 *    shell_exec() is routinely disabled and step 1 can never run.
	 * 3. is_executable() on every candidate, so a path that exists but that the
	 *    web-server user cannot run is discarded rather than reported as "found".
	 *
	 * @return array List of absolute paths, best match first. Empty if none found.
	 */
	public static function get_wp_cli_candidates(): array {
		$candidates = [];

		// `which` is POSIX-only, and the redirect syntax would create a stray "nul"
		// file under cmd.exe.
		$is_windows = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) );

		if ( ! $is_windows && self::function_available( 'shell_exec' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
			$resolved = trim( (string) @shell_exec( 'which wp 2>/dev/null' ) );

			if ( '' !== $resolved ) {
				$candidates[] = $resolved;
			}
		}

		$common_paths = [
			'/usr/local/bin/wp',
			'/usr/bin/wp',
			'/opt/wp-cli/bin/wp',
			'/usr/local/wp-cli/wp',
		];

		// getenv() returns false under some FPM pools; guard so we do not probe a
		// bogus "/.local/bin/wp".
		$home = untrailingslashit( (string) getenv( 'HOME' ) );
		if ( '' !== $home ) {
			$common_paths[] = $home . '/.local/bin/wp';
			$common_paths[] = $home . '/bin/wp';
		}

		/**
		 * Filter the fallback WP-CLI paths probed when `which wp` is unavailable.
		 *
		 * Lets host-specific add-ons register unusual layouts without a core change.
		 *
		 * @param array $common_paths Absolute candidate paths, best match first.
		 */
		$common_paths = (array) apply_filters( 'backupease_wpcli_candidate_paths', $common_paths );

		$candidates = array_merge( $candidates, $common_paths );
		$executable = [];

		foreach ( array_unique( $candidates ) as $path ) {
			$path = (string) $path;

			if ( '' === $path ) {
				continue;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( @is_executable( $path ) ) {
				$executable[] = $path;
			}
		}

		return $executable;
	}

	/**
	 * Check whether the system `zstd` binary is available.
	 *
	 * @return bool True if zstd and tar binaries are available and proc_open is enabled.
	 */
	public static function is_zstd_binary_available(): bool {
		if ( ! function_exists( 'proc_open' ) ) {
			return false;
		}

		foreach ( [ '/usr/bin/zstd', '/usr/local/bin/zstd', '/bin/zstd' ] as $path ) {
			if ( @file_exists( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return self::is_tar_binary_available();
			}
		}

		if ( function_exists( 'shell_exec' ) ) {
			$output = @shell_exec( 'which zstd 2>/dev/null' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! empty( trim( (string) $output ) ) ) {
				return self::is_tar_binary_available();
			}
		}

		return false;
	}

	/**
	 * Check whether the PHP zstd extension is available.
	 *
	 * @return bool True if zstd_compress() is available.
	 */
	public static function is_php_zstd_available(): bool {
		return function_exists( 'zstd_compress' );
	}

	/**
	 * Check whether the system `tar` binary is available.
	 *
	 * @return bool True if tar is available.
	 */
	private static function is_tar_binary_available(): bool {
		foreach ( [ '/usr/bin/tar', '/usr/local/bin/tar', '/bin/tar' ] as $path ) {
			if ( @file_exists( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return true;
			}
		}

		if ( function_exists( 'shell_exec' ) ) {
			$output = @shell_exec( 'which tar 2>/dev/null' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return ! empty( trim( (string) $output ) );
		}

		return false;
	}

	/**
	 * Perform the actual capability detection.
	 *
	 * @return array Capabilities array.
	 */
	private static function detect(): array {
		$disabled_raw = (string) ini_get( 'disable_functions' );
		$disabled     = array_map( 'trim', explode( ',', strtolower( $disabled_raw ) ) );

		$functions = [];
		foreach ( self::EXEC_FUNCTIONS as $func ) {
			$functions[ $func ] = function_exists( $func ) && ! in_array( strtolower( $func ), $disabled, true );
		}

		return [
			'functions'               => $functions,
			// WP-CLI's `wp db export` uses exec() - it fails if exec() is disabled.
			'wpcli_db_dump_supported' => $functions['exec'],
			'detected_at'             => time(),
		];
	}
}