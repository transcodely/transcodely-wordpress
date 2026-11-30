<?php
/**
 * MemberPress integration for the `member` access rule.
 *
 * UNTESTED AGAINST THE REAL PLUGIN. MemberPress is commercial; this gate is written from
 * MemberPress's own documentation and tested only against a stub with that shape
 * (tests/integration/stubs/memberpress.php, `bin/test-integration.sh memberpress-stub`).
 *
 * Documented API used (https://memberpress.com/docs/action-hooks-in-memberpress/, read 2026-11-28):
 * - `new MeprUser( $user_id )` (the page's examples: `$user = new MeprUser($txn->user_id);`).
 * - `$user->is_already_subscribed_to( $membership_id )`, which that page says
 *   "only checks active subscriptions".
 * UNVERIFIED: whether is_already_subscribed_to() also covers one-time (non-recurring) and
 * lifetime memberships, paused subscriptions and grace periods; the page shows it only in a
 * recurring-transaction comment. The membership ids are MemberPress membership (product) ids,
 * the same ids its own `[mepr_active memberships="X, XX"]` shortcode takes
 * (https://memberpress.com/docs/available-shortcodes/, read 2026-11-28).
 *
 * Detection is by class and method only (no version constant is documented).
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Commerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MemberPress gate (untested against the real plugin).
 */
class Memberpress implements Gate {

	/**
	 * Optional detection override (tests); null means detect().
	 *
	 * @var callable|null
	 */
	private $detector;

	/**
	 * Constructor.
	 *
	 * @param callable|null $detector Returns bool; replaces the class check. For tests only.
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
		return 'memberpress';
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
		return class_exists( 'MeprUser' ) && method_exists( 'MeprUser', 'is_already_subscribed_to' );
	}

	/**
	 * See Gate::user_has_any().
	 *
	 * @param int   $user_id User id.
	 * @param int[] $ids     Membership ids.
	 * @return bool
	 */
	public function user_has_any( int $user_id, array $ids ): bool {
		if ( $user_id <= 0 || empty( $ids ) || ! $this->is_active() ) {
			return false;
		}
		$member = new \MeprUser( $user_id );
		foreach ( $ids as $membership_id ) {
			if ( (int) $membership_id > 0 && $member->is_already_subscribed_to( (int) $membership_id ) ) {
				return true;
			}
		}
		return false;
	}
}
