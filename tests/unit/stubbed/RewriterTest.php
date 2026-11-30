<?php
/**
 * Vimeo embed rewriter: every embed form, unmapped embeds, idempotency.
 *
 * @package Transcodely
 */

// phpcs:disable

namespace Transcodely\WP\Tests\Stubbed;

require_once __DIR__ . '/stubs.php';

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Vimeo\Mapping;
use Transcodely\WP\Vimeo\Rewriter;

final class RewriterTest extends TestCase {

	const BLOCK = '<!-- wp:transcodely/video {"videoId":"vid_mapped1"} /-->';
	const SC    = '[transcodely id="vid_mapped1"]';

	private static function map(): Mapping {
		return Mapping::from_array(
			array(
				'111' => 'vid_mapped1',
				'222' => 'vid_mapped2',
			)
		);
	}

	private static function rw( string $content ): array {
		return Rewriter::rewrite( $content, self::map() );
	}

	/**
	 * Run twice: the second run must change nothing more.
	 */
	private function assertRewrite( string $in, string $expected, int $replaced, int $unmapped ): void {
		$r = self::rw( $in );
		$this->assertSame( $expected, $r['content'] );
		$this->assertSame( $replaced, $r['replaced'], 'replaced' );
		$this->assertSame( $unmapped, $r['unmapped'], 'unmapped' );
		$again = self::rw( $r['content'] );
		$this->assertSame( $r['content'], $again['content'], 'idempotent' );
		$this->assertSame( 0, $again['replaced'] );
		$this->assertSame( $unmapped, $again['unmapped'] );
	}

	public function test_core_embed_block(): void {
		$in = "<!-- wp:paragraph -->\n<p>Lesson 1</p>\n<!-- /wp:paragraph -->\n\n"
			. '<!-- wp:embed {"url":"https://vimeo.com/111","type":"video","providerNameSlug":"vimeo","responsive":true,"className":"wp-embed-aspect-16-9 wp-has-aspect-ratio"} -->' . "\n"
			. '<figure class="wp-block-embed is-type-video is-provider-vimeo wp-block-embed-vimeo wp-embed-aspect-16-9 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper">' . "\n"
			. "https://vimeo.com/111\n"
			. "</div></figure>\n"
			. '<!-- /wp:embed -->';
		$out = "<!-- wp:paragraph -->\n<p>Lesson 1</p>\n<!-- /wp:paragraph -->\n\n" . self::BLOCK;
		$this->assertRewrite( $in, $out, 1, 0 );
	}

	public function test_legacy_core_embed_vimeo_block(): void {
		$in = '<!-- wp:core-embed/vimeo {"url":"https://vimeo.com/222/abcdef","type":"video","providerNameSlug":"vimeo"} -->' . "\n"
			. '<figure class="wp-block-embed-vimeo"><div class="wp-block-embed__wrapper">' . "\nhttps://vimeo.com/222/abcdef\n</div></figure>\n"
			. '<!-- /wp:core-embed/vimeo -->';
		$this->assertRewrite( $in, '<!-- wp:transcodely/video {"videoId":"vid_mapped2"} /-->', 1, 0 );
	}

	public function test_unmapped_embed_block_is_untouched_including_its_inner_url_line(): void {
		$in = '<!-- wp:embed {"url":"https://vimeo.com/999","providerNameSlug":"vimeo"} -->' . "\n"
			. '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">' . "\nhttps://vimeo.com/999\n</div></figure>\n"
			. '<!-- /wp:embed -->';
		$r = self::rw( $in );
		$this->assertSame( $in, $r['content'] );
		$this->assertSame( 1, $r['unmapped'], 'The block counts once; its inner URL line is not a second embed.' );
		$this->assertSame( array( '999' ), $r['unmapped_ids'] );
	}

	public function test_youtube_embed_block_is_not_counted(): void {
		$in = '<!-- wp:embed {"url":"https://www.youtube.com/watch?v=x","providerNameSlug":"youtube"} -->' . "\n<figure>\nhttps://www.youtube.com/watch?v=x\n</figure>\n<!-- /wp:embed -->\n<p>see vimeo</p>";
		$this->assertRewrite( $in, $in, 0, 0 );
	}

	public function test_iframe_in_classic_content_becomes_shortcode(): void {
		$in = "<p>Watch:</p>\n" . '<iframe src="https://player.vimeo.com/video/111?h=abc&amp;badge=0" width="640" height="360" frameborder="0" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen></iframe>' . "\n<p>Done</p>";
		$this->assertRewrite( $in, "<p>Watch:</p>\n" . self::SC . "\n<p>Done</p>", 1, 0 );
	}

	public function test_vimeo_responsive_embed_code_is_removed_whole(): void {
		$in = '<div style="padding:56.25% 0 0 0;position:relative;"><iframe src="https://player.vimeo.com/video/111?badge=0&amp;autopause=0" frameborder="0" allow="autoplay; fullscreen; picture-in-picture" style="position:absolute;top:0;left:0;width:100%;height:100%;" title="Lesson"></iframe></div><script src="https://player.vimeo.com/api/player.js"></script>';
		$this->assertRewrite( "Intro\n\n" . $in . "\n\nOutro", "Intro\n\n" . self::SC . "\n\nOutro", 1, 0 );
	}

