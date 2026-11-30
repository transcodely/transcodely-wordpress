<?php
/**
 * Which course plugins are active, and which one owns a given post.
 *
 * Only active adapters are ever returned. Tutor LMS and LifterLMS share the post type
 * `lesson`, so ownership is decided by each adapter's own course lookup (claims_post).
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Active LMS adapters and post ownership.
 */
final class Registry {

	/**
	 * Adapter list in use; null = the built-in three.
	 *
	 * @var Lms[]|null
	 */
	private static $adapters = null;

	/**
	 * Replace the adapter list (tests), or pass null to go back to the built-ins.
	 *
	 * @param Lms[]|null $adapters Adapters.
	 * @return void
	 */
	public static function use_adapters( ?array $adapters ): void {
		self::$adapters = $adapters;
	}

	/**
	 * All known adapters, active or not.
	 *
	 * @return Lms[]
	 */
	public static function all(): array {
		if ( null === self::$adapters ) {
			self::$adapters = array( new Tutor(), new Lifterlms(), new Learndash() );
		}
		return self::$adapters;
	}

	/**
	 * Adapters whose LMS is loaded on this request.
	 *
	 * @return Lms[]
	 */
	public static function active(): array {
		$active = array();
		foreach ( self::all() as $adapter ) {
			if ( $adapter instanceof Lms && $adapter->is_active() ) {
				$active[] = $adapter;
			}
		}
		return $active;
	}

	/**
	 * The active adapter that owns this post (a lesson or topic of one of its courses), or null.
	 *
	 * @param int $post_id Post id.
	 * @return Lms|null
	 */
	public static function adapter_for_post( int $post_id ): ?Lms {
		if ( $post_id <= 0 ) {
			return null;
		}
		foreach ( self::active() as $adapter ) {
			if ( $adapter->claims_post( $post_id ) ) {
				return $adapter;
			}
		}
		return null;
	}
}
