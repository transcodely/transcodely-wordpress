<?php
/**
 * Viewer id and overlay expansion.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Viewer;

/**
 * Pure parts of Viewer.
 */
class ViewerTest extends TestCase {

	const SALT = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

	public function test_viewer_id_format_and_value() {
		$id = Viewer::compute_id( 42, self::SALT );
		$this->assertMatchesRegularExpression( '/^wp_[0-9a-f]{32}$/', $id );
		// Independent: first 32 hex of HMAC-SHA256("42", salt).
		$this->assertSame( 'wp_' . substr( hash_hmac( 'sha256', '42', self::SALT ), 0, 32 ), $id );
	}

	public function test_viewer_id_is_stable_and_distinct() {
		$this->assertSame( Viewer::compute_id( 7, self::SALT ), Viewer::compute_id( 7, self::SALT ) );
		$this->assertSame( Viewer::compute_id( 7, self::SALT ), Viewer::compute_id( '7', self::SALT ) );
		$this->assertNotSame( Viewer::compute_id( 7, self::SALT ), Viewer::compute_id( 8, self::SALT ) );
		$this->assertNotSame( Viewer::compute_id( 7, self::SALT ), Viewer::compute_id( 7, strrev( self::SALT ) ) );
	}

	public function test_overlay_expansion() {
		$values = array(
			'user_email' => 'ana@example.com',
			'user_login' => 'ana',
			'site'       => 'Yoga School',
		);
		$this->assertSame( 'ana@example.com', Viewer::expand_overlay( '{user_email}', $values ) );
		$this->assertSame( 'ana · Yoga School · {unknown}', Viewer::expand_overlay( '{user_login} · {site} · {unknown}', $values ) );
		$this->assertSame( '', Viewer::expand_overlay( '{user_email}', array() ) );
	}

	public function test_overlay_strips_control_characters_and_collapses_space() {
		$this->assertSame( 'a b c', Viewer::expand_overlay( "  a\n\tb\x00  c  ", array() ) );
	}

	public function test_overlay_cap_is_80_characters_multibyte_safe() {
		$long   = str_repeat( 'й', 100 );
		$result = Viewer::expand_overlay( $long, array() );
		$this->assertSame( 80, preg_match_all( '/./us', $result ) );
		$this->assertSame( str_repeat( 'й', 80 ), $result );
		$this->assertSame( 1, preg_match( '//u', $result ), 'still valid UTF-8' );

		$emoji = str_repeat( '😀', 81 );
		$this->assertSame( str_repeat( '😀', 80 ), Viewer::expand_overlay( $emoji, array() ) );

		$ascii = str_repeat( 'a', 80 );
		$this->assertSame( $ascii, Viewer::expand_overlay( $ascii . 'bcd', array() ) );
	}

	public function test_overlay_cap_applies_after_expansion() {
		$email = str_repeat( 'x', 90 ) . '@example.com';
		$this->assertSame( str_repeat( 'x', 80 ), Viewer::expand_overlay( '{user_email}', array( 'user_email' => $email ) ) );
	}

	public function test_overlay_drops_invalid_utf8() {
		$result = Viewer::expand_overlay( "ok\xC3\x28", array() );
		$this->assertSame( 1, preg_match( '//u', $result ) );
		$this->assertStringStartsWith( 'ok', $result );
	}
}
