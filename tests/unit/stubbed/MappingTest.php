<?php
/**
 * Vimeo mapping file parser.
 *
 * @package Transcodely
 */

// phpcs:disable

namespace Transcodely\WP\Tests\Stubbed;

require_once __DIR__ . '/stubs.php';

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Vimeo\Mapping;

final class MappingTest extends TestCase {

	public function test_csv_from_the_import_with_bom_quotes_and_extra_columns(): void {
		$csv = "\xEF\xBB\xBF" . 'Vimeo ID,Vimeo URL,Transcodely Video ID,Player URL,Embed Code' . "\r\n"
			. '76979871,https://vimeo.com/76979871,vid_a1b2c3d4e5f6g7,https://play.transcodely.com/v/vid_a1b2c3d4e5f6g7,"<iframe src=""https://play.transcodely.com/v/vid_a1b2c3d4e5f6g7""' . "\n" . 'allow=""fullscreen""></iframe>"' . "\r\n"
			. '"22439234","https://vimeo.com/22439234/abc123def",vid_second,,' . "\r\n"
			. "\r\n";
		$m = Mapping::parse( $csv );
		$this->assertSame( array(), $m->errors() );
		$this->assertSame(
			array(
				'76979871' => 'vid_a1b2c3d4e5f6g7',
				'22439234' => 'vid_second',
			),
			$m->to_array()
		);
		$this->assertSame( 2, $m->rows() );
	}

	public function test_csv_video_id_column_and_url_only(): void {
		$csv = "vimeo_url,video_id\nhttps://player.vimeo.com/video/111?h=ff,vid_one\nvimeo.com/channels/staffpicks/222,vid_two\n";
		$this->assertSame(
			array(
				'111' => 'vid_one',
				'222' => 'vid_two',
			),
			Mapping::parse( $csv )->to_array()
		);
	}

	public function test_semicolon_csv(): void {
		$this->assertSame( array( '5' => 'vid_x' ), Mapping::parse( "vimeo_id;transcodely_video_id\n5;vid_x\n" )->to_array() );
	}

	public function test_bad_rows_are_reported_and_good_rows_kept(): void {
		$csv = "vimeo_id,vimeo_url,transcodely_video_id\n"
			. "1,,vid_ok\n"                              // row 1 ok
			. "abc,,vid_bad1\n"                          // row 2 non-numeric vimeo id
			. "3,,video_123\n"                           // row 3 bad vid
			. ",https://youtube.com/watch?v=x,vid_y\n"   // row 4 not vimeo
			. "5,https://vimeo.com/6,vid_z\n"            // row 5 disagree
			. ",,vid_w\n"                                // row 6 no vimeo
			. "7,,\n"                                    // row 7 no vid: not imported (informational)
			. "1,,vid_conflict\n"                        // row 8 duplicate with other vid
			. "1,,vid_ok\n"                              // row 9 harmless duplicate
			. '8,,vid_' . str_repeat( 'a', 41 ) . "\n";  // row 10 vid too long
		$m    = Mapping::parse( $csv );
		$rows = array_column( $m->errors(), 'row' );
		$this->assertSame( array( 2, 3, 4, 5, 6, 8, 10 ), $rows );
		$this->assertSame( 1, $m->not_imported(), 'a Vimeo id with no Transcodely id is a video the import skipped' );
		$this->assertSame( array( '1' => 'vid_ok' ), $m->to_array() );
		$this->assertSame( 10, $m->rows() );
	}

	public function test_csv_without_known_header(): void {
		$m = Mapping::parse( "a,b\n1,vid_x\n" );
		$this->assertSame( 0, $m->count() );
		$this->assertSame( 0, $m->errors()[0]['row'] );
	}

	public function test_json_list_and_wrapped_objects(): void {
		$list = '[{"vimeo_id":"10","transcodely_video_id":"vid_a"},{"vimeo_id":11,"video_id":"vid_b","title":"x"},{"vimeo_url":"https://vimeo.com/12","transcodely_video_id":"vid_c"}]';
		$this->assertSame(
			array(
				'10' => 'vid_a',
				'11' => 'vid_b',
				'12' => 'vid_c',
			),
			Mapping::parse( $list )->to_array()
		);
		$wrapped = "\xEF\xBB\xBF" . '{"import_id":"imp_1","items":[{"Vimeo ID":"20","Transcodely Video ID":"vid_d"},"junk",{"vimeo_id":"x","transcodely_video_id":"vid_e"}]}';
		$m       = Mapping::parse( $wrapped );
		$this->assertSame( array( '20' => 'vid_d' ), $m->to_array() );
		$this->assertSame( array( 2, 3 ), array_column( $m->errors(), 'row' ) );
	}

