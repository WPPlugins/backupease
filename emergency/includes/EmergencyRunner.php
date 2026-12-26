<?php
namespace BackupEase\Restore;

use BackupEase\Logger;
use WP_Error;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.RestrictedFunctions -- The emergency restore page runs when WordPress cannot load, so only plain PHP is available.

defined( 'ABSPATH' ) || exit;

/**
 * EmergencyRunner Class
 *
 * Runs a restore, its undo, and the choice between keeping and undoing it, for the
 * emergency restore page.
 *
 * It follows RestoreEngine step for step and shares its state file, its step lock and
 * the two classes that do the actual work, SqlImporter and FileRestorer. So the safety
 * of the normal restore carries over: the database is imported beside the live one and
 * swapped in with one RENAME TABLE, every replaced file is kept to put back, and a
 * failure at any point puts the site back the way it was.
 *
 * What differs is everything that needed WordPress. The browser drives each step
 * instead of a loopback request, the site's own options are read and written with
 * plain SQL, and maintenance mode is on for the length of the run, because the site
 * may be serving visitors from half restored files.
 */
final class EmergencyRunner {

	/**
	 * Value of the state's driver key for runs this page drives.
	 */
	public const DRIVER = 'emergency';

	/**
	 * Seconds after which a held step lock is treated as abandoned. Same as RestoreEngine.
	 */
	private const STEP_LOCK_TIMEOUT = 300;

	/**
	 * Seconds a run from WordPress may go without advancing before this page may stop it.
	 */
	private const STALE_AFTER = 900;

	/**
	 * Seconds a finished restore keeps its undo copy. Same as RestoreEngine.
	 */
	private const UNDO_LIFETIME = 86400;

	/**
	 * Backup statuses that mean a backup is running. Same as BackupEngine.
	 */
	private const BACKUP_RUNNING = [ 'initializing', 'dumping_database', 'zipping_files', 'uploading' ];

	/**
	 * Restore statuses that mean nothing is running.
	 */
	private const AT_REST = [ 'idle', 'complete', 'error' ];

	/**
	 * Options that belong to this server rather than to the backup. Same as RestoreEngine.
	 */
	private const PRESERVED_OPTIONS = [ 'backupease_dir_secret', 'backupease_settings', 'backupease_schedules', 'backupease_schedules_migrated' ];

