<?php
/**
 * Typed error from the Transcodely API or the transport.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An API failure with a machine code, a human message and the HTTP status.
 *
 * The message is always one the API chose to show (or one of ours); the raw
 * response body is never kept.
 */
class Api_Error extends \Exception {

	/**
	 * Machine-readable code, e.g. `not_found`, `unauthenticated`, `network_error`.
	 *
	 * @var string
	 */
	private $error_code;

	/**
	 * HTTP status (0 when the request never got a response).
	 *
	 * @var int
	 */
	private $http_status;

	/**
	 * Transcodely's specific error discriminator (the `error-code` response header, e.g.
	 * `progress_export_rate_limited`), or '' when none was sent.
	 *
	 * @var string
	 */
	private $detail_code;

	/**
	 * Whether the API answered a repeated Idempotency-Key whose first request already
	 * finished (the `idempotent-replay: 1` response header).
	 *
	 * @var bool
	 */
	private $idempotent_replay;

	/**
	 * Constructor.
	 *
	 * @param string $error_code        Machine code.
	 * @param string $message           Human message.
	 * @param int    $http_status       HTTP status, 0 if none.
	 * @param string $detail_code       Specific discriminator, '' if none.
	 * @param bool   $idempotent_replay Whether this answers a finished request's repeated Idempotency-Key.
	 */
	public function __construct( $error_code, $message, $http_status = 0, $detail_code = '', $idempotent_replay = false ) {
		parent::__construct( (string) $message );
		$this->error_code        = (string) $error_code;
		$this->http_status       = (int) $http_status;
		$this->detail_code       = 1 === preg_match( '/^[a-z0-9_]{1,64}$/', (string) $detail_code ) ? (string) $detail_code : '';
		$this->idempotent_replay = (bool) $idempotent_replay;
	}

	/**
	 * Whether the API refused a repeated Idempotency-Key because the first request with it
	 * already finished, without sending that request's answer again.
	 *
	 * @return bool
	 */
	public function is_idempotent_replay() {
		return $this->idempotent_replay;
	}

	/**
	 * Specific discriminator (`error-code` header), '' when none.
	 *
	 * @return string
	 */
	public function get_detail_code() {
		return $this->detail_code;
	}

	/**
	 * Machine code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		return $this->error_code;
	}

	/**
	 * HTTP status, 0 when there was no response.
	 *
	 * @return int
	 */
	public function get_http_status() {
		return $this->http_status;
	}

	/**
	 * Convert to a WP_Error for REST responses (WordPress only).
	 *
	 * The REST status is 400 for "not configured", 502 for anything the
	 * upstream API or network caused (the browser did nothing wrong), and the
	 * upstream 4xx otherwise so the editor sees e.g. "not found".
	 *
	 * @return \WP_Error
	 */
	public function to_wp_error() {
		$status = 502;
		if ( 'not_configured' === $this->error_code ) {
			$status = 400;
		} elseif ( $this->http_status >= 400 && $this->http_status < 500 && 401 !== $this->http_status && 403 !== $this->http_status ) {
			$status = $this->http_status;
		}
		return new \WP_Error(
			'transcodely_' . $this->error_code,
			$this->getMessage(),
			array(
				'status'          => $status,
				// What Transcodely itself answered (0 = no answer), and whether trying again can help:
				// only a network failure or an upstream 502/503/504. A 401, 403 or 500 also becomes a
				// 502 here, but retrying it would fail the same way.
				'upstream_status' => $this->http_status,
				'retryable'       => $this->is_retryable(),
			)
		);
	}

	/**
	 * Whether the same request may succeed if sent again: no answer at all, or a gateway failure.
	 *
	 * @return bool
	 */
	public function is_retryable() {
		if ( 'network_error' === $this->error_code ) {
			return true;
		}
		return in_array( $this->http_status, array( 502, 503, 504 ), true );
	}
}
