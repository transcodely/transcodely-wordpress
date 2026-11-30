<?php
/**
 * Tutor LMS integration. Tested against Tutor LMS 4.2.3.
 *
 * Calls used (verified in the 4.2.3 source):
 * - `tutor_utils()->get_course_id_by_lesson( $lesson_id )` -> course id or 0 (classes/Utils.php).
 * - `tutor_utils()->is_enrolled( $course_id, $user_id )` -> enrollment row or false
 *   (proxied to `Tutor\Models\EnrollmentModel::is_enrolled`, completed enrollments only).
 * - `tutor_utils()->is_completed_lesson( $lesson_id, $user_id )` -> timestamp or false.
 * - `Tutor\Models\LessonModel::mark_lesson_complete( $lesson_id, $user_id )` (static, writes
 *   user meta `_tutor_completed_lesson_id_{id}` and fires `tutor_mark_lesson_complete_before/after`).
 *
 * Deliberately NOT fired: `tutor_lesson_completed_after`. Tutor's own listener on it
 * (priority 999) redirects and calls die(), which would break the REST response.
 *
 * Tutor treats a user id of 0 as "the current user", so every call here guards user_id > 0.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tutor LMS adapter.
 */
class Tutor extends Adapter {

	/**
	 * See Lms::slug().
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'tutor';
	}

	/**
	 * See Adapter::detect().
	 *
	 * @return bool
	 */
	protected function detect(): bool {
		return defined( 'TUTOR_VERSION' ) && function_exists( 'tutor_utils' );
	}

	/**
	 * Course id of the lesson, 0 when it is not a Tutor lesson.
	 *
	 * @param int $post_id Lesson id.
	 * @return int
	 */
	private function course_id( int $post_id ): int {
		if ( $post_id <= 0 || ! $this->is_active() ) {
			return 0;
		}
		if ( get_post_type( $post_id ) !== $this->lesson_post_type() ) {
			return 0;
		}
		return (int) tutor_utils()->get_course_id_by_lesson( $post_id );
	}

	/**
	 * Tutor's lesson post type (filterable in Tutor, `lesson` by default).
	 *
	 * @return string
	 */
	private function lesson_post_type(): string {
		if ( function_exists( 'tutor' ) ) {
			$config = tutor();
			if ( is_object( $config ) && ! empty( $config->lesson_post_type ) ) {
				return (string) $config->lesson_post_type;
			}
		}
		return 'lesson';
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
		if ( ! $this->usable( $user_id, $post_id ) ) {
			return false;
		}
		$course_id = $this->course_id( $post_id );
		if ( $course_id <= 0 ) {
			return false;
		}
		return (bool) tutor_utils()->is_enrolled( $course_id, $user_id );
	}

	/**
	 * See Lms::is_complete().
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function is_complete( int $user_id, int $post_id ): bool {
		if ( ! $this->usable( $user_id, $post_id ) ) {
			return false;
		}
		return (bool) tutor_utils()->is_completed_lesson( $post_id, $user_id );
	}

	/**
	 * See Lms::mark_complete().
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function mark_complete( int $user_id, int $post_id ): bool {
		// LessonModel::mark_lesson_complete does not check enrollment itself; Tutor's own handler does.
		if ( ! $this->user_has_access( $user_id, $post_id ) ) {
			return false;
		}
		if ( class_exists( 'Tutor\\Models\\LessonModel' ) && method_exists( 'Tutor\\Models\\LessonModel', 'mark_lesson_complete' ) ) {
			\Tutor\Models\LessonModel::mark_lesson_complete( $post_id, $user_id );
		} else {
			// Same model method through Tutor's Utils::__call proxy (older layouts).
			tutor_utils()->mark_lesson_complete( $post_id, $user_id );
		}
		return $this->is_complete( $user_id, $post_id );
	}
}
