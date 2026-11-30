<?php
/**
 * Shortcode and block rendering, access rules, tokens.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Settings;
use Transcodely\WP\Viewer;

/**
 * Fake LMS adapter: grants access to a fixed set of user ids.
 */
class Fake_Lms_Adapter {

	/**
	 * Enrolled user ids.
	 *
	 * @var int[]
	 */
	public $enrolled = array();

	/**
	 * Access check.
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function user_has_access( $user_id, $post_id ) {
		return in_array( (int) $user_id, $this->enrolled, true );
	}
}

/**
 * Rendering through [transcodely] and transcodely/video.
 */
class EmbedRenderTest extends Test_Case {

	/**
	 * Fake adapter installed by with_lms().
	 *
	 * @var Fake_Lms_Adapter|null
	 */
	private $adapter;

	/**
	 * Post the fake LMS claims.
	 *
	 * @var int
	 */
	private $lesson_id = 0;

	public function set_up() {
		parent::set_up();
		$this->configure();
		$this->adapter   = null;
		$this->lesson_id = 0;
		add_filter( 'transcodely_lms_adapter', array( $this, 'lms_adapter' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'transcodely_lms_adapter', array( $this, 'lms_adapter' ), 10 );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Filter callback.
	 *
	 * @param object|null $adapter Adapter.
	 * @param int         $post_id Post id.
	 * @return object|null
	 */
	public function lms_adapter( $adapter, $post_id ) {
		return ( $this->adapter && $post_id === $this->lesson_id ) ? $this->adapter : $adapter;
	}

	private function with_lms( $post_id, array $enrolled = array() ) {
		$this->adapter           = new Fake_Lms_Adapter();
		$this->adapter->enrolled = $enrolled;
		$this->lesson_id         = $post_id;
	}

	private function shortcode( $atts = '' ) {
		$shortcode = '[transcodely id="' . self::VIDEO_ID . '"' . ( $atts ? ' ' . $atts : '' ) . ']';
		$this->put_in_current_post( $shortcode );
		return do_shortcode( $shortcode );
	}

	/**
	 * Make the current (published) post contain exactly this embed, as on a real page.
	 * Tokens are only minted for embeds the published post really contains.
	 *
	 * @param string $content Content.
	 */
	private function put_in_current_post( $content ) {
		$post_id = (int) get_the_ID();
		if ( $post_id <= 0 ) {
			return;
		}
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => $content,
			)
		);
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
	}

	private function login( $role ) {
		$user_id = self::factory()->user->create(
			array(
				'role'       => $role,
				'user_email' => $role . '-viewer@example.com',
				'user_login' => $role . '_viewer',
			)
		);
		wp_set_current_user( $user_id );
		return $user_id;
	}

	private function assertPlayer( $html ) {
		$this->assertStringContainsString( '<iframe', $html );
		$this->assertStringContainsString( 'src="' . self::PLAY_BASE . '/v/' . self::VIDEO_ID, $html );
		$this->assertStringContainsString( 'data-transcodely-video="' . self::VIDEO_ID . '"', $html );
		$this->assertStringContainsString( 'allow="autoplay; fullscreen; picture-in-picture"', $html );
		$this->assertStringContainsString( 'loading="lazy"', $html );
		$this->assertNoSecrets( $html );
	}

	private function assertLoginPrompt( $html ) {
		$this->assertStringNotContainsString( '<iframe', $html );
		$this->assertStringContainsString( 'transcodely-embed--locked', $html );
		$this->assertStringContainsString( 'wp-login.php', $html );
		$this->assertNull( $this->token_in( $html ) );
		$this->assertNoSecrets( $html );
	}

	private function assertDenied( $html ) {
		$this->assertStringNotContainsString( '<iframe', $html );
		$this->assertStringContainsString( 'You do not have access to this lesson', $html );
		$this->assertNull( $this->token_in( $html ) );
		$this->assertNoSecrets( $html );
	}

	// --- everyone ---------------------------------------------------------

	public function test_everyone_anonymous_gets_player_without_token() {
		$this->make_current_post();
		$html = $this->shortcode( 'access="everyone"' );
		$this->assertPlayer( $html );
		$this->assertNull( $this->token_in( $html ), 'anonymous visitors never get a token' );
	}

