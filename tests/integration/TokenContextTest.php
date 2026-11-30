<?php
/**
 * Where a token may be minted: published posts that embed the video, or editors.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Embed_Renderer;

/**
 * Review finding 5 (contributor previews / block-renderer must not mint tokens)
 * and finding 7 (no-cache headers on pages that carry a token).
 */
class TokenContextTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		$this->configure();
	}

	public function tear_down() {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function shortcode_for( $video_id = self::VIDEO_ID ) {
		return '[transcodely id="' . $video_id . '" access="everyone"]';
	}

	private function user( $role ) {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	public function test_contributor_previewing_own_draft_gets_no_token() {
		$contributor = $this->user( 'contributor' );
		$post_id     = self::factory()->post->create(
			array(
				'post_author'  => $contributor,
				'post_status'  => 'draft',
				'post_content' => $this->shortcode_for(),
			)
		);
		wp_set_current_user( $contributor );
		$this->go_to( add_query_arg( 'preview', 'true', get_permalink( $post_id ) ) );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$html = do_shortcode( $this->shortcode_for() );
		$this->assertStringContainsString( '<iframe', $html, 'public/unlisted videos still play without a token' );
		$this->assertNull( $this->token_in( $html ) );
	}

	public function test_editor_previewing_a_draft_gets_a_token() {
		$editor  = $this->user( 'editor' );
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $this->user( 'contributor' ),
				'post_status'  => 'draft',
				'post_content' => $this->shortcode_for(),
			)
		);
		wp_set_current_user( $editor );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$this->assertNotNull( $this->token_in( do_shortcode( $this->shortcode_for() ) ) );
	}

	public function test_published_post_viewer_gets_a_token() {
		$post_id = self::factory()->post->create( array( 'post_content' => $this->shortcode_for() ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$token = $this->token_in( do_shortcode( $this->shortcode_for() ) );
		$this->assertNotNull( $token );
		$this->assertTokenSigned( $token );
	}

	public function test_published_post_with_a_different_access_rule_gets_no_token() {
		// The post shows the video to administrators only; a looser rule rendered elsewhere must not borrow it.
		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:group --><div><!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '","access":"capability","capability":"manage_options"} /--></div><!-- /wp:group -->' ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$this->assertNull( $this->token_in( do_shortcode( $this->shortcode_for() ) ) );
	}

	public function test_published_post_block_embed_matches() {
		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:group --><div><!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '","access":"everyone"} /--></div><!-- /wp:group -->' ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$this->assertNotNull( $this->token_in( do_shortcode( $this->shortcode_for() ) ) );
	}

	public function test_published_post_that_does_not_embed_the_video_gets_no_token() {
		$post_id = self::factory()->post->create( array( 'post_content' => $this->shortcode_for( 'vid_someotherone1' ) ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$this->assertNull( $this->token_in( do_shortcode( $this->shortcode_for() ) ) );
	}

	public function test_no_post_context_requires_edit_others_posts() {
		unset( $GLOBALS['post'] );
		wp_set_current_user( $this->user( 'contributor' ) );
		$this->assertNull( $this->token_in( Embed_Renderer::render( array( 'id' => self::VIDEO_ID, 'access' => 'everyone' ), 0 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertNotNull( $this->token_in( Embed_Renderer::render( array( 'id' => self::VIDEO_ID, 'access' => 'everyone' ), 0 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Block renderer through REST.
	 *
	 * @param int $post_id Post id passed as context (0 = none).
	 * @return string
	 */
	private function block_renderer( $post_id ) {
		do_action( 'rest_api_init' );
		$request = new \WP_REST_Request( 'GET', '/wp/v2/block-renderer/transcodely/video' );
		$params  = array(
			'context'    => 'edit',
			'attributes' => array(
				'videoId' => self::VIDEO_ID,
				'access'  => 'everyone',
			),
		);
		if ( $post_id ) {
			$params['post_id'] = $post_id;
		}
		$request->set_query_params( $params );
		$response = rest_get_server()->dispatch( $request );
		if ( 200 !== $response->get_status() ) {
			return 'HTTP ' . $response->get_status();
		}
		$data = $response->get_data();
		return (string) $data['rendered'];
	}

	public function test_block_renderer_rest_as_contributor_gets_no_token() {
		// A published post embeds the video for administrators only; the request asks for access=everyone.
		$published = self::factory()->post->create( array( 'post_content' => '[transcodely id="' . self::VIDEO_ID . '" access="capability" capability="manage_options"]' ) );
		wp_set_current_user( $this->user( 'contributor' ) );

		$html = $this->block_renderer( 0 );
		$this->assertStringContainsString( '<iframe', $html, $html );
		$this->assertNull( $this->token_in( $html ) );

		// With a post context core refuses contributors (they cannot edit that post); either way, no token.
		$with_post = $this->block_renderer( $published );
		$this->assertNull( $this->token_in( $with_post ), $with_post );
	}

	public function test_block_renderer_rest_as_editor_gets_a_token() {
		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertNotNull( $this->token_in( $this->block_renderer( 0 ) ) );
	}

	// --- synced patterns ---------------------------------------------------

	private function pattern( $status, $access = 'everyone' ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => $status,
				'post_content' => '<!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '","access":"' . $access . '"} /-->',
			)
		);
	}

	private function render_in_post_with_pattern( $ref ) {
		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":' . (int) $ref . '} /-->' ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		// Rendering the post renders the pattern, which renders the embed.
		return do_blocks( get_post( $post_id )->post_content );
	}

	public function test_embed_in_published_synced_pattern_gets_a_token() {
		$html = $this->render_in_post_with_pattern( $this->pattern( 'publish' ) );
		$this->assertStringContainsString( '<iframe', $html );
		$this->assertNotNull( $this->token_in( $html ) );
	}

	public function test_embed_in_draft_synced_pattern_does_not_count() {
		$ref     = $this->pattern( 'draft' );
		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":' . $ref . '} /-->' ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		// Rendered directly with the pattern's attributes: the draft pattern must not vouch for them.
		$this->assertNull( $this->token_in( do_shortcode( $this->shortcode_for() ) ) );
		$this->assertSame( array(), \Transcodely\WP\Embed_Renderer::embeds_in_content( get_post( $post_id )->post_content ) );
	}

	public function test_nocache_on_post_whose_embed_is_in_a_synced_pattern() {
		$post_id = self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":' . $this->pattern( 'publish' ) . '} /-->' ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( Embed_Renderer::needs_nocache() );
	}

	// --- finding 7: no-cache headers -------------------------------------

	public function test_template_redirect_hook_is_registered() {
		$this->assertNotFalse( has_action( 'template_redirect', array( Embed_Renderer::class, 'send_nocache_headers' ) ) );
	}

	public function test_nocache_needed_only_for_logged_in_users_on_posts_with_embeds() {
		$with_shortcode = self::factory()->post->create( array( 'post_content' => $this->shortcode_for() ) );
		$with_block     = self::factory()->post->create( array( 'post_content' => '<!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '"} /-->' ) );
		$plain          = self::factory()->post->create( array( 'post_content' => 'Hello' ) );

		$this->go_to( get_permalink( $with_shortcode ) );
		$this->assertFalse( Embed_Renderer::needs_nocache(), 'anonymous visitors never get a token' );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->go_to( get_permalink( $with_shortcode ) );
		$this->assertTrue( Embed_Renderer::needs_nocache() );
		$this->go_to( get_permalink( $with_block ) );
		$this->assertTrue( Embed_Renderer::needs_nocache() );
		$this->go_to( get_permalink( $plain ) );
		$this->assertFalse( Embed_Renderer::needs_nocache() );
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( Embed_Renderer::needs_nocache() );
	}

	public function test_wp_headers_get_nocache_on_pages_with_embeds() {
		$this->assertNotFalse( has_filter( 'wp_headers', array( Embed_Renderer::class, 'filter_headers' ) ) );
		$post_id = self::factory()->post->create( array( 'post_content' => $this->shortcode_for() ) );
		$plain   = self::factory()->post->create( array( 'post_content' => 'Hello' ) );
		wp_set_current_user( $this->user( 'subscriber' ) );

		$this->go_to( get_permalink( $post_id ) );
		$headers = Embed_Renderer::filter_headers( array( 'X-Other' => '1' ) );
		$this->assertSame( '1', $headers['X-Other'] );
		$this->assertArrayHasKey( 'Cache-Control', $headers );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertTrue( Embed_Renderer::send_nocache_headers(), 'template_redirect path calls nocache_headers()' );

		$this->go_to( get_permalink( $plain ) );
		$this->assertSame( array( 'X-Other' => '1' ), Embed_Renderer::filter_headers( array( 'X-Other' => '1' ) ) );
		$this->assertFalse( Embed_Renderer::send_nocache_headers() );
	}
}
