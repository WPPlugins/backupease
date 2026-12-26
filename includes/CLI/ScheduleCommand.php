<?php
namespace BackupEase\CLI;

use WP_CLI;
use BackupEase\Features\Scheduler;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Manage backup schedules from the command line.
 *
 * Works like the Schedules screen: the same limit, frequencies and storage
 * destinations apply, and the cron event is set up, moved or removed to match.
 * To run a schedule now use `wp backupease run --schedule=<id>`.
 */
class ScheduleCommand {

	/**
	 * Day names accepted by --day-of-week, in the order WordPress and the Schedules screen number them.
	 *
	 * @var string[]
	 */
	private const DAY_NAMES = [ 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ];

	/**
	 * List the saved schedules
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - ids
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease schedule list
	 *     wp backupease schedule list --format=json
	 *
	 * @when after_wp_load
	 */
	public function list( $args, $assoc_args ) {
		$scheduler = Scheduler::get_instance();
		$rows      = [];

		foreach ( $scheduler->get_all_schedules() as $id => $schedule ) {
			$rows[] = $this->describe( (string) $id, (array) $schedule, $scheduler );
		}

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'id' ) ) );

			return;
		}

		if ( empty( $rows ) && 'table' === $format ) {
			WP_CLI::log( __( 'No schedules yet. Make one with: wp backupease schedule create', 'backupease' ) );

			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, [ 'id', 'name', 'frequency', 'day', 'time', 'content', 'storage', 'status', 'next_run' ] );
	}

	/**
	 * Create a schedule
	 *
	 * ## OPTIONS
	 *
	 * [--name=<name>]
	 * : Name shown on the Schedules screen.
	 *
	 * [--frequency=<frequency>]
	 * : How often it runs: twicedaily (every 12 hours), daily, weekly, fortnightly or monthly.
	 * ---
	 * default: daily
	 * ---
	 *
	 * [--time=<time>]
	 * : Time of day as HH:MM, 24-hour, in the site's timezone.
	 * ---
	 * default: 02:00
	 * ---
	 *
	 * [--day-of-week=<day>]
	 * : For weekly and fortnightly schedules. 0 to 6 starting at Sunday, or sun, mon, tue, wed, thu, fri, sat.
	 * ---
	 * default: mon
	 * ---
	 *
	 * [--day-of-month=<day>]
	 * : For monthly schedules. 1 to 28, or last. Default: 1.
	 *
	 * [--database-only]
	 * : Back up the database only.
	 *
	 * [--files-only]
	 * : Back up the files only.
	 *
	 * [--content=<content>]
	 * : both, database or files. Use this to go back to both on an update.
	 *
	 * [--storage=<list>]
	 * : Comma-separated storage destinations, for example local or local,googledrive.
	 * ---
	 * default: local
	 * ---
	 *
	 * [--retention=<number>]
	 * : Backups to keep on remote storage. 0 keeps all.
	 *
	 * [--local-retention=<policy>]
	 * : Local retention for this schedule: global (follow Settings), count, days or both.
	 *
	 * [--local-retention-count=<number>]
	 * : Local backups to keep, when the policy is count or both.
	 *
	 * [--local-retention-days=<number>]
	 * : Days to keep local backups, when the policy is days or both.
	 *
	 * [--exclude-files=<list>]
	 * : Comma-separated paths to leave out, relative to the WordPress folder.
	 *
	 * [--exclude-tables=<list>]
	 * : Comma-separated database tables to leave out.
	 *
	 * [--disabled]
	 * : Save it paused, with no cron event.
	 *
	 * [--porcelain]
	 * : Print only the new schedule id.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease schedule create --name="Nightly database" --database-only --time=03:30
	 *     wp backupease schedule create --frequency=weekly --day-of-week=sun --storage=local,googledrive
	 *     wp backupease schedule create --frequency=monthly --day-of-month=last
	 *
	 * @when after_wp_load
	 */
	public function create( $args, $assoc_args ) {
		$data = $this->read_input( $assoc_args, true );

		$scheduler = Scheduler::get_instance();
		$id        = $scheduler->create_schedule( $data );

		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $this->plain( $id->get_error_message() ) );
		}

		if ( ! empty( $assoc_args['porcelain'] ) ) {
			WP_CLI::line( $id );

			return;
		}

		WP_CLI::success(
			sprintf(
				/* translators: %s: schedule id */
				__( 'Schedule %s created.', 'backupease' ),
				$id
			)
		);
		$this->say_next_run( $id, $scheduler );
	}

	/**
	 * Change a schedule
	 *
	 * Only the options you pass are changed. The cron event is moved to match.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Schedule id (sched_xxxxxxxx). See wp backupease schedule list.
	 *
	 * [--name=<name>]
	 * : New name.
	 *
	 * [--frequency=<frequency>]
	 * : twicedaily, daily, weekly, fortnightly or monthly.
	 *
	 * [--time=<time>]
	 * : Time of day as HH:MM, 24-hour.
	 *
	 * [--day-of-week=<day>]
	 * : 0 to 6 starting at Sunday, or sun to sat.
	 *
	 * [--day-of-month=<day>]
	 * : For monthly schedules. 1 to 28, or last.
	 *
	 * [--database-only]
	 * : Back up the database only.
	 *
	 * [--files-only]
	 * : Back up the files only.
	 *
	 * [--content=<content>]
	 * : both, database or files. Use this to go back to both on an update.
	 *
	 * [--storage=<list>]
	 * : Comma-separated storage destinations.
	 *
	 * [--retention=<number>]
	 * : Backups to keep on remote storage. 0 keeps all.
	 *
	 * [--local-retention=<policy>]
	 * : global, count, days or both.
	 *
	 * [--local-retention-count=<number>]
	 * : Local backups to keep.
	 *
	 * [--local-retention-days=<number>]
	 * : Days to keep local backups.
	 *
	 * [--exclude-files=<list>]
	 * : Comma-separated paths to leave out. Replaces the current list.
	 *
	 * [--exclude-tables=<list>]
	 * : Comma-separated tables to leave out. Replaces the current list.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease schedule update sched_abc12345 --time=04:00
	 *     wp backupease schedule update sched_abc12345 --frequency=weekly --day-of-week=fri
	 *
	 * @when after_wp_load
	 */
	public function update( $args, $assoc_args ) {
		$id        = $this->existing_id( $args );
		$scheduler = Scheduler::get_instance();
		$data      = $this->read_input( $assoc_args, false, (array) $scheduler->get_schedule( $id ) );

		if ( empty( $data ) ) {
			WP_CLI::error( __( 'Nothing to change. Pass at least one option, for example --time=04:00.', 'backupease' ) );
		}

		$result = $scheduler->update_schedule( $id, $data );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $this->plain( $result->get_error_message() ) );
		}

		WP_CLI::success(
			sprintf(
				/* translators: %s: schedule id */
				__( 'Schedule %s updated.', 'backupease' ),
				$id
			)
		);
		$this->say_next_run( $id, $scheduler );
	}

	/**
	 * Turn a schedule on
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Schedule id.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease schedule enable sched_abc12345
	 *
	 * @when after_wp_load
	 */
	public function enable( $args, $assoc_args ) {
		$this->switch_to( $args, true );
	}

	/**
	 * Pause a schedule
	 *
	 * The schedule is kept, but its cron event is removed until you enable it again.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Schedule id.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease schedule disable sched_abc12345
	 *
	 * @when after_wp_load
	 */
	public function disable( $args, $assoc_args ) {
		$this->switch_to( $args, false );
	}

	/**
	 * Delete a schedule
	 *
	 * Backups this schedule already made are kept.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Schedule id.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backupease schedule delete sched_abc12345 --yes
	 *
	 * @when after_wp_load
	 */
	public function delete( $args, $assoc_args ) {
		$id = $this->existing_id( $args );

		WP_CLI::confirm(
			sprintf(
				/* translators: %s: schedule id */
				__( 'Delete schedule %s?', 'backupease' ),
				$id
			),
			$assoc_args
		);

		Scheduler::get_instance()->delete_schedule( $id );

		WP_CLI::success(
			sprintf(
				/* translators: %s: schedule id */
				__( 'Schedule %s deleted.', 'backupease' ),
				$id
			)
		);
	}

	/**
	 * Turn a schedule on or off.
	 *
	 * @param array $args    Positional arguments.
	 * @param bool  $enabled Wanted state.
	 *
	 * @return void
	 */
	private function switch_to( array $args, bool $enabled ): void {
		$id        = $this->existing_id( $args );
		$scheduler = Scheduler::get_instance();
		$result    = $scheduler->toggle_schedule( $id, $enabled );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $this->plain( $result->get_error_message() ) );
		}

		WP_CLI::success(
			sprintf(
				/* translators: 1: schedule id, 2: enabled or paused */
				__( 'Schedule %1$s is now %2$s.', 'backupease' ),
				$id,
				$enabled ? __( 'enabled', 'backupease' ) : __( 'paused', 'backupease' )
			)
		);

		if ( $enabled ) {
			$this->say_next_run( $id, $scheduler );
		}
	}

	/**
	 * A Scheduler message as plain terminal text.
	 *
	 * @param string $message Message, possibly escaped for HTML.
	 *
	 * @return string
	 */
	private function plain( string $message ): string {
		return html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * The schedule id from the arguments, stopping when no such schedule exists.
	 *
	 * @param array $args Positional arguments.
	 *
	 * @return string
	 */
	private function existing_id( array $args ): string {
		$id = isset( $args[0] ) ? sanitize_text_field( (string) $args[0] ) : '';

		if ( '' === $id || null === Scheduler::get_instance()->get_schedule( $id ) ) {
			WP_CLI::error(
				sprintf(
					/* translators: %s: schedule id */
					__( 'Schedule "%s" not found. See wp backupease schedule list.', 'backupease' ),
					$id
				)
			);
		}

		return $id;
	}

	/**
	 * Turn command options into the array Scheduler expects.
	 *
	 * Only options that were passed are included when $all is false, so an update leaves
	 * the rest alone. Validation of frequency, time and storage stays in the Scheduler.
	 *
	 * @param array $assoc_args Options.
	 * @param bool  $all        True for a new schedule, which also records the defaults.
	 * @param array $existing   The saved schedule, on an update.
	 *
	 * @return array<string,mixed>
	 */
	private function read_input( array $assoc_args, bool $all, array $existing = [] ): array {
		$data = [];

		if ( isset( $assoc_args['name'] ) ) {
			$data['name'] = sanitize_text_field( (string) $assoc_args['name'] );
		}
		if ( isset( $assoc_args['frequency'] ) ) {
			$data['frequency'] = sanitize_key( (string) $assoc_args['frequency'] );
		}
		if ( isset( $assoc_args['time'] ) ) {
			$data['time'] = sanitize_text_field( (string) $assoc_args['time'] );
		}
		if ( isset( $assoc_args['day-of-week'] ) ) {
			$data['day_of_week'] = $this->parse_day( (string) $assoc_args['day-of-week'] );
		}

		$frequency = (string) ( $data['frequency'] ?? $existing['frequency'] ?? 'daily' );
		if ( isset( $assoc_args['day-of-month'] ) ) {
			if ( 'monthly' !== $frequency ) {
				WP_CLI::error( __( '--day-of-month only works on monthly schedules. Add --frequency=monthly.', 'backupease' ) );
			}
			$data['day_of_month'] = $this->parse_day_of_month( (string) $assoc_args['day-of-month'] );
		} elseif ( 'monthly' === $frequency && ! isset( $existing['day_of_month'] ) && ( $all || ( $existing['frequency'] ?? '' ) !== $frequency ) ) {
			$data['day_of_month'] = 1;
		}

		$db_only    = ! empty( $assoc_args['database-only'] );
		$files_only = ! empty( $assoc_args['files-only'] );

		if ( isset( $assoc_args['content'] ) ) {
			$content = sanitize_key( (string) $assoc_args['content'] );

			if ( ! in_array( $content, [ 'both', 'database', 'files' ], true ) ) {
				WP_CLI::error( __( '--content must be both, database or files.', 'backupease' ) );
			}
			if ( $db_only || $files_only ) {
				WP_CLI::error( __( 'Use either --content or --database-only / --files-only, not both.', 'backupease' ) );
			}

			$data['include_db']    = 'files' !== $content;
			$data['include_files'] = 'database' !== $content;
			$db_only               = false;
			$files_only            = false;
		}

		if ( $db_only && $files_only ) {
			WP_CLI::error( __( 'Use either --database-only or --files-only, not both.', 'backupease' ) );
		}
		if ( $db_only || $files_only ) {
			$data['include_db']    = $db_only;
			$data['include_files'] = $files_only;
		} elseif ( $all && ! isset( $data['include_db'] ) ) {
			$data['include_db']    = true;
			$data['include_files'] = true;
		}

		if ( isset( $assoc_args['storage'] ) ) {
			$data['storage_destinations'] = $this->parse_list( (string) $assoc_args['storage'] );
			$allowed                      = (array) apply_filters( 'backupease_allowed_storage_destinations', [ 'local', 'googledrive' ] );
			$unknown                      = array_diff( $data['storage_destinations'], $allowed );

			if ( ! empty( $unknown ) ) {
				WP_CLI::error(
					sprintf(
						/* translators: 1: unknown ids, 2: allowed ids */
						__( 'Unknown storage destination: %1$s. Available here: %2$s.', 'backupease' ),
						implode( ', ', $unknown ),
						implode( ', ', $allowed )
					)
				);
			}
		} elseif ( $all ) {
			$data['storage_destinations'] = [ 'local' ];
		}

		foreach ( [
			'retention'            => 'retention_count',
			'local-retention-count' => 'local_retention_count',
			'local-retention-days' => 'local_retention_days',
		] as $option => $key ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				if ( ! ctype_digit( (string) $assoc_args[ $option ] ) ) {
					WP_CLI::error(
						sprintf(
							/* translators: %s: option name */
							__( '--%s must be a whole number.', 'backupease' ),
							$option
						)
					);
				}
				$data[ $key ] = (int) $assoc_args[ $option ];
			}
		}

		if ( isset( $assoc_args['local-retention'] ) ) {
			$policy = sanitize_key( (string) $assoc_args['local-retention'] );

			if ( ! in_array( $policy, Scheduler::LOCAL_RETENTION_POLICIES, true ) ) {
				WP_CLI::error(
					sprintf(
						/* translators: %s: list of policies */
						__( '--local-retention must be one of: %s.', 'backupease' ),
						implode( ', ', Scheduler::LOCAL_RETENTION_POLICIES )
					)
				);
			}
			$data['local_retention_policy'] = $policy;
		}

		if ( isset( $assoc_args['exclude-files'] ) ) {
			$data['excluded_files'] = $this->parse_list( (string) $assoc_args['exclude-files'], false );

			foreach ( $data['excluded_files'] as $path ) {
				if ( false !== strpos( $path, '..' ) || '/' === substr( $path, 0, 1 ) || preg_match( '#^[A-Za-z]:[\\\\/]#', $path ) ) {
					WP_CLI::error(
						sprintf(
							/* translators: %s: path */
							__( 'Exclude paths must be relative to the WordPress folder, without "..": %s', 'backupease' ),
							$path
						)
					);
				}
			}
		}
		if ( isset( $assoc_args['exclude-tables'] ) ) {
			$data['excluded_tables'] = $this->parse_list( (string) $assoc_args['exclude-tables'], false );
		}

		if ( $all && ! empty( $assoc_args['disabled'] ) ) {
			$data['enabled'] = false;
		}

		return $data;
	}

	/**
	 * Day of week as 0 to 6, from a number or a day name.
	 *
	 * @param string $value Option value.
	 *
	 * @return int
	 */
	private function parse_day( string $value ): int {
		$value = strtolower( trim( $value ) );

		if ( ctype_digit( $value ) && (int) $value <= 6 ) {
			return (int) $value;
		}

		$full  = [ 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' ];
		$index = array_search( $value, self::DAY_NAMES, true );
		if ( false === $index ) {
			$index = array_search( $value, $full, true );
		}

		if ( false === $index ) {
			WP_CLI::error( __( '--day-of-week must be 0 to 6 (Sunday is 0) or a day name such as mon.', 'backupease' ) );
		}

		return (int) $index;
	}

	/**
	 * Day of month as 1 to 28, or 31 for last.
	 *
	 * @param string $value Option value.
	 *
	 * @return int
	 */
	private function parse_day_of_month( string $value ): int {
		$value = strtolower( trim( $value ) );

		if ( 'last' === $value ) {
			return 31;
		}

		if ( ! ctype_digit( $value ) || (int) $value < 1 || (int) $value > 28 ) {
			WP_CLI::error( __( '--day-of-month must be 1 to 28, or last.', 'backupease' ) );
		}

		return (int) $value;
	}

	/**
	 * Split a comma-separated option into trimmed, non-empty values.
	 *
	 * @param string $value     Option value.
	 * @param bool   $lowercase Lowercase each value (storage ids), false for paths and tables.
	 *
	 * @return string[]
	 */
	private function parse_list( string $value, bool $lowercase = true ): array {
		$items = array_map( 'trim', explode( ',', $value ) );
		$items = array_filter(
			$items,
			static function ( $item ) {
				return '' !== $item;
			}
		);

		if ( $lowercase ) {
			$items = array_map( 'strtolower', $items );
		}

		return array_values( $items );
	}

	/**
	 * One schedule as a row for the list.
	 *
	 * @param string    $id        Schedule id.
	 * @param array     $schedule  Saved entry.
	 * @param Scheduler $scheduler Scheduler.
	 *
	 * @return array<string,string>
	 */
	private function describe( string $id, array $schedule, Scheduler $scheduler ): array {
		$db    = ! empty( $schedule['include_db'] );
		$files = ! empty( $schedule['include_files'] );
		$next  = $scheduler->get_next_run( $id );
		$freq  = (string) ( $schedule['frequency'] ?? 'daily' );

		$day = in_array( $freq, [ 'weekly', 'fortnightly' ], true ) ? ( self::DAY_NAMES[ (int) ( $schedule['day_of_week'] ?? 1 ) ] ?? 'mon' ) : '';
		if ( 'monthly' === $freq && isset( $schedule['day_of_month'] ) ) {
			$day = 31 === (int) $schedule['day_of_month'] ? 'last' : (string) (int) $schedule['day_of_month'];
		}

		return [
			'id'        => $id,
			'name'      => (string) ( $schedule['name'] ?? '' ),
			'frequency' => $freq,
			'day'       => $day,
			'time'      => (string) ( $schedule['time'] ?? '' ),
			'content'   => $db && $files ? 'database + files' : ( $db ? 'database' : 'files' ),
			'storage'   => implode( ',', (array) ( $schedule['storage_destinations'] ?? [] ) ),
			'status'    => ! empty( $schedule['enabled'] ) ? 'enabled' : 'paused',
			'next_run'  => $next ? wp_date( 'Y-m-d H:i', (int) $next ) : '',
		];
	}

	/**
	 * Say when a schedule runs next, when it has a cron event.
	 *
	 * @param string    $id        Schedule id.
	 * @param Scheduler $scheduler Scheduler.
	 *
	 * @return void
	 */
	private function say_next_run( string $id, Scheduler $scheduler ): void {
		$next = $scheduler->get_next_run( $id );

		if ( $next ) {
			WP_CLI::log(
				sprintf(
					/* translators: %s: date and time */
					__( 'Next run: %s', 'backupease' ),
					wp_date( 'Y-m-d H:i', (int) $next )
				)
			);
		}
	}
}
