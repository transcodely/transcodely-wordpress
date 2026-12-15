<?php
/**
 * REST routes under transcodely/v1.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * - GET  /videos?search=          picker (edit_posts)
 * - GET  /products?search=        WooCommerce product picker for `purchased` (edit_posts)
 * - POST /uploads                 create a browser-direct upload (upload_files)
 * - POST /uploads/{id}/complete   signal the upload finished (upload_files)
 * - POST /completion              lesson completion (logged in; body by Completion)
 *
 * Responses carry only video fields the editor needs; never the API key,
 * the signing secret, or raw upstream bodies.
 */
final class Rest {

	const NAMESPACE_V1     = 'transcodely/v1';
	const CACHE_TRANSIENT  = 'transcodely_videos_cache';
	const CACHE_SECONDS    = 60;
	const PICKER_MAX_PAGES = 3;
	const ID_REGEX         = 'vid_[A-Za-z0-9_-]{1,40}';
	const UPLOADS_PREFIX   = 'transcodely_uploads_';
	const REPLAY_PREFIX    = 'transcodely_upload_replay_';
	const CLIENT_KEY_REGEX = '/^[A-Za-z0-9_-]{16,64}$/';

	/**
	 * Hook into WordPress.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/videos',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'list_videos' ),
				'permission_callback' => array( __CLASS__, 'can_edit_posts' ),
				'args'                => array(
					'search' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/products',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'list_products' ),
				'permission_callback' => array( __CLASS__, 'can_edit_posts' ),
				'args'                => array(
					'search' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/uploads',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_upload' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
				'args'                => array(
					'filename'        => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_file_name',
					),
					'content_type'    => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'size_bytes'      => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
						'maximum'  => Api_Client::MAX_UPLOAD_BYTES,
					),
					'title'           => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'visibility'      => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array( '', 'public', 'unlisted', 'private' ),
					),
					'idempotency_key' => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => array( __CLASS__, 'valid_client_key' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/uploads/(?P<id>' . self::ID_REGEX . ')/complete',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'complete_upload' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/completion',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'completion' ),
				'permission_callback' => 'is_user_logged_in',
			)
		);
	}

	/**
	 * Permission: edit_posts.
	 *
	 * @return bool
	 */
	public static function can_edit_posts() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Permission: upload_files.
	 *
	 * @return bool
	 */
	public static function can_upload() {
		return current_user_can( 'upload_files' );
	}

	/**
	 * Most products the picker returns.
	 */
	const PRODUCTS_LIMIT = 20;