	public function test_everyone_logged_in_gets_token() {
		$this->make_current_post();
		$this->login( 'subscriber' );
		$html = $this->shortcode( 'access="everyone"' );
		$this->assertPlayer( $html );
		$this->assertNotNull( $this->token_in( $html ) );
	}

	// --- logged_in --------------------------------------------------------

	public function test_logged_in_rule() {
		$this->make_current_post();
		$this->assertLoginPrompt( $this->shortcode( 'access="logged_in"' ) );

		$this->login( 'subscriber' );
		$html = $this->shortcode( 'access="logged_in"' );
		$this->assertPlayer( $html );
		$this->assertNotNull( $this->token_in( $html ) );
	}

	// --- capability -------------------------------------------------------

	public function test_capability_rule() {
		$this->make_current_post();
		$this->assertLoginPrompt( $this->shortcode( 'access="capability" capability="edit_posts"' ) );

		$this->login( 'subscriber' );
		$this->assertDenied( $this->shortcode( 'access="capability" capability="edit_posts"' ) );

		$this->login( 'editor' );
		$html = $this->shortcode( 'access="capability" capability="edit_posts"' );
		$this->assertPlayer( $html );
		$this->assertNotNull( $this->token_in( $html ) );
	}

	public function test_capability_rule_without_capability_denies() {
		$this->make_current_post();
		$this->login( 'administrator' );
		$this->assertDenied( $this->shortcode( 'access="capability"' ) );
	}

	// --- enrolled ---------------------------------------------------------

	public function test_enrolled_without_lms_denies_students() {
		$this->make_current_post();
		$this->assertLoginPrompt( $this->shortcode( 'access="enrolled"' ) );
		$this->login( 'subscriber' );
		$this->assertDenied( $this->shortcode( 'access="enrolled"' ) );
	}

	public function test_enrolled_with_lms_adapter() {
		$post_id  = $this->make_current_post();
		$student  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$stranger = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->with_lms( $post_id, array( $student ) );

		$this->assertLoginPrompt( $this->shortcode( 'access="enrolled"' ) );

		wp_set_current_user( $stranger );
		$this->assertDenied( $this->shortcode( 'access="enrolled"' ) );

		wp_set_current_user( $student );
		$html = $this->shortcode( 'access="enrolled"' );
		$this->assertPlayer( $html );
		$this->assertNotNull( $this->token_in( $html ) );
		$this->assertStringContainsString( 'data-transcodely-post="' . $post_id . '"', $html );
	}

	public function test_enrolled_lets_the_post_editor_preview() {
		$post_id = $this->make_current_post();
		$this->with_lms( $post_id, array() );
		$this->login( 'editor' );
		$this->assertPlayer( $this->shortcode( 'access="enrolled"' ) );
	}

	// --- auto -------------------------------------------------------------

	public function test_auto_without_lms_is_everyone() {
		$this->make_current_post();
		$html = $this->shortcode();
		$this->assertPlayer( $html );
		$this->assertNull( $this->token_in( $html ) );
	}

	public function test_auto_on_lms_lesson_is_enrolled() {
		$post_id = $this->make_current_post();
		$student = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$other   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->with_lms( $post_id, array( $student ) );

		$this->assertLoginPrompt( $this->shortcode() );
		wp_set_current_user( $other );
		$this->assertDenied( $this->shortcode() );
		wp_set_current_user( $student );
		$this->assertPlayer( $this->shortcode() );
	}

	// --- tokens -----------------------------------------------------------

	public function test_no_signing_key_means_no_token() {
		$this->configure(
			array(
				Settings::OPT_KEY_ID => null,
				Settings::OPT_SECRET => null,
			)
		);
		$this->make_current_post();
		$this->login( 'subscriber' );
		$html = $this->shortcode( 'access="logged_in"' );
		$this->assertPlayer( $html );
		$this->assertNull( $this->token_in( $html ) );
	}

