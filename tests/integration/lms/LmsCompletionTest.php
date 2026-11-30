<?php
/**
 * Lesson completion end to end inside WordPress with the real LMS plugin installed
 * (bin/test-integration.sh tutor | lifterlms | learndash-stub), the REST route, and a
 * faked GetViewerProgress answer on pre_http_request.
 *
 * Each LMS run creates a course + lesson + enrolled student through the LMS's own API and
 * reads the result back through the LMS's own completion check.
 *
 * @package Transcodely
 */

// phpcs:disable WordPress.Files.FileName

namespace Transcodely\WP\Tests\Lms;

use Transcodely\WP\Completion;
use Transcodely\WP\Lms\Registry;
use Transcodely\WP\Tests\Test_Case;
use Transcodely\WP\Viewer;

final class LmsCompletionTest extends Test_Case {

	/** @var int */
	private $student;
	/** @var int */
	private $outsider;
	/** @var int */
	private $course;
	/** @var int */
	private $lesson;

	public function set_up() {
		parent::set_up();
		if ( ! in_array( TRANSCODELY_TEST_LMS, array( 'tutor', 'lifterlms', 'learndash-stub' ), true ) ) {
			$this->markTestSkipped( 'Runs with bin/test-integration.sh tutor|lifterlms|learndash-stub.' );
		}
		Completion::use_instance( null );
		Registry::use_adapters( null );
		$this->configure();
		$this->student  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->outsider = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$content        = '<!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '"} /-->';
		switch ( TRANSCODELY_TEST_LMS ) {
			case 'tutor':
				$this->make_tutor_course( $content );
				break;
			case 'lifterlms':
				$this->make_lifterlms_course( $content );
				break;
			default:
				$this->make_learndash_stub_course( $content );
		}
	}

