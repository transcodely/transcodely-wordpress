<?php
/**
 * CONTRACT FILE (the player contract): one viewer's progress on one video,
 * read with `VideoService/GetViewerProgress`. Everything that depends on the RPC path,
 * the request field names and the response shape lives here and nowhere else.
 *
 * The Connect-JSON call itself is injected: a callable
 *   function ( string $rpc_path, array $body ): array|\WP_Error
 * returning the decoded JSON body on success, or a WP_Error whose code is the API's
 * error code (`not_found`, `unauthenticated`, ...) on failure. It may also throw; a
 * throwable is treated as a failed call.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Contract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GetViewerProgress call and its parsed record (CONTRACT).
 */
final class Viewer_Progress {

	// CONTRACT-ASSUMPTION: RPC path `transcodely.v1.VideoService/GetViewerProgress`.
	const RPC = 'transcodely.v1.VideoService/GetViewerProgress';

	/**
	 * Whether the API has a progress record at all (false on `not_found`).
	 *
	 * @var bool
	 */
	public $found;

	/**
	 * Whether the viewer crossed the completion threshold. Once true it stays true.
	 *
	 * @var bool
	 */
	public $completed;

	/**
	 * Played share 0..1.
	 *
	 * @var float
	 */
	public $percent_played;

	/**
	 * RFC 3339 completion time, or null.
	 *
	 * @var string|null
	 */
	public $completed_at;

	/**
	 * Constructor.
	 *
	 * @param bool        $found           Record exists.
	 * @param bool        $completed       Completed flag.
	 * @param float       $percent_played  Played share.
	 * @param string|null $completed_at    Completion time.
	 */
	public function __construct( bool $found, bool $completed, float $percent_played, ?string $completed_at ) {
		$this->found          = $found;
		$this->completed      = $completed;
		$this->percent_played = $percent_played;
		$this->completed_at   = $completed_at;
	}

	/**
	 * Ask the API for (video, viewer) progress.
	 *
	 * @param callable $call      Connect-JSON caller, see the file header.
	 * @param string   $video_id  `vid_…`.
	 * @param string   $viewer_id Viewer id as put in the playback token's `sub`.
	 * @return Viewer_Progress|\WP_Error Not-found is a Viewer_Progress with found = false; every
	 *                                   other failure is a WP_Error (retryable from the caller's view).
	 */
	public static function fetch( callable $call, string $video_id, string $viewer_id ) {
		$body = array(
			// CONTRACT-ASSUMPTION: request field `video_id` (snake_case).
			'video_id'  => $video_id,
			// CONTRACT-ASSUMPTION: request field `viewer_id`, the same string as the token's `sub` claim.
			'viewer_id' => $viewer_id,
		);
		try {
			$response = call_user_func( $call, self::RPC, $body );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'transcodely_api_error', 'Progress lookup failed.' );
		}
		if ( $response instanceof \WP_Error ) {
			// CONTRACT-ASSUMPTION: "no record yet" is the Connect error code `not_found`.
			if ( 'not_found' === $response->get_error_code() ) {
				return new self( false, false, 0.0, null );
			}
			return $response;
		}
		if ( ! is_array( $response ) ) {
			return new \WP_Error( 'transcodely_api_error', 'Unexpected progress response.' );
		}
		return self::from_response( $response, $video_id, $viewer_id );
	}

	/**
	 * Parse a decoded GetViewerProgress response.
	 *
	 * @param array  $response  Decoded JSON.
	 * @param string $video_id  Expected video id ('' = do not check).
	 * @param string $viewer_id Expected viewer id ('' = do not check).
	 * @return Viewer_Progress|\WP_Error
	 */
	public static function from_response( array $response, string $video_id = '', string $viewer_id = '' ) {
		// CONTRACT-ASSUMPTION: the record is wrapped in a `progress` object.
		if ( ! isset( $response['progress'] ) || ! is_array( $response['progress'] ) ) {
			return new \WP_Error( 'transcodely_api_error', 'Unexpected progress response.' );
		}
		$p = $response['progress'];

		// CONTRACT-ASSUMPTION: the record echoes `video_id` and `viewer_id`; a record for anyone
		// else is never accepted.
		if ( '' !== $video_id && isset( $p['video_id'] ) && $p['video_id'] !== $video_id ) {
			return new \WP_Error( 'transcodely_api_error', 'Progress record is for another video.' );
		}
		if ( '' !== $viewer_id && isset( $p['viewer_id'] ) && $p['viewer_id'] !== $viewer_id ) {
			return new \WP_Error( 'transcodely_api_error', 'Progress record is for another viewer.' );
		}

		// CONTRACT-ASSUMPTION: `completed` is a JSON boolean; only literal true counts.
		$completed = isset( $p['completed'] ) && true === $p['completed'];

		// CONTRACT-ASSUMPTION: `percent_played` is a number 0..1 (not 0..100). Renamed from
		// `percent_watched` before release (2026-11-29); the old name is
		// deliberately NOT read, so a response without `percent_played` counts as 0 (fails closed).
		$percent = 0.0;
		if ( isset( $p['percent_played'] ) && is_numeric( $p['percent_played'] ) ) {
			$percent = max( 0.0, min( 1.0, (float) $p['percent_played'] ) );
		}

		// CONTRACT-ASSUMPTION: `completed_at` is an RFC 3339 string or null/absent.
		$completed_at = null;
		if ( isset( $p['completed_at'] ) && is_string( $p['completed_at'] ) && '' !== $p['completed_at'] ) {
			$completed_at = $p['completed_at'];
		}

		return new self( true, $completed, $percent, $completed_at );
	}
}
