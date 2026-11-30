<?php
/**
 * Token signer against the shared test vector.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Contract\Playback_Token;

/**
 * The expected strings were computed with an independent implementation (Go
 * crypto/hmac + encoding/base64 RawURLEncoding over literal compact JSON):
 *
 *   docker run --rm -v "$PWD":/src -w /src golang:1.25.13-alpine go run main.go
 *
 * where main.go builds header {"alg":"HS256","kid":"psk_testvector0001","typ":"JWT"}
 * and the claims JSON below, signs base64url(header).base64url(claims) with
 * HMAC-SHA256 keyed by the UTF-8 secret, and prefixes `ptk_`. VECTOR is also,
 * byte for byte, the test vector of the Transcodely API's own token signer.
 */
class PlaybackTokenTest extends TestCase {

	const KEY_ID = 'psk_testvector0001';
	const SECRET = 'pss_dGVzdC12ZWN0b3Itc2VjcmV0LWRvLW5vdC11c2UtMDE';
	const VIDEO  = 'vid_testvector0001';
	const NOW    = 1800000000;

	// Claims {"vid":"vid_testvector0001","sub":"user_8841","exp":1800014400,"ovl":"ana@example.com","mr":"1080p"}.
	const VECTOR = 'ptk_eyJhbGciOiJIUzI1NiIsImtpZCI6InBza190ZXN0dmVjdG9yMDAwMSIsInR5cCI6IkpXVCJ9.eyJ2aWQiOiJ2aWRfdGVzdHZlY3RvcjAwMDEiLCJzdWIiOiJ1c2VyXzg4NDEiLCJleHAiOjE4MDAwMTQ0MDAsIm92bCI6ImFuYUBleGFtcGxlLmNvbSIsIm1yIjoiMTA4MHAifQ.fB9UQjBsfckJGZPX7uILOckTn24-15tnbm7KJq94VVo';

	// Claims {"vid":"vid_testvector0001","exp":1800014400}.
	const VECTOR_MINIMAL = 'ptk_eyJhbGciOiJIUzI1NiIsImtpZCI6InBza190ZXN0dmVjdG9yMDAwMSIsInR5cCI6IkpXVCJ9.eyJ2aWQiOiJ2aWRfdGVzdHZlY3RvcjAwMDEiLCJleHAiOjE4MDAwMTQ0MDB9.QlHTI7uA11ax0qm_6QFw7zYu0t6SRQcqbFgiex97Q_M';

	// Claims {"vid":"vid_testvector0001","sub":"wp_0123456789abcdef0123456789abcdef","exp":1800086400,"ovl":"Ана · ana@example.com/x"}.
	const VECTOR_UNICODE = 'ptk_eyJhbGciOiJIUzI1NiIsImtpZCI6InBza190ZXN0dmVjdG9yMDAwMSIsInR5cCI6IkpXVCJ9.eyJ2aWQiOiJ2aWRfdGVzdHZlY3RvcjAwMDEiLCJzdWIiOiJ3cF8wMTIzNDU2Nzg5YWJjZGVmMDEyMzQ1Njc4OWFiY2RlZiIsImV4cCI6MTgwMDA4NjQwMCwib3ZsIjoi0JDQvdCwIMK3IGFuYUBleGFtcGxlLmNvbS94In0.DiychJ3aeUX0nBYCiwxk9YVwlOSmIiariOma7f0ElFA';