	/**
	 * GET /products — WooCommerce products (and variations) for the `purchased` picker:
	 * an exact id, a name / SKU search through WooCommerce's own product search, or the
	 * newest published products. Only id, name, type and status leave the server.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function list_products( \WP_REST_Request $request ) {
		if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'wc_get_products' ) || ! class_exists( 'WC_Data_Store' ) ) {
			return new \WP_REST_Response(
				array(
					'woocommerce' => false,
					'products'    => array(),
				),
				200
			);
		}
		$search = trim( (string) $request->get_param( 'search' ) );
		if ( 1 === preg_match( '/^[0-9]{1,19}$/', $search ) ) {
			$ids = array( (int) $search );
		} elseif ( '' !== $search ) {
			$ids = \WC_Data_Store::load( 'product' )->search_products( $search, '', true, false, self::PRODUCTS_LIMIT );
		} else {
			$ids = wc_get_products(
				array(
					'status'  => 'publish',
					'limit'   => self::PRODUCTS_LIMIT,
					'orderby' => 'date',
					'order'   => 'DESC',
					'return'  => 'ids',
				)
			);
		}
		$products = array();
		foreach ( array_slice( array_filter( array_map( 'intval', (array) $ids ) ), 0, self::PRODUCTS_LIMIT ) as $id ) {
			$product = wc_get_product( $id );
			// Drafts and pending products stay hidden from contributors; private ones need WooCommerce's cap.
			$status = $product ? (string) $product->get_status() : '';
			if ( 'publish' !== $status && ! ( 'private' === $status && current_user_can( 'read_private_products' ) ) ) {
				continue;
			}
			$products[] = array(
				'id'     => (int) $product->get_id(),
				'name'   => wp_strip_all_tags( (string) $product->get_name() ),
				'type'   => (string) $product->get_type(),
				'status' => $status,
			);
		}
		return new \WP_REST_Response(
			array(
				'woocommerce' => true,
				'products'    => $products,
			),
			200
		);
	}

	/**
	 * GET /videos — the app's videos, filtered by title or id.
	 *
	 * The API has no title search, so the first few pages are fetched, cached
	 * briefly, and filtered here.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function list_videos( \WP_REST_Request $request ) {
		$search = strtolower( trim( (string) $request->get_param( 'search' ) ) );

		$cached = get_transient( self::CACHE_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['videos'] ) ) {
			$videos    = $cached['videos'];
			$truncated = ! empty( $cached['truncated'] );
		} else {
			$client = Api_Client::from_settings();
			$videos = array();
			$token  = null;
			try {
				for ( $page = 0; $page < self::PICKER_MAX_PAGES; $page++ ) {
					$response = $client->list_videos( 100, $token );
					foreach ( $response['videos'] as $video ) {
						if ( is_array( $video ) ) {
							$summary = self::summarize_video( $video );
							if ( null !== $summary ) {
								$videos[] = $summary;
							}
						}
					}
					$token = isset( $response['next_page_token'] ) ? (string) $response['next_page_token'] : '';
					if ( '' === $token ) {
						break;
					}
				}
			} catch ( Api_Error $e ) {
				return $e->to_wp_error();
			}
			$truncated = '' !== (string) $token;
			set_transient(
				self::CACHE_TRANSIENT,
				array(
					'videos'    => $videos,
					'truncated' => $truncated,
				),
				self::CACHE_SECONDS
			);
		}

		if ( '' !== $search ) {
			$videos = array_values(
				array_filter(
					$videos,
					static function ( $video ) use ( $search ) {
						return false !== strpos( strtolower( $video['title'] ), $search ) || false !== strpos( strtolower( $video['id'] ), $search );
					}
				)
			);
		}

		return new \WP_REST_Response(
			array(
				'videos'    => $videos,
				'truncated' => $truncated,
			),
			200
		);
	}

	/**
	 * Keep only the fields the picker shows.
	 *
	 * @param array $video API video.
	 * @return array|null
	 */
	public static function summarize_video( array $video ) {
		$id = isset( $video['id'] ) ? (string) $video['id'] : '';
		if ( 1 !== preg_match( '/^' . self::ID_REGEX . '$/', $id ) ) {
			return null;
		}
		$poster = isset( $video['poster_url'] ) ? esc_url_raw( (string) $video['poster_url'], array( 'https' ) ) : '';
		return array(
			'id'               => $id,
			'title'            => isset( $video['title'] ) ? sanitize_text_field( (string) $video['title'] ) : '',
			'status'           => isset( $video['status'] ) ? sanitize_key( (string) $video['status'] ) : '',
			'visibility'       => isset( $video['visibility'] ) ? sanitize_key( (string) $video['visibility'] ) : '',
			'poster_url'       => $poster,
			'duration_seconds' => isset( $video['duration_seconds'] ) && is_numeric( $video['duration_seconds'] ) ? (float) $video['duration_seconds'] : null,
		);
	}

	/**
	 * Validate the browser's idempotency key: empty, or 16 to 64 URL-safe characters.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function valid_client_key( $value ) {
		return is_string( $value ) && ( '' === $value || 1 === preg_match( self::CLIENT_KEY_REGEX, $value ) );
	}

	/**
	 * The Idempotency-Key sent to the API for one user's upload attempt.
	 *
	 * It is bound to the WordPress user with the site's secret salt, so a browser key copied
	 * from another user never matches that user's upload (and its upload address).
	 *
	 * @param int    $user_id    User id.
	 * @param string $client_key The browser's key for this attempt.
	 * @return string `wpup_` + 40 hex characters.
	 */
	public static function upload_idempotency_key( $user_id, $client_key ) {
		return self::compute_upload_idempotency_key( $user_id, $client_key, Viewer::salt() );
	}

