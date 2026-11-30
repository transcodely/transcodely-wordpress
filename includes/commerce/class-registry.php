<?php
/**
 * The purchase and membership gates behind the `purchased` and `member` access rules.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Commerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gate lookup by access rule.
 */
final class Registry {

	/**
	 * Gates in use, keyed by rule; null = the built-ins.
	 *
	 * @var array<string,Gate|null>|null
	 */
	private static $gates = null;

	/**
	 * Replace the gates (tests), or pass null to go back to the built-ins.
	 *
	 * @param array<string,Gate|null>|null $gates Rule name => gate.
	 * @return void
	 */
	public static function use_gates( ?array $gates ): void {
		self::$gates = $gates;
	}

	/**
	 * The gate that decides a rule (`purchased` => WooCommerce, `member` => MemberPress), or null.
	 * The gate may be inactive; callers must treat that as "no access".
	 *
	 * @param string $rule Access rule.
	 * @return Gate|null
	 */
	public static function for_rule( string $rule ): ?Gate {
		if ( null === self::$gates ) {
			self::$gates = array(
				'purchased' => new Woocommerce(),
				'member'    => new Memberpress(),
			);
		}
		return isset( self::$gates[ $rule ] ) && self::$gates[ $rule ] instanceof Gate ? self::$gates[ $rule ] : null;
	}
}
