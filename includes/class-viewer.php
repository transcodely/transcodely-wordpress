<?php
/**
 * Viewer identity and overlay text.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

use Transcodely\WP\Contract\Playback_Token;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The opaque viewer id sent to Transcodely and the overlay text template.
 *
 * Viewer id = `wp_` + first 32 hex characters of HMAC-SHA256(user id, site salt).
 * The site salt is a random 32-byte value generated once and stored in its own
 * option, so rotating WordPress auth salts does not reset everyone's progress.
 * The email address is never used.
 */
final class Viewer {

	const SALT_OPTION = 'transcodely_viewer_salt';

	/**
	 * Placeholders allowed in the overlay template.
	 *
	 * @var string[]
	 */
	const OVERLAY_PLACEHOLDERS = array( '{user_email}', '{user_login}', '{site}' );

	/**
	 * Compute a viewer id (pure).
	 *
	 * @param int    $user_id WordPress user id.
	 * @param string $salt    Site salt.
	 * @return string
	 */
	public static function compute_id( $user_id, $salt ) {
		return 'wp_' . substr( hash_hmac( 'sha256', (string) (int) $user_id, (string) $salt ), 0, 32 );
	}

	/**
	 * Viewer id for a WordPress user (WordPress only).
	 *
	 * @param int $user_id User id (> 0).
	 * @return string
	 */
	public static function id_for_user( $user_id ) {
		return self::compute_id( $user_id, self::salt() );
	}

	/**
	 * The site salt, generated on first use (WordPress only).
	 *
	 * @return string 64 hex characters.
	 */
	public static function salt() {
		$salt = get_option( self::SALT_OPTION, '' );
		if ( is_string( $salt ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $salt ) ) {
			return $salt;
		}
		$salt = bin2hex( random_bytes( 32 ) );
		if ( add_option( self::SALT_OPTION, $salt, '', false ) ) {
			return $salt;
		}
		// add_option() fails when the option exists: a concurrent first request stored its salt
		// first. Re-read it from the database and agree with it; never overwrite a valid salt.
		wp_cache_delete( self::SALT_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$stored = get_option( self::SALT_OPTION, '' );
		if ( is_string( $stored ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $stored ) ) {
			return $stored;
		}
		// The stored value is not a salt at all (corrupted); replace it.
		update_option( self::SALT_OPTION, $salt, false );
		return $salt;
	}

	/**
	 * Expand an overlay template (pure).
	 *
	 * Unknown placeholders are left as typed. Control characters are removed,
	 * whitespace collapsed, and the result capped at 80 characters (not bytes).
	 *
	 * @param string $template Template, e.g. `{user_email}`.
	 * @param array  $values   Map with keys user_email, user_login, site.
	 * @return string Possibly empty.
	 */
	public static function expand_overlay( $template, array $values ) {
		$replacements = array(
			'{user_email}' => isset( $values['user_email'] ) ? (string) $values['user_email'] : '',
			'{user_login}' => isset( $values['user_login'] ) ? (string) $values['user_login'] : '',
			'{site}'       => isset( $values['site'] ) ? (string) $values['site'] : '',
		);
		$text         = strtr( (string) $template, $replacements );

		// Drop invalid UTF-8 rather than letting it break the JSON claim.
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = function_exists( 'iconv' ) ? (string) @iconv( 'UTF-8', 'UTF-8//IGNORE', $text ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- iconv warns on the very input it is cleaning.
		}
		$text = (string) preg_replace( '/[\x{0000}-\x{001F}\x{007F}]+/u', ' ', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );

		return self::cap_chars( $text, Playback_Token::MAX_OVERLAY_CHARS );
	}

	/**
	 * Overlay text for a user from the saved template (WordPress only).
	 *
	 * @param \WP_User $user User.
	 * @return string Possibly empty.
	 */
	public static function overlay_for_user( $user ) {
		return self::expand_overlay(
			Settings::overlay_template(),
			array(
				'user_email' => $user->user_email,
				'user_login' => $user->user_login,
				'site'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			)
		);
	}

	/**
	 * Cut to at most $max characters, multibyte safe, without mbstring.
	 *
	 * @param string $text Text (valid UTF-8).
	 * @param int    $max  Maximum characters.
	 * @return string
	 */
	public static function cap_chars( $text, $max ) {
		if ( preg_match( '/^.{0,' . (int) $max . '}/us', (string) $text, $match ) ) {
			return rtrim( $match[0] );
		}
		return '';
	}
}
