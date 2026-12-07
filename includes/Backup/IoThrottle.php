<?php
namespace BackupEase\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * IoThrottle Class
 *
 * Byte-rate governor shared by every path that writes a backup artefact.
 *
 * Smaller batches and shorter time budgets lower the *average* load but leave each
 * batch running at whatever the disk allows, and a shared host counts the peak.
 * This caps throughput directly: the caller reports the bytes it just moved and is
 * told how long it owes before moving more.
 */
final class IoThrottle {

	/**
	 * Longest single pause, in seconds.
	 *
	 * The wait is deliberately chopped into short pieces rather than paid in one
	 * sleep: a cancellation is only noticed between pauses, and a suspended external
	 * process stays suspended if the process holding it dies mid-wait. Whatever is
	 * still owed carries into the next round, so the cap costs no accuracy.
	 */
	const MAX_PAUSE_SECONDS = 1.0;

	/**
	 * Target throughput in bytes per second. Zero disables the governor entirely.
	 *
	 * @var float
	 */
	private float $limit;

	/**
	 * Start of the current accounting window, as a microtime float.
	 *
	 * @var float
	 */
	private float $window_start;

	/**
	 * Bytes accounted for since the window opened.
	 *
	 * @var float
	 */
	private float $window_bytes = 0.0;

	/**
	 * Kernel I/O counter total at the last sample, or -1 before the first one.
	 *
	 * @var int
	 */
	private int $io_cursor = -1;

	/**
	 * Whether the "no kernel counters" warning has already been logged.
	 *
	 * @var bool
	 */
	private bool $fallback_logged = false;

	/**
	 * Constructor
	 *
	 * @param float $bytes_per_second Ceiling to hold the caller to. Zero or less disables it.
	 */
	public function __construct( float $bytes_per_second ) {
		$this->limit        = max( 0.0, $bytes_per_second );
		$this->window_start = microtime( true );
	}

	/**
	 * Build a governor from an aggressiveness config array.
	 *
	 * @param array $config Output of BackupEngine::get_aggressiveness_config().
	 *
	 * @return self
	 */
	public static function from_config( array $config ): self {
		return new self( (float) ( $config['io_rate_limit'] ?? 0 ) );
	}

	/**
	 * Whether a ceiling is in force.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return $this->limit > 0.0;
	}

	/**
	 * Account for bytes moved and report how long the caller owes before moving more.
	 *
	 * @param int $bytes Bytes written since the previous call.
	 *
	 * @return float Seconds to wait, never more than MAX_PAUSE_SECONDS.
	 */
	public function pause_for( int $bytes ): float {
		if ( ! $this->is_active() ) {
			return 0.0;
		}

		$this->window_bytes += max( 0, $bytes );

		$elapsed = microtime( true ) - $this->window_start;
		$owed    = ( $this->window_bytes / $this->limit ) - $elapsed;

		if ( $owed <= 0.0 ) {
			$this->window_start = microtime( true );
			$this->window_bytes = 0.0;

			return 0.0;
		}

		return min( $owed, self::MAX_PAUSE_SECONDS );
	}

	/**
	 * Bytes a set of processes has moved since the governor last looked.
	 *
	 * Watching the artefact grow is not a reliable measure of the work being done.
	 * `zip` builds its archive in a temporary file and only renames it into place at
	 * the end, so the output file can sit at zero bytes for the whole run, and reads
	 * never show up there at all even though the host counts them. The kernel keeps a
	 * per-process byte counter, which measures the same thing the host limit is
	 * enforced against, so that is what is used wherever it can be read.
	 *
	 * @param array $pids           Processes to total, empty for this process.
	 * @param int   $fallback_bytes Bytes to charge when the kernel counters cannot be read.
	 *
	 * @return int Bytes moved since the previous call.
	 */
	private function consume( array $pids, int $fallback_bytes ): int {
		$total = self::io_counter( $pids );

		if ( $total < 0 ) {
			if ( ! $this->fallback_logged ) {
				$this->fallback_logged = true;
				\BackupEase\Logger::warning( '[IO] Kernel I/O counters are unreadable, throttling from archive growth only' );
			}

			return max( 0, $fallback_bytes );
		}

		if ( $this->io_cursor < 0 || $total < $this->io_cursor ) {
			$this->io_cursor = $total;

			return 0;
		}

		$delta           = $total - $this->io_cursor;
		$this->io_cursor = $total;

		return $delta;
	}

