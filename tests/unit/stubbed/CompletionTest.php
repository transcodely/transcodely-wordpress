<?php
/**
 * Completion decision table (DESIGN.md security rule 5) with fakes, plus the
 * GetViewerProgress contract parsing.
 *
 * @package Transcodely
 */

// phpcs:disable

namespace Transcodely\WP\Tests\Stubbed;

require_once __DIR__ . '/stubs.php';

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Completion;
use Transcodely\WP\Contract\Viewer_Progress;
use Transcodely\WP\Lms\Lms;

final class Fake_Lms implements Lms {
	public $access   = true;
	public $complete = false;
	public $mark_ok  = true;
	public $marked   = array();
	public function slug(): string {
		return 'fake';
	}
	public function is_active(): bool {
		return true;
	}
	public function claims_post( int $post_id ): bool {
		return true;
	}
	public function user_has_access( int $user_id, int $post_id ): bool {
		return $this->access;
	}
	public function is_complete( int $user_id, int $post_id ): bool {
		return $this->complete;
	}
	public function mark_complete( int $user_id, int $post_id ): bool {
		$this->marked[] = array( $user_id, $post_id );
		if ( $this->mark_ok ) {
			$this->complete = true;
		}
		return $this->mark_ok;
	}
}

final class CompletionTest extends TestCase {

	const VID  = 'vid_a1b2c3d4e5f6g7';
	const POST = 42;
	const USER = 7;

	/** @var Fake_Lms */
	private $lms;
	/** @var array|\WP_Error|null Response the fake Connect call returns. */
	private $api;
	/** @var array */
	private $api_calls;
	/** @var string|null */
	private $content;
	/** @var bool */
	private $has_adapter;
	/** @var string */
	private $password = '';
	/** @var array<int,string> Synced pattern id => content. */
	private $patterns = array();
	/** @var bool */
	private $embed_allowed = true;
	/** @var array[] Embeds the access check was asked about. */
	private $access_asked = array();

	protected function setUp(): void {
		\tc_reset();
		$this->lms         = new Fake_Lms();
		$this->api_calls   = array();
		$this->content     = '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:transcodely/video {"videoId":"' . self::VID . '","access":"auto"} /-->';
		$this->has_adapter = true;
		$this->api         = self::progress( true );
	}

	private static function progress( bool $completed, array $extra = array() ): array {
		return array(
			'progress' => array_merge(
				array(
					'id'              => 'vpg_x',
					'object'          => 'viewer_progress',
					'video_id'        => self::VID,
					'viewer_id'       => 'wp_viewer7',
					'percent_played' => $completed ? 0.93 : 0.4,
					'completed'       => $completed,
					'completed_at'    => $completed ? '2026-12-01T10:12:44Z' : null,
				),
				$extra
			),
		);
	}

	private function completion(): Completion {
		return Completion::with_connect_call(
			static function ( $user_id ) {
				return 'wp_viewer' . $user_id;
			},
			function ( $path, $body ) {
				$this->api_calls[] = array( $path, $body );
				if ( $this->api instanceof \Throwable ) {
					throw $this->api;
				}
				return $this->api;
			}
		)->with_lookups( $this->lookups() );
	}

	private function lookups(): array {
		return array(
			'adapter_for_post' => function ( $post_id ) {
				return $this->has_adapter ? $this->lms : null;
			},
			'post_lookup'      => function ( $post_id ) {
				return self::POST === $post_id ? array(
					'content'  => $this->content,
					'password' => $this->password,
				) : null;
			},
			'pattern_content'  => function ( $ref ) {
				return isset( $this->patterns[ $ref ] ) ? $this->patterns[ $ref ] : null;
			},
			'embed_access'     => function ( $embed, $user_id, $post_id ) {
				$this->access_asked[] = $embed;
				return $this->embed_allowed;
			},
		);
	}

	private function decide( int $user = self::USER, string $vid = self::VID, int $post = self::POST ) {
		return $this->completion()->decide( $user, $vid, $post );
	}

	private function assertBody( $result, bool $completed, bool $marked, string $reason ): void {
		$this->assertIsArray( $result );
		$this->assertSame(
			array(
				'completed' => $completed,
				'marked'    => $marked,
				'reason'    => $reason,
			),
			$result
		);
	}

