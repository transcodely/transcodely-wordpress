<?php
/**
 * Local map from viewer ids back to WordPress users, for the Progress page.
 *
 * Viewer ids are one-way (HMAC of the user id with the site salt), so they cannot be
 * decoded. Every progress record Transcodely holds for this site was created by a
 * playback token this plugin minted, and Embed_Renderer is the only place that mints one.
 * So writing the derived id to the user (a per-site user option) at that moment gives a
 * complete index by construction, for every rule (LMS lessons, purchases, memberships,
 * plain logged-in posts), without listing enrolled users through each course plugin.
 * A lookup is one usermeta query for at most one page of ids, and each hit is re-derived
 * with the current salt, so a stale entry (salt changed) is never shown as a match.
 *
 * Nothing here is sent anywhere: names stay on the site.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Viewer id => WordPress user, locally.
 */
final class Viewer_Index {

	/**
	 * User option name (per site: stored as {blog prefix}transcodely_viewer_id).
	 */
	const OPTION = 'transcodely_viewer_id';

	/**
	 * Most ids resolved in one query.
	 */
	const MAX_IDS = 1000;

	/**
	 * Remember a user's viewer id (called when a token is minted). Writes only on change.
	 *
	 * @param int    $user_id   User id.
	 * @param string $viewer_id Viewer id.
	 * @return void
	 */
	public static function remember( $user_id, $viewer_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || 1 !== preg_match( '/^wp_[0-9a-f]{32}$/', (string) $viewer_id ) ) {
			return;
		}
		if ( get_user_option( self::OPTION, $user_id ) !== $viewer_id ) {
			update_user_option( $user_id, self::OPTION, $viewer_id );
		}
	}

	/**
	 * Users for a list of viewer ids. Unknown ids are simply absent from the result.
	 *
	 * @param string[] $viewer_ids Viewer ids.
	 * @return array<string,\WP_User> Viewer id => user.
	 */
	public static function users_for( array $viewer_ids ) {
		$ids = array();
		foreach ( $viewer_ids as $id ) {
			if ( is_string( $id ) && 1 === preg_match( '/^wp_[0-9a-f]{32}$/', $id ) ) {
				$ids[ $id ] = $id;
			}
		}
		if ( empty( $ids ) ) {
			return array();
		}
		global $wpdb;
		$users = get_users(
			array(
				'meta_key'     => $wpdb->get_blog_prefix() . self::OPTION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one query per page of at most MAX_IDS ids.
				'meta_value'   => array_slice( array_values( $ids ), 0, self::MAX_IDS ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
				'meta_compare' => 'IN',
				'blog_id'      => 0,
				'number'       => self::MAX_IDS,
				'count_total'  => false,
			)
		);
		$out   = array();
		foreach ( $users as $user ) {
			$derived = Viewer::id_for_user( (int) $user->ID );
			if ( isset( $ids[ $derived ] ) ) {
				$out[ $derived ] = $user;
			}
		}
		return $out;
	}
}
