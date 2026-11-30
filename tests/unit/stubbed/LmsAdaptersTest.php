<?php
/**
 * LMS adapters against stub functions with the real names and argument order.
 *
 * @package Transcodely
 */

// phpcs:disable

namespace Transcodely\WP\Tests\Stubbed;

require_once __DIR__ . '/stubs.php';

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Lms\Learndash;
use Transcodely\WP\Lms\Lifterlms;
use Transcodely\WP\Lms\Lms;
use Transcodely\WP\Lms\Registry;
use Transcodely\WP\Lms\Tutor;

final class LmsAdaptersTest extends TestCase {

	protected function setUp(): void {
		\tc_reset();
		Registry::use_adapters( null );
	}

	protected function tearDown(): void {
		Registry::use_adapters( null );
	}

	private static function on() {
		return static function () {
			return true;
		};
	}

	private static function off() {
		return static function () {
			return false;
		};
	}

	// ---------- detection ----------

	public function test_real_detection_is_off_without_the_lms_constants(): void {
		$this->assertFalse( defined( 'TUTOR_VERSION' ) );
		$this->assertFalse( ( new Tutor() )->is_active() );
		$this->assertFalse( ( new Lifterlms() )->is_active() );
		$this->assertFalse( ( new Learndash() )->is_active() );
	}

	/**
	 * @dataProvider adapters
	 */
	public function test_inactive_adapter_does_nothing_and_calls_nothing( Lms $adapter ): void {
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$this->assertFalse( $adapter->claims_post( 10 ) );
		$this->assertFalse( $adapter->user_has_access( 5, 10 ) );
		$this->assertFalse( $adapter->is_complete( 5, 10 ) );
		$this->assertFalse( $adapter->mark_complete( 5, 10 ) );
		$this->assertSame( array(), $GLOBALS['tc_calls'] );
	}

	public function adapters(): array {
		return array(
			'tutor'     => array( new Tutor( self::off() ) ),
			'lifterlms' => array( new Lifterlms( self::off() ) ),
			'learndash' => array( new Learndash( self::off() ) ),
		);
	}

	/**
	 * @dataProvider active_adapters
	 */
	public function test_logged_out_user_is_never_given_anything( Lms $adapter ): void {
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$this->assertFalse( $adapter->user_has_access( 0, 10 ) );
		$this->assertFalse( $adapter->mark_complete( 0, 10 ) );
		$this->assertFalse( $adapter->is_complete( 0, 10 ) );
		$this->assertSame( array(), $GLOBALS['tc_calls'], 'Tutor treats user 0 as the current user: never pass it.' );
	}

	public function active_adapters(): array {
		return array(
			'tutor'     => array( new Tutor( self::on() ) ),
			'lifterlms' => array( new Lifterlms( self::on() ) ),
			'learndash' => array( new Learndash( self::on() ) ),
		);
	}

	public function test_slugs(): void {
		$this->assertSame( 'tutor', ( new Tutor() )->slug() );
		$this->assertSame( 'lifterlms', ( new Lifterlms() )->slug() );
		$this->assertSame( 'learndash', ( new Learndash() )->slug() );
	}

	// ---------- Tutor ----------

	public function test_tutor_claims_lesson_only_when_tutor_finds_its_course(): void {
		$t                            = new Tutor( self::on() );
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$GLOBALS['tc_post_types'][11] = 'post';
		$GLOBALS['tc_stub']['tutor_utils()->get_course_id_by_lesson'] = 0;
		$this->assertFalse( $t->claims_post( 10 ), 'A `lesson` without a Tutor course (e.g. a LifterLMS lesson) is not Tutor\'s.' );
		$GLOBALS['tc_stub']['tutor_utils()->get_course_id_by_lesson'] = 77;
		$this->assertTrue( $t->claims_post( 10 ) );
		$this->assertFalse( $t->claims_post( 11 ), 'Wrong post type never reaches Tutor.' );
		$this->assertSame( array( array( 10 ), array( 10 ) ), \tc_calls( 'tutor_utils()->get_course_id_by_lesson' ) );
	}

	public function test_tutor_access_is_enrollment_in_the_lessons_course(): void {
		$t                            = new Tutor( self::on() );
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$GLOBALS['tc_stub']['tutor_utils()->get_course_id_by_lesson'] = 77;
		$GLOBALS['tc_stub']['tutor_utils()->is_enrolled']             = false;
		$this->assertFalse( $t->user_has_access( 5, 10 ) );
		$GLOBALS['tc_stub']['tutor_utils()->is_enrolled'] = (object) array( 'ID' => 900 );
		$this->assertTrue( $t->user_has_access( 5, 10 ) );
		$this->assertSame( array( 77, 5 ), \tc_calls( 'tutor_utils()->is_enrolled' )[0], 'is_enrolled( $course_id, $user_id )' );
	}

