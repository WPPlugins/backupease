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
	 * Answers from the live PHP configuration rather than the stored snapshot.
	 * The option is written once and never re-checked, so it outlives the truth
	 * whenever it was captured under a different SAPI, a different PHP version
	 * or a since-changed disable_functions - the CLI SAPI in particular usually
	 * allows exec() where the web pool does not. Acting on a stale "available"
	 * throws "Call to undefined function" under PHP 8, which is an \Error, not
	 * an \Exception, so it kills the request instead of falling back. Testing
	 * live costs nothing.
	 *
	 * @param string $function Function name to check (e.g. 'exec').
	 *
	 * @return bool True if the function exists and is not in disable_functions.
	 */
	public static function function_available( string $function ): bool {
		return self::is_function_live( $function );
	}

	/**
	 * Test one function against the live PHP configuration.
	 *
	 * @param string $function Function name to test.
	 *
	 * @return bool True if the function exists and is not in disable_functions.
	 */
	private static function is_function_live( string $function ): bool {
		if ( ! function_exists( $function ) ) {
			return false;
		}

		$disabled = array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) );

		return ! in_array( strtolower( $function ), $disabled, true );
	}

	/**
	 * Check whether WP-CLI's database dump (`wp db export`) can run on this server.
	 *
	 * WP-CLI's DB_Command::export() uses PHP's exec() internally. If exec() is
	 * disabled via php.ini disable_functions, the WP-CLI process will throw a
	 * fatal error even though the WP-CLI binary itself is present.
	 *
	 * Answers live for the same reason function_available() does: a stored "yes"
	 * that no longer holds turns this from a capability check into a fatal.
	 *
	 * @return bool True if exec() is available and WP-CLI DB dump is supported.
	 */
	public static function wpcli_db_dump_supported(): bool {
		return self::is_function_live( 'exec' );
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
	 * 1. `which wp` (`where wp` under cmd.exe) - only when shell_exec() is genuinely
	 *    callable (function_available() covers both function_exists() and php.ini
	 *    disable_functions).
	 * 2. Common install locations - the fallback that matters on shared hosting, where
	 *    shell_exec() is routinely disabled and step 1 can never run.
	 * 3. is_executable() on every candidate, so a path that exists but that the
	 *    web-server user cannot run is discarded rather than reported as "found".
	 *    Windows judges that by file extension, so it uses a readable-file check and
	 *    an extension filter instead - see below.
	 *
	 * @return array List of absolute paths, best match first. Empty if none found.
	 */
	public static function get_wp_cli_candidates(): array {
		$candidates = [];

		$is_windows = ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) );

		if ( self::function_available( 'shell_exec' ) ) {
			$lookup = $is_windows ? 'where wp 2>nul' : 'which wp 2>/dev/null';

			// phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
			$resolved = (string) @shell_exec( $lookup );

			foreach ( preg_split( '/\R/', $resolved ) as $line ) {
				$line = trim( (string) $line );

				if ( '' !== $line ) {
					$candidates[] = $is_windows ? wp_normalize_path( $line ) : $line;
				}
			}
		}

		if ( $is_windows ) {
			$shim_dirs = [];
			foreach ( $candidates as $found ) {
				$shim_dirs[] = untrailingslashit( wp_normalize_path( dirname( $found ) ) );
			}

			$common_paths = [ 'C:/wp-cli/wp-cli.phar' ];

			foreach ( self::get_localwp_roots() as $root ) {
				$common_paths[] = $root . '/resources/extraResources/bin/wp-cli/wp-cli.phar';
			}

			foreach ( $shim_dirs as $dir ) {
				$common_paths[] = $dir . '/wp-cli.phar';
			}

			$common_paths[] = 'C:/wp-cli/wp';

			$appdata = untrailingslashit( wp_normalize_path( (string) getenv( 'APPDATA' ) ) );
			if ( '' !== $appdata ) {
				$common_paths[] = $appdata . '/Composer/vendor/bin/wp';
			}

			foreach ( $shim_dirs as $dir ) {
				$common_paths[] = $dir . '/wp';
			}
		} else {
			$common_paths = [
				'/usr/local/bin/wp',
				'/usr/bin/wp',
				'/opt/wp-cli/bin/wp',
				'/usr/local/wp-cli/wp',
			];

			$home = untrailingslashit( (string) getenv( 'HOME' ) );
			if ( '' !== $home ) {
				$common_paths[] = $home . '/.local/bin/wp';
				$common_paths[] = $home . '/bin/wp';
			}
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

			if ( $is_windows ) {
				$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

				if ( in_array( $extension, [ 'bat', 'cmd', 'com', 'exe' ], true ) ) {
					continue;
				}

				// phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( @is_file( $path ) && @is_readable( $path ) ) {
					$executable[] = $path;
				}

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
	 * Locate LocalWP's application root(s) on Windows.
	 *
	 * The first route is the reliable one and needs nothing from the environment:
	 * when Local is serving the request, PHP_BINARY is Local's own bundled
	 * interpreter under <AppData>/Roaming/Local/lightning-services/<php-version>/
	 * bin/win64/, which pins <AppData> directly. That matters because Local spawns
	 * php-cgi itself and there is no guarantee the user environment reaches it -
	 * the shipped php.ini template sets variables_order without "E".
	 *
	 * The environment variables are the fallback, and ProgramFiles additionally
	 * covers a machine-wide install.
	 *
	 * @return array Candidate LocalWP install roots, best match first.
	 */
	private static function get_localwp_roots(): array {
		$roots  = [];
		$binary = wp_normalize_path( (string) PHP_BINARY );
		$offset = strpos( $binary, '/lightning-services/' );

		if ( false !== $offset ) {
			$roots[] = dirname( substr( $binary, 0, $offset ), 2 ) . '/Local/Programs/Local';
		}

		$localappdata = untrailingslashit( wp_normalize_path( (string) getenv( 'LOCALAPPDATA' ) ) );
		if ( '' !== $localappdata ) {
			$roots[] = $localappdata . '/Programs/Local';
		}

		$program_files = untrailingslashit( wp_normalize_path( (string) getenv( 'ProgramFiles' ) ) );
		if ( '' !== $program_files ) {
			$roots[] = $program_files . '/Local';
		}

		return array_unique( $roots );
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
			$output = @shell_exec( self::binary_lookup_command( 'zstd' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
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
			$output = @shell_exec( self::binary_lookup_command( 'tar' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return ! empty( trim( (string) $output ) );
		}

		return false;
	}

	/**
	 * Build the "is this binary on PATH" lookup for the current platform.
	 *
	 * `which` is POSIX-only and cmd.exe cannot redirect to /dev/null: it rejects
	 * the whole command and prints "The system cannot find the path specified."
	 * to stderr. During a WP-CLI background backup that stderr is the child's,
	 * so the message lands in staging/wpcli-debug.log and reads like a failure
	 * in a run that actually succeeded. cmd.exe answers `where` and `nul`.
	 *
	 * @param string $binary Binary name to look up.
	 *
	 * @return string Shell command whose stdout is non-empty when the binary exists.
	 */
	private static function binary_lookup_command( string $binary ): string {
		if ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) ) {
			return 'where ' . $binary . ' 2>nul';
		}

		return 'which ' . $binary . ' 2>/dev/null';
	}

	/**
	 * Perform the actual capability detection.
	 *
	 * @return array Capabilities array.
	 */
	private static function detect(): array {
		$functions = [];
		foreach ( self::EXEC_FUNCTIONS as $func ) {
			$functions[ $func ] = self::is_function_live( $func );
		}

		return [
			'functions'               => $functions,
			'wpcli_db_dump_supported' => $functions['exec'],
			'detected_at'             => time(),
		];
	}
}