	public function test_token_claims_without_overlay() {
		$this->make_current_post();
		$user_id = $this->login( 'subscriber' );
		$before  = time();
		$token   = $this->token_in( $this->shortcode( 'access="logged_in"' ) );

		$this->assertTokenSigned( $token );
		$claims = $this->token_claims( $token );
		$this->assertSame( array( 'vid', 'sub', 'exp' ), array_keys( $claims ) );
		$this->assertSame( self::VIDEO_ID, $claims['vid'] );
		$this->assertSame( Viewer::id_for_user( $user_id ), $claims['sub'] );
		$this->assertMatchesRegularExpression( '/^wp_[0-9a-f]{32}$/', $claims['sub'] );
		$this->assertStringNotContainsString( 'example.com', $claims['sub'] );
		$this->assertGreaterThanOrEqual( $before + 14400, $claims['exp'] );
		$this->assertLessThanOrEqual( time() + 14400, $claims['exp'] );

		$header = json_decode( base64_decode( strtr( explode( '.', substr( $token, 4 ) )[0], '-_', '+/' ) ), true ); // phpcs:ignore
		$this->assertSame( self::KEY_ID, $header['kid'] );
	}

	public function test_token_lifetime_follows_setting() {
		$this->configure( array( Settings::OPT_TTL => 600 ) );
		$this->make_current_post();
		$this->login( 'subscriber' );
		$claims = $this->token_claims( $this->token_in( $this->shortcode() ) );
		$this->assertLessThanOrEqual( time() + 600, $claims['exp'] );
		$this->assertGreaterThan( time() + 590, $claims['exp'] );
	}

	public function test_overlay_on_uses_template() {
		$this->configure( array( Settings::OPT_OVERLAY => '1' ) );
		$this->make_current_post();
		$this->login( 'subscriber' );
		$claims = $this->token_claims( $this->token_in( $this->shortcode() ) );
		$this->assertSame( 'subscriber-viewer@example.com', $claims['ovl'] );

		$this->configure(
			array(
				Settings::OPT_OVERLAY     => '1',
				Settings::OPT_OVERLAY_TPL => '{user_login} · {site}',
			)
		);
		$claims = $this->token_claims( $this->token_in( $this->shortcode() ) );
		$this->assertSame( 'subscriber_viewer · ' . get_bloginfo( 'name' ), $claims['ovl'] );
	}

	public function test_overlay_off_has_no_ovl_claim() {
		$this->configure( array( Settings::OPT_OVERLAY => '0' ) );
		$this->make_current_post();
		$this->login( 'subscriber' );
		$claims = $this->token_claims( $this->token_in( $this->shortcode() ) );
		$this->assertArrayNotHasKey( 'ovl', $claims );
	}

	public function test_viewer_id_is_stable_across_renders() {
		$this->make_current_post();
		$this->login( 'subscriber' );
		$a = $this->token_claims( $this->token_in( $this->shortcode() ) );
		$b = $this->token_claims( $this->token_in( $this->shortcode() ) );
		$this->assertSame( $a['sub'], $b['sub'] );
	}

	// --- attributes and escaping -----------------------------------------

