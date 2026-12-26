<?php
namespace BackupEase\Restore;

use BackupEase\Logger;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.Security.EscapeOutput -- The emergency restore page runs without WordPress. Every request is checked against the access record and a form token instead of a nonce, every value is checked by shape before use, and all output goes through e(), which is htmlspecialchars().

defined( 'ABSPATH' ) || exit;

/**
 * EmergencyPage Class
 *
 * The emergency restore page: sign in, choose a backup, watch it restore, then keep
 * or undo it.
 *
 * Nobody gets past the first check without a live access record and either the link
 * token or the session cookie it was exchanged for. Anything else gets a 404 with no
 * body, the same answer as for a file that is not there.
 */
final class EmergencyPage {

	/**
	 * Longest sign in name accepted. A WordPress login or email is never longer.
	 */
	private const MAX_LOGIN_LENGTH = 100;

	/**
	 * The site.
	 *
	 * @var EmergencySite
	 */
	private EmergencySite $site;

	/**
	 * The access record.
	 *
	 * @var EmergencyAccess
	 */
	private EmergencyAccess $access;

	/**
	 * The restore runner, once signed in.
	 *
	 * @var EmergencyRunner|null
	 */
	private ?EmergencyRunner $runner = null;

	/**
	 * The session id from the cookie, once checked.
	 *
	 * @var string
	 */
	private string $session = '';

	/**
	 * URL path of this script, from the request.
	 *
	 * @var string
	 */
	private string $script_path = '';

	/**
	 * Handle the request and end it.
	 *
	 * @param string $plugin_dir This plugin's folder.
	 *
	 * @return void
	 */
	public static function handle( string $plugin_dir ): void {
		self::send_headers();

		$method = (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );

		if ( ! in_array( $method, [ 'GET', 'POST' ], true ) ) {
			self::not_found();
		}

		$script_path = self::get_script_path();
		$site        = '' !== $script_path ? EmergencySite::discover( $plugin_dir ) : null;

		if ( null === $site ) {
			self::not_found();
		}

		$access = new EmergencyAccess( $site->staging_dir );

		if ( null === $access->read() ) {
			self::not_found();
		}

		$page              = new self();
		$page->site        = $site;
		$page->access      = $access;
		$page->script_path = $script_path;

		$site->load_translations();
		Logger::use_handler( [ $page, 'write_log' ] );
		SqlImporter::use_database( $site->db );

		$page->route( 'POST' === $method );
	}

	/**
	 * Write a log entry to the plugin's log, in the site's time zone.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 *
	 * @return void
	 */
	public function write_log( string $level, string $message ): void {
		static $zone = null;

		if ( null === $zone ) {
			$zone = $this->get_time_zone();
		}

		$time = new \DateTime( 'now', $zone );

		file_put_contents(
			$this->site->staging_dir . '/backupease.log',
			sprintf( "[%s] [%s] %s\n", $time->format( 'Y-m-d H:i:s' ), $level, $message ),
			FILE_APPEND | LOCK_EX
		);
	}

	/**
	 * Send the request where it belongs.
	 *
	 * @param bool $is_post Whether this is a form post.
	 *
	 * @return void
	 */
	private function route( bool $is_post ): void {
		$cookie = (string) ( $_COOKIE[ EmergencyAccess::COOKIE_NAME ] ?? '' );

		if ( '' !== $cookie && $this->access->check_session( $cookie ) ) {
			$this->session = $cookie;
			$this->runner  = new EmergencyRunner( $this->site );

			if ( $is_post ) {
				$this->handle_action();
			}

			$this->render_signed_in();
		}

		$token = (string) ( $is_post ? ( $_POST['token'] ?? '' ) : ( $_GET['token'] ?? '' ) );

		if ( ! $this->access->check_token( $token ) ) {
			self::not_found();
		}

		if ( $is_post ) {
			$this->sign_in( $token );
		}

		$this->render_sign_in( $token, '' );
	}

