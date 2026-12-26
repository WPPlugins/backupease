<?php
namespace BackupEase\Restore;

use BackupEase\Logger;
use BackupEase\Paths;
use BackupEase\Plugin;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * BackupVerifier Class
 *
 * The Verify action in the Backup Log. Compares each copy of a backup's files with the
 * SHA-256 checksum RestorePointIndex recorded when the backup finished.
 *
 * The copy on this server is hashed again, reading the file in a stream. A remote copy is
 * checked through the checksum the destination reports for it, so nothing is downloaded.
 * A backup without a recorded checksum is never given one here: that would approve a
 * copy that may already be damaged.
 */
final class BackupVerifier {

	/**
	 * AJAX action, and the nonce action it checks.
	 */
	public const ACTION = 'backupease_verify_checksums';

	/**
	 * Post meta holding the last result.
	 */
	public const RESULT_META = '_backupease_verify_result';

	/**
	 * Register the AJAX action.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ __CLASS__, 'ajax_verify' ] );
	}

	/**
	 * AJAX handler: verify one backup and report the result.
	 *
	 * @return void
	 */
	public static function ajax_verify(): void {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), self::ACTION ) ) {
			wp_send_json_error( [ 'code' => 'security', 'message' => esc_html__( 'Security check failed', 'backupease' ) ] );
		}

		if ( ! Plugin::can_manage_backups() ) {
			wp_send_json_error( [ 'code' => 'permissions', 'message' => esc_html__( 'You do not have sufficient permissions', 'backupease' ) ] );
		}

		$backup_id = isset( $_POST['backup_id'] ) ? absint( $_POST['backup_id'] ) : 0;
		$post      = $backup_id ? get_post( $backup_id ) : null;

		if ( ! $post || \BackupEase\BackupHistory::POST_TYPE !== $post->post_type ) {
			wp_send_json_error( [ 'code' => 'invalid_id', 'message' => esc_html__( 'Invalid backup ID', 'backupease' ) ] );
		}

		$result = self::verify( $backup_id );

		wp_send_json_success(
			[
				'status'  => $result['status'],
				'message' => self::describe( $result ),
			]
		);
	}

	/**
	 * Check every copy of a backup against its recorded checksums, and store the result.
	 *
	 * @param int $backup_id Backup post ID.
	 *
	 * @return array {
	 *     @type int     $time   When the check ran.
	 *     @type string  $status passed, failed, no_checksum or unchecked.
	 *     @type array[] $checks One per copy checked: file (db|zip), where (slug), result
	 *                           (passed, failed, unreadable, unsupported or error).
	 * }
	 */
	public static function verify( int $backup_id ): array {
		$locations = get_post_meta( $backup_id, '_backupease_storage_locations', true );
		$locations = is_array( $locations ) ? $locations : [ 'local' ];
		$checks    = [];
		$recorded  = false;

		foreach ( [ 'db', 'zip' ] as $type ) {
			$expected = strtolower( (string) get_post_meta( $backup_id, '_backupease_' . $type . '_sha256', true ) );

			if ( '' === $expected ) {
				continue;
			}

			$recorded = true;
			$file     = Paths::resolve_backup_file_path( (string) get_post_meta( $backup_id, '_backupease_' . $type . '_file', true ) );

			if ( '' !== $file && is_file( $file ) ) {
				$actual   = hash_file( 'sha256', $file );
				$checks[] = [
					'file'   => $type,
					'where'  => 'local',
					'result' => false === $actual ? 'unreadable' : ( hash_equals( $expected, $actual ) ? 'passed' : 'failed' ),
				];
			}

			foreach ( $locations as $provider ) {
				$provider = (string) $provider;

				if ( 'local' === $provider ) {
					continue;
				}

				$remote = self::remote_checksum( $backup_id, $type, $provider );

				if ( is_wp_error( $remote ) ) {
					$outcome = 'error';
				} elseif ( null === $remote || '' === $remote ) {
					$outcome = 'unsupported';
				} else {
					$outcome = hash_equals( $expected, strtolower( $remote ) ) ? 'passed' : 'failed';
				}

				$checks[] = [
					'file'   => $type,
					'where'  => $provider,
					'result' => $outcome,
				];
			}
		}

		$results = array_column( $checks, 'result' );

		if ( in_array( 'failed', $results, true ) ) {
			$status = 'failed';
		} elseif ( in_array( 'passed', $results, true ) ) {
			$status = 'passed';
		} elseif ( ! $recorded ) {
			$status = 'no_checksum';
		} else {
			$status = 'unchecked';
		}

		$result = [
			'time'   => time(),
			'status' => $status,
			'checks' => $checks,
		];

		update_post_meta( $backup_id, self::RESULT_META, $result );
		self::log( $backup_id, $result );

		return $result;
	}

	/**
	 * The SHA-256 a destination reports for one of a backup's files.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $type      Either 'db' or 'zip'.
	 * @param string $provider  Destination slug.
	 *
	 * @return string|null|WP_Error Checksum, null when the destination cannot report one.
	 */
	private static function remote_checksum( int $backup_id, string $type, string $provider ) {
		/**
		 * Filters the SHA-256 checksum a storage destination reports for a backup file.
		 *
		 * Return the checksum as a hex string, a WP_Error when the destination could not be
		 * asked, or leave null when the destination cannot report one.
		 *
		 * @param string|null|WP_Error $checksum  Null until a destination answers.
		 * @param int                  $backup_id Backup post ID.
		 * @param string               $type      Either 'db' or 'zip'.
		 * @param string               $provider  Destination slug.
		 */
		$checksum = apply_filters( 'backupease_remote_sha256', null, $backup_id, $type, $provider );

		if ( null !== $checksum || 'googledrive' !== $provider ) {
			return is_wp_error( $checksum ) || null === $checksum ? $checksum : (string) $checksum;
		}

		$file_id = (string) get_post_meta( $backup_id, '_backupease_googledrive_' . $type . '_file_id', true );

		if ( '' === $file_id ) {
			return null;
		}

		$drive = RestorePoints::make_drive();

		if ( is_wp_error( $drive ) ) {
			return $drive;
		}

		$meta = $drive->get_file_metadata( $file_id );

		if ( is_wp_error( $meta ) ) {
			return $meta;
		}

		return (string) ( $meta['sha256_checksum'] ?? '' );
	}

	/**
	 * Write the result to the Activity Log.
	 *
	 * @param int   $backup_id Backup post ID.
	 * @param array $result    Result from verify().
	 *
	 * @return void
	 */
	private static function log( int $backup_id, array $result ): void {
		$parts = [];

		foreach ( $result['checks'] as $check ) {
			$parts[] = sprintf( '%s on %s: %s', $check['file'], $check['where'], $check['result'] );
		}

		$message = sprintf( 'Backup #%d integrity check: %s.', $backup_id, $result['status'] );

		if ( ! empty( $parts ) ) {
			$message .= ' ' . implode( ', ', $parts ) . '.';
		}

		if ( 'failed' === $result['status'] ) {
			Logger::warning( $message );
		} else {
			Logger::info( $message );
		}
	}

	/**
	 * A short sentence for the notice shown after Verify.
	 *
	 * @param array $result Result from verify().
	 *
	 * @return string Plain text.
	 */
	public static function describe( array $result ): string {
		switch ( $result['status'] ) {
			case 'passed':
				$message = __( 'Verified. The checked copies match the checksums recorded when the backup was made.', 'backupease' );
				break;
			case 'failed':
				$failed = [];

				foreach ( $result['checks'] as $check ) {
					if ( 'failed' === $check['result'] ) {
						$failed[] = sprintf(
							/* translators: 1: Database or Files, 2: storage name, e.g. Local Server */
							__( '%1$s on %2$s', 'backupease' ),
							'db' === $check['file'] ? __( 'Database', 'backupease' ) : __( 'Files', 'backupease' ),
							self::location_label( $check['where'] )
						);
					}
				}

				$message = sprintf(
					/* translators: %s: list of failed copies, e.g. "Files on Local Server" */
					__( 'Verification failed: %s does not match its checksum. That copy is damaged or was changed after the backup.', 'backupease' ),
					implode( ', ', $failed )
				);
				break;
			case 'no_checksum':
				$message = __( 'No checksum was recorded for this backup, so it cannot be verified.', 'backupease' );
				break;
			default:
				$message = __( 'No copy could be checked. The storage could not be reached, or it does not report checksums (remote check not supported).', 'backupease' );
		}

		$unsupported = array_unique(
			array_column(
				array_filter(
					$result['checks'],
					static function ( array $check ): bool {
						return 'unsupported' === $check['result'] || 'error' === $check['result'];
					}
				),
				'where'
			)
		);

		if ( 'unchecked' !== $result['status'] && ! empty( $unsupported ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: storage names, e.g. Google Drive */
				__( 'Not checked on: %s.', 'backupease' ),
				implode( ', ', array_map( [ __CLASS__, 'location_label' ], $unsupported ) )
			);
		}

		return $message;
	}

	/**
	 * Human name of a storage location.
	 *
	 * @param string $slug Storage slug.
	 *
	 * @return string
	 */
	private static function location_label( string $slug ): string {
		$labels = [
			'local'       => __( 'Local Server', 'backupease' ),
			'googledrive' => __( 'Google Drive', 'backupease' ),
		];

		return $labels[ $slug ] ?? ucfirst( $slug );
	}
}