	/**
	 * Backup file names the index may name. Anything else is never opened.
	 */
	private const FILE_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]*\.(sql|zip|tar\.gz|tgz|tar\.zst)$/';

	/**
	 * The site.
	 *
	 * @var EmergencySite
	 */
	private EmergencySite $site;

	/**
	 * Absolute path to the restore state file.
	 *
	 * @var string
	 */
	private string $state_file;

	/**
	 * Absolute path to the step lock.
	 *
	 * @var string
	 */
	private string $lock_file;

	/**
	 * When the current request must stop working.
	 *
	 * @var int
	 */
	private int $deadline = 0;

	/**
	 * Constructor.
	 *
	 * @param EmergencySite $site The site.
	 */
	public function __construct( EmergencySite $site ) {
		$this->site       = $site;
		$this->state_file = $site->staging_dir . '/restore-state.json';
		$this->lock_file  = $site->staging_dir . '/restore-step.lock';

		if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
			define( 'WPMU_PLUGIN_DIR', $this->get_mu_plugins_dir() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant WordPress itself defines, set the same way when WordPress is not loaded.
		}

		FileRestorer::use_site( $site->site_root, $this->get_skip_prefixes() );
	}

	/**
	 * The restore points that can be restored here, newest first.
	 *
	 * Every name comes from the index, is checked against a strict pattern and is only
	 * ever looked up inside the staging folder.
	 *
	 * @return array[]
	 */
	public function get_points(): array {
		$points = [];

		foreach ( (array) ( $this->site->index['points'] ?? [] ) as $point ) {
			if ( ! is_array( $point ) || (int) ( $point['id'] ?? 0 ) <= 0 ) {
				continue;
			}

			$db_path  = $this->resolve_file( (string) ( $point['db_file'] ?? '' ), 'sql' );
			$zip_path = $this->resolve_file( (string) ( $point['zip_file'] ?? '' ), 'zip' );

			if ( '' === $db_path && '' === $zip_path ) {
				continue;
			}

			$points[] = [
				'id'         => (int) $point['id'],
				'date'       => (string) ( $point['date'] ?? '' ),
				'label'      => (string) ( $point['label'] ?? '' ),
				'db_path'    => $db_path,
				'db_size'    => '' !== $db_path ? (int) filesize( $db_path ) : 0,
				'db_sha256'  => self::clean_hash( $point['db_sha256'] ?? '' ),
				'zip_path'   => $zip_path,
				'zip_size'   => '' !== $zip_path ? (int) filesize( $zip_path ) : 0,
				'zip_sha256' => self::clean_hash( $point['zip_sha256'] ?? '' ),
			];
		}

		return $points;
	}

	/**
	 * One restore point.
	 *
	 * @param int $backup_id Backup id.
	 *
	 * @return array|null
	 */
	public function find_point( int $backup_id ): ?array {
		foreach ( $this->get_points() as $point ) {
			if ( $point['id'] === $backup_id ) {
				return $point;
			}
		}

		return null;
	}

	/**
	 * Why a restore cannot start right now, or '' when it can.
	 *
	 * @return string
	 */
	public function get_blocker(): string {
		$backup = self::read_json( $this->site->staging_dir . '/backup-state.json' );

		if ( is_array( $backup ) && empty( $backup['cancelled'] ) && in_array( $backup['status'] ?? '', self::BACKUP_RUNNING, true ) ) {
			$last = (int) ( $backup['last_updated_at'] ?? 0 );

			if ( 0 === $last || time() - $last < 3600 ) {
				return __( 'A backup is running. Wait for it to finish before restoring.', 'backupease' );
			}
		}

		return '';
	}

	/**
	 * Whether a run started from WordPress is still in progress there.
	 *
	 * @return bool
	 */
	public function is_wordpress_run_active(): bool {
		$state = $this->get_state();

		return is_array( $state ) && ! $this->is_at_rest( $state ) && self::DRIVER !== ( $state['driver'] ?? '' ) && ! $this->is_stale( $state );
	}

	/**
	 * Whether a run started from WordPress stopped moving partway through.
	 *
	 * @return bool
	 */
	public function is_wordpress_run_stuck(): bool {
		$state = $this->get_state();

		return is_array( $state ) && ! $this->is_at_rest( $state ) && self::DRIVER !== ( $state['driver'] ?? '' ) && $this->is_stale( $state );
	}

	/**
	 * Begin a restore.
	 *
	 * @param int  $backup_id     Backup id.
	 * @param bool $include_db    Whether to restore the database.
	 * @param bool $include_files Whether to restore the files.
	 *
	 * @return array|WP_Error Public state.
	 */
	public function start( int $backup_id, bool $include_db, bool $include_files ) {
		$blocker = $this->get_blocker();

		if ( '' !== $blocker ) {
			return new WP_Error( 'busy', $blocker );
		}

		$current = $this->get_state();

		if ( is_array( $current ) && ! in_array( $current['status'] ?? '', [ 'idle', 'error' ], true ) ) {
			return new WP_Error( 'restore_running', __( 'A restore is already running. Wait for it to finish before starting another.', 'backupease' ) );
		}

		$point = $this->find_point( $backup_id );

		if ( null === $point ) {
			return new WP_Error( 'backup_not_found', __( 'That backup could not be found.', 'backupease' ) );
		}

		$include_db    = $include_db && '' !== $point['db_path'] && null !== $this->site->db;
		$include_files = $include_files && '' !== $point['zip_path'];

		if ( ! $include_db && ! $include_files ) {
			return new WP_Error( 'nothing_selected', __( 'Choose the database, the files, or both before starting a restore.', 'backupease' ) );
		}

		if ( $include_files && TarReader::is_tar_file( $point['zip_path'] ) ) {
			if ( ! TarReader::can_read( $point['zip_path'] ) ) {
				return new WP_Error( 'no_tar_support', __( 'This server cannot open this backup\'s archive format, so files cannot be restored here. The database can still be restored.', 'backupease' ) );
			}
		} elseif ( $include_files && ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip_support', __( 'This server cannot open zip files, so files cannot be restored here. The database can still be restored.', 'backupease' ) );
		}

		if ( ! $this->acquire_step_lock() ) {
			return new WP_Error( 'restore_running', __( 'A restore is already running. Wait for it to finish before starting another.', 'backupease' ) );
		}

		$this->clear_previous_run();

		$run_id  = bin2hex( random_bytes( 4 ) );
		$run_dir = $this->site->staging_dir . '/restore-' . $run_id;

		if ( ! wp_mkdir_p( $run_dir ) ) {
			$this->release_step_lock();

			return new WP_Error( 'workspace_failed', __( 'The restore could not create its working folder. Please check folder permissions.', 'backupease' ) );
		}

		$state = [
			'run_id'            => $run_id,
			'mode'              => 'restore',
			'status'            => 'preparing',
			'phase'             => __( 'Getting ready', 'backupease' ),
			'progress'          => 1,
			'backup_id'         => $backup_id,
			'backup_label'      => $point['label'],
			'backup_date'       => $point['date'],
			'include_db'        => $include_db,
			'include_files'     => $include_files,
			'db_file'           => $include_db ? $point['db_path'] : '',
			'zip_file'          => $include_files ? $point['zip_path'] : '',
			'hash_queue'        => array_values( array_filter( [ $include_db ? 'db' : '', $include_files ? 'zip' : '' ] ) ),
			'unpacked_file'     => '',
			'unpack_attempts'   => 0,
			'run_dir'           => $run_dir,
			'manifest_file'     => $run_dir . '/files.txt',
			'created_list'      => $run_dir . '/created.txt',
			'rollback_dir'      => $this->site->staging_dir . '/restore-rollback-' . $run_id,
			'temp_prefix'       => SqlImporter::TEMP_PREFIX,
			'old_prefix'        => SqlImporter::OLD_PREFIX,
			'source_prefix'     => '',
			'download_offset'   => 0,
			'download_total'    => 0,
			'sql_offset'        => 0,
			'sql_total'         => 0,
			'sql_statements'    => 0,
			'imported_tables'   => [],
			'restored_tables'   => [],
			'added_tables'      => [],
			'backup_url'        => '',
			'current_url'       => '',
			'backup_home'       => '',
			'current_home'      => '',
			'url_changed'       => false,
			'rewrite_cursor'    => [],
			'files_offset'      => 0,
			'files_total'       => 0,
			'files_done'        => 0,
			'files_started'     => false,
			'swapped'           => false,
			'undo_stage'        => '',
			'undo_offset'       => 0,
			'undo_manifest'     => $run_dir . '/rollback.txt',
			'undo_error'        => '',
			'preserved_options' => $this->capture_preserved_options(),
			'active_before'     => $this->read_active_plugins(),
			'report'            => [],
			'warnings'          => [],
			'started_at'        => time(),
			'error'             => '',
			'cancelled'         => false,
			'self_driven'       => false,
			'driver'            => self::DRIVER,
			'driver_key'        => '',
			'driver_rounds'     => 0,
			'maintenance_file'  => $this->get_maintenance_file(),
		];

		$this->save_state( $state );
		$this->set_maintenance( true );
		$this->release_step_lock();

		Logger::info( sprintf( 'Emergency restore started for backup #%d (database: %s, files: %s).', $backup_id, $include_db ? 'yes' : 'no', $include_files ? 'yes' : 'no' ) );

		return $this->get_public_state( $state );
	}

	/**
	 * Advance the run for as long as this request may work.
	 *
	 * @return array|WP_Error Public state afterwards.
	 */
	public function run(): array {
		$budget = self::get_budget();

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $budget + 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Disabled on some hosts; the budget keeps each request inside the default limit anyway.
		}

		ignore_user_abort( true );

		$this->deadline = time() + $budget;

		do {
			$result = $this->process_step();

			if ( in_array( $result['status'], self::AT_REST, true ) || ! empty( $result['busy'] ) ) {
				return $result;
			}
		} while ( time() < $this->deadline );

		return $result;
	}

	/**
	 * Ask the run to stop and put everything back at its next step.
	 *
	 * @return void
	 */
	public function cancel(): void {
		$state = $this->get_state();

		if ( ! is_array( $state ) || $this->is_at_rest( $state ) || 'undoing' === $state['status'] ) {
			return;
		}

		$state['cancelled'] = true;
		$this->save_state( $state );

		Logger::info( 'Emergency restore cancellation requested. It will stop and roll back at its next step.' );
	}

	/**
	 * Take over a run WordPress started and then stopped advancing.
	 *
	 * A restore is stopped and put back. An undo is carried on from here, because
	 * stopping an undo halfway would leave the site in neither state.
	 *
	 * @return void
	 */
	public function adopt_stuck_run(): void {
		if ( ! $this->is_wordpress_run_stuck() || ! $this->acquire_step_lock() ) {
			return;
		}

		$state = $this->get_state();

		$state['driver']           = self::DRIVER;
		$state['self_driven']      = false;
		$state['maintenance_file'] = $this->get_maintenance_file();

		if ( 'undoing' !== $state['status'] ) {
			$state['cancelled'] = true;
		}

		$this->save_state( $state );
		$this->set_maintenance( true );
		$this->release_step_lock();

		Logger::warning( 'Emergency restore took over a restore that had stopped advancing.' );
	}

	/**
	 * Start undoing a finished restore.
	 *
	 * Works on a restore finished from WordPress as well, since both leave the same
	 * state and the same undo data behind.
	 *
	 * @return array|WP_Error Public state.
	 */
	public function undo() {
		$state = $this->get_state();

		if ( ! is_array( $state ) || 'complete' !== $state['status'] || 'restore' !== ( $state['mode'] ?? '' ) ) {
			return new WP_Error( 'nothing_to_undo', __( 'There is no finished restore to undo.', 'backupease' ) );
		}

		if ( empty( $state['swapped'] ) && empty( $state['files_started'] ) ) {
			return new WP_Error( 'nothing_to_undo', __( 'There is nothing to undo for this restore.', 'backupease' ) );
		}

		if ( ! empty( $state['swapped'] ) && null === $this->site->db ) {
			return new WP_Error( 'no_database', __( 'The database cannot be reached, so the restore cannot be undone from here.', 'backupease' ) );
		}

		if ( empty( $state['undo_manifest'] ) ) {
			$state['undo_manifest'] = $state['run_dir'] . '/rollback.txt';
		}

		if ( ! wp_mkdir_p( dirname( $state['undo_manifest'] ) ) ) {
			return new WP_Error( 'workspace_failed', __( 'The undo could not create its working folder. Please check folder permissions.', 'backupease' ) );
		}

		$state['undo_stage']       = 'database';
		$state['undo_offset']      = 0;
		$state['undo_error']       = '';
		$state['error']            = '';
		$state['files_total']      = 0;
		$state['files_done']       = 0;
		$state['driver']           = self::DRIVER;
		$state['self_driven']      = false;
		$state['maintenance_file'] = $this->get_maintenance_file();

		$this->set_maintenance( true );

		Logger::info( 'Emergency restore: undo of the last restore started.' );

		return $this->advance( $state, 'undoing', __( 'Putting your site back', 'backupease' ), 1 );
	}

	/**
	 * Keep a finished restore and throw away the undo data.
	 *
	 * @return void
	 */
	public function keep(): void {
		$state = $this->get_state();

		if ( is_array( $state ) ) {
			if ( null !== $this->site->db ) {
				SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['old_prefix'] ?? SqlImporter::OLD_PREFIX ) );
			}

			FileRestorer::delete_directory( $state['rollback_dir'] ?? '' );
			$this->cleanup_run_dir( $state );
		}

		$this->clear_state();

		Logger::info( 'Emergency restore kept. The old copy has been cleared away.' );
	}

	/**
	 * Keep a restore nobody decided about within a day, as the normal restore does.
	 *
	 * WordPress clears its own after a day with a cron event. A run finished here has
	 * no cron event, so the next visit to this page does it instead.
	 *
	 * @return bool True when an old restore was kept.
	 */
	public function expire_old_restore(): bool {
		$state = $this->get_state();

		if ( ! is_array( $state ) || 'complete' !== $state['status'] || self::DRIVER !== ( $state['driver'] ?? '' ) ) {
			return false;
		}

		$completed = (int) ( $state['completed_at'] ?? 0 );

		if ( $completed <= 0 || time() - $completed < self::UNDO_LIFETIME ) {
			return false;
		}

		$this->keep();

		return true;
	}

	/**
	 * Forget a run that stopped with an error. Its clean up already happened.
	 *
	 * @return void
	 */
	public function dismiss_error(): void {
		$state = $this->get_state();

		if ( is_array( $state ) && 'error' === $state['status'] ) {
			$this->clear_state();
		}
	}

	/**
	 * Advance the run by one step, under the step lock.
	 *
	 * @return array Public state after the step. 'busy' is set when another request holds the lock.
	 */
	public function process_step(): array {
		$state = $this->get_state();

		if ( ! is_array( $state ) ) {
			return [
				'status'   => 'idle',
				'phase'    => '',
				'progress' => 0,
				'error'    => '',
			];
		}

		if ( $this->is_at_rest( $state ) || self::DRIVER !== ( $state['driver'] ?? '' ) ) {
			return $this->get_public_state( $state );
		}

		if ( ! $this->acquire_step_lock() ) {
			return $this->get_public_state( $state ) + [ 'busy' => true ];
		}

		$state = $this->get_state() ?? $state;

		if ( $this->is_at_rest( $state ) ) {
			$this->release_step_lock();

			return $this->get_public_state( $state );
		}

		$this->set_maintenance( true );

		try {
			if ( ! empty( $state['cancelled'] ) && 'undoing' !== $state['status'] ) {
				$result = $this->fail( $state, __( 'Restore cancelled. Your site was put back the way it was.', 'backupease' ) );
			} else {
				$result = $this->run_step( $state );
			}
		} catch ( \Throwable $e ) {
			$state = $this->get_state() ?? $state;

			if ( 'undoing' === $state['status'] ) {
				$result = $this->stop_undo( $state, $e->getMessage() );
			} else {
				$result = $this->fail( $state, $e->getMessage() );
			}
		}

		$this->release_step_lock();

		return $result;
	}

	/**
	 * The run's state, cut down to what the page shows.
	 *
	 * @param array $state State.
	 *
	 * @return array
	 */
	public function get_public_state( array $state ): array {
		return [
			'status'       => (string) $state['status'],
			'mode'         => (string) ( $state['mode'] ?? 'restore' ),
			'driver'       => (string) ( $state['driver'] ?? '' ),
			'phase'        => (string) ( $state['phase'] ?? '' ),
			'progress'     => min( 100, max( 0, (int) ( $state['progress'] ?? 0 ) ) ),
			'error'        => (string) ( $state['error'] ?? '' ),
			'backup_id'    => (int) ( $state['backup_id'] ?? 0 ),
			'backup_label' => (string) ( $state['backup_label'] ?? '' ),
			'backup_date'  => (string) ( $state['backup_date'] ?? '' ),
			'files_done'   => (int) ( $state['files_done'] ?? 0 ),
			'files_total'  => (int) ( $state['files_total'] ?? 0 ),
			'warnings'     => array_map( 'strval', (array) ( $state['warnings'] ?? [] ) ),
			'undo_error'   => (string) ( $state['undo_error'] ?? '' ),
			'cancelled'    => ! empty( $state['cancelled'] ),
			'can_undo'     => 'complete' === $state['status']
				&& 'restore' === ( $state['mode'] ?? '' )
				&& ( ! empty( $state['swapped'] ) || ! empty( $state['files_started'] ) ),
		];
	}

	/**
	 * Read the restore state.
	 *
	 * @return array|null
	 */
	public function get_state(): ?array {
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			clearstatcache( true, $this->state_file );

			if ( ! is_file( $this->state_file ) ) {
				return null;
			}

			$handle = fopen( $this->state_file, 'rb' );

			if ( false === $handle ) {
				return null;
			}

			$locked = flock( $handle, LOCK_SH );
			$json   = stream_get_contents( $handle );

			if ( $locked ) {
				flock( $handle, LOCK_UN );
			}

			fclose( $handle );

			$state = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;

			if ( is_array( $state ) && isset( $state['status'] ) ) {
				return $state;
			}
		}

		return null;
	}

	/**
	 * Write the restore state, keeping a cancel request another request made.
	 *
	 * @param array $state State.
	 *
	 * @return bool
	 */
	private function save_state( array $state ): bool {
		$existing = $this->get_state();

		if ( empty( $state['cancelled'] ) && is_array( $existing ) && ! empty( $existing['cancelled'] ) ) {
			$state['cancelled'] = true;
		}

		$state['last_updated_at'] = time();

		$json = json_encode( $state, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress.

		if ( false === $json ) {
			return false;
		}

		return false !== file_put_contents( $this->state_file, $json, LOCK_EX );
	}

	/**
	 * Delete the state file.
	 *
	 * @return void
	 */
	private function clear_state(): void {
		if ( is_file( $this->state_file ) ) {
			unlink( $this->state_file );
		}
	}

	/**
	 * Dispatch one step.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function run_step( array $state ): array {
		switch ( $state['status'] ) {
			case 'preparing':
				return $this->step_prepare( $state );

			case 'importing_db':
				return $this->step_import_db( $state );

			case 'checking':
				return $this->step_check( $state );

			case 'restoring_files':
				return $this->step_restore_files( $state );

			case 'swapping':
				return $this->step_swap( $state );

			case 'finalizing':
				return $this->step_finalize( $state );

			case 'undoing':
				return $this->step_undo( $state );
		}

		return $this->fail( $state, __( 'The restore reached a step it does not recognise and was stopped.', 'backupease' ) );
	}

	/**
	 * Check one backup file against the checksum taken when it was made.
	 *
	 * One file per step, because a large archive can take a while to read.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function step_prepare( array $state ): array {
		$queue = (array) ( $state['hash_queue'] ?? [] );

		if ( empty( $queue ) ) {
			return $this->advance_to_work( $state );
		}

		$type  = (string) array_shift( $queue );
		$point = $this->find_point( (int) $state['backup_id'] );
		$path  = 'db' === $type ? (string) $state['db_file'] : (string) $state['zip_file'];

		if ( null === $point || $path !== $point[ $type . '_path' ] ) {
			return $this->fail( $state, __( 'That backup could not be found.', 'backupease' ) );
		}

		$expected = $point[ $type . '_sha256' ];

		if ( '' === $expected ) {
			$state['warnings'][] = 'db' === $type
				? __( 'The database file of this backup has no checksum, so it could not be checked before restoring.', 'backupease' )
				: __( 'The files archive of this backup has no checksum, so it could not be checked before restoring.', 'backupease' );
		} else {
			$actual = hash_file( 'sha256', $path );

			if ( false === $actual || ! hash_equals( $expected, $actual ) ) {
				return $this->fail(
					$state,
					'db' === $type
						? __( 'The database file of this backup has changed since the backup was made, so it was not restored. Nothing on your site was changed.', 'backupease' )
						: __( 'The files archive of this backup has changed since the backup was made, so it was not restored. Nothing on your site was changed.', 'backupease' )
				);
			}
		}

		$state['hash_queue'] = $queue;
		$state['progress']   = empty( $queue ) ? 12 : 8;
		$state['phase']      = __( 'Checking the backup', 'backupease' );
		$this->save_state( $state );

		return $this->get_public_state( $state );
	}

	/**
	 * Move on to the first phase that does real work.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function advance_to_work( array $state ): array {
		if ( $state['include_db'] ) {
			$importer            = new SqlImporter( $state['db_file'], $state['temp_prefix'] );
			$state['sql_total']  = $importer->get_size();
			$state['sql_offset'] = 0;

			SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ) );

			return $this->advance( $state, 'importing_db', __( 'Reading the database backup', 'backupease' ), 15 );
		}

		return $this->start_file_phase( $state );
	}

	/**
	 * Import one batch of the dump into the temporary tables.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function step_import_db( array $state ): array {
		$importer = new SqlImporter( $state['db_file'], $state['temp_prefix'] );
		$result   = $importer->import_batch( (int) $state['sql_offset'], $this->deadline );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $state, $result->get_error_message() );
		}

		$state['sql_offset']      = $result['offset'];
		$state['sql_statements'] += $result['statements'];
		$state['imported_tables'] = array_values( array_unique( array_merge( $state['imported_tables'], $result['tables'] ) ) );
		$state['foreign_keys']    = array_replace( (array) ( $state['foreign_keys'] ?? [] ), $result['foreign_keys'] );

		if ( ! empty( $result['warnings'] ) ) {
			$state['warnings'] = array_slice( array_merge( $state['warnings'], $result['warnings'] ), 0, 20 );
		}

		if ( ! $result['done'] ) {
			$total             = max( 1, (int) $state['sql_total'] );
			$state['progress'] = 15 + (int) round( ( $state['sql_offset'] / $total ) * 40 );
			$state['phase']    = __( 'Reading the database backup', 'backupease' );
			$this->save_state( $state );

			return $this->get_public_state( $state );
		}

		Logger::info( sprintf( 'Emergency restore: imported %d statement(s) into %d temporary table(s).', (int) $state['sql_statements'], count( $state['imported_tables'] ) ) );

		return $this->advance( $state, 'checking', __( 'Checking the backup', 'backupease' ), 56 );
	}

	/**
	 * Check the imported data before anything on the live site is touched.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function step_check( array $state ): array {
		$state['source_prefix'] = SqlImporter::detect_source_prefix( $state['imported_tables'] );
		$inspection             = SqlImporter::inspect_import( $state['imported_tables'], $state['source_prefix'], $state['temp_prefix'] );

		if ( ! $inspection['usable'] ) {
			if ( empty( $state['imported_tables'] ) ) {
				return $this->fail( $state, __( 'This backup contains no database tables, so there was nothing to restore. Nothing on your site was changed.', 'backupease' ) );
			}

			if ( ! empty( $inspection['missing'] ) ) {
				return $this->fail(
					$state,
					sprintf(
						/* translators: %s: comma-separated list of database table names */
						__( 'This backup holds only some of the tables WordPress itself needs, so putting it back would leave your site with mismatched data. These are missing: %s. Nothing on your site was changed.', 'backupease' ),
						implode( ', ', $inspection['missing'] )
					)
				);
			}

			return $this->fail( $state, __( 'The settings table in this backup is empty, so your site would not be able to load after restoring it. Nothing on your site was changed.', 'backupease' ) );
		}

		$state['report'] = [
			'tables'   => count( $state['imported_tables'] ),
			'options'  => $inspection['rows'],
			'site_url' => $inspection['site_url'],
			'prefix'   => $state['source_prefix'],
			'partial'  => $inspection['partial'],
		];

		$backup_url   = untrailingslashit( (string) $inspection['site_url'] );
		$backup_home  = untrailingslashit( (string) $inspection['home_url'] );
		$current_url  = untrailingslashit( $this->get_current_address( 'siteurl' ) );
		$current_home = untrailingslashit( $this->get_current_address( 'home' ) );

		$url_changed  = '' !== $backup_url && '' !== $current_url && $backup_url !== $current_url;
		$home_changed = '' !== $backup_home && '' !== $current_home && $backup_home !== $current_home;

		if ( $url_changed || $home_changed ) {
			return $this->fail(
				$state,
				sprintf(
					/* translators: 1: address the backup was taken from, 2: address of this site */
					__( 'This backup was taken from %1$s and this site is at %2$s. The emergency restore only puts a backup back on the site it came from. Nothing on your site was changed.', 'backupease' ),
					$url_changed ? $backup_url : $backup_home,
					$url_changed ? $current_url : $current_home
				)
			);
		}

		if ( $state['include_files'] ) {
			return $this->start_file_phase( $state );
		}

		return $this->advance( $state, 'swapping', __( 'Putting the database back', 'backupease' ), 90 );
	}

	/**
	 * Build the list of files to restore and move into the file phase.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function start_file_phase( array $state ): array {
		if ( ! $state['include_files'] ) {
			return $this->advance( $state, 'swapping', __( 'Putting the database back', 'backupease' ), 90 );
		}

		$source = (string) $state['zip_file'];

		if ( TarReader::needs_unpacking( $source ) ) {
			$unpacked = $state['run_dir'] . '/files.tar';

			if ( (int) ( $state['unpack_attempts'] ?? 0 ) >= 2 ) {
				return $this->fail( $state, __( 'The backup archive could not be unpacked in the time this server allows. Nothing on your site was changed.', 'backupease' ) );
			}

			$state['unpack_attempts'] = (int) ( $state['unpack_attempts'] ?? 0 ) + 1;
			$this->save_state( $state );

			$result = TarReader::unpack( $source, $unpacked );

			if ( is_wp_error( $result ) ) {
				return $this->fail( $state, $result->get_error_message() );
			}

			$state['unpacked_file'] = $unpacked;
			$source                = $unpacked;
		}

		$total = FileRestorer::build_manifest( $source, $state['manifest_file'] );

		if ( is_wp_error( $total ) ) {
			return $this->fail( $state, $total->get_error_message() );
		}

		if ( ! wp_mkdir_p( $state['rollback_dir'] ) ) {
			return $this->fail( $state, __( 'The restore could not create the folder it needs to undo file changes, so it stopped before changing anything.', 'backupease' ) );
		}

		$state['files_total']  = $total;
		$state['files_offset'] = 0;
		$state['files_done']   = 0;

		return $this->advance( $state, 'restoring_files', __( 'Restoring your files', 'backupease' ), 60 );
	}

	/**
	 * Restore one batch of files.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function step_restore_files( array $state ): array {
		$state['files_started'] = true;
		$this->save_state( $state );

		$result = FileRestorer::restore_batch(
			'' !== (string) ( $state['unpacked_file'] ?? '' ) ? $state['unpacked_file'] : $state['zip_file'],
			$state['manifest_file'],
			(int) $state['files_offset'],
			$state['rollback_dir'],
			$state['created_list'],
			$this->deadline
		);

		if ( is_wp_error( $result ) ) {
			return $this->fail( $state, $result->get_error_message() );
		}

		$state['files_offset'] = $result['offset'];
		$state['files_done']  += $result['files'];

		if ( ! empty( $result['warnings'] ) ) {
			$state['warnings'] = array_slice( array_merge( $state['warnings'], $result['warnings'] ), 0, 20 );
		}

		if ( ! $result['done'] ) {
			$total             = max( 1, (int) $state['files_total'] );
			$state['progress'] = 60 + (int) round( ( min( $state['files_done'], $total ) / $total ) * 28 );
			$state['phase']    = __( 'Restoring your files', 'backupease' );
			$this->save_state( $state );

			return $this->get_public_state( $state );
		}

		Logger::info( sprintf( 'Emergency restore: restored %d file(s).', (int) $state['files_done'] ) );

		if ( '' !== (string) ( $state['unpacked_file'] ?? '' ) ) {
			wp_delete_file( $state['unpacked_file'] );
			$state['unpacked_file'] = '';
		}

		if ( ! $state['include_db'] ) {
			return $this->advance( $state, 'finalizing', __( 'Finishing up', 'backupease' ), 95 );
		}

		return $this->advance( $state, 'swapping', __( 'Putting the database back', 'backupease' ), 90 );
	}

	/**
	 * Swap the imported tables in, in one atomic statement.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function step_swap( array $state ): array {
		$result = SqlImporter::swap_tables( $state['imported_tables'], $state['source_prefix'], $state['temp_prefix'], $state['old_prefix'] );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $state, $result->get_error_message() );
		}

		$state['restored_tables'] = $result['restored'];
		$state['added_tables']    = $result['added'];
		$state['swapped']         = true;
		$this->save_state( $state );
		SqlImporter::add_foreign_keys( (array) ( $state['foreign_keys'] ?? [] ), $state['source_prefix'], $result['restored'] );

		Logger::info( sprintf( 'Emergency restore: swapped in %d table(s). The previous tables are kept under the %s prefix.', count( $result['restored'] ), $state['old_prefix'] ) );

		return $this->advance( $state, 'finalizing', __( 'Finishing up', 'backupease' ), 95 );
	}

	/**
	 * Put back what belongs to this site rather than to the backup, and finish.
	 *
	 * The same work as RestoreEngine's finalize step, written in SQL. The cache flush
	 * it does cannot happen here; the page tells the person when a persistent object
	 * cache is installed.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function step_finalize( array $state ): array {
		if ( ! empty( $state['swapped'] ) ) {
			$preserved = (array) $state['preserved_options'];

			$preserved['backupease_dir_secret'] = $this->site->secret;

			foreach ( $preserved as $name => $value ) {
				$this->write_option( (string) $name, (string) $value );
			}

			$this->keep_backupease_active( $state );
			SqlImporter::reconcile_prefix_rows( $state['source_prefix'] );

			$this->site->db->query( $this->site->db->prepare( 'DELETE FROM `' . $this->site->db->escape( $this->site->db->options ) . '` WHERE option_name = %s', 'rewrite_rules' ) );
		}

		if ( null !== $this->site->db ) {
			SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ) );
		}

		$this->set_maintenance( false );

		$state['status']       = 'complete';
		$state['phase']        = __( 'Restore finished', 'backupease' );
		$state['progress']     = 100;
		$state['completed_at'] = time();
		$this->save_state( $state );

		Logger::info( sprintf( 'Emergency restore of backup #%d finished.', (int) $state['backup_id'] ) );

		return $this->get_public_state( $state );
	}

	/**
	 * Stop the run and put the site back the way it was.
	 *
	 * @param array  $state   State.
	 * @param string $message Message for the person.
	 *
	 * @return array Public state.
	 */
	private function fail( array $state, string $message ): array {
		if ( 'undoing' === $state['status'] ) {
			return $this->stop_undo( $state, $message );
		}

		Logger::error( 'Emergency restore failed: ' . $message );

		if ( ! empty( $state['swapped'] ) && null !== $this->site->db ) {
			$undone = SqlImporter::unswap_tables( (array) $state['restored_tables'], $state['old_prefix'], (array) ( $state['added_tables'] ?? [] ) );

			if ( is_wp_error( $undone ) ) {
				Logger::error( 'Emergency restore rollback could not put the previous database back: ' . $undone->get_error_message() );
			} else {
				$state['swapped'] = false;
			}
		}

		if ( null !== $this->site->db ) {
			SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ?? SqlImporter::TEMP_PREFIX ) );
		}

		if ( ! empty( $state['files_started'] ) ) {
			$state['failure']       = $message;
			$state['undo_manifest'] = $state['run_dir'] . '/rollback.txt';
			$state['undo_stage']    = 'created';
			$state['undo_offset']   = 0;
			$state['undo_error']    = '';
			$state['files_total']   = 0;
			$state['files_done']    = 0;

			wp_mkdir_p( $state['run_dir'] );

			return $this->advance( $state, 'undoing', __( 'Removing the files the restore added', 'backupease' ), 10 );
		}

		$this->cleanup_run_dir( $state );

		RestoreGuard::remove();
		$this->set_maintenance( false );

		return $this->end_failed_run( $state, $message );
	}

	/**
	 * Leave a failed run at rest with its error.
	 *
	 * @param array  $state   State.
	 * @param string $message Message for the person.
	 *
	 * @return array Public state.
	 */
	private function end_failed_run( array $state, string $message ): array {
		$state['status']   = 'error';
		$state['error']    = $message;
		$state['phase']    = __( 'Restore stopped', 'backupease' );
		$state['progress'] = 100;
		$this->save_state( $state );

		return $this->get_public_state( $state );
	}

	/**
	 * Advance the undo by one stage or one batch.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function step_undo( array $state ): array {
		switch ( $state['undo_stage'] ?? 'database' ) {
			case 'database':
				if ( ! empty( $state['swapped'] ) ) {
					$undone = SqlImporter::unswap_tables( (array) $state['restored_tables'], $state['old_prefix'], (array) ( $state['added_tables'] ?? [] ) );

					if ( is_wp_error( $undone ) ) {
						return $this->stop_undo( $state, $undone->get_error_message() );
					}

					$state['swapped'] = false;
				}

				if ( empty( $state['files_started'] ) ) {
					return $this->finish_undo( $state );
				}

				$state['undo_stage']  = 'created';
				$state['undo_offset'] = 0;

				return $this->advance( $state, 'undoing', __( 'Removing the files the restore added', 'backupease' ), 10 );

			case 'created':
				$result = FileRestorer::remove_created_batch( $state['created_list'], (int) $state['undo_offset'], $this->deadline );

				$state['undo_offset'] = $result['offset'];

				if ( ! $result['done'] ) {
					$state['phase'] = __( 'Removing the files the restore added', 'backupease' );
					$this->save_state( $state );

					return $this->get_public_state( $state );
				}

				$state['undo_stage']  = 'files';
				$state['undo_offset'] = 0;
				$state['files_total'] = FileRestorer::build_rollback_manifest( $state['rollback_dir'], $state['undo_manifest'] );
				$state['files_done']  = 0;
				$state['undo_failed'] = 0;

				return $this->advance( $state, 'undoing', __( 'Putting your old files back', 'backupease' ), 20 );

			case 'files':
				$result = FileRestorer::roll_back_batch( $state['rollback_dir'], $state['undo_manifest'], (int) $state['undo_offset'], $this->deadline );

				$state['undo_offset'] = $result['offset'];
				$state['files_done'] += $result['restored'];
				$state['undo_failed'] = (int) ( $state['undo_failed'] ?? 0 ) + (int) $result['failed'];

				if ( ! $result['done'] ) {
					$total             = max( 1, (int) $state['files_total'] );
					$state['progress'] = 20 + (int) round( ( min( $state['files_done'], $total ) / $total ) * 75 );
					$state['phase']    = __( 'Putting your old files back', 'backupease' );
					$this->save_state( $state );

					return $this->get_public_state( $state );
				}
		}

		return $this->finish_undo( $state );
	}

	/**
	 * Clear away the undo data once everything is back.
	 *
	 * @param array $state State.
	 *
	 * @return array Public state.
	 */
	private function finish_undo( array $state ): array {
		$left_behind = 0;
		$kept_dir    = '';

		if ( ! empty( $state['files_started'] ) ) {
			$left_behind = (int) ( $state['undo_failed'] ?? 0 );

			FileRestorer::finish_roll_back( $state['rollback_dir'], $state['created_list'], $state['undo_manifest'], $left_behind > 0 );

			if ( $left_behind > 0 ) {
				$kept_dir              = (string) $state['rollback_dir'];
				$state['rollback_dir'] = '';
			}
		}

		RestoreGuard::remove();
		$this->cleanup_run_dir( $state );
		$this->set_maintenance( false );

		if ( '' !== $kept_dir ) {
			Logger::error( sprintf( 'Emergency undo finished with %d file(s) that could not be put back. Their old copies are kept in %s.', $left_behind, $kept_dir ) );

			/* translators: 1: number of files, 2: folder path */
			$notice = sprintf( __( 'Some of your old files (%1$d) could not be put back. Their copies were kept in %2$s so you can copy them over by hand.', 'backupease' ), $left_behind, $kept_dir );

			return $this->end_failed_run( $state, empty( $state['failure'] ) ? $notice : trim( $state['failure'] . ' ' . $notice ) );
		}

		if ( ! empty( $state['failure'] ) ) {
			Logger::info( sprintf( 'Emergency restore rolled back. %d file(s) put back.', (int) $state['files_done'] ) );

			return $this->end_failed_run( $state, (string) $state['failure'] );
		}

		$this->clear_state();

		Logger::info( sprintf( 'Emergency restore undone. %d file(s) put back. The site is back to how it was before the restore.', (int) $state['files_done'] ) );

		$state['status']   = 'idle';
		$state['phase']    = __( 'Your site is back to how it was before the restore.', 'backupease' );
		$state['progress'] = 100;

		return $this->get_public_state( $state );
	}

	/**
	 * Stop an undo that cannot go on, leaving its data in place to try again.
	 *
	 * @param array  $state   State.
	 * @param string $message Message for the person.
	 *
	 * @return array Public state.
	 */
	private function stop_undo( array $state, string $message ): array {
		Logger::error( 'Emergency undo stopped: ' . $message );

		$this->set_maintenance( false );

		if ( ! empty( $state['failure'] ) ) {
			RestoreGuard::remove();
			$state['undo_error'] = $message;

			return $this->end_failed_run( $state, (string) $state['failure'] );
		}

		$state['status']       = 'complete';
		$state['phase']        = __( 'Restore finished', 'backupease' );
		$state['progress']     = 100;
		$state['undo_error']   = $message;
		$state['completed_at'] = time();
		$this->save_state( $state );

		return $this->get_public_state( $state );
	}

	/**
	 * Move the run to its next status.
	 *
	 * @param array  $state    State.
	 * @param string $status   Next status.
	 * @param string $phase    Message for the person.
	 * @param int    $progress Percentage.
	 *
	 * @return array Public state.
	 */
	private function advance( array $state, string $status, string $phase, int $progress ): array {
		$state['status']   = $status;
		$state['phase']    = $phase;
		$state['progress'] = $progress;
		$this->save_state( $state );

		return $this->get_public_state( $state );
	}

	/**
	 * Clear the leftovers of an earlier run before a new one starts.
	 *
	 * Only ever called with no run in progress: start() refuses otherwise.
	 *
	 * @return void
	 */
	private function clear_previous_run(): void {
		$state = $this->get_state();

		if ( null !== $this->site->db ) {
			SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ?? SqlImporter::TEMP_PREFIX ) );
			SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['old_prefix'] ?? SqlImporter::OLD_PREFIX ) );
		}

		if ( is_array( $state ) ) {
			FileRestorer::delete_directory( $state['rollback_dir'] ?? '' );
			$this->cleanup_run_dir( $state );
		}

		$this->clear_state();
	}

	/**
	 * Remove a run's working files.
	 *
	 * @param array $state State.
	 *
	 * @return void
	 */
	private function cleanup_run_dir( array $state ): void {
		if ( ! empty( $state['run_dir'] ) ) {
			FileRestorer::delete_directory( $state['run_dir'] );
		}
	}

	/**
	 * Whether a run has finished, one way or the other.
	 *
	 * @param array $state State.
	 *
	 * @return bool
	 */
	private function is_at_rest( array $state ): bool {
		return in_array( $state['status'] ?? 'idle', self::AT_REST, true );
	}

	/**
	 * Whether a run has gone too long without a step to still be alive.
	 *
	 * @param array $state State.
	 *
	 * @return bool
	 */
	private function is_stale( array $state ): bool {
		$last = (int) ( $state['last_updated_at'] ?? 0 );

		return $last > 0 && time() - $last > self::STALE_AFTER;
	}

	/**
	 * Path prefixes the restore never writes to, relative to the site root.
	 *
	 * Built from the paths found on disk rather than from WordPress, but the same
	 * list FileRestorer builds for the normal restore: BackupEase itself, its working
	 * folder and the restore guard. WordPress's own .maintenance file is added for an
	 * install in a subfolder, where it is not the one at the archive's root.
	 *
	 * @return string[]
	 */
	private function get_skip_prefixes(): array {
		$skip = [
			$this->relative( $this->site->plugin_dir ),
			$this->relative( dirname( $this->site->plugin_dir ) . '/backupease-pro/' ),
			$this->relative( $this->site->uploads_dir . '/backupease-' ),
			$this->relative( $this->site->content_dir . 'uploads/backupease-' ),
			$this->relative( $this->get_mu_plugins_dir() . '/backupease-restore-guard.php' ),
			$this->relative( $this->site->wp_root . '.maintenance' ),
		];

		return array_values( array_filter( array_unique( $skip ) ) );
	}

	/**
	 * A path relative to the site root, or '' when it is not inside it.
	 *
	 * @param string $path Absolute path.
	 *
	 * @return string
	 */
	private function relative( string $path ): string {
		$path = str_replace( '\\', '/', $path );

		if ( 0 !== strpos( $path, $this->site->site_root ) ) {
			return '';
		}

		return substr( $path, strlen( $this->site->site_root ) );
	}

	/**
	 * The must-use plugins folder.
	 *
	 * @return string
	 */
	private function get_mu_plugins_dir(): string {
		return isset( $this->site->config['WPMU_PLUGIN_DIR'] ) && '' !== (string) $this->site->config['WPMU_PLUGIN_DIR']
			? rtrim( (string) $this->site->config['WPMU_PLUGIN_DIR'], '/' )
			: $this->site->content_dir . 'mu-plugins';
	}

	/**
	 * Absolute path to WordPress's maintenance file.
	 *
	 * @return string
	 */
	private function get_maintenance_file(): string {
		return $this->site->wp_root . '.maintenance';
	}

	/**
	 * Turn WordPress's maintenance mode on or off.
	 *
	 * WordPress stops honouring the file ten minutes after the time written into it,
	 * so a run abandoned partway does not keep the site down for good. Each step
	 * writes it again, which keeps it current while the run is moving.
	 *
	 * @param bool $on Whether to turn it on.
	 *
	 * @return void
	 */
	private function set_maintenance( bool $on ): void {
		$file = $this->get_maintenance_file();

		if ( $on ) {
			file_put_contents( $file, '<?php $upgrading = ' . time() . '; ?>' );

			return;
		}

		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}

	/**
	 * Raw values of the options this server keeps across a restore.
	 *
	 * Kept as stored, serialized or not, and written back the same way, so nothing
	 * is unserialized here.
	 *
	 * @return array Option name to raw value.
	 */
	private function capture_preserved_options(): array {
		$captured = [];

		foreach ( self::PRESERVED_OPTIONS as $name ) {
			$value = $this->site->get_option( $name );

			if ( null !== $value ) {
				$captured[ $name ] = $value;
			}
		}

		return $captured;
	}

	/**
	 * Write an option's raw value, adding the row when it is missing.
	 *
	 * @param string $name  Option name.
	 * @param string $value Raw value.
	 *
	 * @return void
	 */
	private function write_option( string $name, string $value ): void {
		$db = $this->site->db;

		$db->query(
			$db->prepare(
				'INSERT INTO `' . $db->escape( $db->options ) . "` (option_name, option_value, autoload) VALUES (%s, %s, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				$name,
				$value
			)
		);
	}

	/**
	 * The active plugins list as stored.
	 *
	 * @return string[]
	 */
	private function read_active_plugins(): array {
		$raw = $this->site->get_option( 'active_plugins' );

		if ( null === $raw ) {
			return [];
		}

		$value = @unserialize( $raw, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Reads WordPress's own stored array; objects are refused.

		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : [];
	}

	/**
	 * Make sure BackupEase is still active after the restored options are in place.
	 *
	 * The copy this page runs from is always kept active as well, so the choice
	 * between keeping and undoing the restore can also be made from inside WordPress.
	 *
	 * @param array $state State, holding the plugin list from before the restore.
	 *
	 * @return void
	 */
	private function keep_backupease_active( array $state ): void {
		$active = $this->read_active_plugins();
		$wanted = [ basename( rtrim( $this->site->plugin_dir, '/' ) ) . '/backupease.php' ];

		foreach ( (array) ( $state['active_before'] ?? [] ) as $plugin ) {
			if ( is_string( $plugin ) && 0 === strpos( $plugin, 'backupease' ) ) {
				$wanted[] = $plugin;
			}
		}

		$missing = array_diff( array_unique( $wanted ), $active );

		if ( empty( $missing ) ) {
			return;
		}

		$this->write_option( 'active_plugins', serialize( array_values( array_merge( $active, $missing ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Same format WordPress stores the option in.
	}

	/**
	 * The site's address as it is now, before any restore changes it.
	 *
	 * Read from the database when it can be, otherwise from the restore points index,
	 * which WordPress wrote while the site still worked.
	 *
	 * @param string $name 'siteurl' or 'home'.
	 *
	 * @return string
	 */
	private function get_current_address( string $name ): string {
		$value = $this->site->get_option( $name );

		if ( null !== $value && '' !== $value ) {
			return $value;
		}

		return (string) ( $this->site->index['site'][ $name ] ?? '' );
	}

	/**
	 * A backup file named by the index, inside the staging folder, or ''.
	 *
	 * @param string $name      File name from the index.
	 * @param string $extension Extension it must have.
	 *
	 * @return string Absolute path, or ''.
	 */
	private function resolve_file( string $name, string $extension ): string {
		$allowed = 'zip' === $extension ? [ 'zip', 'tar.gz', 'tgz', 'tar.zst' ] : [ $extension ];

		if ( 1 !== preg_match( self::FILE_NAME_PATTERN, $name, $match ) || ! in_array( strtolower( $match[1] ), $allowed, true ) ) {
			return '';
		}

		$path = $this->site->staging_dir . '/' . $name;

		return is_file( $path ) ? $path : '';
	}

	/**
	 * A checksum from the index, or '' when it is not one.
	 *
	 * @param mixed $hash Value.
	 *
	 * @return string
	 */
	private static function clean_hash( $hash ): string {
		$hash = strtolower( (string) $hash );

		return 1 === preg_match( '/^[a-f0-9]{64}$/', $hash ) ? $hash : '';
	}

	/**
	 * Decode a JSON file.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return array|null
	 */
	private static function read_json( string $file ): ?array {
		if ( ! is_file( $file ) ) {
			return null;
		}

		$json  = file_get_contents( $file );
		$value = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $value ) ? $value : null;
	}

	/**
	 * Seconds one request may spend working.
	 *
	 * Ten seconds under the server's limit, and never more than twenty, so a step
	 * finishes well before the server or a proxy in front of it gives up.
	 *
	 * @return int
	 */
	private static function get_budget(): int {
		$limit = (int) ini_get( 'max_execution_time' );

		if ( $limit <= 0 ) {
			return 20;
		}

		return max( 5, min( 20, $limit - 10 ) );
	}

	/**
	 * Take the step lock RestoreEngine uses, so two tabs, or a tab and WordPress,
	 * never work on the run at once.
	 *
	 * @return bool
	 */
	private function acquire_step_lock(): bool {
		clearstatcache( true, $this->lock_file );

		if ( file_exists( $this->lock_file ) ) {
			if ( time() - (int) filemtime( $this->lock_file ) < self::STEP_LOCK_TIMEOUT ) {
				return false;
			}

			Logger::warning( 'Restore step lock was abandoned and has been cleared.' );
			unlink( $this->lock_file );
		}

		$handle = @fopen( $this->lock_file, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 'x' fails when another request holds the lock, which is the answer, not an error.

		if ( false === $handle ) {
			return false;
		}

		fwrite( $handle, (string) time() );
		fclose( $handle );

		return true;
	}

	/**
	 * Release the step lock.
	 *
	 * @return void
	 */
	private function release_step_lock(): void {
		if ( file_exists( $this->lock_file ) ) {
			unlink( $this->lock_file );
		}
	}
}
