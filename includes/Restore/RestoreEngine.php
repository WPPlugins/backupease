<?php
namespace BackupEase\Restore;

use BackupEase\BackupEngine;
use BackupEase\FileHandler;
use BackupEase\Logger;
use BackupEase\Msg;
use BackupEase\Paths;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * RestoreEngine Class
 *
 * Puts a site back to the state a backup captured, in small resumable steps that
 * survive a PHP timeout on shared hosting.
 *
 * The order the work happens in is what keeps a half-finished restore harmless:
 *
 * 1. The database is imported into a separate set of temporary tables. The live site
 *    is still reading its own tables the whole time, so a failure here changes nothing.
 * 2. The imported data is checked before it is trusted.
 * 3. Files are written, with everything they replace moved into a rollback folder.
 * 4. The database is swapped in with a single RENAME TABLE, which MySQL applies
 *    atomically. The old tables are renamed aside rather than dropped, so they are
 *    still there to go back to.
 *
 * If anything fails after step 3 has started, the engine puts the files back and the
 * database swap either never happened or is reversed. What the user is left with is
 * the site they had before they pressed the button.
 *
 * @package BackupEase
 */
final class RestoreEngine {

	/**
	 * State fields that hold a message for the admin. The failure waiting for an undo to finish
	 * is one of them, because it is copied into the error once the undo ends.
	 *
	 * @var string[]
	 */
	const MESSAGE_FIELDS = [ 'phase', 'error', 'message', 'undo_error', 'failure' ];

	const STATE_IDLE            = 'idle';
	const STATE_PREPARING       = 'preparing';
	const STATE_DOWNLOADING     = 'downloading';
	const STATE_IMPORTING_DB    = 'importing_db';
	const STATE_CHECKING        = 'checking';
	const STATE_REWRITING_URLS  = 'rewriting_urls';
	const STATE_RESTORING_FILES = 'restoring_files';
	const STATE_SWAPPING        = 'swapping';
	const STATE_FINALIZING      = 'finalizing';
	const STATE_UNDOING         = 'undoing';
	const STATE_COMPLETE        = 'complete';
	const STATE_ERROR           = 'error';

	/**
	 * Stages the undo works through, in order.
	 */
	const UNDO_STAGE_DATABASE = 'database';
	const UNDO_STAGE_CREATED  = 'created';
	const UNDO_STAGE_FILES    = 'files';

	/**
	 * Runs that put the backup back on the site.
	 */
	const MODE_RESTORE = 'restore';

	/**
	 * Runs that only import and inspect the backup, then throw the import away.
	 */
	const MODE_VERIFY = 'verify';

	/**
	 * WP-Cron hook that advances a run the loopback request failed to advance.
	 */
	const DRIVER_HOOK = 'backupease_advance_restore';

	/**
	 * AJAX action the loopback request calls.
	 */
	const DRIVER_ACTION = 'backupease_drive_restore';

	/**
	 * WP-Cron hook that clears an unconfirmed restore's undo data.
	 */
	const CLEANUP_HOOK = 'backupease_cleanup_restore';

	/**
	 * Hard stop on how many times a run may be handed on before it is given up on.
	 */
	const DRIVER_MAX_ROUNDS = 2000;

	/**
	 * Seconds after which a held step lock is treated as abandoned.
	 */
	const STEP_LOCK_TIMEOUT = 300;

	/**
	 * Hours the undo data is kept before it is cleaned up automatically.
	 */
	const UNDO_LIFETIME_HOURS = 24;

	/**
	 * Value of the state's driver key for runs the emergency restore page drives.
	 * Same as EmergencyRunner::DRIVER.
	 */
	const EMERGENCY_DRIVER = 'emergency';

	/**
	 * Seconds an emergency run may go without a step before WordPress takes it over.
	 */
	const EMERGENCY_STALE_AFTER = 900;

	/**
	 * Singleton instance.
	 *
	 * @var RestoreEngine|null
	 */
	private static ?RestoreEngine $instance = null;

	/**
	 * Absolute path to the staging directory.
	 *
	 * @var string
	 */
	private string $staging_dir;

	/**
	 * Absolute path to the restore state file.
	 *
	 * @var string
	 */
	private string $state_file;

