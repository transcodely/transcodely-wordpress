<?php
/**
 * The one HTML renderer behind the block and the shortcode.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

use Transcodely\WP\Contract\Player;
use Transcodely\WP\Contract\Playback_Token;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders an embed for the current visitor.
 */
final class Embed_Renderer {

	const VIDEO_ID_PATTERN = '/^vid_[A-Za-z0-9_-]{1,40}$/';

	const SCRIPT_PLAYER = 'transcodely-player';
	const SCRIPT_BRIDGE = 'transcodely-player-bridge';

	/**
	 * Normalize embed attributes (shortcode names).
	 *
	 * @param array $atts Raw attributes: id, access, capability, products, memberships, title, complete_at.
	 * @return array{id:string,access:string,capability:string,products:int[],memberships:int[],title:string,complete_at:float|null}
	 */
	public static function normalize( array $atts ) {
		$id = isset( $atts['id'] ) ? trim( (string) $atts['id'] ) : '';
		return array(
			'id'          => 1 === preg_match( self::VIDEO_ID_PATTERN, $id ) ? $id : '',
			'access'      => Access::normalize_rule( isset( $atts['access'] ) ? $atts['access'] : Access::AUTO ),
			'capability'  => isset( $atts['capability'] ) ? sanitize_key( (string) $atts['capability'] ) : '',
			'products'    => Access::parse_ids( isset( $atts['products'] ) ? $atts['products'] : array() ),
			'memberships' => Access::parse_ids( isset( $atts['memberships'] ) ? $atts['memberships'] : array() ),
			'title'       => isset( $atts['title'] ) ? sanitize_text_field( (string) $atts['title'] ) : '',
			'complete_at' => Player::normalize_complete_at( isset( $atts['complete_at'] ) ? $atts['complete_at'] : null ),
		);
	}

	/**
	 * The rule arguments Access::check() takes for an embed.
	 *
	 * @param array $atts Normalized attributes.
	 * @return array{products:int[],memberships:int[]}
	 */
	public static function rule_args( array $atts ) {
		return array(
			'products'    => isset( $atts['products'] ) ? $atts['products'] : array(),
			'memberships' => isset( $atts['memberships'] ) ? $atts['memberships'] : array(),
		);
	}

	/**
	 * Render an embed for the current user.
	 *
	 * @param array    $atts    Raw attributes (see normalize()).
	 * @param int|null $post_id Post containing the embed; null = current post.
	 * @return string HTML.
	 */
	public static function render( array $atts, $post_id = null ) {
		$atts    = self::normalize( $atts );
		$post_id = null === $post_id ? (int) get_the_ID() : (int) $post_id;
		$user_id = get_current_user_id();

		if ( '' === $atts['id'] ) {
			if ( current_user_can( 'edit_posts' ) ) {
				return '<div class="transcodely-embed transcodely-embed--error"><p>' . esc_html__( 'Transcodely: this embed has no valid video id (it should look like vid_…).', 'transcodely-video' ) . '</p></div>';
			}
			return '';
		}

		$decision = Access::check( $atts['access'], $atts['capability'], $user_id, $post_id, self::rule_args( $atts ) );

		if ( Access::LOGIN_REQUIRED === $decision ) {
			$return_to = $post_id > 0 ? get_permalink( $post_id ) : home_url( '/' );
			return '<div class="transcodely-embed transcodely-embed--locked"><p>'
				. esc_html__( 'Please log in to watch this video.', 'transcodely-video' )
				. ' <a href="' . esc_url( wp_login_url( is_string( $return_to ) ? $return_to : '' ) ) . '">' . esc_html__( 'Log in', 'transcodely-video' ) . '</a></p></div>';
		}
		if ( Access::ALLOW !== $decision ) {
			return self::denied_html( $atts, $post_id );
		}

		$token = null;
		if ( $user_id > 0 && self::context_allows_token( $atts, $post_id ) ) {
			$token = self::mint_token( $atts['id'], $user_id, $atts['complete_at'] );
		}

		$src   = Player::embed_url( Settings::player_base_url(), $atts['id'], $token, $atts['complete_at'] );
		$title = '' !== $atts['title'] ? $atts['title'] : __( 'Video', 'transcodely-video' );

		if ( $user_id > 0 && $post_id > 0 && null !== Access::adapter_for_post( $post_id ) ) {
			self::enqueue_bridge();
		}

		return '<div class="transcodely-embed" style="position:relative;width:100%;padding-top:56.25%;">'
			. '<iframe src="' . esc_url( $src ) . '"'
			. ' title="' . esc_attr( $title ) . '"'
			. ' allow="' . esc_attr( Player::iframe_allow() ) . '"'
			. ' allowfullscreen'
			. ' loading="lazy"'
			. ' referrerpolicy="strict-origin-when-cross-origin"'
			. ' style="position:absolute;top:0;left:0;width:100%;height:100%;border:0;"'
			. ' data-transcodely-video="' . esc_attr( $atts['id'] ) . '"'
			. ' data-transcodely-post="' . esc_attr( (string) $post_id ) . '"'
			. '></iframe></div>';
	}

