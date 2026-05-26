<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Logger Class - Singleton Pattern
 * Writes timestamped log entries to a persistent log file in the staging directory.
 */
final class Logger {

	const LEVEL_INFO    = 'INFO';
	const LEVEL_WARNING = 'WARNING';
	const LEVEL_ERROR   = 'ERROR';

	/**
	 * Max log file size in bytes before rotation (2MB)
	 */
	const MAX_LOG_SIZE = 2097152;

	private static ?Logger $instance = null;
	private string $log_file;

	/**
	 * Prevents cloning of the singleton instance
	 *
	 * @return void
	 */
	public function __clone() {
		_doing_it_wrong( __FUNCTION__, esc_html__( 'Something went wrong.', 'backupease' ), esc_html( BACKUPEASE_VERSION ) );
	}

	/**
	 * Prevents unserializing of the singleton instance
	 *
	 * @return void
	 */
	public function __wakeup() {
		_doing_it_wrong( __FUNCTION__, esc_html__( 'Something went wrong.', 'backupease' ), esc_html( BACKUPEASE_VERSION ) );
	}

	/**
	 * Private constructor to enforce singleton pattern
	 */
	private function __construct() {
		// Staging dir lives under wp_upload_dir() per WordPress.org guidelines.
		$this->log_file = Paths::get_staging_dir() . '/backupease.log';
	}

	/**
	 * Get singleton instance
	 *
	 * @return self
	 */
	public static function get_instance(): Logger {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Write a log entry to the log file
	 *
	 * @param string $level   Log level (INFO, WARNING, ERROR)
	 * @param string $message Log message
	 *
	 * @return void
	 */
	public function log( string $level, string $message ): void {
		$this->maybe_rotate();

		$entry = sprintf( "[%s] [%s] %s\n", wp_date( 'Y-m-d H:i:s' ), $level, $message );

		// Ensure staging dir exists
		$dir = dirname( $this->log_file );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		file_put_contents( $this->log_file, $entry, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Log an INFO level message
	 *
	 * @param string $message Log message
	 *
	 * @return void
	 */
	public static function info( string $message ): void {
		self::get_instance()->log( self::LEVEL_INFO, $message );
	}

	/**
	 * Log a WARNING level message
	 *
	 * @param string $message Log message
	 *
	 * @return void
	 */
	public static function warning( string $message ): void {
		self::get_instance()->log( self::LEVEL_WARNING, $message );
	}

	/**
	 * Log an ERROR level message
	 *
	 * @param string $message Log message
	 *
	 * @return void
	 */
	public static function error( string $message ): void {
		self::get_instance()->log( self::LEVEL_ERROR, $message );
	}

	/**
	 * Get the absolute path to the log file
	 *
	 * @return string
	 */
	public function get_log_path(): string {
		return $this->log_file;
	}

	/**
	 * Get the log file contents (last N bytes)
	 *
	 * @param int $max_bytes Maximum bytes to return from the end of the file (default 100KB)
	 *
	 * @return string Log contents, or empty string if file doesn't exist
	 */
	public function get_log_contents( int $max_bytes = 102400 ): string {
		if ( ! file_exists( $this->log_file ) ) {
			return '';
		}

		if ( ! is_readable( $this->log_file ) ) {
			return '';
		}

		$size = filesize( $this->log_file );
		if ( false === $size || 0 === $size ) {
			return '';
		}

		$offset  = max( 0, $size - $max_bytes );
		$content = file_get_contents( $this->log_file, false, null, $offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $content ) {
			return '';
		}

		// If we started mid-file, trim to the first complete line
		if ( $offset > 0 ) {
			$newline_pos = strpos( $content, "\n" );
			if ( false !== $newline_pos ) {
				$content = substr( $content, $newline_pos + 1 );
			}
		}

		return $content;
	}

	/**
	 * Clear the log file contents.
	 *
	 * @return void
	 */
	public function clear_log(): void {
		if ( file_exists( $this->log_file ) ) {
			file_put_contents( $this->log_file, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Rotate the log file if it exceeds the configured max size.
	 * Renames current log to backupease.log.bak (overwriting previous bak).
	 *
	 * @return void
	 */
	private function maybe_rotate(): void {
		if ( ! file_exists( $this->log_file ) ) {
			return;
		}

		$size = filesize( $this->log_file );
		if ( false === $size ) {
			return;
		}

		$settings     = Plugin::get_settings();
		$max_size_mb  = isset( $settings['log_max_size_mb'] ) ? (int) $settings['log_max_size_mb'] : 2;
		$max_size_mb  = max( 1, min( 50, $max_size_mb ) );
		$max_size     = $max_size_mb * 1024 * 1024;

		if ( $size < $max_size ) {
			return;
		}

		$bak_file = $this->log_file . '.bak';
		rename( $this->log_file, $bak_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
	}
}