	public function test_invalid_json_and_empty_file(): void {
		$this->assertSame( 0, Mapping::parse( '{"items": [' )->count() );
		$this->assertNotEmpty( Mapping::parse( '{"items": [' )->errors() );
		$this->assertNotEmpty( Mapping::parse( "  \n" )->errors() );
		$this->assertNotEmpty( Mapping::parse( '{"foo":1}' )->errors() );
	}

	/**
	 * @dataProvider urls
	 */
	public function test_vimeo_id_from_url( string $url, ?string $id ): void {
		$this->assertSame( $id, Mapping::vimeo_id_from_url( $url ) );
	}

	public function urls(): array {
		return array(
			array( 'https://vimeo.com/76979871', '76979871' ),
			array( 'http://www.vimeo.com/76979871/', '76979871' ),
			array( 'https://vimeo.com/76979871/a1b2c3', '76979871' ),
			array( 'https://player.vimeo.com/video/76979871?h=a1b2&amp;title=0', '76979871' ),
			array( '//player.vimeo.com/video/5', '5' ),
			array( 'vimeo.com/channels/staffpicks/123', '123' ),
			array( 'https://vimeo.com/groups/name/videos/456', '456' ),
			array( 'https://vimeo.com/showcase/999/video/789', '789' ),
			array( 'https://vimeo.com/album/999/video/790', '790' ),
			array( 'https://vimeo.com/manage/videos/791', '791' ),
			array( 'https://vimeo.com/channels/staffpicks', null ),
			array( 'https://notvimeo.com/123', null ),
			array( 'https://vimeo.com.evil.example/123', null ),
			array( 'https://youtube.com/watch?v=1', null ),
			array( '', null ),
		);
	}

	public function test_from_array_drops_invalid_entries(): void {
		$m = Mapping::from_array(
			array(
				'1'   => 'vid_ok',
				'x'   => 'vid_bad',
				'2'   => 'nope',
				'3'   => array(),
			)
		);
		$this->assertSame( array( '1' => 'vid_ok' ), $m->to_array() );
		$this->assertSame( 'vid_ok', $m->lookup( '1' ) );
		$this->assertNull( $m->lookup( '2' ) );
	}
	// ---------- the file ImportService/ExportMapping really writes ----------
	// Header as the API writes it (2026-11-30).

	const API_HEADER = 'source_id,source_url,external_id,title,status,video_id,player_url,embed_code,video_visibility,file_quality,file_is_original,view_privacy,embed_privacy,thumbnail_url,text_tracks_attached,error_code,not_imported_reason,not_imported_message';

	public function test_api_export_csv_maps_imported_rows_and_counts_the_rest_as_not_imported(): void {
		$csv = self::API_HEADER . "\n"
			. '76979871,https://vimeo.com/76979871,vimeo:76979871,Intro,succeeded,vid_a1b2c3d4e5f6g7,https://play.transcodely.com/v/vid_a1b2c3d4e5f6g7,"<iframe src=""https://play.transcodely.com/v/vid_a1b2c3d4e5f6g7""></iframe>",private,source,true,anybody,whitelist,https://i.vimeocdn.com/x.jpg,2,,,' . "\n"
			// A failed item: it has a source id but no video.
			. '22439234,https://vimeo.com/22439234,vimeo:22439234,Lesson 2,failed,,,,,,,,,,0,source_unavailable,,' . "\n"
			// A source video that never became an item: no external_id, no video_id.
			. '555,https://vimeo.com/555,,Lesson 3,not_imported,,,,,,,,,https://i.vimeocdn.com/y.jpg,,,no_download_access,The source does not allow downloads' . "\n"
			// source_id alone is enough to name the Vimeo video.
			. '556,,,Lesson 4,succeeded,vid_fromsourceid,,,,,,,,,0,,,' . "\n";
		$m = Mapping::parse( $csv );
		$this->assertSame( array(), $m->errors() );
		$this->assertSame( 2, $m->not_imported() );
		$this->assertSame(
			array(
				'76979871' => 'vid_a1b2c3d4e5f6g7',
				'556'      => 'vid_fromsourceid',
			),
			$m->to_array()
		);
		$this->assertSame( 4, $m->rows() );
	}

	public function test_api_export_json_every_column_a_string(): void {
		$json = '[{"source_id":"76979871","source_url":"https://vimeo.com/76979871","external_id":"vimeo:76979871","title":"Intro","status":"succeeded","video_id":"vid_a","player_url":"","embed_code":"","video_visibility":"private","file_quality":"source","file_is_original":"true","view_privacy":"","embed_privacy":"","thumbnail_url":"","text_tracks_attached":"0","error_code":"","not_imported_reason":"","not_imported_message":""},'
			. '{"source_id":"555","source_url":"https://vimeo.com/555","external_id":"","title":"Lesson 3","status":"not_imported","video_id":"","player_url":"","embed_code":"","video_visibility":"","file_quality":"","file_is_original":"","view_privacy":"","embed_privacy":"","thumbnail_url":"","text_tracks_attached":"","error_code":"","not_imported_reason":"no_download_access","not_imported_message":"x"}]';
		$m    = Mapping::parse( $json );
		$this->assertSame( array(), $m->errors() );
		$this->assertSame( 1, $m->not_imported() );
		$this->assertSame( array( '76979871' => 'vid_a' ), $m->to_array() );
	}