	/**
	 * Check a sign in and, when it is right, swap the link for a session.
	 *
	 * @param string $token Link token, already checked.
	 *
	 * @return void
	 */
	private function sign_in( string $token ): void {
		$login    = trim( (string) ( $_POST['log'] ?? '' ) );
		$password = (string) ( $_POST['pwd'] ?? '' );
		$user_id  = 0;
		$left     = $this->access->begin_attempt( $token );

		if ( null === $left ) {
			self::not_found();
		}

		if ( strlen( $login ) <= self::MAX_LOGIN_LENGTH ) {
			$user_id = $this->check_credentials( $login, $password );
		} else {
			PasswordCheck::waste_time( $password );
		}

		if ( 0 === $user_id ) {
			Logger::warning( sprintf( 'Emergency restore: a sign in through the emergency link failed, from %s.', self::get_ip() ) );

			if ( 0 === $left ) {
				$this->access->close_link( $token );

				Logger::warning( 'Emergency restore: the emergency link was deleted after too many failed sign ins.' );

				$this->render_message(
					__( 'Link closed', 'backupease' ),
					__( 'Too many wrong attempts, so this link no longer works. Make a new one from BackupEase settings, or with WP-CLI: wp backupease emergency-link', 'backupease' )
				);
			}

			$this->render_sign_in(
				$token,
				sprintf(
					/* translators: %d: number of attempts left */
					__( 'Those details are not right, or that account is not an administrator. Attempts left: %d', 'backupease' ),
					$left
				)
			);
		}

		$session = $this->access->start_session();

		if ( null === $session ) {
			self::not_found();
		}

		$this->set_session_cookie( $session, time() + EmergencyAccess::SESSION_MAX );

		Logger::info(
			-1 === $user_id
				? sprintf( 'Emergency restore: signed in with the database password, from %s.', self::get_ip() )
				: sprintf( 'Emergency restore: user #%d signed in, from %s.', $user_id, self::get_ip() )
		);

		$this->redirect();
	}

	/**
	 * Check a name and password against the site's users.
	 *
	 * Only an account that can manage options gets in. When the users table cannot be
	 * read at all, the database password from wp-config.php is asked for instead.
	 *
	 * @param string $login    Username or email.
	 * @param string $password Password.
	 *
	 * @return int User id, -1 for the database password, 0 for no.
	 */
	private function check_credentials( string $login, string $password ): int {
		if ( ! $this->can_read_users() ) {
			$expected = (string) ( $this->site->config['DB_PASSWORD'] ?? '' );

			if ( '' === $expected || '' === $password ) {
				PasswordCheck::waste_time( $password );

				return 0;
			}

			PasswordCheck::waste_time( $password );

			return hash_equals( $expected, $password ) ? -1 : 0;
		}

		if ( '' === $login || '' === $password ) {
			PasswordCheck::waste_time( $password );

			return 0;
		}

		$db    = $this->site->db;
		$table = '`' . $db->escape( $db->users ) . '`';
		$rows  = $db->get_results( $db->prepare( 'SELECT ID, user_pass FROM ' . $table . ' WHERE user_login = %s LIMIT 1', $login ) );

		if ( empty( $rows ) && false !== strpos( $login, '@' ) ) {
			$rows = $db->get_results( $db->prepare( 'SELECT ID, user_pass FROM ' . $table . ' WHERE user_email = %s LIMIT 1', $login ) );
		}

		if ( empty( $rows ) ) {
			PasswordCheck::waste_time( $password );

			return 0;
		}

		$user_id = (int) $rows[0]['ID'];

		if ( ! PasswordCheck::matches_wordpress( $password, (string) $rows[0]['user_pass'] ) ) {
			return 0;
		}

		return $this->is_administrator( $user_id ) ? $user_id : 0;
	}

