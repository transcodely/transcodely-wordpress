<?php
/**
 * Minimal Connect-RPC (JSON) client for the Transcodely API.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

// Api_Error messages are plain text that is always caught and escaped where it is shown
// (esc_html on admin pages, JSON in REST responses); escaping at throw time would double-escape.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

use Transcodely\WP\Http\Transport;
use Transcodely\WP\Http\Wp_Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calls `POST {base}/transcodely.v1.{Service}/{Method}` with a JSON body and
 * `Authorization: Bearer ak_…`. Returns decoded JSON, throws Api_Error.
 */
class Api_Client {

	const DEFAULT_BASE_URL = 'https://api.transcodely.com';
	const DEFAULT_TIMEOUT  = 15;
	const MAX_UPLOAD_BYTES = 5368709120;

	/**
	 * Transport.
	 *
	 * @var Transport
	 */
	private $transport;

	/**
	 * API key (`ak_…`).
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Base URL without trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Timeout in seconds.
	 *
	 * @var int
	 */
	private $timeout;

	/**
	 * Constructor.
	 *
	 * @param Transport $transport Transport.
	 * @param string    $api_key   API key; empty means "not configured" and no request is ever sent.
	 * @param string    $base_url  API base URL.
	 * @param int       $timeout   Timeout per request in seconds.
	 */
	public function __construct( Transport $transport, $api_key, $base_url = self::DEFAULT_BASE_URL, $timeout = self::DEFAULT_TIMEOUT ) {
		$this->transport = $transport;
		$this->api_key   = (string) $api_key;
		$this->base_url  = rtrim( '' === (string) $base_url ? self::DEFAULT_BASE_URL : (string) $base_url, '/' );
		$this->timeout   = max( 1, (int) $timeout );
	}

	/**
	 * Client built from the saved settings (WordPress only).
	 *
	 * @return self
	 */
	public static function from_settings() {
		return new self( new Wp_Transport(), Settings::api_key(), Settings::api_base_url() );
	}

	/**
	 * Whether a key is configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return '' !== $this->api_key;
	}

	/**
	 * Call one RPC.
	 *
	 * @param string $service Service name without package, e.g. `VideoService`.
	 * @param string $method  Method name, e.g. `List`.
	 * @param array  $payload Request message as an associative array (snake_case).
	 * @param string $idempotency_key Optional Idempotency-Key for a write ('' = none). A repeat of the
	 *                                same call with the same key never runs it twice upstream.
	 * @return array Decoded response message.
	 * @throws Api_Error On any failure.
	 */
	public function call( $service, $method, array $payload = array(), $idempotency_key = '' ) {
		if ( ! $this->is_configured() ) {
			throw new Api_Error( 'not_configured', __( 'Add your Transcodely API key on Settings > Transcodely first.', 'transcodely-video' ), 0 );
		}
		if ( 1 !== preg_match( '/^[A-Za-z]+$/', (string) $service ) || 1 !== preg_match( '/^[A-Za-z]+$/', (string) $method ) ) {
			throw new Api_Error( 'invalid_argument', __( 'Invalid API method.', 'transcodely-video' ), 0 );
		}

		$url     = $this->base_url . '/transcodely.v1.' . $service . '/' . $method;
		$headers = array(
			'Content-Type'             => 'application/json',
			'Accept'                   => 'application/json',
			'Authorization'            => 'Bearer ' . $this->api_key,
			'Connect-Protocol-Version' => '1',
			'User-Agent'               => 'transcodely-wordpress/' . ( defined( 'TRANSCODELY_VERSION' ) ? TRANSCODELY_VERSION : 'dev' ),
		);
		if ( '' !== (string) $idempotency_key ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{8,128}$/', (string) $idempotency_key ) ) {
				throw new Api_Error( 'invalid_argument', __( 'Invalid idempotency key.', 'transcodely-video' ), 0 );
			}
			$headers['Idempotency-Key'] = (string) $idempotency_key;
		}
		// An empty PHP array would encode as `[]`; a Connect message must be an object.
		$body = self::encode( empty( $payload ) ? new \stdClass() : $payload );

		$response = $this->transport->request( 'POST', $url, $headers, $body, $this->timeout );
		$status   = isset( $response['status'] ) ? (int) $response['status'] : 0;
		$raw      = isset( $response['body'] ) ? (string) $response['body'] : '';
		$decoded  = '' === $raw ? array() : json_decode( $raw, true );

