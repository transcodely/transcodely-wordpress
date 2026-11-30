<?php
/**
 * A course plugin plugged in through the `transcodely_lms_adapter` filter gets the same
 * verified completion as the built-in adapters (runs with LMS=none).
 *
 * @package Transcodely
 */

// phpcs:disable WordPress.Files.FileName

namespace Transcodely\WP\Tests\Lms;

use Transcodely\WP\Completion;
use Transcodely\WP\Tests\Test_Case;
use Transcodely\WP\Viewer;

final class FilterAdapterCompletionTest extends Test_Case {

	/** @var callable */
	private $filter;

	public function set_up() {
		parent::set_up();
		if ( 'none' !== TRANSCODELY_TEST_LMS ) {
			$this->markTestSkipped( 'Runs with bin/test-integration.sh none.' );
		}
		Completion::use_instance( null );
		$this->configure();
		$this->filter = static function ( $adapter, $post_id ) {
			return new class() {
				public function user_has_access( $user_id, $post_id ) {
					return (bool) get_user_meta( $user_id, 'tc_enrolled_' . $post_id, true );
				}
				public function is_complete( $user_id, $post_id ) {
					return (bool) get_user_meta( $user_id, 'tc_done_' . $post_id, true );
				}
				public function mark_complete( $user_id, $post_id ) {
					return (bool) update_user_meta( $user_id, 'tc_done_' . $post_id, 1 );
				}
			};
		};
		add_filter( 'transcodely_lms_adapter', $this->filter, 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'transcodely_lms_adapter', $this->filter, 10 );
		Completion::use_instance( null );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_filter_supplied_adapter_is_used_for_completion(): void {
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$post = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '"} /-->',
			)
		);
		update_user_meta( $user, 'tc_enrolled_' . $post, 1 );
		$this->queue_response(
			200,
			array(
				'progress' => array(
					'video_id'        => self::VIDEO_ID,
					'viewer_id'       => Viewer::id_for_user( $user ),
					'percent_played' => 0.95,
					'completed'       => true,
					'completed_at'    => '2026-12-01T10:12:44Z',
				),
			)
		);
		wp_set_current_user( $user );
		$request = new \WP_REST_Request( 'POST', '/transcodely/v1/completion' );
		$request->set_param( 'video_id', self::VIDEO_ID );
		$request->set_param( 'post_id', $post );
		$response = rest_do_request( $request );
		$this->assertSame( 'marked', $response->get_data()['reason'] );
		$this->assertTrue( (bool) get_user_meta( $user, 'tc_done_' . $post, true ) );
	}
}