	public function test_source_id_that_disagrees_with_external_id_is_a_bad_row(): void {
		$m = Mapping::parse( "source_id,external_id,video_id\n1,vimeo:2,vid_a\n" );
		$this->assertCount( 1, $m->errors() );
		$this->assertSame( array(), $m->to_array() );
	}

	public function test_csv_with_only_the_api_source_columns_has_a_usable_header(): void {
		$m = Mapping::parse( "source_id,source_url,video_id\n7,https://vimeo.com/7,vid_seven\n" );
		$this->assertSame( array(), $m->errors() );
		$this->assertSame( array( '7' => 'vid_seven' ), $m->to_array() );
	}

	// ---------- older column names (vimeo_id, vimeo_url, transcodely_video_id) stay accepted ----------

	const EXPORT_HEADER = 'vimeo_id,vimeo_url,external_id,status,transcodely_video_id,player_url,embed_code,file_used,is_original,embed_privacy,embed_domains,error_code';

	public function test_export_csv_counts_not_imported_rows_separately(): void {
		$csv = self::EXPORT_HEADER . "\n"
			. '76979871,https://vimeo.com/76979871,vimeo:76979871,succeeded,vid_a1b2c3d4e5f6g7,https://play.transcodely.com/v/vid_a1b2c3d4e5f6g7,"<iframe src=""https://play.transcodely.com/v/vid_a1b2c3d4e5f6g7""></iframe>",source,true,whitelist,"example.com,www.example.com",' . "\n"
			. '22439234,https://vimeo.com/22439234,vimeo:22439234,skipped,,,,,,anywhere,,no_download_access' . "\n"
			. ',,vimeo:555,failed,,,,,,,,source_unavailable' . "\n"
			. ',,vimeo:556,succeeded,vid_fromexternal,,,,,,,' . "\n";
		$m = Mapping::parse( $csv );
		$this->assertSame( array(), $m->errors() );
		$this->assertSame( 2, $m->not_imported() );
		$this->assertSame(
			array(
				'76979871' => 'vid_a1b2c3d4e5f6g7',
				'556'      => 'vid_fromexternal',
			),
			$m->to_array()
		);
		$this->assertSame( 4, $m->rows() );
	}

	public function test_export_json_list_of_objects(): void {
		$json = '[{"vimeo_id":"76979871","vimeo_url":"https://vimeo.com/76979871","external_id":"vimeo:76979871","status":"succeeded","transcodely_video_id":"vid_a","player_url":"https://play.transcodely.com/v/vid_a","embed_code":"<iframe></iframe>","file_used":"source","is_original":true,"embed_privacy":"anywhere","embed_domains":[],"error_code":null},'
			. '{"vimeo_id":"2","vimeo_url":"https://vimeo.com/2","external_id":"vimeo:2","status":"skipped","transcodely_video_id":"","player_url":"","embed_code":"","file_used":"","is_original":false,"embed_privacy":"anywhere","embed_domains":[],"error_code":"not_owner"},'
			. '{"vimeo_id":"","vimeo_url":"","external_id":"vimeo:3","status":"succeeded","transcodely_video_id":"vid_c","player_url":"","embed_code":"","file_used":"","is_original":true,"embed_privacy":"","embed_domains":["a.example"],"error_code":null}]';
		$m    = Mapping::parse( $json );
		$this->assertSame( array(), $m->errors() );
		$this->assertSame( 1, $m->not_imported() );
		$this->assertSame(
			array(
				'76979871' => 'vid_a',
				'3'        => 'vid_c',
			),
			$m->to_array()
		);
	}

	public function test_external_id_must_be_vimeo_digits_and_agree(): void {
		$csv = "external_id,transcodely_video_id,vimeo_id\nwistia:9,vid_x,\nvimeo:7,vid_y,8\n";
		$m   = Mapping::parse( $csv );
		$this->assertSame( array( 1, 2 ), array_column( $m->errors(), 'row' ) );
		$this->assertSame( 0, $m->count() );
	}

	public function test_row_with_no_ids_at_all_is_still_a_bad_row(): void {
		$m = Mapping::parse( self::EXPORT_HEADER . "\n,,,failed,,,,,,,,x\n" );
		$this->assertSame( 0, $m->not_imported() );
		$this->assertSame( array( 1 ), array_column( $m->errors(), 'row' ) );
	}
}
