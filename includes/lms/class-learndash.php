<?php
/**
 * LearnDash integration.
 *
 * UNTESTED AGAINST THE REAL PLUGIN. LearnDash is commercial; this adapter is written
 * from the official developer reference (developers.learndash.com, read 2026-11-28) and
 * tested only against stub functions with those documented signatures:
 * - `learndash_get_course_id( $post_id )` -> course id (int) or false.
 * - `sfwd_lms_has_access( $course_id, $user_id )` -> bool.
 * - `learndash_is_lesson_complete( $user_id, $lesson_id, $course_id )` -> bool.
 * - `learndash_is_topic_complete( $user_id, $topic_id, $course_id )` -> bool.
 * - `learndash_process_mark_complete( $user_id, $post_id, false, $course_id )` -> bool.
 * Post types `sfwd-lessons` (lessons) and `sfwd-topic` (topics) are from general
 * knowledge, not confirmed in the fetched documentation.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Lms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * LearnDash adapter (untested against the real plugin).
 */
class Learndash extends Adapter {

	const LESSON = 'sfwd-lessons';
	const TOPIC  = 'sfwd-topic';

	/**
	 * See Lms::slug().
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'learndash';
	}

	/**
	 * See Adapter::detect().
	 *
	 * @return bool
	 */
	protected function detect(): bool {
		return defined( 'LEARNDASH_VERSION' ) && function_exists( 'learndash_get_course_id' ) && function_exists( 'learndash_process_mark_complete' );
	}

	/**
	 * Post type of a LearnDash step we handle, or ''.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function step_type( int $post_id ): string {
		if ( $post_id <= 0 || ! $this->is_active() ) {
			return '';
		}
		$type = get_post_type( $post_id );
		return ( self::LESSON === $type || self::TOPIC === $type ) ? $type : '';
	}

	/**
	 * Course id of a lesson/topic, 0 when none.
	 *
	 * @param int $post_id Post id.
	 * @return int
	 */
	private function course_id( int $post_id ): int {
		if ( '' === $this->step_type( $post_id ) ) {
			return 0;
		}
		return (int) learndash_get_course_id( $post_id );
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
		if ( ! $this->usable( $user_id, $post_id ) || ! function_exists( 'sfwd_lms_has_access' ) ) {
			return false;
		}
		$course_id = $this->course_id( $post_id );
		if ( $course_id <= 0 ) {
			return false;
		}
		return (bool) sfwd_lms_has_access( $course_id, $user_id );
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
		$course_id = $this->course_id( $post_id );
		if ( $course_id <= 0 ) {
			return false;
		}
		if ( self::TOPIC === $this->step_type( $post_id ) ) {
			return function_exists( 'learndash_is_topic_complete' ) && (bool) learndash_is_topic_complete( $user_id, $post_id, $course_id );
		}
		return function_exists( 'learndash_is_lesson_complete' ) && (bool) learndash_is_lesson_complete( $user_id, $post_id, $course_id );
	}

	/**
	 * See Lms::mark_complete().
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function mark_complete( int $user_id, int $post_id ): bool {
		if ( ! $this->user_has_access( $user_id, $post_id ) ) {
			return false;
		}
		$course_id = $this->course_id( $post_id );
		learndash_process_mark_complete( $user_id, $post_id, false, $course_id );
		return $this->is_complete( $user_id, $post_id );
	}
}
