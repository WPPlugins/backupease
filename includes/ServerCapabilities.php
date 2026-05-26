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
			// WP-CLI's `wp db export` uses exec() — it fails if exec() is disabled.
			'wpcli_db_dump_supported' => $functions['exec'],
			'detected_at'             => time(),
		];
	}
}
