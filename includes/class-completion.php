<?php
/**
 * Lesson completion: the browser says "the student finished video X on lesson Y";
 * this class checks that claim against the API and only then tells the LMS.
 *
 * Trusts nothing from the browser except (video_id, post_id). In order:
 * 1. the user is logged in;
 * 2. the post exists, is published, and has no post password;
 * 3. the post's content embeds that video: a `transcodely/video` block or a
 *    `[transcodely id=…]` shortcode, in the post itself or in a published synced pattern
 *    (`wp:block` with `ref`) one level deep;
 * 4. an LMS adapter owns the post (resolved like Access does, `transcodely_lms_adapter`
 *    filter included) and the user has access to the lesson (enrolled);
 * 5. the user passes the matched embed's own access rule (Access::check, as the renderer),
 *    including `purchased` (WooCommerce) and `member` (MemberPress) with the embed's own
 *    product / membership ids;
 * 6. if the LMS already has it complete: done (idempotent, no API call);
 * 7. GetViewerProgress for (video, this user's viewer id) says completed AND its
 *    percent_played reaches the embed's own threshold (`complete_at` / `completeAt`,
 *    default 0.9, clamped 0.1-1.0). The API's `completed` alone is not enough: it uses
 *    whatever `complete_at` the player URL carried, which the viewer controls;
 * 8. the `transcodely_completion_verified` filter may veto (it can never grant:
 *    it only runs after the checks above passed);
 * 9. adapter->mark_complete.
 * API failures return a retryable 503 error and never mark anything.
 *
 * Note: progress is per (video, viewer), not per post, so playing the same video on any
 * page counts toward every lesson that embeds it.
 *
 * Response body: { "completed": bool, "marked": bool, "reason": "<code>" }.
 * Reasons: marked, already_complete, not_completed, below_threshold, no_progress,
 * video_not_in_post, post_not_found, password_protected, not_a_lesson, no_access, vetoed,
 * lms_refused.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

use Transcodely\WP\Contract\Viewer_Progress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verified lesson completion.
 */
class Completion {

	const VIDEO_ID_PATTERN  = '/^vid_[A-Za-z0-9_-]{1,40}$/';
	const DEFAULT_THRESHOLD = 0.9;
	const MIN_THRESHOLD     = 0.1;
	const MAX_THRESHOLD     = 1.0;

	/**
	 * Function( int $user_id ): string — viewer id (DESIGN.md security rule 4).
	 *
	 * @var callable
	 */
	private $viewer_id;

	/**
	 * Function( string $video_id, string $viewer_id ): Viewer_Progress|\WP_Error.
	 *
	 * @var callable
	 */
	private $fetch_progress;

	/**
	 * Replaceable lookups, see with_lookups().
	 *
	 * @var array<string,callable>
	 */
	private $lookups;

	/**
	 * Constructor.
	 *
	 * @param callable $viewer_id      Function( int $user_id ): string.
	 * @param callable $fetch_progress Function( string $video_id, string $viewer_id ): Viewer_Progress|\WP_Error.
	 *                                 Usually: fn( $v, $w ) => Viewer_Progress::fetch( $connect_call, $v, $w ).
	 */
	public function __construct( callable $viewer_id, callable $fetch_progress ) {
		$this->viewer_id      = $viewer_id;
		$this->fetch_progress = $fetch_progress;
		$this->lookups        = array(
			'adapter_for_post' => array( Access::class, 'adapter_for_post' ),
			'post_lookup'      => array( self::class, 'published_post' ),
			'pattern_content'  => array( self::class, 'published_pattern_content' ),
			'embed_access'     => array( self::class, 'embed_allows' ),
			'current_user'     => 'get_current_user_id',
		);
	}

