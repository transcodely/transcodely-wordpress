<?php
/**
 * Class autoloader: Transcodely\WP\Foo_Bar lives in includes/class-foo-bar.php,
 * Transcodely\WP\Sub\Foo_Bar in includes/sub/class-foo-bar.php. Interfaces use
 * the interface- prefix instead of class-.
 *
 * Pure PHP so the unit tests can load classes without WordPress.
 *
 * @package Transcodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Transcodely\\WP\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class_name, strlen( $prefix ) ) );
		$name  = strtolower( str_replace( '_', '-', array_pop( $parts ) ) );
		$dir   = __DIR__ . '/';
		foreach ( $parts as $part ) {
			$dir .= strtolower( str_replace( '_', '-', $part ) ) . '/';
		}
		foreach ( array( 'class-', 'interface-' ) as $kind ) {
			$file = $dir . $kind . $name . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
				return;
			}
		}
	}
);
