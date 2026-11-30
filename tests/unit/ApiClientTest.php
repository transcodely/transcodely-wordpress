<?php
/**
 * API client with a fake transport.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Api_Client;
use Transcodely\WP\Api_Error;

/**
 * Request shape, headers, error mapping.
 */
class ApiClientTest extends TestCase {

	const KEY = 'ak_test_0123456789abcdefghij';

	/**
	 * Fake transport.
	 *
	 * @var Fake_Transport
	 */
	private $transport;

	protected function setUp(): void {
		$this->transport = new Fake_Transport();
	}

	private function client( $key = self::KEY, $base = 'https://api.example.test/' ) {
		return new Api_Client( $this->transport, $key, $base, 7 );
	}

	public function test_list_request_shape_and_headers() {
		$this->transport->respond( 200, '{"videos":[{"id":"vid_1"}],"total_count":1}' );
		$result = $this->client()->list_videos( 1 );

		$this->assertSame( array( array( 'id' => 'vid_1' ) ), $result['videos'] );
		$this->assertCount( 1, $this->transport->requests );
		$req = $this->transport->requests[0];
		$this->assertSame( 'POST', $req['method'] );
		$this->assertSame( 'https://api.example.test/transcodely.v1.VideoService/List', $req['url'] );
		$this->assertSame( '{"page_size":1}', $req['body'] );
		$this->assertSame( 7, $req['timeout'] );
		$this->assertSame( 'application/json', $req['headers']['Content-Type'] );
		$this->assertSame( 'Bearer ' . self::KEY, $req['headers']['Authorization'] );
		$this->assertSame( '1', $req['headers']['Connect-Protocol-Version'] );
		$this->assertStringStartsWith( 'transcodely-wordpress/', $req['headers']['User-Agent'] );
	}

	public function test_page_size_is_clamped_and_token_passed() {
		$this->client()->list_videos( 500, 'tok_2' );
		$this->assertSame( '{"page_size":100,"page_token":"tok_2"}', $this->transport->requests[0]['body'] );
	}

	public function test_empty_payload_is_an_object() {
		$this->client()->call( 'VideoService', 'List' );
		$this->assertSame( '{}', $this->transport->requests[0]['body'] );
	}

	public function test_create_upload_shape() {
		$this->transport->respond( 200, '{"video":{"id":"vid_up"},"upload_url":"https://s3.example/put?sig=1","upload_expires_at":"2026-12-01T00:00:00Z"}' );
		$result = $this->client()->create_upload( 'lesson.mp4', 'video/mp4', 1234, 'Lesson 1', 'private' );
		$this->assertSame( 'vid_up', $result['video']['id'] );
		$this->assertSame( 'https://api.example.test/transcodely.v1.VideoService/CreateUpload', $this->transport->requests[0]['url'] );
		$this->assertSame(
			array(
				'filename'     => 'lesson.mp4',
				'content_type' => 'video/mp4',
				'size_bytes'   => 1234,
				'title'        => 'Lesson 1',
				'visibility'   => 'private',
			),
			json_decode( $this->transport->requests[0]['body'], true )
		);
	}

	public function test_create_upload_without_url_is_an_error() {
		$this->transport->respond( 200, '{"video":{"id":"vid_up"}}' );
		$this->expectException( Api_Error::class );
		$this->client()->create_upload( 'a.mp4', 'video/mp4', 1 );
	}

	public function test_complete_upload_and_get() {
		$this->transport->respond( 200, '{"video":{"id":"vid_x","status":"processing"}}' );
		$this->transport->respond( 200, '{"video":{"id":"vid_x","status":"ready"}}' );
		$this->assertSame( 'processing', $this->client()->complete_upload( 'vid_x' )['status'] );
		$this->assertSame( 'ready', $this->client()->get_video( 'vid_x' )['status'] );
		$this->assertSame( '{"id":"vid_x"}', $this->transport->requests[0]['body'] );
		$this->assertStringEndsWith( '/transcodely.v1.VideoService/CompleteUpload', $this->transport->requests[0]['url'] );
		$this->assertStringEndsWith( '/transcodely.v1.VideoService/Get', $this->transport->requests[1]['url'] );
	}

