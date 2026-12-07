<?php
namespace BackupEase\StorageProviders;

defined( 'ABSPATH' ) || exit;

/**
 * Retry transient HTTP failures with exponential backoff.
 *
 * Every remote storage provider talks to an API that occasionally answers 5xx or
 * 429 for reasons that have nothing to do with this site: a provider-side
 * incident, an edge node cycling, or an account being rate-limited for a few
 * seconds. Without a retry, one unlucky second aborts an entire backup upload -
 * which is exactly what used to happen to Dropbox, whose edge served a plain
 * HTML 503 page during an outage.
 *
 * Replaying a request is only safe because every upload on the backup path is
 * idempotent: simple uploads overwrite by path or object key, and chunked
 * uploads are keyed on an explicit byte offset or part number. A request that
 * may or may not have landed therefore cannot duplicate or interleave data.
 * Any new caller must satisfy that property before using this trait.
 *
 * Interactive OAuth code exchanges deliberately do not use this - a user is
 * sitting in front of the browser waiting for the callback, and backing off
 * there reads as a hung page rather than as resilience.
 *
 * The two policy numbers below would naturally be class constants, but constants
 * in traits require PHP 8.2 and this plugin supports 7.4, so they are static
 * properties. Each using class gets its own copy; nothing writes to them.
 */
trait HttpRetry {

	/**
	 * How many times a transient failure is retried before giving up.
	 *
	 * Four retries spans roughly 15s of backoff, which covers a blip without
	 * stalling a backup run when the provider is genuinely down.
	 *
	 * @var int
	 */
	private static int $http_retry_max_attempts = 4;

	/**
	 * Ceiling in seconds for a single backoff wait.
	 *
	 * Providers send Retry-After on 429; this stops a large or malformed value
	 * from parking the backup process for minutes.
	 *
	 * @var int
	 */
	private static int $http_retry_max_delay = 30;

	/**
	 * Perform an HTTP request, retrying transient failures with exponential backoff.
	 *
	 * Routed through wp_remote_request() rather than wp_remote_post() or
	 * wp_remote_get() so that a single wrapper serves GET, POST, PUT and DELETE
	 * callers. wp_remote_request() falls back to GET when no method is supplied,
	 * so $args must set one explicitly.
	 *
	 * @param string $url  Endpoint URL.
	 * @param array  $args wp_remote_request() arguments. Must include 'method'.
	 * @return array|\WP_Error Raw wp_remote_request() return value from the final attempt.
	 */
	private function request_with_retry( string $url, array $args ) {
		$attempt = 0;

		$drop_stalled = static function ( $handle ): void {
			curl_setopt( $handle, CURLOPT_LOW_SPEED_LIMIT, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
			curl_setopt( $handle, CURLOPT_LOW_SPEED_TIME, 120 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		};

		while ( true ) {
			add_action( 'http_api_curl', $drop_stalled );
			$response = wp_remote_request( $url, $args );
			remove_action( 'http_api_curl', $drop_stalled );
			++$attempt;

			$transient = $this->is_transient_failure( $response );

			if ( $attempt > self::$http_retry_max_attempts || ! $transient ) {
				\BackupEase\Plugin::record_request_outcome( $transient );

				return $response;
			}

			$delay  = $this->retry_delay( $response, $attempt );
			$reason = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response );
			\BackupEase\Logger::warning( sprintf( 'Request to %s failed (%s); retry %d of %d in %d s', (string) wp_parse_url( $url, PHP_URL_HOST ), $reason, $attempt, self::$http_retry_max_attempts, $delay ) );

			sleep( $delay );
		}
	}

	/**
	 * Is this response worth trying again?
	 *
	 * A WP_Error here is a transport failure - DNS, connection reset, or a read
	 * timeout - not an answer from the provider, so it gets the same treatment as
	 * a 5xx. A 4xx other than 429 is a decision the provider will repeat, so it
	 * does not.
	 *
	 * @param mixed $response wp_remote_request() return value.
	 * @return bool
	 */
	private function is_transient_failure( $response ): bool {
		if ( is_wp_error( $response ) ) {
			return true;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		return $code >= 500 || 429 === $code;
	}

	/**
	 * Seconds to wait before the next attempt.
	 *
	 * The provider's Retry-After wins when it sends one, because it reflects when
	 * the rate limit actually clears; otherwise back off 1, 2, 4, 8s.
	 *
	 * @param mixed $response wp_remote_request() return value.
	 * @param int   $attempt  Attempt number that just failed, starting at 1.
	 * @return int
	 */
	private function retry_delay( $response, int $attempt ): int {
		if ( ! is_wp_error( $response ) ) {
			$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
			$retry_after = is_array( $retry_after ) ? (int) reset( $retry_after ) : (int) $retry_after;

			if ( $retry_after > 0 ) {
				return min( $retry_after, self::$http_retry_max_delay );
			}
		}

		return min( 2 ** ( $attempt - 1 ), self::$http_retry_max_delay );
	}
}
