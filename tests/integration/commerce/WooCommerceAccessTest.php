<?php
/**
 * The `purchased` access rule with the REAL WooCommerce plugin
 * (bin/test-integration.sh woocommerce = HPOS order tables, woocommerce-legacy = posts-table
 * storage with sync off; WooCommerce 11.3.1 from downloads.wordpress.org).
 *
 * Orders, refunds and status changes go through WooCommerce's own API
 * (wc_create_order, WC_Order::set_status, wc_create_refund).
 *
 * @package Transcodely
 */

// phpcs:disable WordPress.Files.FileName

namespace Transcodely\WP\Tests\Commerce;

use Transcodely\WP\Commerce\Woocommerce;
use Transcodely\WP\Completion;
use Transcodely\WP\Embed_Renderer;
use Transcodely\WP\Tests\Test_Case;
use Transcodely\WP\Viewer;

final class WooCommerceAccessTest extends Test_Case {

	/** @var int */
	private $product;
	/** @var int */
	private $other_product;
	/** @var int */
	private $buyer;
	/** @var int */
	private $stranger;

	public function set_up() {
		parent::set_up();
		if ( ! TRANSCODELY_TEST_WOOCOMMERCE ) {
			$this->markTestSkipped( 'Runs with bin/test-integration.sh woocommerce|woocommerce-legacy.' );
		}
		Woocommerce::flush();
		Completion::use_instance( null );
		$this->configure();
		$this->product       = $this->make_product( 'Video course' );
		$this->other_product = $this->make_product( 'Something else' );
		$this->buyer         = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'buyer@example.com',
			)
		);
		$this->stranger      = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'stranger@example.com',
			)
		);
	}

	public function tear_down() {
		Woocommerce::flush();
		Completion::use_instance( null );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	// ---------- fixtures through WooCommerce's own API ----------

	private function make_product( string $name ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( '10' );
		$product->set_status( 'publish' );
		return (int) $product->save();
	}

	/**
	 * An order for a customer (0 = guest) with one of each product, in a status.
	 *
	 * @param int    $customer_id User id or 0.
	 * @param int[]  $products    Product ids.
	 * @param string $status      Order status.
	 * @param string $email       Billing email.
	 * @return \WC_Order
	 */
	private function order( int $customer_id, array $products, string $status = 'completed', string $email = '' ): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		foreach ( $products as $product_id ) {
			$order->add_product( wc_get_product( $product_id ), 1 );
		}
		if ( '' !== $email ) {
			$order->set_billing_email( $email );
		}
		$order->calculate_totals();
		$order->set_status( $status );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	private function line_item_id( \WC_Order $order, int $product_id ): int {
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( (int) $item->get_product_id() === $product_id ) {
				return (int) $item_id;
			}
		}
		$this->fail( 'line item not found' );
	}

	private function refund( \WC_Order $order, array $product_ids, $amount = null ) {
		$lines = array();
		$total = 0.0;
		foreach ( $product_ids as $product_id ) {
			$item_id           = $this->line_item_id( $order, $product_id );
			$item              = $order->get_item( $item_id );
			$lines[ $item_id ] = array(
				'qty'          => $item->get_quantity(),
				'refund_total' => (float) $item->get_total(),
			);
			$total            += (float) $item->get_total();
		}
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => null === $amount ? $total : $amount,
				'line_items' => $lines,
			)
		);
		$this->assertNotWPError( $refund );
		return wc_get_order( $order->get_id() );
	}

	private function shortcode( array $products = null ): string {
		$products = null === $products ? array( $this->product ) : $products;
		return '[transcodely id="' . self::VIDEO_ID . '" access="purchased" products="' . implode( ',', $products ) . '"]';
	}

	private function render_as( int $user_id, string $shortcode = null ): string {
		$shortcode = null === $shortcode ? $this->shortcode() : $shortcode;
		$this->make_current_post( $shortcode );
		wp_set_current_user( $user_id );
		return do_shortcode( $shortcode );
	}

	private function assertPlayerWithToken( string $html, int $user_id ): void {
		$this->assertStringContainsString( '<iframe', $html );
		$token = $this->token_in( $html );
		$this->assertNotNull( $token, 'a buyer gets a token' );
		$this->assertTokenSigned( $token );
		$claims = $this->token_claims( $token );
		$this->assertSame( self::VIDEO_ID, $claims['vid'] );
		$this->assertSame( Viewer::id_for_user( $user_id ), $claims['sub'] );
		$this->assertNoSecrets( $html );
	}

	private function assertNotBought( string $html ): void {
		$this->assertStringNotContainsString( '<iframe', $html );
		$this->assertStringContainsString( 'transcodely-embed--denied', $html );
		$this->assertStringContainsString( 'This video is for customers who bought it.', $html );
		$this->assertNull( $this->token_in( $html ) );
		$this->assertStringNotContainsString( 'ptk_', $html );
		$this->assertNoSecrets( $html );
	}

	// ---------- the rule ----------

	public function test_woocommerce_is_the_real_plugin(): void {
		$this->assertTrue( defined( 'WC_VERSION' ) );
		$this->assertSame( '11.3.1', WC_VERSION );
		$this->assertTrue( ( new Woocommerce() )->is_active() );
	}

	public function test_the_order_store_is_the_one_this_mode_pins(): void {
		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$this->assertSame( 'woocommerce' === TRANSCODELY_TEST_LMS, $hpos, 'woocommerce = HPOS, woocommerce-legacy = posts' );
		$order = $this->order( $this->buyer, array( $this->product ) );
		global $wpdb;
		$table = \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::get_orders_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$in_hpos = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $order->get_id() ) );
		if ( $hpos ) {
			$this->assertSame( 1, $in_hpos, 'the order lives in the HPOS table' );
			$this->assertNotSame( 'shop_order', get_post_type( $order->get_id() ) );
		} else {
			$this->assertSame( 0, $in_hpos, 'no HPOS row with sync off' );
			$this->assertSame( 'shop_order', get_post_type( $order->get_id() ) );
		}
	}

	public function test_order_changes_clear_the_per_request_memo(): void {
		foreach ( array( 'woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_order_status_changed', 'woocommerce_order_refunded' ) as $hook ) {
			$this->assertNotFalse( has_action( $hook, array( Woocommerce::class, 'flush' ) ), $hook );
		}
	}

	public function test_buyer_sees_the_player_with_a_token(): void {
		$this->order( $this->buyer, array( $this->product ) );
		$this->assertPlayerWithToken( $this->render_as( $this->buyer ), $this->buyer );
	}

	public function test_processing_order_counts(): void {
		$this->order( $this->buyer, array( $this->product ), 'processing' );
		$this->assertPlayerWithToken( $this->render_as( $this->buyer ), $this->buyer );
	}

	public function test_non_buyer_sees_the_message_and_no_token(): void {
		$this->order( $this->buyer, array( $this->product ) );
		$this->order( $this->stranger, array( $this->other_product ) );
		$html = $this->render_as( $this->stranger );
		$this->assertNotBought( $html );
		$this->assertStringContainsString( 'href="' . get_permalink( $this->product ) . '"', $html, 'links the product to buy' );
	}

	public function test_logged_out_sees_the_login_prompt_and_no_token(): void {
		$this->order( $this->buyer, array( $this->product ) );
		$html = $this->render_as( 0 );
		$this->assertStringNotContainsString( '<iframe', $html );
		$this->assertStringContainsString( 'transcodely-embed--locked', $html );
		$this->assertStringContainsString( 'Please log in to watch this video.', $html );
		$this->assertNull( $this->token_in( $html ) );
		$this->assertNoSecrets( $html );
	}

	public function test_one_users_purchase_never_gives_another_user_a_token(): void {
		$this->order( $this->buyer, array( $this->product ) );
		$buyer_html = $this->render_as( $this->buyer );
		$this->assertPlayerWithToken( $buyer_html, $this->buyer );

		// Same request, same post, memo warm for the buyer: the stranger still gets nothing.
		wp_set_current_user( $this->stranger );
		$this->assertNotBought( do_shortcode( $this->shortcode() ) );
		$this->assertFalse( ( new Woocommerce() )->user_has_any( $this->stranger, array( $this->product ) ) );
	}

	public function test_any_listed_product_is_enough(): void {
		$this->order( $this->buyer, array( $this->other_product ) );
		$this->assertPlayerWithToken( $this->render_as( $this->buyer, $this->shortcode( array( $this->product, $this->other_product ) ) ), $this->buyer );
	}

	public function test_no_products_listed_denies_everyone_but_editors(): void {
		$this->order( $this->buyer, array( $this->product ) );
		$this->assertNotBought( $this->render_as( $this->buyer, '[transcodely id="' . self::VIDEO_ID . '" access="purchased"]' ) );
	}

	public function test_post_editor_may_preview(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$html   = $this->render_as( $editor );
		$this->assertStringContainsString( '<iframe', $html );
		$this->assertNotNull( $this->token_in( $html ) );
	}

	// ---------- variations ----------

	/**
	 * A variable product with two variations: array( parent, variation S, variation L ).
	 *
	 * @return int[]
	 */
	private function make_variable_product(): array {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'size' );
		$attribute->set_options( array( 'S', 'L' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Course, by size' );
		$parent->set_attributes( array( $attribute ) );
		$parent->set_status( 'publish' );
		$parent_id = (int) $parent->save();
		$ids       = array( $parent_id );
		foreach ( array( 'S', 'L' ) as $size ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( 'size' => $size ) );
			$variation->set_regular_price( '5' );
			$variation->set_status( 'publish' );
			$ids[] = (int) $variation->save();
		}
		return $ids;
	}

	public function test_a_parent_id_unlocks_every_variation_a_variation_id_only_itself(): void {
		list( $parent, $small, $large ) = $this->make_variable_product();
		$order                          = $this->order( $this->buyer, array( $small ) );
		$item                           = $order->get_item( key( $order->get_items() ) );
		$this->assertSame( $parent, (int) $item->get_product_id(), 'WooCommerce stores the parent as product id' );
		$this->assertSame( $small, (int) $item->get_variation_id() );

		$this->assertPlayerWithToken( $this->render_as( $this->buyer, $this->shortcode( array( $parent ) ) ), $this->buyer );
		$this->assertPlayerWithToken( $this->render_as( $this->buyer, $this->shortcode( array( $small ) ) ), $this->buyer );
		$this->assertNotBought( $this->render_as( $this->buyer, $this->shortcode( array( $large ) ) ) );
		$this->assertNotBought( $this->render_as( $this->stranger, $this->shortcode( array( $parent ) ) ) );
	}

	// ---------- refunds and statuses (documented behaviour) ----------

	public function test_full_refund_stops_new_tokens(): void {
		$order = $this->order( $this->buyer, array( $this->product ) );
		$this->assertPlayerWithToken( $this->render_as( $this->buyer ), $this->buyer );

		$order = $this->refund( $order, array( $this->product ) );
		$this->assertSame( 'refunded', $order->get_status(), 'WooCommerce marks a fully refunded order refunded' );
		// Same PHP request, same object cache: the next render must already refuse.
		$this->assertNotBought( do_shortcode( $this->shortcode() ) );
	}

	public function test_partial_amount_refund_keeps_access(): void {
		$order = $this->order( $this->buyer, array( $this->product ) );
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 2,
			)
		);
		$this->assertNotWPError( $refund );
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
		$this->assertPlayerWithToken( $this->render_as( $this->buyer ), $this->buyer );
	}

	public function test_refunding_the_video_line_of_a_larger_order_stops_access_to_it_only(): void {
		$order = $this->order( $this->buyer, array( $this->product, $this->other_product ) );
		$order = $this->refund( $order, array( $this->product ) );
		$this->assertSame( 'completed', $order->get_status(), 'a partial refund leaves the order completed' );
		$this->assertNotBought( $this->render_as( $this->buyer ) );
		$this->assertPlayerWithToken( $this->render_as( $this->buyer, $this->shortcode( array( $this->other_product ) ) ), $this->buyer );
	}

	/**
	 * @dataProvider unpaid_statuses
	 *
	 * @param string $status Order status.
	 */
	public function test_unpaid_statuses_do_not_count( string $status ): void {
		$this->order( $this->buyer, array( $this->product ), $status );
		$this->assertNotBought( $this->render_as( $this->buyer ) );
	}

	public function unpaid_statuses(): array {
		return array(
			'pending'   => array( 'pending' ),
			'on-hold'   => array( 'on-hold' ),
			'cancelled' => array( 'cancelled' ),
			'failed'    => array( 'failed' ),
			'refunded'  => array( 'refunded' ),
		);
	}

	public function test_status_changes_take_effect_on_the_next_render(): void {
		$order = $this->order( $this->buyer, array( $this->product ), 'pending' );
		$this->assertNotBought( $this->render_as( $this->buyer ) );

		$order->set_status( 'processing' ); // Payment arrived (an off-site gateway's callback).
		$order->save();
		$this->assertPlayerWithToken( do_shortcode( $this->shortcode() ), $this->buyer );

		$order->set_status( 'cancelled' );
		$order->save();
		$this->assertNotBought( do_shortcode( $this->shortcode() ) );
	}

	public function test_guest_order_with_the_users_email_does_not_count(): void {
		$this->order( 0, array( $this->product ), 'completed', 'buyer@example.com' );
		$this->assertNotBought( $this->render_as( $this->buyer ) );
	}

	public function test_guest_order_assigned_to_the_customer_counts(): void {
		$order = $this->order( 0, array( $this->product ), 'completed', 'buyer@example.com' );
		$order->set_customer_id( $this->buyer ); // Shop owner: Edit order > Customer.
		$order->save();
		$this->assertPlayerWithToken( $this->render_as( $this->buyer ), $this->buyer );
	}

	/**
	 * Why the gate does not call wc_customer_bought_product() to decide: called by user id, its
	 * object-cache entry is versioned by the customer's order count, which a status change does
	 * not move. In one PHP process the object cache behaves like a persistent one (Redis), so
	 * this shows what a site with a persistent object cache would see. If a WooCommerce release
	 * fixes this, this test fails: revisit the comment in includes/commerce/class-woocommerce.php.
	 */
	public function test_vendor_fact_wc_customer_bought_product_is_stale_after_a_refund(): void {
		$order = $this->order( $this->buyer, array( $this->product ) );
		$this->assertTrue( wc_customer_bought_product( '', $this->buyer, $this->product ) );
		$this->refund( $order, array( $this->product ) );
		$this->assertSame( 'refunded', wc_get_order( $order->get_id() )->get_status() );
		$this->assertTrue( wc_customer_bought_product( '', $this->buyer, $this->product ), 'WooCommerce 11.3.1 still says bought (stale cache)' );
		$this->assertFalse( ( new Woocommerce() )->user_has_any( $this->buyer, array( $this->product ) ), 'the gate says not bought' );

		wp_cache_flush();
		$this->assertFalse( wc_customer_bought_product( '', $this->buyer, $this->product ), 'with a cold cache WooCommerce agrees' );
	}

	public function test_vendor_fact_wc_customer_bought_product_is_stale_after_payment(): void {
		$order = $this->order( $this->buyer, array( $this->product ), 'pending' );
		$this->assertFalse( wc_customer_bought_product( '', $this->buyer, $this->product ) );
		$order->set_status( 'processing' );
		$order->save();
		$this->assertFalse( wc_customer_bought_product( '', $this->buyer, $this->product ), 'WooCommerce 11.3.1 still says not bought (stale cache)' );
		$this->assertTrue( ( new Woocommerce() )->user_has_any( $this->buyer, array( $this->product ) ), 'the gate sees the payment' );
	}

	// ---------- block, headers, cmp ----------

	public function test_block_with_products_renders_like_the_shortcode(): void {
		$this->order( $this->buyer, array( $this->product ) );
		$block = '<!-- wp:transcodely/video {"videoId":"' . self::VIDEO_ID . '","access":"purchased","products":[' . $this->product . ']} /-->';
		$this->make_current_post( $block );
		wp_set_current_user( $this->buyer );
		$this->assertPlayerWithToken( do_blocks( $block ), $this->buyer );
		wp_set_current_user( $this->stranger );
		$this->assertNotBought( do_blocks( $block ) );
	}

	public function test_token_bearing_page_sends_no_cache_headers(): void {
		$this->order( $this->buyer, array( $this->product ) );
		$post_id = self::factory()->post->create( array( 'post_content' => $this->shortcode() ) );
		wp_set_current_user( $this->buyer );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( Embed_Renderer::needs_nocache() );
		$headers = Embed_Renderer::filter_headers( array() );
		$this->assertArrayHasKey( 'Cache-Control', $headers );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertStringContainsString( 'private', $headers['Cache-Control'] );
		$this->assertNotNull( $this->token_in( do_shortcode( $this->shortcode() ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_a_token_for_an_embed_with_its_own_threshold_carries_cmp(): void {
		$this->order( $this->buyer, array( $this->product ) );
		$shortcode = '[transcodely id="' . self::VIDEO_ID . '" access="purchased" products="' . $this->product . '" complete_at="0.8"]';
		$claims    = $this->token_claims( $this->token_in( $this->render_as( $this->buyer, $shortcode ) ) );
		$this->assertSame( 0.8, $claims['cmp'] );
		$this->assertSame( 'cmp', array_key_last( $claims ) );
	}

	// ---------- lesson completion ----------

	private function completion_request( int $user_id, int $post_id ) {
		wp_set_current_user( $user_id );
		$request = new \WP_REST_Request( 'POST', '/transcodely/v1/completion' );
		$request->set_param( 'video_id', self::VIDEO_ID );
		$request->set_param( 'post_id', $post_id );
		return rest_do_request( $request );
	}

	public function test_completion_needs_the_purchase_too(): void {
		$lesson = self::factory()->post->create( array( 'post_content' => $this->shortcode() ) );
		$filter = static function () {
			return new class() {
				public function user_has_access( $user_id, $post_id ) {
					return true; // Enrolled: only the purchase rule can refuse.
				}
				public function is_complete( $user_id, $post_id ) {
					return (bool) get_user_meta( $user_id, 'tc_done_' . $post_id, true );
				}
				public function mark_complete( $user_id, $post_id ) {
					return (bool) update_user_meta( $user_id, 'tc_done_' . $post_id, 1 );
				}
			};
		};
		add_filter( 'transcodely_lms_adapter', $filter );
		try {
			$this->order( $this->buyer, array( $this->product ) );
			$this->order( $this->stranger, array( $this->other_product ) );

			$response = $this->completion_request( $this->stranger, $lesson );
			$this->assertSame( 200, $response->get_status(), 'refused before any API call' );
			$this->assertSame( 'no_access', $response->get_data()['reason'] );
			$this->assertFalse( (bool) get_user_meta( $this->stranger, 'tc_done_' . $lesson, true ) );
			$this->assertCount( 0, $this->http_requests, 'a non-buyer never reaches the API' );

			$this->queue_response(
				200,
				array(
					'progress' => array(
						'video_id'        => self::VIDEO_ID,
						'viewer_id'       => Viewer::id_for_user( $this->buyer ),
						'percent_played' => 0.95,
						'completed'       => true,
						'completed_at'    => '2026-12-01T10:12:44Z',
					),
				)
			);
			$this->assertSame( 'marked', $this->completion_request( $this->buyer, $lesson )->get_data()['reason'] );
		} finally {
			remove_filter( 'transcodely_lms_adapter', $filter );
		}
	}

	// ---------- product picker ----------

	public function test_product_picker_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'GET', '/transcodely/v1/products' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$request = new \WP_REST_Request( 'GET', '/transcodely/v1/products' );
		$request->set_param( 'search', 'Video course' );
		$data = rest_do_request( $request )->get_data();
		$this->assertTrue( $data['woocommerce'] );
		$this->assertContains( $this->product, array_column( $data['products'], 'id' ) );
		$this->assertNotContains( $this->other_product, array_column( $data['products'], 'id' ) );
		$this->assertSame( array( 'id', 'name', 'type', 'status' ), array_keys( $data['products'][0] ) );

		$request->set_param( 'search', (string) $this->other_product );
		$this->assertSame( array( $this->other_product ), array_column( rest_do_request( $request )->get_data()['products'], 'id' ) );

		$draft = new \WC_Product_Simple();
		$draft->set_name( 'Secret draft' );
		$draft->set_status( 'draft' );
		$request->set_param( 'search', (string) $draft->save() );
		$this->assertSame( array(), rest_do_request( $request )->get_data()['products'], 'drafts are not listed' );
		$this->assertNoSecrets( wp_json_encode( $data ) );
	}
}
