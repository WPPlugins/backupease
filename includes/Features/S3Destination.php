<?php
namespace BackupEase\Features;

use WP_Error;
use BackupEase\BackupEngine;
use BackupEase\Icons;
use BackupEase\Logger;
use BackupEase\Msg;
use BackupEase\Plugin;
use BackupEase\UiIcons;
use BackupEase\StorageProviders\S3Compatible;

defined( 'ABSPATH' ) || exit;

/**
 * S3Destination
 *
 * Makes S3-compatible storage a destination of the free plugin by answering the
 * same filters and actions an add-on destination uses. When BackupEase Pro is
 * active it registers nothing, so Pro keeps owning the `s3compatible` slug and a
 * backup is never uploaded twice.
 *
 * Settings live in `backupease_settings`: `storage_s3compatible`, `s3_endpoint`,
 * `s3_region`, `s3_bucket`, `s3_access_key`, `s3_path`, `s3_secret_key` (always
 * stored encrypted with Plugin::encrypt_value(), and posted outside the
 * `backupease[]` array so the plain value never reaches the option) and
 * `retention_s3compatible_*`, which BackupHistory's default retention config
 * already reads.
 */
final class S3Destination {

	/**
	 * Destination slug.
	 *
	 * @var string
	 */
	private const SLUG = S3Compatible::SLUG;

	/**
	 * Hook into the plugin unless BackupEase Pro handles S3 itself.
	 *
	 * @param bool $pro_active Whether BackupEase Pro is active.
	 *
	 * @return bool Whether the hooks were added.
	 */
	public function register( bool $pro_active ): bool {
		if ( $pro_active ) {
			return false;
		}

		add_filter( 'backupease_storage_labels', [ $this, 'add_label' ] );
		add_filter( 'backupease_allowed_storage_destinations', [ $this, 'add_slug' ] );
		add_filter( 'backupease_valid_storage_providers', [ $this, 'add_slug' ] );
		add_filter( 'backupease_retention_providers', [ $this, 'add_slug' ] );
		add_filter( 'backupease_available_remote_providers', [ $this, 'add_if_configured' ] );
		add_filter( 'backupease_storage_destination_needs_setup', [ $this, 'needs_setup' ], 10, 3 );
		add_filter( 'backupease_parse_storage_destinations', [ $this, 'parse_destinations' ], 10, 2 );
		add_filter( 'backupease_preflight_destination', [ $this, 'preflight' ], 10, 2 );
		add_filter( 'backupease_handle_test_storage', [ $this, 'handle_test' ], 10, 2 );
		add_filter( 'backupease_upload_to_destination', [ $this, 'upload' ], 10, 3 );
		add_filter( 'backupease_retry_upload_to_destination', [ $this, 'retry_upload' ], 10, 5 );
		add_filter( 'backupease_download_from_destination', [ $this, 'download' ], 10, 7 );
		add_filter( 'backupease_delete_from_provider', [ $this, 'delete' ], 10, 3 );
		add_filter( 'backupease_remote_file_id', [ $this, 'remote_file_id' ], 10, 4 );

		add_action( 'backupease_after_backup_complete', [ $this, 'save_keys' ], 1, 2 );
		add_action( 'backupease_settings_saved', [ $this, 'on_settings_saved' ], 10, 2 );
		add_action( 'backupease_backup_failed', [ $this, 'abort_session' ], 10, 2 );

		add_action( 'backupease_settings_storage_destinations', [ $this, 'render_settings_card' ] );
		add_action( 'backupease_settings_storage_sections', [ $this, 'render_settings_section' ] );
		add_action( 'backupease_settings_retention_sections', [ $this, 'render_retention_section' ] );
		add_action( 'backupease_manual_backup_storage_destinations', [ $this, 'render_manual_card' ] );

		return true;
	}

	/**
	 * Name the destination.
	 *
	 * @param array $labels Slug => label.
	 *
	 * @return array
	 */
	public function add_label( $labels ): array {
		$labels               = (array) $labels;
		$labels[ self::SLUG ] = __( 'S3 Compatible', 'backupease' );

		return $labels;
	}

