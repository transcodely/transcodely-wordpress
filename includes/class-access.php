<?php
/**
 * Per-embed access rules.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rules: `everyone`, `logged_in`, `capability` (with a capability name),
 * `enrolled` (an LMS adapter decides), `purchased` (WooCommerce: bought one of
 * the listed products), `member` (MemberPress: an active membership from the
 * list), `auto` (enrolled on posts an LMS adapter claims, everyone elsewhere;
 * `auto` never means purchased or member, because "who may watch" on a shop
 * page cannot be guessed and guessing wrong would lock out or let in buyers).
 */
final class Access {

	const EVERYONE   = 'everyone';
	const LOGGED_IN  = 'logged_in';
	const CAPABILITY = 'capability';
	const ENROLLED   = 'enrolled';
	const AUTO       = 'auto';
	const PURCHASED  = 'purchased';
	const MEMBER     = 'member';

	/**
	 * Most ids one embed may list (products or memberships).
	 */
	const MAX_IDS = 100;

	const ALLOW          = 'allow';
	const LOGIN_REQUIRED = 'login_required';
	const DENIED         = 'denied';

	/**
	 * All rule names.
	 *
	 * @return string[]
	 */
	public static function rules() {
		return array( self::AUTO, self::EVERYONE, self::LOGGED_IN, self::CAPABILITY, self::ENROLLED, self::PURCHASED, self::MEMBER );
	}

	/**
	 * Normalize a rule name; unknown values become `auto`.
	 *
	 * @param mixed $rule Raw rule.
	 * @return string
	 */
	public static function normalize_rule( $rule ) {
		$rule = str_replace( '-', '_', sanitize_key( (string) $rule ) );
		if ( 'loggedin' === $rule ) {
			$rule = self::LOGGED_IN;
		}
		return in_array( $rule, self::rules(), true ) ? $rule : self::AUTO;
	}