	public function test_tutor_mark_complete_uses_lesson_model_and_never_the_redirecting_hook(): void {
		$t                            = new Tutor( self::on() );
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$GLOBALS['tc_stub']['tutor_utils()->get_course_id_by_lesson'] = 77;
		$GLOBALS['tc_stub']['tutor_utils()->is_enrolled']             = (object) array( 'ID' => 900 );
		$GLOBALS['tc_stub']['tutor_utils()->is_completed_lesson']     = false;

		$this->assertFalse( $t->is_complete( 5, 10 ) );
		$this->assertTrue( $t->mark_complete( 5, 10 ) );
		$this->assertSame( array( array( 10, 5 ) ), \tc_calls( 'LessonModel::mark_lesson_complete' ), 'mark_lesson_complete( $lesson_id, $user_id )' );
		$this->assertSame( array( 10, 5 ), \tc_calls( 'tutor_utils()->is_completed_lesson' )[0], 'is_completed_lesson( $lesson_id, $user_id )' );
		$this->assertTrue( $t->is_complete( 5, 10 ) );
		foreach ( $GLOBALS['tc_calls'] as $call ) {
			$this->assertStringNotContainsString( 'tutor_lesson_completed_after', $call[0] );
		}
	}

	public function test_tutor_mark_complete_refuses_not_enrolled(): void {
		$t                            = new Tutor( self::on() );
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$GLOBALS['tc_stub']['tutor_utils()->get_course_id_by_lesson'] = 77;
		$GLOBALS['tc_stub']['tutor_utils()->is_enrolled']             = false;
		$this->assertFalse( $t->mark_complete( 5, 10 ) );
		$this->assertSame( array(), \tc_calls( 'LessonModel::mark_lesson_complete' ) );
	}

	// ---------- LifterLMS ----------

	public function test_lifterlms_claims_lesson_by_parent_course(): void {
		$l                            = new Lifterlms( self::on() );
		$GLOBALS['tc_post_types'][20] = 'lesson';
		$GLOBALS['tc_post_types'][21] = 'lesson';
		$GLOBALS['tc_stub']['llms_parent_course'] = array( 20 => 300, 21 => 0 );
		$this->assertTrue( $l->claims_post( 20 ) );
		$this->assertFalse( $l->claims_post( 21 ), 'A `lesson` with no LifterLMS parent course (e.g. Tutor\'s) is not LifterLMS\'s.' );
		$this->assertFalse( $l->claims_post( 22 ) );
	}

	public function test_lifterlms_access_and_completion_calls(): void {
		$l                            = new Lifterlms( self::on() );
		$GLOBALS['tc_post_types'][20] = 'lesson';
		$GLOBALS['tc_stub']['llms_parent_course']            = array( 20 => 300 );
		$GLOBALS['tc_stub']['llms_is_user_enrolled']         = true;
		$GLOBALS['tc_stub']['llms_is_complete']              = false;
		$GLOBALS['tc_stub']['llms_can_user_complete_lesson'] = true;
		$GLOBALS['tc_stub']['llms_mark_complete']            = true;

		$this->assertTrue( $l->user_has_access( 5, 20 ) );
		$this->assertSame( array( 5, 300 ), \tc_calls( 'llms_is_user_enrolled' )[0], 'llms_is_user_enrolled( $user_id, $course_id )' );
		$this->assertFalse( $l->is_complete( 5, 20 ) );
		$this->assertSame( array( 5, 20, 'lesson' ), \tc_calls( 'llms_is_complete' )[0], "llms_is_complete( \$user_id, \$lesson_id, 'lesson' )" );

		$this->assertTrue( $l->mark_complete( 5, 20 ) );
		$can = \tc_calls( 'llms_can_user_complete_lesson' );
		$this->assertCount( 1, $can );
		$this->assertSame( 5, $can[0][0] );
		$this->assertInstanceOf( \LLMS_Lesson::class, $can[0][1] );
		$this->assertSame(
			array( array( 5, 20, 'lesson', 'transcodely_video_completed' ) ),
			\tc_calls( 'llms_mark_complete' ),
			"llms_mark_complete( \$user_id, \$lesson_id, 'lesson', 'transcodely_video_completed' )"
		);
	}

	public function test_lifterlms_respects_can_user_complete_lesson(): void {
		$l                            = new Lifterlms( self::on() );
		$GLOBALS['tc_post_types'][20] = 'lesson';
		$GLOBALS['tc_stub']['llms_parent_course']            = array( 20 => 300 );
		$GLOBALS['tc_stub']['llms_can_user_complete_lesson'] = false; // Drip-locked or prerequisites missing.
		$this->assertFalse( $l->mark_complete( 5, 20 ) );
		$this->assertSame( array(), \tc_calls( 'llms_mark_complete' ) );
	}

