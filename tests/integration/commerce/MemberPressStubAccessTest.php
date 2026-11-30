<?php
/**
 * The `member` access rule against the MemberPress STUB (bin/test-integration.sh memberpress-stub).
 * MemberPress is commercial; this is untested against the real plugin.
 *
 * @package Transcodely
 */

// phpcs:disable WordPress.Files.FileName

namespace Transcodely\WP\Tests\Commerce;

use Transcodely\WP\Commerce\Memberpress;
use Transcodely\WP\Completion;
use Transcodely\WP\Embed_Renderer;
use Transcodely\WP\Tests\Test_Case;
use Transcodely\WP\Viewer;

final class MemberPressStubAccessTest extends Test_Case {

	const GOLD   = 12;
	const SILVER = 34;
	const OTHER  = 56;

	/** @var int */
	private $member;
	/** @var int */
	private $lapsed;
	/** @var int */
	private $outsider;

	public function set_up() {
		parent::set_up();
		if ( 'memberpress-stub' !== TRANSCODELY_TEST_LMS ) {
			$this->markTestSkipped( 'Runs with bin/test-integration.sh memberpress-stub.' );
		}
		Completion::use_instance( null );
		$this->configure();
		$this->member   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->lapsed   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->outsider = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		tc_mepr_subscribe( $this->member, self::SILVER );
		tc_mepr_subscribe( $this->lapsed, self::GOLD, false );
		tc_mepr_subscribe( $this->outsider, self::OTHER );
	}

	public function tear_down() {
		Completion::use_instance( null );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function shortcode(): string {
		return '[transcodely id="' . self::VIDEO_ID . '" access="member" memberships="' . self::GOLD . ',' . self::SILVER . '"]';
	}

	private function render_as( int $user_id ): string {
		$this->make_current_post( $this->shortcode() );
		wp_set_current_user( $user_id );
		return do_shortcode( $this->shortcode() );
	}

	private function assertNotMember( string $html ): void {
		$this->assertStringNotContainsString( '<iframe', $html );
		$this->assertStringContainsString( 'This video is for members.', $html );
		$this->assertNull( $this->token_in( $html ) );
		$this->assertNoSecrets( $html );
	}

	public function test_stub_is_loaded_and_the_gate_is_active(): void {
		$this->assertTrue( class_exists( 'MeprUser' ) );
		$this->assertTrue( ( new Memberpress() )->is_active() );
	}

	public function test_active_member_sees_the_player_with_their_own_token(): void {
		$html  = $this->render_as( $this->member );
		$token = $this->token_in( $html );
		$this->assertNotNull( $token );
		$this->assertTokenSigned( $token );
		$this->assertSame( Viewer::id_for_user( $this->member ), $this->token_claims( $token )['sub'] );
		$this->assertNoSecrets( $html );
	}

	public function test_lapsed_member_and_member_of_another_plan_are_refused(): void {
		$this->assertNotMember( $this->render_as( $this->lapsed ) );
		$this->assertNotMember( $this->render_as( $this->outsider ) );
	}

	public function test_logged_out_gets_the_login_prompt(): void {
		$html = $this->render_as( 0 );
		$this->assertStringContainsString( 'transcodely-embed--locked', $html );
		$this->assertNull( $this->token_in( $html ) );
	}

	public function test_membership_ending_stops_new_tokens(): void {
		$this->assertNotNull( $this->token_in( $this->render_as( $this->member ) ) );
		tc_mepr_subscribe( $this->member, self::SILVER, false );
		$this->assertNotMember( do_shortcode( $this->shortcode() ) );
	}

	public function test_block_attribute(): void {
		$block = '<!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '","access":"member","memberships":[' . self::SILVER . ']} /-->';
		$this->make_current_post( $block );
		wp_set_current_user( $this->member );
		$this->assertNotNull( $this->token_in( do_blocks( $block ) ) );
		wp_set_current_user( $this->outsider );
		$this->assertNotMember( do_blocks( $block ) );
	}

	public function test_token_bearing_page_sends_no_cache_headers(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => $this->shortcode() ) );
		wp_set_current_user( $this->member );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( Embed_Renderer::needs_nocache() );
		$this->assertStringContainsString( 'no-store', Embed_Renderer::filter_headers( array() )['Cache-Control'] );
	}

	public function test_completion_needs_the_membership_too(): void {
		$lesson = self::factory()->post->create( array( 'post_content' => $this->shortcode() ) );
		$filter = static function () {
			return new class() {
				public function user_has_access( $user_id, $post_id ) {
					return true;
				}
				public function is_complete( $user_id, $post_id ) {
					return (bool) get_user_meta( $user_id, 'tc_done_' . $post_id, true );
				}
				public function mark_complete( $user_id, $post_id ) {
					return (bool) update_user_meta( $user_id, 'tc_done_' . $post_id, 1 );
				}
			};
		};
		add_filter( 'transcodely_lms_adapter', $filter );
		try {
			foreach ( array( $this->lapsed, $this->outsider ) as $user_id ) {
				wp_set_current_user( $user_id );
				$request = new \WP_REST_Request( 'POST', '/transcodely/v1/completion' );
				$request->set_param( 'video_id', self::VIDEO_ID );
				$request->set_param( 'post_id', $lesson );
				$response = rest_do_request( $request );
				$this->assertSame( 200, $response->get_status(), 'refused before any API call' );
				$this->assertSame( 'no_access', $response->get_data()['reason'] );
				$this->assertFalse( (bool) get_user_meta( $user_id, 'tc_done_' . $lesson, true ) );
			}
			$this->assertCount( 0, $this->http_requests );

			$this->queue_response(
				200,
				array(
					'progress' => array(
						'video_id'        => self::VIDEO_ID,
						'viewer_id'       => Viewer::id_for_user( $this->member ),
						'percent_played' => 0.95,
						'completed'       => true,
					),
				)
			);
			wp_set_current_user( $this->member );
			$request = new \WP_REST_Request( 'POST', '/transcodely/v1/completion' );
			$request->set_param( 'video_id', self::VIDEO_ID );
			$request->set_param( 'post_id', $lesson );
			$this->assertSame( 'marked', rest_do_request( $request )->get_data()['reason'] );
		} finally {
			remove_filter( 'transcodely_lms_adapter', $filter );
		}
	}
}
