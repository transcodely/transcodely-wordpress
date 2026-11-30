<?php
/**
 * CONTRACT FILE: course-owner progress reports.
 *
 * Checked against the Transcodely API protos (API 5.53.0, 2026-11-30):
 * proto/transcodely/v1/viewer_progress.proto (ListViewerProgress by video_id),
 * proto/transcodely/v1/viewer_progress_report.proto (SummarizeViewerProgress,
 * CreateProgressExport, GetProgressExport) and video.proto (the VideoService RPCs).
 * Everything that depends on those RPC names, field names and response shapes lives
 * here and nowhere else. Every assumption carries a CONTRACT-ASSUMPTION comment.
 *
 * The export download link is a credential (the proto: "Treat it like a password").
 * This class never keeps it: get_export() drops it from the record it returns, and only
 * download_url() hands it out, to a caller that uses it at once.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Contract;

use Transcodely\WP\Api_Client;
use Transcodely\WP\Api_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ListViewerProgress by video, SummarizeViewerProgress, progress exports.
 */
final class Progress_Reports {

	// CONTRACT-ASSUMPTION: all four RPCs are on VideoService (video.proto).
	const SERVICE = 'VideoService';

	// CONTRACT-ASSUMPTION: ListViewerProgress page_size is 1-100 (viewer_progress.proto).
	const MAX_PAGE_SIZE = 100;

	/**
	 * Most pages one walk fetches, so a walk always ends (at most MAX_PAGES x 100 records).
	 */
	const MAX_PAGES = 10;

	// CONTRACT-ASSUMPTION: SummarizeViewerProgress takes 1-200 video_ids.
	const MAX_SUMMARY_VIDEOS = 200;

	// CONTRACT-ASSUMPTION: export ids are `pex_` + [a-zA-Z0-9_-], at most 32 characters.
	const EXPORT_ID_PATTERN = '/^pex_[A-Za-z0-9_-]{1,28}$/';

	const VIDEO_ID_PATTERN = '/^vid_[A-Za-z0-9_-]{1,28}$/';

	// CONTRACT-ASSUMPTION: tags are 1-256 characters (min_len 1, max_len 256).
	const MAX_TAG_CHARS = 256;