	public function test_shared_vector() {
		$token = Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, 'user_8841', 14400, 'ana@example.com', '1080p', self::NOW );
		$this->assertSame( self::VECTOR, $token );
	}

	public function test_minimal_claims_vector() {
		$token = Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, null, 14400, null, null, self::NOW );
		$this->assertSame( self::VECTOR_MINIMAL, $token );
	}

	public function test_unicode_overlay_and_slash_are_not_escaped_and_ttl_is_capped() {
		// 999999 s is clamped to the 86400 s maximum.
		$token = Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, 'wp_0123456789abcdef0123456789abcdef', 999999, 'Ана · ana@example.com/x', null, self::NOW );
		$this->assertSame( self::VECTOR_UNICODE, $token );
	}

	public function test_unknown_max_resolution_is_dropped() {
		$token = Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, null, 14400, null, '8k', self::NOW );
		$this->assertSame( self::VECTOR_MINIMAL, $token );
	}

	public function test_header_and_signature_shape() {
		$token = Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, 'v', 60, null, null, self::NOW );
		$this->assertStringStartsWith( 'ptk_', $token );
		$parts = explode( '.', substr( $token, 4 ) );
		$this->assertCount( 3, $parts );
		foreach ( $parts as $part ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $part, 'base64url without padding' );
		}
		$header = json_decode( base64_decode( strtr( $parts[0], '-_', '+/' ) ), true );
		$this->assertSame(
			array(
				'alg' => 'HS256',
				'kid' => self::KEY_ID,
				'typ' => 'JWT',
			),
			$header
		);
	}

	// Claims {"vid":"vid_testvector0001","sub":"user_8841","exp":1800014400,"ovl":"ana@example.com","mr":"1080p","cmp":0.8}.
	// Computed independently (Python hmac + base64.urlsafe_b64encode over the literal JSON above).
	const VECTOR_CMP = 'ptk_eyJhbGciOiJIUzI1NiIsImtpZCI6InBza190ZXN0dmVjdG9yMDAwMSIsInR5cCI6IkpXVCJ9.eyJ2aWQiOiJ2aWRfdGVzdHZlY3RvcjAwMDEiLCJzdWIiOiJ1c2VyXzg4NDEiLCJleHAiOjE4MDAwMTQ0MDAsIm92bCI6ImFuYUBleGFtcGxlLmNvbSIsIm1yIjoiMTA4MHAiLCJjbXAiOjAuOH0.PqXk3JP33WCIFlEJJBn0bCEOFFFqD4Tn93mm5VLZ_Qw';

	// Claims {"vid":"vid_testvector0001","exp":1800014400,"cmp":1} (same method). PHP's json_encode()
	// writes 1.0 as `1`; any JSON number verifies on the server.
	const VECTOR_CMP_ONE = 'ptk_eyJhbGciOiJIUzI1NiIsImtpZCI6InBza190ZXN0dmVjdG9yMDAwMSIsInR5cCI6IkpXVCJ9.eyJ2aWQiOiJ2aWRfdGVzdHZlY3RvcjAwMDEiLCJleHAiOjE4MDAwMTQ0MDAsImNtcCI6MX0.N_pRSFyDvlm5H86SFXty9jKQYunliSIxcRZzbXl7MaA';

	public function test_shared_vector_is_unchanged_when_no_threshold_is_given() {
		$token = Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, 'user_8841', 14400, 'ana@example.com', '1080p', self::NOW, null );
		$this->assertSame( self::VECTOR, $token );
	}

	public function test_cmp_claim_goes_last() {
		$token = Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, 'user_8841', 14400, 'ana@example.com', '1080p', self::NOW, 0.8 );
		$this->assertSame( self::VECTOR_CMP, $token );
		$this->assertSame( self::VECTOR_CMP_ONE, Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, null, 14400, null, null, self::NOW, 1.0 ) );
		// The bounds themselves are allowed.
		Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, null, 14400, null, null, self::NOW, 0.1 );
		$this->assertSame( self::VECTOR_CMP_ONE, Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, null, 14400, null, null, self::NOW, 1 ) );
	}

	/**
	 * @dataProvider bad_thresholds
	 *
	 * @param mixed $value Threshold.
	 */
	public function test_cmp_outside_the_contract_is_refused( $value ) {
		$this->expectException( \InvalidArgumentException::class );
		Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, null, 14400, null, null, self::NOW, $value );
	}

	public function bad_thresholds() {
		return array(
			'too low'   => array( 0.09 ),
			'zero'      => array( 0.0 ),
			'too high'  => array( 1.01 ),
			'nan'       => array( NAN ),
			'a string'  => array( '0.8' ),
			'a boolean' => array( true ),
		);
	}

	public function test_viewer_id_limits() {
		$this->assertTrue( Playback_Token::is_valid_viewer_id( 'wp_0123456789abcdef0123456789abcdef' ) );
		$this->assertTrue( Playback_Token::is_valid_viewer_id( str_repeat( 'a', 128 ) ) );
		$this->assertFalse( Playback_Token::is_valid_viewer_id( str_repeat( 'a', 129 ) ), '129 characters' );
		$this->assertFalse( Playback_Token::is_valid_viewer_id( '' ) );
		// 128 four-byte characters are 512 bytes: still fits (the server's own example).
		$this->assertTrue( Playback_Token::is_valid_viewer_id( str_repeat( "\u{1F600}", 128 ) ) );
		// 128 characters, but U+2028 encodes as six bytes (\u2028): 768 bytes, too long.
		$this->assertFalse( Playback_Token::is_valid_viewer_id( str_repeat( "\u{2028}", 128 ) ) );
		// 86 x \u2028 = 516 bytes, too long; 85 = 510 bytes, fits.
		$this->assertFalse( Playback_Token::is_valid_viewer_id( str_repeat( "\u{2028}", 86 ) ) );
		$this->assertTrue( Playback_Token::is_valid_viewer_id( str_repeat( "\u{2028}", 85 ) ) );
		// Quotes and backslashes are escaped (two bytes each): 128 of them = 256 bytes, fits.
		$this->assertTrue( Playback_Token::is_valid_viewer_id( str_repeat( '"', 128 ) ) );
		$this->assertFalse( Playback_Token::is_valid_viewer_id( "\xff\xfe" ), 'invalid UTF-8' );
	}

	public function test_invalid_viewer_id_is_refused_not_dropped() {
		$this->expectException( \InvalidArgumentException::class );
		Playback_Token::mint( self::KEY_ID, self::SECRET, self::VIDEO, str_repeat( 'a', 129 ), 14400, null, null, self::NOW );
	}

	public function test_key_validation() {
		$this->assertTrue( Playback_Token::is_valid_key_id( 'psk_a1b2c3d4e5f6g7' ) );
		$this->assertFalse( Playback_Token::is_valid_key_id( 'ak_a1b2c3d4e5f6g7' ) );
		$this->assertFalse( Playback_Token::is_valid_key_id( 'psk_<script>' ) );
		$this->assertTrue( Playback_Token::is_valid_secret( self::SECRET ) );
		$this->assertFalse( Playback_Token::is_valid_secret( 'secret' ) );
	}
}
