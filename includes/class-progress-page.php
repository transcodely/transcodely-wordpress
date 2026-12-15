<?php
/**
 * Users > Video progress: who played how much of a video, a course roll-up by tag, and
 * CSV exports. Reads Transcodely through the server-side API key; maps viewer ids back to
 * WordPress users only locally (Viewer_Index). No name or email leaves the site.
 *
 * Every request that calls Transcodely is capability- and nonce-checked: the page view
 * (when it carries a query), export creation and the download. The export download link
 * is never stored, logged or cached: the download handler asks GetProgressExport for a
 * fresh one and redirects to it with no-store headers.
 *
 * @package Transcodely
 */

namespace Transcodely\WP;

use Transcodely\WP\Contract\Progress_Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Progress admin page.
 */
final class Progress_Page {

	const SLUG            = 'transcodely-progress';
	const NONCE_VIEW      = 'transcodely_progress_view';
	const NONCE_EXPORT    = 'transcodely_progress_export';
	const NONCE_DOWNLOAD  = 'transcodely_progress_download';
	const ACTION_EXPORT   = 'transcodely_progress_export';
	const ACTION_DOWNLOAD = 'transcodely_progress_download';
	const LAST_EXPORT     = 'transcodely_progress_export_';
	const LAST_EXPORT_TTL = 86400;

	/**
	 * Pages of 100 the HTML view reads (the newest 300 records); Export CSV has them all.
	 */
	const VIEW_PAGES = 3;

	/**
	 * Hook the page and its handlers in.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_' . self::ACTION_EXPORT, array( __CLASS__, 'post_export' ) );
		add_action( 'admin_post_' . self::ACTION_DOWNLOAD, array( __CLASS__, 'post_download' ) );
	}

	/**
	 * Capability needed for the page and every action.
	 *
	 * @return string
	 */
	public static function capability() {
		/**
		 * Filter the capability needed to see the Video progress page and export from it.
		 *
		 * @param string $capability Default `manage_options`.
		 */
		$cap = apply_filters( 'transcodely_progress_capability', 'manage_options' );
		return is_string( $cap ) && '' !== $cap ? $cap : 'manage_options';
	}

	/**
	 * Add Users > Video progress.
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_users_page(
			__( 'Video progress', 'transcodely-video' ),
			__( 'Video progress', 'transcodely-video' ),
			self::capability(),
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Die unless the current user may use the page.
	 *
	 * @return void
	 */
	private static function require_capability() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to see video progress.', 'transcodely-video' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * The reports client (its calls fail with `not_configured` when no API key is saved).
	 *
	 * @return Progress_Reports
	 */
	private static function reports() {
		return new Progress_Reports( Api_Client::from_settings() );
	}

	/**
	 * Page URL with arguments.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	private static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'users.php' ) );
	}

	/**
	 * A GET parameter as a trimmed string ('' when absent).
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function get_param( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked in render() before any value reaches the API.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? trim( sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) ) : '';
	}

	/**
	 * "YYYY-MM-DD" to the RFC 3339 start of that day (UTC), or null.
	 *
	 * @param string $date Date.
	 * @return string|null
	 */
	private static function day_start( $date ) {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return $date . 'T00:00:00Z';
	}

	/**
	 * Page callback.
	 *
	 * @return void
	 */
	public static function render() {
		self::require_capability();

		$wants_api = '' !== self::get_param( 'tp_video' ) || '' !== self::get_param( 'tp_tag' ) || '' !== self::get_param( 'tp_videos' ) || '' !== self::get_param( 'tp_export' );
		$nonce_ok  = wp_verify_nonce( self::get_param( '_tpnonce' ), self::NONCE_VIEW );

		echo '<div class="wrap"><h1>' . esc_html__( 'Video progress', 'transcodely-video' ) . '</h1>';
		echo '<p>' . esc_html__( 'Percent played is the share of a video that was played in the Transcodely player. Transcodely limits how fast progress can grow (at most 2.5 times the real time since the last report), which stops skipping to the end and fast scripted reports. That limits how fast progress can grow, not whether anyone was looking at the screen.', 'transcodely-video' ) . '</p>';
		echo '<p>' . esc_html__( 'Names come from this site only. Transcodely holds viewer ids (wp_ followed by 32 characters), never names or email addresses. A viewer id this site does not recognise is shown as it is.', 'transcodely-video' ) . '</p>';

		$error = Progress_Messages::for_known_code( sanitize_key( self::get_param( 'tp_error' ) ) );
		if ( null !== $error ) {
			self::notice( 'error', $error );
		}
		if ( $wants_api && ! $nonce_ok ) {
			self::notice( 'warning', __( 'This link has expired. Submit the form again.', 'transcodely-video' ) );
			$wants_api = false;
		}

		self::render_video_section( $wants_api );
		self::render_summary_section( $wants_api );
		self::render_export_section( $wants_api );
		echo '</div>';
	}

