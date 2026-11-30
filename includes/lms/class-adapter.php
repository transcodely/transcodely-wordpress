<?php
/**
 * Shared base for the LMS adapters: detection and user/post id guards.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base adapter: detection override and id guards.
 */
abstract class Adapter implements Lms {

	/**
	 * Optional detection override (tests); null means detect().
	 *
	 * @var callable|null
	 */
	private $detector;

	/**
	 * Constructor.
	 *
	 * @param callable|null $detector Returns bool; replaces the constant check. For tests only.
	 */
	public function __construct( ?callable $detector = null ) {
		$this->detector = $detector;
	}

	/**
	 * Static detection of the LMS (constant + functions).
	 *
	 * @return bool
	 */
	abstract protected function detect(): bool;

	/**
	 * See Lms::is_active().
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		if ( null !== $this->detector ) {
			return (bool) call_user_func( $this->detector );
		}
		return $this->detect();
	}

	/**
	 * Common guard: LMS active, a real user, a real post.
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	protected function usable( int $user_id, int $post_id ): bool {
		return $user_id > 0 && $post_id > 0 && $this->is_active();
	}
}