	/**
	 * A copy with some lookups replaced. Keys:
	 * - adapter_for_post: function( int $post_id ): ?object (user_has_access, is_complete, mark_complete);
	 * - post_lookup:      function( int $post_id ): ?array{content:string,password:string} (published only);
	 * - pattern_content:  function( int $ref ): ?string (published wp_block only);
	 * - embed_access:     function( array $embed, int $user_id, int $post_id ): bool;
	 * - current_user:     function(): int.
	 *
	 * @param array<string,callable> $overrides Lookups to replace.
	 * @return Completion
	 */
	public function with_lookups( array $overrides ): Completion {
		$copy = clone $this;
		foreach ( $overrides as $name => $callable ) {
			if ( isset( $copy->lookups[ $name ] ) && is_callable( $callable ) ) {
				$copy->lookups[ $name ] = $callable;
			}
		}
		return $copy;
	}

	/**
	 * Call one lookup.
	 *
	 * @param string $name    Lookup name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function lookup( string $name, ...$args ) {
		return call_user_func_array( $this->lookups[ $name ], $args );
	}

	/**
	 * Instance used by the static REST entry point; null = build from the plugin's settings.
	 *
	 * @var Completion|null
	 */
	private static $instance = null;

	/**
	 * Replace the instance used by handle_rest() (tests), or null to rebuild from settings.
	 *
	 * @param Completion|null $instance Instance.
	 * @return void
	 */
	public static function use_instance( ?Completion $instance ): void {
		self::$instance = $instance;
	}

	/**
	 * The instance wired to the plugin: Viewer::id_for_user and Api_Client::from_settings.
	 *
	 * @return Completion
	 */
	public static function instance(): Completion {
		if ( null === self::$instance ) {
			self::$instance = self::with_connect_call(
				array( Viewer::class, 'id_for_user' ),
				array( self::class, 'connect_call' )
			);
		}
		return self::$instance;
	}

	/**
	 * Build an instance from a Connect-JSON caller (see Contract\Viewer_Progress).
	 *
	 * @param callable $viewer_id    Function( int $user_id ): string.
	 * @param callable $connect_call Function( string $rpc_path, array $body ): array|\WP_Error.
	 * @return Completion
	 */
	public static function with_connect_call( callable $viewer_id, callable $connect_call ): Completion {
		return new self(
			$viewer_id,
			static function ( $video_id, $viewer ) use ( $connect_call ) {
				return Viewer_Progress::fetch( $connect_call, $video_id, $viewer );
			}
		);
	}

	/**
	 * Connect-JSON caller over the plugin's Api_Client: `transcodely.v1.Service/Method` + body.
	 * Api_Error becomes a WP_Error carrying the API's error code.
	 *
	 * @param string $rpc_path Fully qualified path.
	 * @param array  $body     Request message.
	 * @return array|\WP_Error
	 */
	public static function connect_call( string $rpc_path, array $body ) {
		if ( ! preg_match( '#^transcodely\.v1\.([A-Za-z]+)/([A-Za-z]+)$#', $rpc_path, $m ) ) {
			return new \WP_Error( 'invalid_argument', 'Invalid RPC path.' );
		}
		try {
			return Api_Client::from_settings()->call( $m[1], $m[2], $body );
		} catch ( Api_Error $e ) {
			return new \WP_Error( $e->get_error_code(), $e->getMessage() );
		}
	}

