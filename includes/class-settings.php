<?php
/**
 * Settings: storage, the Settings > Transcodely page, and Test connection.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

use Transcodely\WP\Contract\Player;
use Transcodely\WP\Contract\Playback_Token;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin settings.
 *
 * Secrets (API key, signing secret) are stored with autoload off, never
 * printed back: the page shows "Saved (ends in …1234)" and an empty input,
 * and an empty submit keeps the stored value.
 */
final class Settings {

	const PAGE_SLUG       = 'transcodely';
	const SAVE_ACTION     = 'transcodely_save_settings';
	const TEST_ACTION     = 'transcodely_test_connection';
	const RESULT_PREFIX   = 'transcodely_test_result_';
	const OPT_API_KEY     = 'transcodely_api_key';
	const OPT_API_BASE    = 'transcodely_api_base_url';
	const OPT_PLAYER_BASE = 'transcodely_player_base_url';
	const OPT_KEY_ID      = 'transcodely_signing_key_id';
	const OPT_SECRET      = 'transcodely_signing_secret';
	const OPT_TTL         = 'transcodely_token_ttl';
	const OPT_OVERLAY     = 'transcodely_overlay_enabled';
	const OPT_OVERLAY_TPL = 'transcodely_overlay_template';

	const DEFAULT_OVERLAY_TEMPLATE = '{user_email}';
	const MIN_TTL                  = 60;

	/**
	 * Every option the plugin owns (used by uninstall.php too).
	 *
	 * @return string[]
	 */
	public static function option_names() {
		return array(
			self::OPT_API_KEY,
			self::OPT_API_BASE,
			self::OPT_PLAYER_BASE,
			self::OPT_KEY_ID,
			self::OPT_SECRET,
			self::OPT_TTL,
			self::OPT_OVERLAY,
			self::OPT_OVERLAY_TPL,
			Viewer::SALT_OPTION,
			'transcodely_vimeo_runs',
		);
	}

	/**
	 * Hook into WordPress.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_' . self::TEST_ACTION, array( __CLASS__, 'handle_test_connection' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TRANSCODELY_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	// ------------------------------------------------------------------
	// Getters.
	// ------------------------------------------------------------------

	/**
	 * API key, or ''.
	 *
	 * @return string
	 */
	public static function api_key() {
		return (string) get_option( self::OPT_API_KEY, '' );
	}

	/**
	 * API base URL.
	 *
	 * @return string
	 */
	public static function api_base_url() {
		$url = (string) get_option( self::OPT_API_BASE, '' );
		return '' === $url ? Api_Client::DEFAULT_BASE_URL : $url;
	}

	/**
	 * Player base URL.
	 *
	 * @return string
	 */
	public static function player_base_url() {
		$url = (string) get_option( self::OPT_PLAYER_BASE, '' );
		return '' === $url ? Player::DEFAULT_BASE_URL : $url;
	}

	/**
	 * Signing key id, or ''.
	 *
	 * @return string
	 */
	public static function signing_key_id() {
		return (string) get_option( self::OPT_KEY_ID, '' );
	}

	/**
	 * Signing secret, or ''.
	 *
	 * @return string
	 */
	public static function signing_secret() {
		return (string) get_option( self::OPT_SECRET, '' );
	}

	/**
	 * Whether tokens can be minted.
	 *
	 * @return bool
	 */
	public static function signing_configured() {
		return '' !== self::signing_key_id() && '' !== self::signing_secret();
	}

	/**
	 * Token lifetime in seconds.
	 *
	 * @return int
	 */
	public static function token_ttl() {
		$ttl = (int) get_option( self::OPT_TTL, Playback_Token::DEFAULT_TTL );
		return min( Playback_Token::MAX_TTL, max( self::MIN_TTL, $ttl ) );
	}

	/**
	 * Whether the overlay is on.
	 *
	 * @return bool
	 */
	public static function overlay_enabled() {
		return '1' === (string) get_option( self::OPT_OVERLAY, '0' );
	}

