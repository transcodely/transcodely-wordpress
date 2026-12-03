<?php
/**
 * HTTP transport used by the API client.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends one HTTP request. Implementations must not follow redirects and must
 * honour the timeout.
 */
interface Transport {

	/**
	 * Send a request.
	 *
	 * @param string $method  HTTP method.
	 * @param string $url     Absolute URL.
	 * @param array  $headers Header name => value.
	 * @param string $body    Request body.
	 * @param int    $timeout Timeout in seconds.
	 * @return array{status:int,body:string,headers?:array<string,string>} Response status and body,
	 *         plus (optionally) response headers with lowercase names. Only `error-code` and
	 *         `idempotent-replay` are read.
	 * @throws \Transcodely\WP\Api_Error With code `network_error` when no response arrived.
	 */
	public function request( $method, $url, array $headers, $body, $timeout );
}
