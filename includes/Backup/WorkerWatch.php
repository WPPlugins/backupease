<?php
namespace BackupEase\Backup;

use BackupEase\BackupEngine;
use BackupEase\Msg;

defined( 'ABSPATH' ) || exit;

/**
 * WorkerWatch Class
 *
 * Says why a backup process stopped. Two cases: the zip process ended early while the
 * worker was still alive to see it (describe_exit()), and the WP-CLI worker itself is
 * gone, so the state file stopped moving with nobody left to record a failure
 * (find_gone_reason()).
 */
final class WorkerWatch {

	/**
	 * Seconds without a state write before a missing worker counts as gone.
	 *
	 * A live worker writes the state every few seconds, and the worker's PID is checked as
	 * well, so this only has to outlast a slow single step, not a whole phase.
	 */
	const GONE_AFTER = 120;

	/**
	 * Seconds without a state write before a missing worker counts as gone when the check
	 * cannot be sure: the PID namespace or boot id could not be read on one side, or the
	 * worker's process was looked for in /proc without a way to rule out hidepid.
	 */
	const UNSURE_AFTER = 300;

	/**
	 * Free disk space below which a failure names the disk as a likely cause.
	 */
	const LOW_DISK_BYTES = 104857600;

	/**
	 * Common signal names, by their Linux number.
	 */
	const SIGNAL_NAMES = [
		1  => 'SIGHUP',
		2  => 'SIGINT',
		6  => 'SIGABRT',
		9  => 'SIGKILL',
		11 => 'SIGSEGV',
		15 => 'SIGTERM',
		24 => 'SIGXCPU',
		25 => 'SIGXFSZ',
	];

	/**
	 * Zip exit codes that mean the archive was not finished, even when a file is on disk.
	 */
	const ZIP_FATAL_CODES = [ 4, 9, 10, 14, 15 ];

	/**
	 * Records which process, host, PID namespace, boot and user is running the backup.
	 *
	 * @param array $state Backup state.
	 *
	 * @return array State with the `worker_*` keys set.
	 */
	public static function stamp( array $state ): array {
		$state['worker_pid'] = (int) getmypid();

		foreach ( self::identity() as $key => $value ) {
			$state[ 'worker_' . $key ] = $value;
		}

		return $state;
	}

	/**
	 * What a PID is only meaningful within: host, PID namespace, boot and effective user.
	 *
	 * @return array{host: string, pidns: string, boot: string, euid: int} Empty strings and -1
	 *                                                                   when unknown.
	 */
	public static function identity(): array {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir or a missing /proc; '' is handled.
		$pidns = function_exists( 'readlink' ) ? (string) @readlink( '/proc/self/ns/pid' ) : '';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Same.
		$boot = trim( (string) @file_get_contents( '/proc/sys/kernel/random/boot_id' ) );

		return [
			'host'  => (string) gethostname(),
			'pidns' => $pidns,
			'boot'  => $boot,
			'euid'  => function_exists( 'posix_geteuid' ) ? (int) posix_geteuid() : -1,
		];
	}

	/**
	 * Why a WP-CLI worker that stopped writing state is no longer there.
	 *
	 * A WP-CLI run that recorded its worker, read on the same host, fails after GONE_AFTER
	 * when the PID namespace and boot id match and the worker is surely gone, and after
	 * UNSURE_AFTER when either half is only probable. A PID from another host, namespace
	 * or boot proves nothing, so those runs are left to the 10-minute check.
	 *
	 * @param array  $state    Backup state.
	 * @param string $log_file Path of the WP-CLI debug log.
	 *
	 * @return string The failure reason, or '' when the worker may still be running.
	 */
	public static function find_gone_reason( array $state, string $log_file ): string {
		$pid       = (int) ( $state['worker_pid'] ?? 0 );
		$quiet_for = time() - (int) ( $state['last_updated_at'] ?? time() );

		if (
			$quiet_for < self::GONE_AFTER ||
			empty( $state['use_wpcli'] ) ||
			$pid <= 1 ||
			! in_array( $state['status'] ?? '', BackupEngine::get_running_statuses(), true )
		) {
			return '';
		}

		$trust = self::trust( $state );

		if ( 'no' === $trust || ( 'unsure' === $trust && $quiet_for < self::UNSURE_AFTER ) ) {
			return '';
		}

		$gone = self::pid_gone( $pid, (int) ( $state['worker_euid'] ?? -1 ) );

		if ( false === $gone || null === $gone || ( 'unsure' === $gone && $quiet_for < self::UNSURE_AFTER ) ) {
			return '';
		}

		$parts = [
			Msg::t(
				/* translators: 1: process ID, 2: progress percent, 3: seconds */
				static fn() => __( 'The background backup process (PID %1$d) stopped at %2$d%% and is no longer running. It last reported progress %3$d seconds ago.', 'backupease' ),
				$pid,
				(int) ( $state['progress'] ?? 0 ),
				$quiet_for
			),
		];

		if ( ! empty( $state['files_total'] ) ) {
			$parts[] = Msg::t(
				/* translators: 1: files archived, 2: total files */
				static fn() => __( 'Files archived: %1$d of %2$d.', 'backupease' ),
				(int) ( $state['files_done'] ?? 0 ),
				(int) $state['files_total']
			);
		}

		$parts[] = self::cause_from_log( $log_file );

		return Msg::join( array_filter( $parts ) );
	}

