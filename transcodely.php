<?php
/**
 * Plugin Name:       Transcodely Video
 * Plugin URI:        https://github.com/transcodely/transcodely-wordpress
 * Description:       Embed Transcodely-hosted videos with a block or a shortcode, keep private lessons for logged-in students, and mark Tutor LMS and LifterLMS lessons complete when the video has been played. LearnDash support is untested.
 * Version:           0.1.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Transcodely
 * Author URI:        https://transcodely.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       transcodely-video
 *
 * @package Transcodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'transcodely_duplicate_copy_notice' ) ) {
	/**
	 * Admin notice while two copies of this plugin are active: the `transcodely` folder of the
	 * 0.1.0 and 0.1.1 zips next to the `transcodely-video` folder of later versions.
	 */
	function transcodely_duplicate_copy_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$folders = array();
		foreach ( $active as $basename ) {
			$basename = (string) $basename;
			if ( 'transcodely.php' === basename( $basename ) && '.' !== dirname( $basename ) ) {
				$folders[ dirname( $basename ) ] = true;
			}
		}
		if ( count( $folders ) < 2 ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Two copies of Transcodely Video are installed. Deactivate the older one.', 'transcodely-video' ) . '</p></div>';
	}
}
if ( ! has_action( 'admin_notices', 'transcodely_duplicate_copy_notice' ) ) {
	add_action( 'admin_notices', 'transcodely_duplicate_copy_notice' );
}

// Another copy of this plugin is already loaded: defining anything again would only warn. This
// only helps when this copy loads second; a 0.1.0 or 0.1.1 copy (folder `transcodely`) loads after
// `transcodely-video` and still warns, and the notice above is the mitigation.
if ( defined( 'TRANSCODELY_VERSION' ) ) {
	return;
}

define( 'TRANSCODELY_VERSION', '0.1.2' );
define( 'TRANSCODELY_PLUGIN_FILE', __FILE__ );
define( 'TRANSCODELY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRANSCODELY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once TRANSCODELY_PLUGIN_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( 'Transcodely\\WP\\Plugin', 'activate' ) );

add_action( 'plugins_loaded', array( 'Transcodely\\WP\\Plugin', 'boot' ) );
