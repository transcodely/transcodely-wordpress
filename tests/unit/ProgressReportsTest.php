<?php
/**
 * Progress reports contract: request shapes, pagination that always ends, export parsing,
 * the download link never kept, and the plain error messages.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Api_Client;
use Transcodely\WP\Api_Error;
use Transcodely\WP\Contract\Progress_Reports;
use Transcodely\WP\Progress_Messages;

/**
 * Progress_Reports + Progress_Messages with the fake transport.
 */
class ProgressReportsTest extends TestCase {

	const VID = 'vid_a1b2c3d4e5f6g7';
	const PEX = 'pex_a1b2c3d4e5f6g7';
	const URL = 'https://storage.example.test/exports/pex_a1b2c3d4e5f6g7.csv?sig=SECRETSIGNATURE123';

	/**
	 * Fake transport.
	 *
	 * @var Fake_Transport
	 */
	private $transport;

	protected function setUp(): void {
		$this->transport = new Fake_Transport();
	}

	private function reports(): Progress_Reports {
		return new Progress_Reports( new Api_Client( $this->transport, 'ak_test_0123456789abcdefghij', 'https://api.example.test' ) );
	}

	private function page( array $viewers, $next = null, $video = self::VID ): string {
		$progress = array();
		foreach ( $viewers as $viewer ) {
			$progress[] = array(
				'id'               => 'vpg_x',
				'object'           => 'viewer_progress',
				'video_id'         => $video,
				'viewer_id'        => $viewer,
				'percent_played'  => 0.5,
				'played_seconds'  => 60.4,
				'duration_seconds' => 120,
				'position_seconds' => 61,
				'completed'        => false,
				'updated_at'       => '2026-12-01T10:00:00Z',
			);
		}
		$body = array( 'progress' => $progress );
		if ( null !== $next ) {
			$body['next_page_token'] = $next;
		}
		return json_encode( $body ); // phpcs:ignore
	}

	private function body( int $i ): array {
		return json_decode( $this->transport->requests[ $i ]['body'], true );
	}

	// ---------- ListViewerProgress by video ----------

	public function test_list_request_shape_and_filters() {
		$this->transport->respond( 200, $this->page( array( 'wp_0123456789abcdef0123456789abcdef' ) ) );
		$result = $this->reports()->list_for_video( self::VID, true, '2026-12-01T00:00:00Z' );

		$this->assertCount( 1, $this->transport->requests );
		$this->assertSame( 'https://api.example.test/transcodely.v1.VideoService/ListViewerProgress', $this->transport->requests[0]['url'] );
		$this->assertSame(
			array(
				'video_id'      => self::VID,
				'page_size'     => 100,
				'completed'     => true,
				'updated_after' => '2026-12-01T00:00:00Z',
			),
			$this->body( 0 )
		);
		$this->assertNull( $result['next'] );
		$this->assertSame(
			array(
				'viewer_id'        => 'wp_0123456789abcdef0123456789abcdef',
				'percent_played'   => 0.5,
				'played_seconds'   => 60.4,
				'duration_seconds' => 120.0,
				'completed'        => false,
				'completed_at'     => null,
				'updated_at'       => '2026-12-01T10:00:00Z',
			),
			$result['records'][0]
		);
	}

	public function test_completed_false_is_sent_and_no_filter_is_omitted() {
		$this->transport->respond( 200, $this->page( array() ) )->respond( 200, $this->page( array() ) );
		$this->reports()->list_for_video( self::VID, false );
		$this->assertFalse( $this->body( 0 )['completed'] );
		$this->reports()->list_for_video( self::VID );
		$this->assertArrayNotHasKey( 'completed', $this->body( 1 ) );
		$this->assertArrayNotHasKey( 'updated_after', $this->body( 1 ) );
		$this->assertArrayNotHasKey( 'page_token', $this->body( 1 ) );
	}