	// CONTRACT-ASSUMPTION: ProgressExportStatus is emitted as these lowercase strings.
	const EXPORT_STATUSES = array( 'pending', 'ready', 'failed', 'expired' );

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Api_Client $client Client (holds the API key; nothing here sees it).
	 */
	public function __construct( Api_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Every viewer's record for one video, newest updated first, walking pages until the
	 * API has no more, a page token repeats, or MAX_PAGES pages were read.
	 *
	 * @param string      $video_id      `vid_…`.
	 * @param bool|null   $completed     Only completed (true) or not completed (false) records; null = all.
	 * @param string|null $updated_after RFC 3339 time; null = all.
	 * @param string|null $page_token    Start from this page token (a previous walk's `next`).
	 * @param int         $max_pages     Page cap (1..MAX_PAGES).
	 * @return array{records:array[],next:string|null,pages:int}
	 * @throws Api_Error On any API failure, or a bad argument (code invalid_argument).
	 */
	public function list_for_video( $video_id, $completed = null, $updated_after = null, $page_token = null, $max_pages = self::MAX_PAGES ) {
		if ( 1 !== preg_match( self::VIDEO_ID_PATTERN, (string) $video_id ) ) {
			throw new Api_Error( 'invalid_argument', 'video_id', 0 );
		}
		$max_pages = max( 1, min( self::MAX_PAGES, (int) $max_pages ) );
		$records   = array();
		$seen      = array();
		$token     = ( null !== $page_token && '' !== $page_token ) ? (string) $page_token : null;
		$pages     = 0;
		while ( $pages < $max_pages ) {
			// CONTRACT-ASSUMPTION: request fields video_id, page_size, page_token, completed (bool),
			// updated_after (RFC 3339 Timestamp JSON); exactly one selector (video_id here).
			$body = array(
				'video_id'  => (string) $video_id,
				'page_size' => self::MAX_PAGE_SIZE,
			);
			if ( null !== $token ) {
				$body['page_token'] = $token;
			}
			if ( null !== $completed ) {
				$body['completed'] = (bool) $completed;
			}
			if ( null !== $updated_after ) {
				$body['updated_after'] = (string) $updated_after;
			}
			$response = $this->client->call( self::SERVICE, 'ListViewerProgress', $body );
			++$pages;
			// CONTRACT-ASSUMPTION: response `progress` is a list of viewer_progress objects.
			$items = isset( $response['progress'] ) && is_array( $response['progress'] ) ? $response['progress'] : array();
			foreach ( $items as $item ) {
				$record = is_array( $item ) ? self::record( $item, (string) $video_id ) : null;
				if ( null !== $record ) {
					$records[] = $record;
				}
			}
			// CONTRACT-ASSUMPTION: `next_page_token` is absent (optional) on the last page.
			$next = isset( $response['next_page_token'] ) && is_string( $response['next_page_token'] ) && '' !== $response['next_page_token'] ? $response['next_page_token'] : null;
			if ( null === $next || isset( $seen[ $next ] ) || $next === $token ) {
				$token = null;
				break;
			}
			$seen[ $next ] = true;
			$token         = $next;
		}
		return array(
			'records' => $records,
			'next'    => $token,
			'pages'   => $pages,
		);
	}

	/**
	 * One progress record, normalized. Records for another video are dropped.
	 *
	 * @param array  $p        Decoded viewer_progress.
	 * @param string $video_id Expected video id.
	 * @return array|null
	 */
	private static function record( array $p, $video_id ) {
		// CONTRACT-ASSUMPTION: viewer_progress fields viewer_id, video_id, percent_played (0-1),
		// played_seconds, duration_seconds, position_seconds, completed (bool), completed_at and
		// updated_at (RFC 3339, completed_at optional). percent_played / played_seconds were
		// percent_watched / watched_seconds before the first release; the old
		// names are not read (an absent field is 0).
		$viewer = isset( $p['viewer_id'] ) && is_string( $p['viewer_id'] ) ? $p['viewer_id'] : '';
		if ( '' === $viewer || ( isset( $p['video_id'] ) && $p['video_id'] !== $video_id ) ) {
			return null;
		}
		return array(
			'viewer_id'        => $viewer,
			'percent_played'   => self::share( isset( $p['percent_played'] ) ? $p['percent_played'] : null ),
			'played_seconds'   => self::number( isset( $p['played_seconds'] ) ? $p['played_seconds'] : null ),
			'duration_seconds' => self::number( isset( $p['duration_seconds'] ) ? $p['duration_seconds'] : null ),
			'completed'        => isset( $p['completed'] ) && true === $p['completed'],
			'completed_at'     => self::text( isset( $p['completed_at'] ) ? $p['completed_at'] : null ),
			'updated_at'       => self::text( isset( $p['updated_at'] ) ? $p['updated_at'] : null ),
		);
	}

	/**
	 * Roll-up across the videos carrying a tag, or a list of video ids. Exactly one is used.
	 *
	 * @param string|null $tag       Tag, or null.
	 * @param string[]    $video_ids Video ids (used when $tag is null).
	 * @return array{video_count:int,viewer_count:int,viewers_completed_all:int,videos:array[]}
	 * @throws Api_Error On any API failure or a bad argument.
	 */
	public function summarize( $tag = null, array $video_ids = array() ) {
		if ( null !== $tag && '' !== $tag ) {
			// CONTRACT-ASSUMPTION: request field `tag` (1-256 characters).
			$body = array( 'tag' => self::tag( $tag ) );
		} else {
			$ids = array();
			foreach ( $video_ids as $id ) {
				if ( is_string( $id ) && 1 === preg_match( self::VIDEO_ID_PATTERN, $id ) ) {
					$ids[ $id ] = $id;
				}
			}
			if ( empty( $ids ) || count( $ids ) > self::MAX_SUMMARY_VIDEOS ) {
				throw new Api_Error( 'invalid_argument', 'video_ids', 0 );
			}
			// CONTRACT-ASSUMPTION: request field `video_ids` (1-200 entries).
			$body = array( 'video_ids' => array_values( $ids ) );
		}
		$response = $this->client->call( self::SERVICE, 'SummarizeViewerProgress', $body );
		// CONTRACT-ASSUMPTION: response `summary` with video_count, viewer_count,
		// viewers_completed_all (int32, JSON numbers) and videos[] of {video_id, title, viewers,
		// completed, average_percent_played (optional double, absent with no viewers)}.
		$s      = isset( $response['summary'] ) && is_array( $response['summary'] ) ? $response['summary'] : array();
		$videos = array();
		foreach ( isset( $s['videos'] ) && is_array( $s['videos'] ) ? $s['videos'] : array() as $v ) {
			if ( ! is_array( $v ) || ! isset( $v['video_id'] ) || ! is_string( $v['video_id'] ) ) {
				continue;
			}
			$videos[] = array(
				'video_id'               => $v['video_id'],
				'title'                  => self::text( isset( $v['title'] ) ? $v['title'] : null ),
				'viewers'                => (int) self::number( isset( $v['viewers'] ) ? $v['viewers'] : null ),
				'completed'              => (int) self::number( isset( $v['completed'] ) ? $v['completed'] : null ),
				'average_percent_played' => array_key_exists( 'average_percent_played', $v ) && null !== $v['average_percent_played'] ? self::share( $v['average_percent_played'] ) : null,
			);
		}
		return array(
			'video_count'           => (int) self::number( isset( $s['video_count'] ) ? $s['video_count'] : null ),
			'viewer_count'          => (int) self::number( isset( $s['viewer_count'] ) ? $s['viewer_count'] : null ),
			'viewers_completed_all' => (int) self::number( isset( $s['viewers_completed_all'] ) ? $s['viewers_completed_all'] : null ),
			'videos'                => $videos,
		);
	}

	/**
	 * Start a CSV export of one video's records or a tag's.
	 *
	 * @param string|null $video_id      Video id, or null for a tag export.
	 * @param string|null $tag           Tag (used when $video_id is null).
	 * @param string|null $updated_after RFC 3339 time, or null.
	 * @return array The export, without any download link (see export()).
	 * @throws Api_Error On any API failure or a bad argument.
	 */
	public function create_export( $video_id = null, $tag = null, $updated_after = null ) {
		// CONTRACT-ASSUMPTION: CreateProgressExport takes exactly one of video_id | tag, plus an
		// optional updated_after; the response wraps the export in `export`.
		if ( null !== $video_id && '' !== $video_id ) {
			if ( 1 !== preg_match( self::VIDEO_ID_PATTERN, (string) $video_id ) ) {
				throw new Api_Error( 'invalid_argument', 'video_id', 0 );
			}
			$body = array( 'video_id' => (string) $video_id );
		} elseif ( null !== $tag && '' !== $tag ) {
			$body = array( 'tag' => self::tag( $tag ) );
		} else {
			throw new Api_Error( 'invalid_argument', 'video_id', 0 );
		}
		if ( null !== $updated_after ) {
			$body['updated_after'] = (string) $updated_after;
		}
		$response = $this->client->call( self::SERVICE, 'CreateProgressExport', $body );
		return self::export( isset( $response['export'] ) && is_array( $response['export'] ) ? $response['export'] : array() );
	}

	/**
	 * One export's state, WITHOUT its download link (which this call discards).
	 *
	 * @param string $id `pex_…`.
	 * @return array
	 * @throws Api_Error On any API failure or a bad id.
	 */
	public function get_export( $id ) {
		$raw = $this->fetch_export( $id );
		return self::export( $raw );
	}

	/**
	 * A fresh download link for a ready export, for immediate use. Never store or log it.
	 *
	 * @param string $id `pex_…`.
	 * @return string|null The https link, or null when the export is not ready (or the link is unusable).
	 * @throws Api_Error On any API failure or a bad id.
	 */
	public function download_url( $id ) {
		$raw = $this->fetch_export( $id );
		$out = self::export( $raw );
		// CONTRACT-ASSUMPTION: `download_url` is set only while status is "ready", and is a fresh
		// one-hour link on every GetProgressExport call.
		if ( 'ready' !== $out['status'] || ! isset( $raw['download_url'] ) || ! is_string( $raw['download_url'] ) ) {
			return null;
		}
		$url = $raw['download_url'];
		return 0 === strpos( $url, 'https://' ) && false === strpbrk( $url, "\r\n\t \"'<>" ) ? $url : null;
	}

	/**
	 * Raw GetProgressExport `export` object.
	 *
	 * @param string $id Export id.
	 * @return array
	 * @throws Api_Error On failure.
	 */
	private function fetch_export( $id ) {
		if ( 1 !== preg_match( self::EXPORT_ID_PATTERN, (string) $id ) ) {
			throw new Api_Error( 'invalid_argument', 'id', 0 );
		}
		// CONTRACT-ASSUMPTION: GetProgressExport takes `id` (not export_id) and wraps the export in `export`.
		$response = $this->client->call( self::SERVICE, 'GetProgressExport', array( 'id' => (string) $id ) );
		return isset( $response['export'] ) && is_array( $response['export'] ) ? $response['export'] : array();
	}

	/**
	 * Normalize an export object. download_url is never copied.
	 *
	 * @param array $e Decoded progress_export.
	 * @return array{id:string,status:string,row_count:int|null,failure_code:string|null,failure_message:string|null,video_id:string|null,tag:string|null,created_at:string|null,expires_at:string|null}
	 */
	private static function export( array $e ) {
		$status = isset( $e['status'] ) && is_string( $e['status'] ) && in_array( $e['status'], self::EXPORT_STATUSES, true ) ? $e['status'] : 'unknown';
		$id     = isset( $e['id'] ) && is_string( $e['id'] ) && 1 === preg_match( self::EXPORT_ID_PATTERN, $e['id'] ) ? $e['id'] : '';
		return array(
			'id'              => $id,
			'status'          => $status,
			// CONTRACT-ASSUMPTION: row_count is an int64, so protobuf JSON sends it as a string.
			'row_count'       => isset( $e['row_count'] ) && is_numeric( $e['row_count'] ) ? (int) $e['row_count'] : null,
			// CONTRACT-ASSUMPTION: failure_code is export_too_large | hosting_not_enabled | internal_error.
			'failure_code'    => isset( $e['failure_code'] ) && is_string( $e['failure_code'] ) && 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $e['failure_code'] ) ? $e['failure_code'] : null,
			'failure_message' => self::text( isset( $e['failure_message'] ) ? $e['failure_message'] : null ),
			'video_id'        => self::text( isset( $e['video_id'] ) ? $e['video_id'] : null ),
			'tag'             => self::text( isset( $e['tag'] ) ? $e['tag'] : null ),
			'created_at'      => self::text( isset( $e['created_at'] ) ? $e['created_at'] : null ),
			'expires_at'      => self::text( isset( $e['expires_at'] ) ? $e['expires_at'] : null ),
		);
	}

	/**
	 * Validate a tag.
	 *
	 * @param string $tag Tag.
	 * @return string
	 * @throws Api_Error When empty or too long.
	 */
	private static function tag( $tag ) {
		$tag   = trim( (string) $tag );
		$chars = preg_split( '//u', $tag, -1, PREG_SPLIT_NO_EMPTY );
		if ( '' === $tag || ! is_array( $chars ) || count( $chars ) > self::MAX_TAG_CHARS ) {
			throw new Api_Error( 'invalid_argument', 'tag', 0 );
		}
		return $tag;
	}

	/**
	 * A 0..1 share.
	 *
	 * @param mixed $v Value.
	 * @return float
	 */
	private static function share( $v ) {
		return is_numeric( $v ) ? max( 0.0, min( 1.0, (float) $v ) ) : 0.0;
	}

	/**
	 * A finite non-negative number.
	 *
	 * @param mixed $v Value.
	 * @return float
	 */
	private static function number( $v ) {
		return is_numeric( $v ) && is_finite( (float) $v ) ? max( 0.0, (float) $v ) : 0.0;
	}

	/**
	 * A non-empty string or null.
	 *
	 * @param mixed $v Value.
	 * @return string|null
	 */
	private static function text( $v ) {
		return is_string( $v ) && '' !== $v ? $v : null;
	}
}