	/**
	 * Describes how a process ended, from proc_get_status().
	 *
	 * @param array $status Result of the proc_get_status() call that saw the process end.
	 *
	 * @return string Plain description, or '' for a clean exit.
	 */
	public static function describe_exit( array $status ): string {
		if ( ! empty( $status['signaled'] ) ) {
			$signal = (int) ( $status['termsig'] ?? 0 );

			return Msg::t(
				/* translators: 1: signal number, 2: signal name such as SIGKILL */
				static fn() => __( 'it was stopped by signal %1$d (%2$s), usually the server ending it for a memory, CPU or time limit', 'backupease' ),
				$signal,
				self::SIGNAL_NAMES[ $signal ] ?? '?'
			);
		}

		$code = (int) ( $status['exitcode'] ?? 0 );

		if ( $code <= 0 ) {
			return '';
		}

		if ( 4 === $code ) {
			return Msg::t( static fn() => __( 'zip exited with code 4: it ran out of memory', 'backupease' ) );
		}

		if ( 9 === $code ) {
			return Msg::t( static fn() => __( 'zip exited with code 9: it was interrupted, usually by a signal from the server', 'backupease' ) );
		}

		if ( in_array( $code, [ 10, 14, 15 ], true ) ) {
			return Msg::t(
				/* translators: %d: exit code */
				static fn() => __( 'zip exited with code %d: it could not write the archive, usually because the disk is full', 'backupease' ),
				$code
			);
		}

		return Msg::t(
			/* translators: %d: exit code */
			static fn() => __( 'zip exited with code %d', 'backupease' ),
			$code
		);
	}

	/**
	 * Whether a zip exit means the archive cannot be trusted.
	 *
	 * @param array $status Result of the proc_get_status() call that saw the process end.
	 *
	 * @return bool
	 */
	public static function is_fatal_zip_exit( array $status ): bool {
		return ! empty( $status['signaled'] ) || in_array( (int) ( $status['exitcode'] ?? 0 ), self::ZIP_FATAL_CODES, true );
	}

	/**
	 * A note about free disk space when it is low enough to be the cause.
	 *
	 * @param string $dir Directory the backup writes to.
	 *
	 * @return string The note, or '' when there is room or the space cannot be read.
	 */
	public static function low_disk_note( string $dir ): string {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts; false is handled.
		$free = @disk_free_space( $dir );

		if ( false === $free || $free >= self::LOW_DISK_BYTES ) {
			return '';
		}

		return Msg::t(
			/* translators: %s: free disk space, e.g. 20 MB */
			static fn() => __( 'Only %s of disk space is free, so the disk is the likely cause.', 'backupease' ),
			Msg::bytes( (int) $free )
		);
	}

	/**
	 * How far a PID recorded by the worker can be trusted from this reader.
	 *
	 * 'no' when the worker ran on another host, PID namespace or boot (its PID means
	 * nothing here), 'unsure' when the namespace or boot id is unknown on one side, and
	 * 'sure' when both match.
	 *
	 * @param array $state Backup state.
	 *
	 * @return string 'sure', 'unsure' or 'no'.
	 */
	private static function trust( array $state ): string {
		$me = self::identity();

		if ( '' === $me['host'] || (string) ( $state['worker_host'] ?? '' ) !== $me['host'] ) {
			return 'no';
		}

		$trust = 'sure';

		foreach ( [ 'pidns', 'boot' ] as $key ) {
			$theirs = (string) ( $state[ 'worker_' . $key ] ?? '' );

			if ( '' === $me[ $key ] || '' === $theirs ) {
				$trust = 'unsure';
			} elseif ( $theirs !== $me[ $key ] ) {
				return 'no';
			}
		}

		return $trust;
	}

