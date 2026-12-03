<?php
/**
 * Which upload failures the browser may retry, and the purpose-labelled upload key.
 *
 * @package Transcodely
 */

// phpcs:disable

namespace Transcodely\WP\Tests\Stubbed;

require_once __DIR__ . '/stubs.php';

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Api_Error;
use Transcodely\WP\Rest;
use Transcodely\WP\Viewer;

final class UploadRetryTest extends TestCase {

	const SALT = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	private function data( Api_Error $e ) {
		return $e->to_wp_error()->get_error_data();
	}

	public function test_network_errors_and_upstream_gateway_errors_are_retryable() {
		$this->assertTrue( $this->data( new Api_Error( 'network_error', 'timed out', 0 ) )['retryable'] );
		foreach ( array( 502, 503, 504 ) as $status ) {
			$data = $this->data( new Api_Error( 'unavailable', 'down', $status ) );
			$this->assertTrue( $data['retryable'], (string) $status );
			$this->assertSame( $status, $data['upstream_status'] );
		}
	}

	public function test_other_upstream_failures_are_not_retryable() {
		foreach ( array( 401, 403, 500, 400, 404, 409, 429 ) as $status ) {
			$data = $this->data( new Api_Error( 'x', 'y', $status ) );
			$this->assertFalse( $data['retryable'], (string) $status );
			$this->assertSame( $status, $data['upstream_status'] );
		}
		$this->assertFalse( $this->data( new Api_Error( 'not_configured', 'no key', 0 ) )['retryable'] );
	}

	public function test_the_upload_key_hmac_carries_a_purpose_label() {
		$expected = 'wpup_' . substr( hash_hmac( 'sha256', 'upload|7|client-key-0123456789', self::SALT ), 0, 40 );
		$this->assertSame( $expected, Rest::compute_upload_idempotency_key( 7, 'client-key-0123456789', self::SALT ) );
	}

	public function test_the_upload_key_never_equals_the_viewer_id_material() {
		$viewer = substr( Viewer::compute_id( 7, self::SALT ), 3 );
		$this->assertStringNotContainsString( $viewer, Rest::compute_upload_idempotency_key( 7, '', self::SALT ) );
	}
}
