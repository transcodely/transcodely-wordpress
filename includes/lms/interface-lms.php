<?php
/**
 * What every course-plugin integration (Tutor LMS, LifterLMS, LearnDash) provides.
 *
 * An adapter never touches its LMS when that LMS is not active: every method
 * checks is_active() first and answers false. Nothing of the LMS is loaded or
 * referenced at file load time.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Lms {

	/**
	 * Short machine name: tutor, lifterlms, learndash.
	 *
	 * @return string
	 */
	public function slug(): string;

	/**
	 * Whether the course plugin is loaded on this request (static detection,
	 * a defined constant plus the functions this adapter calls).
	 *
	 * @return bool
	 */
	public function is_active(): bool;

	/**
	 * Whether this post is a lesson (or topic) that belongs to a course of this LMS.
	 * Decided by the LMS's own course lookup, never by post type alone: Tutor LMS
	 * and LifterLMS both use the post type `lesson`.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function claims_post( int $post_id ): bool;

	/**
	 * Whether the user may take this lesson (enrolled in its course).
	 *
	 * @param int $user_id User id (0 means logged out: always false).
	 * @param int $post_id Lesson post id.
	 * @return bool
	 */
	public function user_has_access( int $user_id, int $post_id ): bool;

	/**
	 * Whether the LMS already records this lesson as complete for the user.
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Lesson post id.
	 * @return bool
	 */
	public function is_complete( int $user_id, int $post_id ): bool;

	/**
	 * Record the lesson as complete through the LMS's own API.
	 * Returns true when the LMS reports the lesson complete afterwards.
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Lesson post id.
	 * @return bool
	 */
	public function mark_complete( int $user_id, int $post_id ): bool;
}