	/**
	 * Add the slug to a list of destinations.
	 *
	 * @param array $slugs Destination slugs.
	 *
	 * @return array
	 */
	public function add_slug( $slugs ): array {
		$slugs = (array) $slugs;

		if ( ! in_array( self::SLUG, $slugs, true ) ) {
			$slugs[] = self::SLUG;
		}

		return $slugs;
	}

	/**
	 * Offer S3 for Backup Log uploads once it is set up.
	 *
	 * @param array $slugs Destination slugs.
	 *
	 * @return array
	 */
	public function add_if_configured( $slugs ): array {
		return S3Compatible::is_configured( Plugin::get_settings() ) ? $this->add_slug( $slugs ) : (array) $slugs;
	}

	/**
	 * Grey out the destination card until the bucket and keys are entered.
	 *
	 * @param bool   $disabled Whether the card is greyed out.
	 * @param string $slug     Destination slug.
	 * @param array  $settings Plugin settings.
	 *
	 * @return bool
	 */
	public function needs_setup( $disabled, $slug, $settings ): bool {
		if ( self::SLUG !== $slug ) {
			return (bool) $disabled;
		}

		return ! S3Compatible::is_configured( (array) $settings );
	}

	/**
	 * Read the Manual Backup choice.
	 *
	 * @param array $destinations Destinations chosen so far.
	 * @param array $post         Sanitized request data.
	 *
	 * @return array
	 */
	public function parse_destinations( $destinations, $post ): array {
		$destinations = (array) $destinations;

		if ( isset( $post['storage_s3compatible'] ) && filter_var( $post['storage_s3compatible'], FILTER_VALIDATE_BOOLEAN ) ) {
			$destinations = $this->add_slug( $destinations );
		}

		return $destinations;
	}

	/**
	 * Provider built from the saved settings.
	 *
	 * @return S3Compatible|WP_Error
	 */
	private function provider() {
		$s3   = new S3Compatible();
		$auth = $s3->authenticate( S3Compatible::credentials_from_settings( Plugin::get_settings() ) );

		return is_wp_error( $auth ) ? $auth : $s3;
	}

	/**
	 * Check the destination before a backup is built.
	 *
	 * @param WP_Error|null $error       Earlier answer.
	 * @param string        $destination Destination slug.
	 *
	 * @return WP_Error|null
	 */
	public function preflight( $error, $destination ) {
		if ( self::SLUG !== $destination ) {
			return $error;
		}

		$s3 = $this->provider();

		if ( ! is_wp_error( $s3 ) ) {
			$s3 = $s3->check_access();
		}

		if ( is_wp_error( $s3 ) ) {
			Logger::error( 'Pre-flight failed: S3 - ' . $s3->get_error_message() );

			return new WP_Error(
				$s3->get_error_code(),
				sprintf(
					/* translators: %s: error message */
					__( 'S3 storage cannot be used: %s', 'backupease' ),
					$s3->get_error_message()
				)
			);
		}

		return null;
	}

	/**
	 * Answer the Test connection button with the values in the form.
	 *
	 * Plugin::ajax_test_storage() has already checked the nonce and the capability.
	 * A blank secret means the saved one.
	 *
	 * @param bool   $handled  Whether another handler answered.
	 * @param string $provider Destination slug.
	 *
	 * @return bool
	 */
	public function handle_test( $handled, $provider ): bool {
		if ( self::SLUG !== $provider ) {
			return (bool) $handled;
		}

		$saved       = S3Compatible::credentials_from_settings( Plugin::get_settings() );
		$credentials = [];

		foreach ( [ 'endpoint', 'region', 'bucket', 'access_key', 'secret_key', 'path' ] as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in Plugin::ajax_test_storage().
			$value                 = isset( $_POST[ 's3_' . $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ 's3_' . $field ] ) ) : $saved[ $field ];
			$credentials[ $field ] = ( 'secret_key' === $field && '' === $value ) ? $saved['secret_key'] : $value;
		}

		$s3     = new S3Compatible();
		$result = $s3->authenticate( $credentials );

