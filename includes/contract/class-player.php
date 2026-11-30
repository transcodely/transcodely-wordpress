<?php
/**
 * CONTRACT: hosted player URLs and iframe attributes.
 *
 * Everything about the player page lives in this file and nowhere else: the
 * page path (`/v/{video_id}`), its query parameter names (`token`,
 * `complete_at`), the accepted `complete_at` range, the script URL, and the
 * iframe attributes the player expects.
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
 * Player page and script locations.
 */
final class Player {

	/**
	 * Default player host.
	 */
	const DEFAULT_BASE_URL = 'https://play.transcodely.com';

	/**
	 * Versioned classic script path (player contract: load the versioned URL, not the alias).
	 */
	const SCRIPT_PATH = '/player.v1.js';

	/**
	 * Default completion threshold.
	 */
	const DEFAULT_COMPLETE_AT = 0.9;

	/**
	 * Lowest and highest accepted `complete_at`.
	 */
	const MIN_COMPLETE_AT = 0.1;
	const MAX_COMPLETE_AT = 1.0;

	/**
	 * Player page URL for a video.
	 *
	 * @param string      $base_url    Player base URL, e.g. https://play.transcodely.com.
	 * @param string      $video_id    Video id.
	 * @param string|null $token       Playback token, or null for none.
	 * @param float|null  $complete_at Completion threshold, or null for the player default.
	 * @return string Unescaped URL (escape at output).
	 */
	public static function embed_url( $base_url, $video_id, $token = null, $complete_at = null ) {
		$url   = rtrim( (string) $base_url, '/' ) . '/v/' . rawurlencode( (string) $video_id );
		$query = array();
		if ( null !== $token && '' !== $token ) {
			$query[] = 'token=' . rawurlencode( (string) $token );
		}
		if ( null !== $complete_at ) {
			$query[] = 'complete_at=' . rawurlencode( self::format_threshold( $complete_at ) );
		}
		return $query ? $url . '?' . implode( '&', $query ) : $url;
	}

	/**
	 * Player script URL (`player.v1.js`).
	 *
	 * @param string $base_url Player base URL.
	 * @return string
	 */
	public static function script_url( $base_url ) {
		return rtrim( (string) $base_url, '/' ) . self::SCRIPT_PATH;
	}

	/**
	 * Iframe `allow` attribute value.
	 *
	 * @return string
	 */
	public static function iframe_allow() {
		return 'autoplay; fullscreen; picture-in-picture';
	}

	/**
	 * Normalize a user-supplied completion threshold.
	 *
	 * @param mixed $value Raw value ("0.8", 0.8, "", null).
	 * @return float|null A value in 0.1..1.0, or null when empty or invalid (player default applies).
	 */
	public static function normalize_complete_at( $value ) {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		$value = (float) $value;
		if ( $value < self::MIN_COMPLETE_AT || $value > self::MAX_COMPLETE_AT ) {
			return null;
		}
		return $value;
	}

	/**
	 * Format a threshold without trailing zeros (0.8, not 0.80000000000000004).
	 *
	 * @param float $value Threshold.
	 * @return string
	 */
	private static function format_threshold( $value ) {
		$text = rtrim( rtrim( sprintf( '%.3F', (float) $value ), '0' ), '.' );
		return '' === $text ? '0' : $text;
	}
}
