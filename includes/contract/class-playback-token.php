<?php
/**
 * CONTRACT: playback token signer.
 *
 * Everything about the playback token format lives in this file and nowhere
 * else: the `ptk_` prefix, the HS256 JWS layout, the header (`alg`, `kid`,
 * `typ`), the claim names (`vid`, `sub`, `exp`, `ovl`, `mr`,
 * `cmp`), their order, the lifetime cap, the `sub` and `cmp` limits, and the
 * shape of signing key ids and secrets.
 *
 * Source: the Transcodely hosted player and playback token contract, v1.
 * Pure PHP so it can be unit tested without WordPress.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Contract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds playback tokens the hosted player accepts.
 */
final class Playback_Token {

	/**
	 * Literal prefix in front of the compact JWS.
	 */
	const PREFIX = 'ptk_';

	/**
	 * Longest lifetime the player accepts, in seconds.
	 */
	const MAX_TTL = 86400;

	/**
	 * Default lifetime, in seconds (player contract: 4 h).
	 */
	const DEFAULT_TTL = 14400;

	/**
	 * Longest overlay text the player accepts, in characters.
	 */
	const MAX_OVERLAY_CHARS = 80;

	/**
	 * Longest viewer id the player accepts, in characters.
	 */
	const MAX_VIEWER_ID_CHARS = 128;

	/**
	 * Longest viewer id once JSON-encoded, quotes excluded, in bytes (player contract;
	 * the server's playbacktoken.MaxViewerIDJSONBytes, which encodes without HTML escaping
	 * and escapes U+2028/U+2029 as PHP's json_encode() does).
	 */
	const MAX_VIEWER_ID_JSON_BYTES = 512;

	/**
	 * Lowest and highest `cmp` (server completion threshold) the player accepts.
	 */
	const MIN_COMPLETE_AT = 0.1;
	const MAX_COMPLETE_AT = 1.0;

	/**
	 * Allowed `mr` values.
	 *
	 * @var string[]
	 */
	const MAX_RESOLUTIONS = array( '480p', '720p', '1080p', '1440p', '2160p' );

	/**
	 * Mint a token for one video and (optionally) one viewer.
	 *
	 * @param string      $key_id         Playback signing key id (`psk_…`), goes into `kid`.
	 * @param string      $secret         Whole signing secret (`pss_…`), used verbatim as the HMAC key.
	 * @param string      $video_id       Video id (`vid_…`).
	 * @param string|null $viewer_id      Opaque viewer id for `sub`, or null.
	 * @param int         $ttl            Lifetime in seconds; clamped to 1..MAX_TTL.
	 * @param string|null $overlay_text   Overlay text for `ovl`, or null. Must already be <= 80 characters.
	 * @param string|null $max_resolution One of MAX_RESOLUTIONS for `mr`, or null.
	 * @param int|null    $now            Unix time to count from (tests); null = time().
	 * @param float|null  $complete_at    Server completion threshold for `cmp` (0.1-1.0), or null for
	 *                                    none (the server then uses 0.9).
	 * @return string The `ptk_…` token.
	 * @throws \InvalidArgumentException When the viewer id or the threshold is outside the contract's
	 *                                   limits (the server would reject the whole token).
	 */
	public static function mint( $key_id, $secret, $video_id, $viewer_id = null, $ttl = self::DEFAULT_TTL, $overlay_text = null, $max_resolution = null, $now = null, $complete_at = null ) {
		$now = null === $now ? time() : (int) $now;
		$ttl = min( max( (int) $ttl, 1 ), self::MAX_TTL );

		// Claim order matches the shared test vector: vid, sub, exp, ovl, mr;
		// `cmp` goes last, where the server's own signer puts it. The 2.5 vector has no `cmp`.
		$claims = array( 'vid' => (string) $video_id );
		if ( null !== $viewer_id && '' !== $viewer_id ) {
			if ( ! self::is_valid_viewer_id( (string) $viewer_id ) ) {
				throw new \InvalidArgumentException( 'The viewer id must be 1 to 128 characters and at most 512 bytes once JSON-encoded.' );
			}
			$claims['sub'] = (string) $viewer_id;
		}
		$claims['exp'] = $now + $ttl;
		if ( null !== $overlay_text && '' !== $overlay_text ) {
			$claims['ovl'] = (string) $overlay_text;
		}
		if ( null !== $max_resolution && in_array( $max_resolution, self::MAX_RESOLUTIONS, true ) ) {
			$claims['mr'] = $max_resolution;
		}
		if ( null !== $complete_at ) {
			if ( ( ! is_int( $complete_at ) && ! is_float( $complete_at ) ) || is_nan( (float) $complete_at ) || $complete_at < self::MIN_COMPLETE_AT || $complete_at > self::MAX_COMPLETE_AT ) {
				throw new \InvalidArgumentException( 'The completion threshold must be a number from 0.1 to 1.0.' );
			}
			$claims['cmp'] = (float) $complete_at;
		}

		return self::sign( $key_id, $secret, $claims );
	}

