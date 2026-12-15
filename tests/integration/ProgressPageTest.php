<?php
/**
 * Users > Video progress: capability, nonces, local name mapping, plain errors, and the
 * export download link never persisted. The Transcodely API is the fake on pre_http_request.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Progress_Page;
use Transcodely\WP\Viewer;
use Transcodely\WP\Viewer_Index;

/**
 * Progress page.
 */
class ProgressPageTest extends Test_Case {

	const PEX = 'pex_a1b2c3d4e5f6g7';
	const URL = 'https://storage.example.test/pex.csv?X-Amz-Signature=SECRETSIGNATURE0123456789';

	/** @var int */
	private $admin;

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$this->configure();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$_GET        = array();
		$_POST       = array();
		$_REQUEST    = array();
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		try {
			Progress_Page::render();
		} finally {
			$html = ob_get_clean();
		}
		return $html;
	}

	private function view( array $args ): void {
		$_GET = array_merge(
			array(
				'page'     => Progress_Page::SLUG,
				'_tpnonce' => wp_create_nonce( Progress_Page::NONCE_VIEW ),
			),
			$args
		);
	}

	private function post( array $args, string $nonce_action ): void {
		$_POST    = array_merge( $args, array( '_wpnonce' => wp_create_nonce( $nonce_action ) ) );
		$_REQUEST = $_POST;
	}

	private function records( array $viewer_ids ): array {
		$progress = array();
		foreach ( $viewer_ids as $id ) {
			$progress[] = array(
				'video_id'         => self::VIDEO_ID,
				'viewer_id'        => $id,
				'percent_played'  => 0.42,
				'played_seconds'  => 125,
				'duration_seconds' => 300,
				'completed'        => false,
				'updated_at'       => '2026-12-01T10:00:00Z',
			);
		}
		return array( 'progress' => $progress );
	}

	private function export( string $status, array $extra = array() ): array {
		return array(
			'export' => array_merge(
				array(
					'id'         => self::PEX,
					'object'     => 'progress_export',
					'status'     => $status,
					'created_at' => '2026-12-01T10:00:00Z',
				),
				$extra
			),
		);
	}

	private function assertNoForbiddenWords( string $html ): void {
		foreach ( array( 'watched', 'verified', 'engaged', 'engagement', 'attention' ) as $word ) {
			$this->assertStringNotContainsStringIgnoringCase( $word, wp_strip_all_tags( $html ), 'page says ' . $word );
		}
	}

	// ---------- capability ----------

	public function test_editors_cannot_open_the_page_or_act(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->view( array( 'tp_video' => self::VIDEO_ID ) );
		$cases = array(
			'render'          => null,
			'handle_export'   => Progress_Page::NONCE_EXPORT,
			'handle_download' => Progress_Page::NONCE_DOWNLOAD,
		);
		foreach ( $cases as $method => $nonce ) {
			if ( null !== $nonce ) {
				$this->post(
					array(
						'tp_video'  => self::VIDEO_ID,
						'tp_export' => self::PEX,
					),
					$nonce
				);
			}
			try {
				'render' === $method ? $this->render() : Progress_Page::$method();
				$this->fail( $method . ' must refuse an editor, even with a valid nonce' );
			} catch ( \WPDieException $e ) {
				$this->assertStringContainsString( 'permission', $e->getMessage() );
			}
		}
		$this->assertCount( 0, $this->http_requests, 'nothing reached Transcodely' );
	}

	public function test_the_capability_is_filterable(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$filter = static function () {
			return 'edit_others_posts';
		};
		add_filter( 'transcodely_progress_capability', $filter );
		$html = $this->render();
		remove_filter( 'transcodely_progress_capability', $filter );
		$this->assertStringContainsString( 'Video progress', $html );
		$this->assertSame( 'manage_options', Progress_Page::capability() );
	}

	// ---------- nonces ----------

	public function test_a_query_without_a_valid_nonce_calls_nothing(): void {
		wp_set_current_user( $this->admin );
		$_GET = array(
			'page'     => Progress_Page::SLUG,
			'tp_video' => self::VIDEO_ID,
			'_tpnonce' => 'forged',
		);
		$html = $this->render();
		$this->assertStringContainsString( 'This link has expired', $html );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_export_and_download_need_their_nonces(): void {
		wp_set_current_user( $this->admin );
		foreach ( array( 'handle_export', 'handle_download' ) as $method ) {
			$_POST    = array(
				'tp_video'  => self::VIDEO_ID,
				'tp_export' => self::PEX,
				'_wpnonce'  => wp_create_nonce( 'some_other_action' ),
			);
			$_REQUEST = $_POST;
			try {
				Progress_Page::$method();
				$this->fail( $method . ' must check its nonce' );
			} catch ( \WPDieException $e ) {
				$this->assertNotEmpty( $e->getMessage() );
			}
		}
		$this->assertCount( 0, $this->http_requests );
	}

	// ---------- list and names ----------

	public function test_viewers_are_named_locally_and_unknown_ids_stay_raw(): void {
		$student = self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Ana Student',
				'user_login'   => 'ana',
				'user_email'   => 'ana@example.com',
			)
		);
		// The student opens a post with the embed: the token is minted and the index written.
		$this->make_current_post( '[transcodely id="' . self::VIDEO_ID . '" access="logged_in"]' );
		wp_set_current_user( $student );
		$this->assertNotNull( $this->token_in( do_shortcode( '[transcodely id="' . self::VIDEO_ID . '" access="logged_in"]' ) ) );
		$this->assertSame( Viewer::id_for_user( $student ), get_user_option( Viewer_Index::OPTION, $student ) );

		$stranger = 'wp_ffffffffffffffffffffffffffffffff';
		$this->queue_response( 200, $this->records( array( Viewer::id_for_user( $student ), $stranger, 'customer-own-id-7' ) ) );
		wp_set_current_user( $this->admin );
		$this->view(
			array(
				'tp_video'     => self::VIDEO_ID,
				'tp_completed' => 'no',
				'tp_after'     => '2026-11-01',
			)
		);
		$html = $this->render();

		$this->assertCount( 1, $this->http_requests );
		$body = json_decode( $this->http_requests[0]['args']['body'], true );
		$this->assertSame(
			array(
				'video_id'      => self::VIDEO_ID,
				'page_size'     => 100,
				'completed'     => false,
				'updated_after' => '2026-11-01T00:00:00Z',
			),
			$body
		);
		$this->assertStringNotContainsString( 'ana@example.com', $this->http_requests[0]['args']['body'], 'no email leaves the site' );
		$this->assertStringNotContainsString( 'Ana Student', $this->http_requests[0]['args']['body'] );

		$this->assertStringContainsString( 'Ana Student</a>', $html );
		$this->assertStringNotContainsString( '(ana)', $html, 'the login name is never shown' );
		$this->assertStringNotContainsString( Viewer::id_for_user( $student ), $html, 'a known viewer is shown by name' );
		$this->assertStringContainsString( '<code>' . $stranger . '</code>', $html );
		$this->assertStringContainsString( '<code>customer-own-id-7</code>', $html );
		$this->assertStringContainsString( '42%', $html );
		$this->assertStringContainsString( '2:05 / 5:00', $html );
		$this->assertStringContainsString( 'not whether anyone was looking', $html );
		$this->assertNoSecrets( $html );
		$this->assertNoForbiddenWords( $html );
	}

	public function test_a_stale_index_entry_is_not_shown_as_a_match(): void {
		$user = self::factory()->user->create( array( 'display_name' => 'Old Salt' ) );
		update_user_option( $user, Viewer_Index::OPTION, 'wp_0000000000000000000000000000beef' );
		$this->assertSame( array(), Viewer_Index::users_for( array( 'wp_0000000000000000000000000000beef' ) ) );
	}

	public function test_the_html_view_reads_three_pages_and_points_at_the_export(): void {
		for ( $i = 1; $i <= 10; $i++ ) {
			$page                    = $this->records( array( 'viewer-' . $i ) );
			$page['next_page_token'] = 'tok' . $i;
			$this->queue_response( 200, $page );
		}
		wp_set_current_user( $this->admin );
		$this->view( array( 'tp_video' => self::VIDEO_ID ) );
		$html = $this->render();
		$this->assertCount( Progress_Page::VIEW_PAGES, $this->http_requests );
		$this->assertSame( 3, Progress_Page::VIEW_PAGES );
		$this->assertStringContainsString( 'Showing the newest 3 viewers. Use Export CSV for all of them.', $html );
		$this->assertStringNotContainsString( 'tp_token', $html );
	}

	public function test_no_cap_line_when_everything_fits(): void {
		$this->queue_response( 200, $this->records( array( 'only-one' ) ) );
		wp_set_current_user( $this->admin );
		$this->view( array( 'tp_video' => self::VIDEO_ID ) );
		$this->assertStringNotContainsString( 'Showing the newest', $this->render() );
	}

	public function test_hostile_customer_text_is_escaped(): void {
		$viewer = '<img src=x onerror=1>';
		$this->queue_response( 200, $this->records( array( $viewer ) ) );
		$this->queue_response(
			200,
			array(
				'summary' => array(
					'video_count' => 1,
					'videos'      => array(
						array(
							'video_id'  => self::VIDEO_ID,
							'title'     => '<script>alert(1)</script>',
							'viewers'   => 1,
							'completed' => 0,
						),
					),
				),
			)
		);
		$this->queue_response( 200, $this->export( 'failed', array( 'failure_code' => 'internal_error', 'failure_message' => '<b onmouseover=1>boom</b>' ) ) );
		wp_set_current_user( $this->admin );
		$this->view(
			array(
				'tp_video'  => self::VIDEO_ID,
				'tp_tag'    => 'course-a',
				'tp_export' => self::PEX,
			)
		);
		$html = $this->render();
		$this->assertCount( 3, $this->http_requests );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( '&lt;img src=x onerror=1&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( 'onmouseover', $html, 'the API failure message is never shown at all' );
		$this->assertStringNotContainsString( 'boom', $html );
	}

	public function test_unknown_error_codes_in_the_url_show_nothing(): void {
		wp_set_current_user( $this->admin );
		$_GET = array(
			'page'     => Progress_Page::SLUG,
			'tp_error' => 'made_up_by_someone',
		);
		$html = $this->render();
		$this->assertStringNotContainsString( 'notice-error', $html );
		$_GET['tp_error'] = 'progress_export_rate_limited';
		$this->assertStringContainsString( 'notice-error', $this->render() );
	}

	public function test_an_invalid_date_is_refused_plainly_and_calls_nothing(): void {
		wp_set_current_user( $this->admin );
		$this->view(
			array(
				'tp_video' => self::VIDEO_ID,
				'tp_after' => '2026-13-45',
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( 'Enter "Updated after" as a date', wp_specialchars_decode( $html, ENT_QUOTES ) );
		$this->assertCount( 0, $this->http_requests, 'the filter is not silently dropped' );

		$this->post(
			array(
				'tp_video' => self::VIDEO_ID,
				'tp_after' => 'yesterday',
			),
			Progress_Page::NONCE_EXPORT
		);
		$back = Progress_Page::handle_export();
		$this->assertStringContainsString( 'tp_error=invalid_date', $back );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_api_errors_are_plain_and_raw_bodies_never_shown(): void {
		$this->queue_response( 403, array( 'code' => 'permission_denied', 'message' => 'RAW-UPSTREAM-DETAIL member role required' ) );
		wp_set_current_user( $this->admin );
		$this->view( array( 'tp_video' => self::VIDEO_ID ) );
		$html = $this->render();
		$this->assertStringContainsString( 'does not allow this API key', $html );
		$this->assertStringNotContainsString( 'RAW-UPSTREAM-DETAIL', $html );
	}

	// ---------- summary ----------

	public function test_course_summary_by_tag(): void {
		$this->queue_response(
			200,
			array(
				'summary' => array(
					'video_count'           => 2,
					'viewer_count'          => 5,
					'viewers_completed_all' => 2,
					'videos'                => array(
						array(
							'video_id'               => self::VIDEO_ID,
							'title'                  => 'Lesson <b>1</b>',
							'viewers'                => 5,
							'completed'              => 3,
							'average_percent_played' => 0.805,
						),
						array(
							'video_id'  => 'vid_nobody',
							'title'     => '',
							'viewers'   => 0,
							'completed' => 0,
						),
					),
				),
			)
		);
		wp_set_current_user( $this->admin );
		$this->view( array( 'tp_tag' => 'course-a' ) );
		$html = $this->render();
		$this->assertSame( array( 'tag' => 'course-a' ), json_decode( $this->http_requests[0]['args']['body'], true ) );
		$this->assertStringContainsString( '2 videos, 5 viewers, 2 of them completed every video.', $html );
		$this->assertStringContainsString( 'Lesson &lt;b&gt;1&lt;/b&gt;', $html );
		$this->assertStringContainsString( '81%', $html );
		$this->assertStringContainsString( 'vid_nobody', $html );
		$this->assertNoForbiddenWords( $html );
	}

	// ---------- export ----------

	/**
	 * Every place WordPress could keep a value: options (incl. transients), user meta, post meta.
	 *
	 * @param string $needle Text.
	 * @return int Rows containing it.
	 */
	private function stored_anywhere( string $needle ): int {
		global $wpdb;
		$like  = '%' . $wpdb->esc_like( $needle ) . '%';
		$count = 0;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$count += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE %s", $like ) );
		$count += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_value LIKE %s", $like ) );
		$count += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", $like ) );
		// phpcs:enable
		return $count;
	}

	public function test_export_run_never_stores_the_download_link(): void {
		wp_set_current_user( $this->admin );

		// 1. Create.
		$this->queue_response( 200, $this->export( 'pending' ) );
		$this->post(
			array(
				'tp_video' => self::VIDEO_ID,
				'tp_after' => '2026-11-01',
			),
			Progress_Page::NONCE_EXPORT
		);
		$back = Progress_Page::handle_export();
		$this->assertStringContainsString( 'tp_export=' . self::PEX, $back );
		$this->assertStringEndsWith(
			'.VideoService/CreateProgressExport',
			$this->http_requests[0]['url']
		);
		$this->assertSame(
			array(
				'video_id'      => self::VIDEO_ID,
				'updated_after' => '2026-11-01T00:00:00Z',
			),
			json_decode( $this->http_requests[0]['args']['body'], true )
		);

		// 2. Status check: ready. The page shows a download button, never the link.
		$this->queue_response( 200, $this->export( 'ready', array( 'row_count' => '12', 'download_url' => self::URL ) ) );
		$this->view( array( 'tp_export' => self::PEX ) );
		$html = $this->render();
		$this->assertStringContainsString( 'Ready: 12 rows.', $html );
		$this->assertStringContainsString( 'Download CSV', $html );
		$this->assertStringNotContainsString( 'SECRETSIGNATURE', $html );
		$this->assertStringNotContainsString( 'storage.example.test', $html );
		$this->assertSame( array( 'id' => self::PEX ), json_decode( $this->http_requests[1]['args']['body'], true ) );

		// 3. Download: a FRESH GetProgressExport call, the link only in the return value.
		$this->queue_response( 200, $this->export( 'ready', array( 'row_count' => '12', 'download_url' => self::URL ) ) );
		$this->post( array( 'tp_export' => self::PEX ), Progress_Page::NONCE_DOWNLOAD );
		$target = Progress_Page::handle_download();
		$this->assertSame( self::URL, $target['download'] );
		$this->assertCount( 3, $this->http_requests, 'the download asked Transcodely again' );

		// Nothing kept it: not options, transients, user meta or post meta.
		$this->assertSame( 0, $this->stored_anywhere( 'SECRETSIGNATURE' ) );
		$this->assertSame( 0, $this->stored_anywhere( 'storage.example.test' ) );
		// Only the export id was kept, for this user.
		$this->assertSame( self::PEX, get_transient( Progress_Page::LAST_EXPORT . $this->admin ) );
	}

	public function test_the_download_redirect_allows_only_the_link_host_over_https(): void {
		$fallback = admin_url();
		// WordPress refuses the storage host until the download allows it.
		$this->assertSame( $fallback, wp_validate_redirect( self::URL, $fallback ) );

		$this->assertTrue( Progress_Page::allow_download_host( self::URL ) );
		$this->assertSame( self::URL, wp_validate_redirect( self::URL, $fallback ) );
		// Only that host.
		$this->assertSame( $fallback, wp_validate_redirect( 'https://elsewhere.example.test/x.csv', $fallback ) );
	}

	public function test_the_download_redirect_never_allows_a_link_that_is_not_https(): void {
		$fallback = admin_url();
		foreach ( array( 'http://storage.example.test/pex.csv', 'javascript:alert(1)', '//storage.example.test/pex.csv', '' ) as $url ) {
			$this->assertFalse( Progress_Page::allow_download_host( $url ), $url );
		}
		$this->assertSame( $fallback, wp_validate_redirect( 'https://storage.example.test/pex.csv', $fallback ) );
	}

	public function test_the_download_location_is_the_storage_link_only_for_https(): void {
		// post_download() redirects to exactly this value with wp_safe_redirect().
		$this->assertSame( self::URL, Progress_Page::download_location( self::URL ) );
		foreach ( array( 'http://storage.example.test/pex.csv', 'javascript:alert(1)', '//storage.example.test/pex.csv', '' ) as $url ) {
			$this->assertSame( admin_url(), Progress_Page::download_location( $url ), $url );
		}
	}

	public function test_download_of_an_export_that_is_not_ready_goes_back(): void {
		wp_set_current_user( $this->admin );
		$this->queue_response( 200, $this->export( 'expired', array( 'download_url' => self::URL ) ) );
		$this->post( array( 'tp_export' => self::PEX ), Progress_Page::NONCE_DOWNLOAD );
		$target = Progress_Page::handle_download();
		$this->assertNull( $target['download'] );
		$this->assertStringContainsString( 'tp_export=' . self::PEX, $target['back'] );
	}

	public function test_rate_limited_export_says_so_plainly(): void {
		wp_set_current_user( $this->admin );
		$this->queue_response( 429, array( 'code' => 'resource_exhausted', 'message' => 'RAW-UPSTREAM-DETAIL' ), array( 'error-code' => 'progress_export_rate_limited' ) );
		$this->post( array( 'tp_video' => self::VIDEO_ID ), Progress_Page::NONCE_EXPORT );
		$back = Progress_Page::handle_export();
		$this->assertStringContainsString( 'tp_error=progress_export_rate_limited', $back );
		$this->assertFalse( get_transient( Progress_Page::LAST_EXPORT . $this->admin ) );

		parse_str( (string) wp_parse_url( $back, PHP_URL_QUERY ), $query );
		$_GET = $query;
		$html = $this->render();
		$this->assertStringContainsString( 'at most 5 exports per app per hour', $html );
		$this->assertStringNotContainsString( 'RAW-UPSTREAM-DETAIL', $html );
	}

	/**
	 * @dataProvider failed_exports
	 *
	 * @param string $code     failure_code.
	 * @param string $contains Message fragment.
	 */
	public function test_failed_exports_explain_themselves( string $code, string $contains ): void {
		wp_set_current_user( $this->admin );
		$this->queue_response( 200, $this->export( 'failed', array( 'failure_code' => $code, 'failure_message' => 'RAW-UPSTREAM-DETAIL' ) ) );
		$this->view( array( 'tp_export' => self::PEX ) );
		$html = $this->render();
		$this->assertStringContainsString( $contains, $html );
		$this->assertStringNotContainsString( 'RAW-UPSTREAM-DETAIL', $html );
		$this->assertStringNotContainsString( 'Download CSV', $html );
	}

	public function failed_exports(): array {
		return array(
			'too large'   => array( 'export_too_large', '1,000,000 rows' ),
			'no hosting'  => array( 'hosting_not_enabled', 'hosting turned on' ),
			'internal'    => array( 'internal_error', 'Create a new export' ),
			'future code' => array( 'brand_new_reason', 'Create a new export' ),
		);
	}

	public function test_network_failure_is_a_plain_message(): void {
		$fail = static function () {
			return new \WP_Error( 'http_request_failed', 'cURL error 6: RAW-UPSTREAM-DETAIL' );
		};
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		add_filter( 'pre_http_request', $fail );
		wp_set_current_user( $this->admin );
		$this->view( array( 'tp_tag' => 'course-a' ) );
		$html = $this->render();
		remove_filter( 'pre_http_request', $fail );
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
		$this->assertStringContainsString( 'Could not reach Transcodely. Try again in a minute.', $html );
		$this->assertStringNotContainsString( 'RAW-UPSTREAM-DETAIL', $html );
	}
}