	/**
	 * Whether a user can manage options, read the way WordPress reads it.
	 *
	 * A capability granted or refused to the user directly wins. Otherwise any role
	 * the user holds that grants it is enough. When the roles cannot be read, only the
	 * administrator role is trusted.
	 *
	 * @param int $user_id User id.
	 *
	 * @return bool
	 */
	private function is_administrator( int $user_id ): bool {
		$db   = $this->site->db;
		$raw  = $db->get_var( $db->prepare( 'SELECT meta_value FROM `' . $db->escape( $db->usermeta ) . '` WHERE user_id = %d AND meta_key = %s LIMIT 1', $user_id, $db->prefix . 'capabilities' ) );
		$caps = self::unserialize_array( $raw );

		if ( empty( $caps ) ) {
			return false;
		}

		if ( array_key_exists( 'manage_options', $caps ) ) {
			return (bool) $caps['manage_options'];
		}

		$roles = self::unserialize_array( $this->site->get_option( $db->prefix . 'user_roles' ) );

		if ( empty( $roles ) ) {
			return ! empty( $caps['administrator'] );
		}

		foreach ( $caps as $role => $granted ) {
			if ( $granted && ! empty( $roles[ $role ]['capabilities']['manage_options'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the users tables can be read, which decides how people sign in.
	 *
	 * @return bool
	 */
	private function can_read_users(): bool {
		$db = $this->site->db;

		if ( null === $db ) {
			return false;
		}

		$users = $db->get_var( 'SELECT COUNT(*) FROM `' . $db->escape( $db->users ) . '`' );
		$meta  = $db->get_var( 'SELECT COUNT(*) FROM `' . $db->escape( $db->usermeta ) . '`' );

		return null !== $users && null !== $meta && (int) $users > 0;
	}

	/**
	 * Run a signed in form post, then answer it.
	 *
	 * @return void
	 */
	private function handle_action(): void {
		$posted = (string) ( $_POST['_csrf'] ?? '' );

		if ( ! hash_equals( EmergencyAccess::csrf_token( $this->session ), $posted ) || ! self::origin_matches() ) {
			self::not_found();
		}

		$action = (string) ( $_POST['action'] ?? '' );
		$ajax   = '1' === (string) ( $_POST['ajax'] ?? '' );

		switch ( $action ) {
			case 'start':
				$result = $this->runner->start(
					(int) ( $_POST['backup_id'] ?? 0 ),
					'1' === (string) ( $_POST['include_db'] ?? '' ),
					'1' === (string) ( $_POST['include_files'] ?? '' )
				);

				if ( is_wp_error( $result ) ) {
					$this->render_signed_in( $result->get_error_message() );
				}

				$this->redirect();
				break;

			case 'step':
				$before = $this->runner->get_state();
				$result = $this->runner->run();
				$undone = is_array( $before ) && 'undoing' === $before['status'] && 'idle' === $result['status'];

				if ( $ajax ) {
					$this->send_json( $result + [ 'undone' => $undone ] );
				}

				$this->redirect( $undone ? 'undone' : '' );
				break;

			case 'cancel':
				$this->runner->cancel();

				if ( $ajax ) {
					$this->send_json( [ 'cancelled' => true ] );
				}

				$this->redirect();
				break;

			case 'undo':
				$result = $this->runner->undo();

				if ( is_wp_error( $result ) ) {
					$this->render_signed_in( $result->get_error_message() );
				}

				$this->redirect();
				break;

			case 'keep':
				$this->runner->keep();
				$this->close_access();

				Logger::info( 'Emergency restore: the emergency link was closed after the restore was kept.' );

				$this->render_message(
					__( 'Restore kept', 'backupease' ),
					__( 'Restore kept. The old copy has been cleared away. This emergency link is now closed. Make a new one from BackupEase settings if you need it again.', 'backupease' ),
					$this->get_home_url()
				);
				break;

			case 'dismiss':
				$this->runner->dismiss_error();
				$this->redirect();
				break;

			case 'adopt':
				$this->runner->adopt_stuck_run();
				$this->redirect();
				break;

			case 'sign_out':
				$this->close_access();

				Logger::info( 'Emergency restore: signed out, and the emergency link was closed.' );

				$this->render_message(
					__( 'Signed out', 'backupease' ),
					__( 'You are signed out and this emergency link is closed. Make a new one from BackupEase settings if you need it again.', 'backupease' )
				);
				break;
		}

		self::not_found();
	}

	/**
	 * Show whichever screen fits the state of the run.
	 *
	 * @param string $error Message from the action that brought the person here.
	 *
	 * @return void
	 */
	private function render_signed_in( string $error = '' ): void {
		$this->runner->expire_old_restore();

		$state = $this->runner->get_state();

		if ( is_array( $state ) && EmergencyRunner::DRIVER === ( $state['driver'] ?? '' ) && ! in_array( $state['status'], [ 'idle', 'complete', 'error' ], true ) ) {
			$this->render_progress( $this->runner->get_public_state( $state ) );
		}

		if ( is_array( $state ) && 'complete' === $state['status'] ) {
			$this->render_complete( $this->runner->get_public_state( $state ), $error );
		}

		$this->render_list( is_array( $state ) ? $this->runner->get_public_state( $state ) : null, $error );
	}

	/**
	 * The sign in screen.
	 *
	 * @param string $token Link token.
	 * @param string $error Message to show, or ''.
	 *
	 * @return void
	 */
	private function render_sign_in( string $token, string $error ): void {
		$fallback = ! $this->can_read_users();

		$this->open_page( __( 'Sign in', 'backupease' ) );

		echo '<p>' . self::e( __( 'This page restores a BackupEase backup when WordPress cannot load. Sign in to continue.', 'backupease' ) ) . '</p>';

		if ( '' !== $error ) {
			echo '<div class="be-notice pwp-alert pwp-alert-fail" role="alert">' . self::e( $error ) . '</div>';
		}

		if ( $fallback ) {
			echo '<div class="be-notice pwp-alert pwp-alert-info">' . self::e( __( 'The user accounts in the database cannot be read, so sign in with the database password from wp-config.php instead.', 'backupease' ) ) . '</div>';
		}

		echo '<form method="post" action="' . self::e( $this->get_script_name() ) . '" class="be-form">';
		echo '<input type="hidden" name="token" value="' . self::e( $token ) . '" />';

		if ( ! $fallback ) {
			echo '<div class="pwp-field-group"><label class="pwp-field-label" for="be-log">' . self::e( __( 'Username or email address', 'backupease' ) ) . '</label>';
			echo '<input type="text" id="be-log" class="pwp-field-input" name="log" autocomplete="username" autocapitalize="off" spellcheck="false" maxlength="' . (int) self::MAX_LOGIN_LENGTH . '" required /></div>';
		}

		echo '<div class="pwp-field-group"><label class="pwp-field-label" for="be-pwd">' . self::e( $fallback ? __( 'Database password', 'backupease' ) : __( 'Password', 'backupease' ) ) . '</label>';
		echo '<input type="password" id="be-pwd" class="pwp-field-input" name="pwd" autocomplete="' . ( $fallback ? 'off' : 'current-password' ) . '" required /></div>';
		echo '<p><button type="submit" class="pwp-btn pwp-btn-primary">' . self::e( __( 'Sign in', 'backupease' ) ) . '</button></p>';
		echo '</form>';

		$this->close_page();
	}

	/**
	 * The list of backups to restore from.
	 *
	 * @param array|null $state Public state of the last run, if any.
	 * @param string     $error Message to show, or ''.
	 *
	 * @return void
	 */
	private function render_list( ?array $state, string $error ): void {
		$this->open_page( __( 'Emergency restore', 'backupease' ) );
		$this->render_notice_from_query();

		if ( '' !== $error ) {
			echo '<div class="be-notice pwp-alert pwp-alert-fail" role="alert">' . self::e( $error ) . '</div>';
		}

		if ( null !== $state && 'error' === $state['status'] && '' !== $state['error'] ) {
			echo '<div class="be-notice pwp-alert pwp-alert-fail" role="alert"><p>' . self::e( $state['error'] ) . '</p>';
			echo '<form method="post" action="' . self::e( $this->get_script_name() ) . '">';
			$this->render_form_fields( 'dismiss' );
			echo '<button type="submit" class="pwp-btn pwp-btn-ghost">' . self::e( __( 'Dismiss', 'backupease' ) ) . '</button></form></div>';
		}

		if ( $this->runner->is_wordpress_run_active() ) {
			echo '<div class="be-notice pwp-alert pwp-alert-info">' . self::e( __( 'A restore started from WordPress is running. Wait for it to finish, then reload this page.', 'backupease' ) ) . '</div>';
			$this->render_sign_out();
			$this->close_page();
		}

		if ( $this->runner->is_wordpress_run_stuck() ) {
			$undoing = null !== $state && 'undoing' === $state['status'];

			echo '<div class="be-notice pwp-alert pwp-alert-warn"><p>';
			echo self::e(
				$undoing
					? __( 'An undo started from WordPress stopped partway through. Carry it on from here to finish putting your site back.', 'backupease' )
					: __( 'A restore started from WordPress stopped partway through. Stop it here and your site will be put back the way it was before that restore.', 'backupease' )
			);
			echo '</p><form method="post" action="' . self::e( $this->get_script_name() ) . '">';
			$this->render_form_fields( 'adopt' );
			echo '<button type="submit" class="pwp-btn pwp-btn-primary">' . self::e( $undoing ? __( 'Carry on undoing', 'backupease' ) : __( 'Stop it and put my site back', 'backupease' ) ) . '</button>';
			echo '</form></div>';

			$this->render_sign_out();
			$this->close_page();
		}

		$points  = $this->runner->get_points();
		$blocker = $this->runner->get_blocker();

		if ( null === $this->site->db ) {
			echo '<div class="be-notice pwp-alert pwp-alert-warn">' . self::e( __( 'The database cannot be reached, so only files can be restored from here. Check the database details in wp-config.php, or ask your host.', 'backupease' ) ) . '</div>';
		}

		if ( '' !== $blocker ) {
			echo '<div class="be-notice pwp-alert pwp-alert-info">' . self::e( $blocker ) . '</div>';
		}

		if ( empty( $points ) ) {
			echo '<p>' . self::e( __( 'No backups were found on this server. Only backups stored on the server itself can be restored from this page.', 'backupease' ) ) . '</p>';
			$this->render_sign_out();
			$this->close_page();
		}

		$record   = $this->access->read();
		$selected = (int) ( $record['backup_id'] ?? 0 );
		$ids      = array_column( $points, 'id' );

		if ( ! in_array( $selected, $ids, true ) ) {
			$selected = (int) max( $ids );
		}

		echo '<p>' . self::e( __( 'Choose the backup to put back. While it runs, visitors see a short maintenance message. If anything goes wrong, your site is put back the way it was.', 'backupease' ) ) . '</p>';

		echo '<form method="post" action="' . self::e( $this->get_script_name() ) . '" class="be-form" id="be-start" data-confirm="' . self::e( __( 'Restore this backup now? Your current site will be replaced, and you can undo it afterwards.', 'backupease' ) ) . '"' . $this->confirm_labels() . '>';
		$this->render_form_fields( 'start' );

		echo '<fieldset class="be-points"><legend>' . self::e( __( 'Backups on this server', 'backupease' ) ) . '</legend>';

		foreach ( $points as $point ) {
			$parts = [];

			if ( $point['db_size'] > 0 ) {
				/* translators: %s: file size, such as 12.3 MB */
				$parts[] = sprintf( __( 'database %s', 'backupease' ), self::format_size( $point['db_size'] ) );
			}

			if ( $point['zip_size'] > 0 ) {
				/* translators: %s: file size, such as 12.3 MB */
				$parts[] = sprintf( __( 'files %s', 'backupease' ), self::format_size( $point['zip_size'] ) );
			}

			$id = 'be-point-' . (int) $point['id'];

			echo '<label class="be-point" for="' . self::e( $id ) . '">';
			echo '<input type="radio" name="backup_id" id="' . self::e( $id ) . '" value="' . (int) $point['id'] . '"' . ( $point['id'] === $selected ? ' checked' : '' ) . ' /> ';
			echo '<span class="be-point-date">' . self::e( '' !== $point['date'] ? $point['date'] : '#' . $point['id'] ) . '</span>';

			if ( '' !== $point['label'] ) {
				echo ' <span class="be-point-label">' . self::e( $point['label'] ) . '</span>';
			}

			echo ' <span class="be-point-parts">' . self::e( implode( ', ', $parts ) ) . '</span>';
			echo '</label>';
		}

		echo '</fieldset>';

		echo '<fieldset><legend>' . self::e( __( 'What to restore', 'backupease' ) ) . '</legend>';
		echo '<label><input type="checkbox" name="include_db" value="1"' . ( null !== $this->site->db ? ' checked' : ' disabled' ) . ' /> ' . self::e( __( 'Database', 'backupease' ) ) . '</label>';
		echo '<label><input type="checkbox" name="include_files" value="1" checked /> ' . self::e( __( 'Files', 'backupease' ) ) . '</label>';
		echo '<p class="be-help">' . self::e( __( 'A part the chosen backup does not hold is skipped.', 'backupease' ) ) . '</p>';
		echo '</fieldset>';

		echo '<p><button type="submit" class="pwp-btn pwp-btn-primary"' . ( '' !== $blocker ? ' disabled' : '' ) . '>' . self::e( __( 'Restore this backup', 'backupease' ) ) . '</button></p>';
		echo '</form>';

		$this->render_sign_out();
		$this->close_page();
	}

	/**
	 * The progress screen, which the script on the page moves along.
	 *
	 * Without JavaScript, the Continue button runs one step per click.
	 *
	 * @param array $state Public state.
	 *
	 * @return void
	 */
	private function render_progress( array $state ): void {
		$undoing = 'undoing' === $state['status'];

		$this->open_page( $undoing ? __( 'Undoing the restore', 'backupease' ) : __( 'Restoring', 'backupease' ) );

		echo '<p>' . self::e( __( 'Keep this page open until it finishes. Closing it pauses the work, and opening the page again carries on.', 'backupease' ) ) . '</p>';

		echo '<div class="be-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int) $state['progress'] . '">';
		echo '<div class="be-progress-bar" id="be-bar" data-progress="' . (int) $state['progress'] . '"></div></div>';
		echo '<p class="be-phase" id="be-phase" aria-live="polite">' . self::e( $state['phase'] ) . '</p>';
		echo '<p class="be-phase-error" id="be-net-error" hidden>' . self::e( __( 'The server did not answer. Trying again...', 'backupease' ) ) . '</p>';

		/* translators: 1: files restored so far, 2: files in total */
		$files_label = __( 'Files: %1$s of %2$s', 'backupease' );

		echo '<div class="be-log" id="be-log" role="log" aria-live="off" data-files-label="' . self::e( $files_label ) . '" hidden></div>';

		echo '<form method="post" action="' . self::e( $this->get_script_name() ) . '" id="be-step">';
		$this->render_form_fields( 'step' );
		echo '<button type="submit" class="pwp-btn pwp-btn-primary" id="be-continue">' . self::e( __( 'Continue', 'backupease' ) ) . '</button>';
		echo '</form>';

		if ( ! $undoing ) {
			echo '<form method="post" action="' . self::e( $this->get_script_name() ) . '" id="be-cancel">';
			$this->render_form_fields( 'cancel' );
			echo '<button type="submit" class="pwp-btn pwp-btn-ghost"' . ( $state['cancelled'] ? ' disabled' : '' ) . '>' . self::e( __( 'Cancel and put my site back', 'backupease' ) ) . '</button>';
			echo '</form>';
		}

		$this->close_page();
	}

	/**
	 * The screen after a restore, where it is kept or undone.
	 *
	 * @param array  $state Public state.
	 * @param string $error Message to show, or ''.
	 *
	 * @return void
	 */
	private function render_complete( array $state, string $error ): void {
		$this->open_page( __( 'Restore finished', 'backupease' ) );

		if ( '' !== $error ) {
			echo '<div class="be-notice pwp-alert pwp-alert-fail" role="alert">' . self::e( $error ) . '</div>';
		}

		if ( '' !== $state['undo_error'] ) {
			echo '<div class="be-notice pwp-alert pwp-alert-fail" role="alert">' . self::e(
				sprintf(
					/* translators: %s: reason the undo stopped */
					__( 'The undo stopped: %s You can try it again.', 'backupease' ),
					$state['undo_error']
				)
			) . '</div>';
		}

		echo '<div class="be-notice pwp-alert pwp-alert-success">' . self::e( __( 'Your backup has been restored.', 'backupease' ) ) . '</div>';

		$home = $this->get_home_url();

		if ( '' !== $home ) {
			echo '<p><a href="' . self::e( $home ) . '" target="_blank" rel="noopener noreferrer">' . self::e( __( 'Open your site in a new tab to check it', 'backupease' ) ) . '</a></p>';
		}

		$left_alone  = [];
		$content_dir = basename( rtrim( $this->site->content_dir, '/\\' ) );

		foreach ( [ 'object-cache.php', 'advanced-cache.php', 'db.php' ] as $drop_in ) {
			if ( is_file( $this->site->content_dir . $drop_in ) ) {
				$left_alone[] = $content_dir . '/' . $drop_in;
			}
		}

		if ( ! empty( $left_alone ) ) {
			echo '<div class="be-notice pwp-alert pwp-alert-info">' . self::e(
				sprintf(
					/* translators: %s: file names, separated by commas */
					__( 'The restore does not touch these files: %s. If the site still shows an error or old content, rename them with FTP or your host\'s file manager, and clear the cache from your host\'s control panel.', 'backupease' ),
					implode( ', ', $left_alone )
				)
			) . '</div>';
		}

		if ( ! empty( $state['warnings'] ) ) {
			echo '<details class="be-warnings"><summary>' . self::e( __( 'Notes from the restore', 'backupease' ) ) . '</summary><ul>';

			foreach ( $state['warnings'] as $warning ) {
				echo '<li>' . self::e( $warning ) . '</li>';
			}

			echo '</ul></details>';
		}

		echo '<p>' . self::e( __( 'If the site looks right, keep the restore. If not, undo it to go back to how the site was before. Without a choice, the restore is kept after a day.', 'backupease' ) ) . '</p>';

		echo '<div class="be-actions">';
		echo '<form method="post" action="' . self::e( $this->get_script_name() ) . '">';
		$this->render_form_fields( 'keep' );
		echo '<button type="submit" class="pwp-btn pwp-btn-primary">' . self::e( __( 'Keep the restore', 'backupease' ) ) . '</button>';
		echo '</form>';

		if ( $state['can_undo'] ) {
			echo '<form method="post" action="' . self::e( $this->get_script_name() ) . '" id="be-undo" data-confirm="' . self::e( __( 'Undo the restore and put your site back the way it was?', 'backupease' ) ) . '"' . $this->confirm_labels() . '>';
			$this->render_form_fields( 'undo' );
			echo '<button type="submit" class="pwp-btn pwp-btn-ghost">' . self::e( __( 'Undo the restore', 'backupease' ) ) . '</button>';
			echo '</form>';
		}

		echo '</div>';

		$this->render_sign_out();
		$this->close_page();
	}

	/**
	 * A page with a title and one message, and nothing to do.
	 *
	 * @param string $title   Title.
	 * @param string $message Message.
	 * @param string $link    Address of the site to link to, or ''.
	 *
	 * @return void
	 */
	private function render_message( string $title, string $message, string $link = '' ): void {
		$this->open_page( $title );

		echo '<p>' . self::e( $message ) . '</p>';

		if ( '' !== $link ) {
			echo '<p><a href="' . self::e( $link ) . '">' . self::e( __( 'Go to your site', 'backupease' ) ) . '</a></p>';
		}

		$this->close_page();
	}

	/**
	 * Fixed messages a redirect can ask for. Nothing from the URL is ever shown.
	 *
	 * @return void
	 */
	private function render_notice_from_query(): void {
		if ( 'undone' === (string) ( $_GET['notice'] ?? '' ) ) {
			echo '<div class="be-notice pwp-alert pwp-alert-success">' . self::e( __( 'Your site is back to how it was before the restore.', 'backupease' ) ) . '</div>';
		}
	}

	/**
	 * The sign out button.
	 *
	 * @return void
	 */
	private function render_sign_out(): void {
		echo '<form method="post" action="' . self::e( $this->get_script_name() ) . '" class="be-sign-out">';
		$this->render_form_fields( 'sign_out' );
		echo '<button type="submit" class="be-link-button">' . self::e( __( 'Sign out and close this link', 'backupease' ) ) . '</button>';
		echo '</form>';
	}

	/**
	 * Button labels for the in-page question a data-confirm form asks before it posts.
	 *
	 * @return string Attributes, escaped, each with a leading space.
	 */
	private function confirm_labels(): string {
		return ' data-confirm-yes="' . self::e( __( 'Yes, continue', 'backupease' ) ) . '" data-confirm-no="' . self::e( __( 'Cancel', 'backupease' ) ) . '"';
	}

	/**
	 * The hidden fields every signed in form carries.
	 *
	 * @param string $action Action.
	 *
	 * @return void
	 */
	private function render_form_fields( string $action ): void {
		echo '<input type="hidden" name="action" value="' . self::e( $action ) . '" />';
		echo '<input type="hidden" name="_csrf" value="' . self::e( EmergencyAccess::csrf_token( $this->session ) ) . '" />';
	}

	/**
	 * Start the page.
	 *
	 * @param string $title Title.
	 *
	 * @return void
	 */
	private function open_page( string $title ): void {
		$lang    = str_replace( '_', '-', $this->site->locale );
		$version = self::get_asset_version();

		echo '<!DOCTYPE html>' . "\n";
		echo '<html lang="' . self::e( $lang ) . '" dir="' . ( $this->site->is_rtl() ? 'rtl' : 'ltr' ) . '">';
		echo '<head><meta charset="utf-8" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<meta name="robots" content="noindex, nofollow" />';
		echo '<meta name="referrer" content="same-origin" />';
		echo '<meta name="backupease-emergency" content="1" />';
		echo '<title>' . self::e( $title . ' - BackupEase' ) . '</title>';
		echo '<link rel="stylesheet" href="../assets/css/PrecisionWP.css?ver=' . self::e( $version ) . '" />'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
		echo '<link rel="stylesheet" href="assets/emergency.css?ver=' . self::e( $version ) . '" />'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
		echo '<script src="assets/emergency.js?ver=' . self::e( $version ) . '" defer></script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript
		echo '</head><body class="pwp-app"><main class="be-page pwp-form-card">';
		echo '<div class="pwp-form-card-head"><img class="be-logo" src="../assets/img/backupease-logo.png?ver=' . self::e( $version ) . '" width="44" height="44" alt="" />';
		echo '<p class="be-brand pwp-card-label">BackupEase</p></div>';
		echo '<div class="be-body"><h1>' . self::e( $title ) . '</h1>';
	}

	/**
	 * End the page and the request.
	 *
	 * @return void
	 */
	private function close_page(): void {
		echo '</div></main></body></html>';
		exit;
	}

	/**
	 * Answer a script request.
	 *
	 * @param array $data Data.
	 *
	 * @return void
	 */
	private function send_json( array $data ): void {
		header( 'Content-Type: application/json; charset=utf-8' );

		echo json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.EscapeOutput.OutputNotEscaped -- Runs without WordPress; JSON with every HTML special character escaped.
		exit;
	}

	/**
	 * Send the browser back to the page, so a reload never posts a form again.
	 *
	 * @param string $notice Fixed notice to show there, or ''.
	 *
	 * @return void
	 */
	private function redirect( string $notice = '' ): void {
		header( 'Location: ' . $this->script_path . ( '' !== $notice ? '?notice=' . rawurlencode( $notice ) : '' ), true, 303 );
		exit;
	}

	/**
	 * Delete the access record and the cookie that went with it.
	 *
	 * @return void
	 */
	private function close_access(): void {
		$this->access->delete();
		$this->set_session_cookie( '', 1 );
	}

	/**
	 * Set or clear the session cookie.
	 *
	 * @param string $value   Session id, or '' to clear.
	 * @param int    $expires Expiry time.
	 *
	 * @return void
	 */
	private function set_session_cookie( string $value, int $expires ): void {
		setcookie(
			EmergencyAccess::COOKIE_NAME,
			$value,
			[
				'expires'  => $expires,
				'path'     => $this->script_path,
				'secure'   => self::is_https(),
				'httponly' => true,
				'samesite' => 'Strict',
			]
		);
	}

	/**
	 * The site's front page address, from the restore points index.
	 *
	 * @return string An http or https address, or ''.
	 */
	private function get_home_url(): string {
		$home = (string) ( $this->site->index['site']['home'] ?? '' );

		return 1 === preg_match( '#^https?://[^\s"<>]+$#i', $home ) ? $home : '';
	}

	/**
	 * The script's own file name, used as every form's target.
	 *
	 * @return string
	 */
	private function get_script_name(): string {
		return basename( $this->script_path );
	}

	/**
	 * The site's time zone, for log entries.
	 *
	 * @return \DateTimeZone
	 */
	private function get_time_zone(): \DateTimeZone {
		$name = (string) $this->site->get_option( 'timezone_string' );

		if ( '' !== $name && in_array( $name, \DateTimeZone::listIdentifiers(), true ) ) {
			return new \DateTimeZone( $name );
		}

		$offset = (float) $this->site->get_option( 'gmt_offset' );

		if ( 0.0 !== $offset ) {
			$seconds = (int) round( $offset * 3600 );
			$sign    = $seconds < 0 ? '-' : '+';
			$seconds = abs( $seconds );

			return new \DateTimeZone( sprintf( '%s%02d:%02d', $sign, intdiv( $seconds, 3600 ), intdiv( $seconds % 3600, 60 ) ) );
		}

		return new \DateTimeZone( 'UTC' );
	}

	/**
	 * Headers every answer carries.
	 *
	 * @return void
	 */
	private static function send_headers(): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'" );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: same-origin' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	/**
	 * Answer exactly as for a file that is not there, and stop.
	 *
	 * @return void
	 */
	private static function not_found(): void {
		http_response_code( 404 );
		exit;
	}

	/**
	 * The URL path of this script, from the request, or '' when it is not a plain one.
	 *
	 * @return string
	 */
	private static function get_script_path(): string {
		$path = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs without WordPress.

		return 1 === preg_match( '#^/[A-Za-z0-9._~%/-]*/backupease-restore\.php$#', $path ) ? $path : '';
	}

	/**
	 * Whether a form post came from this page.
	 *
	 * Browsers send Origin with every form post. When it is there it must be this
	 * host. When it is missing the form token alone decides. The page's referrer
	 * policy must stay same-origin: under no-referrer browsers send "null" here.
	 *
	 * @return bool
	 */
	private static function origin_matches(): bool {
		if ( ! isset( $_SERVER['HTTP_ORIGIN'] ) ) {
			return true;
		}

		$origin = (string) $_SERVER['HTTP_ORIGIN'];
		$host   = strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
		$parts  = parse_url( $origin ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs without WordPress.

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}

		$origin_host = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );

		return '' !== $host && hash_equals( $host, $origin_host );
	}

	/**
	 * Whether the request came over HTTPS, here or at a proxy in front.
	 *
	 * @return bool
	 */
	private static function is_https(): bool {
		$https = strtolower( (string) ( $_SERVER['HTTPS'] ?? '' ) );

		if ( '' !== $https && 'off' !== $https ) {
			return true;
		}

		if ( '443' === (string) ( $_SERVER['SERVER_PORT'] ?? '' ) ) {
			return true;
		}

		return 'https' === strtolower( (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) );
	}

	/**
	 * The visitor's address, for the log.
	 *
	 * @return string
	 */
	private static function get_ip(): string {
		$ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown address';
	}

	/**
	 * Version string for the page's styles and script, so an update is never cached.
	 *
	 * @return string
	 */
	private static function get_asset_version(): string {
		$files = [
			dirname( __DIR__ ) . '/assets/emergency.js',
			dirname( __DIR__ ) . '/assets/emergency.css',
			dirname( __DIR__, 2 ) . '/assets/css/PrecisionWP.css',
		];
		$times = [ 1 ];

		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				$times[] = (int) filemtime( $file );
			}
		}

		return (string) max( $times );
	}

	/**
	 * Unserialize a stored array, refusing objects.
	 *
	 * @param string|null $raw Stored value.
	 *
	 * @return array
	 */
	private static function unserialize_array( ?string $raw ): array {
		if ( null === $raw || '' === $raw ) {
			return [];
		}

		$value = @unserialize( $raw, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Reads WordPress's own stored arrays; objects are refused.

		return is_array( $value ) ? $value : [];
	}

	/**
	 * A file size people can read.
	 *
	 * @param int $bytes Bytes.
	 *
	 * @return string
	 */
	private static function format_size( int $bytes ): string {
		$units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		$last  = count( $units ) - 1;
		$power = 0;
		$size  = (float) $bytes;

		while ( $size >= 1024 && $power < $last ) {
			$size /= 1024;
			++$power;
		}

		return ( 0 === $power ? (string) $bytes : number_format( $size, 1 ) ) . ' ' . $units[ $power ];
	}

	/**
	 * Escape text for HTML, in content and in quoted attributes alike.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function e( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
