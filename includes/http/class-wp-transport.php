<?php
/**
 * Transport over wp_remote_request().
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Http;

// Api_Error messages are caught and escaped where shown; see class-api-client.php.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

use Transcodely\WP\Api_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only way the plugin talks to the network.
 */
final class Wp_Transport implements Transport {

	/**
	 * {@inheritDoc}
	 *
	 * @param string $method  HTTP method.
	 * @param string $url     Absolute URL.
	 * @param array  $headers Headers.
	 * @param string $body    Body.
	 * @param int    $timeout Timeout seconds.
	 * @return array{status:int,body:string,headers:array<string,string>}
	 * @throws Api_Error When the request fails before a response.
	 */
	public function request( $method, $url, array $headers, $body, $timeout ) {
		$response = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => $body,
				'timeout'     => max( 1, (int) $timeout ),
				'redirection' => 0,
				'user-agent'  => isset( $headers['User-Agent'] ) ? $headers['User-Agent'] : 'transcodely-wordpress',
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Api_Error(
				'network_error',
				sprintf(
					/* translators: %s: the network error reported by WordPress. */
					__( 'Could not reach Transcodely: %s', 'transcodely-video' ),
					$response->get_error_message()
				),
				0
			);
		}

		// CONTRACT-ASSUMPTION: Connect sends error metadata as response headers; Transcodely's
		// specific error discriminator is `error-code`, and a repeated Idempotency-Key is
		// flagged with `idempotent-replay` (`1` when the first request finished, `in-flight`
		// while it runs).
		$error_code = wp_remote_retrieve_header( $response, 'error-code' );
		$replay     = wp_remote_retrieve_header( $response, 'idempotent-replay' );
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'headers' => array(
				'error-code'        => is_string( $error_code ) ? $error_code : '',
				'idempotent-replay' => is_string( $replay ) ? $replay : '',
			),
		);
	}
}
