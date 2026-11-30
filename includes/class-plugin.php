<?php
/**
 * Bootstrap: wires every component into WordPress.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin entry points.
 */
final class Plugin {

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Hooked on plugins_loaded. Registers hooks only; makes no network calls.
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Settings::register();
		Shortcode::register();
		Block::register();
		Rest::register();
		Media_Upload::register();
		Commerce\Woocommerce::register();
		Progress_Page::register();

		// Components owned by the LMS / Vimeo work; optional so this file works without them.
		if ( class_exists( __NAMESPACE__ . '\\Vimeo\\Tool_Page' ) ) {
			Vimeo\Tool_Page::register();
		}
	}

	/**
	 * Activation: create the viewer salt so viewer ids are stable from day one.
	 */
	public static function activate() {
		Viewer::salt();
	}
}
