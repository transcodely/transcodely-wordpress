<?php
/**
 * Dependencies of the block editor script (hand-written; there is no build step).
 *
 * @package Transcodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-api-fetch', 'wp-i18n', 'transcodely-upload' ),
	'version'      => '0.1.0',
);