	/**
	 * The "not allowed" box for a logged-in visitor. `purchased` names the purchase and links
	 * the first listed product (when WooCommerce knows it and it is published); `member` says
	 * the video is for members; every other rule keeps the lesson wording.
	 *
	 * @param array $atts    Normalized attributes.
	 * @param int   $post_id Post id.
	 * @return string HTML.
	 */
	private static function denied_html( array $atts, $post_id ) {
		$rule = Access::resolve_rule( $atts['access'], (int) $post_id );
		$link = '';
		if ( Access::PURCHASED === $rule ) {
			$text = __( 'This video is for customers who bought it.', 'transcodely-video' );
			if ( ! empty( $atts['products'] ) && function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $atts['products'][0] );
				if ( $product && 'publish' === $product->get_status() ) {
					$link = (string) $product->get_permalink();
				}
			}
		} elseif ( Access::MEMBER === $rule ) {
			$text = __( 'This video is for members.', 'transcodely-video' );
		} else {
			$text = __( 'You do not have access to this lesson.', 'transcodely-video' );
		}
		/**
		 * Filter the text shown to a logged-in visitor who may not watch an embed (plain text).
		 *
		 * @param string $text    Message.
		 * @param string $rule    The resolved rule.
		 * @param int    $post_id Post id.
		 */
		$text = (string) apply_filters( 'transcodely_denied_message', $text, $rule, (int) $post_id );
		return '<div class="transcodely-embed transcodely-embed--denied"><p>' . esc_html( $text )
			. ( '' !== $link ? ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'See the product', 'transcodely-video' ) . '</a>' : '' )
			. '</p></div>';
	}

	/**
	 * Whether this rendering context may carry a token.
	 *
	 * Anyone with edit_posts can put any video id into a draft and preview it,
	 * or ask the block renderer REST route for arbitrary attributes. So a token
	 * is minted only when the embed is part of a published post that really
	 * contains this video, outside REST and previews; users who can edit
	 * others' posts (editors, admins) may always get one.
	 * Without a token, public and unlisted videos still play.
	 *
	 * @param array $atts    Normalized attributes.
	 * @param int   $post_id Post containing the embed (0 if unknown).
	 * @return bool
	 */
	private static function context_allows_token( array $atts, $post_id ) {
		if ( current_user_can( 'edit_others_posts' ) ) {
			return true;
		}
		$rest = ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() );
		if ( $post_id <= 0 || $rest || is_preview() ) {
			return false;
		}
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			return false;
		}
		// The published post must contain this very embed: same video, same access rule and ids.
		foreach ( self::embeds_in_content( (string) $post->post_content ) as $embed ) {
			if ( $embed['id'] === $atts['id'] && $embed['access'] === $atts['access'] && $embed['capability'] === $atts['capability']
				&& $embed['products'] === $atts['products'] && $embed['memberships'] === $atts['memberships'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every Transcodely embed in post content (blocks, nested blocks, shortcodes), normalized.
	 * Synced patterns (`<!-- wp:block {"ref":N} /-->`) are followed one level deep, and only
	 * when the pattern is published (see published_pattern_content()).
	 *
	 * @param string $content         Post content.
	 * @param bool   $follow_patterns Whether to look inside referenced synced patterns.
	 * @return array[] Normalized attributes (see normalize()).
	 */
	public static function embeds_in_content( $content, $follow_patterns = true ) {
		$embeds = array();
		$refs   = array();
		if ( has_blocks( $content ) ) {
			$stack = parse_blocks( $content );
			while ( $stack ) {
				$block = array_shift( $stack );
				if ( Block::NAME === $block['blockName'] ) {
					$embeds[] = self::normalize( Block::to_embed_atts( (array) $block['attrs'] ) );
				} elseif ( 'core/block' === $block['blockName'] && isset( $block['attrs']['ref'] ) && is_numeric( $block['attrs']['ref'] ) ) {
					$refs[ (int) $block['attrs']['ref'] ] = true;
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$stack = array_merge( $stack, $block['innerBlocks'] );
				}
			}
		}
		if ( false !== strpos( $content, '[' . Shortcode::TAG ) && preg_match_all( '/' . get_shortcode_regex( array( Shortcode::TAG ) ) . '/', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				if ( '[' === $match[1] && ']' === $match[6] ) {
					continue; // A doubled bracket escapes the shortcode.
				}
				$parsed   = shortcode_parse_atts( $match[3] );
				$embeds[] = self::normalize( array_merge( Shortcode::defaults(), is_array( $parsed ) ? $parsed : array() ) );
			}
		}
		if ( $follow_patterns ) {
			foreach ( array_keys( $refs ) as $ref ) {
				$inner = self::published_pattern_content( $ref );
				if ( null !== $inner ) {
					$embeds = array_merge( $embeds, self::embeds_in_content( $inner, false ) );
				}
			}
		}
		return $embeds;
	}

	/**
	 * Content of a published synced pattern (wp_block), or null. The one rule for which
	 * patterns count, shared with Completion.
	 *
	 * @param int $ref Pattern post id.
	 * @return string|null
	 */
	public static function published_pattern_content( $ref ) {
		$post = get_post( (int) $ref );
		if ( ! $post || 'wp_block' !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		return (string) $post->post_content;
	}

	/**
	 * Whether the current request is a singular page with an embed, for a logged-in user.
	 * Such a page carries a per-user token, so it must not be cached by the browser or proxies.
	 *
	 * @return bool
	 */
	public static function needs_nocache() {
		if ( ! is_user_logged_in() || ! is_singular() ) {
			return false;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		return array() !== self::embeds_in_content( (string) $post->post_content );
	}

	/**
	 * Hooked on wp_headers: add no-cache headers to pages that will carry a token.
	 * (Core already does this for logged-in users; this keeps it true if something removes them.)
	 *
	 * @param array $headers Headers.
	 * @return array
	 */
	public static function filter_headers( $headers ) {
		if ( ! self::needs_nocache() ) {
			return $headers;
		}
		$nocache = wp_get_nocache_headers();
		unset( $nocache['Last-Modified'] );
		return array_merge( (array) $headers, $nocache );
	}

	/**
	 * Hooked on template_redirect: send no-cache headers on pages that will carry a token.
	 *
	 * @return bool Whether the page needed them.
	 */
	public static function send_nocache_headers() {
		if ( ! self::needs_nocache() ) {
			return false;
		}
		nocache_headers();
		return true;
	}

	/**
	 * Mint a token for a permitted logged-in user, or null when signing is not configured.
	 *
	 * The embed's own `complete_at` rides in the token as `cmp`, so the
	 * server's viewer-progress record and webhook use the same threshold that lesson
	 * completion checks. Without one, no `cmp` is sent and the server default (0.9) applies,
	 * which is also Completion's default.
	 *
	 * @param string     $video_id    Video id.
	 * @param int        $user_id     User id (> 0).
	 * @param float|null $complete_at The embed's threshold (already 0.1-1.0), or null.
	 * @return string|null
	 */
	private static function mint_token( $video_id, $user_id, $complete_at = null ) {
		if ( ! Settings::signing_configured() ) {
			return null;
		}
		$user    = get_userdata( $user_id );
		$overlay = null;
		if ( $user && Settings::overlay_enabled() ) {
			$overlay = Viewer::overlay_for_user( $user );
		}

		/**
		 * Filter the highest rendition a viewer may select (`480p` … `2160p`), or null for no cap.
		 *
		 * @param string|null $max_resolution Default null.
		 * @param string      $video_id       Video id.
		 * @param int         $user_id        User id.
		 */
		$max_resolution = apply_filters( 'transcodely_max_resolution', null, $video_id, $user_id );

		$viewer_id = Viewer::id_for_user( $user_id );
		try {
			$token = Playback_Token::mint(
				Settings::signing_key_id(),
				Settings::signing_secret(),
				$video_id,
				$viewer_id,
				Settings::token_ttl(),
				'' === (string) $overlay ? null : $overlay,
				is_string( $max_resolution ) ? $max_resolution : null,
				null,
				is_float( $complete_at ) ? $complete_at : null
			);
		} catch ( \InvalidArgumentException $e ) {
			// A claim outside the contract would make the server reject the token: send none.
			return null;
		}

		// Progress page: the only local way back from a viewer id to this user (class-viewer-index.php).
		Viewer_Index::remember( $user_id, $viewer_id );
		self::signal_no_cache();
		return $token;
	}

	/**
	 * A page carrying a per-user token must not be served to other users from a page cache.
	 */
	private static function signal_no_cache() {
		/**
		 * Whether to ask page caches not to store a page that carries a playback token.
		 *
		 * @param bool $send Default true.
		 */
		if ( ! apply_filters( 'transcodely_send_nocache_signals', true ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared convention read by WP Super Cache, W3 Total Cache and others.
		}
		do_action( 'litespeed_control_set_nocache', 'transcodely playback token' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented hook.
	}

	/**
	 * Enqueue player.js and the completion bridge (only for logged-in users on LMS lessons).
	 */
	private static function enqueue_bridge() {
		if ( ! wp_script_is( self::SCRIPT_PLAYER, 'registered' ) ) {
			// Versioned and immutable upstream, so no ver query string.
			wp_register_script( self::SCRIPT_PLAYER, Player::script_url( Settings::player_base_url() ), array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- player.v1.js is versioned in its path.
		}
		$bridge_file = TRANSCODELY_PLUGIN_DIR . 'assets/js/player-bridge.js';
		if ( ! file_exists( $bridge_file ) ) {
			wp_enqueue_script( self::SCRIPT_PLAYER );
			return;
		}
		if ( ! wp_script_is( self::SCRIPT_BRIDGE, 'registered' ) ) {
			wp_register_script( self::SCRIPT_BRIDGE, TRANSCODELY_PLUGIN_URL . 'assets/js/player-bridge.js', array( self::SCRIPT_PLAYER ), TRANSCODELY_VERSION, true );
			wp_localize_script(
				self::SCRIPT_BRIDGE,
				'transcodelyBridge',
				array(
					'completionUrl' => esc_url_raw( rest_url( Rest::NAMESPACE_V1 . '/completion' ) ),
					'nonce'         => wp_create_nonce( 'wp_rest' ),
				)
			);
		}
		wp_enqueue_script( self::SCRIPT_BRIDGE );
	}
}