	public function tear_down() {
		Completion::use_instance( null );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	// ---------- fixtures through each LMS's own API ----------

	private function make_tutor_course( string $content ): void {
		$this->course = self::factory()->post->create(
			array(
				'post_type'   => tutor()->course_post_type,
				'post_status' => 'publish',
				'post_title'  => 'Course',
			)
		);
		$topic        = self::factory()->post->create(
			array(
				'post_type'   => tutor()->topics_post_type,
				'post_status' => 'publish',
				'post_parent' => $this->course,
				'post_title'  => 'Topic',
			)
		);
		$this->lesson = self::factory()->post->create(
			array(
				'post_type'    => tutor()->lesson_post_type,
				'post_status'  => 'publish',
				'post_parent'  => $topic,
				'post_title'   => 'Lesson',
				'post_content' => $content,
			)
		);
		$enrollment = \Tutor\Models\EnrollmentModel::do_enroll( $this->course, 0, $this->student );
		$this->assertGreaterThan( 0, (int) $enrollment, 'Tutor enrolled the student' );
		// do_enroll() looked the enrollment up before creating it, and Tutor caches that miss for the
		// rest of the PHP request (TutorCache, in memory). A real site enrolls and completes in
		// different requests; here, forget the cached miss. Storing false makes Tutor recompute.
		\Tutor\Cache\TutorCache::set( 'tutor_is_enrolled_' . $this->course . '_' . $this->student . '_1', false );
		$this->assertSame( $this->course, (int) tutor_utils()->get_course_id_by_lesson( $this->lesson ) );
	}

	private function make_lifterlms_course( string $content ): void {
		$course       = new \LLMS_Course( 'new', 'Course' );
		$this->course = (int) $course->get( 'id' );
		wp_update_post(
			array(
				'ID'          => $this->course,
				'post_status' => 'publish',
			)
		);
		$section = new \LLMS_Section( 'new', 'Section' );
		$section->set( 'parent_course', $this->course );
		$lesson       = new \LLMS_Lesson(
			'new',
			array(
				'post_title'   => 'Lesson',
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
		$this->lesson = (int) $lesson->get( 'id' );
		$lesson->set( 'parent_course', $this->course );
		$lesson->set( 'parent_section', (int) $section->get( 'id' ) );
		$this->assertTrue( (bool) llms_enroll_student( $this->student, $this->course, 'transcodely_test' ), 'LifterLMS enrolled the student' );
	}

	private function make_learndash_stub_course( string $content ): void {
		$this->assertTrue( defined( 'LEARNDASH_VERSION' ), 'learndash stub loaded' );
		$this->course = self::factory()->post->create(
			array(
				'post_type'   => 'sfwd-courses',
				'post_status' => 'publish',
			)
		);
		$this->lesson = self::factory()->post->create(
			array(
				'post_type'    => 'sfwd-lessons',
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		update_post_meta( $this->lesson, 'course_id', $this->course );
		ld_update_course_access( $this->student, $this->course );
	}

	private function lms_says_complete( int $user_id ): bool {
		switch ( TRANSCODELY_TEST_LMS ) {
			case 'tutor':
				return (bool) tutor_utils()->is_completed_lesson( $this->lesson, $user_id );
			case 'lifterlms':
				return (bool) llms_is_complete( $user_id, $this->lesson, 'lesson' );
			default:
				return (bool) learndash_is_lesson_complete( $user_id, $this->lesson, $this->course );
		}
	}

	// ---------- helpers ----------

	private function progress( int $user_id, bool $completed ): array {
		return array(
			'progress' => array(
				'id'              => 'vpg_test',
				'object'          => 'viewer_progress',
				'video_id'        => self::VIDEO_ID,
				'viewer_id'       => Viewer::id_for_user( $user_id ),
				'percent_played' => $completed ? 0.95 : 0.3,
				'completed'       => $completed,
				'completed_at'    => $completed ? '2026-12-01T10:12:44Z' : null,
			),
		);
	}

	private function post_completion( int $user_id, $post_id = null, string $video_id = self::VIDEO_ID ) {
		wp_set_current_user( $user_id );
		$request = new \WP_REST_Request( 'POST', '/transcodely/v1/completion' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'video_id' => $video_id,
					'post_id'  => null === $post_id ? $this->lesson : $post_id,
				)
			)
		);
		return rest_do_request( $request );
	}

	// ---------- tests ----------

	public function test_the_lms_adapter_owns_the_lesson(): void {
		$adapter = Registry::adapter_for_post( $this->lesson );
		$this->assertNotNull( $adapter );
		$this->assertSame( 'learndash-stub' === TRANSCODELY_TEST_LMS ? 'learndash' : TRANSCODELY_TEST_LMS, $adapter->slug() );
		$this->assertNull( Registry::adapter_for_post( $this->course ) );
		$this->assertTrue( $adapter->user_has_access( $this->student, $this->lesson ) );
		$this->assertFalse( $adapter->user_has_access( $this->outsider, $this->lesson ) );
	}

	public function test_verified_completion_marks_the_lesson_complete(): void {
		$this->queue_response( 200, $this->progress( $this->student, true ) );
		$response = $this->post_completion( $this->student );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'completed' => true,
				'marked'    => true,
				'reason'    => 'marked',
			),
			$response->get_data()
		);
		$this->assertTrue( $this->lms_says_complete( $this->student ), 'The LMS\'s own completion check agrees.' );

		$this->assertCount( 1, $this->http_requests );
		$this->assertStringEndsWith( '/transcodely.v1.VideoService/GetViewerProgress', $this->http_requests[0]['url'] );
		$body = json_decode( $this->http_requests[0]['args']['body'], true );
		$this->assertSame(
			array(
				'video_id'  => self::VIDEO_ID,
				'viewer_id' => Viewer::id_for_user( $this->student ),
			),
			$body
		);
		$this->assertNoSecrets( wp_json_encode( $response->get_data() ) );

		// Idempotent: a second report neither calls the API nor marks again.
		$again = $this->post_completion( $this->student );
		$this->assertSame( 'already_complete', $again->get_data()['reason'] );
		$this->assertFalse( $again->get_data()['marked'] );
		$this->assertCount( 1, $this->http_requests );
	}

	public function test_unverified_completion_does_not_mark(): void {
		$this->queue_response( 200, $this->progress( $this->student, false ) );
		$response = $this->post_completion( $this->student );
		$this->assertSame( 'not_completed', $response->get_data()['reason'] );
		$this->assertFalse( $this->lms_says_complete( $this->student ) );
	}

	public function test_no_progress_record_does_not_mark(): void {
		$this->queue_response( 404, array( 'code' => 'not_found', 'message' => 'no progress' ) );
		$response = $this->post_completion( $this->student );
		$this->assertSame( 'no_progress', $response->get_data()['reason'] );
		$this->assertFalse( $this->lms_says_complete( $this->student ) );
	}

	public function test_api_failure_is_retryable_and_does_not_mark(): void {
		$this->queue_response( 503, array( 'code' => 'unavailable', 'message' => 'down' ) );
		$response = $this->post_completion( $this->student );
		$this->assertSame( 503, $response->get_status() );
		$this->assertFalse( $this->lms_says_complete( $this->student ) );
	}

	public function test_not_enrolled_is_not_marked_and_the_api_is_not_asked(): void {
		$this->queue_response( 200, $this->progress( $this->outsider, true ) );
		$response = $this->post_completion( $this->outsider );
		$this->assertSame( 'no_access', $response->get_data()['reason'] );
		$this->assertFalse( $this->lms_says_complete( $this->outsider ) );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_logged_out_is_refused(): void {
		$response = $this->post_completion( 0 );
		$this->assertContains( $response->get_status(), array( 401, 403 ) );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_video_not_on_that_lesson_is_refused(): void {
		$this->queue_response( 200, $this->progress( $this->student, true ) );
		$response = $this->post_completion( $this->student, null, 'vid_someothervideo' );
		$this->assertSame( 'video_not_in_post', $response->get_data()['reason'] );
		$this->assertFalse( $this->lms_says_complete( $this->student ) );
		$this->assertCount( 0, $this->http_requests );
	}
	// ---------- review fixes ----------

	private function set_lesson_content( string $content ): void {
		wp_update_post(
			array(
				'ID'           => $this->lesson,
				'post_content' => wp_slash( $content ),
			)
		);
	}

	public function test_player_url_threshold_cannot_lower_the_lessons_threshold(): void {
		$progress                                = $this->progress( $this->student, true );
		$progress['progress']['percent_played'] = 0.15; // Player opened with &complete_at=0.1.
		$this->queue_response( 200, $progress );
		$response = $this->post_completion( $this->student );
		$this->assertSame( 'below_threshold', $response->get_data()['reason'] );
		$this->assertFalse( $this->lms_says_complete( $this->student ) );
	}

	public function test_the_embeds_own_complete_at_is_honoured(): void {
		$this->set_lesson_content( '[transcodely id="' . self::VIDEO_ID . '" complete_at="0.5"]' );
		$progress                                = $this->progress( $this->student, true );
		$progress['progress']['percent_played'] = 0.55;
		$this->queue_response( 200, $progress );
		$this->assertSame( 'marked', $this->post_completion( $this->student )->get_data()['reason'] );
		$this->assertTrue( $this->lms_says_complete( $this->student ) );
	}

	public function test_the_embeds_access_rule_applies_on_top_of_enrollment(): void {
		$this->set_lesson_content( '[transcodely id="' . self::VIDEO_ID . '" access="capability" capability="edit_others_posts"]' );
		$this->queue_response( 200, $this->progress( $this->student, true ) );
		$response = $this->post_completion( $this->student );
		$this->assertSame( 'no_access', $response->get_data()['reason'] );
		$this->assertFalse( $this->lms_says_complete( $this->student ) );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_password_protected_lesson_is_refused(): void {
		wp_update_post(
			array(
				'ID'            => $this->lesson,
				'post_password' => 'letmein',
			)
		);
		$this->queue_response( 200, $this->progress( $this->student, true ) );
		$this->assertSame( 'password_protected', $this->post_completion( $this->student )->get_data()['reason'] );
		$this->assertFalse( $this->lms_says_complete( $this->student ) );
	}

	public function test_video_inside_a_synced_pattern_counts(): void {
		$pattern = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '"} /-->',
			)
		);
		$this->set_lesson_content( '<!-- wp:block {"ref":' . $pattern . '} /-->' );
		$this->queue_response( 200, $this->progress( $this->student, true ) );
		$this->assertSame( 'marked', $this->post_completion( $this->student )->get_data()['reason'] );
		$this->assertTrue( $this->lms_says_complete( $this->student ) );
	}

	public function test_draft_synced_pattern_does_not_count(): void {
		$pattern = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '"} /-->',
			)
		);
		$this->set_lesson_content( '<!-- wp:block {"ref":' . $pattern . '} /-->' );
		$this->assertSame( 'video_not_in_post', $this->post_completion( $this->student )->get_data()['reason'] );
	}
}
