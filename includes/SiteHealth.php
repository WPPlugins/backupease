<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteHealth
 * Adds a "Backups" test and a backup folder exposure test to Tools > Site Health, a BackupEase
 * section to its Info tab, and a BackupEase box on the WordPress Dashboard built from the same data.
 * Read only: it looks at the newest history records, the saved schedules and, once a day, the uploads URL.
 */
final class SiteHealth {
	const TEST_KEY     = 'backupease_backups';
	const STALE_DAYS   = 7;
	const INFO_SECTION = 'backupease';

	const LISTING_TEST_KEY  = 'backupease_uploads_listing';
	const LISTING_TRANSIENT = 'backupease_uploads_listing';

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

		$tests['direct'][ self::LISTING_TEST_KEY ] = [
			'label' => __( 'Backup folder is not exposed', 'backupease' ),
			'test'  => [ $this, 'run_listing_test' ],
		];

		return $tests;
	}

	/**
	 * Whether the uploads URL shows a folder list that names the BackupEase folder.
	 * One request to the site: a clean answer is cached for a day, a warning or an error for an hour.
	 *
	 * @return string 'listed', 'hidden' or 'unknown'.
	 */
	private function get_uploads_listing_state(): string {
		$name   = Paths::get_base_dir_name();
		$cached = get_transient( self::LISTING_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['name'], $cached['state'] ) && $name === $cached['name'] && in_array( $cached['state'], [ 'listed', 'hidden', 'unknown' ], true ) ) {
			return $cached['state'];
		}

		$uploads  = wp_upload_dir( null, false );
		$response = wp_remote_get(
			trailingslashit( (string) $uploads['baseurl'] ),
			[
				'timeout'             => 5,
				'redirection'         => 3,
				'limit_response_size' => MB_IN_BYTES,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			]
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code && false !== stripos( (string) wp_remote_retrieve_body( $response ), $name . '/' ) ) {
			$state = 'listed';
		} elseif ( in_array( $code, [ 200, 401, 403, 404 ], true ) ) {
			$state = 'hidden';
		} else {
			$state = 'unknown';
		}

		set_transient(
			self::LISTING_TRANSIENT,
			[
				'name'  => $name,
				'state' => $state,
			],
			'hidden' === $state ? DAY_IN_SECONDS : HOUR_IN_SECONDS
		);

		return $state;
	}

	/**
	 * Run the folder listing test and return the Site Health result.
	 *
	 * @return array
	 */
	public function run_listing_test(): array {
		$state  = $this->get_uploads_listing_state();
		$result = [
			'label'       => __( 'Backup folder is not exposed', 'backupease' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Security', 'backupease' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html__( 'Your uploads folder does not show a list of its files, so the name of the BackupEase folder stays private.', 'backupease' ) . '</p>',
			'actions'     => '',
			'test'        => self::LISTING_TEST_KEY,
		];

		if ( 'unknown' === $state ) {
			$result['label']       = __( 'Could not check whether the uploads folder lists its files', 'backupease' );
			$result['description'] = '<p>' . esc_html__( 'The site could not reach its own uploads folder. BackupEase will try again in an hour.', 'backupease' ) . '</p>';
		} elseif ( 'listed' === $state ) {
			$result['status']         = 'recommended';
			$result['label']          = __( 'Your uploads folder lists its contents publicly', 'backupease' );
			$result['badge']['color'] = 'orange';
			$result['description']    = '<p>' . esc_html__( 'Anyone who opens your uploads folder in a browser sees a list of its files, including the name of the BackupEase folder. With that name they can download your backups.', 'backupease' ) . '</p>'
				. '<p>' . esc_html__( 'Turn off folder listing: on nginx set "autoindex off;", on Apache add "Options -Indexes" to the .htaccess file, or ask your host. An empty index.php file in the uploads folder also hides the list.', 'backupease' ) . '</p>';
		}

		return $result;
	}

	/**
	 * Find the newest complete backup.
	 *
	 * @return array{time:int,locations:string[],size:int}|null Null when there is none.
	 */
	public static function get_last_complete_backup(): ?array {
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
	public static function count_enabled_schedules(): int {
		$count = 0;

		foreach ( Features\Scheduler::get_instance()->get_all_schedules() as $schedule ) {
			if ( is_array( $schedule ) && ! empty( $schedule['enabled'] ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * How many days old the last backup may be before the test turns red.
	 *
	 * Follows the slowest switched-on schedule (monthly 31 days, fortnightly 14, anything else 7), plus one day of grace.
	 *
	 * @return int
	 */
	private function get_allowed_days(): int {
		$days = self::STALE_DAYS;

		foreach ( Features\Scheduler::get_instance()->get_all_schedules() as $schedule ) {
			if ( is_array( $schedule ) && ! empty( $schedule['enabled'] ) && isset( $schedule['frequency'] ) && 'monthly' === $schedule['frequency'] ) {
				$days = max( $days, 31 );
			} elseif ( is_array( $schedule ) && ! empty( $schedule['enabled'] ) && 'fortnightly' === ( $schedule['frequency'] ?? '' ) ) {
				$days = max( $days, 14 );
			}
		}

		return $days + 1;
	}

	/**
	 * Whether WP-Cron is switched off while a schedule is on, so schedules only run if the host calls wp-cron.php on a timer.
	 *
	 * @return bool
	 */
	public static function schedules_wait_for_server_cron(): bool {
		$waits = false;

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			foreach ( Features\Scheduler::get_instance()->get_all_schedules() as $schedule ) {
				if ( is_array( $schedule ) && ! empty( $schedule['enabled'] ) ) {
					$waits = true;
					break;
				}
			}
		}

		/**
		 * Filters whether to warn that scheduled backups wait for a server cron job.
		 *
		 * Return false on a host that already calls wp-cron.php on a timer to hide the warning.
		 *
		 * @param bool $waits True when DISABLE_WP_CRON is set and a schedule is switched on.
		 */
		return (bool) apply_filters( 'backupease_schedules_need_server_cron', $waits );
	}

	/**
	 * The one-line fix for schedules that wait for a server cron job.
	 *
	 * @return string
	 */
	public static function server_cron_fix(): string {
		return sprintf(
			/* translators: 1: the DISABLE_WP_CRON constant, 2: the wp-cron.php file name */
			__( 'WP-Cron is switched off on this site (%1$s), so scheduled backups only run if your host calls %2$s on a timer. Ask your host to call %2$s every 5 minutes, or check that they already do.', 'backupease' ),
			'DISABLE_WP_CRON',
			'wp-cron.php'
		);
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

		$allowed_days = $this->get_allowed_days();

		if ( null === $last || $last['time'] < time() - ( $allowed_days * DAY_IN_SECONDS ) ) {
			$result['status']         = 'critical';
			$result['label']          = sprintf(
				/* translators: %d: number of days. */
				_n( 'No successful backup in the last %d day', 'No successful backup in the last %d days', $allowed_days, 'backupease' ),
				$allowed_days
			);
			$result['badge']['color'] = 'red';
			$result['description']    = '<p>' . esc_html__( 'If this site breaks, there may be nothing recent to restore.', 'backupease' ) . '</p>';

			if ( self::schedules_wait_for_server_cron() ) {
				$result['description'] .= '<p>' . esc_html( self::server_cron_fix() ) . '</p>';
			}

			return $result;
		}

		$when   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last['time'] );
		$places = $this->describe_locations( $last['locations'] );

		if ( $this->last_backup_failed() ) {
			$result['status']         = 'recommended';
			$result['label']          = __( 'The last backup failed', 'backupease' );
			$result['actions']        = $this->open_link( 'backup-log' );
			$result['badge']['color'] = 'orange';
			$result['description']    = '<p>' . esc_html(
				sprintf(
					/* translators: %s: date and time of the last complete backup. */
					__( 'The newest backup did not finish. The last complete backup was on %s. Check the Backup Log to see what went wrong.', 'backupease' ),
					$when
				)
			) . '</p>';

			return $result;
		}

		if ( 0 === $schedules ) {
			$result['status']         = 'recommended';
			$result['label']          = __( 'No scheduled backup is switched on', 'backupease' );
			$result['actions']        = $this->open_link( 'scheduled-backups' );
			$result['badge']['color'] = 'orange';
			$result['description']    = '<p>' . esc_html__( 'Backups only happen when someone starts one. Turn on a schedule so they run on their own.', 'backupease' ) . '</p>';

			return $result;
		}

		if ( self::schedules_wait_for_server_cron() ) {
			$result['status']         = 'recommended';
			$result['label']          = __( 'Scheduled backups may not run', 'backupease' );
			$result['actions']        = $this->open_link( 'scheduled-backups' );
			$result['badge']['color'] = 'orange';
			$result['description']    = '<p>' . esc_html( self::server_cron_fix() ) . '</p>';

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
