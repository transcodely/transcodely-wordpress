<?php
/**
 * The [transcodely] shortcode.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `[transcodely id="vid_…" access="auto|everyone|logged_in|capability|enrolled|purchased|member" capability="…" products="123,456" memberships="12,34" title="…" complete_at="0.9"]`
 */
final class Shortcode {

	const TAG = 'transcodely';

	/**
	 * Register the shortcode.
	 */
	public static function register() {
		add_shortcode( self::TAG, array( __CLASS__, 'render' ) );
		add_filter( 'wp_headers', array( Embed_Renderer::class, 'filter_headers' ) );
		add_action( 'template_redirect', array( Embed_Renderer::class, 'send_nocache_headers' ) );
	}

	/**
	 * Default attributes.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'id'          => '',
			'access'      => Access::AUTO,
			'capability'  => '',
			'products'    => '',
			'memberships' => '',
			'title'       => '',
			'complete_at' => '',
		);
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		$atts = shortcode_atts( self::defaults(), is_array( $atts ) ? $atts : array(), self::TAG );
		return Embed_Renderer::render( $atts );
	}
}
