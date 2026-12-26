<?php
namespace BackupEase;

defined( 'ABSPATH' ) || exit;

/**
 * Features Loader Class - Singleton Pattern
 * Initializes and manages all feature modules
 */
final class Features {
	private static ?Features $instance = null;

	private ?Features\Scheduler $scheduler = null;
	private ?Features\Exclusions $exclusions = null;
	private ?Features\UpdatePrompt $update_prompt = null;
	private ?Features\UpdateHold $update_hold = null;

	/**
	 * Prevents cloning of the singleton instance
	 *
	 * @return void
	 */
	public function __clone() {
		_doing_it_wrong( __FUNCTION__, esc_html__( 'Something went wrong.', 'backupease' ), esc_html( BACKUPEASE_VERSION ) );
	}

	/**
	 * Prevents unserializing of the singleton instance
	 *
	 * @return void
	 */
	public function __wakeup() {
		_doing_it_wrong( __FUNCTION__, esc_html__( 'Something went wrong.', 'backupease' ), esc_html( BACKUPEASE_VERSION ) );
	}

	/**
	 * Private constructor to enforce singleton pattern
	 */
	private function __construct() {
		$this->load_features();
	}

	/**
	 * Get singleton instance
	 *
	 * @return Features
	 */
	public static function get_instance(): Features {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Load all feature modules
	 *
	 * @return void
	 */
	private function load_features(): void {
		$this->exclusions = Features\Exclusions::get_instance();

		$this->scheduler = Features\Scheduler::get_instance();

		$this->update_prompt = Features\UpdatePrompt::get_instance();

		$this->update_hold = Features\UpdateHold::get_instance();

		( new Features\S3Destination() )->register( Plugin::is_pro_active() );

		new SiteHealth();

		Restore\ForeignBackup::init();

		Restore\BackupVerifier::init();
	}

	/**
	 * Get Exclusions feature instance
	 *
	 * @return Features\Exclusions
	 */
	public function get_exclusions(): Features\Exclusions {
		return $this->exclusions;
	}

	/**
	 * Get Scheduler feature instance
	 *
	 * @return Features\Scheduler
	 */
	public function get_scheduler(): Features\Scheduler {
		return $this->scheduler;
	}

	/**
	 * Get UpdatePrompt feature instance
	 *
	 * @return Features\UpdatePrompt
	 */
	public function get_update_prompt(): Features\UpdatePrompt {
		return $this->update_prompt;
	}

	/**
	 * Get UpdateHold feature instance
	 *
	 * @return Features\UpdateHold
	 */
	public function get_update_hold(): Features\UpdateHold {
		return $this->update_hold;
	}
}
