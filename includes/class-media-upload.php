<?php
/**
 * Browser-direct uploads: Media > Transcodely and the shared upload script.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The browser asks our REST route for a presigned URL, PUTs the file straight
 * to it, then tells our REST route the upload is complete. WordPress never
 * receives the file.
 */
final class Media_Upload {

	const PAGE_SLUG     = 'transcodely-upload';
	const UPLOAD_SCRIPT = 'transcodely-upload';
	const PAGE_SCRIPT   = 'transcodely-media-upload';

	/**
	 * Hook into WordPress.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Register the shared upload helper (used by the block editor and the Media page).
	 */
	public static function register_upload_script() {
		if ( wp_script_is( self::UPLOAD_SCRIPT, 'registered' ) ) {
			return;
		}
		wp_register_script(
			self::UPLOAD_SCRIPT,
			TRANSCODELY_PLUGIN_URL . 'assets/js/upload.js',
			array( 'wp-api-fetch', 'wp-i18n' ),
			TRANSCODELY_VERSION,
			true
		);
		wp_localize_script(
			self::UPLOAD_SCRIPT,
			'transcodelyUploadConfig',
			array(
				'maxBytes'          => Api_Client::MAX_UPLOAD_BYTES,
				'defaultVisibility' => Settings::signing_configured() ? 'private' : 'unlisted',
			)
		);
		wp_set_script_translations( self::UPLOAD_SCRIPT, 'transcodely-video' );
	}

	/**
	 * Register Media > Transcodely.
	 */
	public static function add_page() {
		add_media_page(
			__( 'Upload to Transcodely', 'transcodely-video' ),
			__( 'Transcodely', 'transcodely-video' ),
			'upload_files',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue the page script on our page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( 'media_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}
		self::register_upload_script();
		wp_enqueue_script(
			self::PAGE_SCRIPT,
			TRANSCODELY_PLUGIN_URL . 'assets/js/media-upload.js',
			array( self::UPLOAD_SCRIPT, 'wp-i18n' ),
			TRANSCODELY_VERSION,
			true
		);
		wp_set_script_translations( self::PAGE_SCRIPT, 'transcodely-video' );
	}

	/**
	 * Render the page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You do not have permission to upload files.', 'transcodely-video' ), 403 );
		}
		$configured = '' !== Settings::api_key();
		$default    = Settings::signing_configured() ? 'private' : 'unlisted';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Upload to Transcodely', 'transcodely-video' ); ?></h1>
			<?php if ( ! $configured ) : ?>
				<div class="notice notice-warning"><p>
					<?php esc_html_e( 'Add your Transcodely API key on Settings > Transcodely before uploading.', 'transcodely-video' ); ?>
				</p></div>
			<?php else : ?>
				<p><?php esc_html_e( 'The file goes from your browser straight to Transcodely storage. It is not uploaded to this WordPress site, so large files do not use your hosting space.', 'transcodely-video' ); ?></p>
				<form id="transcodely-upload-form">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="transcodely-upload-file"><?php esc_html_e( 'Video file', 'transcodely-video' ); ?></label></th>
							<td><input type="file" id="transcodely-upload-file" accept="video/*" required /></td>
						</tr>
						<tr>
							<th scope="row"><label for="transcodely-upload-title"><?php esc_html_e( 'Title', 'transcodely-video' ); ?></label></th>
							<td><input type="text" id="transcodely-upload-title" class="regular-text" maxlength="255" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="transcodely-upload-visibility"><?php esc_html_e( 'Visibility', 'transcodely-video' ); ?></label></th>
							<td>
								<select id="transcodely-upload-visibility">
									<option value="private" <?php selected( $default, 'private' ); ?>><?php esc_html_e( 'Private (plays only with a playback token from this site)', 'transcodely-video' ); ?></option>
									<option value="unlisted" <?php selected( $default, 'unlisted' ); ?>><?php esc_html_e( 'Unlisted (anyone with the link)', 'transcodely-video' ); ?></option>
									<option value="public"><?php esc_html_e( 'Public', 'transcodely-video' ); ?></option>
								</select>
								<?php if ( ! Settings::signing_configured() ) : ?>
									<p class="description"><?php esc_html_e( 'Private videos need a playback signing key on Settings > Transcodely.', 'transcodely-video' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
					<p><button type="submit" class="button button-primary" id="transcodely-upload-submit"><?php esc_html_e( 'Upload', 'transcodely-video' ); ?></button></p>
					<p><progress id="transcodely-upload-progress" max="100" value="0" hidden></progress> <span id="transcodely-upload-status" role="status" aria-live="polite"></span></p>
					<p id="transcodely-upload-result" hidden>
						<label for="transcodely-upload-shortcode"><?php esc_html_e( 'Shortcode:', 'transcodely-video' ); ?></label>
						<input type="text" id="transcodely-upload-shortcode" class="regular-text code" readonly />
					</p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
