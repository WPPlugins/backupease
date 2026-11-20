<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteHealth
 * Adds one "Backups" test to Tools > Site Health and a BackupEase section to its Info tab,
 * and a BackupEase box on the WordPress Dashboard built from the same data.
 * Read only: it looks at the newest history records and the saved schedules.
 */
final class SiteHealth {
	const TEST_KEY     = 'backupease_backups';
	const STALE_DAYS   = 7;
	const INFO_SECTION = 'backupease';

	/**
	 * Hook into Site Health.
	 *
	 * @return void
	 */
	public function __construct() {
		add_filter( 'site_status_tests', [ $this, 'register_test' ] );
		add_filter( 'debug_information', [ $this, 'add_debug_information' ] );
		add_action( 'wp_dashboard_setup', [ $this, 'register_dashboard_widget' ] );
	}

	/**
	 * Register the direct test.
	 *
	 * @param array $tests Site Health tests.
	 *
	 * @return array
	 */
	public function register_test( array $tests ): array {
		$tests['direct'][ self::TEST_KEY ] = [
			'label' => __( 'Backups are running', 'backupease' ),
			'test'  => [ $this, 'run_test' ],
		];

		return $tests;
	}

	/**
	 * Find the newest complete backup.
	 *
	 * @return array{time:int,locations:string[],size:int}|null Null when there is none.
	 */
	private function get_last_complete_backup(): ?array {
		$ids = get_posts(
			[
				'post_type'              => BackupHistory::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => '_backupease_status',
						'value' => 'complete',
					],
				],
			]
		);

		if ( empty( $ids ) ) {
			return null;
		}

		$locations = get_post_meta( (int) $ids[0], '_backupease_storage_locations', true );
		if ( ! is_array( $locations ) || empty( $locations ) ) {
			$locations = [ 'local' ];
		}

		return [
			'time'      => (int) get_post_time( 'U', true, (int) $ids[0] ),
			'locations' => array_values( array_map( 'strval', $locations ) ),
			'size'      => (int) get_post_meta( (int) $ids[0], '_backupease_db_size', true ) + (int) get_post_meta( (int) $ids[0], '_backupease_zip_size', true ),
		];
	}

	/**
	 * Count the schedules that are switched on.
	 *
	 * @return int
	 */
	private function count_enabled_schedules(): int {
		$count = 0;

		foreach ( Features\Scheduler::get_instance()->get_all_schedules() as $schedule ) {
			if ( is_array( $schedule ) && ! empty( $schedule['enabled'] ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Turn storage slugs into readable names.
	 *
	 * @param string[] $locations Storage slugs.
	 *
	 * @return string
	 */
	private function describe_locations( array $locations ): string {
		$labels = Plugin::get_storage_labels();
		$names  = [];

		foreach ( $locations as $slug ) {
			$names[] = isset( $labels[ $slug ] ) ? (string) $labels[ $slug ] : $slug;
		}

		return implode( ', ', $names );
	}

	/**
	 * Link to a BackupEase screen.
	 *
	 * @param string $hash Tab to open, without the #.
	 *
	 * @return string
	 */
	private function open_link( string $hash ): string {
		return sprintf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . BACKUPEASE_SLUG ) . '#' . $hash ),
			esc_html__( 'Open BackupEase', 'backupease' )
		);
	}

	/**
	 * Run the test and return the Site Health result.
	 *
	 * @return array
	 */
	public function run_test(): array {
		$last      = $this->get_last_complete_backup();
		$schedules = $this->count_enabled_schedules();

		$result = [
			'label'       => __( 'Backups are running', 'backupease' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Backups', 'backupease' ),
				'color' => 'blue',
			],
			'description' => '',
			'actions'     => $this->open_link( 'settings:storage' ),
			'test'        => self::TEST_KEY,
		];

		if ( null === $last || $last['time'] < time() - ( self::STALE_DAYS * DAY_IN_SECONDS ) ) {
			$result['status']         = 'critical';
			$result['label']          = sprintf(
				/* translators: %d: number of days. */
				_n( 'No successful backup in the last %d day', 'No successful backup in the last %d days', self::STALE_DAYS, 'backupease' ),
				self::STALE_DAYS
			);
			$result['badge']['color'] = 'red';
			$result['description']    = '<p>' . esc_html__( 'If this site breaks, there may be nothing recent to restore.', 'backupease' ) . '</p>';

			return $result;
		}

		$when   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last['time'] );
		$places = $this->describe_locations( $last['locations'] );

		if ( 0 === $schedules ) {
			$result['status']         = 'recommended';
			$result['label']          = __( 'No scheduled backup is switched on', 'backupease' );
			$result['actions']        = $this->open_link( 'scheduled-backups' );
			$result['badge']['color'] = 'orange';
			$result['description']    = '<p>' . esc_html__( 'Backups only happen when someone starts one. Turn on a schedule so they run on their own.', 'backupease' ) . '</p>';

			return $result;
		}

		if ( [ 'local' ] === $last['locations'] ) {
			$result['status']         = 'recommended';
			$result['label']          = __( 'Backups are kept only on this server', 'backupease' );
			$result['badge']['color'] = 'orange';
			$result['description']    = '<p>' . esc_html__( 'If the server fails, the backups are lost with it. Add a remote storage destination as well.', 'backupease' ) . '</p>';

			return $result;
		}

		$result['description'] = '<p>' . esc_html(
			sprintf(
				/* translators: 1: date and time of the last complete backup, 2: storage places. */
				__( 'The last complete backup was on %1$s. Stored in: %2$s.', 'backupease' ),
				$when,
				$places
			)
		) . '</p>';

		return $result;
	}

	/**
	 * Add a BackupEase section to Site Health > Info.
	 *
	 * @param array $info Debug information sections.
	 *
	 * @return array
	 */
	public function add_debug_information( array $info ): array {
		$last = $this->get_last_complete_backup();

		$info[ self::INFO_SECTION ] = [
			'label'  => __( 'BackupEase', 'backupease' ),
			'fields' => [
				'last_backup' => [
					'label' => __( 'Last complete backup', 'backupease' ),
					'value' => $last ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last['time'] ) : __( 'None yet', 'backupease' ),
				],
				'storage'     => [
					'label' => __( 'Stored in', 'backupease' ),
					'value' => $last ? $this->describe_locations( $last['locations'] ) : __( 'None yet', 'backupease' ),
				],
				'schedules'   => [
					'label' => __( 'Schedules switched on', 'backupease' ),
					'value' => $this->count_enabled_schedules(),
				],
			],
		];

		return $info;
	}

	/**
	 * Whether the newest backup, complete or not, failed.
	 *
	 * @return bool
	 */
	private function last_backup_failed(): bool {
		$ids = get_posts(
			[
				'post_type'              => BackupHistory::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'orderby'                => [
					'date' => 'DESC',
					'ID'   => 'DESC',
				],
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			]
		);

		return ! empty( $ids ) && 'failed' === get_post_meta( (int) $ids[0], '_backupease_status', true );
	}

	/**
	 * Add the BackupEase box to the WordPress Dashboard, for users who may manage backups.
	 *
	 * @return void
	 */
	public function register_dashboard_widget(): void {
		if ( ! Plugin::can_manage_backups() ) {
			return;
		}

		wp_add_dashboard_widget( 'backupease_dashboard_widget', __( 'BackupEase', 'backupease' ), [ $this, 'render_dashboard_widget' ] );
	}

	/**
	 * Print the Dashboard box: last complete backup, a failed last backup, next run, link.
	 *
	 * @return void
	 */
	public function render_dashboard_widget(): void {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$last   = $this->get_last_complete_backup();
		$next   = Features\Scheduler::get_instance()->get_next_scheduled();

		if ( $this->last_backup_failed() ) {
			echo '<p style="color:#d63638;"><strong>' . esc_html__( 'The last backup failed.', 'backupease' ) . '</strong></p>';
		}

		if ( null === $last ) {
			echo '<p>' . esc_html__( 'No complete backup yet.', 'backupease' ) . '</p>';
		} elseif ( 0 === $last['size'] ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: date and time of the last complete backup, 2: storage places. */
					__( 'Last complete backup: %1$s. Stored in: %2$s.', 'backupease' ),
					wp_date( $format, $last['time'] ),
					$this->describe_locations( $last['locations'] )
				)
			) . '</p>';
		} else {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: date and time of the last complete backup, 2: its size, 3: storage places. */
					__( 'Last complete backup: %1$s (%2$s). Stored in: %3$s.', 'backupease' ),
					wp_date( $format, $last['time'] ),
					BackupHistory::format_size( $last['size'] ),
					$this->describe_locations( $last['locations'] )
				)
			) . '</p>';
		}

		if ( false === $next ) {
			echo '<p>' . esc_html__( 'No backup is scheduled.', 'backupease' ) . '</p>';
		} else {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: date and time of the next scheduled backup. */
					__( 'Next scheduled backup: %s.', 'backupease' ),
					wp_date( $format, (int) $next )
				)
			) . '</p>';
		}

		printf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . BACKUPEASE_SLUG ) ),
			esc_html__( 'Open BackupEase', 'backupease' )
		);
	}
}