	public function test_iframe_alone_at_top_level_of_block_content_becomes_block(): void {
		$in = "<!-- wp:paragraph -->\n<p>a</p>\n<!-- /wp:paragraph -->\n" . '<iframe src="https://player.vimeo.com/video/111"></iframe>';
		$this->assertRewrite( $in, "<!-- wp:paragraph -->\n<p>a</p>\n<!-- /wp:paragraph -->\n" . self::BLOCK, 1, 0 );
	}

	public function test_iframe_inside_custom_html_block_becomes_shortcode(): void {
		$in = "<!-- wp:html -->\n" . '<iframe src="https://player.vimeo.com/video/111"></iframe>' . "\n<!-- /wp:html -->";
		$this->assertRewrite( $in, "<!-- wp:html -->\n" . self::SC . "\n<!-- /wp:html -->", 1, 0 );
	}

	public function test_embed_shortcode(): void {
		$this->assertRewrite( '<p>[embed width="640"]https://vimeo.com/111[/embed]</p>', '<p>' . self::SC . '</p>', 1, 0 );
		$this->assertRewrite( '[embed]https://www.youtube.com/watch?v=1[/embed] vimeo', '[embed]https://www.youtube.com/watch?v=1[/embed] vimeo', 0, 0 );
	}

	public function test_jetpack_vimeo_shortcodes(): void {
		$this->assertRewrite( '[vimeo 111]', self::SC, 1, 0 );
		$this->assertRewrite( '[vimeo https://vimeo.com/111 w=500 h=280]', self::SC, 1, 0 );
		$this->assertRewrite( '[vimeo id=111 width="400"]', self::SC, 1, 0 );
		$this->assertRewrite( '[vimeo]https://vimeo.com/111[/vimeo]', self::SC, 1, 0 );
		$this->assertRewrite( 'x [[vimeo 111]] y', 'x [[vimeo 111]] y', 0, 0 );
		$this->assertRewrite( '[vimeo 555]', '[vimeo 555]', 0, 1 );
	}

	public function test_bare_url_on_its_own_line(): void {
		$in = "Intro\n\nhttps://vimeo.com/111\n\n  https://player.vimeo.com/video/222  \n\nText with https://vimeo.com/111 inline stays.\n<a href=\"https://vimeo.com/111\">link</a>";
		$out = "Intro\n\n" . self::SC . "\n\n" . '[transcodely id="vid_mapped2"]' . "\n\nText with https://vimeo.com/111 inline stays.\n<a href=\"https://vimeo.com/111\">link</a>";
		$this->assertRewrite( $in, $out, 2, 0 );
	}

	public function test_bare_url_between_blocks_becomes_block(): void {
		$in = "<!-- wp:paragraph -->\n<p>a</p>\n<!-- /wp:paragraph -->\n\nhttps://vimeo.com/111\n";
		$this->assertRewrite( $in, "<!-- wp:paragraph -->\n<p>a</p>\n<!-- /wp:paragraph -->\n\n" . self::BLOCK . "\n", 1, 0 );
	}

	public function test_mixed_post_counts_mapped_and_unmapped(): void {
		$in = implode(
			"\n\n",
			array(
				'[vimeo 111]',
				'[vimeo 333]',
				'<iframe src="https://player.vimeo.com/video/444"></iframe>',
				'https://vimeo.com/222',
				'https://vimeo.com/channels/staffpicks',
			)
		);
		$r = self::rw( $in );
		$this->assertSame( 2, $r['replaced'] );
		$this->assertSame( 2, $r['unmapped'], 'unmapped ids 333 and 444; a non-video Vimeo URL is not an embed' );
		$ids = $r['unmapped_ids'];
		sort( $ids );
		$this->assertSame( array( '333', '444' ), $ids, 'ids are listed in pass order, not document order' );
		$this->assertStringContainsString( '[vimeo 333]', $r['content'] );
		$this->assertStringContainsString( '<iframe src="https://player.vimeo.com/video/444"></iframe>', $r['content'] );
		$this->assertSame( $r['content'], self::rw( $r['content'] )['content'] );
	}

	public function test_no_vimeo_content_is_returned_as_is(): void {
		$this->assertRewrite( '<p>Nothing here</p>', '<p>Nothing here</p>', 0, 0 );
	}

	public function test_existing_transcodely_embeds_are_left_alone(): void {
		$in = self::BLOCK . "\n" . self::SC . "\n[vimeo 111]";
		$this->assertRewrite( $in, self::BLOCK . "\n" . self::SC . "\n" . self::BLOCK, 1, 0 );
	}
	public function test_regex_failure_returns_the_original_content_with_an_error(): void {
		// A mapped embed, an unclosed embed block, then ~600 KB of text with many "}" : the
		// embed-block pattern backtracks past PCRE's limits. Must never come back as ''.
		$in = "https://vimeo.com/111\n\n" . '<!-- wp:embed {"url":"https://vimeo.com/222","providerNameSlug":"vimeo"} -->' . "\n"
			. str_repeat( 'Some text } with braces } and more words. ', 15000 );
		$r  = self::rw( $in );
		$this->assertSame( 'scan_failed', $r['error'] );
		$this->assertSame( $in, $r['content'] );
		$this->assertSame( 0, $r['replaced'] );
	}

	public function test_successful_scan_has_no_error(): void {
		$this->assertNull( self::rw( '[vimeo 111]' )['error'] );
		$this->assertNull( self::rw( 'no video' )['error'] );
	}
}
