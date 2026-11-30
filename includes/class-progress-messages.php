<?php
/**
 * Plain messages for the Progress page. Never shows an API body or message: every
 * failure maps to one of our own sentences that says what to do.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Error and export-failure wording.
 */
final class Progress_Messages {

	/**
	 * Message for a failed API call.
	 *
	 * @param Api_Error $error Error.
	 * @return string
	 */
	public static function for_error( Api_Error $error ) {
		// CONTRACT-ASSUMPTION: specific codes arrive in the `error-code` header
		// (progress_export_rate_limited, progress_export_not_found, video_not_found, ...); the body
		// code is the Connect code (resource_exhausted, not_found, permission_denied, ...).
		$detail = $error->get_detail_code();
		if ( '' !== $detail ) {
			$known = self::for_code( $detail );
			if ( null !== $known ) {
				return $known;
			}
		}
		$known = self::for_code( $error->get_error_code() );
		return null !== $known ? $known : __( 'Could not reach Transcodely. Try again in a minute.', 'transcodely' );
	}

	/**
	 * Message for a code carried in a URL (`tp_error`), or null when the code is not one we know:
	 * unknown codes show nothing.
	 *
	 * @param string $code Code.
	 * @return string|null
	 */
	public static function for_known_code( $code ) {
		if ( 'invalid_date' === $code ) {
			return __( 'Enter "Updated after" as a date (YYYY-MM-DD), or leave it empty.', 'transcodely' );
		}
		if ( 'network_error' === $code || 'unavailable' === $code || 'internal' === $code || 'deadline_exceeded' === $code || 'invalid_response' === $code ) {
			return __( 'Could not reach Transcodely. Try again in a minute.', 'transcodely' );
		}
		return '' === (string) $code ? null : self::for_code( (string) $code );
	}

	/**
	 * Message for a failed export (its failure_code).
	 *
	 * @param string|null $failure_code Code.
	 * @return string
	 */
	public static function for_export_failure( $failure_code ) {
		$known = null === $failure_code ? null : self::for_code( $failure_code );
		return null !== $known ? $known : __( 'The export could not be built. Create a new export.', 'transcodely' );
	}

	/**
	 * Message for a code, or null when unknown.
	 *
	 * @param string $code Code.
	 * @return string|null
	 */
	private static function for_code( $code ) {
		switch ( $code ) {
			case 'not_configured':
				return __( 'Add your Transcodely API key on Settings > Transcodely first.', 'transcodely' );
			case 'unauthenticated':
				return __( 'Transcodely rejected the API key. Check it on Settings > Transcodely.', 'transcodely' );
			case 'permission_denied':
				return __( 'Transcodely does not allow this API key to read progress reports. Use a key with access to the app.', 'transcodely' );
			case 'progress_export_rate_limited':
			case 'resource_exhausted':
				return __( 'Transcodely allows at most 5 exports per app per hour. Try again later, or download an export that is ready.', 'transcodely' );
			case 'hosting_not_enabled':
				return __( 'Exports need hosting turned on for this Transcodely app. Turn it on in the Transcodely dashboard, then create a new export.', 'transcodely' );
			case 'export_too_large':
				return __( 'This export is too large (more than 1,000,000 rows, or a tag on more than 200 videos). Narrow it with "Updated after", or export one video at a time.', 'transcodely' );
			case 'internal_error':
				return __( 'The export could not be built. Create a new export.', 'transcodely' );
			case 'progress_export_not_found':
				return __( 'Transcodely has no export with that id in this app.', 'transcodely' );
			case 'not_found':
			case 'video_not_found':
				return __( 'Transcodely has no video with that id in this app.', 'transcodely' );
			case 'unimplemented':
				return __( 'Progress reports are not available for this Transcodely account yet.', 'transcodely' );
			case 'invalid_argument':
			case 'failed_precondition':
				return __( 'Transcodely refused the request. Check the video id, tag or date (a tag can cover at most 200 videos).', 'transcodely' );
		}
		return null;
	}
}