	/**
	 * Absolute path to the step lock file.
	 *
	 * @var string
	 */
	private string $lock_file;

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->staging_dir = wp_normalize_path( Paths::get_staging_dir() );
		$this->state_file  = $this->staging_dir . '/restore-state.json';
		$this->lock_file   = $this->staging_dir . '/restore-step.lock';
	}

	/**
	 * Singleton accessor.
	 *
	 * @return RestoreEngine
	 */
	public static function get_instance(): RestoreEngine {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Whether a restore is in progress right now.
	 *
	 * @return bool True while a run is between preparing and finalizing.
	 */
	public static function is_restore_running(): bool {
		$state = self::get_instance()->get_state();

		if ( ! is_array( $state ) || ! empty( $state['cancelled'] ) ) {
			return false;
		}

		return ! in_array( $state['status'] ?? self::STATE_IDLE, [ self::STATE_IDLE, self::STATE_COMPLETE, self::STATE_ERROR ], true );
	}

	/**
	 * Begin a restore or a verification run.
	 *
	 * @param int    $backup_id     Backup post ID.
	 * @param string $mode          Either MODE_RESTORE or MODE_VERIFY.
	 * @param bool   $include_db    Whether to restore the database.
	 * @param bool   $include_files Whether to restore the files.
	 *
	 * @return array|WP_Error Start confirmation.
	 */
	public function start( int $backup_id, string $mode = self::MODE_RESTORE, bool $include_db = true, bool $include_files = true ) {
		if ( self::is_restore_running() ) {
			return new WP_Error( 'restore_running', __( 'A restore is already running. Wait for it to finish before starting another.', 'backupease' ) );
		}

		if ( BackupEngine::is_backup_running() ) {
			return new WP_Error( 'backup_running', __( 'A backup is running. Wait for it to finish before restoring.', 'backupease' ) );
		}

		$backup = RestorePoints::get( $backup_id );

		if ( null === $backup ) {
			return new WP_Error( 'backup_not_found', __( 'That backup could not be found.', 'backupease' ) );
		}

		if ( self::MODE_VERIFY === $mode ) {
			$include_db    = RestorePoints::has_copy( $backup, 'db' );
			$include_files = ! $include_db;
		}

		if ( ! $include_db && ! $include_files ) {
			return new WP_Error( 'nothing_selected', __( 'Choose the database, the files, or both before starting a restore.', 'backupease' ) );
		}

		if ( $include_files && TarReader::is_tar_file( (string) $backup['zip_file'] ) ) {
			if ( ! TarReader::can_read( (string) $backup['zip_file'] ) ) {
				return new WP_Error( 'no_tar_support', __( 'This server cannot open this backup\'s archive format, so files cannot be restored here. The database can still be restored.', 'backupease' ) );
			}
		} elseif ( $include_files && ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip_support', __( 'This server cannot open zip files, so files cannot be restored here. The database can still be restored.', 'backupease' ) );
		}

		$this->clear_previous_run();

		$run_id  = wp_generate_password( 8, false, false );
		$run_dir = $this->staging_dir . '/restore-' . $run_id;

		if ( ! wp_mkdir_p( $run_dir ) ) {
			return new WP_Error( 'workspace_failed', __( 'The restore could not create its working folder. Please check folder permissions.', 'backupease' ) );
		}

		$state = [
			'run_id'            => $run_id,
			'mode'              => $mode,
			'status'            => self::STATE_PREPARING,
			'phase'             => Msg::t( static fn() => __( 'Getting ready', 'backupease' ) ),
			'progress'          => 1,
			'backup_id'         => $backup_id,
			'backup_label'      => $backup['label'],
			'backup_date'       => $backup['completed_at'],
			'include_db'        => $include_db,
			'include_files'     => $include_files,
			'db_file'           => '',
			'zip_file'          => '',
			'unpacked_file'     => '',
			'unpack_attempts'   => 0,
			'run_dir'           => $run_dir,
			'manifest_file'     => $run_dir . '/files.txt',
			'created_list'      => $run_dir . '/created.txt',
			'rollback_dir'      => $this->staging_dir . '/restore-rollback-' . $run_id,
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
			'active_before'     => (array) get_option( 'active_plugins', [] ),
			'report'            => [],
			'warnings'          => [],
			'started_at'        => time(),
			'error'             => '',
			'cancelled'         => false,
			'self_driven'       => false,
			'driver_key'        => '',
			'driver_rounds'     => 0,
		];

		$this->save_state( $state );

		Logger::info( sprintf( 'Restore started for backup #%d (mode: %s, database: %s, files: %s).', $backup_id, $mode, $include_db ? 'yes' : 'no', $include_files ? 'yes' : 'no' ) );

		$state['self_driven']   = true;
		$state['driver_key']    = wp_generate_password( 32, false, false );
		$state['driver_rounds'] = 0;
		$this->save_state( $state );

		$this->schedule_driver_watchdog();

		if ( ! $this->spawn_driver( $state ) ) {
			Logger::warning( 'Loopback request to advance the restore could not be sent. Falling back to WP-Cron to advance it.' );
		}

		return [
			'message' => self::MODE_VERIFY === $mode
				? __( 'Checking this backup', 'backupease' )
				: __( 'Restore started', 'backupease' ),
			'state'   => $this->get_public_state( $state ),
		];
	}

	/**
	 * Advance the run by one step.
	 *
	 * Guarded by a lock file so the loopback driver, the cron watchdog and a browser
	 * poll can never work on the same run at the same time.
	 *
	 * @return array|WP_Error Public state after the step.
	 */
	public function process_step() {
		$state = $this->get_state();

		if ( ! is_array( $state ) ) {
			return new WP_Error( 'no_restore', __( 'There is no restore running.', 'backupease' ) );
		}

		if ( in_array( $state['status'], [ self::STATE_COMPLETE, self::STATE_ERROR, self::STATE_IDLE ], true ) ) {
			return $this->get_public_state( $state );
		}

		if ( self::is_emergency_run( $state ) ) {
			if ( ! $this->is_emergency_run_abandoned( $state ) ) {
				return $this->get_public_state( $state );
			}

			Logger::warning( 'A restore started from the emergency restore page stopped advancing. WordPress has taken it over.' );

			$state['driver'] = '';

			if ( self::STATE_UNDOING !== $state['status'] ) {
				$this->save_state( $state );

				return $this->fail( $state, Msg::t( static fn() => __( 'Restore cancelled. Your site was put back the way it was.', 'backupease' ) ) );
			}

			$state['self_driven']   = true;
			$state['driver_rounds'] = 0;

			if ( empty( $state['driver_key'] ) ) {
				$state['driver_key'] = wp_generate_password( 32, false, false );
			}

			$this->save_state( $state );
			$this->schedule_driver_watchdog();
		}

		if ( ! empty( $state['cancelled'] ) && self::STATE_UNDOING !== $state['status'] ) {
			return $this->fail( $state, Msg::t( static fn() => __( 'Restore cancelled. Your site was put back the way it was.', 'backupease' ) ) );
		}

		if ( ! $this->acquire_step_lock() ) {
			return $this->get_public_state( $state );
		}

		$fresh = $this->get_state();

		if ( ! is_array( $fresh ) ) {
			$this->release_step_lock();

			return new WP_Error( 'no_restore', __( 'There is no restore running.', 'backupease' ) );
		}

		$state = $fresh;

		if ( in_array( $state['status'], [ self::STATE_COMPLETE, self::STATE_ERROR, self::STATE_IDLE ], true ) ) {
			$this->release_step_lock();

			return $this->get_public_state( $state );
		}

		if ( ! empty( $state['cancelled'] ) && self::STATE_UNDOING !== $state['status'] ) {
			$this->release_step_lock();

			return $this->fail( $state, Msg::t( static fn() => __( 'Restore cancelled. Your site was put back the way it was.', 'backupease' ) ) );
		}

		try {
			$result = $this->run_step( $state );
		} catch ( \Throwable $e ) {
			$this->release_step_lock();
			$state = $this->get_state() ?? $state;

			if ( self::STATE_UNDOING === $state['status'] ) {
				return $this->stop_undo( $state, $e->getMessage() );
			}

			return $this->fail( $state, $e->getMessage() );
		}

		$this->release_step_lock();

		return $result;
	}

	/**
	 * Dispatch one step based on the current status.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function run_step( array $state ): array {
		switch ( $state['status'] ) {
			case self::STATE_PREPARING:
				return $this->step_prepare( $state );

			case self::STATE_DOWNLOADING:
				return $this->step_download( $state );

			case self::STATE_IMPORTING_DB:
				return $this->step_import_db( $state );

			case self::STATE_CHECKING:
				return $this->step_check( $state );

			case self::STATE_REWRITING_URLS:
				return $this->step_rewrite_urls( $state );

			case self::STATE_RESTORING_FILES:
				return $this->step_restore_files( $state );

			case self::STATE_SWAPPING:
				return $this->step_swap( $state );

			case self::STATE_FINALIZING:
				return $this->step_finalize( $state );

			case self::STATE_UNDOING:
				return $this->step_undo( $state );
		}

		return $this->fail( $state, Msg::t( static fn() => __( 'The restore reached a step it does not recognise and was stopped.', 'backupease' ) ) );
	}

	/**
	 * Work out which files this run needs and where they have to come from.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function step_prepare( array $state ): array {
		$backup = RestorePoints::get( (int) $state['backup_id'] );

		if ( null === $backup ) {
			return $this->fail( $state, Msg::t( static fn() => __( 'That backup could not be found.', 'backupease' ) ) );
		}

		if ( $state['include_db'] && ! RestorePoints::has_copy( $backup, 'db' ) ) {
			return $this->fail( $state, Msg::t( static fn() => __( 'The database file for this backup is not available, so the database cannot be restored.', 'backupease' ) ) );
		}

		if ( $state['include_files'] && ! RestorePoints::has_copy( $backup, 'zip' ) ) {
			return $this->fail( $state, Msg::t( static fn() => __( 'The files archive for this backup is not available, so the files cannot be restored.', 'backupease' ) ) );
		}

		$state['db_file']  = $state['include_db'] && $backup['db_exists'] ? $backup['db_file'] : '';
		$state['zip_file'] = $state['include_files'] && $backup['zip_exists'] ? $backup['zip_file'] : '';

		$needs_download = ( $state['include_db'] && '' === $state['db_file'] ) || ( $state['include_files'] && '' === $state['zip_file'] );

		if ( $needs_download ) {
			return $this->advance( $state, self::STATE_DOWNLOADING, Msg::t( static fn() => __( 'Downloading the backup', 'backupease' ) ), 5 );
		}

		return $this->advance_to_work( $state );
	}

	/**
	 * Pull part of one missing backup file down from its storage destination.
	 *
	 * A large archive arrives across several rounds, so the step returns as soon as its
	 * slice is spent and the driver calls it again from where it stopped.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function step_download( array $state ): array {
		$backup = RestorePoints::get( (int) $state['backup_id'] );

		if ( null === $backup ) {
			return $this->fail( $state, Msg::t( static fn() => __( 'That backup could not be found.', 'backupease' ) ) );
		}

		if ( $state['include_db'] && '' === $state['db_file'] ) {
			$type = 'db';
		} elseif ( $state['include_files'] && '' === $state['zip_file'] ) {
			$type = 'zip';
		} else {
			return $this->advance_to_work( $state );
		}

		$result = RestorePoints::download_slice( $backup, $type, (int) ( $state['download_offset'] ?? 0 ), $this->get_deadline() );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $state, $result->get_error_message() );
		}

		$state['download_offset'] = (int) $result['offset'];
		$state['download_total']  = (int) $result['total'];

		if ( true === $result['done'] ) {
			$state[ 'db' === $type ? 'db_file' : 'zip_file' ] = $result['path'];
			$state['download_offset']                         = 0;
			$state['download_total']                          = 0;
		} elseif ( $state['download_total'] > 0 ) {
			$state['progress'] = 5 + (int) round( ( $state['download_offset'] / $state['download_total'] ) * 9 );
		}

		$this->save_state( $state );

		return $this->get_public_state( $state );
	}

	/**
	 * Move on from preparing or downloading to the first phase that does real work.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function advance_to_work( array $state ): array {
		if ( $state['include_db'] ) {
			$importer            = new SqlImporter( $state['db_file'], $state['temp_prefix'] );
			$state['sql_total']  = $importer->get_size();
			$state['sql_offset'] = 0;

			SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ) );

			return $this->advance( $state, self::STATE_IMPORTING_DB, Msg::t( static fn() => __( 'Reading the database backup', 'backupease' ) ), 15 );
		}

		return $this->start_file_phase( $state );
	}

	/**
	 * Import one batch of the database dump into the temporary tables.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function step_import_db( array $state ): array {
		$importer = new SqlImporter( $state['db_file'], $state['temp_prefix'] );
		$result   = $importer->import_batch( (int) $state['sql_offset'], $this->get_deadline() );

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
			$state['phase']    = Msg::t( static fn() => __( 'Reading the database backup', 'backupease' ) );
			$this->save_state( $state );

			return $this->get_public_state( $state );
		}

		Logger::info( sprintf( 'Restore: imported %d statement(s) into %d temporary table(s).', (int) $state['sql_statements'], count( $state['imported_tables'] ) ) );

		return $this->advance( $state, self::STATE_CHECKING, Msg::t( static fn() => __( 'Checking the backup', 'backupease' ) ), 56 );
	}

	/**
	 * Check the imported data before anything on the live site is touched.
	 *
	 * This is the only point at which the address the backup was taken from is
	 * knowable, because it is recorded in the dump and nowhere else. Checking it here,
	 * after the import but before the swap, costs the user nothing if it does not match.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function step_check( array $state ): array {
		$state['source_prefix'] = SqlImporter::detect_source_prefix( $state['imported_tables'] );
		$inspection             = SqlImporter::inspect_import( $state['imported_tables'], $state['source_prefix'], $state['temp_prefix'] );

		if ( ! $inspection['usable'] ) {
			if ( empty( $state['imported_tables'] ) ) {
				return $this->fail(
					$state,
					Msg::t( static fn() => __( 'This backup contains no database tables, so there was nothing to restore. Nothing on your site was changed.', 'backupease' ) )
				);
			}

			if ( ! empty( $inspection['missing'] ) ) {
				return $this->fail(
					$state,
					Msg::t(
						/* translators: %s: comma-separated list of database table names */
						static fn() => __( 'This backup holds only some of the tables WordPress itself needs, so putting it back would leave your site with mismatched data. These are missing: %s. Nothing on your site was changed.', 'backupease' ),
						implode( ', ', $inspection['missing'] )
					)
				);
			}

			return $this->fail(
				$state,
				Msg::t( static fn() => __( 'The settings table in this backup is empty, so your site would not be able to load after restoring it. Nothing on your site was changed.', 'backupease' ) )
			);
		}

		$state['report'] = [
			'tables'   => count( $state['imported_tables'] ),
			'options'  => $inspection['rows'],
			'site_url' => $inspection['site_url'],
			'prefix'   => $state['source_prefix'],
			'partial'  => $inspection['partial'],
		];

		if ( self::MODE_VERIFY === $state['mode'] ) {
			return $this->advance( $state, self::STATE_FINALIZING, Msg::t( static fn() => __( 'Finishing the check', 'backupease' ) ), 95 );
		}

		$backup_url   = untrailingslashit( $inspection['site_url'] );
		$current_url  = untrailingslashit( (string) get_option( 'siteurl' ) );
		$backup_home  = untrailingslashit( (string) ( $inspection['home_url'] ?? '' ) );
		$current_home = untrailingslashit( (string) get_option( 'home' ) );

		$url_changed  = '' !== $backup_url && $backup_url !== $current_url;
		$home_changed = '' !== $backup_home && $backup_home !== $current_home;

		if ( $url_changed || $home_changed ) {
			$shown_backup  = $url_changed ? $backup_url : $backup_home;
			$shown_current = $url_changed ? $current_url : $current_home;

			/**
			 * Filters whether a backup from a different address may be restored here.
			 *
			 * Restoring a backup onto a different address needs every stored URL rewritten,
			 * including the ones inside serialized data. A handler that returns true must
			 * also answer `backupease_restore_rewrite_urls`, which is where the rewriting
			 * itself happens. The free plugin restores a site onto itself only.
			 *
			 * @param bool   $allowed     Whether to allow the restore.
			 * @param string $backup_url  Address the backup was taken from.
			 * @param string $current_url Address of this site.
			 */
			$allowed = apply_filters( 'backupease_restore_allow_url_change', false, $shown_backup, $shown_current );

			if ( ! $allowed ) {
				return $this->fail(
					$state,
					Msg::t(
						/* translators: 1: address the backup was taken from, 2: address of this site */
						static fn() => __( 'This backup was taken from %1$s and this site is at %2$s. Moving a backup to a different address needs BackupEase Pro 2.1 or newer, which rewrites every address stored inside the backup as it restores. Nothing on your site was changed.', 'backupease' ),
						$shown_backup,
						$shown_current
					)
				);
			}

			$state['backup_url']     = $backup_url;
			$state['current_url']    = $current_url;
			$state['backup_home']    = $backup_home;
			$state['current_home']   = $current_home;
			$state['url_changed']    = true;
			$state['rewrite_cursor'] = [];

			return $this->advance( $state, self::STATE_REWRITING_URLS, Msg::t( static fn() => __( 'Updating the addresses saved in the backup', 'backupease' ) ), 56 );
		}

		if ( $state['include_files'] ) {
			return $this->start_file_phase( $state );
		}

		return $this->advance( $state, self::STATE_SWAPPING, Msg::t( static fn() => __( 'Putting the database back', 'backupease' ) ), 90 );
	}

	/**
	 * Rewrite one batch of the addresses stored in the imported tables.
	 *
	 * The work itself belongs to whoever answered `backupease_restore_allow_url_change`,
	 * so this step only carries the cursor between rounds and decides when the phase
	 * is over. It runs against the temporary tables, before the swap, so a rewrite that
	 * cannot finish leaves the live site untouched.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function step_rewrite_urls( array $state ): array {
		/**
		 * Filters the rewriting of every address stored in the imported tables.
		 *
		 * Called once per step until the handler reports it is done, so the work can be
		 * spread over as many requests as it needs. Everything is passed in one array
		 * rather than as separate arguments, so a handler registered with the wrong
		 * argument count cannot silently receive an empty value.
		 *
		 * The handler must return an array holding `cursor` (any value it wants handed
		 * back on the next round), `done` (whether the rewrite is finished), `progress`
		 * (0-100 through this phase) and `changed` (how many stored addresses it has
		 * rewritten so far), or a WP_Error to stop the restore.
		 *
		 * Both of a site's addresses are passed, because an installation living in a
		 * subdirectory keeps a site address that ends in the subdirectory and a home
		 * address that does not, and leaving either one behind breaks the site.
		 *
		 * @param array|WP_Error|null $result  Null until a handler takes this over.
		 * @param array               $context Prefix, all four addresses, cursor and deadline.
		 */
		$result = apply_filters(
			'backupease_restore_rewrite_urls',
			null,
			[
				'prefix'       => $state['temp_prefix'],
				'backup_url'   => (string) $state['backup_url'],
				'current_url'  => (string) $state['current_url'],
				'backup_home'  => (string) $state['backup_home'],
				'current_home' => (string) $state['current_home'],
				'cursor'       => (array) $state['rewrite_cursor'],
				'deadline'     => $this->get_deadline(),
			]
		);

		if ( is_wp_error( $result ) ) {
			return $this->fail( $state, $result->get_error_message() );
		}

		if ( ! is_array( $result ) ) {
			return $this->fail(
				$state,
				Msg::t( static fn() => __( 'The addresses saved in this backup could not be updated, so the restore stopped without changing anything on your site.', 'backupease' ) )
			);
		}

		$state['rewrite_cursor'] = (array) ( $result['cursor'] ?? [] );

		if ( empty( $result['done'] ) ) {
			$share             = max( 0, min( 100, (int) ( $result['progress'] ?? 0 ) ) );
			$state['progress'] = 56 + (int) round( $share * 0.04 );
			$state['phase']    = Msg::t( static fn() => __( 'Updating the addresses saved in the backup', 'backupease' ) );
			$this->save_state( $state );

			return $this->get_public_state( $state );
		}

		$state['report']['urls_changed'] = (int) ( $result['changed'] ?? 0 );
		$this->save_state( $state );

		Logger::info( sprintf(
			'Restore: rewrote %d stored address(es) in the backup, from %s to %s.',
			(int) $state['report']['urls_changed'],
			$state['backup_url'],
			$state['current_url']
		) );

		if ( $state['include_files'] ) {
			return $this->start_file_phase( $state );
		}

		return $this->advance( $state, self::STATE_SWAPPING, Msg::t( static fn() => __( 'Putting the database back', 'backupease' ) ), 90 );
	}

	/**
	 * Build the list of files to restore and move into the file phase.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function start_file_phase( array $state ): array {
		if ( ! $state['include_files'] ) {
			return $this->advance( $state, self::STATE_SWAPPING, Msg::t( static fn() => __( 'Putting the database back', 'backupease' ) ), 90 );
		}

		$source = (string) $state['zip_file'];

		if ( TarReader::needs_unpacking( $source ) ) {
			$unpacked = $state['run_dir'] . '/files.tar';

			if ( (int) ( $state['unpack_attempts'] ?? 0 ) >= 2 ) {
				return $this->fail( $state, Msg::t( static fn() => __( 'The backup archive could not be unpacked in the time this server allows. Nothing on your site was changed.', 'backupease' ) ) );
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

		if ( self::MODE_VERIFY === $state['mode'] ) {
			$state['report'] = [ 'files' => $total ];

			return $this->advance( $state, self::STATE_FINALIZING, Msg::t( static fn() => __( 'Finishing the check', 'backupease' ) ), 95 );
		}

		if ( ! wp_mkdir_p( $state['rollback_dir'] ) ) {
			return $this->fail( $state, Msg::t( static fn() => __( 'The restore could not create the folder it needs to undo file changes, so it stopped before changing anything.', 'backupease' ) ) );
		}

		RestoreGuard::install();

		$state['files_total']  = $total;
		$state['files_offset'] = 0;
		$state['files_done']   = 0;

		return $this->advance( $state, self::STATE_RESTORING_FILES, Msg::t( static fn() => __( 'Restoring your files', 'backupease' ) ), 60 );
	}

	/**
	 * Restore one batch of files.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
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
			$this->get_deadline()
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
			$state['phase']    = Msg::t( static fn() => __( 'Restoring your files', 'backupease' ) );
			$this->save_state( $state );

			return $this->get_public_state( $state );
		}

		Logger::info( sprintf( 'Restore: restored %d file(s).', (int) $state['files_done'] ) );

		if ( '' !== (string) ( $state['unpacked_file'] ?? '' ) ) {
			wp_delete_file( $state['unpacked_file'] );
			$state['unpacked_file'] = '';
		}

		if ( ! $state['include_db'] ) {
			return $this->advance( $state, self::STATE_FINALIZING, Msg::t( static fn() => __( 'Finishing up', 'backupease' ) ), 95 );
		}

		return $this->advance( $state, self::STATE_SWAPPING, Msg::t( static fn() => __( 'Putting the database back', 'backupease' ) ), 90 );
	}

	/**
	 * Swap the imported tables in, in one atomic statement.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function step_swap( array $state ): array {
		$result = SqlImporter::swap_tables(
			$state['imported_tables'],
			$state['source_prefix'],
			$state['temp_prefix'],
			$state['old_prefix']
		);

		if ( is_wp_error( $result ) ) {
			return $this->fail( $state, $result->get_error_message() );
		}

		$state['restored_tables'] = $result['restored'];
		$state['added_tables']    = $result['added'];
		$state['swapped']         = true;
		$this->save_state( $state );
		SqlImporter::add_foreign_keys( (array) ( $state['foreign_keys'] ?? [] ), $state['source_prefix'], $result['restored'] );

		Logger::info( sprintf( 'Restore: swapped in %d table(s). The previous tables are kept under the %s prefix.', count( $result['restored'] ), $state['old_prefix'] ) );

		return $this->advance( $state, self::STATE_FINALIZING, Msg::t( static fn() => __( 'Finishing up', 'backupease' ) ), 95 );
	}

	/**
	 * Put back everything that belongs to this site rather than to the backup.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function step_finalize( array $state ): array {
		RestoreGuard::remove();

		if ( self::MODE_VERIFY === $state['mode'] ) {
			SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ) );
			$this->cleanup_run_dir( $state );

			$state['status']   = self::STATE_COMPLETE;
			$state['phase']    = Msg::t( static fn() => __( 'This backup can be restored', 'backupease' ) );
			$state['progress'] = 100;
			$this->save_state( $state );

			Logger::info( sprintf( 'Backup #%d checked successfully.', (int) $state['backup_id'] ) );

			return $this->get_public_state( $state );
		}

		if ( ! empty( $state['swapped'] ) ) {
			wp_cache_flush();

			$this->restore_preserved_options( $state );
			$this->keep_backupease_active( $state );
			SqlImporter::reconcile_prefix_rows( $state['source_prefix'] );
			$this->preserve_current_session();

			delete_option( 'rewrite_rules' );
			wp_cache_flush();

			if ( ! empty( $state['url_changed'] ) ) {
				$this->clear_generated_caches();
			}
		}

		SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ) );
		$this->schedule_undo_cleanup();

		$state['status']       = self::STATE_COMPLETE;
		$state['phase']        = Msg::t( static fn() => __( 'Restore finished', 'backupease' ) );
		$state['progress']     = 100;
		$state['completed_at'] = time();
		$this->save_state( $state );

		Logger::info( sprintf( 'Restore of backup #%d finished.', (int) $state['backup_id'] ) );

		return $this->get_public_state( $state );
	}

	/**
	 * Stop a run and put the site back the way it was.
	 *
	 * @param array  $state   Current state.
	 * @param string $message Message to show the user.
	 *
	 * @return array Public state after the failure.
	 */
	private function fail( array $state, string $message ): array {
		if ( self::STATE_UNDOING === $state['status'] ) {
			return $this->stop_undo( $state, $message );
		}

		Logger::error( 'Restore failed: ' . $message );

		if ( ! empty( $state['swapped'] ) ) {
			$undone = SqlImporter::unswap_tables( $state['restored_tables'], $state['old_prefix'], (array) ( $state['added_tables'] ?? [] ) );

			if ( is_wp_error( $undone ) ) {
				Logger::error( 'Restore rollback could not put the previous database back: ' . $undone->get_error_message() );
			} else {
				$state['swapped'] = false;
				wp_cache_flush();
			}
		}

		SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ) );

		if ( ! empty( $state['files_started'] ) ) {
			return $this->roll_back_failed_run( $state, $message );
		}

		$this->cleanup_run_dir( $state );

		RestoreGuard::remove();
		self::remove_maintenance_file( $state );

		return $this->end_failed_run( $state, $message );
	}

	/**
	 * Leave a failed run at rest with its error.
	 *
	 * @param array  $state   Current state.
	 * @param string $message Message to show the user.
	 *
	 * @return array Public state.
	 */
	private function end_failed_run( array $state, string $message ): array {
		$state['status']   = self::STATE_ERROR;
		$state['error']    = $message;
		$state['phase']    = Msg::t( static fn() => __( 'Restore stopped', 'backupease' ) );
		$state['progress'] = 100;
		$this->save_state( $state );

		return $this->get_public_state( $state );
	}

	/**
	 * Hand a failed run whose files were already touched to the undo.
	 *
	 * The guard and the maintenance file stay until the undo has put the files back.
	 *
	 * @param array  $state   Current state.
	 * @param string $message Message to show the user once the files are back.
	 *
	 * @return array Public state after the hand over.
	 */
	private function roll_back_failed_run( array $state, string $message ): array {
		$state['failure']       = $message;
		$state['undo_manifest'] = $state['run_dir'] . '/rollback.txt';
		$state['undo_stage']    = self::UNDO_STAGE_CREATED;
		$state['undo_offset']   = 0;
		$state['undo_error']    = '';
		$state['files_total']   = 0;
		$state['files_done']    = 0;
		$state['driver_rounds'] = 0;
		$state['self_driven']   = true;

		if ( empty( $state['driver_key'] ) ) {
			$state['driver_key'] = wp_generate_password( 32, false, false );
		}

		wp_mkdir_p( $state['run_dir'] );

		$public = $this->advance( $state, self::STATE_UNDOING, Msg::t( static fn() => __( 'Removing the files the restore added', 'backupease' ) ), 10 );

		$this->schedule_driver_watchdog();

		return $public;
	}

	/**
	 * Ask a running restore to stop at its next checkpoint.
	 *
	 * @return array Confirmation message.
	 */
	public function cancel(): array {
		$state = $this->get_state();

		if ( ! is_array( $state ) ) {
			return [ 'message' => __( 'There is no restore to cancel.', 'backupease' ) ];
		}

		$state['cancelled'] = true;
		$this->save_state( $state );

		Logger::info( 'Restore cancellation requested. It will stop and roll back at its next checkpoint.' );

		return [ 'message' => __( 'Stopping the restore and putting your site back.', 'backupease' ) ];
	}

	/**
	 * Start undoing a finished restore.
	 *
	 * A restore of any size replaces tens of thousands of files, and putting them all
	 * back takes far longer than a single request is allowed to run. So the undo is a
	 * run in its own right: this only moves the state into the undoing status and hands
	 * it to the same loopback driver and cron watchdog that carry a restore, which then
	 * work through it a time-budgeted batch at a time.
	 *
	 * @return array|WP_Error Start confirmation.
	 */
	public function undo() {
		$state = $this->get_state();

		if ( ! is_array( $state ) || self::STATE_COMPLETE !== $state['status'] || self::MODE_RESTORE !== $state['mode'] ) {
			return new WP_Error( 'nothing_to_undo', __( 'There is no finished restore to undo.', 'backupease' ) );
		}

		if ( empty( $state['swapped'] ) && empty( $state['files_started'] ) ) {
			return new WP_Error( 'nothing_to_undo', __( 'There is nothing to undo for this restore.', 'backupease' ) );
		}

		if ( empty( $state['undo_manifest'] ) ) {
			$state['undo_manifest'] = $state['run_dir'] . '/rollback.txt';
		}

		if ( ! wp_mkdir_p( dirname( $state['undo_manifest'] ) ) ) {
			return new WP_Error( 'workspace_failed', __( 'The undo could not create its working folder. Please check folder permissions.', 'backupease' ) );
		}

		wp_clear_scheduled_hook( self::CLEANUP_HOOK );

		if ( ! empty( $state['files_started'] ) ) {
			RestoreGuard::install();
		}

		$state['undo_stage']    = self::UNDO_STAGE_DATABASE;
		$state['undo_offset']   = 0;
		$state['undo_error']    = '';
		$state['error']         = '';
		$state['files_total']   = 0;
		$state['files_done']    = 0;
		$state['driver_rounds'] = 0;
		$state['self_driven']   = true;
		$state['driver']        = '';

		if ( empty( $state['driver_key'] ) ) {
			$state['driver_key'] = wp_generate_password( 32, false, false );
		}

		$public = $this->advance( $state, self::STATE_UNDOING, Msg::t( static fn() => __( 'Putting your site back', 'backupease' ) ), 1 );

		Logger::info( 'Undo of the last restore started.' );

		$this->schedule_driver_watchdog();

		if ( ! $this->spawn_driver( $state ) ) {
			Logger::warning( 'Loopback request to advance the undo could not be sent. Falling back to WP-Cron to advance it.' );
		}

		return [
			'message' => __( 'Putting your site back the way it was before the restore.', 'backupease' ),
			'state'   => $public,
		];
	}

	/**
	 * Advance the undo by one stage or one batch.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function step_undo( array $state ): array {
		switch ( $state['undo_stage'] ?? self::UNDO_STAGE_DATABASE ) {
			case self::UNDO_STAGE_DATABASE:
				return $this->undo_database( $state );

			case self::UNDO_STAGE_CREATED:
				return $this->undo_created( $state );

			case self::UNDO_STAGE_FILES:
				return $this->undo_files( $state );
		}

		return $this->finish_undo( $state );
	}

	/**
	 * Put the previous database back, in one atomic statement.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function undo_database( array $state ): array {
		if ( ! empty( $state['swapped'] ) ) {
			$undone = SqlImporter::unswap_tables( $state['restored_tables'], $state['old_prefix'], (array) ( $state['added_tables'] ?? [] ) );

			if ( is_wp_error( $undone ) ) {
				return $this->stop_undo( $state, $undone->get_error_message() );
			}

			$state['swapped'] = false;
			wp_cache_flush();
		}

		if ( empty( $state['files_started'] ) ) {
			return $this->finish_undo( $state );
		}

		$state['undo_stage']  = self::UNDO_STAGE_CREATED;
		$state['undo_offset'] = 0;

		return $this->advance( $state, self::STATE_UNDOING, Msg::t( static fn() => __( 'Removing the files the restore added', 'backupease' ) ), 10 );
	}

	/**
	 * Delete one batch of the files the restore added.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function undo_created( array $state ): array {
		$result = FileRestorer::remove_created_batch( $state['created_list'], (int) $state['undo_offset'], $this->get_deadline() );

		$state['undo_offset'] = $result['offset'];

		if ( ! $result['done'] ) {
			$state['phase'] = Msg::t( static fn() => __( 'Removing the files the restore added', 'backupease' ) );
			$this->save_state( $state );

			return $this->get_public_state( $state );
		}

		$state['undo_stage']  = self::UNDO_STAGE_FILES;
		$state['undo_offset'] = 0;
		$state['files_total'] = FileRestorer::build_rollback_manifest( $state['rollback_dir'], $state['undo_manifest'] );
		$state['files_done']  = 0;
		$state['undo_failed'] = 0;

		return $this->advance( $state, self::STATE_UNDOING, Msg::t( static fn() => __( 'Putting your old files back', 'backupease' ) ), 20 );
	}

	/**
	 * Put one batch of the replaced files back.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function undo_files( array $state ): array {
		$result = FileRestorer::roll_back_batch(
			$state['rollback_dir'],
			$state['undo_manifest'],
			(int) $state['undo_offset'],
			$this->get_deadline()
		);

		$state['undo_offset'] = $result['offset'];
		$state['files_done'] += $result['restored'];
		$state['undo_failed'] = (int) ( $state['undo_failed'] ?? 0 ) + (int) $result['failed'];

		if ( ! $result['done'] ) {
			$total             = max( 1, (int) $state['files_total'] );
			$state['progress'] = 20 + (int) round( ( min( $state['files_done'], $total ) / $total ) * 75 );
			$state['phase']    = Msg::t( static fn() => __( 'Putting your old files back', 'backupease' ) );
			$this->save_state( $state );

			return $this->get_public_state( $state );
		}

		return $this->finish_undo( $state );
	}

	/**
	 * Clear away the undo data and put the screen back to idle.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state after the step.
	 */
	private function finish_undo( array $state ): array {
		$kept_dir = '';

		if ( ! empty( $state['files_started'] ) ) {
			$left_behind = (int) ( $state['undo_failed'] ?? 0 );

			FileRestorer::finish_roll_back( $state['rollback_dir'], $state['created_list'], $state['undo_manifest'], $left_behind > 0 );

			if ( $left_behind > 0 ) {
				$kept_dir = (string) $state['rollback_dir'];

				$state['rollback_dir'] = '';
			}
		}

		RestoreGuard::remove();
		self::remove_maintenance_file( $state );

		$this->cleanup_run_dir( $state );

		if ( '' !== $kept_dir ) {
			Logger::error( sprintf( 'Undo finished with %d file(s) that could not be put back. Their old copies are kept in %s.', $left_behind, $kept_dir ) );

			$notice = Msg::t(
				/* translators: 1: number of files, 2: folder path */
				static fn() => __( 'Some of your old files (%1$d) could not be put back. Their copies were kept in %2$s so you can copy them over by hand.', 'backupease' ),
				$left_behind,
				$kept_dir
			);

			return $this->end_failed_run( $state, empty( $state['failure'] ) ? $notice : trim( $state['failure'] . ' ' . $notice ) );
		}

		if ( ! empty( $state['failure'] ) ) {
			Logger::info( sprintf( 'Restore rolled back. %d file(s) put back.', (int) $state['files_done'] ) );

			return $this->end_failed_run( $state, (string) $state['failure'] );
		}

		$this->clear_state();
		$this->close_emergency_access( $state );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );

		Logger::info( sprintf( 'Restore undone. %d file(s) put back. The site is back to how it was before the restore.', (int) $state['files_done'] ) );

		$state['status']   = self::STATE_IDLE;
		$state['phase']    = Msg::t( static fn() => __( 'Your site is back to how it was before the restore.', 'backupease' ) );
		$state['progress'] = 100;

		return $this->get_public_state( $state );
	}

	/**
	 * Stop an undo that cannot go on, leaving its data in place to try again.
	 *
	 * @param array  $state   Current state.
	 * @param string $message Message to show the user.
	 *
	 * @return array Public state after the failure.
	 */
	private function stop_undo( array $state, string $message ): array {
		Logger::error( 'Undo of the last restore stopped: ' . $message );

		RestoreGuard::remove();

		if ( ! empty( $state['failure'] ) ) {
			self::remove_maintenance_file( $state );
			$state['undo_error'] = $message;

			return $this->end_failed_run( $state, (string) $state['failure'] );
		}

		$state['status']     = self::STATE_COMPLETE;
		$state['phase']      = Msg::t( static fn() => __( 'Restore finished', 'backupease' ) );
		$state['progress']   = 100;
		$state['undo_error'] = $message;
		$this->save_state( $state );

		$this->schedule_undo_cleanup();

		return $this->get_public_state( $state );
	}

	/**
	 * Keep a finished restore and throw away the undo data.
	 *
	 * @return array Confirmation message.
	 */
	public function confirm(): array {
		$state = $this->get_state();

		if ( is_array( $state ) ) {
			SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['old_prefix'] ?? SqlImporter::OLD_PREFIX ) );
			FileRestorer::delete_directory( $state['rollback_dir'] ?? '' );
			$this->cleanup_run_dir( $state );
			$this->close_emergency_access( $state );
		}

		$this->clear_state();
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );

		return [ 'message' => __( 'Restore kept. The old copy has been cleared away.', 'backupease' ) ];
	}

	/**
	 * Forget a run that has ended and has nothing left to decide.
	 *
	 * The screen shows the last run until something clears it, so closing the panel without
	 * this brings it back on the next page load. A run that is moving, a restore waiting to
	 * be kept or undone, and a failure whose rollback did not finish are all left alone: each
	 * of those still has something the admin needs to see.
	 *
	 * @return bool True when the run was cleared.
	 */
	public function dismiss(): bool {
		$state = $this->get_state();

		if ( ! is_array( $state ) ) {
			return true;
		}

		if ( self::STATE_ERROR === $state['status'] ) {
			if ( '' !== (string) ( $state['undo_error'] ?? '' ) ) {
				return false;
			}
		} elseif ( self::STATE_COMPLETE !== $state['status'] || ! empty( $this->get_public_state( $state )['can_undo'] ) ) {
			return false;
		}

		$this->cleanup_run_dir( $state );
		$this->clear_state();

		return true;
	}

	/**
	 * Give a restore finished from the emergency page the same one day undo window
	 * a restore from WordPress has.
	 *
	 * The emergency page cannot schedule anything, so the first admin page load after
	 * it finishes does. Runs on admin_init. It also puts the job back for any finished
	 * restore after the plugin was deactivated and reactivated, which clears it.
	 *
	 * @return void
	 */
	public function adopt_emergency_restore(): void {
		$state = $this->get_state();

		if ( ! is_array( $state ) || self::STATE_COMPLETE !== $state['status'] || self::MODE_RESTORE !== ( $state['mode'] ?? '' ) || wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			return;
		}

		$completed = max( (int) ( $state['completed_at'] ?? time() ), (int) ( $state['last_updated_at'] ?? 0 ) );

		wp_schedule_single_event( max( time() + MINUTE_IN_SECONDS, $completed + ( self::UNDO_LIFETIME_HOURS * HOUR_IN_SECONDS ) ), self::CLEANUP_HOOK );
	}

	/**
	 * Whether the emergency restore page started this run.
	 *
	 * @param array $state Current state.
	 *
	 * @return bool
	 */
	private static function is_emergency_run( array $state ): bool {
		return self::EMERGENCY_DRIVER === ( $state['driver'] ?? '' );
	}

	/**
	 * Whether the emergency restore page stopped driving a run partway through.
	 *
	 * @param array $state Current state.
	 *
	 * @return bool
	 */
	private function is_emergency_run_abandoned( array $state ): bool {
		$last = (int) ( $state['last_updated_at'] ?? 0 );

		return $last > 0 && ( time() - $last ) > self::EMERGENCY_STALE_AFTER;
	}

	/**
	 * Close the emergency link once the run it was made for is decided.
	 *
	 * @param array $state Current state.
	 *
	 * @return void
	 */
	private function close_emergency_access( array $state ): void {
		if ( self::is_emergency_run( $state ) ) {
			( new EmergencyAccess( $this->staging_dir ) )->delete();
			Logger::info( 'The emergency restore link was closed, because the restore it was used for is decided.' );
		}
	}

	/**
	 * Take the site out of the maintenance mode the emergency page put it in.
	 *
	 * Only ever the .maintenance file in the WordPress folder, whatever the state says.
	 *
	 * @param array $state Current state.
	 *
	 * @return void
	 */
	private static function remove_maintenance_file( array $state ): void {
		if ( empty( $state['maintenance_file'] ) ) {
			return;
		}

		$file = wp_normalize_path( ABSPATH . '.maintenance' );

		if ( wp_normalize_path( (string) $state['maintenance_file'] ) === $file && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * WP-Cron callback that clears undo data the user never decided about.
	 *
	 * @return void
	 */
	public function handle_undo_cleanup(): void {
		$state = $this->get_state();

		if ( ! is_array( $state ) || self::STATE_COMPLETE !== $state['status'] ) {
			return;
		}

		Logger::info( 'Clearing away the undo copy from the last restore.' );
		$this->confirm();
	}

	/**
	 * Current state, in the shape the admin screen expects.
	 *
	 * @return array Public state.
	 */
	public function get_status(): array {
		$state = $this->get_state();

		if ( ! is_array( $state ) ) {
			return [
				'status'   => self::STATE_IDLE,
				'progress' => 0,
				'phase'    => '',
			];
		}

		if ( self::is_emergency_run( $state ) && ! in_array( $state['status'], [ self::STATE_IDLE, self::STATE_COMPLETE, self::STATE_ERROR ], true ) && $this->is_emergency_run_abandoned( $state ) ) {
			$result = $this->process_step();

			return is_array( $result ) ? $result : $this->get_public_state( $state );
		}

		if ( $this->is_stalled( $state ) ) {
			$this->spawn_driver( $state );
		}

		return $this->get_public_state( $state );
	}

	/**
	 * Whether a run has gone quiet long enough to need a nudge.
	 *
	 * @param array $state Current state.
	 *
	 * @return bool True when the run has not advanced recently.
	 */
	private function is_stalled( array $state ): bool {
		if ( in_array( $state['status'], [ self::STATE_IDLE, self::STATE_COMPLETE, self::STATE_ERROR ], true ) || self::is_emergency_run( $state ) ) {
			return false;
		}

		$last = (int) ( $state['last_updated_at'] ?? 0 );

		return $last > 0 && ( time() - $last ) > 90;
	}

	/**
	 * Move the run to its next status.
	 *
	 * @param array  $state    Current state.
	 * @param string $status   Status to move to.
	 * @param string $phase    Message to show the user.
	 * @param int    $progress Progress percentage.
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
	 * Trim the state down to what the admin screen needs.
	 *
	 * @param array $state Current state.
	 *
	 * @return array Public state.
	 */
	private function get_public_state( array $state ): array {
		$state = Msg::localize( $state, self::MESSAGE_FIELDS );

		return [
			'status'       => $state['status'],
			'mode'         => $state['mode'],
			'phase'        => $state['phase'],
			'progress'     => min( 100, max( 0, (int) $state['progress'] ) ),
			'error'        => $state['error'],
			'backup_id'    => (int) $state['backup_id'],
			'backup_label' => $state['backup_label'],
			'backup_date'  => $state['backup_date'],
			'files_done'   => (int) $state['files_done'],
			'files_total'  => (int) $state['files_total'],
			'report'       => $state['report'],
			'warnings'     => $state['warnings'],
			'undo_error'   => (string) ( $state['undo_error'] ?? '' ),
			'can_undo'     => self::STATE_COMPLETE === $state['status']
				&& self::MODE_RESTORE === $state['mode']
				&& ( ! empty( $state['swapped'] ) || ! empty( $state['files_started'] ) ),
		];
	}

	/**
	 * Options that belong to this server rather than to the backup.
	 *
	 * The working directory secret names the folder holding the restore state file,
	 * the rollback folder and every local backup, so letting the restored database
	 * overwrite it would strand the run that is still reading them.
	 *
	 * @return array Option name to value.
	 */
	private function capture_preserved_options(): array {
		/**
		 * Filters the options carried across a database restore unchanged.
		 *
		 * @param string[] $names Option names.
		 */
		$names    = apply_filters( 'backupease_restore_preserve_options', [ Paths::DIR_SECRET_OPTION, 'backupease_settings', 'backupease_schedules', 'backupease_schedules_migrated' ] );
		$captured = [];

		foreach ( $names as $name ) {
			$value = get_option( $name, null );

			if ( null !== $value ) {
				$captured[ $name ] = maybe_serialize( $value );
			}
		}

		return $captured;
	}

	/**
	 * Write this server's own options back over the restored ones.
	 *
	 * @param array $state Current state.
	 *
	 * @return void
	 */
	private function restore_preserved_options( array $state ): void {
		foreach ( (array) $state['preserved_options'] as $name => $value ) {
			update_option( $name, maybe_unserialize( $value ) );
		}
	}

	/**
	 * Make sure BackupEase is still active, and first, after the restored options are in place.
	 *
	 * Without this, restoring a backup taken before BackupEase was installed would
	 * deactivate the plugin in the middle of its own restore.
	 *
	 * @param array $state Current state, holding the plugin list from before the restore.
	 *
	 * @return void
	 */
	private function keep_backupease_active( array $state ): void {
		$active = get_option( 'active_plugins', [] );

		if ( ! is_array( $active ) ) {
			$active = [];
		}

		$changed = false;

		foreach ( (array) ( $state['active_before'] ?? [] ) as $plugin ) {
			if ( ! is_string( $plugin ) || 0 !== strpos( $plugin, 'backupease' ) ) {
				continue;
			}

			if ( ! in_array( $plugin, $active, true ) ) {
				$active[] = $plugin;
				$changed  = true;
			}
		}

		$ordered = RecoveryEmail::load_first( $active );

		if ( $ordered !== $active ) {
			$active  = $ordered;
			$changed = true;
		}

		if ( $changed ) {
			update_option( 'active_plugins', $active );
		}
	}

	/**
	 * Try to keep the person who ran the restore logged in.
	 *
	 * Best effort only: if the backup predates their account there is nothing to keep
	 * the session on, and they simply log in again.
	 *
	 * @return void
	 */
	private function preserve_current_session(): void {
		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		$tokens = get_user_meta( $user_id, 'session_tokens', true );

		if ( empty( $tokens ) ) {
			return;
		}

		update_user_meta( $user_id, 'session_tokens', $tokens );
	}

	/**
	 * Empty the folders that hold files built from the old web address.
	 *
	 * A page builder writes the finished CSS for a page to disk, and a caching
	 * plugin writes the finished HTML, both with the address they were built at
	 * baked in. Rewriting the database leaves those files behind, so the site
	 * still serves the old address until something happens to rebuild them. They
	 * are only deleted after a restore that moved the site, and every one of them
	 * is rebuilt on the next visit.
	 *
	 * @return void
	 */
	private function clear_generated_caches(): void {
		$uploads = wp_get_upload_dir();
		$base    = untrailingslashit( (string) ( $uploads['basedir'] ?? '' ) );

		$directories = [
			WP_CONTENT_DIR . '/cache',
			WP_CONTENT_DIR . '/et-cache',
		];

		if ( '' !== $base ) {
			$directories[] = $base . '/elementor/css';
			$directories[] = $base . '/bb-plugin/cache';
			$directories[] = $base . '/oxygen/css';
		}

		foreach ( $directories as $directory ) {
			if ( ! is_dir( $directory ) ) {
				continue;
			}

			FileRestorer::delete_directory( $directory );

			Logger::info( sprintf( 'Restore: cleared %s so its files are rebuilt at the new address.', $directory ) );
		}
	}

	/**
	 * Remove the working files for a run.
	 *
	 * @param array $state Current state.
	 *
	 * @return void
	 */
	private function cleanup_run_dir( array $state ): void {
		if ( ! empty( $state['run_dir'] ) ) {
			FileRestorer::delete_directory( $state['run_dir'] );
		}
	}

	/**
	 * Clear the leftovers of an earlier run before a new one starts.
	 *
	 * @return void
	 */
	private function clear_previous_run(): void {
		$state = $this->get_state();

		SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['temp_prefix'] ?? SqlImporter::TEMP_PREFIX ) );
		SqlImporter::drop_tables( SqlImporter::list_tables_with_prefix( $state['old_prefix'] ?? SqlImporter::OLD_PREFIX ) );

		if ( is_array( $state ) ) {
			FileRestorer::delete_directory( $state['rollback_dir'] ?? '' );
			$this->cleanup_run_dir( $state );
		}

		$this->clear_state();
		$this->release_step_lock();
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/**
	 * Queue the job that clears the undo copy if the user never decides.
	 *
	 * @return void
	 */
	private function schedule_undo_cleanup(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		wp_schedule_single_event( time() + ( self::UNDO_LIFETIME_HOURS * HOUR_IN_SECONDS ), self::CLEANUP_HOOK );
	}

	/**
	 * Take the step lock, so only one process works on the run at a time.
	 *
	 * An option cannot be used for this: within a single request WordPress caches the
	 * absence of an option, so a second process reading it could be told there is no
	 * lock when there is one. Creating a file with the exclusive flag is decided by
	 * the filesystem and cannot race.
	 *
	 * @return bool True when the lock was taken.
	 */
	private function acquire_step_lock(): bool {
		FileHandler::get_instance()->create_staging_dir();

		clearstatcache( true, $this->lock_file );

		if ( file_exists( $this->lock_file ) ) {
			$age = time() - (int) filemtime( $this->lock_file );

			if ( $age < self::STEP_LOCK_TIMEOUT ) {
				return false;
			}

			Logger::warning( 'Restore step lock was abandoned and has been cleared.' );
			wp_delete_file( $this->lock_file );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- 'x' mode is the atomic create-or-fail primitive; the WP_Filesystem API has no equivalent.
		$handle = @fopen( $this->lock_file, 'x' );

		if ( false === $handle ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $handle, (string) time() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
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
			wp_delete_file( $this->lock_file );
		}
	}

	/**
	 * When the current step must stop working.
	 *
	 * @return int Unix timestamp.
	 */
	private function get_deadline(): int {
		$config = BackupEngine::get_instance()->get_aggressiveness_config();
		$budget = max( 10, (int) ( $config['max_execution_time'] ?? 20 ) );

		return time() + $budget;
	}

	/**
	 * Fire the non-blocking loopback request that advances the run.
	 *
	 * @param array $state Current state, holding the driver key.
	 *
	 * @return bool True when the request was dispatched.
	 */
	private function spawn_driver( array $state ): bool {
		if ( empty( $state['driver_key'] ) ) {
			return false;
		}

		$response = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			[
				'blocking'  => false,
				'timeout'   => 0.01,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, consumed here; matches spawn_cron() pattern.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'body'      => [
					'action'     => self::DRIVER_ACTION,
					'driver_key' => $state['driver_key'],
				],
			]
		);

		return ! is_wp_error( $response );
	}

	/**
	 * Queue the WP-Cron event that advances the run if the loopback goes missing.
	 *
	 * @return void
	 */
	private function schedule_driver_watchdog(): void {
		if ( wp_next_scheduled( self::DRIVER_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time() + 60, self::DRIVER_HOOK );
	}

	/**
	 * Check whether a driver key matches the running restore.
	 *
	 * A nonce cannot be used here: the loopback request carries no user session, so
	 * there is nothing for wp_verify_nonce() to tie the token to. The key is generated
	 * per run, kept in the state file inside the protected staging directory, and
	 * compared in constant time.
	 *
	 * @param string $key Key supplied by the caller.
	 *
	 * @return bool True when the key matches an active run.
	 */
	public function verify_driver_key( string $key ): bool {
		$state = $this->get_state();

		if ( ! is_array( $state ) || empty( $state['driver_key'] ) || empty( $state['self_driven'] ) ) {
			return false;
		}

		return hash_equals( (string) $state['driver_key'], $key );
	}

	/**
	 * WP-Cron callback for the driver watchdog.
	 *
	 * @return void
	 */
	public function handle_driver_watchdog(): void {
		$state = $this->get_state();

		if ( ! is_array( $state ) || empty( $state['self_driven'] ) ) {
			return;
		}

		if ( in_array( $state['status'], [ self::STATE_COMPLETE, self::STATE_ERROR, self::STATE_IDLE ], true ) ) {
			return;
		}

		$last_updated = (int) ( $state['last_updated_at'] ?? 0 );

		if ( $last_updated > 0 && ( time() - $last_updated ) < 60 ) {
			$this->schedule_driver_watchdog();

			return;
		}

		Logger::warning( 'Restore has not advanced for 60 seconds. Advancing it from WP-Cron instead of the loopback request.' );

		$this->run_self_driven_steps();
	}

	/**
	 * Advance the run for one time slice, then hand it on to a fresh request.
	 *
	 * @return void
	 */
	public function run_self_driven_steps(): void {
		ignore_user_abort( true );

		$state = $this->get_state();

		if ( ! is_array( $state ) || empty( $state['self_driven'] ) ) {
			return;
		}

		$rounds = (int) ( $state['driver_rounds'] ?? 0 );

		if ( $rounds >= self::DRIVER_MAX_ROUNDS ) {
			$this->fail( $state, Msg::t( static fn() => __( 'The restore stopped making progress and was given up on. Your site was put back the way it was.', 'backupease' ) ) );

			return;
		}

		$state['driver_rounds'] = $rounds + 1;
		$this->save_state( $state );

		$config = BackupEngine::get_instance()->get_aggressiveness_config();
		$budget = max( 10, (int) ( $config['max_execution_time'] ?? 20 ) );

		@set_time_limit( $budget + 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged

		$deadline = time() + $budget;

		do {
			$result = $this->process_step();

			if ( is_wp_error( $result ) ) {
				return;
			}

			$status = is_array( $result ) ? ( $result['status'] ?? '' ) : '';

			if ( in_array( $status, [ self::STATE_COMPLETE, self::STATE_ERROR, self::STATE_IDLE ], true ) ) {
				return;
			}
		} while ( time() < $deadline );

		$state = $this->get_state();

		if ( ! is_array( $state ) || empty( $state['self_driven'] ) ) {
			return;
		}

		if ( in_array( $state['status'], [ self::STATE_COMPLETE, self::STATE_ERROR, self::STATE_IDLE ], true ) ) {
			return;
		}

		$this->schedule_driver_watchdog();
		$this->spawn_driver( $state );
	}

	/**
	 * Read the restore state from disk.
	 *
	 * @return array|null State array, or null when there is none.
	 */
	public function get_state(): ?array {
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			clearstatcache( true, $this->state_file );

			if ( ! file_exists( $this->state_file ) ) {
				return null;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = fopen( $this->state_file, 'rb' );

			if ( false === $handle ) {
				return null;
			}

			$locked = flock( $handle, LOCK_SH );
			$json   = '';

			while ( ! feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$json .= fread( $handle, 8192 );
			}

			if ( $locked ) {
				flock( $handle, LOCK_UN );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );

			if ( '' === $json ) {
				return null;
			}

			$state = json_decode( $json, true );

			if ( is_array( $state ) ) {
				return $state;
			}
		}

		return null;
	}

	/**
	 * Write the restore state to disk.
	 *
	 * @param array $state State to save.
	 *
	 * @return bool True on success.
	 */
	public function save_state( array $state ): bool {
		FileHandler::get_instance()->create_staging_dir();

		$existing = $this->get_state();

		if ( empty( $state['cancelled'] ) && is_array( $existing ) && ! empty( $existing['cancelled'] ) ) {
			$state['cancelled'] = true;
		}

		$state['last_updated_at'] = time();

		$state = Msg::attach( $state, self::MESSAGE_FIELDS );

		$json = wp_json_encode( $state );

		if ( false === $json ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( $this->state_file, $json, LOCK_EX );
	}

	/**
	 * Delete the state file.
	 *
	 * @return void
	 */
	private function clear_state(): void {
		if ( file_exists( $this->state_file ) ) {
			wp_delete_file( $this->state_file );
		}
	}
}