	/**
	 * REST handler for POST /transcodely/v1/completion { video_id, post_id } (static entry point
	 * called by Rest::completion).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_rest( \WP_REST_Request $request ) {
		return self::instance()->respond( $request );
	}

	/**
	 * The REST answer for one request. The route's permission_callback (is_user_logged_in) and
	 * the REST nonce are checked by WordPress before this runs; the login check is repeated here.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function respond( \WP_REST_Request $request ) {
		$video_id = $request->get_param( 'video_id' );
		$post_id  = $request->get_param( 'post_id' );

		$video_id = is_string( $video_id ) ? trim( $video_id ) : '';
		$post_id  = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( ! preg_match( self::VIDEO_ID_PATTERN, $video_id ) || $post_id <= 0 ) {
			return new \WP_Error( 'transcodely_invalid_request', 'video_id and post_id are required.', array( 'status' => 400 ) );
		}

		$result = $this->decide( (int) $this->lookup( 'current_user' ), $video_id, $post_id );
		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * The decision, without HTTP.
	 *
	 * @param int    $user_id  User id (0 = logged out).
	 * @param string $video_id Video id.
	 * @param int    $post_id  Post id.
	 * @return array|\WP_Error { completed: bool, marked: bool, reason: string } or an error.
	 */
	public function decide( int $user_id, string $video_id, int $post_id ) {
		if ( $user_id <= 0 ) {
			return new \WP_Error( 'transcodely_not_logged_in', 'Log in to record progress.', array( 'status' => 401 ) );
		}
		if ( ! preg_match( self::VIDEO_ID_PATTERN, $video_id ) || $post_id <= 0 ) {
			return new \WP_Error( 'transcodely_invalid_request', 'video_id and post_id are required.', array( 'status' => 400 ) );
		}

		$post = $this->lookup( 'post_lookup', $post_id );
		if ( ! is_array( $post ) || ! isset( $post['content'] ) || ! is_string( $post['content'] ) ) {
			return self::result( false, false, 'post_not_found' );
		}
		if ( isset( $post['password'] ) && '' !== (string) $post['password'] ) {
			return self::result( false, false, 'password_protected' );
		}

		$embeds = array();
		foreach ( self::embeds( $post['content'], $this->lookups['pattern_content'] ) as $embed ) {
			if ( $embed['video_id'] === $video_id ) {
				$embeds[] = $embed;
			}
		}
		if ( empty( $embeds ) ) {
			return self::result( false, false, 'video_not_in_post' );
		}

		$adapter = $this->lookup( 'adapter_for_post', $post_id );
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'user_has_access' ) || ! method_exists( $adapter, 'is_complete' ) || ! method_exists( $adapter, 'mark_complete' ) ) {
			return self::result( false, false, 'not_a_lesson' );
		}
		if ( ! $adapter->user_has_access( $user_id, $post_id ) ) {
			return self::result( false, false, 'no_access' );
		}

		// The strictest threshold among the embeds of this video the user may watch.
		$threshold = null;
		foreach ( $embeds as $embed ) {
			if ( $this->lookup( 'embed_access', $embed, $user_id, $post_id ) ) {
				$threshold = null === $threshold ? $embed['complete_at'] : max( $threshold, $embed['complete_at'] );
			}
		}
		if ( null === $threshold ) {
			return self::result( false, false, 'no_access' );
		}

		if ( $adapter->is_complete( $user_id, $post_id ) ) {
			return self::result( true, false, 'already_complete' );
		}

		$viewer   = (string) call_user_func( $this->viewer_id, $user_id );
		$progress = call_user_func( $this->fetch_progress, $video_id, $viewer );
		if ( ! $progress instanceof Viewer_Progress ) {
			return new \WP_Error(
				'transcodely_progress_unavailable',
				'Could not confirm progress with Transcodely. Try again shortly.',
				array(
					'status'    => 503,
					'retryable' => true,
				)
			);
		}
		if ( ! $progress->found ) {
			return self::result( false, false, 'no_progress' );
		}
		if ( true !== $progress->completed ) {
			return self::result( false, false, 'not_completed' );
		}
		if ( $progress->percent_played + 1e-9 < $threshold ) {
			return self::result( false, false, 'below_threshold' );
		}

		/**
		 * Last chance to refuse a verified completion (for example: also require a quiz).
		 * Runs only after every check passed, so it can veto but never grant.
		 *
		 * @param bool            $verified Always true here.
		 * @param int             $user_id  User id.
		 * @param int             $post_id  Lesson id.
		 * @param string          $video_id Video id.
		 * @param Viewer_Progress $progress API record.
		 */
		if ( function_exists( 'apply_filters' ) && ! apply_filters( 'transcodely_completion_verified', true, $user_id, $post_id, $video_id, $progress ) ) {
			return self::result( true, false, 'vetoed' );
		}

		if ( ! $adapter->mark_complete( $user_id, $post_id ) ) {
			return self::result( true, false, 'lms_refused' );
		}
		return self::result( true, true, 'marked' );
	}

	/**
	 * Body shape.
	 *
	 * @param bool   $completed Video completed per the API (or LMS already complete).
	 * @param bool   $marked    This call recorded the lesson complete.
	 * @param string $reason    Lowercase reason code.
	 * @return array
	 */
	private static function result( bool $completed, bool $marked, string $reason ): array {
		return array(
			'completed' => $completed,
			'marked'    => $marked,
			'reason'    => $reason,
		);
	}

	/**
	 * An embed's completion threshold: default 0.9, clamped to 0.1-1.0.
	 *
	 * @param mixed $value Attribute value.
	 * @return float
	 */
	public static function threshold( $value ): float {
		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_THRESHOLD;
		}
		return (float) max( self::MIN_THRESHOLD, min( self::MAX_THRESHOLD, (float) $value ) );
	}

	/**
	 * A published, non-trashed post: its content and password.
	 *
	 * @param int $post_id Post id.
	 * @return array{content:string,password:string}|null
	 */
	public static function published_post( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return null;
		}
		return array(
			'content'  => (string) $post->post_content,
			'password' => (string) $post->post_password,
		);
	}

	/**
	 * Content of a published synced pattern (wp_block), or null.
	 *
	 * @param int $ref Pattern post id.
	 * @return string|null
	 */
	public static function published_pattern_content( int $ref ): ?string {
		// Same rule as the renderer's token check: one definition of "a pattern that counts".
		return Embed_Renderer::published_pattern_content( $ref );
	}

	/**
	 * The renderer's access rule for one embed (Access::check must say allow).
	 *
	 * @param array $embed   Embed (access, capability, products, memberships).
	 * @param int   $user_id User id.
	 * @param int   $post_id Post id.
	 * @return bool
	 */
	public static function embed_allows( array $embed, int $user_id, int $post_id ): bool {
		return Access::ALLOW === Access::check(
			$embed['access'],
			$embed['capability'],
			$user_id,
			$post_id,
			array(
				'products'    => isset( $embed['products'] ) ? $embed['products'] : array(),
				'memberships' => isset( $embed['memberships'] ) ? $embed['memberships'] : array(),
			)
		);
	}

	/**
	 * Transcodely embeds in post content: `transcodely/video` blocks and `[transcodely]`
	 * shortcodes, plus those inside synced patterns (`wp:block` with `ref`) one level deep.
	 * Escaped shortcodes (`[[transcodely …]]`) are not embeds. Invalid video ids are dropped.
	 *
	 * @param string        $content         Raw post_content.
	 * @param callable|null $pattern_content Function( int $ref ): ?string; null = do not follow patterns.
	 * @return array<int,array{video_id:string,access:string,capability:string,products:int[],memberships:int[],complete_at:float}>
	 */
	public static function embeds( string $content, ?callable $pattern_content = null ): array {
		$found = self::direct_embeds( $content );
		if ( null !== $pattern_content && preg_match_all( '#<!--\s+wp:(?:core/)?block\s+(\{.*?\})\s+/?-->#s', $content, $m ) ) {
			$seen = array();
			foreach ( $m[1] as $json ) {
				$attrs = json_decode( $json, true );
				$ref   = is_array( $attrs ) && isset( $attrs['ref'] ) && is_numeric( $attrs['ref'] ) ? (int) $attrs['ref'] : 0;
				if ( $ref <= 0 || isset( $seen[ $ref ] ) ) {
					continue;
				}
				$seen[ $ref ] = true;
				$inner        = call_user_func( $pattern_content, $ref );
				if ( is_string( $inner ) ) {
					$found = array_merge( $found, self::direct_embeds( $inner ) );
				}
			}
		}
		return $found;
	}

	/**
	 * Embeds written directly in this content (no pattern following).
	 *
	 * @param string $content Content.
	 * @return array<int,array{video_id:string,access:string,capability:string,products:int[],memberships:int[],complete_at:float}>
	 */
	private static function direct_embeds( string $content ): array {
		$out = array();

		// Block comments: <!-- wp:transcodely/video {"videoId":"vid_…",…} /--> (or with a closer).
		if ( preg_match_all( '#<!--\s+wp:transcodely/video\s+(\{.*?\})\s+/?-->#s', $content, $m ) ) {
			foreach ( $m[1] as $json ) {
				$attrs = json_decode( $json, true );
				if ( is_array( $attrs ) ) {
					$out[] = self::embed( $attrs, 'videoId', 'completeAt' );
				}
			}
		}

		// Shortcodes with attributes in double, single or no quotes. Other tags that merely start
		// with the same name, and escaped (doubled-bracket) shortcodes, do not count.
		if ( preg_match_all( '/(\[?)\[transcodely(?=[\s\]\/])([^\]]*)\]/', $content, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $match ) {
				if ( '[' === $match[1] ) {
					continue;
				}
				$attrs = array();
				if ( preg_match_all( '/(?:^|\s)([A-Za-z_]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]\/]+))/', $match[2], $pairs, PREG_SET_ORDER ) ) {
					foreach ( $pairs as $pair ) {
						$value = '';
						foreach ( array( 2, 3, 4 ) as $i ) {
							if ( isset( $pair[ $i ] ) && '' !== $pair[ $i ] ) {
								$value = $pair[ $i ];
								break;
							}
						}
						$attrs[ strtolower( $pair[1] ) ] = $value;
					}
				}
				$out[] = self::embed( $attrs, 'id', 'complete_at' );
			}
		}

		return array_values(
			array_filter(
				$out,
				static function ( $embed ) {
					return (bool) preg_match( self::VIDEO_ID_PATTERN, $embed['video_id'] );
				}
			)
		);
	}

	/**
	 * Normalise one embed's attributes.
	 *
	 * @param array  $attrs     Raw attributes.
	 * @param string $id_key    Video id attribute name.
	 * @param string $complete_key Threshold attribute name.
	 * @return array{video_id:string,access:string,capability:string,products:int[],memberships:int[],complete_at:float}
	 */
	private static function embed( array $attrs, string $id_key, string $complete_key ): array {
		return array(
			'video_id'    => isset( $attrs[ $id_key ] ) && is_string( $attrs[ $id_key ] ) ? trim( $attrs[ $id_key ] ) : '',
			'access'      => isset( $attrs['access'] ) && is_string( $attrs['access'] ) ? $attrs['access'] : 'auto',
			'capability'  => isset( $attrs['capability'] ) && is_string( $attrs['capability'] ) ? $attrs['capability'] : '',
			'products'    => Access::parse_ids( isset( $attrs['products'] ) ? $attrs['products'] : array() ),
			'memberships' => Access::parse_ids( isset( $attrs['memberships'] ) ? $attrs['memberships'] : array() ),
			'complete_at' => self::threshold( isset( $attrs[ $complete_key ] ) ? $attrs[ $complete_key ] : null ),
		);
	}

	/**
	 * Video ids embedded in post content (no pattern following).
	 *
	 * @param string $content Raw post_content.
	 * @return string[]
	 */
	public static function embedded_video_ids( string $content ): array {
		return array_values( array_unique( array_column( self::direct_embeds( $content ), 'video_id' ) ) );
	}

	/**
	 * Whether the content embeds this video (no pattern following).
	 *
	 * @param string $content  Raw post_content.
	 * @param string $video_id Video id.
	 * @return bool
	 */
	public static function post_embeds_video( string $content, string $video_id ): bool {
		return in_array( $video_id, self::embedded_video_ids( $content ), true );
	}
}