	/**
	 * Sign an already-built claims array.
	 *
	 * @param string $key_id Signing key id.
	 * @param string $secret Signing secret.
	 * @param array  $claims Claims in the order they should be encoded.
	 * @return string
	 */
	public static function sign( $key_id, $secret, array $claims ) {
		$header = array(
			'alg' => 'HS256',
			'kid' => (string) $key_id,
			'typ' => 'JWT',
		);

		$signing_input = self::b64url( self::json( $header ) ) . '.' . self::b64url( self::json( $claims ) );
		$signature     = hash_hmac( 'sha256', $signing_input, (string) $secret, true );

		return self::PREFIX . $signing_input . '.' . self::b64url( $signature );
	}

	/**
	 * Whether a viewer id fits the `sub` claim: 1-128 characters of valid
	 * UTF-8, and at most 512 bytes once JSON-encoded (quotes excluded).
	 *
	 * @param string $viewer_id Candidate.
	 * @return bool
	 */
	public static function is_valid_viewer_id( $viewer_id ) {
		if ( ! is_string( $viewer_id ) || '' === $viewer_id || 1 !== preg_match( '//u', $viewer_id ) ) {
			return false;
		}
		// preg_split with //u counts code points without needing mbstring.
		$chars = preg_split( '//u', $viewer_id, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) || count( $chars ) > self::MAX_VIEWER_ID_CHARS ) {
			return false;
		}
		$encoded = self::json_value( $viewer_id );
		return '' !== $encoded && strlen( $encoded ) - 2 <= self::MAX_VIEWER_ID_JSON_BYTES;
	}

	/**
	 * Whether a string looks like a playback signing key id (`psk_` + 14 characters today).
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	public static function is_valid_key_id( $value ) {
		// CONTRACT-ASSUMPTION: the contract says `psk_` + 14 characters; a looser length range is accepted so a length change does not lock sites out.
		return is_string( $value ) && 1 === preg_match( '/^psk_[A-Za-z0-9]{6,40}$/', $value );
	}

	/**
	 * Whether a string looks like a playback signing secret (`pss_` + base64url).
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	public static function is_valid_secret( $value ) {
		// CONTRACT-ASSUMPTION: the contract says `pss_` + 43 base64url characters; a looser length range is accepted for the same reason.
		return is_string( $value ) && 1 === preg_match( '/^pss_[A-Za-z0-9_-]{16,128}$/', $value );
	}

	/**
	 * Base64url without padding (RFC 4648 section 5).
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function b64url( $bytes ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWS encoding is base64url by definition (RFC 7515); nothing is obfuscated.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Compact JSON, unescaped slashes and Unicode.
	 *
	 * @param array $data Data.
	 * @return string
	 */
	private static function json( array $data ) {
		return self::json_value( $data );
	}

	/**
	 * Compact JSON of any value, unescaped slashes and Unicode; '' when it cannot be encoded.
	 *
	 * @param mixed $data Data.
	 * @return string
	 */
	private static function json_value( $data ) {
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		if ( function_exists( 'wp_json_encode' ) ) {
			return (string) wp_json_encode( $data, $flags );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure-PHP fallback so the unit tests run without WordPress; wp_json_encode() above is used whenever WordPress is loaded and produces the same bytes.
		return (string) json_encode( $data, $flags );
	}
}
