<?php
/**
 * MemberPress STAND-IN for `bin/test-integration.sh memberpress-stub`. Not MemberPress.
 *
 * MemberPress is commercial, so the `member` gate is tested against this stub, which has the
 * shape of the documented API (https://memberpress.com/docs/action-hooks-in-memberpress/,
 * read 2026-11-28): `new MeprUser( $user_id )` and `$user->is_already_subscribed_to( $id )`,
 * "only checks active subscriptions". Storage is deliberately simple user meta; it only has to
 * be consistent with itself. The gate remains "untested against the real plugin".
 *
 * Helpers for the tests: tc_mepr_subscribe( $user_id, $membership_id, $active = true ).
 *
 * @package Transcodely
 */

// phpcs:disable

class MeprUser {

	/** @var int */
	public $ID = 0;

	public function __construct( $id = null ) {
		$this->ID = (int) $id;
	}

	public function is_already_subscribed_to( $product_id ) {
		return 'active' === get_user_meta( $this->ID, 'tc_mepr_' . (int) $product_id, true );
	}
}

function tc_mepr_subscribe( $user_id, $membership_id, $active = true ) {
	update_user_meta( (int) $user_id, 'tc_mepr_' . (int) $membership_id, $active ? 'active' : 'expired' );
}
