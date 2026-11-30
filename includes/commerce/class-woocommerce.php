<?php
/**
 * WooCommerce integration for the `purchased` access rule. Tested against WooCommerce 11.3.1
 * (real plugin, `bin/test-integration.sh woocommerce`).
 *
 * WooCommerce's own answer to "has this customer bought this product" is
 * `wc_customer_bought_product( string $customer_email, int $user_id, int $product_id ): bool`
 * (includes/wc-user-functions.php line 410 in 11.3.1;
 * https://woocommerce.github.io/code-reference/files/woocommerce-includes-wc-user-functions.html,
 * read 2026-11-28; source https://downloads.wordpress.org/plugin/woocommerce.11.3.1.zip).
 * What it checks, from the 11.3.1 source: orders whose status is in `wc_get_is_paid_statuses()`
 * (`processing`, `completed`; filter `woocommerce_order_is_paid_statuses`), whose customer is the
 * user id OR whose billing email is the given email, with a line item whose product id or
 * variation id matches. So a fully refunded order (status `refunded`), a cancelled, failed,
 * pending or on-hold order does not count; a partial refund leaves the order `processing` /
 * `completed`, so it still counts, even when the refunded line was the product itself.
 *
 * This gate does NOT call that function to decide, for two reasons found in the same source:
 * 1. Its result is cached in the object cache (group `orders`, MONTH_IN_SECONDS). When it is
 *    called by user id with no email, the cache version is the customer's order COUNT, which an
 *    order status change does not move. With a persistent object cache (Redis, Memcached) a
 *    full refund would keep granting new tokens, and a pending order that is paid later would
 *    keep being refused, until the customer places another order. The integration test
 *    `test_vendor_fact_wc_customer_bought_product_is_stale_after_a_refund` pins this.
 * 2. Passing the user's email to get a fresher cache would also match GUEST orders by billing
 *    email, which nobody verified. A visitor could register an account with a buyer's email
 *    and watch what the buyer paid for.
 * Instead, on every request it asks WooCommerce's order API for the user's orders in the same
 * paid statuses (`wc_get_orders` with `customer_id`) and applies the same product / variation
 * match, plus one stricter rule: a line item whose whole quantity was refunded
 * (`WC_Order::get_qty_refunded_for_item`) does not count.
 *
 * Decisions: logged-in WordPress users only, matched by customer id; a guest order counts only
 * once it is linked to the account (WooCommerce 11.3.1 does that after the customer verifies their
 * email: src/Internal/CustomerEmailVerification/CustomerEmailVerification.php hooks
 * wc_update_new_customer_past_orders on woocommerce_customer_email_verified; or the shop owner
 * assigns the order). A parent product id matches all its variations (line items store the parent
 * as product id), a variation id only itself. Results are
 * kept only for the current PHP request and dropped whenever an order is created, saved or
 * refunded, so a refund stops new tokens from the next page load on.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Commerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce purchase gate.
 */
class Woocommerce implements Gate {

	/**
	 * Per-request memo: user id => product and variation ids the user holds a paid line for.
	 *
	 * @var array<int,int[]>
	 */
	private static $memo = array();

	/**
	 * Optional detection override (tests); null means detect().
	 *
	 * @var callable|null
	 */
	private $detector;

	/**
	 * Constructor.
	 *
	 * @param callable|null $detector Returns bool; replaces the function check. For tests only.
	 */
	public function __construct( ?callable $detector = null ) {
		$this->detector = $detector;
	}

	/**
	 * See Gate::slug().
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'woocommerce';
	}

	/**
	 * See Gate::is_active().
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		if ( null !== $this->detector ) {
			return (bool) call_user_func( $this->detector );
		}
		return defined( 'WC_VERSION' ) && function_exists( 'wc_get_orders' ) && function_exists( 'wc_get_is_paid_statuses' );
	}

	/**
	 * See Gate::user_has_any().
	 *
	 * @param int   $user_id User id.
	 * @param int[] $ids     Product or variation ids.
	 * @return bool
	 */
	public function user_has_any( int $user_id, array $ids ): bool {
		if ( $user_id <= 0 || empty( $ids ) || ! $this->is_active() ) {
			return false;
		}
		$wanted = array_filter( array_map( 'intval', $ids ) );
		return array() !== array_intersect( $wanted, $this->bought( $user_id ) );
	}

	/**
	 * Forget every remembered result (hooked on order changes; tests).
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$memo = array();
	}

	/**
	 * Product and variation ids of the user's paid, not wholly refunded order lines.
	 *
	 * @param int $user_id User id (> 0).
	 * @return int[]
	 */
	private function bought( int $user_id ): array {
		if ( isset( self::$memo[ $user_id ] ) ) {
			return self::$memo[ $user_id ];
		}
		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'status'      => wc_get_is_paid_statuses(),
				'type'        => 'shop_order',
				'limit'       => -1,
				'return'      => 'objects',
			)
		);
		$ids    = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) || (int) $order->get_customer_id() !== $user_id ) {
				continue;
			}
			foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
				$refunded = method_exists( $order, 'get_qty_refunded_for_item' ) ? abs( (float) $order->get_qty_refunded_for_item( (int) $item_id ) ) : 0.0;
				if ( (float) $item->get_quantity() - $refunded <= 0 ) {
					continue; // The whole line was refunded.
				}
				foreach ( array( (int) $item->get_product_id(), (int) $item->get_variation_id() ) as $id ) {
					if ( $id > 0 ) {
						$ids[ $id ] = $id;
					}
				}
			}
		}
		self::$memo[ $user_id ] = array_values( $ids );
		return self::$memo[ $user_id ];
	}

	/**
	 * Drop the memo whenever WooCommerce writes an order, so nothing outlives a change.
	 * Registered at plugin load (Plugin::boot); harmless when WooCommerce is absent.
	 *
	 * @return void
	 */
	public static function register(): void {
		foreach ( array( 'woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_order_status_changed', 'woocommerce_order_refunded', 'woocommerce_delete_order', 'woocommerce_trash_order' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush' ) );
		}
	}
}