	/**
	 * Total bytes read and written by a set of processes, or -1 if unavailable.
	 *
	 * @param array $pids Process IDs, empty for this process.
	 *
	 * @return int
	 */
	public static function io_counter( array $pids ): int {
		if ( 'Linux' !== PHP_OS_FAMILY ) {
			return -1;
		}

		$total = 0;
		$found = false;

		foreach ( ( empty( $pids ) ? [ 0 ] : $pids ) as $pid ) {
			$io_file = '/proc/' . ( 0 === (int) $pid ? 'self' : (int) $pid ) . '/io';

			if ( ! is_readable( $io_file ) ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
			$raw = file_get_contents( $io_file );

			if ( ! is_string( $raw ) || '' === $raw ) {
				continue;
			}

			if ( preg_match( '/^rchar:\s*(\d+)/m', $raw, $read_match ) ) {
				$total += (int) $read_match[1];
				$found  = true;
			}

			if ( preg_match( '/^wchar:\s*(\d+)/m', $raw, $write_match ) ) {
				$total += (int) $write_match[1];
				$found  = true;
			}
		}

		return $found ? $total : -1;
	}

	/**
	 * Account for the work this process has done and sleep for as long as it owes.
	 *
	 * @param int $bytes Bytes written since the previous call, used only if the
	 *                   kernel counters cannot be read.
	 *
	 * @return float Seconds slept.
	 */
	public function wait( int $bytes ): float {
		if ( ! $this->is_active() ) {
			return 0.0;
		}

		$pause = $this->pause_for( $this->consume( [], $bytes ) );

		if ( $pause > 0.0 ) {
			usleep( (int) round( $pause * 1000000 ) );
		}

		return $pause;
	}

	/**
	 * Hold a whole process tree still for as long as it owes.
	 *
	 * Sleeping in PHP does nothing to a child that is doing the I/O itself, so the
	 * child is suspended for the length of the pause and resumed again, which is how
	 * cpulimit works. The whole tree is signalled, not just the process that was
	 * launched: `wp db export` is a PHP process that runs mysqldump, and mysqldump
	 * writes the dump file itself, so stopping only the top of the tree would leave
	 * the process actually moving the bytes running flat out.
	 *
	 * Everything is resumed before this returns, so the longest a child can be left
	 * suspended by a crash of the caller is MAX_PAUSE_SECONDS.
	 *
	 * @param array $pids           Process IDs to suspend together.
	 * @param int   $fallback_bytes Bytes written since the previous call, used only if
	 *                              the kernel counters cannot be read.
	 *
	 * @return float Seconds the processes were suspended for.
	 */
	public function hold_tree( array $pids, int $fallback_bytes ): float {
		if ( ! $this->is_active() || ! self::can_suspend() || empty( $pids ) ) {
			return 0.0;
		}

		$pause = $this->pause_for( $this->consume( $pids, $fallback_bytes ) );

		if ( $pause <= 0.0 ) {
			return 0.0;
		}

		foreach ( $pids as $pid ) {
			\BackupEase\BackupEngine::signal_pid( (int) $pid, self::stop_signal() );
		}

		usleep( (int) round( $pause * 1000000 ) );

		foreach ( $pids as $pid ) {
			\BackupEase\BackupEngine::signal_pid( (int) $pid, self::cont_signal() );
		}

		return $pause;
	}

	/**
	 * Whether this platform's stop/continue signals are known.
	 *
	 * Signal numbers are not portable - 18 and 19 are SIGTSTP and SIGCONT on BSD and
	 * macOS but SIGCONT and SIGSTOP on Linux - so guessing them would suspend a
	 * process this code then has no way to wake. ext-pcntl supplies the real values
	 * where it is loaded; otherwise only Linux is assumed and everything else simply
	 * goes unthrottled.
	 *
	 * @return bool
	 */
	public static function can_suspend(): bool {
		return 0 !== self::stop_signal() && 0 !== self::cont_signal();
	}

	/**
	 * Signal number that suspends a process, or 0 when it cannot be determined.
	 *
	 * @return int
	 */
	public static function stop_signal(): int {
		if ( defined( 'SIGSTOP' ) ) {
			return (int) SIGSTOP;
		}

		return 'Linux' === PHP_OS_FAMILY ? 19 : 0;
	}

	/**
	 * Signal number that resumes a suspended process, or 0 when it cannot be determined.
	 *
	 * @return int
	 */
	public static function cont_signal(): int {
		if ( defined( 'SIGCONT' ) ) {
			return (int) SIGCONT;
		}

		return 'Linux' === PHP_OS_FAMILY ? 18 : 0;
	}
}