	/**
	 * One admin notice.
	 *
	 * @param string $type    error|warning|info|success.
	 * @param string $message Plain text.
	 * @return void
	 */
	private static function notice( $type, $message ) {
		printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * Hidden fields every GET form carries.
	 *
	 * @return void
	 */
	private static function view_fields() {
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<input type="hidden" name="_tpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_VIEW ) ) . '">';
	}

	/**
	 * Viewers of one video.
	 *
	 * @param bool $run Whether to call the API.
	 * @return void
	 */
	private static function render_video_section( $run ) {
		$video     = self::get_param( 'tp_video' );
		$completed = self::get_param( 'tp_completed' );
		$after     = self::get_param( 'tp_after' );

		echo '<h2>' . esc_html__( 'Viewers of one video', 'transcodely-video' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'users.php' ) ) . '">';
		self::view_fields();
		echo '<p><label>' . esc_html__( 'Video id', 'transcodely-video' ) . ' <input type="text" name="tp_video" placeholder="vid_…" value="' . esc_attr( $video ) . '"></label> ';
		echo '<label>' . esc_html__( 'Completed', 'transcodely-video' ) . ' <select name="tp_completed">';
		foreach ( array(
			''    => __( 'Any', 'transcodely-video' ),
			'yes' => __( 'Yes', 'transcodely-video' ),
			'no'  => __( 'No', 'transcodely-video' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $completed, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label> ';
		echo '<label>' . esc_html__( 'Updated after', 'transcodely-video' ) . ' <input type="date" name="tp_after" value="' . esc_attr( $after ) . '"></label> ';
		submit_button( __( 'Show viewers', 'transcodely-video' ), 'secondary', '', false );
		echo '</p></form>';

		if ( ! $run || '' === $video ) {
			return;
		}
		$since = self::day_start( $after );
		if ( '' !== $after && null === $since ) {
			self::notice( 'error', (string) Progress_Messages::for_known_code( 'invalid_date' ) );
			return;
		}
		$filter = 'yes' === $completed ? true : ( 'no' === $completed ? false : null );
		try {
			$page = self::reports()->list_for_video( $video, $filter, $since, null, self::VIEW_PAGES );
		} catch ( Api_Error $e ) {
			self::notice( 'error', Progress_Messages::for_error( $e ) );
			return;
		}
		self::render_records( $page['records'] );
		if ( null !== $page['next'] ) {
			echo '<p class="transcodely-progress-capped">' . esc_html(
				sprintf(
					/* translators: %d: number of records shown. */
					__( 'Showing the newest %d viewers. Use Export CSV for all of them.', 'transcodely-video' ),
					count( $page['records'] )
				)
			) . '</p>';
		}
	}

	/**
	 * The records table.
	 *
	 * @param array[] $records Records from Progress_Reports::list_for_video().
	 * @return void
	 */
	private static function render_records( array $records ) {
		if ( empty( $records ) ) {
			echo '<p>' . esc_html__( 'Nobody has played this video yet (or no one matches the filters).', 'transcodely-video' ) . '</p>';
			return;
		}
		$users = Viewer_Index::users_for( array_column( $records, 'viewer_id' ) );
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Viewer', 'transcodely-video' ), __( 'Percent played', 'transcodely-video' ), __( 'Played', 'transcodely-video' ), __( 'Completed', 'transcodely-video' ), __( 'Last activity', 'transcodely-video' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $records as $r ) {
			echo '<tr><td>';
			if ( isset( $users[ $r['viewer_id'] ] ) ) {
				// Display name only: the login name is not shown on this page.
				$user  = $users[ $r['viewer_id'] ];
				$label = '' !== (string) $user->display_name ? (string) $user->display_name : __( '(no display name)', 'transcodely-video' );
				if ( current_user_can( 'edit_user', $user->ID ) ) {
					echo '<a href="' . esc_url( get_edit_user_link( $user->ID ) ) . '">' . esc_html( $label ) . '</a>';
				} else {
					echo esc_html( $label );
				}
			} else {
				echo '<code>' . esc_html( $r['viewer_id'] ) . '</code>';
			}
			echo '</td><td>' . esc_html( self::percent( $r['percent_played'] ) ) . '</td>';
			echo '<td>' . esc_html( self::duration( $r['played_seconds'] ) . ' / ' . self::duration( $r['duration_seconds'] ) ) . '</td>';
			echo '<td>' . esc_html( $r['completed'] ? sprintf( /* translators: %s: date and time. */ __( 'Yes, %s', 'transcodely-video' ), self::when( $r['completed_at'] ) ) : __( 'No', 'transcodely-video' ) ) . '</td>';
			echo '<td>' . esc_html( self::when( $r['updated_at'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Course roll-up.
	 *
	 * @param bool $run Whether to call the API.
	 * @return void
	 */
	private static function render_summary_section( $run ) {
		$tag    = self::get_param( 'tp_tag' );
		$videos = self::get_param( 'tp_videos' );

		echo '<h2>' . esc_html__( 'Course summary', 'transcodely-video' ) . '</h2>';
		echo '<p>' . esc_html__( 'A course is a tag on your Transcodely videos. Enter the tag, or a list of video ids.', 'transcodely-video' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'users.php' ) ) . '">';
		self::view_fields();
		echo '<p><label>' . esc_html__( 'Tag', 'transcodely-video' ) . ' <input type="text" name="tp_tag" value="' . esc_attr( $tag ) . '"></label> ';
		echo '<label>' . esc_html__( 'or video ids', 'transcodely-video' ) . ' <input type="text" name="tp_videos" class="regular-text" placeholder="vid_…, vid_…" value="' . esc_attr( $videos ) . '"></label> ';
		submit_button( __( 'Show summary', 'transcodely-video' ), 'secondary', '', false );
		echo '</p></form>';

		if ( ! $run || ( '' === $tag && '' === $videos ) ) {
			return;
		}
		try {
			$summary = self::reports()->summarize( '' !== $tag ? $tag : null, preg_split( '/[\s,]+/', $videos, -1, PREG_SPLIT_NO_EMPTY ) );
		} catch ( Api_Error $e ) {
			self::notice( 'error', Progress_Messages::for_error( $e ) );
			return;
		}
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: number of videos, 2: number of viewers, 3: number of viewers who completed every video. */
					__( '%1$d videos, %2$d viewers, %3$d of them completed every video.', 'transcodely-video' ),
					$summary['video_count'],
					$summary['viewer_count'],
					$summary['viewers_completed_all']
				)
			)
		);
		if ( empty( $summary['videos'] ) ) {
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Video', 'transcodely-video' ), __( 'Viewers', 'transcodely-video' ), __( 'Completed', 'transcodely-video' ), __( 'Average percent played', 'transcodely-video' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $summary['videos'] as $v ) {
			$view = self::url(
				array(
					'tp_video' => $v['video_id'],
					'_tpnonce' => wp_create_nonce( self::NONCE_VIEW ),
				)
			);
			echo '<tr><td><a href="' . esc_url( $view ) . '">' . esc_html( null !== $v['title'] ? $v['title'] : $v['video_id'] ) . '</a></td>';
			echo '<td>' . esc_html( (string) $v['viewers'] ) . '</td><td>' . esc_html( (string) $v['completed'] ) . '</td>';
			echo '<td>' . esc_html( null === $v['average_percent_played'] ? '—' : self::percent( $v['average_percent_played'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Export form and the status of the latest export.
	 *
	 * @param bool $run Whether to call the API.
	 * @return void
	 */
	private static function render_export_section( $run ) {
		echo '<h2>' . esc_html__( 'Export CSV', 'transcodely-video' ) . '</h2>';
		echo '<p>' . esc_html__( 'Transcodely builds the file in the background. It lists viewer ids, not names, and is deleted 7 days after it is built. At most 5 exports per hour.', 'transcodely-video' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_EXPORT ) . '">';
		wp_nonce_field( self::NONCE_EXPORT );
		echo '<p><label>' . esc_html__( 'Video id', 'transcodely-video' ) . ' <input type="text" name="tp_video" placeholder="vid_…"></label> ';
		echo '<label>' . esc_html__( 'or tag', 'transcodely-video' ) . ' <input type="text" name="tp_tag"></label> ';
		echo '<label>' . esc_html__( 'Updated after', 'transcodely-video' ) . ' <input type="date" name="tp_after"></label> ';
		submit_button( __( 'Export CSV', 'transcodely-video' ), 'primary', '', false );
		echo '</p></form>';

		$id = self::get_param( 'tp_export' );
		if ( '' === $id ) {
			$stored = get_transient( self::LAST_EXPORT . get_current_user_id() );
			$id     = is_string( $stored ) ? $stored : '';
			if ( '' !== $id ) {
				$check = self::url(
					array(
						'tp_export' => $id,
						'_tpnonce'  => wp_create_nonce( self::NONCE_VIEW ),
					)
				);
				echo '<p>' . esc_html__( 'Your latest export:', 'transcodely-video' ) . ' <code>' . esc_html( $id ) . '</code> <a class="button" href="' . esc_url( $check ) . '">' . esc_html__( 'Check status', 'transcodely-video' ) . '</a></p>';
			}
			return;
		}
		if ( ! $run ) {
			return;
		}
		try {
			$export = self::reports()->get_export( $id );
		} catch ( Api_Error $e ) {
			self::notice( 'error', Progress_Messages::for_error( $e ) );
			return;
		}
		self::render_export_status( $export );
	}

	/**
	 * One export's status (never its link).
	 *
	 * @param array $export Export from Progress_Reports::get_export().
	 * @return void
	 */
	private static function render_export_status( array $export ) {
		$check = self::url(
			array(
				'tp_export' => $export['id'],
				'_tpnonce'  => wp_create_nonce( self::NONCE_VIEW ),
			)
		);
		echo '<div class="transcodely-export"><p><code>' . esc_html( $export['id'] ) . '</code> ';
		switch ( $export['status'] ) {
			case 'pending':
				echo esc_html__( 'Being built.', 'transcodely-video' ) . ' <a class="button" href="' . esc_url( $check ) . '">' . esc_html__( 'Check status', 'transcodely-video' ) . '</a>';
				break;
			case 'ready':
				echo esc_html(
					sprintf(
						/* translators: %d: number of rows. */
						_n( 'Ready: %d row.', 'Ready: %d rows.', (int) $export['row_count'], 'transcodely-video' ),
						(int) $export['row_count']
					)
				);
				echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_DOWNLOAD ) . '">';
				echo '<input type="hidden" name="tp_export" value="' . esc_attr( $export['id'] ) . '">';
				wp_nonce_field( self::NONCE_DOWNLOAD );
				submit_button( __( 'Download CSV', 'transcodely-video' ), 'primary', '', false );
				echo '</form><p>';
				break;
			case 'failed':
				echo esc_html( Progress_Messages::for_export_failure( $export['failure_code'] ) );
				break;
			case 'expired':
				echo esc_html__( 'This export is no longer available. Create a new one.', 'transcodely-video' );
				break;
			default:
				echo esc_html__( 'Transcodely sent a status the plugin does not know. Check again in a minute.', 'transcodely-video' );
		}
		echo '</p></div>';
	}

	/**
	 * Admin-post: create an export, then come back to its status.
	 *
	 * @return void
	 */
	public static function post_export() {
		wp_safe_redirect( self::handle_export() );
		exit;
	}

	/**
	 * Create an export. Capability, then nonce, then the API.
	 *
	 * @return string Where to send the browser next.
	 */
	public static function handle_export() {
		self::require_capability();
		check_admin_referer( self::NONCE_EXPORT );
		$video = isset( $_POST['tp_video'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['tp_video'] ) ) ) : '';
		$tag   = isset( $_POST['tp_tag'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['tp_tag'] ) ) ) : '';
		$date  = isset( $_POST['tp_after'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['tp_after'] ) ) ) : '';
		$after = self::day_start( $date );
		if ( '' !== $date && null === $after ) {
			return self::url( array( 'tp_error' => 'invalid_date' ) );
		}
		try {
			$export = self::reports()->create_export( '' !== $video ? $video : null, '' !== $tag ? $tag : null, $after );
		} catch ( Api_Error $e ) {
			return self::url( array( 'tp_error' => self::error_code( $e ) ) );
		}
		if ( '' === $export['id'] ) {
			return self::url( array( 'tp_error' => 'invalid_response' ) );
		}
		// Only the id is kept (a day, for this user): it is useless without the API key.
		set_transient( self::LAST_EXPORT . get_current_user_id(), $export['id'], self::LAST_EXPORT_TTL );
		return self::url(
			array(
				'tp_export' => $export['id'],
				'_tpnonce'  => wp_create_nonce( self::NONCE_VIEW ),
			)
		);
	}

	/**
	 * Admin-post: send the browser to a fresh download link.
	 *
	 * @return void
	 */
	public static function post_download() {
		$target = self::handle_download();
		if ( null === $target['download'] ) {
			wp_safe_redirect( $target['back'] );
			exit;
		}
		nocache_headers();
		header( 'Cache-Control: no-store, private, max-age=0' );
		header( 'Referrer-Policy: no-referrer' );
		wp_safe_redirect( self::download_location( $target['download'] ), 303 );
		exit;
	}

	/**
	 * Where a download redirect goes: the link itself when it is https (its host, Transcodely's
	 * storage, is then allowed for this request only), otherwise the dashboard.
	 *
	 * @param string $url Download link from the API.
	 * @return string The validated redirect target.
	 */
	public static function download_location( $url ) {
		if ( ! self::allow_download_host( $url ) ) {
			return admin_url();
		}
		return wp_validate_redirect( (string) $url, admin_url() );
	}

	/**
	 * Let wp_safe_redirect() follow a download link: adds the link's host to
	 * `allowed_redirect_hosts` for the rest of this request. Only https links qualify.
	 *
	 * @param string $url Download link from the API.
	 * @return bool Whether the host was allowed.
	 */
	public static function allow_download_host( $url ) {
		$url  = (string) $url;
		$host = 0 === strpos( $url, 'https://' ) ? wp_parse_url( $url, PHP_URL_HOST ) : null;
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts   = (array) $hosts;
				$hosts[] = $host;
				return $hosts;
			}
		);
		return true;
	}

	/**
	 * Resolve the download. The link only lives in this return value: it is never stored.
	 *
	 * @return array{download:string|null,back:string}
	 */
	public static function handle_download() {
		self::require_capability();
		check_admin_referer( self::NONCE_DOWNLOAD );
		$id   = isset( $_POST['tp_export'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['tp_export'] ) ) ) : '';
		$back = self::url(
			array(
				'tp_export' => $id,
				'_tpnonce'  => wp_create_nonce( self::NONCE_VIEW ),
			)
		);
		try {
			$url = self::reports()->download_url( $id );
		} catch ( Api_Error $e ) {
			return array(
				'download' => null,
				'back'     => add_query_arg( 'tp_error', self::error_code( $e ), $back ),
			);
		}
		return array(
			'download' => $url,
			'back'     => $back,
		);
	}

	/**
	 * A code safe to carry in a URL: the specific one if any, else the Connect one.
	 *
	 * @param Api_Error $e Error.
	 * @return string
	 */
	private static function error_code( Api_Error $e ) {
		foreach ( array( $e->get_detail_code(), $e->get_error_code() ) as $code ) {
			$code = sanitize_key( $code );
			if ( '' !== $code && null !== Progress_Messages::for_known_code( $code ) ) {
				return $code;
			}
		}
		// Unknown: the page shows nothing for unknown codes, so carry the generic one.
		return 'unavailable';
	}

	/**
	 * "81%".
	 *
	 * @param float $share 0..1.
	 * @return string
	 */
	private static function percent( $share ) {
		return (string) round( 100 * (float) $share ) . '%';
	}

	/**
	 * Seconds as m:ss or h:mm:ss.
	 *
	 * @param float $seconds Seconds.
	 * @return string
	 */
	private static function duration( $seconds ) {
		$total = (int) round( (float) $seconds );
		$h     = intdiv( $total, 3600 );
		$m     = intdiv( $total % 3600, 60 );
		$s     = $total % 60;
		return $h > 0 ? sprintf( '%d:%02d:%02d', $h, $m, $s ) : sprintf( '%d:%02d', $m, $s );
	}

	/**
	 * RFC 3339 time in the site's format, or a dash.
	 *
	 * @param string|null $time Time.
	 * @return string
	 */
	private static function when( $time ) {
		$ts = null === $time ? false : strtotime( $time );
		return false === $ts ? '—' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}
}
