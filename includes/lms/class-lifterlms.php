<?php
/**
 * LifterLMS integration. Tested against LifterLMS 11.1.1.
 *
 * Calls used (verified in the 11.1.1 source):
 * - `llms_get_post( $id )` -> LLMS_Lesson for a lesson; `->get( 'parent_course' )` -> course id.
 * - `llms_is_user_enrolled( $user_id, $course_id )` -> bool (includes/functions/llms.functions.person.php).
 * - `llms_can_user_complete_lesson( $user_id, $lesson )` -> bool, since 10.0.7: enrolled, course
 *   open, lesson available (drip), prerequisites met. Used before marking when present.
 * - `llms_is_complete( $user_id, $lesson_id, 'lesson' )` -> bool.
 * - `llms_mark_complete( $user_id, $lesson_id, 'lesson', 'transcodely_video_completed' )` -> bool;
 *   cascades to section and course completion like LifterLMS's own button.
 *
 * Note: a lesson's "minimum time" setting (10.2.1) is enforced by LifterLMS's AJAX handler,
 * not by llms_mark_complete(); a completion of the video confirmed with Transcodely replaces that check here.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * LifterLMS adapter.
 */
class Lifterlms extends Adapter {

	const TRIGGER = 'transcodely_video_completed';

	/**
	 * See Lms::slug().
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'lifterlms';
	}

	/**
	 * See Adapter::detect().
	 *
	 * @return bool
	 */
	protected function detect(): bool {
		return defined( 'LLMS_VERSION' ) && function_exists( 'llms_mark_complete' ) && function_exists( 'llms_get_post' );
	}

	/**
	 * The LLMS_Lesson for this post, or null.
	 *
	 * @param int $post_id Post id.
	 * @return object|null
	 */
	private function lesson( int $post_id ) {
		if ( $post_id <= 0 || ! $this->is_active() ) {
			return null;
		}
		if ( get_post_type( $post_id ) !== 'lesson' ) {
			return null;
		}
		$lesson = llms_get_post( $post_id );
		if ( ! is_object( $lesson ) || ! is_a( $lesson, 'LLMS_Lesson' ) ) {
			return null;
		}
		return $lesson;
	}

	/**
	 * Parent course id, 0 when none.
	 *
	 * @param int $post_id Lesson id.
	 * @return int
	 */
	private function course_id( int $post_id ): int {
		$lesson = $this->lesson( $post_id );
		if ( null === $lesson ) {
			return 0;
		}
		return (int) $lesson->get( 'parent_course' );
	}

	/**
	 * See Lms::claims_post().
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function claims_post( int $post_id ): bool {
		return $this->course_id( $post_id ) > 0;
	}

	/**
	 * See Lms::user_has_access().
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function user_has_access( int $user_id, int $post_id ): bool {
		if ( ! $this->usable( $user_id, $post_id ) || ! function_exists( 'llms_is_user_enrolled' ) ) {
			return false;
		}
		$course_id = $this->course_id( $post_id );
		if ( $course_id <= 0 ) {
			return false;
		}
		return (bool) llms_is_user_enrolled( $user_id, $course_id );
	}

	/**
	 * See Lms::is_complete().
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function is_complete( int $user_id, int $post_id ): bool {
		if ( ! $this->usable( $user_id, $post_id ) || ! function_exists( 'llms_is_complete' ) ) {
			return false;
		}
		return (bool) llms_is_complete( $user_id, $post_id, 'lesson' );
	}

	/**
	 * See Lms::mark_complete().
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function mark_complete( int $user_id, int $post_id ): bool {
		if ( ! $this->usable( $user_id, $post_id ) ) {
			return false;
		}
		$lesson = $this->lesson( $post_id );
		if ( null === $lesson || (int) $lesson->get( 'parent_course' ) <= 0 ) {
			return false;
		}
		if ( function_exists( 'llms_can_user_complete_lesson' ) ) {
			if ( ! llms_can_user_complete_lesson( $user_id, $lesson ) ) {
				return false;
			}
		} elseif ( ! $this->user_has_access( $user_id, $post_id ) ) {
			return false;
		}
		llms_mark_complete( $user_id, $post_id, 'lesson', self::TRIGGER );
		return $this->is_complete( $user_id, $post_id );
	}
}
