<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Adds suggested text to the WordPress Privacy Policy guide (Settings > Privacy).
 */
final class PrivacyPolicy {

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public function __construct() {
		add_action( 'admin_init', [ $this, 'add_policy_content' ] );
	}

	/**
	 * Register the suggested text.
	 *
	 * @return void
	 */
	public function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content( 'BackupEase', self::get_content() );
	}

	/**
	 * The suggested policy text, as HTML.
	 *
	 * @return string
	 */
	public static function get_content(): string {
		$tip = static function ( string $text ): string {
			return '<p class="privacy-policy-tutorial">' . esc_html( $text ) . '</p>';
		};
		$p   = static function ( string $text ): string {
			return '<p>' . esc_html( $text ) . '</p>';
		};

		$out  = '<h2>' . esc_html__( 'Backups', 'backupease' ) . '</h2>';
		$out .= $p( __( 'This site uses BackupEase to make backups of its database and files. A backup can contain everything stored on the site, including personal data such as user accounts, comments, orders and uploaded files.', 'backupease' ) );
		$out .= '<h2>' . esc_html__( 'Where backups are stored', 'backupease' ) . '</h2>';
		$out .= $p( __( 'Backups may be kept on this site\'s server. If a remote storage location such as Google Drive is connected, copies of the backups are also sent to that service and are handled under its own privacy policy.', 'backupease' ) );
		$out .= $tip( __( 'Remove the remote storage sentence if you do not use remote storage, and name every service you connect.', 'backupease' ) );
		$out .= '<h2>' . esc_html__( 'Notifications', 'backupease' ) . '</h2>';
		$out .= $p( __( 'BackupEase can email backup results to the site administrator or to an address chosen in its settings. These emails name the site and the backup but do not contain personal data of visitors.', 'backupease' ) );
		$out .= '<h2>' . esc_html__( 'How long backups are kept', 'backupease' ) . '</h2>';
		$out .= $p( __( 'Old backups may be deleted automatically by the retention rules in the BackupEase settings. Restore points and recent undo copies are kept separately for a limited time.', 'backupease' ) );
		$out .= $tip( __( 'Replace this with your own retention period.', 'backupease' ) );

		/**
		 * Filters the suggested privacy policy HTML. Add-ons such as BackupEase Pro can append
		 * their own storage locations here.
		 *
		 * @param string $out HTML.
		 */
		return wp_kses_post( (string) apply_filters( 'backupease_privacy_policy_content', $out ) );
	}
}