	/**
	 * Overlay template.
	 *
	 * @return string
	 */
	public static function overlay_template() {
		$tpl = (string) get_option( self::OPT_OVERLAY_TPL, '' );
		return '' === $tpl ? self::DEFAULT_OVERLAY_TEMPLATE : $tpl;
	}

	/**
	 * "Saved (ends in …1234)" hint for a secret. Never more than 4 characters.
	 *
	 * @param string $value Stored secret.
	 * @return string
	 */
	public static function secret_hint( $value ) {
		if ( '' === $value ) {
			return __( 'Not set', 'transcodely-video' );
		}
		/* translators: %s: the last four characters of a saved secret. */
		return sprintf( __( 'Saved (ends in …%s)', 'transcodely-video' ), substr( $value, -4 ) );
	}

	// ------------------------------------------------------------------
	// Saving.
	// ------------------------------------------------------------------

	/**
	 * Handle the settings form (admin-post).
	 */
	public static function handle_save() {
		self::verify_admin_request( self::SAVE_ACTION );

		// Nonce verified in verify_admin_request(); every field is sanitized in save().
		$input   = isset( $_POST['transcodely'] ) && is_array( $_POST['transcodely'] ) ? wp_unslash( $_POST['transcodely'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- sanitized field by field in save(); nonce checked above.
		$notices = array();
		$errors  = self::save( $input, $notices );

		$args = array( 'page' => self::PAGE_SLUG );
		if ( $errors ) {
			$args['transcodely_errors'] = implode( ',', array_keys( $errors ) );
		} else {
			$args['transcodely_saved'] = '1';
		}
		if ( isset( $notices['api_key_cleared'] ) ) {
			$args['transcodely_key_cleared'] = '1';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * Validate and store submitted values. Invalid fields keep their old value.
	 *
	 * If the API address moves to another origin and no new key is submitted in
	 * the same save, the saved key is removed so it is never sent to the new host.
	 *
	 * @param array $input   Raw (unslashed) form values.
	 * @param array $notices Filled with notice keys (`api_key_cleared`).
	 * @return array<string,string> Field => error message, empty on success.
	 */
	public static function save( array $input, &$notices = array() ) {
		$errors     = array();
		$notices    = array();
		$old_origin = self::origin( self::api_base_url() );
		$new_key    = false;

		// API key: empty keeps the saved one; "clear" checkbox removes it.
		if ( ! empty( $input['api_key_clear'] ) ) {
			delete_option( self::OPT_API_KEY );
		} else {
			$key = isset( $input['api_key'] ) ? trim( sanitize_text_field( (string) $input['api_key'] ) ) : '';
			if ( '' !== $key ) {
				if ( 1 === preg_match( '/^ak_[A-Za-z0-9_-]{8,128}$/', $key ) ) {
					update_option( self::OPT_API_KEY, $key, false );
					$new_key = true;
				} else {
					$errors['api_key'] = __( 'The API key should start with ak_.', 'transcodely-video' );
				}
			}
		}

		foreach ( array(
			self::OPT_API_BASE    => array( 'api_base_url', Api_Client::DEFAULT_BASE_URL ),
			self::OPT_PLAYER_BASE => array( 'player_base_url', Player::DEFAULT_BASE_URL ),
		) as $option => $field ) {
			if ( ! isset( $input[ $field[0] ] ) ) {
				continue;
			}
			$url = self::sanitize_base_url( (string) $input[ $field[0] ] );
			if ( null === $url ) {
				$errors[ $field[0] ] = __( 'Enter a full https:// address.', 'transcodely-video' );
				continue;
			}
			update_option( $option, '' === $url ? $field[1] : $url );
		}

		if ( ! $new_key && '' !== self::api_key() && self::origin( self::api_base_url() ) !== $old_origin ) {
			delete_option( self::OPT_API_KEY );
			$notices['api_key_cleared'] = true;
		}

		if ( isset( $input['signing_key_id'] ) ) {
			$key_id = trim( sanitize_text_field( (string) $input['signing_key_id'] ) );
			if ( '' === $key_id || Playback_Token::is_valid_key_id( $key_id ) ) {
				update_option( self::OPT_KEY_ID, $key_id );
			} else {
				$errors['signing_key_id'] = __( 'The signing key id should start with psk_.', 'transcodely-video' );
			}
		}

		if ( ! empty( $input['signing_secret_clear'] ) ) {
			delete_option( self::OPT_SECRET );
		} else {
			$secret = isset( $input['signing_secret'] ) ? trim( sanitize_text_field( (string) $input['signing_secret'] ) ) : '';
			if ( '' !== $secret ) {
				if ( Playback_Token::is_valid_secret( $secret ) ) {
					update_option( self::OPT_SECRET, $secret, false );
				} else {
					$errors['signing_secret'] = __( 'The signing secret should start with pss_.', 'transcodely-video' );
				}
			}
		}

		if ( isset( $input['token_ttl'] ) ) {
			$ttl = absint( $input['token_ttl'] );
			if ( $ttl >= self::MIN_TTL && $ttl <= Playback_Token::MAX_TTL ) {
				update_option( self::OPT_TTL, $ttl );
			} else {
				/* translators: 1: minimum seconds, 2: maximum seconds. */
				$errors['token_ttl'] = sprintf( __( 'Token lifetime must be between %1$d and %2$d seconds.', 'transcodely-video' ), self::MIN_TTL, Playback_Token::MAX_TTL );
			}
		}

		// Checkbox: absent means off, but only when the form was really submitted.
		if ( isset( $input['submitted'] ) ) {
			update_option( self::OPT_OVERLAY, empty( $input['overlay_enabled'] ) ? '0' : '1' );
		}

		if ( isset( $input['overlay_template'] ) ) {
			$tpl = sanitize_text_field( (string) $input['overlay_template'] );
			update_option( self::OPT_OVERLAY_TPL, '' === $tpl ? self::DEFAULT_OVERLAY_TEMPLATE : Viewer::cap_chars( $tpl, 200 ) );
		}

		// The picker cache belongs to whichever key was saved before.
		delete_transient( Rest::CACHE_TRANSIENT );

		return $errors;
	}

	/**
	 * Normalize a base URL.
	 *
	 * @param string $raw Raw value.
	 * @return string|null '' for empty (use the default), the URL, or null if invalid.
	 */
	public static function sanitize_base_url( $raw ) {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		$url   = esc_url_raw( $raw, array( 'https', 'http' ) );
		$parts = wp_parse_url( $url );
		if ( '' === $url || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return null;
		}
		// Plain http is only accepted for exactly localhost / 127.0.0.1 (local development).
		$local = in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1' ), true );
		if ( 'https' !== $parts['scheme'] && ! $local ) {
			return null;
		}
		if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		return untrailingslashit( $url );
	}

	/**
	 * Scheme, host and port of a URL, for "did the API move?" comparisons.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function origin( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'http' === $scheme ? 80 : 443 );
		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	// ------------------------------------------------------------------
	// Test connection.
	// ------------------------------------------------------------------

	/**
	 * Handle "Test connection" (admin-post).
	 */
	public static function handle_test_connection() {
		self::verify_admin_request( self::TEST_ACTION );
		set_transient( self::RESULT_PREFIX . get_current_user_id(), self::test_connection( Api_Client::from_settings() ), 120 );
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * Run VideoService/List with page_size 1 and describe the outcome.
	 *
	 * @param Api_Client $client Client.
	 * @return array{ok:bool,message:string}
	 */
	public static function test_connection( Api_Client $client ) {
		if ( ! $client->is_configured() ) {
			return array(
				'ok'      => false,
				'message' => __( 'No API key saved yet. Paste one above and save first.', 'transcodely-video' ),
			);
		}
		try {
			$response = $client->list_videos( 1 );
			$count    = isset( $response['total_count'] ) ? (int) $response['total_count'] : count( $response['videos'] );
			return array(
				'ok'      => true,
				/* translators: %s: number of videos. */
				'message' => sprintf( _n( 'Connected. The app this key belongs to has %s video.', 'Connected. The app this key belongs to has %s videos.', $count, 'transcodely-video' ), number_format_i18n( $count ) ),
			);
		} catch ( Api_Error $e ) {
			$status = $e->get_http_status();
			return array(
				'ok'      => false,
				'message' => $status > 0
					/* translators: 1: error message, 2: HTTP status. */
					? sprintf( __( 'Connection failed: %1$s (HTTP %2$d)', 'transcodely-video' ), $e->getMessage(), $status )
					/* translators: %s: error message. */
					: sprintf( __( 'Connection failed: %s', 'transcodely-video' ), $e->getMessage() ),
			);
		}
	}

	// ------------------------------------------------------------------
	// Page.
	// ------------------------------------------------------------------

	/**
	 * Register Settings > Transcodely.
	 */
	public static function add_page() {
		add_options_page(
			__( 'Transcodely', 'transcodely-video' ),
			__( 'Transcodely', 'transcodely-video' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = add_query_arg( array( 'page' => self::PAGE_SLUG ), admin_url( 'options-general.php' ) );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'transcodely-video' ) . '</a>' );
		return $links;
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change Transcodely settings.', 'transcodely-video' ), 403 );
		}

		$result_key = self::RESULT_PREFIX . get_current_user_id();
		$result     = get_transient( $result_key );
		if ( false !== $result ) {
			delete_transient( $result_key );
		}
		// Display-only flags from our own redirect; nothing is changed based on them.
		$saved       = isset( $_GET['transcodely_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.
		$key_cleared = isset( $_GET['transcodely_key_cleared'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.
		$error_keys  = isset( $_GET['transcodely_errors'] ) ? array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $_GET['transcodely_errors'] ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.

		$api_key = self::api_key();
		$secret  = self::signing_secret();
		$host    = wp_parse_url( home_url(), PHP_URL_HOST );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Transcodely', 'transcodely-video' ); ?></h1>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Settings saved.', 'transcodely-video' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $key_cleared ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'The API address changed, so the saved API key was removed to keep it from being sent to the new address. Paste the API key again.', 'transcodely-video' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $error_keys ) : ?>
				<div class="notice notice-error"><p>
					<?php
					/* translators: %s: comma-separated list of field names. */
					echo esc_html( sprintf( __( 'Some fields were not saved because they were invalid: %s. The other fields were saved.', 'transcodely-video' ), implode( ', ', $error_keys ) ) );
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( is_array( $result ) && isset( $result['message'] ) ) : ?>
				<div class="notice <?php echo ! empty( $result['ok'] ) ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $result['message'] ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
				<input type="hidden" name="transcodely[submitted]" value="1" />
				<?php wp_nonce_field( self::SAVE_ACTION ); ?>

				<h2><?php esc_html_e( 'Account', 'transcodely-video' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="transcodely-api-key"><?php esc_html_e( 'API key', 'transcodely-video' ); ?></label></th>
						<td>
							<input type="password" id="transcodely-api-key" name="transcodely[api_key]" value="" class="regular-text" autocomplete="off" placeholder="ak_…" />
							<p class="description"><?php echo esc_html( self::secret_hint( $api_key ) ); ?>.
								<?php esc_html_e( 'Leave empty to keep the saved key. Use a key made only for this site, so you can revoke it on its own: API keys have full access to their app.', 'transcodely-video' ); ?></p>
							<?php if ( '' !== $api_key ) : ?>
								<label><input type="checkbox" name="transcodely[api_key_clear]" value="1" /> <?php esc_html_e( 'Remove the saved key', 'transcodely-video' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="transcodely-api-base"><?php esc_html_e( 'API address', 'transcodely-video' ); ?></label></th>
						<td><input type="url" id="transcodely-api-base" name="transcodely[api_base_url]" value="<?php echo esc_attr( self::api_base_url() ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="transcodely-player-base"><?php esc_html_e( 'Player address', 'transcodely-video' ); ?></label></th>
						<td><input type="url" id="transcodely-player-base" name="transcodely[player_base_url]" value="<?php echo esc_attr( self::player_base_url() ); ?>" class="regular-text" /></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Private videos', 'transcodely-video' ); ?></h2>
				<p><?php esc_html_e( 'With a playback signing key, the plugin signs a short-lived playback token for each permitted logged-in visitor, so private videos play only on this site and only for them. Create the key in the Transcodely dashboard, on the page of your app, under "Playback signing keys".', 'transcodely-video' ); ?></p>
				<?php if ( is_string( $host ) && '' !== $host ) : ?>
					<p>
						<?php
						/* translators: %s: this site's host name. */
						echo esc_html( sprintf( __( 'If you limit allowed embed domains in the dashboard, add %s to the list.', 'transcodely-video' ), $host ) );
						?>
					</p>
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="transcodely-key-id"><?php esc_html_e( 'Signing key id', 'transcodely-video' ); ?></label></th>
						<td><input type="text" id="transcodely-key-id" name="transcodely[signing_key_id]" value="<?php echo esc_attr( self::signing_key_id() ); ?>" class="regular-text" placeholder="psk_…" autocomplete="off" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="transcodely-secret"><?php esc_html_e( 'Signing secret', 'transcodely-video' ); ?></label></th>
						<td>
							<input type="password" id="transcodely-secret" name="transcodely[signing_secret]" value="" class="regular-text" autocomplete="off" placeholder="pss_…" />
							<p class="description"><?php echo esc_html( self::secret_hint( $secret ) ); ?>. <?php esc_html_e( 'Leave empty to keep the saved secret.', 'transcodely-video' ); ?></p>
							<?php if ( '' !== $secret ) : ?>
								<label><input type="checkbox" name="transcodely[signing_secret_clear]" value="1" /> <?php esc_html_e( 'Remove the saved secret', 'transcodely-video' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="transcodely-ttl"><?php esc_html_e( 'Token lifetime (seconds)', 'transcodely-video' ); ?></label></th>
						<td>
							<input type="number" id="transcodely-ttl" name="transcodely[token_ttl]" value="<?php echo esc_attr( (string) self::token_ttl() ); ?>" min="<?php echo esc_attr( (string) self::MIN_TTL ); ?>" max="<?php echo esc_attr( (string) Playback_Token::MAX_TTL ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Default 14400 (4 hours), at most 86400 (24 hours). Playback stops when the token expires, so allow for the lesson plus pauses.', 'transcodely-video' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Overlay', 'transcodely-video' ); ?></th>
						<td>
							<label><input type="checkbox" name="transcodely[overlay_enabled]" value="1" <?php checked( self::overlay_enabled() ); ?> /> <?php esc_html_e( 'Show a line of text over the video for logged-in viewers', 'transcodely-video' ); ?></label>
							<p><input type="text" name="transcodely[overlay_template]" value="<?php echo esc_attr( self::overlay_template() ); ?>" class="regular-text" aria-label="<?php esc_attr_e( 'Overlay text', 'transcodely-video' ); ?>" /></p>
							<p class="description"><?php esc_html_e( 'Placeholders: {user_email}, {user_login}, {site}. At most 80 characters are shown. The overlay is a visible deterrent, not DRM.', 'transcodely-video' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'transcodely-video' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Test connection', 'transcodely-video' ); ?></h2>
			<p><?php esc_html_e( 'Sends one request to the Transcodely API with the saved key and shows the result.', 'transcodely-video' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::TEST_ACTION ); ?>" />
				<?php wp_nonce_field( self::TEST_ACTION ); ?>
				<?php submit_button( __( 'Test connection', 'transcodely-video' ), 'secondary', 'submit', false, '' === $api_key ? array( 'disabled' => 'disabled' ) : array() ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Capability + nonce gate for admin-post handlers. Dies on failure.
	 *
	 * @param string $action Nonce action.
	 */
	public static function verify_admin_request( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change Transcodely settings.', 'transcodely-video' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}
}