	public function test_complete_at_and_title() {
		$this->make_current_post();
		$html = $this->shortcode( 'access="everyone" complete_at="0.8" title="Lesson &quot;one&quot; <b>x</b>"' );
		$this->assertStringContainsString( 'complete_at=0.8', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertMatchesRegularExpression( '/title="[^"<>]*Lesson[^"<>]*"/', $html );
	}

	public function test_invalid_video_id() {
		$this->make_current_post();
		$this->assertSame( '', do_shortcode( '[transcodely id="vid_\"><script>alert(1)</script>"]' ) );
		$this->assertSame( '', do_shortcode( '[transcodely id="https://vimeo.com/1"]' ) );

		$this->login( 'editor' );
		$html = do_shortcode( '[transcodely id="nope"]' );
		$this->assertStringContainsString( 'no valid video id', $html );
		$this->assertStringNotContainsString( '<iframe', $html );
	}

	public function test_player_base_url_setting() {
		update_option( Settings::OPT_PLAYER_BASE, 'https://play.example.test' );
		$this->make_current_post();
		$this->assertStringContainsString( 'src="https://play.example.test/v/' . self::VIDEO_ID . '"', $this->shortcode( 'access="everyone"' ) );
	}

	// --- block ------------------------------------------------------------

	/**
	 * Block and shortcode must produce the same HTML for the same attributes.
	 *
	 * @dataProvider block_cases
	 *
	 * @param array  $block_attrs Block attributes.
	 * @param string $sc_attrs    Shortcode attributes.
	 * @param string $role        Viewer role, '' for anonymous.
	 */
	public function test_block_render_equals_shortcode_render( $block_attrs, $sc_attrs, $role ) {
		$this->make_current_post();
		if ( '' !== $role ) {
			$this->login( $role );
		}
		$this->put_in_current_post( '[transcodely ' . $sc_attrs . ']' );
		$block_html = do_blocks( serialize_block( array( 'blockName' => 'transcodely/video', 'attrs' => $block_attrs, 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$sc_html    = do_shortcode( '[transcodely ' . $sc_attrs . ']' );
		$this->assertNotSame( '', $block_html );
		$this->assertSame( $this->strip_exp( $sc_html ), $this->strip_exp( $block_html ) );
		$this->assertNoSecrets( $block_html );
	}

	/**
	 * Cases for the block/shortcode comparison.
	 *
	 * @return array
	 */
	public function block_cases() {
		return array(
			'public anonymous'  => array(
				array(
					'videoId' => self::VIDEO_ID,
					'access'  => 'everyone',
					'title'   => 'Intro',
				),
				'id="' . self::VIDEO_ID . '" access="everyone" title="Intro"',
				'',
			),
			'logged in, token'  => array(
				array(
					'videoId'    => self::VIDEO_ID,
					'access'     => 'logged_in',
					'completeAt' => 0.75,
				),
				'id="' . self::VIDEO_ID . '" access="logged_in" complete_at="0.75"',
				'subscriber',
			),
			'login required'    => array(
				array(
					'videoId' => self::VIDEO_ID,
					'access'  => 'logged_in',
				),
				'id="' . self::VIDEO_ID . '" access="logged_in"',
				'',
			),
			'capability denied' => array(
				array(
					'videoId'    => self::VIDEO_ID,
					'access'     => 'capability',
					'capability' => 'edit_posts',
				),
				'id="' . self::VIDEO_ID . '" access="capability" capability="edit_posts"',
				'subscriber',
			),
		);
	}

	/**
	 * Tokens minted a second apart differ only in `exp` (and the signature);
	 * compare the claims instead of the raw token.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function strip_exp( $html ) {
		$token = $this->token_in( $html );
		if ( null === $token ) {
			return $html;
		}
		$claims = $this->token_claims( $token );
		unset( $claims['exp'] );
		return str_replace( $token, '{token:' . wp_json_encode( $claims ) . '}', $html );
	}

	public function test_block_is_registered_dynamic() {
		$block = \WP_Block_Type_Registry::get_instance()->get_registered( 'transcodely/video' );
		$this->assertNotNull( $block );
		$this->assertTrue( $block->is_dynamic() );
		$this->assertSame( array( 'videoId', 'access', 'capability', 'completeAt', 'title', 'posterUrl' ), array_values( array_intersect( array( 'videoId', 'access', 'capability', 'completeAt', 'title', 'posterUrl' ), array_keys( $block->attributes ) ) ) );
	}

	public function test_bridge_scripts_only_on_lms_lessons_for_logged_in_users() {
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- fresh script registry for this test.
		$post_id               = $this->make_current_post();
		$this->shortcode( 'access="everyone"' );
		$this->assertFalse( wp_script_is( 'transcodely-player', 'enqueued' ), 'no player.js on a plain post' );

		$this->with_lms( $post_id, array() );
		$this->shortcode();
		$this->assertFalse( wp_script_is( 'transcodely-player', 'enqueued' ), 'no player.js for anonymous visitors' );

		$student = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->adapter->enrolled = array( $student );
		wp_set_current_user( $student );
		$this->shortcode();
		$this->assertTrue( wp_script_is( 'transcodely-player', 'enqueued' ) );
		$this->assertSame( self::PLAY_BASE . '/player.v1.js', wp_scripts()->registered['transcodely-player']->src );
	}
}
