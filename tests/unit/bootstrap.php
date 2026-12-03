<?php
/**
 * Unit test bootstrap: pure PHP, no WordPress.
 *
 * Defines ABSPATH (the plugin files exit without it) and the handful of
 * WordPress i18n functions the pure classes call for their messages.
 *
 * @package Transcodely
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'TRANSCODELY_VERSION', '0.1.1' );

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) { // phpcs:ignore
		return $text;
	}
}
if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = 'default' ) { // phpcs:ignore
		return 1 === (int) $number ? $single : $plural;
	}
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once dirname( __DIR__, 2 ) . '/includes/autoload.php';
require_once __DIR__ . '/class-fake-transport.php';
