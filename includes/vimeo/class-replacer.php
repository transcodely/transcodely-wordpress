<?php
/**
 * Apply the Vimeo -> Transcodely rewrite across a site's posts and pages, with undo.
 *
 * - preview(): read-only; lists the posts whose content would change.
 * - apply(): for each post, first stores the current content as a revision
 *   (wp_save_post_revision; if WordPress declines because the newest revision already
 *   equals the content, that revision is used), then writes the new content. A post whose
 *   post type has revisions turned off is skipped, so an original is never lost. Each run is
 *   recorded in the option `transcodely_vimeo_runs` with, per post, the revision holding the
 *   original and a SHA-256 of the content as stored after the write.
 * - undo(): puts a post's original content back only if its current content still hashes to
 *   what the run wrote; an edited post is reported as skipped and left alone.
 *
 * Only post_content changes (title, excerpt, status untouched), in apply and undo.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Vimeo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site-wide preview, apply and undo of the Vimeo rewrite.
 */
class Replacer {

	const OPTION    = 'transcodely_vimeo_runs';
	const KEEP_RUNS = 20;
	const PAGE_SIZE = 100;
	const MAX_POSTS = 2000;
	const STATUSES  = array( 'publish', 'future', 'draft', 'pending', 'private' );
	const HASH_ALGO = 'sha256';

	/**
	 * Public post types except attachments.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/**
	 * Ids of candidate posts (content mentions "vimeo"), oldest first.
	 *
	 * @return int[]
	 */
	private function candidate_ids(): array {
		$ids  = array();
		$page = 1;
		do {
			$batch = get_posts(
				array(
					'post_type'      => self::post_types(),
					'post_status'    => self::STATUSES,
					's'              => 'vimeo',
					'fields'         => 'ids',
					'posts_per_page' => self::PAGE_SIZE,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				)
			);
			foreach ( $batch as $id ) {
				$ids[] = (int) $id;
			}
			++$page;
			$more = self::PAGE_SIZE === count( $batch ) && count( $ids ) < self::MAX_POSTS;
		} while ( $more );
		return array_slice( $ids, 0, self::MAX_POSTS );
	}

