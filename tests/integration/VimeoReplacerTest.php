<?php
/**
 * Replace Vimeo embeds: dry run, apply with revisions, undo, undo skipping edited posts,
 * and the Tools page's capability / nonce / confirmation gates.
 *
 * @package Transcodely
 */

// phpcs:disable WordPress.Files.FileName

namespace Transcodely\WP\Tests;

use Transcodely\WP\Vimeo\Mapping;
use Transcodely\WP\Vimeo\Replacer;
use Transcodely\WP\Vimeo\Tool_Page;

final class VimeoReplacerTest extends \WP_UnitTestCase {

	const CLASSIC = "<p>Lesson one</p>\n\nhttps://vimeo.com/111\n\n<p>Also [vimeo 999]</p>";
	const BLOCKS  = "<!-- wp:paragraph -->\n<p>Two</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:embed {\"url\":\"https://vimeo.com/222\",\"type\":\"video\",\"providerNameSlug\":\"vimeo\"} -->\n<figure class=\"wp-block-embed is-provider-vimeo\"><div class=\"wp-block-embed__wrapper\">\nhttps://vimeo.com/222\n</div></figure>\n<!-- /wp:embed -->";

	/** @var int */
	private $admin;
	/** @var int */
	private $classic;
	/** @var int */
	private $blocks;
	/** @var int */
	private $untouched;

	public function set_up() {
		parent::set_up();
		delete_option( Replacer::OPTION );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->classic   = self::factory()->post->create( array( 'post_content' => self::CLASSIC, 'post_status' => 'publish' ) );
		$this->blocks    = self::factory()->post->create( array( 'post_content' => self::BLOCKS, 'post_type' => 'page', 'post_status' => 'draft' ) );
		$this->untouched = self::factory()->post->create( array( 'post_content' => '<p>No video here, not even vimeo talk</p>', 'post_status' => 'publish' ) );
	}