		if ( $status < 200 || $status >= 300 ) {
			list( $code, $message ) = self::parse_error( $status, is_array( $decoded ) ? $decoded : array() );
			$detail                 = isset( $response['headers']['error-code'] ) && is_string( $response['headers']['error-code'] ) ? $response['headers']['error-code'] : '';
			$replay                 = isset( $response['headers']['idempotent-replay'] ) && '1' === $response['headers']['idempotent-replay'];
			throw new Api_Error( $code, $message, $status, $detail, $replay );
		}
		if ( ! is_array( $decoded ) ) {
			throw new Api_Error( 'invalid_response', __( 'Transcodely sent a response the plugin could not read.', 'transcodely-video' ), $status );
		}
		return $decoded;
	}

	/**
	 * VideoService/List.
	 *
	 * @param int         $page_size  1..100.
	 * @param string|null $page_token Page token from a previous call.
	 * @return array{videos:array,next_page_token?:string,total_count?:int}
	 */
	public function list_videos( $page_size = 20, $page_token = null ) {
		$payload = array( 'page_size' => min( 100, max( 1, (int) $page_size ) ) );
		if ( null !== $page_token && '' !== $page_token ) {
			$payload['page_token'] = (string) $page_token;
		}
		$response = $this->call( 'VideoService', 'List', $payload );
		if ( ! isset( $response['videos'] ) || ! is_array( $response['videos'] ) ) {
			$response['videos'] = array();
		}
		return $response;
	}

	/**
	 * VideoService/Get.
	 *
	 * @param string $video_id Video id.
	 * @return array The video.
	 */
	public function get_video( $video_id ) {
		$response = $this->call( 'VideoService', 'Get', array( 'id' => (string) $video_id ) );
		return isset( $response['video'] ) && is_array( $response['video'] ) ? $response['video'] : array();
	}

	/**
	 * VideoService/CreateUpload.
	 *
	 * @param string      $filename     File name.
	 * @param string      $content_type MIME type.
	 * @param int         $size_bytes   Size in bytes (<= 5 GiB).
	 * @param string|null $title        Optional title.
	 * @param string|null $visibility   Optional `public`, `unlisted` or `private`.
	 * @param string|null $idempotency_key Optional Idempotency-Key: a retry with the same key and the
	 *                                     same details never creates a second video.
	 * @return array{video:array,upload_url:string,upload_expires_at?:string}
	 * @throws Api_Error On failure.
	 */
	public function create_upload( $filename, $content_type, $size_bytes, $title = null, $visibility = null, $idempotency_key = null ) {
		$payload = array(
			'filename'     => (string) $filename,
			'content_type' => (string) $content_type,
			'size_bytes'   => (int) $size_bytes,
		);
		if ( null !== $title && '' !== $title ) {
			$payload['title'] = (string) $title;
		}
		if ( null !== $visibility && '' !== $visibility ) {
			$payload['visibility'] = (string) $visibility;
		}
		$response = $this->call( 'VideoService', 'CreateUpload', $payload, (string) $idempotency_key );
		if ( empty( $response['upload_url'] ) || empty( $response['video']['id'] ) ) {
			throw new Api_Error( 'invalid_response', __( 'Transcodely did not return an upload address.', 'transcodely-video' ), 200 );
		}
		return $response;
	}

	/**
	 * VideoService/CompleteUpload.
	 *
	 * @param string $video_id Video id.
	 * @return array The video.
	 */
	public function complete_upload( $video_id ) {
		$response = $this->call( 'VideoService', 'CompleteUpload', array( 'id' => (string) $video_id ) );
		return isset( $response['video'] ) && is_array( $response['video'] ) ? $response['video'] : array();
	}

	/**
	 * Code and message for a non-2xx response, without keeping the raw body.
	 *
	 * Connect errors are `{"code":"not_found","message":"…"}`; a Stripe-style
	 * `{"error":{"code":…,"message":…}}` is accepted too.
	 *
	 * @param int   $status  HTTP status.
	 * @param array $decoded Decoded body, or empty.
	 * @return array{0:string,1:string} Code and message.
	 */
	private static function parse_error( $status, array $decoded ) {
		$source = $decoded;
		if ( isset( $decoded['error'] ) && is_array( $decoded['error'] ) ) {
			$source = $decoded['error'];
		}
		$code    = isset( $source['code'] ) && is_string( $source['code'] ) ? $source['code'] : '';
		$message = isset( $source['message'] ) && is_string( $source['message'] ) ? $source['message'] : '';

		if ( 1 !== preg_match( '/^[a-z0-9_]{1,64}$/', $code ) ) {
			$code = self::code_for_status( $status );
		}
		if ( '' === $message ) {
			$message = 401 === $status
				? __( 'Transcodely rejected the API key. Check it on Settings > Transcodely.', 'transcodely-video' )
				/* translators: %d: HTTP status code. */
				: sprintf( __( 'Transcodely returned HTTP %d.', 'transcodely-video' ), (int) $status );
		}
		// Keep messages short and single-line; never echo arbitrary upstream payloads.
		$message = trim( preg_replace( '/\s+/', ' ', $message ) );
		if ( strlen( $message ) > 300 ) {
			$message = substr( $message, 0, 297 ) . '...';
		}
		return array( $code, $message );
	}

	/**
	 * Connect code for an HTTP status (used when the body has none).
	 *
	 * @param int $status HTTP status.
	 * @return string
	 */
	private static function code_for_status( $status ) {
		$map = array(
			400 => 'invalid_argument',
			401 => 'unauthenticated',
			403 => 'permission_denied',
			404 => 'not_found',
			408 => 'deadline_exceeded',
			409 => 'already_exists',
			412 => 'failed_precondition',
			429 => 'resource_exhausted',
			500 => 'internal',
			501 => 'unimplemented',
			503 => 'unavailable',
			504 => 'deadline_exceeded',
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : 'unknown';
	}

	/**
	 * JSON-encode a request body.
	 *
	 * @param mixed $data Data.
	 * @return string
	 */
	private static function encode( $data ) {
		if ( function_exists( 'wp_json_encode' ) ) {
			return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure-PHP fallback for unit tests without WordPress.
		return (string) json_encode( $data, JSON_UNESCAPED_SLASHES );
	}
}