		if ( ! is_wp_error( $result ) ) {
			$result = $s3->test_connection();
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				[
					'code'    => $result->get_error_code(),
					'message' => esc_html( $result->get_error_message() ),
				]
			);
		}

		wp_send_json_success( [ 'message' => esc_html__( 'S3 connection is working. A test file was written, read back and deleted.', 'backupease' ) ] );

		return true;
	}

	/**
	 * Upload the backup during a run, resuming across calls.
	 *
	 * Each call sends parts until the request's time budget is used, keeps the
	 * multipart session in the state and returns; the engine calls again until
	 * `s3compatible_complete` is set. WP-CLI runs have no budget.
	 *
	 * @param array|null $result      Earlier handler's answer.
	 * @param string     $destination Destination slug.
	 * @param array      $state       Backup state.
	 *
	 * @return array|null
	 */
	public function upload( $result, $destination, $state ) {
		if ( self::SLUG !== $destination ) {
			return $result;
		}

		$state = (array) $state;
		$s3    = $this->provider();

		if ( is_wp_error( $s3 ) ) {
			return array_merge( $state, [ 'status' => 'error', 'error' => $s3->get_error_message() ] );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$deadline = PHP_INT_MAX;
		} else {
			$config   = BackupEngine::get_instance()->get_aggressiveness_config();
			$deadline = time() + max( 10, (int) ( $config['max_execution_time'] ?? 20 ) );
		}

		foreach ( [ 'db', 'zip' ] as $type ) {
			$file      = (string) ( $state[ $type . '_file' ] ?? '' );
			$key_field = self::SLUG . '_' . $type . '_key';

			if ( '' === $file || ! file_exists( $file ) || ! empty( $state[ $key_field ] ) ) {
				continue;
			}

			$session = (array) ( $state[ self::SLUG . '_session' ] ?? [] );

			if ( ( $session['file'] ?? '' ) !== $file ) {
				$session = $s3->start_upload_session( $file, basename( $file ) );

				if ( is_wp_error( $session ) ) {
					return array_merge( $state, [ 'status' => 'error', 'error' => $session->get_error_message() ] );
				}

				Logger::info( sprintf( 'S3: uploading %s', basename( $file ) ) );
			}

			$next = $s3->upload_step( $session, $deadline );

			if ( is_wp_error( $next ) ) {
				$s3->abort_upload( $session );

				return array_merge(
					$state,
					[
						self::SLUG . '_session' => [],
						'status'                => 'error',
						'error'                 => $next->get_error_message(),
					]
				);
			}

			if ( empty( $next['done'] ) ) {
				$state[ self::SLUG . '_session' ] = $next;

				return $state;
			}

			$state[ $key_field ]              = $next['key'];
			$state[ self::SLUG . '_session' ] = [];

			if ( time() >= $deadline ) {
				return $state;
			}
		}

		$state[ self::SLUG . '_complete' ] = true;

		return $state;
	}

	/**
	 * Abort an unfinished multipart upload when the run fails or is cancelled.
	 *
	 * Without this the parts already sent stay in the bucket, unseen and billed.
	 *
	 * @param string $error Error message.
	 * @param array  $state Backup state.
	 *
	 * @return void
	 */
	public function abort_session( $error, $state ): void {
		unset( $error );

		$session = (array) ( ( (array) $state )[ self::SLUG . '_session' ] ?? [] );

		if ( empty( $session['upload_id'] ) ) {
			return;
		}

		$s3 = $this->provider();

		if ( is_wp_error( $s3 ) ) {
			return;
		}

		$s3->abort_upload( $session );
	}

	/**
	 * Keep the object keys on the backup record, for restore, retention and delete.
	 *
	 * @param int   $backup_id Backup post ID.
	 * @param array $state     Backup state.
	 *
	 * @return void
	 */
	public function save_keys( $backup_id, $state ): void {
		$backup_id = (int) $backup_id;

		if ( $backup_id <= 0 || ! is_array( $state ) ) {
			return;
		}

		foreach ( [ 'db', 'zip' ] as $type ) {
			$key = (string) ( $state[ self::SLUG . '_' . $type . '_key' ] ?? '' );

			if ( '' !== $key ) {
				update_post_meta( $backup_id, '_backupease_' . self::SLUG . '_' . $type . '_key', $key );
			}
		}
	}

	/**
	 * Upload an existing backup from the Backup Log. Runs in the background worker.
	 *
	 * @param array|null $result    Earlier handler's answer.
	 * @param string     $provider  Destination slug.
	 * @param int        $backup_id Backup post ID.
	 * @param string     $db_file   Database file, may be empty.
	 * @param string     $zip_file  Files archive, may be empty.
	 *
	 * @return array|null [ 'success' => bool, 'error' => string ].
	 */
	public function retry_upload( $result, $provider, $backup_id, $db_file, $zip_file ) {
		if ( self::SLUG !== $provider ) {
			return $result;
		}

		$backup_id = (int) $backup_id;
		$s3        = $this->provider();

		if ( is_wp_error( $s3 ) ) {
			return [
				'success' => false,
				'error'   => $s3->get_error_message(),
			];
		}

		$files = [];
		foreach ( [ 'db' => (string) $db_file, 'zip' => (string) $zip_file ] as $type => $file ) {
			if ( '' !== $file && file_exists( $file ) ) {
				$files[ $type ] = $file;
			}
		}

		$total = 0;
		foreach ( $files as $file ) {
			$total += (int) filesize( $file );
		}

		$done_before = 0;

		foreach ( $files as $type => $file ) {
			$base   = $done_before;
			$upload = $s3->upload_file(
				$file,
				basename( $file ),
				[
					'backup_id'   => $backup_id,
					'on_progress' => function ( int $uploaded ) use ( $backup_id, $base, $total ): void {
						$this->write_progress( $backup_id, $base + $uploaded, $total );
					},
				]
			);

			if ( is_wp_error( $upload ) ) {
				Logger::error( sprintf( 'S3 upload of backup #%d failed: %s', $backup_id, $upload->get_error_message() ) );

				return [
					'success' => false,
					'error'   => $upload->get_error_message(),
				];
			}

			update_post_meta( $backup_id, '_backupease_' . self::SLUG . '_' . $type . '_key', $upload['id'] );
			$done_before += (int) $upload['size'];
		}

		Logger::info( sprintf( 'Backup #%d uploaded to S3', $backup_id ) );

		return [
			'success' => true,
			'error'   => '',
		];
	}

	/**
	 * Write the Backup Log card's progress record.
	 *
	 * @param int $backup_id Backup post ID.
	 * @param int $uploaded  Bytes sent.
	 * @param int $total     Bytes to send.
	 *
	 * @return void
	 */
	private function write_progress( int $backup_id, int $uploaded, int $total ): void {
		if ( Plugin::is_upload_cancelled( $backup_id, self::SLUG ) ) {
			return;
		}

		set_transient(
			Plugin::upload_progress_key( $backup_id, self::SLUG ),
			Msg::attach(
				[
					'status'   => 'uploading',
					'progress' => $total > 0 ? round( min( 100.0, $uploaded / $total * 100.0 ), 1 ) : 0,
					'phase'    => Msg::t(
						/* translators: 1: uploaded bytes, 2: total bytes */
						static fn() => __( 'Uploading to S3: %1$s / %2$s', 'backupease' ),
						Msg::bytes( $uploaded ),
						Msg::bytes( $total )
					),
					'uploaded' => $uploaded,
					'total'    => $total,
				]
			),
			7200
		);
	}

	/**
	 * Object key of one part of a backup.
	 *
	 * Backups uploaded by this plugin store the key. For older records the key is
	 * built from the file name and the current folder setting.
	 *
	 * @param int    $backup_id Backup post ID.
	 * @param string $type      Either 'db' or 'zip'.
	 * @param string $file      Local file path from the record, used when no key is stored.
	 *
	 * @return string Object key, or '' when unknown.
	 */
	private function object_key( int $backup_id, string $type, string $file = '' ): string {
		$key = (string) get_post_meta( $backup_id, '_backupease_' . self::SLUG . '_' . $type . '_key', true );

		if ( '' !== $key ) {
			return $key;
		}

		if ( '' === $file ) {
			$file = (string) get_post_meta( $backup_id, '_backupease_' . $type . '_file', true );
		}

		if ( '' === $file ) {
			return '';
		}

		return S3Compatible::clean_prefix( (string) ( Plugin::get_settings()['s3_path'] ?? '' ) ) . basename( str_replace( '\\', '/', $file ) );
	}

	/**
	 * Object key for a backup the restore is about to fetch.
	 *
	 * @param string $id       Earlier answer.
	 * @param array  $backup   Backup record.
	 * @param string $type     Either 'db' or 'zip'.
	 * @param string $provider Destination slug.
	 *
	 * @return string
	 */
	public function remote_file_id( $id, $backup, $type, $provider ): string {
		if ( '' !== (string) $id || self::SLUG !== $provider || ! is_array( $backup ) ) {
			return (string) $id;
		}

		if ( ! in_array( self::SLUG, (array) ( $backup['storage_locations'] ?? [] ), true ) ) {
			return '';
		}

		return $this->object_key( (int) ( $backup['id'] ?? 0 ), (string) $type, (string) ( $backup[ $type . '_file' ] ?? '' ) );
	}

	/**
	 * Download part of a backup for a restore, stopping at the deadline.
	 *
	 * @param mixed  $handled     Earlier answer.
	 * @param string $provider    Destination slug.
	 * @param array  $backup      Backup record.
	 * @param string $type        Either 'db' or 'zip'.
	 * @param string $destination Local file to write.
	 * @param int    $offset      Byte to resume from.
	 * @param int    $deadline    Unix time to stop by.
	 *
	 * @return mixed [ 'offset', 'total', 'done' ] or WP_Error.
	 */
	public function download( $handled, $provider, $backup, $type, $destination, $offset, $deadline ) {
		if ( self::SLUG !== $provider ) {
			return $handled;
		}

		$key = $this->remote_file_id( '', $backup, $type, $provider );
		if ( '' === $key ) {
			return new WP_Error( 'file_unavailable', __( 'This part of the backup is not in the S3 bucket.', 'backupease' ) );
		}

		$s3 = $this->provider();
		if ( is_wp_error( $s3 ) ) {
			return $s3;
		}

		$offset = (int) $offset;
		$total  = 0;

		do {
			$chunk = $s3->download_chunk( $key, (string) $destination, $offset );

			if ( is_wp_error( $chunk ) ) {
				return $chunk;
			}

			$offset += $chunk['written'];
			$total   = $chunk['total'];
			$done    = 0 === $chunk['written'] || $offset >= $total;
		} while ( ! $done && time() < (int) $deadline );

		return [
			'offset' => $offset,
			'total'  => $total,
			'done'   => $done,
		];
	}

	/**
	 * Delete a backup's files from the bucket.
	 *
	 * @param mixed  $handled  Earlier answer.
	 * @param int    $post_id  Backup post ID.
	 * @param string $provider Destination slug.
	 *
	 * @return mixed True, or WP_Error.
	 */
	public function delete( $handled, $post_id, $provider ) {
		if ( self::SLUG !== $provider ) {
			return $handled;
		}

		$s3 = $this->provider();
		if ( is_wp_error( $s3 ) ) {
			return $s3;
		}

		foreach ( [ 'db', 'zip' ] as $type ) {
			$key = $this->object_key( (int) $post_id, $type );

			if ( '' === $key ) {
				continue;
			}

			$result = $s3->delete_file( $key );

			if ( is_wp_error( $result ) && 'not_found' !== $result->get_error_code() ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Store the secret encrypted and tidy the endpoint after a settings save.
	 *
	 * The secret field is posted as `backupease_s3_secret`, outside the settings
	 * array, so it never reaches the option in plain text. A blank one keeps the
	 * saved secret.
	 *
	 * @param array $settings Validated settings that were saved.
	 * @param array $parsed   Whole parsed form.
	 *
	 * @return void
	 */
	public function on_settings_saved( $settings, $parsed ): void {
		if ( ! Plugin::can_manage_backups() ) {
			return;
		}

		$settings = Plugin::get_settings();
		$changed  = false;

		$secret = isset( $parsed['backupease_s3_secret'] ) && is_string( $parsed['backupease_s3_secret'] ) ? trim( sanitize_text_field( $parsed['backupease_s3_secret'] ) ) : '';
		if ( '' !== $secret ) {
			$settings['s3_secret_key'] = Plugin::encrypt_value( $secret );
			$changed                   = true;
		}

		$endpoint = trim( (string) ( $settings['s3_endpoint'] ?? '' ) );
		if ( '' !== $endpoint ) {
			$clean = esc_url_raw( false === strpos( $endpoint, '://' ) ? 'https://' . $endpoint : $endpoint, [ 'http', 'https' ] );
			if ( $clean !== $endpoint ) {
				$settings['s3_endpoint'] = $clean;
				$changed                 = true;
			}
		}

		if ( $changed ) {
			Plugin::save_settings( $settings );
		}
	}

	/**
	 * Destination card in Settings → Storage.
	 *
	 * @param array $settings Plugin settings.
	 *
	 * @return void
	 */
	public function render_settings_card( $settings ): void {
		$checked = ! empty( $settings['storage_s3compatible'] );
		?>
		<div class="<?php echo esc_attr( 'storage-card' . ( $checked ? ' selected' : '' ) ); ?>" data-storage="<?php echo esc_attr( self::SLUG ); ?>">
			<div class="storage-card-check"><?php UiIcons::render( 'check' ); ?></div>
			<div class="storage-card-icon"><?php echo wp_kses( Icons::get( self::SLUG ), Icons::get_allowed_svg_tags() ); ?></div>
			<div class="storage-card-label"><?php esc_html_e( 'S3 Compatible', 'backupease' ); ?></div>
			<input type="checkbox" id="storage-s3compatible" name="backupease[storage_s3compatible]" value="1" data-show-section="#s3compatible-settings, #s3compatible-retention-settings" style="display: none;" <?php checked( $checked ); ?> />
		</div>
		<?php
	}

	/**
	 * Destination card on the Manual Backup tab.
	 *
	 * @param array $settings Plugin settings.
	 *
	 * @return void
	 */
	public function render_manual_card( $settings ): void {
		$ready = S3Compatible::is_configured( (array) $settings );
		?>
		<div class="<?php echo esc_attr( 'storage-card' . ( $ready ? '' : ' needs-setup' ) ); ?>" data-storage="<?php echo esc_attr( self::SLUG ); ?>">
			<div class="storage-card-check"><?php UiIcons::render( 'check' ); ?></div>
			<div class="storage-card-icon"><?php echo wp_kses( Icons::get( self::SLUG ), Icons::get_allowed_svg_tags() ); ?></div>
			<div class="storage-card-label"><?php esc_html_e( 'S3 Compatible', 'backupease' ); ?></div>
			<?php if ( ! $ready ) { ?>
				<div class="storage-card-warn" role="img" title="<?php esc_attr_e( 'Not set up', 'backupease' ); ?>" aria-label="<?php esc_attr_e( 'Not set up', 'backupease' ); ?>"><?php UiIcons::render( 'unplug' ); ?></div>
			<?php } ?>
			<input type="checkbox" id="backup-storage-s3compatible" style="display:none;" <?php disabled( ! $ready ); ?> />
		</div>
		<?php
	}

	/**
	 * S3 settings, shown under Settings → Storage while the destination is selected.
	 *
	 * @param array $settings Plugin settings.
	 *
	 * @return void
	 */
	public function render_settings_section( $settings ): void {
		$settings   = (array) $settings;
		$checked    = ! empty( $settings['storage_s3compatible'] );
		$configured = S3Compatible::is_configured( $settings );
		$has_secret = '' !== (string) ( $settings['s3_secret_key'] ?? '' );

		$status = $configured
			? [
				'state'       => 'saved',
				'title'       => __( 'Settings saved', 'backupease' ),
				'description' => __( 'Click Test connection to check that BackupEase can write to the bucket.', 'backupease' ),
			]
			: [
				'state'       => 'unconfigured',
				'title'       => __( 'Setup not finished', 'backupease' ),
				'description' => __( 'Enter the bucket and an access key below, then save.', 'backupease' ),
			];

		$fields = [
			's3_endpoint'   => [
				'label'       => __( 'Endpoint', 'backupease' ),
				'placeholder' => 'https://s3.us-west-004.backblazeb2.com',
				'help'        => __( 'The S3 address your provider gives you. Leave empty for Amazon S3.', 'backupease' ),
			],
			's3_region'     => [
				'label'       => __( 'Region', 'backupease' ),
				'placeholder' => 'us-east-1',
				'help'        => __( 'For example us-east-1. Cloudflare R2 uses auto.', 'backupease' ),
			],
			's3_bucket'     => [
				'label'       => __( 'Bucket', 'backupease' ),
				'placeholder' => 'my-backups',
				'help'        => '',
			],
			's3_access_key' => [
				'label'       => __( 'Access Key ID', 'backupease' ),
				'placeholder' => '',
				'help'        => '',
			],
		];
		?>
		<div id="s3compatible-settings" style="<?php echo esc_attr( $checked ? '' : 'display: none;' ); ?>">
			<div class="backupease-card pwp-form-card">
				<div class="backupease-card-header pwp-form-card-head">
					<?php echo wp_kses( Icons::get( self::SLUG ), Icons::get_allowed_svg_tags() ); ?>
					<h3 class="card-label"><?php esc_html_e( 'S3 Compatible Settings', 'backupease' ); ?></h3>
				</div>
				<div class="backupease-card-body pwp-form-card-body">
					<?php Plugin::render_provider_status_banner( $status ); ?>

					<ol class="description">
						<li><?php esc_html_e( 'Create a bucket with your provider, for example Amazon S3, Backblaze B2, Wasabi, Cloudflare R2 or DigitalOcean Spaces.', 'backupease' ); ?></li>
						<li><?php esc_html_e( 'Create an access key that can read, write and delete files in that bucket.', 'backupease' ); ?></li>
						<li><?php esc_html_e( 'Enter the details below, click Save Settings, then Test connection.', 'backupease' ); ?></li>
					</ol>

					<?php foreach ( $fields as $name => $field ) { ?>
						<div class="pwp-field-group">
							<label class="pwp-field-label" for="<?php echo esc_attr( 'backupease-' . $name ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
							<input type="text" id="<?php echo esc_attr( 'backupease-' . $name ); ?>" name="<?php echo esc_attr( 'backupease[' . $name . ']' ); ?>" data-s3-field="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) ( $settings[ $name ] ?? '' ) ); ?>" class="pwp-field-input" placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>" autocomplete="off" spellcheck="false" dir="ltr" />
							<?php if ( '' !== $field['help'] ) { ?>
								<p class="description"><?php echo esc_html( $field['help'] ); ?></p>
							<?php } ?>
						</div>
					<?php } ?>

					<div class="pwp-field-group">
						<label class="pwp-field-label" for="backupease-s3_secret_key"><?php esc_html_e( 'Secret Access Key', 'backupease' ); ?></label>
						<input type="password" id="backupease-s3_secret_key" name="backupease_s3_secret" data-s3-field="s3_secret_key" value="" class="pwp-field-input" autocomplete="new-password" spellcheck="false" dir="ltr"
							<?php if ( $has_secret ) { ?>
								data-saved="1" placeholder="<?php esc_attr_e( 'Saved, leave blank to keep it', 'backupease' ); ?>"
							<?php } ?>
						/>
						<p class="description"><?php esc_html_e( 'Stored encrypted. It is never shown again.', 'backupease' ); ?></p>
					</div>

					<div class="pwp-field-group">
						<label class="pwp-field-label" for="backupease-s3_path"><?php esc_html_e( 'Folder (Optional)', 'backupease' ); ?></label>
						<input type="text" id="backupease-s3_path" name="backupease[s3_path]" data-s3-field="s3_path" value="<?php echo esc_attr( (string) ( $settings['s3_path'] ?? '' ) ); ?>" class="pwp-field-input" placeholder="backups/my-site" autocomplete="off" spellcheck="false" dir="ltr" />
						<p class="description"><?php esc_html_e( 'Backups are stored in this folder of the bucket. Leave empty for the top of the bucket.', 'backupease' ); ?></p>
					</div>

					<div class="pwp-field-group">
						<div>
							<button type="button" id="backupease-s3-test" class="pwp-btn-sm" data-testing-label="<?php esc_attr_e( 'Testing...', 'backupease' ); ?>">
								<?php UiIcons::render( 'check' ); ?>
								<?php esc_html_e( 'Test connection', 'backupease' ); ?>
							</button>
						</div>
						<div id="backupease-s3-test-result" class="pwp-alert" role="status" aria-live="polite" hidden></div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * S3 retention rule, under Settings → Retention while the destination is selected.
	 *
	 * @param array $settings Plugin settings.
	 *
	 * @return void
	 */
	public function render_retention_section( $settings ): void {
		$settings = (array) $settings;
		$checked  = ! empty( $settings['storage_s3compatible'] );
		$policy   = (string) ( $settings['retention_s3compatible_policy'] ?? 'count' );
		?>
		<div class="backupease-card pwp-form-card" id="s3compatible-retention-settings" style="<?php echo esc_attr( $checked ? '' : 'display: none;' ); ?>">
			<div class="backupease-card-header pwp-form-card-head">
				<?php UiIcons::render( 'database', 'be-icon' ); ?>
				<h3 class="card-label"><?php esc_html_e( 'S3 Retention', 'backupease' ); ?></h3>
			</div>
			<div class="backupease-card-body pwp-form-card-body">
				<p><?php esc_html_e( 'Settings apply when S3 Compatible is selected as a storage destination.', 'backupease' ); ?></p>

				<div class="pwp-field-group">
					<label class="backupease-checkbox-label pwp-checkbox-label">
						<input type="checkbox" name="backupease[retention_s3compatible_enabled]" id="retention-s3compatible-enabled" value="1" <?php checked( ! empty( $settings['retention_s3compatible_enabled'] ?? true ) ); ?> />
						<?php esc_html_e( 'Automatically delete old backups from the S3 bucket', 'backupease' ); ?>
					</label>
				</div>

				<div class="pwp-field-group">
					<label class="pwp-field-label" for="retention-s3compatible-policy"><?php esc_html_e( 'Retention Policy', 'backupease' ); ?></label>
					<select name="backupease[retention_s3compatible_policy]" id="retention-s3compatible-policy" class="pwp-field-select">
						<option value="count" <?php selected( $policy, 'count' ); ?>><?php esc_html_e( 'Keep by Count', 'backupease' ); ?></option>
						<option value="days" <?php selected( $policy, 'days' ); ?>><?php esc_html_e( 'Keep by Age (Days)', 'backupease' ); ?></option>
						<option value="both" <?php selected( $policy, 'both' ); ?>><?php esc_html_e( 'Keep by Count AND Age', 'backupease' ); ?></option>
					</select>
				</div>

				<div class="pwp-field-group">
					<label class="pwp-field-label" for="retention-s3compatible-count"><?php esc_html_e( 'Number of Backups to Keep', 'backupease' ); ?></label>
					<input type="number" name="backupease[retention_s3compatible_count]" id="retention-s3compatible-count" value="<?php echo esc_attr( (string) ( $settings['retention_s3compatible_count'] ?? 5 ) ); ?>" min="1" max="100" class="pwp-field-input" />
				</div>

				<div class="pwp-field-group">
					<label class="pwp-field-label" for="retention-s3compatible-days"><?php esc_html_e( 'Maximum Age (Days)', 'backupease' ); ?></label>
					<input type="number" name="backupease[retention_s3compatible_days]" id="retention-s3compatible-days" value="<?php echo esc_attr( (string) ( $settings['retention_s3compatible_days'] ?? 30 ) ); ?>" min="1" max="365" class="pwp-field-input" />
				</div>
			</div>
		</div>
		<?php
	}
}