	public function tear_down() {
		$_POST = array();
		$_FILES = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	private static function mapping(): Mapping {
		return Mapping::from_array(
			array(
				'111' => 'vid_one',
				'222' => 'vid_two',
			)
		);
	}

	private static function content( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post( $id )->post_content;
	}

	private function snapshot(): array {
		$out = array();
		foreach ( array( $this->classic, $this->blocks, $this->untouched ) as $id ) {
			$out[ $id ] = array( self::content( $id ), count( wp_get_post_revisions( $id ) ) );
		}
		return $out;
	}

	public function test_dry_run_reports_and_changes_nothing(): void {
		$before  = $this->snapshot();
		$preview = ( new Replacer() )->preview( self::mapping() );
		$this->assertSame( $before, $this->snapshot() );
		$this->assertFalse( get_option( Replacer::OPTION ) );

		$by_id = array_column( $preview['posts'], null, 'post_id' );
		$this->assertSame( array( $this->classic, $this->blocks ), array_keys( $by_id ) );
		$this->assertSame( 1, $by_id[ $this->classic ]['replaced'] );
		$this->assertSame( 1, $by_id[ $this->classic ]['unmapped'] );
		$this->assertSame( array( '999' ), $by_id[ $this->classic ]['unmapped_ids'] );
		$this->assertSame( 1, $by_id[ $this->blocks ]['replaced'] );
		$this->assertSame( 2, $preview['replaced'] );
		$this->assertSame( 1, $preview['unmapped'] );
	}

	public function test_apply_stores_originals_in_revisions_and_undo_restores(): void {
		$replacer = new Replacer();
		$result   = $replacer->apply( self::mapping(), array( $this->classic, $this->blocks, $this->untouched ), $this->admin );

		$this->assertMatchesRegularExpression( '/^run_[a-f0-9]{12}$/', $result['run_id'] );
		$this->assertCount( 2, $result['updated'] );
		$this->assertSame( array( array( 'post_id' => $this->untouched, 'reason' => 'nothing_to_replace' ) ), $result['skipped'] );

		$this->assertSame( "<p>Lesson one</p>\n\n[transcodely id=\"vid_one\"]\n\n<p>Also [vimeo 999]</p>", self::content( $this->classic ) );
		$this->assertSame( "<!-- wp:paragraph -->\n<p>Two</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:transcodely/video {\"videoId\":\"vid_two\"} /-->", self::content( $this->blocks ) );

		foreach ( $result['updated'] as $entry ) {
			$revision = get_post( $entry['revision_id'] );
			$this->assertSame( 'revision', $revision->post_type );
			$this->assertSame( $entry['post_id'], (int) $revision->post_parent );
			$this->assertSame( $entry['post_id'] === $this->classic ? self::CLASSIC : self::BLOCKS, $revision->post_content, 'original kept in revisions' );
			$this->assertSame( Replacer::hash( self::content( $entry['post_id'] ) ), $entry['hash'] );
		}
		$runs = get_option( Replacer::OPTION );
		$this->assertArrayHasKey( $result['run_id'], $runs );
		$this->assertSame( 'no', $this->autoload_of( Replacer::OPTION ), 'run log is not autoloaded' );

		// Second apply is a no-op.
		$again = $replacer->apply( self::mapping(), array( $this->classic, $this->blocks ), $this->admin );
		$this->assertSame( '', $again['run_id'] );
		$this->assertCount( 0, $again['updated'] );

		$undo = $replacer->undo( $result['run_id'] );
		$this->assertSame( array( $this->classic, $this->blocks ), $undo['restored'] );
		$this->assertSame( self::CLASSIC, self::content( $this->classic ) );
		$this->assertSame( self::BLOCKS, self::content( $this->blocks ) );
		$this->assertNotEmpty( get_option( Replacer::OPTION )[ $result['run_id'] ]['undone_at'] );

		$twice = $replacer->undo( $result['run_id'] );
		$this->assertSame( array(), $twice['restored'] );
	}

	public function test_undo_skips_a_post_edited_after_the_run(): void {
		$replacer = new Replacer();
		$result   = $replacer->apply( self::mapping(), array( $this->classic, $this->blocks ), $this->admin );
		$edited   = self::content( $this->blocks ) . "\n<!-- wp:paragraph --><p>New note</p><!-- /wp:paragraph -->";
		wp_update_post( array( 'ID' => $this->blocks, 'post_content' => wp_slash( $edited ) ) );

		$undo = $replacer->undo( $result['run_id'] );
		$this->assertSame( array( $this->classic ), $undo['restored'] );
		$this->assertSame( array( array( 'post_id' => $this->blocks, 'reason' => 'edited_since' ) ), $undo['skipped'] );
		$this->assertSame( $edited, self::content( $this->blocks ), 'edited post left alone' );
		$this->assertSame( self::CLASSIC, self::content( $this->classic ) );
	}

	public function test_post_type_without_revisions_is_never_changed(): void {
		register_post_type( 'tc_norev', array( 'public' => true, 'supports' => array( 'title', 'editor' ) ) );
		$id     = self::factory()->post->create( array( 'post_type' => 'tc_norev', 'post_content' => 'https://vimeo.com/111', 'post_status' => 'publish' ) );
		$result = ( new Replacer() )->apply( self::mapping(), array( $id ), $this->admin );
		$this->assertSame( array( array( 'post_id' => $id, 'reason' => 'revisions_disabled' ) ), $result['skipped'] );
		$this->assertSame( 'https://vimeo.com/111', self::content( $id ) );
		_unregister_post_type( 'tc_norev' );
	}

	public function test_content_the_scanner_cannot_handle_is_reported_and_never_written(): void {
		$huge = "https://vimeo.com/111\n\n" . '<!-- wp:embed {"url":"https://vimeo.com/222","providerNameSlug":"vimeo"} -->' . "\n"
			. str_repeat( 'Some text } with braces } and more words. ', 15000 );
		$id   = self::factory()->post->create( array( 'post_content' => $huge, 'post_status' => 'publish' ) );

		$preview = ( new Replacer() )->preview( self::mapping() );
		$this->assertSame( array( $id ), array_column( $preview['failed'], 'post_id' ) );
		$this->assertNotContains( $id, array_column( $preview['posts'], 'post_id' ) );

		$result = ( new Replacer() )->apply( self::mapping(), array( $id ), $this->admin );
		$this->assertSame( array( array( 'post_id' => $id, 'reason' => 'scan_failed' ) ), $result['skipped'] );
		$this->assertSame( $huge, self::content( $id ), 'post untouched, never emptied' );

		$this->store_mapping();
		$html = $this->render_page(
			array(
				'transcodely_vimeo_action' => 'preview',
				'_wpnonce'                 => wp_create_nonce( 'transcodely_vimeo_preview' ),
			)
		);
		$this->assertStringContainsString( 'could not be scanned safely', $html );
	}

	public function test_apply_and_undo_without_unfiltered_html_keep_unrelated_html(): void {
		$deny = static function ( $caps, $cap ) {
			return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		kses_init(); // What WordPress does on init for such a user (multisite admin, DISALLOW_UNFILTERED_HTML).
		try {
			$original = "<p>Intro</p>\n\nhttps://vimeo.com/111\n\n" . '<iframe src="https://example.com/widget" data-x="1"></iframe>' . "\n<script>window.tc = 1;</script>";
			$id       = self::factory()->post->create( array( 'post_content' => $original, 'post_status' => 'publish' ) );
			kses_remove_filters();
			wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( $original ) ) ); // Store it raw, as an earlier unfiltered author did.
			kses_init();
			$this->assertSame( $original, self::content( $id ) );

			$replacer = new Replacer();
			$result   = $replacer->apply( self::mapping(), array( $id ), $this->admin );
			$this->assertCount( 1, $result['updated'] );
			$after = self::content( $id );
			$this->assertStringContainsString( '[transcodely id="vid_one"]', $after );
			$this->assertStringContainsString( '<iframe src="https://example.com/widget" data-x="1"></iframe>', $after );
			$this->assertStringContainsString( '<script>window.tc = 1;</script>', $after );
			$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'kses filters are back after apply' );

			$undo = $replacer->undo( $result['run_id'] );
			$this->assertSame( array( $id ), $undo['restored'] );
			$this->assertSame( $original, self::content( $id ), 'byte-for-byte' );
			$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'kses filters are back after undo' );
		} finally {
			remove_filter( 'map_meta_cap', $deny, 10 );
			kses_init();
		}
	}

	public function test_upload_summary_reports_not_imported_videos(): void {
		set_transient(
			Tool_Page::TRANSIENT . get_current_user_id(),
			array( 'map' => self::mapping()->to_array(), 'errors' => array(), 'rows' => 4, 'not_imported' => 2, 'name' => 'export.csv' ),
			HOUR_IN_SECONDS
		);
		unset( $_SERVER['REQUEST_METHOD'] );
		ob_start();
		Tool_Page::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( '2 Vimeo videos in the file were not imported into Transcodely', $html );
		$this->assertStringContainsString( '0 rows with problems', $html );
	}

	// ---------- Tools page gates ----------

	private function render_page( array $post ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = $post;
		$_REQUEST                  = $post;
		ob_start();
		try {
			Tool_Page::render();
		} finally {
			$html = ob_get_clean();
		}
		return $html;
	}

	private function store_mapping(): void {
		set_transient(
			Tool_Page::TRANSIENT . get_current_user_id(),
			array( 'map' => self::mapping()->to_array(), 'errors' => array(), 'rows' => 2, 'name' => 'map.csv' ),
			HOUR_IN_SECONDS
		);
	}

	public function test_apply_without_confirmation_changes_nothing(): void {
		$this->store_mapping();
		$before = $this->snapshot();
		$html   = $this->render_page(
			array(
				'transcodely_vimeo_action' => 'apply',
				'_wpnonce'                 => wp_create_nonce( 'transcodely_vimeo_apply' ),
				'transcodely_posts'        => array( (string) $this->classic ),
			)
		);
		$this->assertStringContainsString( 'tick the confirmation box', $html );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_apply_with_confirmation_through_the_page(): void {
		$this->store_mapping();
		$html = $this->render_page(
			array(
				'transcodely_vimeo_action' => 'apply',
				'_wpnonce'                 => wp_create_nonce( 'transcodely_vimeo_apply' ),
				'transcodely_posts'        => array( (string) $this->classic ),
				'transcodely_confirm'      => '1',
			)
		);
		$this->assertStringContainsString( 'Updated 1 posts', $html );
		$this->assertStringContainsString( '[transcodely id="vid_one"]', self::content( $this->classic ) );
		$this->assertSame( self::BLOCKS, self::content( $this->blocks ), 'unselected post untouched' );
	}

	public function test_bad_nonce_is_refused(): void {
		$this->store_mapping();
		$this->expectException( \WPDieException::class );
		$this->render_page(
			array(
				'transcodely_vimeo_action' => 'apply',
				'_wpnonce'                 => 'nope',
				'transcodely_posts'        => array( (string) $this->classic ),
				'transcodely_confirm'      => '1',
			)
		);
	}

	public function test_non_admin_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		$this->render_page( array() );
	}

	private function autoload_of( string $option ): string {
		global $wpdb;
		$value = (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		// WordPress 6.6+ stores 'off' / 'auto-off' for non-autoloaded options.
		return in_array( $value, array( 'no', 'off', 'auto-off' ), true ) ? 'no' : $value;
	}
}