	/**
	 * Dry run. Changes nothing.
	 *
	 * @param Mapping $mapping Mapping.
	 * @return array{posts:array<int,array>,failed:array<int,array>,scanned:int,replaced:int,unmapped:int,truncated:bool}
	 */
	public function preview( Mapping $mapping ): array {
		$ids    = $this->candidate_ids();
		$result = array(
			'posts'     => array(),
			'failed'    => array(),
			'scanned'   => count( $ids ),
			'replaced'  => 0,
			'unmapped'  => 0,
			'truncated' => count( $ids ) >= self::MAX_POSTS,
		);
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$r = Rewriter::rewrite( (string) $post->post_content, $mapping );
			if ( null !== $r['error'] ) {
				$result['failed'][] = array(
					'post_id' => $id,
					'title'   => (string) $post->post_title,
					'reason'  => $r['error'],
				);
				continue;
			}
			if ( 0 === $r['replaced'] && 0 === $r['unmapped'] ) {
				continue;
			}
			$result['replaced'] += $r['replaced'];
			$result['unmapped'] += $r['unmapped'];
			$result['posts'][]   = array(
				'post_id'      => $id,
				'title'        => (string) $post->post_title,
				'post_type'    => (string) $post->post_type,
				'status'       => (string) $post->post_status,
				'replaced'     => $r['replaced'],
				'unmapped'     => $r['unmapped'],
				'unmapped_ids' => array_values( array_unique( $r['unmapped_ids'] ) ),
			);
		}
		return $result;
	}

	/**
	 * Rewrite the given posts. Only posts of public post types are touched, and only those whose
	 * content actually changes.
	 *
	 * @param Mapping $mapping  Mapping.
	 * @param int[]   $post_ids Posts chosen from the preview.
	 * @param int     $user_id  Who ran it.
	 * @return array{run_id:string,updated:array<int,array>,skipped:array<int,array>}
	 */
	public function apply( Mapping $mapping, array $post_ids, int $user_id ): array {
		$run     = array(
			'id'         => 'run_' . bin2hex( random_bytes( 6 ) ),
			'created_at' => time(),
			'user_id'    => $user_id,
			'undone_at'  => null,
			'posts'      => array(),
		);
		$skipped = array();
		$types   = self::post_types();

		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $id ) {
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post || ! in_array( $post->post_type, $types, true ) || ! in_array( $post->post_status, self::STATUSES, true ) ) {
				$skipped[] = self::skip( $id, 'not_found' );
				continue;
			}
			$original = (string) $post->post_content;
			$r        = Rewriter::rewrite( $original, $mapping );
			if ( null !== $r['error'] ) {
				$skipped[] = self::skip( $id, $r['error'] );
				continue;
			}
			if ( 0 === $r['replaced'] || $r['content'] === $original ) {
				$skipped[] = self::skip( $id, 'nothing_to_replace' );
				continue;
			}
			if ( ! wp_revisions_enabled( $post ) ) {
				$skipped[] = self::skip( $id, 'revisions_disabled' );
				continue;
			}
			$revision_id = $this->save_original( $post );
			if ( $revision_id <= 0 ) {
				$skipped[] = self::skip( $id, 'revision_failed' );
				continue;
			}
			$updated = self::write_content( $id, $r['content'] );
			if ( is_wp_error( $updated ) || ! $updated ) {
				$skipped[] = self::skip( $id, 'update_failed' );
				continue;
			}
			clean_post_cache( $id );
			$stored         = get_post( $id );
			$run['posts'][] = array(
				'post_id'     => $id,
				'revision_id' => $revision_id,
				'hash'        => self::hash( $stored ? (string) $stored->post_content : '' ),
				'replaced'    => $r['replaced'],
				'restored'    => false,
			);
		}

		if ( ! empty( $run['posts'] ) ) {
			$this->store_run( $run );
		}
		return array(
			'run_id'  => empty( $run['posts'] ) ? '' : $run['id'],
			'updated' => $run['posts'],
			'skipped' => $skipped,
		);
	}

	/**
	 * Undo one run.
	 *
	 * @param string $run_id Run id.
	 * @return array{restored:int[],skipped:array<int,array>}|null Null when the run is unknown.
	 */
	public function undo( string $run_id ): ?array {
		$runs = $this->runs();
		if ( ! isset( $runs[ $run_id ] ) ) {
			return null;
		}
		$run      = $runs[ $run_id ];
		$restored = array();
		$skipped  = array();

		foreach ( $run['posts'] as $i => $entry ) {
			$id = (int) $entry['post_id'];
			if ( ! empty( $entry['restored'] ) ) {
				$skipped[] = self::skip( $id, 'already_restored' );
				continue;
			}
			clean_post_cache( $id );
			$post = get_post( $id );
			if ( ! $post ) {
				$skipped[] = self::skip( $id, 'missing' );
				continue;
			}
			if ( ! hash_equals( (string) $entry['hash'], self::hash( (string) $post->post_content ) ) ) {
				$skipped[] = self::skip( $id, 'edited_since' );
				continue;
			}
			$revision = get_post( (int) $entry['revision_id'] );
			if ( ! $revision || 'revision' !== $revision->post_type || (int) $revision->post_parent !== $id ) {
				$skipped[] = self::skip( $id, 'revision_missing' );
				continue;
			}
			$updated = self::write_content( $id, (string) $revision->post_content );
			if ( is_wp_error( $updated ) || ! $updated ) {
				$skipped[] = self::skip( $id, 'update_failed' );
				continue;
			}
			$run['posts'][ $i ]['restored'] = true;
			$restored[]                     = $id;
		}

		$run['undone_at'] = time();
		$runs[ $run_id ]  = $run;
		update_option( self::OPTION, $runs, false );

		return array(
			'restored' => $restored,
			'skipped'  => $skipped,
		);
	}

	/**
	 * Write post_content exactly as given. kses is lifted for this one confirmed write: for a
	 * user without unfiltered_html (multisite admins, DISALLOW_UNFILTERED_HTML) it would otherwise
	 * strip unrelated HTML that is already in the post, and undo could not restore byte for byte.
	 * The only new markup we add is our own block comment or shortcode. kses_init() afterwards
	 * puts the filters back exactly as WordPress sets them for the current user.
	 *
	 * @param int    $post_id Post id.
	 * @param string $content New content (unslashed).
	 * @return int|\WP_Error
	 */
	private static function write_content( int $post_id, string $content ) {
		kses_remove_filters();
		try {
			return wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( $content ),
				),
				true
			);
		} finally {
			kses_init();
		}
	}

	/**
	 * Recorded runs, newest first, keyed by run id.
	 *
	 * @return array<string,array>
	 */
	public function runs(): array {
		$runs = get_option( self::OPTION, array() );
		return is_array( $runs ) ? $runs : array();
	}

	/**
	 * Make sure a revision holds the current content; return its id (0 on failure).
	 *
	 * @param \WP_Post $post Post.
	 * @return int
	 */
	private function save_original( $post ): int {
		$content     = (string) $post->post_content;
		$revision_id = wp_save_post_revision( $post->ID );
		if ( is_int( $revision_id ) && $revision_id > 0 ) {
			$revision = get_post( $revision_id );
			if ( $revision && (string) $revision->post_content === $content ) {
				return $revision_id;
			}
		}
		// WordPress skips a revision when nothing changed since the newest one: use that one.
		$latest = wp_get_post_revisions(
			$post->ID,
			array(
				'numberposts' => 1,
				'orderby'     => 'ID',
				'order'       => 'DESC',
			)
		);
		$latest = $latest ? reset( $latest ) : null;
		if ( $latest && (string) $latest->post_content === $content ) {
			return (int) $latest->ID;
		}
		return 0;
	}

	/**
	 * Persist a run (newest first, last KEEP_RUNS kept). Never autoloaded.
	 *
	 * @param array $run Run.
	 * @return void
	 */
	private function store_run( array $run ): void {
		$runs = array( $run['id'] => $run ) + $this->runs();
		$runs = array_slice( $runs, 0, self::KEEP_RUNS, true );
		update_option( self::OPTION, $runs, false );
	}

	/**
	 * Content hash.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function hash( string $content ): string {
		return hash( self::HASH_ALGO, $content );
	}

	/**
	 * Skip entry.
	 *
	 * @param int    $post_id Post.
	 * @param string $reason  Code.
	 * @return array
	 */
	private static function skip( int $post_id, string $reason ): array {
		return array(
			'post_id' => $post_id,
			'reason'  => $reason,
		);
	}
}
