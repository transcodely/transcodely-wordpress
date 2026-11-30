<?php
/**
 * LearnDash STAND-IN for `bin/test-integration.sh learndash-stub`. Not LearnDash.
 *
 * LearnDash is commercial, so the adapter is tested against these stubs, which follow the
 * signatures in the official developer reference (developers.learndash.com, 2026-11-28).
 * Storage is deliberately simple user meta; it only has to be consistent with itself.
 * The adapter remains "untested against the real plugin".
 *
 * @package Transcodely
 */

// phpcs:disable

define( 'LEARNDASH_VERSION', '0.0.0-transcodely-stub' );

add_action(
	'init',
	static function () {
		foreach ( array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic' ) as $type ) {
			register_post_type( $type, array( 'public' => true, 'label' => $type ) );
		}
	}
);

function learndash_get_course_id( $id = null, $bypass_cb = false ) {
	$course = (int) get_post_meta( (int) $id, 'course_id', true );
	return $course > 0 ? $course : false;
}

function ld_update_course_access( $user_id, $course_id, $remove = false ) {
	if ( $remove ) {
		return delete_user_meta( $user_id, 'course_' . $course_id . '_access_from' );
	}
	return (bool) update_user_meta( $user_id, 'course_' . $course_id . '_access_from', time() );
}

function sfwd_lms_has_access( $post_id, $user_id = null ) {
	$course = 'sfwd-courses' === get_post_type( $post_id ) ? (int) $post_id : (int) learndash_get_course_id( $post_id );
	return $course > 0 && (bool) get_user_meta( (int) $user_id, 'course_' . $course . '_access_from', true );
}

function learndash_process_mark_complete( $user_id = null, $postid = null, $onlycalculate = false, $course_id = 0, $force = false ) {
	if ( $onlycalculate ) {
		return false;
	}
	return (bool) update_user_meta( (int) $user_id, 'tc_ld_complete_' . (int) $course_id . '_' . (int) $postid, 1 );
}

function learndash_is_lesson_complete( $user_id = null, $lesson_id = 0, $course_id = 0 ) {
	return (bool) get_user_meta( (int) $user_id, 'tc_ld_complete_' . (int) $course_id . '_' . (int) $lesson_id, true );
}

function learndash_is_topic_complete( $user_id = null, $topic_id = 0, $course_id = 0 ) {
	return learndash_is_lesson_complete( $user_id, $topic_id, $course_id );
}