	public function test_walk_follows_tokens_and_stops_on_the_last_page() {
		$this->transport
			->respond( 200, $this->page( array( 'a' ), 't1' ) )
			->respond( 200, $this->page( array( 'b' ), 't2' ) )
			->respond( 200, $this->page( array( 'c' ) ) );
		$result = $this->reports()->list_for_video( self::VID );
		$this->assertSame( array( 'a', 'b', 'c' ), array_column( $result['records'], 'viewer_id' ) );
		$this->assertSame( 3, $result['pages'] );
		$this->assertNull( $result['next'] );
		$this->assertSame( 't1', $this->body( 1 )['page_token'] );
		$this->assertSame( 't2', $this->body( 2 )['page_token'] );
	}

	public function test_walk_stops_at_the_page_cap_and_returns_where_to_go_on() {
		for ( $i = 1; $i <= 50; $i++ ) {
			$this->transport->respond( 200, $this->page( array( 'v' . $i ), 'tok' . $i ) );
		}
		$result = $this->reports()->list_for_video( self::VID );
		$this->assertCount( Progress_Reports::MAX_PAGES, $this->transport->requests );
		$this->assertSame( 'tok' . Progress_Reports::MAX_PAGES, $result['next'] );

		$this->transport->requests = array();
		$more                      = $this->reports()->list_for_video( self::VID, null, null, $result['next'], 2 );
		$this->assertCount( 2, $this->transport->requests );
		$this->assertSame( 'tok' . Progress_Reports::MAX_PAGES, $this->body( 0 )['page_token'] );
		$this->assertNotNull( $more['next'] );
	}

	public function test_walk_stops_when_the_api_repeats_a_token() {
		$this->transport
			->respond( 200, $this->page( array( 'a' ), 'same' ) )
			->respond( 200, $this->page( array( 'b' ), 'same' ) )
			->respond( 200, $this->page( array( 'c' ), 'same' ) );
		$result = $this->reports()->list_for_video( self::VID );
		$this->assertCount( 2, $this->transport->requests, 'a repeated token ends the walk' );
		$this->assertNull( $result['next'] );
	}

	public function test_records_for_another_video_are_dropped() {
		$this->transport->respond( 200, $this->page( array( 'x' ), null, 'vid_someoneelse' ) );
		$this->assertSame( array(), $this->reports()->list_for_video( self::VID )['records'] );
	}

	public function test_bad_video_id_never_reaches_the_api() {
		$this->expectException( Api_Error::class );
		try {
			$this->reports()->list_for_video( 'https://evil' );
		} finally {
			$this->assertSame( array(), $this->transport->requests );
		}
	}

	// ---------- SummarizeViewerProgress ----------

	public function test_summary_by_tag_and_by_ids() {
		$this->transport->respond(
			200,
			json_encode( // phpcs:ignore
				array(
					'summary' => array(
						'object'                => 'viewer_progress_summary',
						'video_count'           => 2,
						'viewer_count'          => 3,
						'viewers_completed_all' => 1,
						'videos'                => array(
							array(
								'video_id'               => self::VID,
								'title'                  => 'Lesson 1',
								'viewers'                => 3,
								'completed'              => 2,
								'average_percent_played' => 0.81,
							),
							array(
								'video_id'  => 'vid_empty',
								'title'     => '',
								'viewers'   => 0,
								'completed' => 0,
							),
						),
					),
				)
			)
		);
		$summary = $this->reports()->summarize( 'course-a' );
		$this->assertSame( array( 'tag' => 'course-a' ), $this->body( 0 ) );
		$this->assertStringEndsWith( '.VideoService/SummarizeViewerProgress', $this->transport->requests[0]['url'] );
		$this->assertSame( 2, $summary['video_count'] );
		$this->assertSame( 3, $summary['viewer_count'] );
		$this->assertSame( 1, $summary['viewers_completed_all'] );
		$this->assertSame( 0.81, $summary['videos'][0]['average_percent_played'] );
		$this->assertNull( $summary['videos'][1]['average_percent_played'], 'no viewers: no average' );
		$this->assertNull( $summary['videos'][1]['title'] );

		$this->transport->respond( 200, '{"summary":{}}' );
		$this->reports()->summarize( null, array( self::VID, 'nope', self::VID, 'vid_b' ) );
		$this->assertSame( array( 'video_ids' => array( self::VID, 'vid_b' ) ), $this->body( 1 ) );
	}