	/**
	 * The upload Idempotency-Key for a given salt. The HMAC message starts with `upload|` so it
	 * can never equal the viewer-id HMAC, which uses the same salt.
	 *
	 * @param int    $user_id    User id.
	 * @param string $client_key The browser's key.
	 * @param string $salt       Site salt.
	 * @return string `wpup_` + 40 hex characters.
	 */
	public static function compute_upload_idempotency_key( $user_id, $client_key, $salt ) {
		return 'wpup_' . substr( hash_hmac( 'sha256', 'upload|' . (int) $user_id . '|' . (string) $client_key, (string) $salt ), 0, 40 );
	}

	/**
	 * POST /uploads — create the video and return the presigned PUT URL.
	 * The file itself goes from the browser to that URL, never through WordPress.
	 *
	 * Retries are safe: the browser sends the same `idempotency_key` for every try of one
	 * upload, the answer is kept briefly for this user, and the API gets an Idempotency-Key,
	 * so a lost answer never leaves a second video behind.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_upload( \WP_REST_Request $request ) {
		$filename     = (string) $request->get_param( 'filename' );
		$content_type = strtolower( (string) $request->get_param( 'content_type' ) );
		if ( '' === $filename ) {
			return new \WP_Error( 'transcodely_invalid_filename', __( 'The file needs a name.', 'transcodely-video' ), array( 'status' => 400 ) );
		}
		if ( 1 !== preg_match( '#^(video/[a-z0-9.+-]{1,50}|application/octet-stream)$#', $content_type ) ) {
			return new \WP_Error( 'transcodely_invalid_content_type', __( 'Only video files can be uploaded to Transcodely.', 'transcodely-video' ), array( 'status' => 400 ) );
		}
		$size_bytes = (int) $request->get_param( 'size_bytes' );
		$title      = (string) $request->get_param( 'title' );
		$visibility = (string) $request->get_param( 'visibility' );

		$user_id    = get_current_user_id();
		$client_key = (string) $request->get_param( 'idempotency_key' );
		if ( '' === $client_key ) {
			// An older editor script sends no key: one key per request still costs nothing.
			$client_key = wp_generate_uuid4();
		}
		$api_key     = self::upload_idempotency_key( $user_id, $client_key );
		$replay_name = self::REPLAY_PREFIX . substr( $api_key, 5 );
		$fingerprint = md5( (string) wp_json_encode( array( $filename, $content_type, $size_bytes, $title, $visibility ) ) );

		// The browser lost our answer and asks again: give back the same video.
		$replayed = get_transient( $replay_name );
		if ( is_array( $replayed ) && isset( $replayed['fingerprint'], $replayed['data'] ) && $fingerprint === $replayed['fingerprint'] && is_array( $replayed['data'] ) ) {
			self::remember_upload( $user_id, (string) $replayed['data']['video_id'] );
			return new \WP_REST_Response( $replayed['data'], 201 );
		}

		try {
			$response = Api_Client::from_settings()->create_upload( $filename, $content_type, $size_bytes, $title, $visibility, $api_key );
		} catch ( Api_Error $e ) {
			if ( $e->is_idempotent_replay() ) {
				// The API created the video on an earlier try but does not send its upload
				// address again, and this site never received it. The browser starts over.
				return new \WP_Error(
					'transcodely_upload_replay_lost',
					__( 'An earlier try of this upload did not finish. Start the upload again.', 'transcodely-video' ),
					array( 'status' => 409 )
				);
			}
			return $e->to_wp_error();
		}
		delete_transient( self::CACHE_TRANSIENT );

		$video_id   = (string) $response['video']['id'];
		$upload_url = esc_url_raw( (string) $response['upload_url'], array( 'https', 'http' ) );
		if ( 1 !== preg_match( '/^' . self::ID_REGEX . '$/', $video_id ) || '' === $upload_url ) {
			return ( new Api_Error( 'invalid_response', __( 'Transcodely sent an upload response the plugin could not read.', 'transcodely-video' ), 200 ) )->to_wp_error();
		}
		self::remember_upload( $user_id, $video_id );

		$expires_at = isset( $response['upload_expires_at'] ) ? sanitize_text_field( (string) $response['upload_expires_at'] ) : '';
		$data       = array(
			'video_id'          => $video_id,
			'upload_url'        => $upload_url,
			'upload_expires_at' => $expires_at,
			'content_type'      => $content_type,
		);
		set_transient(
			$replay_name,
			array(
				'fingerprint' => $fingerprint,
				'data'        => $data,
			),
			self::replay_ttl( $expires_at )
		);

		return new \WP_REST_Response( $data, 201 );
	}

	/**
	 * How long a create answer is kept for a retry: until shortly before its upload address
	 * expires, at most an hour.
	 *
	 * @param string $expires_at RFC 3339 expiry of the upload address, or ''.
	 * @return int Seconds.
	 */
	private static function replay_ttl( $expires_at ) {
		$expires = '' === $expires_at ? false : strtotime( $expires_at );
		if ( false === $expires ) {
			return 15 * MINUTE_IN_SECONDS;
		}
		return (int) max( MINUTE_IN_SECONDS, min( HOUR_IN_SECONDS, $expires - time() - MINUTE_IN_SECONDS ) );
	}

