<?php
/**
 * Minimal WordPress and LMS stand-ins for the unit tests in this directory (pure PHP, no WordPress).
 *
 * Every definition is guarded, so this file can be loaded under any unit bootstrap.
 * LMS stubs record each call (function name + exact arguments) in $GLOBALS['tc_calls']
 * and answer from $GLOBALS['tc_stub'], so tests can check names and argument order.
 *
 * @package Transcodely
 */

// phpcs:disable

namespace {

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	$GLOBALS['tc_calls']      = array();
	$GLOBALS['tc_stub']       = array();
	$GLOBALS['tc_post_types'] = array();
	$GLOBALS['tc_filters']    = array();

	function tc_reset() {
		$GLOBALS['tc_calls']      = array();
		$GLOBALS['tc_stub']       = array();
		$GLOBALS['tc_post_types'] = array();
		$GLOBALS['tc_filters']    = array();
	}

	function tc_record( $fn, array $args ) {
		$GLOBALS['tc_calls'][] = array( $fn, $args );
		return isset( $GLOBALS['tc_stub'][ $fn ] ) ? $GLOBALS['tc_stub'][ $fn ] : null;
	}

	function tc_calls( $fn ) {
		$out = array();
		foreach ( $GLOBALS['tc_calls'] as $c ) {
			if ( $c[0] === $fn ) {
				$out[] = $c[1];
			}
		}
		return $out;
	}

	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = 'default' ) {
			return $text;
		}
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			private $code;
			private $message;
			private $data;
			public function __construct( $code = '', $message = '', $data = '' ) {
				$this->code    = $code;
				$this->message = $message;
				$this->data    = $data;
			}
			public function get_error_code() {
				return $this->code;
			}
			public function get_error_message() {
				return $this->message;
			}
			public function get_error_data() {
				return $this->data;
			}
		}
	}

	if ( ! class_exists( 'WP_REST_Request' ) ) {
		class WP_REST_Request {
			private $params = array();
			public function __construct( $method = '', $route = '' ) {}
			public function set_param( $k, $v ) {
				$this->params[ $k ] = $v;
			}
			public function get_param( $k ) {
				return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null;
			}
		}
	}

	if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			private $data;
			private $status;
			public function __construct( $data = null, $status = 200 ) {
				$this->data   = $data;
				$this->status = $status;
			}
			public function get_data() {
				return $this->data;
			}
			public function get_status() {
				return $this->status;
			}
		}
	}

	if ( ! function_exists( 'get_post_type' ) ) {
		function get_post_type( $post = null ) {
			$id = (int) $post;
			return isset( $GLOBALS['tc_post_types'][ $id ] ) ? $GLOBALS['tc_post_types'][ $id ] : false;
		}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $hook, $value, ...$args ) {
			if ( isset( $GLOBALS['tc_filters'][ $hook ] ) ) {
				foreach ( $GLOBALS['tc_filters'][ $hook ] as $cb ) {
					$value = $cb( $value, ...$args );
				}
			}
			return $value;
		}
	}

	// ---- Tutor LMS stand-ins (names and signatures from Tutor 4.2.3) ----

	if ( ! class_exists( 'TC_Tutor_Utils' ) ) {
		class TC_Tutor_Utils {
			public function get_course_id_by_lesson( $lesson_id = 0 ) {
				return tc_record( 'tutor_utils()->get_course_id_by_lesson', func_get_args() );
			}
			public function is_enrolled( $course_id = 0, $user_id = 0, $is_complete = true ) {
				return tc_record( 'tutor_utils()->is_enrolled', func_get_args() );
			}
			public function is_completed_lesson( $lesson_id = 0, $user_id = 0 ) {
				return tc_record( 'tutor_utils()->is_completed_lesson', func_get_args() );
			}
			public function __call( $method, $args ) {
				return tc_record( 'tutor_utils()->' . $method, $args );
			}
		}
	}

	if ( ! function_exists( 'tutor_utils' ) ) {
		function tutor_utils() {
			return new TC_Tutor_Utils();
		}
	}

	if ( ! function_exists( 'tutor' ) ) {
		function tutor() {
			return (object) array( 'lesson_post_type' => 'lesson' );
		}
	}

	// ---- LifterLMS stand-ins (11.1.1) ----

	if ( ! class_exists( 'LLMS_Lesson' ) ) {
		class LLMS_Lesson {
			public $id;
			public $parent_course;
			public function __construct( $id, $parent_course ) {
				$this->id            = $id;
				$this->parent_course = $parent_course;
			}
			public function get( $key ) {
				return 'parent_course' === $key ? $this->parent_course : ( 'id' === $key ? $this->id : null );
			}
		}
	}

	if ( ! function_exists( 'llms_get_post' ) ) {
		function llms_get_post( $post ) {
			tc_record( 'llms_get_post', func_get_args() );
			$courses = isset( $GLOBALS['tc_stub']['llms_parent_course'] ) ? $GLOBALS['tc_stub']['llms_parent_course'] : array();
			return isset( $courses[ (int) $post ] ) ? new LLMS_Lesson( (int) $post, $courses[ (int) $post ] ) : false;
		}
	}
	if ( ! function_exists( 'llms_is_user_enrolled' ) ) {
		function llms_is_user_enrolled( $user_id, $product_id, $relation = 'all', $use_cache = true ) {
			return tc_record( 'llms_is_user_enrolled', func_get_args() );
		}
	}
	if ( ! function_exists( 'llms_is_complete' ) ) {
		function llms_is_complete( $user_id, $object_id, $object_type = 'course' ) {
			return tc_record( 'llms_is_complete', func_get_args() );
		}
	}
	if ( ! function_exists( 'llms_mark_complete' ) ) {
		function llms_mark_complete( $user_id, $object_id, $object_type, $trigger = 'unspecified' ) {
			$r = tc_record( 'llms_mark_complete', func_get_args() );
			$GLOBALS['tc_stub']['llms_is_complete'] = true;
			return $r;
		}
	}
	if ( ! function_exists( 'llms_can_user_complete_lesson' ) ) {
		function llms_can_user_complete_lesson( $user_id, $lesson ) {
			return tc_record( 'llms_can_user_complete_lesson', func_get_args() );
		}
	}

	// ---- LearnDash stand-ins (documented signatures; no source access) ----

	if ( ! function_exists( 'learndash_get_course_id' ) ) {
		function learndash_get_course_id( $id = null, $bypass_cb = false ) {
			return tc_record( 'learndash_get_course_id', func_get_args() );
		}
	}
	if ( ! function_exists( 'sfwd_lms_has_access' ) ) {
		function sfwd_lms_has_access( $post_id, $user_id = null ) {
			return tc_record( 'sfwd_lms_has_access', func_get_args() );
		}
	}
	if ( ! function_exists( 'learndash_is_lesson_complete' ) ) {
		function learndash_is_lesson_complete( $user_id = null, $lesson_id = 0, $course_id = 0 ) {
			return tc_record( 'learndash_is_lesson_complete', func_get_args() );
		}
	}
	if ( ! function_exists( 'learndash_is_topic_complete' ) ) {
		function learndash_is_topic_complete( $user_id = null, $topic_id = 0, $course_id = 0 ) {
			return tc_record( 'learndash_is_topic_complete', func_get_args() );
		}
	}
	if ( ! function_exists( 'learndash_process_mark_complete' ) ) {
		function learndash_process_mark_complete( $user_id = null, $postid = null, $onlycalculate = false, $course_id = 0, $force = false ) {
			$r = tc_record( 'learndash_process_mark_complete', func_get_args() );
			$GLOBALS['tc_stub']['learndash_is_lesson_complete'] = true;
			$GLOBALS['tc_stub']['learndash_is_topic_complete']  = true;
			return $r;
		}
	}
}

namespace Tutor\Models {
	if ( ! class_exists( 'Tutor\\Models\\LessonModel' ) ) {
		class LessonModel {
			public static function mark_lesson_complete( $post_id = 0, $user_id = 0 ) {
				\tc_record( 'LessonModel::mark_lesson_complete', func_get_args() );
				$GLOBALS['tc_stub']['tutor_utils()->is_completed_lesson'] = 1764300000;
			}
		}
	}
}