	// ---------- LearnDash (untested against the real plugin) ----------

	public function test_learndash_lesson_and_topic_calls(): void {
		$d                            = new Learndash( self::on() );
		$GLOBALS['tc_post_types'][30] = 'sfwd-lessons';
		$GLOBALS['tc_post_types'][31] = 'sfwd-topic';
		$GLOBALS['tc_post_types'][32] = 'lesson';
		$GLOBALS['tc_stub']['learndash_get_course_id']      = 400;
		$GLOBALS['tc_stub']['sfwd_lms_has_access']          = true;
		$GLOBALS['tc_stub']['learndash_is_lesson_complete'] = false;
		$GLOBALS['tc_stub']['learndash_is_topic_complete']  = false;

		$this->assertTrue( $d->claims_post( 30 ) );
		$this->assertTrue( $d->claims_post( 31 ) );
		$this->assertFalse( $d->claims_post( 32 ) );

		$this->assertTrue( $d->user_has_access( 5, 30 ) );
		$this->assertSame( array( 400, 5 ), \tc_calls( 'sfwd_lms_has_access' )[0], 'sfwd_lms_has_access( $course_id, $user_id )' );

		$this->assertFalse( $d->is_complete( 5, 30 ) );
		$this->assertSame( array( 5, 30, 400 ), \tc_calls( 'learndash_is_lesson_complete' )[0] );
		$this->assertFalse( $d->is_complete( 5, 31 ) );
		$this->assertSame( array( 5, 31, 400 ), \tc_calls( 'learndash_is_topic_complete' )[0] );

		$this->assertTrue( $d->mark_complete( 5, 31 ) );
		$this->assertSame( array( array( 5, 31, false, 400 ) ), \tc_calls( 'learndash_process_mark_complete' ), 'learndash_process_mark_complete( $user_id, $post_id, false, $course_id )' );
	}

	public function test_learndash_no_access_no_mark(): void {
		$d                            = new Learndash( self::on() );
		$GLOBALS['tc_post_types'][30] = 'sfwd-lessons';
		$GLOBALS['tc_stub']['learndash_get_course_id'] = 400;
		$GLOBALS['tc_stub']['sfwd_lms_has_access']     = false;
		$this->assertFalse( $d->mark_complete( 5, 30 ) );
		$this->assertSame( array(), \tc_calls( 'learndash_process_mark_complete' ) );
	}

	// ---------- Registry ----------

	public function test_registry_returns_only_active_adapters(): void {
		$tutor = new Tutor( self::off() );
		$llms  = new Lifterlms( self::on() );
		$ld    = new Learndash( self::off() );
		Registry::use_adapters( array( $tutor, $llms, $ld ) );
		$this->assertSame( array( $llms ), Registry::active() );
	}

	public function test_registry_default_has_nothing_active_without_the_lms_plugins(): void {
		$this->assertCount( 3, Registry::all() );
		$this->assertSame( array(), Registry::active() );
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$this->assertNull( Registry::adapter_for_post( 10 ) );
	}

	public function test_registry_routes_shared_lesson_post_type_by_ownership(): void {
		// Both LMS active, both use post type `lesson`: lesson 10 is Tutor's, lesson 20 LifterLMS's.
		$tutor = new Tutor( self::on() );
		$llms  = new Lifterlms( self::on() );
		Registry::use_adapters( array( $tutor, $llms ) );
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$GLOBALS['tc_post_types'][20] = 'lesson';
		$GLOBALS['tc_stub']['llms_parent_course'] = array( 20 => 300 );

		$GLOBALS['tc_stub']['tutor_utils()->get_course_id_by_lesson'] = 77;
		$this->assertSame( $tutor, Registry::adapter_for_post( 10 ) );

		$GLOBALS['tc_stub']['tutor_utils()->get_course_id_by_lesson'] = 0;
		$this->assertSame( $llms, Registry::adapter_for_post( 20 ) );
		$this->assertNull( Registry::adapter_for_post( 0 ) );
	}

	public function test_registry_skips_inactive_adapter_that_would_claim(): void {
		$tutor = new Tutor( self::off() );
		Registry::use_adapters( array( $tutor ) );
		$GLOBALS['tc_post_types'][10] = 'lesson';
		$GLOBALS['tc_stub']['tutor_utils()->get_course_id_by_lesson'] = 77;
		$this->assertNull( Registry::adapter_for_post( 10 ) );
	}
}
