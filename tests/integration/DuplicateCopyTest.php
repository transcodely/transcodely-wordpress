<?php
/**
 * Two copies of the plugin installed side by side: the `transcodely` folder of the 0.1.0 and
 * 0.1.1 zips and the `transcodely-video` folder of 0.1.2 and the wordpress.org directory.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

/**
 * Duplicate copies.
 */
class DuplicateCopyTest extends Test_Case {

	const NOTICE = 'Two copies of Transcodely Video are installed. Deactivate the older one.';

	public function tear_down() {
		remove_action( 'admin_notices', 'transcodely_duplicate_copy_notice' );
		parent::tear_down();
	}

	/**
	 * The main file of a second copy, loaded after this one: no "constant already defined"
	 * warnings (PHPUnit turns warnings into errors), and it registers the notice.
	 */
	public function test_a_second_copy_loads_without_warnings_and_registers_the_notice(): void {
		remove_action( 'admin_notices', 'transcodely_duplicate_copy_notice' );
		include dirname( __DIR__, 2 ) . '/transcodely.php';
		$this->assertNotFalse( has_action( 'admin_notices', 'transcodely_duplicate_copy_notice' ) );
	}

	public function test_the_notice_shows_to_plugin_managers_when_two_copies_are_active(): void {
		update_option( 'active_plugins', array( 'transcodely-video/transcodely.php', 'transcodely/transcodely.php' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( self::NOTICE, $this->notice() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->notice() );
	}

	public function test_no_notice_with_one_copy(): void {
		update_option( 'active_plugins', array( 'transcodely-video/transcodely.php', 'akismet/akismet.php', 'other/transcodely-helper.php' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '', $this->notice() );
	}

	/**
	 * Rendered notice.
	 *
	 * @return string
	 */
	private function notice(): string {
		$this->assertTrue( function_exists( 'transcodely_duplicate_copy_notice' ), 'the notice callback exists' );
		ob_start();
		transcodely_duplicate_copy_notice();
		return (string) ob_get_clean();
	}
}
