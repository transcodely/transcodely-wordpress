<?php
/**
 * REST routes.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Rest;

/**
 * Permissions, shapes, and that nothing secret leaves in a response.
 */
class RestTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		$this->configure();
		delete_transient( Rest::CACHE_TRANSIENT );
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function as_role( $role ) {
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function dispatch( $method, $route, array $params = array() ) {
		$request = new \WP_REST_Request( $method, '/' . Rest::NAMESPACE_V1 . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		}
		$response = rest_get_server()->dispatch( $request );
		$this->assertNoSecrets( wp_json_encode( $response->get_data() ) . wp_json_encode( $response->get_headers() ) );
		return $response;
	}

	private function video_list() {
		return array(
			'videos'      => array(
				array(
					'id'               => 'vid_aaaaaaaaaaaaaa',
					'title'            => 'Breathing basics',
					'status'           => 'ready',
					'visibility'       => 'private',
					'poster_url'       => 'https://cdn.example/p1.jpg',
					'duration_seconds' => 125.4,
					'input_storage_key' => 'internal/should/not/leak',
				),
				array(
					'id'         => 'vid_bbbbbbbbbbbbbb',
					'title'      => 'Advanced <script>x</script> flows',
					'status'     => 'processing',
					'visibility' => 'unlisted',
				),
				array( 'id' => 'not-a-video' ),
			),
			'total_count' => 3,
		);
	}

	public function test_routes_are_registered() {
		$routes = rest_get_server()->get_routes();
		foreach ( array( '/transcodely/v1/videos', '/transcodely/v1/uploads', '/transcodely/v1/uploads/(?P<id>vid_[A-Za-z0-9_-]{1,40})/complete', '/transcodely/v1/completion' ) as $route ) {
			$this->assertArrayHasKey( $route, $routes );
		}
	}

	// --- picker -----------------------------------------------------------

	public function test_videos_requires_edit_posts() {
		$this->as_role( '' );
		$this->assertSame( 401, $this->dispatch( 'GET', '/videos' )->get_status() );
		$this->as_role( 'subscriber' );
		$this->assertSame( 403, $this->dispatch( 'GET', '/videos' )->get_status() );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_videos_lists_summaries_and_searches() {
		$this->as_role( 'contributor' );
		$this->queue_response( 200, $this->video_list() );

		$response = $this->dispatch( 'GET', '/videos' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertCount( 2, $data['videos'] );
		$this->assertSame(
			array(
				'id'               => 'vid_aaaaaaaaaaaaaa',
				'title'            => 'Breathing basics',
				'status'           => 'ready',
				'visibility'       => 'private',
				'poster_url'       => 'https://cdn.example/p1.jpg',
				'duration_seconds' => 125.4,
			),
			$data['videos'][0]
		);
		$this->assertStringNotContainsString( '<script>', wp_json_encode( $data ) );
		$this->assertFalse( $data['truncated'] );
		$this->assertSame( '{"page_size":100}', $this->http_requests[0]['args']['body'] );

		// Second call is served from the short cache and filtered by title, case-insensitively.
		$filtered = $this->dispatch( 'GET', '/videos', array( 'search' => 'BREATH' ) )->get_data();
		$this->assertCount( 1, $filtered['videos'] );
		$this->assertSame( 'vid_aaaaaaaaaaaaaa', $filtered['videos'][0]['id'] );
		$this->assertCount( 1, $this->http_requests, 'cached' );

		$by_id = $this->dispatch( 'GET', '/videos', array( 'search' => 'vid_bbbb' ) )->get_data();
		$this->assertSame( 'vid_bbbbbbbbbbbbbb', $by_id['videos'][0]['id'] );
	}

	public function test_videos_follows_pages_up_to_the_limit() {
		$this->as_role( 'editor' );
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->queue_response(
				200,
				array(
					'videos'          => array( array( 'id' => 'vid_page' . $i ) ),
					'next_page_token' => 'p' . ( $i + 1 ),
				)
			);
		}
		$data = $this->dispatch( 'GET', '/videos' )->get_data();
		$this->assertCount( 3, $data['videos'] );
		$this->assertTrue( $data['truncated'] );
		$this->assertCount( 3, $this->http_requests );
		$this->assertSame( '{"page_size":100,"page_token":"p2"}', $this->http_requests[1]['args']['body'] );
	}

	public function test_videos_upstream_error_is_mapped_without_raw_body() {
		$this->as_role( 'editor' );
		$this->queue_response( 401, '{"code":"unauthenticated","message":"invalid API key"}' );
		$response = $this->dispatch( 'GET', '/videos' );
		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'transcodely_unauthenticated', $response->get_data()['code'] );
		$this->assertSame( 'invalid API key', $response->get_data()['message'] );
	}

	public function test_videos_without_key_is_a_400_and_no_request() {
		$this->configure( array( \Transcodely\WP\Settings::OPT_API_KEY => null ) );
		$this->as_role( 'editor' );
		$response = $this->dispatch( 'GET', '/videos' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'transcodely_not_configured', $response->get_data()['code'] );
		$this->assertCount( 0, $this->http_requests );
	}

	// --- uploads ----------------------------------------------------------

	private function upload_params( array $overrides = array() ) {
		return array_merge(
			array(
				'filename'     => 'lesson 1.mp4',
				'content_type' => 'video/mp4',
				'size_bytes'   => 1048576,
				'title'        => 'Lesson 1',
				'visibility'   => 'private',
			),
			$overrides
		);
	}

	public function test_uploads_require_upload_files() {
		$this->as_role( '' );
		$this->assertSame( 401, $this->dispatch( 'POST', '/uploads', $this->upload_params() )->get_status() );
		$this->as_role( 'contributor' ); // Contributors cannot upload_files.
		$this->assertSame( 403, $this->dispatch( 'POST', '/uploads', $this->upload_params() )->get_status() );
		$this->assertSame( 403, $this->dispatch( 'POST', '/uploads/vid_aaaaaaaaaaaaaa/complete' )->get_status() );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_create_upload_returns_presigned_url() {
		$this->as_role( 'author' );
		$this->queue_response(
			200,
			array(
				'video'             => array(
					'id'     => 'vid_newupload0001',
					'status' => 'uploading',
				),
				'upload_url'        => 'https://storage.example/bucket/key?X-Amz-Signature=abc',
				'upload_expires_at' => '2026-12-01T10:00:00Z',
			)
		);
		$response = $this->dispatch( 'POST', '/uploads', $this->upload_params() );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'video_id'          => 'vid_newupload0001',
				'upload_url'        => 'https://storage.example/bucket/key?X-Amz-Signature=abc',
				'upload_expires_at' => '2026-12-01T10:00:00Z',
				'content_type'      => 'video/mp4',
			),
			$response->get_data()
		);
		$this->assertStringEndsWith( '/transcodely.v1.VideoService/CreateUpload', $this->http_requests[0]['url'] );
		$this->assertSame(
			array(
				'filename'     => 'lesson-1.mp4',
				'content_type' => 'video/mp4',
				'size_bytes'   => 1048576,
				'title'        => 'Lesson 1',
				'visibility'   => 'private',
			),
			json_decode( $this->http_requests[0]['args']['body'], true )
		);
	}

	public function test_create_upload_validates_input() {
		$this->as_role( 'author' );
		$this->assertSame( 400, $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'content_type' => 'application/x-php' ) ) )->get_status() );
		$this->assertSame( 400, $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'size_bytes' => 5368709121 ) ) )->get_status() );
		$this->assertSame( 400, $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'visibility' => 'secret' ) ) )->get_status() );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_complete_upload() {
		$this->as_role( 'author' );
		$this->queue_response(
			200,
			array(
				'video'      => array( 'id' => 'vid_newupload0001' ),
				'upload_url' => 'https://storage.example/put',
			)
		);
		$this->assertSame( 201, $this->dispatch( 'POST', '/uploads', $this->upload_params() )->get_status() );
		$this->http_requests = array();
		$this->queue_response(
			200,
			array(
				'video' => array(
					'id'     => 'vid_newupload0001',
					'status' => 'processing',
				),
			)
		);
		$response = $this->dispatch( 'POST', '/uploads/vid_newupload0001/complete' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'video_id' => 'vid_newupload0001',
				'status'   => 'processing',
			),
			$response->get_data()
		);
		$this->assertSame( '{"id":"vid_newupload0001"}', $this->http_requests[0]['args']['body'] );
	}

	public function test_complete_upload_rejects_bad_ids() {
		$this->as_role( 'author' );
		$this->assertSame( 404, $this->dispatch( 'POST', '/uploads/../complete' )->get_status() );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_create_upload_rejects_a_malformed_video_id_from_the_api() {
		$this->as_role( 'author' );
		$this->queue_response(
			200,
			array(
				'video'      => array( 'id' => 'vid_"><script>' ),
				'upload_url' => 'https://storage.example/put',
			)
		);
		$response = $this->dispatch( 'POST', '/uploads', $this->upload_params() );
		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'transcodely_invalid_response', $response->get_data()['code'] );
	}

	public function test_complete_upload_only_for_uploads_this_user_created() {
		$this->as_role( 'author' );
		$this->assertSame( 404, $this->dispatch( 'POST', '/uploads/vid_notcreatedhere1/complete' )->get_status() );
		$this->assertCount( 0, $this->http_requests, 'no API call for a foreign id' );

		$this->queue_response(
			200,
			array(
				'video'      => array( 'id' => 'vid_createdhere001' ),
				'upload_url' => 'https://storage.example/put',
			)
		);
		$this->assertSame( 201, $this->dispatch( 'POST', '/uploads', $this->upload_params() )->get_status() );

		// Another uploader cannot complete it.
		$this->as_role( 'author' );
		$this->assertSame( 404, $this->dispatch( 'POST', '/uploads/vid_createdhere001/complete' )->get_status() );
		$this->assertCount( 1, $this->http_requests );
	}

	// --- upload idempotency ----------------------------------------------

	const CLIENT_KEY = 'b0b1b2b3b4b5b6b7b8b9babbbcbdbebf';

	private function created_upload( $video_id = 'vid_idempotent0001' ) {
		return array(
			'video'             => array( 'id' => $video_id ),
			'upload_url'        => 'https://storage.example/put/' . $video_id,
			'upload_expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS ),
		);
	}

	private function sent_idempotency_key( $index ) {
		$headers = $this->http_requests[ $index ]['args']['headers'];
		return isset( $headers['Idempotency-Key'] ) ? $headers['Idempotency-Key'] : null;
	}

	public function test_create_upload_sends_an_idempotency_key_bound_to_the_user() {
		$this->as_role( 'author' );
		$this->queue_response( 200, $this->created_upload() );
		$this->assertSame( 201, $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'idempotency_key' => self::CLIENT_KEY ) ) )->get_status() );
		$first = $this->sent_idempotency_key( 0 );
		$this->assertIsString( $first );
		$this->assertMatchesRegularExpression( '/^wpup_[0-9a-f]{40}$/', $first );
		$this->assertStringNotContainsString( self::CLIENT_KEY, $first, 'the browser key is not sent as is' );

		// Another user sending the same browser key gets a different API key, so the API can
		// never hand one user's upload address to another.
		$this->as_role( 'author' );
		$this->queue_response( 200, $this->created_upload( 'vid_idempotent0002' ) );
		$this->assertSame( 201, $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'idempotency_key' => self::CLIENT_KEY ) ) )->get_status() );
		$this->assertNotSame( $first, $this->sent_idempotency_key( 1 ) );
	}

	public function test_create_upload_without_a_browser_key_still_sends_one() {
		$this->as_role( 'author' );
		$this->queue_response( 200, $this->created_upload() );
		$this->assertSame( 201, $this->dispatch( 'POST', '/uploads', $this->upload_params() )->get_status() );
		$this->assertMatchesRegularExpression( '/^wpup_[0-9a-f]{40}$/', (string) $this->sent_idempotency_key( 0 ) );
	}

	/**
	 * The orphan-video gap: the browser lost the answer to a create call that succeeded and
	 * tries again. The retry must give back the same video and upload address, and must not
	 * create a second video.
	 */
	public function test_a_retried_create_upload_returns_the_same_video() {
		$this->as_role( 'author' );
		$params = $this->upload_params( array( 'idempotency_key' => self::CLIENT_KEY ) );
		$this->queue_response( 200, $this->created_upload() );
		$this->queue_response( 200, $this->created_upload( 'vid_secondvideo0001' ) );

		$first  = $this->dispatch( 'POST', '/uploads', $params );
		$second = $this->dispatch( 'POST', '/uploads', $params );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 201, $second->get_status() );
		$this->assertSame( $first->get_data(), $second->get_data() );
		$this->assertSame( 'vid_idempotent0001', $second->get_data()['video_id'] );
		$this->assertCount( 1, $this->http_requests, 'one CreateUpload call, so one video' );
	}

	public function test_a_retry_from_another_user_is_not_served_from_the_first_users_answer() {
		$this->as_role( 'author' );
		$this->queue_response( 200, $this->created_upload() );
		$this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'idempotency_key' => self::CLIENT_KEY ) ) );

		$this->as_role( 'author' );
		$this->queue_response( 200, $this->created_upload( 'vid_otheruser00001' ) );
		$response = $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'idempotency_key' => self::CLIENT_KEY ) ) );
		$this->assertSame( 'vid_otheruser00001', $response->get_data()['video_id'] );
		$this->assertCount( 2, $this->http_requests );
	}

	public function test_the_same_key_with_other_details_goes_to_the_api() {
		$this->as_role( 'author' );
		$this->queue_response( 200, $this->created_upload() );
		$this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'idempotency_key' => self::CLIENT_KEY ) ) );
		$this->queue_response( 409, array( 'code' => 'already_exists', 'message' => 'Idempotency-Key has been used with a different request body' ) );
		$response = $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'idempotency_key' => self::CLIENT_KEY, 'title' => 'Other' ) ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'transcodely_already_exists', $response->get_data()['code'] );
		$this->assertCount( 2, $this->http_requests );
	}

	public function test_a_replay_the_api_cannot_answer_asks_the_browser_to_start_over() {
		$this->as_role( 'author' );
		$this->queue_response(
			409,
			array(
				'code'    => 'already_exists',
				'message' => 'Idempotency-Key replay: re-fetch the resource',
			),
			array( 'idempotent-replay' => '1' )
		);
		$response = $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'idempotency_key' => self::CLIENT_KEY ) ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'transcodely_upload_replay_lost', $response->get_data()['code'] );
	}

	public function test_a_malformed_idempotency_key_is_refused() {
		$this->as_role( 'author' );
		foreach ( array( 'short', 'has spaces in it 0123456789', str_repeat( 'a', 65 ) ) as $bad ) {
			$this->assertSame( 400, $this->dispatch( 'POST', '/uploads', $this->upload_params( array( 'idempotency_key' => $bad ) ) )->get_status(), $bad );
		}
		$this->assertCount( 0, $this->http_requests );
	}

	// --- completion -------------------------------------------------------

	public function test_completion_requires_login() {
		$this->as_role( '' );
		$response = $this->dispatch(
			'POST',
			'/completion',
			array(
				'video_id' => self::VIDEO_ID,
				'post_id'  => 1,
			)
		);
		$this->assertSame( 401, $response->get_status() );
	}

	public function test_completion_for_logged_in_users_is_delegated() {
		$this->as_role( 'subscriber' );
		$response = $this->dispatch(
			'POST',
			'/completion',
			array(
				'video_id' => self::VIDEO_ID,
				'post_id'  => 1,
			)
		);
		if ( class_exists( '\\Transcodely\\WP\\Completion' ) ) {
			$this->assertNotSame( 401, $response->get_status() );
			$this->assertNotSame( 501, $response->get_status() );
		} else {
			$this->assertSame( 501, $response->get_status() );
			$this->assertSame( 'transcodely_completion_unavailable', $response->get_data()['code'] );
		}
	}
}
