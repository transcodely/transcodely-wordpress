<?php
/**
 * Shared base class for integration tests.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Settings;

/**
 * Settings fixtures, a fake Transcodely API on pre_http_request, and secret-leak assertions.
 */
abstract class Test_Case extends \WP_UnitTestCase {

	const API_KEY   = 'ak_test_EXAMPLEnotARealKeyFixt01';
	const KEY_ID    = 'psk_a1b2c3d4e5f6g7';
	const SECRET    = 'pss_EXAMPLEnotARealSecretFixtureForTests00000001';
	const VIDEO_ID  = 'vid_a1b2c3d4e5f6g7';
	const PLAY_BASE = 'https://play.transcodely.com';

	/**
	 * Requests seen by the fake API.
	 *
	 * @var array[]
	 */
	protected $http_requests = array();

	/**
	 * Queued fake responses: array{status:int,body:string}.
	 *
	 * @var array[]
	 */
	protected $http_responses = array();

	public function set_up() {
		parent::set_up();
		$this->http_requests  = array();
		$this->http_responses = array();
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		parent::tear_down();
	}

	/**
	 * Save a complete configuration.
	 *
	 * @param array $overrides Option => value.
	 */
	protected function configure( array $overrides = array() ) {
		$values = array_merge(
			array(
				Settings::OPT_API_KEY     => self::API_KEY,
				Settings::OPT_KEY_ID      => self::KEY_ID,
				Settings::OPT_SECRET      => self::SECRET,
				Settings::OPT_TTL         => 14400,
				Settings::OPT_OVERLAY     => '0',
				Settings::OPT_OVERLAY_TPL => '{user_email}',
			),
			$overrides
		);
		foreach ( $values as $option => $value ) {
			if ( null === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
	}

	/**
	 * Queue one fake API response.
	 *
	 * @param int          $status  HTTP status.
	 * @param array|string $body    Body (arrays are JSON-encoded).
	 * @param array        $headers Response headers (lowercase names).
	 */
	protected function queue_response( $status, $body, array $headers = array() ) {
		$this->http_responses[] = array(
			'status'  => $status,
			'body'    => is_array( $body ) ? wp_json_encode( $body ) : $body,
			'headers' => $headers,
		);
	}

	/**
	 * Pre_http_request filter: answers every request from the queue.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return array
	 */
	public function fake_http( $pre, $args, $url ) {
		$this->http_requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		$next = array_shift( $this->http_responses );
		if ( null === $next ) {
			$next = array(
				'status' => 500,
				'body'   => '{"code":"internal","message":"no fake response queued"}',
			);
		}
		return array(
			'headers'  => isset( $next['headers'] ) ? $next['headers'] : array(),
			'body'     => $next['body'],
			'response' => array(
				'code'    => $next['status'],
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Assert that no 8-character run of the API key or the signing secret appears.
	 * (The settings page may show the last 4 characters as a hint, never more.)
	 *
	 * @param string $output Rendered HTML or JSON.
	 */
	protected function assertNoSecrets( $output ) {
		foreach ( array( self::API_KEY, self::SECRET ) as $secret ) {
			$length = strlen( $secret );
			for ( $i = 0; $i + 8 <= $length; $i++ ) {
				$chunk = substr( $secret, $i, 8 );
				$this->assertStringNotContainsString( $chunk, $output, 'secret fragment leaked: ' . $chunk );
			}
		}
	}

	/**
	 * Decode the claims of a ptk_ token.
	 *
	 * @param string $token Token.
	 * @return array
	 */
	protected function token_claims( $token ) {
		$parts = explode( '.', substr( $token, 4 ) );
		$this->assertCount( 3, $parts );
		$json = base64_decode( strtr( $parts[1], '-_', '+/' ) ); // phpcs:ignore
		return json_decode( $json, true );
	}

	/**
	 * Verify a token's signature with the test secret.
	 *
	 * @param string $token Token.
	 */
	protected function assertTokenSigned( $token ) {
		$this->assertStringStartsWith( 'ptk_', $token );
		$body  = substr( $token, 4 );
		$dot   = strrpos( $body, '.' );
		$input = substr( $body, 0, $dot );
		$sig   = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $input, self::SECRET, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore
		$this->assertSame( $sig, substr( $body, $dot + 1 ) );
	}

	/**
	 * The token in a rendered iframe src, or null.
	 *
	 * @param string $html HTML.
	 * @return string|null
	 */
	protected function token_in( $html ) {
		if ( preg_match( '/[?&](?:amp;|#038;)?token=([^&"\']+)/', $html, $m ) ) {
			return rawurldecode( $m[1] );
		}
		return null;
	}

	/**
	 * Make a post containing a shortcode and set it as the current post.
	 *
	 * @param string $content Content.
	 * @param string $type    Post type.
	 * @return int Post id.
	 */
	protected function make_current_post( $content = null, $type = 'post' ) {
		if ( null === $content ) {
			// Tokens are minted only in posts that really embed the video.
			$content = '[transcodely id="' . self::VIDEO_ID . '"]';
		}
		$post_id = self::factory()->post->create(
			array(
				'post_content' => $content,
				'post_type'    => $type,
				'post_status'  => 'publish',
			)
		);
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		return $post_id;
	}
}
