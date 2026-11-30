<?php
/**
 * Settings page, saving, Test connection.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Api_Client;
use Transcodely\WP\Settings;

/**
 * Thrown by the wp_redirect filter so handlers do not exit.
 */
class Redirect_Exception extends \Exception {
}

/**
 * Settings behaviour.
 */
class SettingsTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		$_POST    = array();
		$_REQUEST = array();
	}

	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Wp_redirect filter.
	 *
	 * @param string $location Location.
	 * @throws Redirect_Exception Always.
	 */
	public function stop_redirect( $location ) {
		throw new Redirect_Exception( $location );
	}

	private function admin() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	private function render_page() {
		ob_start();
		try {
			Settings::render_page();
		} catch ( \Exception $e ) {
			ob_end_clean();
			throw $e;
		}
		return (string) ob_get_clean();
	}

	private function post_form( array $fields, $action = Settings::SAVE_ACTION, $nonce = true ) {
		$_POST = array( 'transcodely' => wp_slash( $fields ) );
		if ( $nonce ) {
			$_POST['_wpnonce']    = wp_create_nonce( $action );
			$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		}
	}

	// --- page -------------------------------------------------------------

	public function test_page_never_prints_secrets() {
		$this->configure();
		$this->admin();
		$html = $this->render_page();

		$this->assertStringContainsString( 'Saved (ends in …' . substr( self::API_KEY, -4 ) . ')', $html );
		$this->assertStringContainsString( 'Saved (ends in …' . substr( self::SECRET, -4 ) . ')', $html );
		$this->assertStringContainsString( 'name="transcodely[api_key]" value=""', $html );
		$this->assertStringContainsString( 'name="transcodely[signing_secret]" value=""', $html );
		$this->assertStringContainsString( self::KEY_ID, $html, 'the key id is not secret and is shown' );
		$this->assertStringContainsString( '_wpnonce', $html );
		$this->assertNoSecrets( $html );
	}

	public function test_page_requires_manage_options() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		$this->render_page();
	}

	public function test_settings_page_is_registered() {
		$this->admin();
		Settings::add_page();
		$this->assertNotEmpty( menu_page_url( Settings::PAGE_SLUG, false ) );
		$this->assertSame( 10, has_action( 'admin_menu', array( Settings::class, 'add_page' ) ) );
	}

	// --- save -------------------------------------------------------------

	public function test_empty_submit_keeps_secrets() {
		$this->configure();
		$errors = Settings::save(
			array(
				'submitted'      => '1',
				'api_key'        => '',
				'signing_key_id' => self::KEY_ID,
				'signing_secret' => '',
				'token_ttl'      => '7200',
			)
		);
		$this->assertSame( array(), $errors );
		$this->assertSame( self::API_KEY, Settings::api_key() );
		$this->assertSame( self::SECRET, Settings::signing_secret() );
		$this->assertSame( 7200, Settings::token_ttl() );
	}

	public function test_new_values_replace_and_clear_removes() {
		$this->configure();
		Settings::save(
			array(
				'api_key'        => 'ak_new_0123456789abcdef',
				'signing_secret' => 'pss_EXAMPLEnewSecretFixtureNotReal000002',
			)
		);
		$this->assertSame( 'ak_new_0123456789abcdef', Settings::api_key() );
		$this->assertSame( 'pss_EXAMPLEnewSecretFixtureNotReal000002', Settings::signing_secret() );

		Settings::save(
			array(
				'api_key_clear'        => '1',
				'signing_secret_clear' => '1',
			)
		);
		$this->assertSame( '', Settings::api_key() );
		$this->assertSame( '', Settings::signing_secret() );
	}

	public function test_secrets_are_not_autoloaded() {
		$this->configure( array( Settings::OPT_API_KEY => null ) );
		Settings::save(
			array(
				'api_key'        => 'ak_auto_0123456789abcdef',
				'signing_secret' => 'pss_EXAMPLEnewSecretFixtureNotReal000002',
			)
		);
		global $wpdb;
		foreach ( array( Settings::OPT_API_KEY, Settings::OPT_SECRET ) as $option ) {
			$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->assertContains( $autoload, array( 'no', 'off' ), $option . ' must not autoload' );
		}
	}

	public function test_invalid_values_are_rejected_and_old_kept() {
		$this->configure();
		$errors = Settings::save(
			array(
				'api_key'         => 'sk_wrong',
				'signing_key_id'  => 'nope',
				'signing_secret'  => 'not-a-secret',
				'token_ttl'       => '999999',
				'api_base_url'    => 'http://evil.example.com',
				'player_base_url' => 'javascript:alert(1)',
			)
		);
		$this->assertSame( array( 'api_key', 'api_base_url', 'player_base_url', 'signing_key_id', 'signing_secret', 'token_ttl' ), array_keys( $errors ) );
		$this->assertSame( self::API_KEY, Settings::api_key() );
		$this->assertSame( self::KEY_ID, Settings::signing_key_id() );
		$this->assertSame( self::SECRET, Settings::signing_secret() );
		$this->assertSame( 14400, Settings::token_ttl() );
		$this->assertSame( Api_Client::DEFAULT_BASE_URL, Settings::api_base_url() );
		$this->assertSame( 'https://play.transcodely.com', Settings::player_base_url() );
	}

	public function test_overlay_checkbox_and_template() {
		Settings::save(
			array(
				'submitted'        => '1',
				'overlay_enabled'  => '1',
				'overlay_template' => '{user_login} <b>x</b>',
			)
		);
		$this->assertTrue( Settings::overlay_enabled() );
		$this->assertSame( '{user_login} x', Settings::overlay_template() );

		Settings::save( array( 'submitted' => '1' ) );
		$this->assertFalse( Settings::overlay_enabled(), 'an unticked box turns it off' );
	}

	public function test_handle_save_rejects_missing_nonce() {
		$this->configure();
		$this->admin();
		$this->post_form( array( 'api_key' => 'ak_attacker_0123456789' ), Settings::SAVE_ACTION, false );
		try {
			Settings::handle_save();
			$this->fail( 'expected wp_die' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( self::API_KEY, Settings::api_key() );
		}
	}

	public function test_handle_save_rejects_wrong_nonce() {
		$this->configure();
		$this->admin();
		$this->post_form( array( 'api_key' => 'ak_attacker_0123456789' ), Settings::TEST_ACTION );
		try {
			Settings::handle_save();
			$this->fail( 'expected wp_die' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( self::API_KEY, Settings::api_key() );
		}
	}

	public function test_handle_save_rejects_users_without_manage_options() {
		$this->configure();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->post_form( array( 'api_key' => 'ak_attacker_0123456789' ) );
		try {
			Settings::handle_save();
			$this->fail( 'expected wp_die' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( self::API_KEY, Settings::api_key() );
		}
	}

	public function test_handle_save_with_nonce_and_capability_saves_and_redirects() {
		$this->configure();
		$this->admin();
		$this->post_form(
			array(
				'submitted' => '1',
				'api_key'   => 'ak_admin_0123456789abcdef',
			)
		);
		try {
			Settings::handle_save();
			$this->fail( 'expected redirect' );
		} catch ( Redirect_Exception $e ) {
			$this->assertStringContainsString( 'page=transcodely', $e->getMessage() );
			$this->assertStringContainsString( 'transcodely_saved=1', $e->getMessage() );
			$this->assertStringNotContainsString( 'ak_admin', $e->getMessage() );
		}
		$this->assertSame( 'ak_admin_0123456789abcdef', Settings::api_key() );
	}

	// --- finding 6: the key must not follow a changed API host -------------

	public function test_changing_api_host_without_new_key_clears_the_key() {
		$this->configure();
		$notices = array();
		Settings::save( array( 'api_base_url' => 'https://api.other-host.example' ), $notices );
		$this->assertSame( 'https://api.other-host.example', Settings::api_base_url() );
		$this->assertSame( '', Settings::api_key(), 'the saved key is not sent to a new host' );
		$this->assertArrayHasKey( 'api_key_cleared', $notices );

		// And nothing is sent anywhere afterwards.
		$result = Settings::test_connection( Api_Client::from_settings() );
		$this->assertFalse( $result['ok'] );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_changing_api_host_with_new_key_keeps_the_new_key() {
		$this->configure();
		$notices = array();
		Settings::save(
			array(
				'api_base_url' => 'https://api.other-host.example',
				'api_key'      => 'ak_for_other_host_0123456789',
			),
			$notices
		);
		$this->assertSame( 'ak_for_other_host_0123456789', Settings::api_key() );
		$this->assertSame( array(), $notices );
	}

	public function test_same_host_resubmitted_keeps_the_key() {
		$this->configure();
		$notices = array();
		Settings::save( array( 'api_base_url' => 'https://api.transcodely.com/' ), $notices );
		$this->assertSame( self::API_KEY, Settings::api_key() );
		$this->assertSame( array(), $notices );
	}

	public function test_cleared_key_notice_is_shown_after_redirect() {
		$this->configure();
		$this->admin();
		$this->post_form( array( 'api_base_url' => 'https://api.other-host.example' ) );
		try {
			Settings::handle_save();
			$this->fail( 'expected redirect' );
		} catch ( Redirect_Exception $e ) {
			$this->assertStringContainsString( 'transcodely_key_cleared=1', $e->getMessage() );
			parse_str( (string) wp_parse_url( $e->getMessage(), PHP_URL_QUERY ), $query );
		}
		$_GET = $query;
		$html = $this->render_page();
		$_GET = array();
		$this->assertStringContainsString( 'API address changed', $html );
	}

	public function test_plain_http_only_for_localhost() {
		$this->assertNull( Settings::sanitize_base_url( 'http://api.transcodely.test' ) );
		$this->assertNull( Settings::sanitize_base_url( 'http://localhost.evil.example' ) );
		$this->assertSame( 'http://localhost:8080', Settings::sanitize_base_url( 'http://localhost:8080/' ) );
		$this->assertSame( 'http://127.0.0.1:8080', Settings::sanitize_base_url( 'http://127.0.0.1:8080' ) );
		$this->assertSame( 'https://api.transcodely.test', Settings::sanitize_base_url( 'https://api.transcodely.test' ) );
	}

	// --- test connection --------------------------------------------------

	public function test_connection_success() {
		$this->configure();
		$this->queue_response(
			200,
			array(
				'videos'      => array( array( 'id' => self::VIDEO_ID ) ),
				'total_count' => 12,
			)
		);
		$result = Settings::test_connection( Api_Client::from_settings() );
		$this->assertTrue( $result['ok'] );
		$this->assertStringContainsString( '12 videos', $result['message'] );

		$this->assertCount( 1, $this->http_requests );
		$request = $this->http_requests[0];
		$this->assertSame( 'https://api.transcodely.com/transcodely.v1.VideoService/List', $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( '{"page_size":1}', $request['args']['body'] );
		$this->assertSame( 'Bearer ' . self::API_KEY, $request['args']['headers']['Authorization'] );
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assertGreaterThan( 0, $request['args']['timeout'] );
		$this->assertNoSecrets( $result['message'] );
	}

	public function test_connection_failure_is_plain() {
		$this->configure();
		$this->queue_response( 401, '{"code":"unauthenticated","message":"invalid API key"}' );
		$result = Settings::test_connection( Api_Client::from_settings() );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'Connection failed: invalid API key (HTTP 401)', $result['message'] );
	}

	public function test_connection_makes_no_request_without_key() {
		$this->configure( array( Settings::OPT_API_KEY => null ) );
		$result = Settings::test_connection( Api_Client::from_settings() );
		$this->assertFalse( $result['ok'] );
		$this->assertCount( 0, $this->http_requests );
	}

	public function test_connection_handler_checks_nonce_and_capability_then_shows_result() {
		$this->configure();
		$this->admin();

		$_POST = array();
		try {
			Settings::handle_test_connection();
			$this->fail( 'expected wp_die without nonce' );
		} catch ( \WPDieException $e ) {
			$this->assertCount( 0, $this->http_requests );
		}

		$this->post_form( array(), Settings::TEST_ACTION );
		$this->queue_response(
			200,
			array(
				'videos'      => array(),
				'total_count' => 0,
			)
		);
		try {
			Settings::handle_test_connection();
			$this->fail( 'expected redirect' );
		} catch ( Redirect_Exception $e ) {
			$this->assertCount( 1, $this->http_requests );
		}
		$html = $this->render_page();
		$this->assertStringContainsString( 'Connected.', $html );
		$this->assertNoSecrets( $html );
	}

	public function test_no_http_calls_without_a_key_on_ordinary_requests() {
		$this->configure( array( Settings::OPT_API_KEY => null ) );
		$this->make_current_post( '[transcodely id="' . self::VIDEO_ID . '"]' );
		$this->admin();
		$this->render_page();
		apply_filters( 'the_content', get_post()->post_content );
		$this->assertCount( 0, $this->http_requests );
	}
}