	/**
	 * Whether a process is gone.
	 *
	 * A /proc entry means alive, unless it is a zombie. posix_kill( $pid, 0 ) is the sure
	 * test: ESRCH means no such process, EPERM means it exists under another user. Without
	 * posix, a missing /proc entry is only sure when this reader is root or the worker's
	 * user, since hidepid hides other users' processes. CloudLinux CageFS hides PID 1 and
	 * other users' processes, but not the user's own.
	 *
	 * @param int $pid         Worker PID.
	 * @param int $worker_euid Worker's effective user ID, or -1 when unknown.
	 *
	 * @return bool|string|null True when surely gone, 'unsure' when probably gone, false
	 *                          when running, null when this host cannot tell.
	 */
	public static function pid_gone( int $pid, int $worker_euid ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can warn on /proc.
		if ( @file_exists( '/proc/' . $pid ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Same.
			$stat = (string) @file_get_contents( '/proc/' . $pid . '/stat' );

			return (bool) preg_match( '/\)\s+Z\s/', $stat );
		}

		if ( function_exists( 'posix_kill' ) && function_exists( 'posix_get_last_error' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Signal 0 only checks.
			if ( @posix_kill( $pid, 0 ) ) {
				return false;
			}

			$errno = posix_get_last_error();

			if ( 3 === $errno ) {
				return true;
			}

			if ( 1 === $errno ) {
				return false;
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can warn on /proc.
		if ( ! @is_dir( '/proc/self' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can warn on /proc.
		if ( (string) getmypid() !== (string) @readlink( '/proc/self' ) ) {
			return false;
		}

		$euid = self::identity()['euid'];

		return ( 0 === $euid || ( $euid >= 0 && $euid === $worker_euid ) ) ? true : 'unsure';
	}

	/**
	 * Replaces the site and staging paths in text that goes into the stored error.
	 *
	 * @param string $text Text that may hold server paths.
	 *
	 * @return string
	 */
	public static function strip_paths( string $text ): string {
		$staging = untrailingslashit( \BackupEase\Paths::get_staging_dir() );
		$root    = untrailingslashit( ABSPATH );

		return str_replace(
			[ $staging, wp_normalize_path( $staging ), $root, wp_normalize_path( $root ) ],
			[ '[staging]', '[staging]', '[site]', '[site]' ],
			$text
		);
	}

	/**
	 * The most likely cause, from the end of the worker's own log.
	 *
	 * @param string $log_file Path of the WP-CLI debug log.
	 *
	 * @return string
	 */
	private static function cause_from_log( string $log_file ): string {
		$tail = '';

		if ( is_readable( $log_file ) ) {
			$size = (int) filesize( $log_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local log file.
			$tail = (string) file_get_contents( $log_file, false, null, max( 0, $size - 65536 ) );
		}

		preg_match_all( '/^(?:PHP )?(?:Fatal|Parse) error:.*$/m', $tail, $fatals );
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $tail ) ), 'strlen' ) );
		$tail  = implode( "\n", array_merge( $fatals[0], array_slice( $lines, -5 ) ) );

		$last_fatal = $fatals[0] ? trim( (string) end( $fatals[0] ) ) : '';
		$subject    = '' !== $last_fatal ? $last_fatal : $tail;

		if ( false !== stripos( $subject, 'Allowed memory size' ) || false !== stripos( $subject, 'Out of memory' ) ) {
			return Msg::t( static fn() => __( 'The log shows PHP ran out of memory.', 'backupease' ) );
		}

		if ( false !== stripos( $subject, 'No space left on device' ) ) {
			return Msg::t( static fn() => __( 'The log shows the disk is full.', 'backupease' ) );
		}

		if ( false !== stripos( $subject, 'Maximum execution time' ) ) {
			return Msg::t( static fn() => __( 'The log shows PHP reached its time limit.', 'backupease' ) );
		}

		if ( '' !== $last_fatal ) {
			return Msg::t(
				/* translators: %s: the error line from the log */
				static fn() => __( 'The log shows: %s', 'backupease' ),
				mb_substr( self::strip_paths( $last_fatal ), 0, 300 )
			);
		}

		$disk = self::low_disk_note( dirname( $log_file ) );

		if ( '' !== $disk ) {
			return $disk;
		}

		return Msg::t( static fn() => __( 'Nothing in the log says why, so the server most likely stopped it (a process, memory or time limit), or the terminal session that started it was closed.', 'backupease' ) );
	}
}
