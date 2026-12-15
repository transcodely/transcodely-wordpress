<?php
/**
 * The transcodely/video block (dynamic, server-rendered).
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the block and renders it through the same renderer as the shortcode.
 */
final class Block {

	const NAME = 'transcodely/video';

	/**
	 * Hook into WordPress.
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_block' ) );
	}

	/**
	 * Register shared scripts and the block type.
	 */
	public static function register_block() {
		Media_Upload::register_upload_script();
		register_block_type(
			TRANSCODELY_PLUGIN_DIR . 'blocks/video',
			array( 'render_callback' => array( __CLASS__, 'render' ) )
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'transcodely-video-editor-script', 'transcodely-video' );
		}
	}

	/**
	 * Map block attributes to shortcode attributes.
	 *
	 * @param array $attributes Block attributes.
	 * @return array
	 */
	public static function to_embed_atts( array $attributes ) {
		return array(
			'id'          => isset( $attributes['videoId'] ) ? (string) $attributes['videoId'] : '',
			'access'      => isset( $attributes['access'] ) ? (string) $attributes['access'] : Access::AUTO,
			'capability'  => isset( $attributes['capability'] ) ? (string) $attributes['capability'] : '',
			'products'    => isset( $attributes['products'] ) ? Access::parse_ids( $attributes['products'] ) : array(),
			'memberships' => isset( $attributes['memberships'] ) ? Access::parse_ids( $attributes['memberships'] ) : array(),
			'title'       => isset( $attributes['title'] ) ? (string) $attributes['title'] : '',
			'complete_at' => isset( $attributes['completeAt'] ) ? $attributes['completeAt'] : '',
		);
	}

	/**
	 * Render callback.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render( $attributes ) {
		return Embed_Renderer::render( self::to_embed_atts( is_array( $attributes ) ? $attributes : array() ) );
	}
}
