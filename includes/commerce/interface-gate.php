<?php
/**
 * What a purchase or membership integration (WooCommerce, MemberPress) provides.
 *
 * Like the LMS adapters, a gate never touches its plugin when that plugin is not
 * active: every method checks is_active() first and answers false. Nothing of the
 * plugin is loaded or referenced at file load time. A missing plugin therefore
 * always means "no access" (fail closed), never "everyone".
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Commerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Gate {

	/**
	 * Short machine name: woocommerce, memberpress.
	 *
	 * @return string
	 */
	public function slug(): string;

	/**
	 * Whether the plugin is loaded on this request (its classes or functions exist).
	 *
	 * @return bool
	 */
	public function is_active(): bool;

	/**
	 * Whether the user holds at least one of the listed things right now
	 * (a paid, unrefunded purchase of a product; an active membership).
	 *
	 * @param int   $user_id User id (0 means logged out: always false).
	 * @param int[] $ids     Product or membership ids (positive integers).
	 * @return bool
	 */
	public function user_has_any( int $user_id, array $ids ): bool;
}
