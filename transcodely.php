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

define( 'TRANSCODELY_VERSION', '0.1.2' );
define( 'TRANSCODELY_PLUGIN_FILE', __FILE__ );
define( 'TRANSCODELY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRANSCODELY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once TRANSCODELY_PLUGIN_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( 'Transcodely\\WP\\Plugin', 'activate' ) );

add_action( 'plugins_loaded', array( 'Transcodely\\WP\\Plugin', 'boot' ) );
