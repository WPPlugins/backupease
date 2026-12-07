<?php
/**
 * Minimal WP_Error for the emergency restore page, which runs without WordPress.
 *
 * The shared restore classes import WP_Error by name, and class names do not fall
 * back the way function names do, so this one is global. It is declared only when
 * WordPress has not declared the real one.
 *
 * @package BackupEase
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Stands in for the core class outside WordPress only.

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Minimal error object with the methods the restore classes and the emergency
	 * page call. Declared only when WordPress has not declared the real one.
	 */
	class WP_Error {

		/**
		 * Messages, keyed by error code.
		 *
		 * @var array
		 */
		public $errors = [];

		/**
		 * Extra data, keyed by error code.
		 *
		 * @var array
		 */
		public $error_data = [];

		/**
		 * Constructor.
		 *
		 * @param string|int $code    Error code.
		 * @param string     $message Error message.
		 * @param mixed      $data    Extra data.
		 */
		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( '' === $code ) {
				return;
			}

			$this->add( $code, $message, $data );
		}

		/**
		 * Add a message.
		 *
		 * @param string|int $code    Error code.
		 * @param string     $message Error message.
		 * @param mixed      $data    Extra data.
		 *
		 * @return void
		 */
		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;

			if ( '' !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}

		/**
		 * Every error code.
		 *
		 * @return array
		 */
		public function get_error_codes() {
			return array_keys( $this->errors );
		}

		/**
		 * The first error code.
		 *
		 * @return string|int
		 */
		public function get_error_code() {
			$codes = $this->get_error_codes();

			return empty( $codes ) ? '' : $codes[0];
		}

		/**
		 * Every message for a code, or for all codes.
		 *
		 * @param string|int $code Error code, or '' for all.
		 *
		 * @return string[]
		 */
		public function get_error_messages( $code = '' ) {
			if ( '' === $code ) {
				$all = [];

				foreach ( $this->errors as $messages ) {
					$all = array_merge( $all, $messages );
				}

				return $all;
			}

			return $this->errors[ $code ] ?? [];
		}

		/**
		 * The first message for a code, or for the first code.
		 *
		 * @param string|int $code Error code, or '' for the first.
		 *
		 * @return string
		 */
		public function get_error_message( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}

			$messages = $this->get_error_messages( $code );

			return empty( $messages ) ? '' : (string) $messages[0];
		}

		/**
		 * Extra data for a code.
		 *
		 * @param string|int $code Error code, or '' for the first.
		 *
		 * @return mixed
		 */
		public function get_error_data( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}

			return $this->error_data[ $code ] ?? null;
		}

		/**
		 * Whether any error was added.
		 *
		 * @return bool
		 */
		public function has_errors() {
			return ! empty( $this->errors );
		}
	}
}
