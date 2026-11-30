<?php
/**
 * With WooCommerce or MemberPress absent, `purchased` / `member` embeds fail closed:
 * nobody but the post's editors may watch, and no token is minted. Runs in every mode
 * where the matching plugin is not loaded.
 *
 * @package Transcodely
 */

// phpcs:disable WordPress.Files.FileName

namespace Transcodely\WP\Tests\Commerce;

use Transcodely\WP\Access;
use Transcodely\WP\Commerce\Gate;
use Transcodely\WP\Commerce\Memberpress;
use Transcodely\WP\Commerce\Registry;
use Transcodely\WP\Commerce\Woocommerce;
use Transcodely\WP\Completion;
use Transcodely\WP\Tests\Test_Case;

final class CommerceAbsentTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		$this->configure();
	}

	public function tear_down() {
		Registry::use_gates( null );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * @return array
	 */
	public function rules(): array {
		return array(
			'purchased without WooCommerce' => array( 'purchased', 'products', 'woocommerce' ),
			'member without MemberPress'    => array( 'member', 'memberships', 'memberpress-stub' ),
		);
	}

	private function skip_if_present( string $mode ): void {
		if ( $mode === TRANSCODELY_TEST_LMS || ( 'woocommerce' === $mode && TRANSCODELY_TEST_WOOCOMMERCE ) ) {
			$this->markTestSkipped( 'The plugin is loaded in this mode.' );
		}
	}

	/**
	 * @dataProvider rules
	 */
	public function test_plugin_absent_denies_and_mints_nothing( string $rule, string $attr, string $mode ): void {
		$this->skip_if_present( $mode );
		$this->assertFalse( 'purchased' === $rule ? ( new Woocommerce() )->is_active() : ( new Memberpress() )->is_active() );
		$shortcode = '[transcodely id="' . self::VIDEO_ID . '" access="' . $rule . '" ' . $attr . '="1,2,3"]';
		$this->make_current_post( $shortcode );

		$html = do_shortcode( $shortcode );
		$this->assertStringContainsString( 'transcodely-embed--locked', $html, 'logged out: login prompt' );
		$this->assertNull( $this->token_in( $html ) );

		foreach ( array( 'subscriber', 'author', 'contributor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$html = do_shortcode( $shortcode );
			$this->assertStringContainsString( 'transcodely-embed--denied', $html, $role );
			$this->assertStringNotContainsString( '<iframe', $html );
			$this->assertNull( $this->token_in( $html ) );
			$this->assertNoSecrets( $html );
		}
	}

	/**
	 * @dataProvider rules
	 */
	public function test_post_editor_may_preview_even_without_the_plugin( string $rule, string $attr, string $mode ): void {
		$this->skip_if_present( $mode );
		$shortcode = '[transcodely id="' . self::VIDEO_ID . '" access="' . $rule . '" ' . $attr . '="1"]';
		$this->make_current_post( $shortcode );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertStringContainsString( '<iframe', do_shortcode( $shortcode ) );
	}

	/**
	 * @dataProvider rules
	 */
	public function test_a_filter_can_still_decide( string $rule, string $attr, string $mode ): void {
		$this->skip_if_present( $mode );
		$seen   = array();
		$filter = static function ( $decision, $resolved, $user_id, $post_id, $ids = array() ) use ( &$seen ) {
			$seen = array( $resolved, $ids );
			return $decision;
		};
		add_filter( 'transcodely_access_decision', $filter, 10, 5 );
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertSame( Access::DENIED, Access::check( $rule, '', $user, 0, array( $attr => '9, 3' ) ) );
		remove_filter( 'transcodely_access_decision', $filter, 10 );
		$this->assertSame( array( $rule, array( 3, 9 ) ), $seen, 'the filter receives the resolved rule and the parsed ids' );
	}

	/**
	 * A shop plugin that throws must deny (no token, the usual message), never fatal or allow,
	 * on the render path and on the lesson-completion path. Runs in every mode.
	 *
	 * @dataProvider rules
	 */
	public function test_a_gate_that_throws_denies_instead_of_failing( string $rule, string $attr, string $mode ): void {
		$throwing = new class() implements Gate {
			public $calls = 0;
			public function slug(): string {
				return 'throws';
			}
			public function is_active(): bool {
				return true;
			}
			public function user_has_any( int $user_id, array $ids ): bool {
				++$this->calls;
				throw new \RuntimeException( 'shop database is down' );
			}
		};
		Registry::use_gates( array( $rule => $throwing ) );

		$shortcode = '[transcodely id="' . self::VIDEO_ID . '" access="' . $rule . '" ' . $attr . '="7"]';
		$post_id   = $this->make_current_post( $shortcode );
		$user      = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user );

		$html = do_shortcode( $shortcode );
		$this->assertSame( 1, $throwing->calls, 'the gate was really asked' );
		$this->assertStringContainsString( 'transcodely-embed--denied', $html );
		$this->assertStringContainsString( 'purchased' === $rule ? 'This video is for customers who bought it.' : 'This video is for members.', $html );
		$this->assertStringNotContainsString( '<iframe', $html );
		$this->assertNull( $this->token_in( $html ) );
		$this->assertStringNotContainsString( 'shop database is down', $html );

		$embed = array(
			'access'      => $rule,
			'capability'  => '',
			'products'    => array( 7 ),
			'memberships' => array( 7 ),
		);
		$this->assertFalse( Completion::embed_allows( $embed, $user, $post_id ) );
		$this->assertSame( 2, $throwing->calls );
	}

	public function test_auto_never_means_purchased_or_member(): void {
		$post = self::factory()->post->create();
		$this->assertSame( Access::EVERYONE, Access::resolve_rule( Access::AUTO, $post ) );
		$this->assertSame( Access::AUTO, Access::normalize_rule( 'bought' ), 'unknown names stay auto' );
	}

	public function test_completion_refuses_without_the_plugin(): void {
		if ( TRANSCODELY_TEST_WOOCOMMERCE ) {
			$this->markTestSkipped( 'WooCommerce is loaded in this mode.' );
		}
		$user  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$embed = array(
			'access'      => 'purchased',
			'capability'  => '',
			'products'    => array( 1 ),
			'memberships' => array(),
		);
		$this->assertFalse( Completion::embed_allows( $embed, $user, self::factory()->post->create() ) );
	}
}
