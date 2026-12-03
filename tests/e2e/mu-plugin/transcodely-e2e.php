<?php
/**
 * Plugin Name: Transcodely e2e stand-in
 * Description: Test only, loaded by wp-env for the browser tests; never shipped. Answers the
 *              plugin's API calls locally (no network) and sets up a LifterLMS lesson.
 *
 * - The plugin's API address is https://api.transcodely.test; every request to it is answered
 *   here on pre_http_request. Nothing leaves the container.
 * - `wp transcodely-e2e setup` configures the plugin, creates a student and a lesson.
 * - GET/POST /wp-json/transcodely-e2e/v1/state (manage_options) reads or resets what the
 *   stand-in saw, and switches how it answers a repeated Idempotency-Key.
 *
 * @package Transcodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TRANSCODELY_E2E_API      = 'https://api.transcodely.test';
const TRANSCODELY_E2E_PLAYER   = 'https://play.transcodely.test';
const TRANSCODELY_E2E_STATE    = 'transcodely_e2e_state';
const TRANSCODELY_E2E_VIDEO_ID = 'vid_e2elesson00001';

// LifterLMS sends a new admin to its setup wizard once; the editor test must land in the editor.
add_filter( 'llms_prevent_automatic_wizard_redirect', '__return_true' );

/**
 * The stand-in's memory.
 *
 * `replay`: how a repeated Idempotency-Key whose first call finished is answered.
 *   - `stored`: the first answer again (Stripe-style replay).
 *   - `gate`:   409 already_exists with `idempotent-replay: 1`, no answer (the API's
 *               behaviour before it stored answers).
 *
 * @return array
 */
function transcodely_e2e_state() {
	$state = get_option( TRANSCODELY_E2E_STATE );
	return is_array( $state ) ? $state : array(
		'replay'  => 'stored',
		'calls'   => array(),
		'by_key'  => array(),
		'flaked'  => array(),
		'created' => 0,
	);
}

/**
 * A fake HTTP answer.
 *
 * @param int   $status  Status.
 * @param array $body    JSON body.
 * @param array $headers Headers.
 * @return array
 */