	public function test_not_logged_in_is_an_error_and_touches_nothing(): void {
		$r = $this->decide( 0 );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'transcodely_not_logged_in', $r->get_error_code() );
		$this->assertSame( 401, $r->get_error_data()['status'] );
		$this->assertSame( array(), $this->api_calls );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_post_that_does_not_embed_the_video(): void {
		$this->content = '<!-- wp:transcodely/video {"videoId":"vid_other"} /-->';
		$this->assertBody( $this->decide(), false, false, 'video_not_in_post' );
		$this->assertSame( array(), $this->api_calls );
	}

	public function test_unknown_or_unpublished_post(): void {
		$this->assertBody( $this->decide( self::USER, self::VID, 999 ), false, false, 'post_not_found' );
	}

	public function test_post_no_lms_owns(): void {
		$this->has_adapter = false;
		$this->assertBody( $this->decide(), false, false, 'not_a_lesson' );
		$this->assertSame( array(), $this->api_calls );
	}

	public function test_no_access(): void {
		$this->lms->access = false;
		$this->assertBody( $this->decide(), false, false, 'no_access' );
		$this->assertSame( array(), $this->api_calls );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_progress_not_completed_does_not_mark(): void {
		$this->api = self::progress( false );
		$this->assertBody( $this->decide(), false, false, 'not_completed' );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_no_progress_record_yet(): void {
		$this->api = new \WP_Error( 'not_found', 'no progress' );
		$this->assertBody( $this->decide(), false, false, 'no_progress' );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_progress_completed_marks(): void {
		$this->assertBody( $this->decide(), true, true, 'marked' );
		$this->assertSame( array( array( self::USER, self::POST ) ), $this->lms->marked );
		$this->assertSame(
			array(
				array(
					'transcodely.v1.VideoService/GetViewerProgress',
					array(
						'video_id'  => self::VID,
						'viewer_id' => 'wp_viewer7',
					),
				),
			),
			$this->api_calls,
			'Asks for this user\'s viewer id, never a browser-supplied one.'
		);
	}

	public function test_already_complete_is_idempotent(): void {
		$c = $this->completion();
		$this->assertBody( $c->decide( self::USER, self::VID, self::POST ), true, true, 'marked' );
		$this->assertBody( $c->decide( self::USER, self::VID, self::POST ), true, false, 'already_complete' );
		$this->assertCount( 1, $this->lms->marked );
		$this->assertCount( 1, $this->api_calls, 'No API call once the LMS has it complete.' );
	}

	public function test_api_error_is_retryable_and_never_marks(): void {
		$this->api = new \WP_Error( 'unavailable', 'down' );
		$r         = $this->decide();
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'transcodely_progress_unavailable', $r->get_error_code() );
		$this->assertSame( 503, $r->get_error_data()['status'] );
		$this->assertTrue( $r->get_error_data()['retryable'] );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_transport_exception_is_retryable_and_never_marks(): void {
		$this->api = new \RuntimeException( 'timeout' );
		$r         = $this->decide();
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 503, $r->get_error_data()['status'] );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_garbled_response_is_an_error_not_a_completion(): void {
		$this->api = array( 'completed' => true ); // Not wrapped in `progress`.
		$this->assertInstanceOf( \WP_Error::class, $this->decide() );
		$this->api = self::progress( false, array( 'completed' => 'true' ) ); // String, not boolean.
		$this->assertBody( $this->decide(), false, false, 'not_completed' );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_record_for_another_viewer_is_rejected(): void {
		$this->api = self::progress( true, array( 'viewer_id' => 'wp_someone_else' ) );
		$this->assertInstanceOf( \WP_Error::class, $this->decide() );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_filter_can_veto_but_never_grant(): void {
		$GLOBALS['tc_filters']['transcodely_completion_verified'][] = static function () {
			return true;
		};
		$this->api = self::progress( false );
		$this->assertBody( $this->decide(), false, false, 'not_completed' );
		$this->api = new \WP_Error( 'unavailable', 'down' );
		$this->assertInstanceOf( \WP_Error::class, $this->decide() );
		$this->assertSame( array(), $this->lms->marked, 'A filter returning true must not bypass verification.' );

		$GLOBALS['tc_filters']['transcodely_completion_verified'] = array(
			static function () {
				return false;
			},
		);
		$this->api = self::progress( true );
		$this->assertBody( $this->decide(), true, false, 'vetoed' );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_lms_refusal_is_reported(): void {
		$this->lms->mark_ok = false;
		$this->assertBody( $this->decide(), true, false, 'lms_refused' );
	}

	public function test_invalid_ids_are_rejected(): void {
		$this->assertSame( 'transcodely_invalid_request', $this->decide( self::USER, 'vid_<script>', self::POST )->get_error_code() );
		$this->assertSame( 'transcodely_invalid_request', $this->decide( self::USER, self::VID, 0 )->get_error_code() );
	}

	public function test_rest_entry_point(): void {
		try {
			$req = new \WP_REST_Request( 'POST', '/transcodely/v1/completion' );
			$req->set_param( 'video_id', self::VID );
			$req->set_param( 'post_id', (string) self::POST );
			Completion::use_instance(
				$this->completion()->with_lookups(
					array(
						'current_user' => static function () {
							return CompletionTest::USER;
						},
					)
				)
			);
			$res = Completion::handle_rest( $req );
			$this->assertInstanceOf( \WP_REST_Response::class, $res );
			$this->assertSame( 200, $res->get_status() );
			$this->assertSame( 'marked', $res->get_data()['reason'] );

			$bad = new \WP_REST_Request( 'POST', '/transcodely/v1/completion' );
			$bad->set_param( 'video_id', array( 'x' ) );
			$bad->set_param( 'post_id', self::POST );
			$this->assertSame( 400, Completion::handle_rest( $bad )->get_error_data()['status'] );
		} finally {
			Completion::use_instance( null );
		}
	}

	// ---------- embed detection ----------

	public function test_embedded_video_ids(): void {
		$content = implode(
			"\n",
			array(
				'<!-- wp:transcodely/video {"videoId":"vid_block1","style":{"spacing":{"margin":"1em"}}} /-->',
				'<!-- wp:group --><div><!-- wp:transcodely/video {"videoId":"vid_nested"} /--></div><!-- /wp:group -->',
				'[transcodely id="vid_dq"]',
				"[transcodely title='x' id='vid_sq']",
				'[transcodely id=vid_bare complete_at="0.8"]',
				'[[transcodely id="vid_escaped"]]',
				'[transcodely_other id="vid_wrongtag"]',
				'[transcodely id="not_a_vid"]',
				'<!-- wp:transcodely/video {"videoId":"vid_closer"} --><div></div><!-- /wp:transcodely/video -->',
			)
		);
		$this->assertSame(
			array( 'vid_block1', 'vid_nested', 'vid_closer', 'vid_dq', 'vid_sq', 'vid_bare' ),
			Completion::embedded_video_ids( $content )
		);
		$this->assertFalse( Completion::post_embeds_video( $content, 'vid_escaped' ) );
		$this->assertFalse( Completion::post_embeds_video( 'Watch vid_dq now', 'vid_dq' ) );
	}

	// ---------- contract parsing ----------

	public function test_viewer_progress_parses_contract_fields(): void {
		$p = Viewer_Progress::from_response( self::progress( true ) );
		$this->assertInstanceOf( Viewer_Progress::class, $p );
		$this->assertTrue( $p->found );
		$this->assertTrue( $p->completed );
		$this->assertSame( 0.93, $p->percent_played );
		$this->assertSame( '2026-12-01T10:12:44Z', $p->completed_at );

		$q = Viewer_Progress::from_response( self::progress( false, array( 'percent_played' => 7 ) ) );
		$this->assertFalse( $q->completed );
		$this->assertSame( 1.0, $q->percent_played );
		$this->assertNull( $q->completed_at );
	}
	// ---------- review fixes: threshold, embed access, password, patterns, adapter filter ----------

	public function test_player_url_threshold_cannot_lower_the_embeds_threshold(): void {
		// The viewer opened the player with &complete_at=0.1: the API says completed at 15%.
		$this->api = self::progress( true, array( 'percent_played' => 0.15 ) );
		$this->assertBody( $this->decide(), false, false, 'below_threshold' );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_embed_complete_at_is_the_threshold(): void {
		$this->content = '<!-- wp:transcodely/video {"videoId":"' . self::VID . '","completeAt":0.5} /-->';
		$this->api     = self::progress( true, array( 'percent_played' => 0.55 ) );
		$this->assertBody( $this->decide(), true, true, 'marked' );

		$this->lms     = new Fake_Lms();
		$this->content = '[transcodely id="' . self::VID . '" complete_at="0.8"]';
		$this->api     = self::progress( true, array( 'percent_played' => 0.75 ) );
		$this->assertBody( $this->decide(), false, false, 'below_threshold' );
		$this->api = self::progress( true, array( 'percent_played' => 0.8 ) );
		$this->assertBody( $this->decide(), true, true, 'marked' );
	}

	public function test_embed_threshold_is_clamped_and_defaults(): void {
		$this->assertSame( 0.1, Completion::threshold( '0.01' ) );
		$this->assertSame( 1.0, Completion::threshold( 5 ) );
		$this->assertSame( 0.9, Completion::threshold( null ) );
		$this->assertSame( 0.9, Completion::threshold( 'abc' ) );
		$this->assertSame( 0.75, Completion::threshold( '0.75' ) );

		$this->content = '<!-- wp:transcodely/video {"videoId":"' . self::VID . '","completeAt":0.01} /-->';
		$this->api     = self::progress( true, array( 'percent_played' => 0.05 ) );
		$this->assertBody( $this->decide(), false, false, 'below_threshold' );
	}

	public function test_a_response_with_only_the_old_percent_watched_name_does_not_complete(): void {
		// 2026-11-29: percent_watched was renamed percent_played before release.
		// The old name is not read, so such a response must fail closed.
		$old = self::progress( true );
		unset( $old['progress']['percent_played'] );
		$old['progress']['percent_watched'] = 0.99;
		$this->api                          = $old;
		$this->assertBody( $this->decide(), false, false, 'below_threshold' );
		$this->assertSame( array(), $this->lms->marked );
		$this->assertSame( 0.0, Viewer_Progress::from_response( $old )->percent_played );
	}

	public function test_the_embeds_own_access_rule_applies(): void {
		$this->content       = '[transcodely id="' . self::VID . '" access="capability" capability="edit_posts"]';
		$this->embed_allowed = false;
		$this->assertBody( $this->decide(), false, false, 'no_access' );
		$this->assertSame( array(), $this->api_calls );
		$this->assertSame( 'capability', $this->access_asked[0]['access'] );
		$this->assertSame( 'edit_posts', $this->access_asked[0]['capability'] );
		$this->assertSame( self::VID, $this->access_asked[0]['video_id'] );
	}

	public function test_purchased_and_member_embeds_carry_their_ids_to_the_access_check(): void {
		$this->content       = '[transcodely id="' . self::VID . '" access="purchased" products="456, 123,abc,-4,123"]'
			. '<!-- wp:transcodely/video {"videoId":"' . self::VID . '","access":"member","memberships":[34,12,"x"]} /-->';
		$this->embed_allowed = false;
		$this->assertBody( $this->decide(), false, false, 'no_access' );
		$this->assertSame( array(), $this->api_calls );
		$this->assertCount( 2, $this->access_asked );
		$by_rule = array_column( $this->access_asked, null, 'access' );
		$this->assertSame( array( 123, 456 ), $by_rule['purchased']['products'] );
		$this->assertSame( array( 12, 34 ), $by_rule['member']['memberships'] );
		$this->assertSame( array(), $this->lms->marked );
	}

	public function test_password_protected_post_is_refused(): void {
		$this->password = 'secret';
		$this->assertBody( $this->decide(), false, false, 'password_protected' );
		$this->assertSame( array(), $this->api_calls );
	}

	public function test_synced_pattern_is_followed_one_level(): void {
		$this->content     = "<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->\n<!-- wp:block {\"ref\":9} /-->";
		$this->patterns[9] = '<!-- wp:transcodely/video {"videoId":"' . self::VID . '","completeAt":0.6} /-->';
		$this->api         = self::progress( true, array( 'percent_played' => 0.65 ) );
		$this->assertBody( $this->decide(), true, true, 'marked' );

		$this->lms          = new Fake_Lms();
		$this->patterns[9]  = '<!-- wp:block {"ref":10} /-->';
		$this->patterns[10] = '<!-- wp:transcodely/video {"videoId":"' . self::VID . '"} /-->';
		$this->assertBody( $this->decide(), false, false, 'video_not_in_post' );
	}

	public function test_default_adapter_resolution_honours_the_lms_adapter_filter(): void {
		\Transcodely\WP\Lms\Registry::use_adapters( array() );
		$GLOBALS['tc_filters']['transcodely_lms_adapter'][] = function () {
			return $this->lms;
		};
		$lookups = $this->lookups();
		unset( $lookups['adapter_for_post'] );
		$c = Completion::with_connect_call(
			static function ( $user_id ) {
				return 'wp_viewer' . $user_id;
			},
			function () {
				return $this->api;
			}
		)->with_lookups( $lookups );
		try {
			$this->assertBody( $c->decide( self::USER, self::VID, self::POST ), true, true, 'marked' );
		} finally {
			\Transcodely\WP\Lms\Registry::use_adapters( null );
		}
	}
}
