<?php
namespace BackupEase\Features;

use BackupEase\UiIcons;

defined( 'ABSPATH' ) || exit;

/**
 * Class ReviewRequest
 * Displays a dismissible, time-delayed admin notice asking satisfied users for a WordPress.org review.
 *
 * Not wired into Features.php on purpose: it isn't a user-configurable setting, it's a one-off
 * marketing touchpoint, so it doesn't need a settings-tab field. It's bootstrapped directly from
 * backupease.php, guarded by is_admin() - see the note at the bottom of that file.
 */
class ReviewRequest {
	const OPTION_KEY        = 'backupease_review_request';
	const DELAY_DAYS        = 14;
	const SNOOZE_DAYS       = 14;
	const REVIEW_URL        = 'https://wordpress.org/support/plugin/backupease/reviews/#new-post';
	const DISMISS_ACTION    = 'backupease_review_request_dismiss';
	const PREVIEW_QUERY_ARG = 'backupease_preview_review_notice';

	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'admin_init', [ $this, 'maybe_record_install_time' ] );
		add_action( 'admin_post_' . self::DISMISS_ACTION, [ $this, 'handle_dismiss' ] );
	}

	/**
	 * Records the first time this site was seen active, if not already recorded.
	 * Safe to call on every admin_init request; a no-op after the first run.
	 * @return void
	 */
	public function maybe_record_install_time(): void {
		if ( false !== get_option( self::OPTION_KEY ) ) {
			return;
		}

		add_option( self::OPTION_KEY, [
			'installed_at'  => time(),
			'status'        => 'pending',
			'snoozed_until' => 0,
		] );
	}

	/**
	 * Decides whether to render the notice on the current request.
	 * Called directly from partials/dashboard.php's .backupease-admin-notices
	 * zone above the plugin header - not hooked to admin_notices, so the notice
	 * renders inside the plugin's own UI instead of WP's native top-of-page
	 * notices stack.
	 * @return void
	 */
	public static function maybe_show_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'toplevel_page_backupease' !== $screen->id ) {
			return;
		}

		if ( isset( $_GET[ self::PREVIEW_QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view toggle, already gated by manage_options above; nothing is written or changed.
			self::render_notice();
			return;
		}

		$state  = get_option( self::OPTION_KEY );
		$status = is_array( $state ) ? ( $state['status'] ?? '' ) : '';

		if ( 'pending' !== $status && 'snoozed' !== $status ) {
			return;
		}

		$ready_at = 'snoozed' === $status
			? (int) ( $state['snoozed_until'] ?? PHP_INT_MAX )
			: (int) ( $state['installed_at'] ?? time() ) + ( self::DELAY_DAYS * DAY_IN_SECONDS );

		if ( time() < $ready_at ) {
			return;
		}

		if ( ! self::has_complete_backup() ) {
			return;
		}

		self::render_notice();
	}

	/**
	 * Whether the site has at least one complete backup in its history.
	 * @return bool
	 */
	public static function has_complete_backup(): bool {
		$ids = get_posts(
			[
				'post_type'              => \BackupEase\BackupHistory::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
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

		return ! empty( $ids );
	}

	/**
	 * Renders the review request notice markup.
	 * @return void
	 */
	private static function render_notice(): void {
		?>
		<div class="backupease-review-notice">
			<p>
				<strong><?php esc_html_e( 'Enjoying BackupEase?', 'backupease' ); ?></strong>
				<?php esc_html_e( "You've been running it for a couple of weeks now. If it's saved you time, a quick review would genuinely help other WordPress admins find it.", 'backupease' ); ?>
			</p>
			<p class="be-rr-actions">
				<a class="be-rr-btn be-rr-btn-primary" href="<?php echo esc_url( self::REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<?php echo UiIcons::get( 'star' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted SVG markup. ?>
					<?php esc_html_e( 'Leave a review', 'backupease' ); ?>
				</a>
				<a class="be-rr-btn be-rr-btn-secondary" href="<?php echo esc_url( self::dismiss_url( 'snooze' ) ); ?>">
					<?php esc_html_e( 'Remind me later', 'backupease' ); ?>
				</a>
				<a class="be-rr-btn be-rr-btn-text" href="<?php echo esc_url( self::dismiss_url( 'dismiss' ) ); ?>">
					<?php esc_html_e( "No thanks, don't ask again", 'backupease' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Builds a nonced admin-post.php URL for a given dismiss action.
	 * Carries the current page as a relative _wp_http_referer so handle_dismiss()
	 * can send the user back here instead of falling back to the dashboard - the
	 * HTTP_REFERER header alone isn't reliable (stripped by privacy settings, or
	 * rejected by wp_validate_redirect() behind a proxy / www mismatch).
	 * @param string $review_action Either 'snooze' or 'dismiss'.
	 * @return string
	 */
	private static function dismiss_url( string $review_action ): string {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$referer     = $request_uri ? esc_url_raw( remove_query_arg( self::PREVIEW_QUERY_ARG, $request_uri ) ) : '';

		$url = add_query_arg(
			[
				'action'                   => self::DISMISS_ACTION,
				'backupease_review_action' => $review_action,
				'_wp_http_referer'         => $referer,
			],
			admin_url( 'admin-post.php' )
		);

		return wp_nonce_url( $url, 'backupease_review_request' );
	}

	/**
	 * Handles both the "Remind me later" and "No thanks" links via admin-post.php.
	 * (Using real links rather than the notice's own JS dismiss button so the
	 * choice persists server-side instead of just hiding client-side for one page load.)
	 * @return void
	 */
	public function handle_dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'backupease_review_request' ) ) {
			wp_die( esc_html__( 'Invalid request.', 'backupease' ) );
		}

		$action = isset( $_GET['backupease_review_action'] ) ? sanitize_key( wp_unslash( $_GET['backupease_review_action'] ) ) : '';
		$state  = get_option( self::OPTION_KEY, [] );

		if ( ! is_array( $state ) ) {
			$state = [];
		}

		if ( 'snooze' === $action ) {
			$state['status']        = 'snoozed';
			$state['snoozed_until'] = time() + ( self::SNOOZE_DAYS * DAY_IN_SECONDS );
		} elseif ( 'dismiss' === $action ) {
			$state['status'] = 'dismissed';
		}

		update_option( self::OPTION_KEY, $state );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