	/**
	 * Parse a list of ids ("123, 456", array( 123, '456' ), 123) into sorted, unique positive integers.
	 * Anything that is not a whole positive number is dropped. Pure PHP (used by unit-tested code).
	 *
	 * @param mixed $value Raw list.
	 * @return int[]
	 */
	public static function parse_ids( $value ) {
		if ( is_int( $value ) ) {
			$value = array( $value );
		} elseif ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $item ) {
			if ( is_int( $item ) || ( is_string( $item ) && 1 === preg_match( '/^[0-9]{1,19}$/', trim( $item ) ) ) ) {
				$id = (int) $item;
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		ksort( $ids );
		return array_slice( array_values( $ids ), 0, self::MAX_IDS );
	}

	/**
	 * The ids a rule checks: products for `purchased`, memberships for `member`, none otherwise.
	 *
	 * @param string $rule Normalized rule.
	 * @param array  $args Keys `products` and `memberships` (int[] or raw lists).
	 * @return int[]
	 */
	public static function rule_ids( $rule, array $args ) {
		if ( self::PURCHASED === $rule ) {
			return self::parse_ids( isset( $args['products'] ) ? $args['products'] : array() );
		}
		if ( self::MEMBER === $rule ) {
			return self::parse_ids( isset( $args['memberships'] ) ? $args['memberships'] : array() );
		}
		return array();
	}

	/**
	 * The LMS adapter that claims a post, or null.
	 *
	 * @param int $post_id Post id.
	 * @return object|null Object with user_has_access( int $user_id, int $post_id ): bool.
	 */
	public static function adapter_for_post( $post_id ) {
		if ( $post_id <= 0 ) {
			return null;
		}
		$adapter = null;
		if ( class_exists( __NAMESPACE__ . '\\Lms\\Registry' ) ) {
			$adapter = Lms\Registry::adapter_for_post( (int) $post_id );
		}
		/**
		 * Filter the LMS adapter that claims a post (lets another course plugin plug in).
		 *
		 * @param object|null $adapter Object with user_has_access( int $user_id, int $post_id ): bool, or null.
		 * @param int         $post_id Post id.
		 */
		$adapter = apply_filters( 'transcodely_lms_adapter', $adapter, (int) $post_id );
		return is_object( $adapter ) && method_exists( $adapter, 'user_has_access' ) ? $adapter : null;
	}

	/**
	 * Resolve `auto` to the concrete rule for a post.
	 *
	 * @param string $rule    Normalized rule.
	 * @param int    $post_id Post id (0 if unknown).
	 * @return string
	 */
	public static function resolve_rule( $rule, $post_id ) {
		if ( self::AUTO !== $rule ) {
			return $rule;
		}
		return null !== self::adapter_for_post( $post_id ) ? self::ENROLLED : self::EVERYONE;
	}

	/**
	 * Decide whether a user may watch an embed.
	 *
	 * @param string $rule       Rule (auto is resolved here).
	 * @param string $capability Capability for the `capability` rule.
	 * @param int    $user_id    User id, 0 for anonymous.
	 * @param int    $post_id    Post that contains the embed, 0 if unknown.
	 * @param array  $args       For `purchased`: `products` (product or variation ids);
	 *                           for `member`: `memberships` (MemberPress membership ids).
	 * @return string ALLOW, LOGIN_REQUIRED or DENIED.
	 */
	public static function check( $rule, $capability, $user_id, $post_id, array $args = array() ) {
		$rule    = self::resolve_rule( self::normalize_rule( $rule ), (int) $post_id );
		$user_id = (int) $user_id;

		$decision = self::DENIED;
		if ( self::EVERYONE === $rule ) {
			$decision = self::ALLOW;
		} elseif ( $user_id <= 0 ) {
			$decision = self::LOGIN_REQUIRED;
		} elseif ( self::LOGGED_IN === $rule ) {
			$decision = self::ALLOW;
		} elseif ( self::CAPABILITY === $rule ) {
			$capability = sanitize_key( (string) $capability );
			$decision   = ( '' !== $capability && user_can( $user_id, $capability ) ) ? self::ALLOW : self::DENIED;
		} elseif ( self::ENROLLED === $rule ) {
			$decision = self::check_enrolled( $user_id, (int) $post_id );
		} elseif ( self::PURCHASED === $rule || self::MEMBER === $rule ) {
			$decision = self::check_gate( $rule, self::rule_ids( $rule, $args ), $user_id, (int) $post_id );
		}

		/**
		 * Filter the access decision for one embed.
		 *
		 * @param string $decision 'allow', 'login_required' or 'denied'.
		 * @param string $rule     The resolved rule.
		 * @param int    $user_id  User id (0 = anonymous).
		 * @param int    $post_id  Post id.
		 * @param int[]  $ids      Product ids (`purchased`) or membership ids (`member`); empty otherwise.
		 */
		$filtered = apply_filters( 'transcodely_access_decision', $decision, $rule, $user_id, (int) $post_id, self::rule_ids( $rule, $args ) );
		// Even if a filter allows an anonymous visitor, the renderer never mints them a token.
		return in_array( $filtered, array( self::ALLOW, self::LOGIN_REQUIRED, self::DENIED ), true ) ? $filtered : $decision;
	}

	/**
	 * `enrolled`: an LMS adapter must confirm. Editors of the post may preview it.
	 * With no adapter for the post, access is denied (fail closed).
	 *
	 * @param int $user_id User id (> 0).
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function check_enrolled( $user_id, $post_id ) {
		if ( $post_id > 0 && user_can( $user_id, 'edit_post', $post_id ) ) {
			return self::ALLOW;
		}
		$adapter = self::adapter_for_post( $post_id );
		if ( null === $adapter ) {
			return self::DENIED;
		}
		return $adapter->user_has_access( $user_id, $post_id ) ? self::ALLOW : self::DENIED;
	}

	/**
	 * `purchased` / `member`: the WooCommerce or MemberPress gate must confirm one of the ids.
	 * Editors of the post may preview it, as with `enrolled`. No ids, no gate, the plugin
	 * not active, or the gate throwing: denied (fail closed). Lesson completion goes through
	 * Access::check() too, so the same holds there.
	 *
	 * @param string $rule    PURCHASED or MEMBER.
	 * @param int[]  $ids     Product or membership ids.
	 * @param int    $user_id User id (> 0).
	 * @param int    $post_id Post id.
	 * @return string
	 */
	private static function check_gate( $rule, array $ids, $user_id, $post_id ) {
		if ( $post_id > 0 && user_can( $user_id, 'edit_post', $post_id ) ) {
			return self::ALLOW;
		}
		$gate = class_exists( __NAMESPACE__ . '\\Commerce\\Registry' ) ? Commerce\Registry::for_rule( $rule ) : null;
		if ( empty( $ids ) || null === $gate || ! $gate->is_active() ) {
			return self::DENIED;
		}
		try {
			return $gate->user_has_any( $user_id, $ids ) ? self::ALLOW : self::DENIED;
		} catch ( \Throwable $e ) {
			// A shop plugin that throws (database error, incompatible version) must never break the
			// page or grant access: treat it as "not bought" (no token, the usual message).
			return self::DENIED;
		}
	}
}