	/**
	 * POST /uploads/{id}/complete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function complete_upload( \WP_REST_Request $request ) {
		$id      = (string) $request->get_param( 'id' );
		$user_id = get_current_user_id();
		// Only uploads this user started through this site can be completed here.
		if ( ! in_array( $id, self::pending_uploads( $user_id ), true ) ) {
			return new \WP_Error( 'transcodely_unknown_upload', __( 'This upload was not started from this site, or it expired. Start the upload again.', 'transcodely-video' ), array( 'status' => 404 ) );
		}
		try {
			$video = Api_Client::from_settings()->complete_upload( $id );
		} catch ( Api_Error $e ) {
			return $e->to_wp_error();
		}
		self::forget_upload( $user_id, $id );
		delete_transient( self::CACHE_TRANSIENT );
		return new \WP_REST_Response(
			array(
				'video_id' => $id,
				'status'   => isset( $video['status'] ) ? sanitize_key( (string) $video['status'] ) : '',
			),
			200
		);
	}

	/**
	 * Upload ids a user created and has not completed yet.
	 *
	 * @param int $user_id User id.
	 * @return string[]
	 */
	private static function pending_uploads( $user_id ) {
		$ids = get_transient( self::UPLOADS_PREFIX . (int) $user_id );
		return is_array( $ids ) ? array_values( array_filter( $ids, 'is_string' ) ) : array();
	}

	/**
	 * Record an upload this user created (kept for a day; upload URLs expire sooner).
	 *
	 * @param int    $user_id  User id.
	 * @param string $video_id Video id.
	 */
	private static function remember_upload( $user_id, $video_id ) {
		// Read-modify-write on one transient: two uploads started by the same user at the same
		// moment can race and one id can be lost (rare); that upload's complete then returns 404
		// and the user uploads it again.
		$ids   = self::pending_uploads( $user_id );
		$ids[] = $video_id;
		set_transient( self::UPLOADS_PREFIX . (int) $user_id, array_slice( array_values( array_unique( $ids ) ), -50 ), DAY_IN_SECONDS );
	}

	/**
	 * Drop a completed upload.
	 *
	 * @param int    $user_id  User id.
	 * @param string $video_id Video id.
	 */
	private static function forget_upload( $user_id, $video_id ) {
		$ids = array_values( array_diff( self::pending_uploads( $user_id ), array( $video_id ) ) );
		if ( $ids ) {
			set_transient( self::UPLOADS_PREFIX . (int) $user_id, $ids, DAY_IN_SECONDS );
		} else {
			delete_transient( self::UPLOADS_PREFIX . (int) $user_id );
		}
	}

	/**
	 * POST /completion — delegated to Completion when that component is present.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function completion( \WP_REST_Request $request ) {
		$class = __NAMESPACE__ . '\\Completion';
		if ( class_exists( $class ) && is_callable( array( $class, 'handle_rest' ) ) ) {
			return call_user_func( array( $class, 'handle_rest' ), $request );
		}
		return new \WP_Error( 'transcodely_completion_unavailable', __( 'Lesson completion is not available.', 'transcodely-video' ), array( 'status' => 501 ) );
	}
}