	public function test_no_request_without_key() {
		try {
			$this->client( '' )->list_videos( 1 );
			$this->fail( 'expected Api_Error' );
		} catch ( Api_Error $e ) {
			$this->assertSame( 'not_configured', $e->get_error_code() );
		}
		$this->assertCount( 0, $this->transport->requests );
	}

	public function test_default_base_url() {
		( new Api_Client( $this->transport, self::KEY, '' ) )->list_videos( 1 );
		$this->assertSame( 'https://api.transcodely.com/transcodely.v1.VideoService/List', $this->transport->requests[0]['url'] );
	}

	public function test_connect_error_mapping() {
		$this->transport->respond( 404, '{"code":"not_found","message":"video not found"}' );
		$e = $this->catch_error( 'vid_missing' );
		$this->assertSame( 'not_found', $e->get_error_code() );
		$this->assertSame( 'video not found', $e->getMessage() );
		$this->assertSame( 404, $e->get_http_status() );
	}

	public function test_stripe_style_error_mapping() {
		$this->transport->respond( 400, '{"error":{"code":"invalid_argument","message":"page_size must be 1-100"}}' );
		$e = $this->catch_error( 'vid_x' );
		$this->assertSame( 'invalid_argument', $e->get_error_code() );
		$this->assertSame( 'page_size must be 1-100', $e->getMessage() );
	}

	public function test_unparseable_error_body_is_not_echoed() {
		$this->transport->respond( 502, '<html><body>Bad gateway SECRETDETAIL</body></html>' );
		$e = $this->catch_error( 'vid_x' );
		$this->assertSame( 'unknown', $e->get_error_code() );
		$this->assertSame( 502, $e->get_http_status() );
		$this->assertStringNotContainsString( 'SECRETDETAIL', $e->getMessage() );
		$this->assertStringContainsString( '502', $e->getMessage() );
	}

	public function test_status_code_fallbacks() {
		$this->transport->respond( 401, '' );
		$e = $this->catch_error( 'vid_x' );
		$this->assertSame( 'unauthenticated', $e->get_error_code() );
		$this->assertStringContainsString( 'API key', $e->getMessage() );

		$this->transport->respond( 503, '{"message":"down for maintenance"}' );
		$e = $this->catch_error( 'vid_x' );
		$this->assertSame( 'unavailable', $e->get_error_code() );
		$this->assertSame( 'down for maintenance', $e->getMessage() );
	}

	public function test_invalid_code_in_body_falls_back_to_status() {
		$this->transport->respond( 403, '{"code":"<b>evil</b>","message":"nope"}' );
		$this->assertSame( 'permission_denied', $this->catch_error( 'vid_x' )->get_error_code() );
	}

	public function test_invalid_json_on_success() {
		$this->transport->respond( 200, 'not json' );
		$this->assertSame( 'invalid_response', $this->catch_error( 'vid_x' )->get_error_code() );
	}

	public function test_network_error_propagates() {
		$this->transport->responses[] = new Api_Error( 'network_error', 'Could not reach Transcodely: timed out', 0 );
		$e = $this->catch_error( 'vid_x' );
		$this->assertSame( 'network_error', $e->get_error_code() );
		$this->assertSame( 0, $e->get_http_status() );
	}

	public function test_api_key_never_in_error_message() {
		$this->transport->respond( 401, '{"code":"unauthenticated","message":"invalid API key"}' );
		$this->assertStringNotContainsString( self::KEY, $this->catch_error( 'vid_x' )->getMessage() );
	}

	public function test_method_names_are_validated() {
		$this->expectException( Api_Error::class );
		$this->client()->call( 'VideoService/../Admin', 'List' );
	}

	private function catch_error( $video_id ) {
		try {
			$this->client()->get_video( $video_id );
		} catch ( Api_Error $e ) {
			return $e;
		}
		$this->fail( 'expected Api_Error' );
	}
}
