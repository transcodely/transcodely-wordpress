<?php
/**
 * Recording fake transport for API client tests.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Http\Transport;

/**
 * Returns canned responses and records requests.
 */
class Fake_Transport implements Transport {

	/**
	 * Recorded requests.
	 *
	 * @var array[]
	 */
	public $requests = array();

	/**
	 * Queue of responses (array{status,body}) or exceptions.
	 *
	 * @var array
	 */
	public $responses = array();

	/**
	 * Queue a response.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $body    Body.
	 * @param array  $headers Response headers (lowercase names).
	 * @return self
	 */
	public function respond( $status, $body, array $headers = array() ) {
		$this->responses[] = array(
			'status'  => $status,
			'body'    => $body,
			'headers' => $headers,
		);
		return $this;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $method  Method.
	 * @param string $url     URL.
	 * @param array  $headers Headers.
	 * @param string $body    Body.
	 * @param int    $timeout Timeout.
	 * @return array
	 * @throws \Throwable Queued exception.
	 */
	public function request( $method, $url, array $headers, $body, $timeout ) {
		$this->requests[] = compact( 'method', 'url', 'headers', 'body', 'timeout' );
		$next             = array_shift( $this->responses );
		if ( $next instanceof \Throwable ) {
			throw $next;
		}
		return null === $next ? array( 'status' => 200, 'body' => '{}' ) : $next;
	}
}
