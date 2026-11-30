<?php
/**
 * Integration test bootstrap: WordPress test library (wp-phpunit) + this plugin.
 *
 * Environment (set by bin/test-integration.sh):
 * - WP_PHPUNIT__TESTS_CONFIG  path to the generated wp-tests-config.php
 * - TRANSCODELY_TEST_LMS      none | tutor | lifterlms | learndash-stub | woocommerce | woocommerce-legacy | memberpress-stub
 *   (the name is historical: woocommerce and memberpress-stub are shop plugins, not LMSs)
 *
 * The LMS plugin (if any) is loaded on muplugins_loaded, before this plugin,
 * and activated once WordPress is up. For learndash-stub, the stub file
 * tests/integration/stubs/learndash.php is loaded instead when present; for memberpress-stub,
 * tests/integration/stubs/memberpress.php.
 *
 * @package Transcodely
 */

$transcodely_root = dirname( __DIR__, 2 );

require_once $transcodely_root . '/vendor/autoload.php';

$transcodely_tests_dir = $transcodely_root . '/vendor/wp-phpunit/wp-phpunit';
require_once $transcodely_tests_dir . '/includes/functions.php';

$transcodely_lms = getenv( 'TRANSCODELY_TEST_LMS' );
$transcodely_lms = false === $transcodely_lms || '' === $transcodely_lms ? 'none' : $transcodely_lms;
define( 'TRANSCODELY_TEST_LMS', $transcodely_lms );

// woocommerce = WooCommerce with HPOS order tables (its default for new installs);
// woocommerce-legacy = the same plugin with posts-table order storage and data sync off.
define( 'TRANSCODELY_TEST_WOOCOMMERCE', in_array( $transcodely_lms, array( 'woocommerce', 'woocommerce-legacy' ), true ) );
if ( TRANSCODELY_TEST_WOOCOMMERCE ) {
	$transcodely_hpos = 'woocommerce' === $transcodely_lms ? 'yes' : 'no';
	tests_add_filter(
		'pre_option_woocommerce_custom_orders_table_enabled',
		static function () use ( $transcodely_hpos ) {
			return $transcodely_hpos;
		}
	);
	tests_add_filter(
		'pre_option_woocommerce_custom_orders_table_data_sync_enabled',
		static function () {
			return 'no';
		}
	);
}

$transcodely_lms_plugins = array(
	'tutor'              => 'tutor/tutor.php',
	'lifterlms'          => 'lifterlms/lifterlms.php',
	'woocommerce'        => 'woocommerce/woocommerce.php',
	'woocommerce-legacy' => 'woocommerce/woocommerce.php',
);

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $transcodely_root, $transcodely_lms, $transcodely_lms_plugins ) {
		if ( isset( $transcodely_lms_plugins[ $transcodely_lms ] ) ) {
			$file = WP_PLUGIN_DIR . '/' . $transcodely_lms_plugins[ $transcodely_lms ];
			if ( ! file_exists( $file ) ) {
				fwrite( STDERR, "LMS plugin {$transcodely_lms} is not installed at {$file}\n" );
				exit( 1 );
			}
			require_once $file;
		} elseif ( 'learndash-stub' === $transcodely_lms && file_exists( __DIR__ . '/stubs/learndash.php' ) ) {
			require_once __DIR__ . '/stubs/learndash.php';
		} elseif ( 'memberpress-stub' === $transcodely_lms ) {
			require_once __DIR__ . '/stubs/memberpress.php';
		}
		require $transcodely_root . '/transcodely.php';
	}
);

require $transcodely_tests_dir . '/includes/bootstrap.php';

// Run the LMS plugin's activation (tables, roles) once, now that WordPress is installed.
if ( isset( $transcodely_lms_plugins[ $transcodely_lms ] ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if ( 'tutor' === $transcodely_lms ) {
		// Tutor's activation hook redirects to its setup wizard and exits unless the wizard already ran.
		update_option( 'tutor_wizard', 'active' );
	}
	$transcodely_activation = activate_plugin( $transcodely_lms_plugins[ $transcodely_lms ] );
	if ( is_wp_error( $transcodely_activation ) ) {
		fwrite( STDERR, 'Could not activate ' . $transcodely_lms . ': ' . $transcodely_activation->get_error_message() . "\n" );
		exit( 1 );
	}
}
\Transcodely\WP\Plugin::activate();

require_once __DIR__ . '/class-test-case.php';