function transcodely_e2e_answer( $status, array $body, array $headers = array() ) {
	return array(
		'headers'  => $headers,
		'body'     => wp_json_encode( $body ),
		'response' => array(
			'code'    => $status,
			'message' => '',
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$prefix = TRANSCODELY_E2E_API . '/transcodely.v1.';
		if ( 0 !== strpos( $url, $prefix ) ) {
			return $pre;
		}
		$rpc     = substr( $url, strlen( $prefix ) );
		$body    = json_decode( (string) $args['body'], true );
		$body    = is_array( $body ) ? $body : array();
		$headers = array_change_key_case( (array) $args['headers'], CASE_LOWER );
		$key     = isset( $headers['idempotency-key'] ) ? (string) $headers['idempotency-key'] : '';
		$state   = transcodely_e2e_state();

		$state['calls'][] = array(
			'rpc'             => $rpc,
			'idempotency_key' => $key,
			'title'           => isset( $body['title'] ) ? (string) $body['title'] : '',
		);

		switch ( $rpc ) {
			case 'VideoService/List':
				$answer = transcodely_e2e_answer(
					200,
					array(
						'videos'      => array(
							array(
								'id'               => TRANSCODELY_E2E_VIDEO_ID,
								'title'            => 'E2E lesson video',
								'status'           => 'ready',
								'visibility'       => 'private',
								'duration_seconds' => 125,
							),
							array(
								'id'               => 'vid_e2esecond00001',
								'title'            => 'E2E second video',
								'status'           => 'ready',
								'visibility'       => 'unlisted',
								'duration_seconds' => 61,
							),
						),
						'total_count' => 2,
					)
				);
				break;

			case 'VideoService/CreateUpload':
				if ( '' !== $key && isset( $state['by_key'][ $key ] ) ) {
					$answer = 'stored' === $state['replay']
						? transcodely_e2e_answer( 200, $state['by_key'][ $key ] )
						: transcodely_e2e_answer(
							409,
							array(
								'code'    => 'already_exists',
								'message' => 'Idempotency-Key replay: re-fetch the resource',
							),
							array( 'idempotent-replay' => '1' )
						);
					break;
				}
				++$state['created'];
				$video_id = sprintf( 'vid_e2eupload%05d', $state['created'] );
				$created  = array(
					'video'             => array(
						'id'     => $video_id,
						'status' => 'uploading',
					),
					'upload_url'        => 'https://storage.transcodely.test/put/' . $video_id,
					'upload_expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS ),
				);
				if ( '' !== $key ) {
					$state['by_key'][ $key ] = $created;
				}
				// A title starting with "flaky": the video is created, then the answer is lost once
				// per upload (per title, not per key: a fresh-key restart of that upload is answered).
				$title = (string) ( $body['title'] ?? '' );
				if ( 0 === strpos( $title, 'flaky' ) && empty( $state['flaked'][ $title ] ) ) {
					$state['flaked'][ $title ] = true;
					$answer                  = transcodely_e2e_answer(
						503,
						array(
							'code'    => 'unavailable',
							'message' => 'upstream timeout',
						)
					);
					break;
				}
				$answer = transcodely_e2e_answer( 200, $created );
				break;

			case 'VideoService/CompleteUpload':
				$answer = transcodely_e2e_answer(
					200,
					array(
						'video' => array(
							'id'     => (string) ( $body['id'] ?? '' ),
							'status' => 'processing',
						),
					)
				);
				break;

			case 'VideoService/GetViewerProgress':
				$answer = transcodely_e2e_answer(
					200,
					array(
						'progress' => array(
							'id'             => 'vpg_e2e',
							'object'         => 'viewer_progress',
							'video_id'       => (string) ( $body['video_id'] ?? '' ),
							'viewer_id'      => (string) ( $body['viewer_id'] ?? '' ),
							'percent_played' => 1.0,
							'completed'      => true,
							'completed_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
						),
					)
				);
				break;

			default:
				$answer = transcodely_e2e_answer(
					404,
					array(
						'code'    => 'not_found',
						'message' => 'not in the e2e stand-in: ' . $rpc,
					)
				);
		}

		update_option( TRANSCODELY_E2E_STATE, $state, false );
		return $answer;
	},
	10,
	3
);

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'transcodely-e2e/v1',
			'/state',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => static function () {
						return current_user_can( 'manage_options' );
					},
					'callback'            => static function () {
						return transcodely_e2e_state();
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => static function () {
						return current_user_can( 'manage_options' );
					},
					'callback'            => static function ( WP_REST_Request $request ) {
						delete_option( TRANSCODELY_E2E_STATE );
						$state           = transcodely_e2e_state();
						$state['replay'] = 'gate' === $request->get_param( 'replay' ) ? 'gate' : 'stored';
						update_option( TRANSCODELY_E2E_STATE, $state, false );
						return $state;
					},
				),
			)
		);

		// Whether LifterLMS recorded the lesson as complete for a user (the lesson test reads it).
		register_rest_route(
			'transcodely-e2e/v1',
			'/lesson-complete',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$user = get_user_by( 'login', (string) $request->get_param( 'user' ) );
					$lesson = (int) get_option( 'transcodely_e2e_lesson_id' );
					return array(
						'lesson_id' => $lesson,
						'complete'  => $user && function_exists( 'llms_is_complete' ) && (bool) llms_is_complete( $user->ID, $lesson, 'lesson' ),
					);
				},
			)
		);
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command(
		'transcodely-e2e setup',
		static function () {
			update_option( 'transcodely_api_key', 'ak_e2e_000000000000000000000000', false );
			update_option( 'transcodely_api_base_url', TRANSCODELY_E2E_API, false );
			update_option( 'transcodely_player_base_url', TRANSCODELY_E2E_PLAYER, false );
			delete_option( TRANSCODELY_E2E_STATE );

			$student = get_user_by( 'login', 'student' );
			$student_id = $student ? $student->ID : wp_insert_user(
				array(
					'user_login' => 'student',
					'user_pass'  => 'password',
					'user_email' => 'student@example.test',
					'role'       => 'subscriber',
				)
			);
			if ( is_wp_error( $student_id ) ) {
				WP_CLI::error( $student_id->get_error_message() );
			}

			if ( ! class_exists( 'LLMS_Course' ) ) {
				WP_CLI::error( 'LifterLMS is not active.' );
			}
			$existing = (int) get_option( 'transcodely_e2e_lesson_id' );
			if ( $existing > 0 && get_post( $existing ) ) {
				WP_CLI::success( 'lesson ' . $existing . ' ' . get_permalink( $existing ) . ' (already set up)' );
				return;
			}
			$course    = new LLMS_Course( 'new', 'E2E course' );
			$course_id = (int) $course->get( 'id' );
			wp_update_post(
				array(
					'ID'          => $course_id,
					'post_status' => 'publish',
				)
			);
			$section = new LLMS_Section( 'new', 'E2E section' );
			$section->set( 'parent_course', $course_id );
			$lesson    = new LLMS_Lesson(
				'new',
				array(
					'post_title'   => 'E2E lesson',
					'post_content' => '<!-- wp:transcodely/video {"videoId":"' . TRANSCODELY_E2E_VIDEO_ID . '","title":"Lesson video"} /-->',
					'post_status'  => 'publish',
				)
			);
			$lesson_id = (int) $lesson->get( 'id' );
			$lesson->set( 'parent_course', $course_id );
			$lesson->set( 'parent_section', (int) $section->get( 'id' ) );
			if ( ! llms_enroll_student( (int) $student_id, $course_id, 'transcodely_e2e' ) ) {
				WP_CLI::error( 'Could not enroll the student.' );
			}
			update_option( 'transcodely_e2e_lesson_id', $lesson_id, false );

			WP_CLI::success( 'lesson ' . $lesson_id . ' ' . get_permalink( $lesson_id ) );
		}
	);
}
