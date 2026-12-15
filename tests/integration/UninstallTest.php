<?php
/**
 * Uninstall removes the plugin's options.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Rest;
use Transcodely\WP\Settings;

/**
 * Uninstall. Settings::option_names() is the list of record; uninstall.php
 * keeps its own copy (the plugin is not loaded during uninstall), and this
 * test fails if the two drift apart.
 */
class UninstallTest extends Test_Case {

	/**
	 * Delete on one copy while another copy (other folder, same main file) is installed: the
	 * options belong to both, so nothing is removed.
	 */
	public function test_uninstall_keeps_the_data_while_another_copy_is_installed() {
		$this->configure();
		set_transient( 'transcodely_uploads_7', array( 'vid_x' ), 600 );
		$this->fake_installed_plugins( array( 'transcodely-video/transcodely.php', 'transcodely/transcodely.php' ) );

		$this->run_uninstall();

		foreach ( array( Settings::OPT_API_KEY, Settings::OPT_KEY_ID, Settings::OPT_SECRET ) as $option ) {
			$this->assertNotFalse( get_option( $option ), $option . ' kept' );
		}
		wp_cache_delete( '_transient_transcodely_uploads_7', 'options' );
		$this->assertNotFalse( get_option( '_transient_transcodely_uploads_7' ), 'transients kept' );
		$this->assertSame( 'transcodely/transcodely.php', transcodely_uninstall_other_copy( 'transcodely-video/transcodely.php' ) );
		$this->assertSame( 'transcodely-video/transcodely.php', transcodely_uninstall_other_copy( 'transcodely/transcodely.php' ) );
	}

	/**
	 * WordPress defines WP_UNINSTALL_PLUGIN once per request, from the first plugin of a bulk
	 * Delete. With another plugin first, this copy (still on disk, so listed by get_plugins())
	 * must not mistake itself for a second copy.
	 */
	public function test_bulk_delete_after_another_plugin_still_cleans_up() {
		$this->configure();
		$self = basename( dirname( __DIR__, 2 ) ) . '/transcodely.php';
		$this->fake_installed_plugins( array( 'aaa-dummy/aaa-dummy.php', $self ) );

		$this->run_uninstall();

		$this->assertNotSame( dirname( $self ), dirname( WP_UNINSTALL_PLUGIN ), 'the constant names another plugin' );
		foreach ( array( Settings::OPT_API_KEY, Settings::OPT_KEY_ID, Settings::OPT_SECRET ) as $option ) {
			$this->assertFalse( get_option( $option ), $option . ' deleted' );
		}
	}

	public function test_another_plugin_with_a_different_main_file_does_not_count() {
		$this->run_uninstall_definitions();
		$this->fake_installed_plugins( array( 'transcodely-video/transcodely.php', 'akismet/akismet.php', 'transcodely-tools/tools.php' ) );
		$this->assertSame( '', transcodely_uninstall_other_copy( 'transcodely-video/transcodely.php' ) );
	}

	/**
	 * Make get_plugins() list these plugin files.
	 *
	 * @param string[] $files Plugin basenames.
	 */
	private function fake_installed_plugins( array $files ) {
		$plugins = array();
		foreach ( $files as $file ) {
			$plugins[ $file ] = array( 'Name' => 'transcodely.php' === basename( $file ) ? 'Transcodely Video' : 'Other' );
		}
		wp_cache_set( 'plugins', array( '' => $plugins ), 'plugins' );
	}

	/**
	 * Include uninstall.php as WordPress does for the transcodely-video copy.
	 */
	private function run_uninstall() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// As in a bulk Delete where another plugin was uninstalled first.
			define( 'WP_UNINSTALL_PLUGIN', 'aaa-dummy/aaa-dummy.php' );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * Load uninstall.php's functions without the deletion (another copy is faked first).
	 */
	private function run_uninstall_definitions() {
		$this->fake_installed_plugins( array( 'transcodely-video/transcodely.php', 'transcodely/transcodely.php' ) );
		$this->run_uninstall();
	}

	public function test_uninstall_deletes_every_option() {
		$this->configure();
		update_option( Settings::OPT_API_BASE, 'https://api.example.test' );
		update_option( Settings::OPT_PLAYER_BASE, 'https://play.example.test' );
		\Transcodely\WP\Viewer::salt();
		set_transient( Rest::CACHE_TRANSIENT, array( 'videos' => array() ), 60 );
		update_option( 'transcodely_vimeo_runs', array( 'run' => 1 ), false );
		set_transient( 'transcodely_vimeo_map_7', array( 'x' => 1 ), 600 );
		set_transient( 'transcodely_test_result_7', array( 'ok' => true ), 120 );
		set_transient( 'transcodely_uploads_7', array( 'vid_x' ), 600 );
		set_transient( 'transcodely_progress_export_7', 'pex_a1b2c3d4e5f6g7', 600 );
		$viewer_user = self::factory()->user->create();
		\Transcodely\WP\Viewer_Index::remember( $viewer_user, \Transcodely\WP\Viewer::id_for_user( $viewer_user ) );
		$this->assertNotFalse( get_user_option( 'transcodely_viewer_id', $viewer_user ) );
		update_option( 'unrelated_option', 'keep' );
		set_transient( 'unrelated_transient', 'keep', 600 );

		foreach ( Settings::option_names() as $option ) {
			$this->assertNotFalse( get_option( $option ), $option . ' set before uninstall' );
		}

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'transcodely-video/transcodely.php' );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';

		foreach ( Settings::option_names() as $option ) {
			$this->assertFalse( get_option( $option ), $option . ' deleted' );
		}
		$this->assertFalse( get_transient( Rest::CACHE_TRANSIENT ) );
		$this->assertFalse( get_option( 'transcodely_vimeo_runs' ) );
		wp_cache_delete( $viewer_user, 'user_meta' );
		$this->assertFalse( get_user_option( 'transcodely_viewer_id', $viewer_user ), 'progress viewer index deleted' );
		foreach ( array( 'transcodely_vimeo_map_7', 'transcodely_test_result_7', 'transcodely_uploads_7', 'transcodely_progress_export_7' ) as $transient ) {
			// Read the database, not this process's object cache.
			wp_cache_delete( '_transient_' . $transient, 'options' );
			wp_cache_delete( '_transient_timeout_' . $transient, 'options' );
			$this->assertFalse( get_option( '_transient_' . $transient ), $transient . ' deleted from the database' );
			$this->assertFalse( get_option( '_transient_timeout_' . $transient ), $transient . ' timeout deleted' );
		}
		$this->assertSame( 'keep', get_option( 'unrelated_option' ) );
		$this->assertSame( 'keep', get_transient( 'unrelated_transient' ) );
	}
}
