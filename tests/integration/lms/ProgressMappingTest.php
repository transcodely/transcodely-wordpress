<?php
/**
 * Progress page names enrolled students from the local viewer index, with the real LMS
 * plugin installed (bin/test-integration.sh tutor | lifterlms | learndash-stub). A student
 * who opened the lesson (and so got a token) is shown by name; an outsider who was refused
 * never got a token and stays a raw id.
 *
 * @package Transcodely
 */

// phpcs:disable WordPress.Files.FileName

namespace Transcodely\WP\Tests\Lms;

use Transcodely\WP\Progress_Page;
use Transcodely\WP\Tests\Test_Case;
use Transcodely\WP\Viewer;
use Transcodely\WP\Viewer_Index;

final class ProgressMappingTest extends Test_Case {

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
		require_once ABSPATH . 'wp-admin/includes/template.php';
		\Transcodely\WP\Lms\Registry::use_adapters( null );
		$this->configure();
		$this->student  = self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Enrolled Erin',
				'user_login'   => 'erin',
			)
		);
		$this->outsider = self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Outsider Otto',
			)
		);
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
		$_GET = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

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

	private function open_lesson_as( int $user_id ): string {
		$GLOBALS['post'] = get_post( $this->lesson ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		wp_set_current_user( $user_id );
		return do_blocks( get_post( $this->lesson )->post_content );
	}

	public function test_enrolled_student_is_named_and_outsider_stays_raw(): void {
		$this->assertNotNull( $this->token_in( $this->open_lesson_as( $this->student ) ), 'the enrolled student gets a token' );
		$this->assertNull( $this->token_in( $this->open_lesson_as( $this->outsider ) ), 'the outsider is refused' );
		$this->assertFalse( get_user_option( Viewer_Index::OPTION, $this->outsider ) );

		$student_id  = Viewer::id_for_user( $this->student );
		$outsider_id = Viewer::id_for_user( $this->outsider );
		$progress    = array();
		foreach ( array( $student_id, $outsider_id ) as $viewer ) {
			$progress[] = array(
				'video_id'         => self::VIDEO_ID,
				'viewer_id'        => $viewer,
				'percent_played'  => 0.9,
				'played_seconds'  => 90,
				'duration_seconds' => 100,
				'completed'        => true,
				'completed_at'     => '2026-12-01T10:00:00Z',
				'updated_at'       => '2026-12-01T10:00:00Z',
			);
		}
		$this->queue_response( 200, array( 'progress' => $progress ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'page'     => Progress_Page::SLUG,
			'tp_video' => self::VIDEO_ID,
			'_tpnonce' => wp_create_nonce( Progress_Page::NONCE_VIEW ),
		);
		ob_start();
		Progress_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Enrolled Erin</a>', $html );
		$this->assertStringNotContainsString( '(erin)', $html );
		$this->assertStringNotContainsString( $student_id, $html );
		$this->assertStringContainsString( '<code>' . $outsider_id . '</code>', $html );
		$this->assertStringNotContainsString( 'Outsider Otto', $html );
		$this->assertNoSecrets( $html );
	}
}