	public function test_summary_needs_a_tag_or_ids() {
		$this->expectException( Api_Error::class );
		$this->reports()->summarize( null, array( 'nope' ) );
	}

	// ---------- exports ----------

	private function export_json( string $status, array $extra = array() ): string {
		return json_encode( // phpcs:ignore
			array(
				'export' => array_merge(
					array(
						'id'         => self::PEX,
						'object'     => 'progress_export',
						'app_id'     => 'app_x',
						'status'     => $status,
						'created_at' => '2026-12-01T10:00:00Z',
					),
					$extra
				),
			)
		);
	}

	public function test_create_export_request_shape() {
		$this->transport->respond( 200, $this->export_json( 'pending' ) )->respond( 200, $this->export_json( 'pending' ) );
		$export = $this->reports()->create_export( self::VID, null, '2026-11-01T00:00:00Z' );
		$this->assertStringEndsWith( '.VideoService/CreateProgressExport', $this->transport->requests[0]['url'] );
		$this->assertSame(
			array(
				'video_id'      => self::VID,
				'updated_after' => '2026-11-01T00:00:00Z',
			),
			$this->body( 0 )
		);
		$this->assertSame( self::PEX, $export['id'] );
		$this->assertSame( 'pending', $export['status'] );

		$this->reports()->create_export( null, 'course-a' );
		$this->assertSame( array( 'tag' => 'course-a' ), $this->body( 1 ) );
	}

	public function test_get_export_uses_id_and_never_returns_the_link() {
		$this->transport->respond(
			200,
			$this->export_json(
				'ready',
				array(
					'row_count'               => '1234',
					'download_url'            => self::URL,
					'download_url_expires_at' => '2026-12-01T11:00:00Z',
					'expires_at'              => '2026-12-08T10:00:00Z',
				)
			)
		);
		$export = $this->reports()->get_export( self::PEX );
		$this->assertSame( array( 'id' => self::PEX ), $this->body( 0 ), 'GetProgressExport takes id, not export_id' );
		$this->assertStringEndsWith( '.VideoService/GetProgressExport', $this->transport->requests[0]['url'] );
		$this->assertSame( 'ready', $export['status'] );
		$this->assertSame( 1234, $export['row_count'], 'int64 arrives as a JSON string' );
		$this->assertStringNotContainsString( 'SECRETSIGNATURE', serialize( $export ) );
		$this->assertArrayNotHasKey( 'download_url', $export );
	}

	public function test_download_url_only_when_ready_and_https() {
		$this->transport
			->respond( 200, $this->export_json( 'ready', array( 'download_url' => self::URL ) ) )
			->respond( 200, $this->export_json( 'pending', array( 'download_url' => self::URL ) ) )
			->respond( 200, $this->export_json( 'ready', array( 'download_url' => 'http://storage.example.test/x' ) ) )
			->respond( 200, $this->export_json( 'ready', array( 'download_url' => "https://x.test/a\r\nLocation: evil" ) ) )
			->respond( 200, $this->export_json( 'ready' ) );
		$this->assertSame( self::URL, $this->reports()->download_url( self::PEX ) );
		$this->assertNull( $this->reports()->download_url( self::PEX ), 'not ready' );
		$this->assertNull( $this->reports()->download_url( self::PEX ), 'not https' );
		$this->assertNull( $this->reports()->download_url( self::PEX ), 'header injection' );
		$this->assertNull( $this->reports()->download_url( self::PEX ), 'no link' );
	}

	public function test_failed_export_carries_its_code() {
		$this->transport->respond(
			200,
			$this->export_json(
				'failed',
				array(
					'failure_code'    => 'export_too_large',
					'failure_message' => 'More than 1,000,000 records.',
				)
			)
		);
		$export = $this->reports()->get_export( self::PEX );
		$this->assertSame( 'failed', $export['status'] );
		$this->assertSame( 'export_too_large', $export['failure_code'] );
		$this->assertStringContainsString( '1,000,000', Progress_Messages::for_export_failure( $export['failure_code'] ) );
		$this->assertStringContainsString( 'hosting', Progress_Messages::for_export_failure( 'hosting_not_enabled' ) );
		$this->assertStringContainsString( 'new export', Progress_Messages::for_export_failure( 'internal_error' ) );
		$this->assertStringContainsString( 'new export', Progress_Messages::for_export_failure( 'something_new' ) );
	}

	public function test_bad_export_id_never_reaches_the_api() {
		$this->expectException( Api_Error::class );
		try {
			$this->reports()->get_export( '../../etc' );
		} finally {
			$this->assertSame( array(), $this->transport->requests );
		}
	}

	// ---------- errors ----------

	/**
	 * @dataProvider api_errors
	 *
	 * @param int    $status   HTTP status.
	 * @param string $body     Body.
	 * @param array  $headers  Headers.
	 * @param string $contains Expected message fragment.
	 */
	public function test_errors_become_plain_messages( $status, $body, $headers, $contains ) {
		$this->transport->respond( $status, $body, $headers );
		try {
			$this->reports()->create_export( self::VID );
			$this->fail( 'expected an error' );
		} catch ( Api_Error $e ) {
			$message = Progress_Messages::for_error( $e );
			$this->assertStringContainsString( $contains, $message );
			$this->assertStringNotContainsString( 'INTERNAL-DETAIL', $message, 'the API message is never shown' );
		}
	}

	public function api_errors() {
		return array(
			'rate limited (header)'      => array( 429, '{"code":"resource_exhausted","message":"INTERNAL-DETAIL"}', array( 'error-code' => 'progress_export_rate_limited' ), '5 exports per app per hour' ),
			'rate limited (no header)'   => array( 429, '{"code":"resource_exhausted","message":"INTERNAL-DETAIL"}', array(), '5 exports per app per hour' ),
			'permission'                 => array( 403, '{"code":"permission_denied","message":"INTERNAL-DETAIL"}', array(), 'does not allow this API key' ),
			'bad key'                    => array( 401, '{"code":"unauthenticated","message":"INTERNAL-DETAIL"}', array(), 'rejected the API key' ),
			'video not found'            => array( 404, '{"code":"not_found","message":"INTERNAL-DETAIL"}', array( 'error-code' => 'video_not_found' ), 'no video with that id' ),
			'export not found'           => array( 404, '{"code":"not_found","message":"INTERNAL-DETAIL"}', array( 'error-code' => 'progress_export_not_found' ), 'no export with that id' ),
			'not available yet'          => array( 501, '{"code":"unimplemented","message":"INTERNAL-DETAIL"}', array(), 'not available' ),
			'hosting off (header)'       => array( 412, '{"code":"failed_precondition","message":"INTERNAL-DETAIL"}', array( 'error-code' => 'hosting_not_enabled' ), 'hosting turned on' ),
			'refused'                    => array( 400, '{"code":"invalid_argument","message":"INTERNAL-DETAIL"}', array(), 'Check the video id' ),
			'server error'               => array( 500, 'INTERNAL-DETAIL', array(), 'Try again in a minute' ),
			'unknown header, known code' => array( 403, '{"code":"permission_denied"}', array( 'error-code' => 'brand_new_code' ), 'does not allow this API key' ),
		);
	}

	public function test_network_error_is_a_plain_message() {
		$this->transport->responses[] = new Api_Error( 'network_error', 'cURL error 28: INTERNAL-DETAIL', 0 );
		try {
			$this->reports()->summarize( 'course-a' );
			$this->fail( 'expected an error' );
		} catch ( Api_Error $e ) {
			$this->assertSame( 'Could not reach Transcodely. Try again in a minute.', Progress_Messages::for_error( $e ) );
		}
	}

	public function test_error_code_header_reaches_api_error() {
		$this->transport->respond( 429, '{"code":"resource_exhausted","message":"x"}', array( 'error-code' => 'progress_export_rate_limited' ) );
		try {
			$this->reports()->create_export( self::VID );
			$this->fail( 'expected an error' );
		} catch ( Api_Error $e ) {
			$this->assertSame( 'resource_exhausted', $e->get_error_code() );
			$this->assertSame( 'progress_export_rate_limited', $e->get_detail_code() );
		}
		$this->assertSame( '', ( new Api_Error( 'x', 'y', 0, 'Bad Header<script>' ) )->get_detail_code(), 'only snake_case codes are kept' );
	}
}
