<?php
/**
 * Tools > Replace Vimeo embeds.
 *
 * 1. Upload a mapping file (CSV or JSON) of Vimeo ids and Transcodely video ids. It is read from
 *    PHP's upload temp file during the request (size-capped) and never saved to disk; the parsed
 *    map is kept in a per-user transient for an hour.
 * 2. Preview (dry run): which posts would change, how many embeds are mapped and unmapped.
 * 3. Apply, only with the confirmation box ticked. Originals go to post revisions first.
 * 4. Undo any recorded run; posts edited since are skipped and listed.
 *
 * Every action: manage_options + its own nonce.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Vimeo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tools > Replace Vimeo embeds admin page.
 */
class Tool_Page {

	const SLUG          = 'transcodely-vimeo';
	const CAPABILITY    = 'manage_options';
	const MAX_BYTES     = 2097152; // 2 MiB: tens of thousands of rows.
	const TRANSIENT     = 'transcodely_vimeo_map_';
	const TRANSIENT_TTL = 3600;
	const FIELD         = 'transcodely_mapping';
	const ACTIONS       = array( 'upload', 'preview', 'apply', 'undo', 'clear' );

	/**
	 * Hook the page in.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
	}

	/**
	 * Add the Tools submenu.
	 *
	 * @return void
	 */
	public static function add_menu(): void {
		add_management_page(
			__( 'Replace Vimeo embeds', 'transcodely-video' ),
			__( 'Replace Vimeo embeds', 'transcodely-video' ),
			self::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Transient key for the current user.
	 *
	 * @return string
	 */
	private static function transient_key(): string {
		return self::TRANSIENT . get_current_user_id();
	}

	/**
	 * Page callback.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to use this tool.', 'transcodely-video' ) );
		}
		$state = self::handle_post();

		echo '<div class="wrap"><h1>' . esc_html__( 'Replace Vimeo embeds', 'transcodely-video' ) . '</h1>';
		echo '<p>' . esc_html__( 'Swap Vimeo embeds in your posts and pages for Transcodely videos, using a mapping file that pairs each Vimeo video with its Transcodely video. Nothing changes until you confirm, every changed post keeps its original in its revisions, and each run can be undone.', 'transcodely-video' ) . '</p>';

		foreach ( $state['notices'] as $notice ) {
			printf(
				'<div class="notice notice-%1$s"><p>%2$s</p></div>',
				esc_attr( $notice[0] ),
				esc_html( $notice[1] )
			);
		}

		self::render_upload_form();
		$stored = get_transient( self::transient_key() );
		if ( is_array( $stored ) ) {
			self::render_mapping_summary( $stored );
		}
		if ( isset( $state['preview'] ) ) {
			self::render_preview( $state['preview'] );
		}
		if ( isset( $state['applied'] ) ) {
			self::render_applied( $state['applied'] );
		}
		if ( isset( $state['undone'] ) ) {
			self::render_undone( $state['undone'] );
		}
		self::render_runs();
		echo '</div>';
	}

	/**
	 * Process a submitted action.
	 *
	 * @return array{notices:array<int,array{0:string,1:string}>,preview?:array,applied?:array,undone?:array}
	 */
	private static function handle_post(): array {
		$state = array( 'notices' => array() );
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset( $_POST['transcodely_vimeo_action'] ) ) {
			return $state;
		}
		$action = sanitize_key( wp_unslash( $_POST['transcodely_vimeo_action'] ) );
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return $state;
		}
		check_admin_referer( 'transcodely_vimeo_' . $action );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to use this tool.', 'transcodely-video' ) );
		}

		$replacer = new Replacer();
		switch ( $action ) {
			case 'upload':
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an upload array; handle_upload() validates each field and only reads tmp_name.
				$file               = isset( $_FILES[ self::FIELD ] ) && is_array( $_FILES[ self::FIELD ] ) ? $_FILES[ self::FIELD ] : null;
				$state['notices'][] = self::handle_upload( $file );
				break;

			case 'clear':
				delete_transient( self::transient_key() );
				$state['notices'][] = array( 'info', __( 'Mapping cleared.', 'transcodely-video' ) );
				break;

			case 'preview':
				$mapping = self::stored_mapping();
				if ( null === $mapping ) {
					$state['notices'][] = array( 'error', __( 'Upload a mapping file first.', 'transcodely-video' ) );
					break;
				}
				$state['preview'] = $replacer->preview( $mapping );
				break;

			case 'apply':
				$mapping = self::stored_mapping();
				if ( null === $mapping ) {
					$state['notices'][] = array( 'error', __( 'Upload a mapping file first.', 'transcodely-video' ) );
					break;
				}
				$confirm = isset( $_POST['transcodely_confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['transcodely_confirm'] ) ) : '';
				if ( '1' !== $confirm ) {
					$state['notices'][] = array( 'error', __( 'Nothing was changed: tick the confirmation box to apply.', 'transcodely-video' ) );
					break;
				}
				$ids = isset( $_POST['transcodely_posts'] ) && is_array( $_POST['transcodely_posts'] )
					? array_filter( array_map( 'absint', wp_unslash( $_POST['transcodely_posts'] ) ) )
					: array();
				if ( empty( $ids ) ) {
					$state['notices'][] = array( 'error', __( 'Nothing was changed: no posts selected.', 'transcodely-video' ) );
					break;
				}
				$state['applied'] = $replacer->apply( $mapping, $ids, get_current_user_id() );
				break;

			case 'undo':
				$run_id = isset( $_POST['transcodely_run'] ) ? sanitize_text_field( wp_unslash( $_POST['transcodely_run'] ) ) : '';
				$undone = preg_match( '/^run_[a-f0-9]{12}$/', $run_id ) ? $replacer->undo( $run_id ) : null;
				if ( null === $undone ) {
					$state['notices'][] = array( 'error', __( 'Unknown run.', 'transcodely-video' ) );
					break;
				}
				$state['undone'] = $undone;
				break;
		}
		return $state;
	}

	/**
	 * Read and parse the uploaded mapping file; keep the parsed map in a transient.
	 *
	 * @param array|null $file The $_FILES entry.
	 * @return array{0:string,1:string} Notice.
	 */
	private static function handle_upload( ?array $file ): array {
		if ( null === $file || ! isset( $file['error'], $file['tmp_name'], $file['size'] ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return array( 'error', __( 'The upload failed. Choose a CSV or JSON mapping file.', 'transcodely-video' ) );
		}
		$tmp = (string) $file['tmp_name'];
		if ( ! is_uploaded_file( $tmp ) ) {
			return array( 'error', __( 'The upload failed. Choose a CSV or JSON mapping file.', 'transcodely-video' ) );
		}
		$size = filesize( $tmp );
		if ( false === $size || $size > self::MAX_BYTES || (int) $file['size'] > self::MAX_BYTES ) {
			return array( 'error', __( 'The mapping file is larger than 2 MB.', 'transcodely-video' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PHP's own upload temp file, read once, never moved or kept.
		$raw = file_get_contents( $tmp, false, null, 0, self::MAX_BYTES );
		if ( false === $raw ) {
			return array( 'error', __( 'The mapping file could not be read.', 'transcodely-video' ) );
		}
		$mapping = Mapping::parse( $raw );
		$name    = isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : '';
		set_transient(
			self::transient_key(),
			array(
				'map'          => $mapping->to_array(),
				'errors'       => $mapping->errors(),
				'rows'         => $mapping->rows(),
				'not_imported' => $mapping->not_imported(),
				'name'         => $name,
			),
			self::TRANSIENT_TTL
		);
		if ( 0 === $mapping->count() ) {
			return array( 'error', __( 'No usable rows in the mapping file. See the problems listed below.', 'transcodely-video' ) );
		}
		/* translators: 1: usable mappings, 2: rows read. */
		return array( 'success', sprintf( __( 'Mapping loaded: %1$d of %2$d rows usable.', 'transcodely-video' ), $mapping->count(), $mapping->rows() ) );
	}

	/**
	 * Mapping from the transient, or null.
	 *
	 * @return Mapping|null
	 */
	private static function stored_mapping(): ?Mapping {
		$stored = get_transient( self::transient_key() );
		if ( ! is_array( $stored ) || empty( $stored['map'] ) || ! is_array( $stored['map'] ) ) {
			return null;
		}
		$mapping = Mapping::from_array( $stored['map'] );
		return $mapping->count() > 0 ? $mapping : null;
	}

	/**
	 * Hidden action + nonce fields.
	 *
	 * @param string $action Action.
	 * @return void
	 */
	private static function action_fields( string $action ): void {
		echo '<input type="hidden" name="transcodely_vimeo_action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( 'transcodely_vimeo_' . $action );
	}

	/**
	 * Form target URL.
	 *
	 * @return string
	 */
	private static function page_url(): string {
		return admin_url( 'tools.php?page=' . self::SLUG );
	}

	/**
	 * Step 1.
	 *
	 * @return void
	 */
	private static function render_upload_form(): void {
		echo '<h2>' . esc_html__( '1. Upload the mapping file', 'transcodely-video' ) . '</h2>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( self::page_url() ) . '">';
		self::action_fields( 'upload' );
		echo '<p><input type="file" name="' . esc_attr( self::FIELD ) . '" accept=".csv,.json,text/csv,application/json" required /> ';
		submit_button( __( 'Upload', 'transcodely-video' ), 'secondary', 'submit', false );
		echo '</p><p class="description">' . esc_html__( 'CSV or JSON, up to 2 MB. A CSV with the header source_id,video_id and one row per video (the Vimeo id, then the Transcodely vid_ id) is enough; source_url or external_id can stand in for source_id.', 'transcodely-video' ) . '</p></form>';
	}

	/**
	 * Loaded mapping + bad rows + Preview button.
	 *
	 * @param array $stored Transient contents.
	 * @return void
	 */
	private static function render_mapping_summary( array $stored ): void {
		$count  = isset( $stored['map'] ) && is_array( $stored['map'] ) ? count( $stored['map'] ) : 0;
		$errors = isset( $stored['errors'] ) && is_array( $stored['errors'] ) ? $stored['errors'] : array();
		echo '<h2>' . esc_html__( '2. Preview', 'transcodely-video' ) . '</h2><p>';
		printf(
			/* translators: 1: file name, 2: usable mappings, 3: rows with problems. */
			esc_html__( '%1$s: %2$d usable mappings, %3$d rows with problems.', 'transcodely-video' ),
			esc_html( isset( $stored['name'] ) && '' !== $stored['name'] ? (string) $stored['name'] : __( 'Mapping', 'transcodely-video' ) ),
			(int) $count,
			(int) count( $errors )
		);
		echo '</p>';
		$not_imported = isset( $stored['not_imported'] ) ? (int) $stored['not_imported'] : 0;
		if ( $not_imported > 0 ) {
			echo '<p class="description">';
			printf(
				/* translators: %d: number of Vimeo videos without a Transcodely video. */
				esc_html( _n( '%d Vimeo video in the file was not imported into Transcodely; its embeds stay as they are.', '%d Vimeo videos in the file were not imported into Transcodely; their embeds stay as they are.', $not_imported, 'transcodely-video' ) ),
				(int) $not_imported
			);
			echo '</p>';
		}
		if ( ! empty( $errors ) ) {
			echo '<details><summary>' . esc_html__( 'Rows with problems', 'transcodely-video' ) . '</summary><ul>';
			foreach ( array_slice( $errors, 0, 100 ) as $e ) {
				/* translators: 1: row number, 2: problem. */
				echo '<li>' . esc_html( sprintf( __( 'Row %1$d: %2$s', 'transcodely-video' ), (int) $e['row'], (string) $e['message'] ) ) . '</li>';
			}
			echo '</ul></details>';
		}
		if ( $count > 0 ) {
			echo '<form method="post" action="' . esc_url( self::page_url() ) . '" style="display:inline-block;margin-right:8px">';
			self::action_fields( 'preview' );
			submit_button( __( 'Preview changes', 'transcodely-video' ), 'primary', 'submit', false );
			echo '</form>';
		}
		echo '<form method="post" action="' . esc_url( self::page_url() ) . '" style="display:inline-block">';
		self::action_fields( 'clear' );
		submit_button( __( 'Forget this mapping', 'transcodely-video' ), 'link', 'submit', false );
		echo '</form>';
	}

	/**
	 * Dry-run table + Apply form.
	 *
	 * @param array $preview Replacer::preview() result.
	 * @return void
	 */
	private static function render_preview( array $preview ): void {
		echo '<h2>' . esc_html__( '3. Review and apply', 'transcodely-video' ) . '</h2><p>';
		printf(
			/* translators: 1: posts scanned, 2: posts with Vimeo embeds, 3: embeds that will be replaced, 4: embeds with no mapping. */
			esc_html__( 'Scanned %1$d posts mentioning Vimeo. %2$d have Vimeo embeds: %3$d will be replaced, %4$d have no mapping and stay as they are.', 'transcodely-video' ),
			(int) $preview['scanned'],
			(int) count( $preview['posts'] ),
			(int) $preview['replaced'],
			(int) $preview['unmapped']
		);
		echo '</p>';
		if ( ! empty( $preview['truncated'] ) ) {
			echo '<p>' . esc_html__( 'Only the first 2000 posts were scanned. Apply, then preview again for the rest.', 'transcodely-video' ) . '</p>';
		}
		if ( ! empty( $preview['failed'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'These posts could not be scanned safely (too large or unusual content), so they will not be changed. Replace their Vimeo embeds by hand:', 'transcodely-video' ) . '</p><ul>';
			foreach ( $preview['failed'] as $failed ) {
				$failed_title = '' !== $failed['title'] ? $failed['title'] : __( '(no title)', 'transcodely-video' );
				echo '<li><a href="' . esc_url( (string) get_edit_post_link( (int) $failed['post_id'] ) ) . '">' . esc_html( $failed_title ) . '</a></li>';
			}
			echo '</ul></div>';
		}
		if ( empty( $preview['posts'] ) ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( self::page_url() ) . '">';
		self::action_fields( 'apply' );
		echo '<table class="widefat striped"><thead><tr><th></th><th>' . esc_html__( 'Post', 'transcodely-video' ) . '</th><th>' . esc_html__( 'Type', 'transcodely-video' ) . '</th><th>' . esc_html__( 'Status', 'transcodely-video' ) . '</th><th>' . esc_html__( 'Will replace', 'transcodely-video' ) . '</th><th>' . esc_html__( 'No mapping (Vimeo ids)', 'transcodely-video' ) . '</th></tr></thead><tbody>';
		foreach ( $preview['posts'] as $row ) {
			$id    = (int) $row['post_id'];
			$title = '' !== $row['title'] ? $row['title'] : __( '(no title)', 'transcodely-video' );
			echo '<tr><td>';
			if ( $row['replaced'] > 0 ) {
				echo '<input type="checkbox" name="transcodely_posts[]" value="' . esc_attr( (string) $id ) . '" checked />';
			}
			echo '</td><td><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( $title ) . '</a></td>';
			echo '<td>' . esc_html( $row['post_type'] ) . '</td><td>' . esc_html( $row['status'] ) . '</td>';
			echo '<td>' . esc_html( (string) (int) $row['replaced'] ) . '</td>';
			echo '<td>' . esc_html( (string) (int) $row['unmapped'] );
			if ( ! empty( $row['unmapped_ids'] ) ) {
				echo ' (' . esc_html( implode( ', ', array_slice( $row['unmapped_ids'], 0, 10 ) ) ) . ')';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><label><input type="checkbox" name="transcodely_confirm" value="1" /> ' . esc_html__( 'I want to change the selected posts. Their current content is saved as a revision first.', 'transcodely-video' ) . '</label></p>';
		submit_button( __( 'Apply to selected posts', 'transcodely-video' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Apply results.
	 *
	 * @param array $applied Replacer::apply() result.
	 * @return void
	 */
	private static function render_applied( array $applied ): void {
		echo '<div class="notice notice-success"><p>';
		printf(
			/* translators: 1: posts updated, 2: posts skipped. */
			esc_html__( 'Updated %1$d posts, skipped %2$d.', 'transcodely-video' ),
			(int) count( $applied['updated'] ),
			(int) count( $applied['skipped'] )
		);
		echo '</p></div>';
		self::render_skipped( $applied['skipped'] );
	}

	/**
	 * Undo results.
	 *
	 * @param array $undone Replacer::undo() result.
	 * @return void
	 */
	private static function render_undone( array $undone ): void {
		echo '<div class="notice notice-success"><p>';
		printf(
			/* translators: 1: posts restored, 2: posts skipped. */
			esc_html__( 'Restored %1$d posts, skipped %2$d.', 'transcodely-video' ),
			(int) count( $undone['restored'] ),
			(int) count( $undone['skipped'] )
		);
		echo '</p></div>';
		self::render_skipped( $undone['skipped'] );
	}

	/**
	 * List of skipped posts with reasons.
	 *
	 * @param array $skipped Entries { post_id, reason }.
	 * @return void
	 */
	private static function render_skipped( array $skipped ): void {
		if ( empty( $skipped ) ) {
			return;
		}
		$labels = array(
			'edited_since'       => __( 'edited since the run, left as it is', 'transcodely-video' ),
			'already_restored'   => __( 'already restored', 'transcodely-video' ),
			'missing'            => __( 'post no longer exists', 'transcodely-video' ),
			'revision_missing'   => __( 'original revision no longer exists', 'transcodely-video' ),
			'revisions_disabled' => __( 'revisions are turned off for this post type, so it was not changed', 'transcodely-video' ),
			'revision_failed'    => __( 'could not save a revision first, so it was not changed', 'transcodely-video' ),
			'nothing_to_replace' => __( 'nothing to replace', 'transcodely-video' ),
			'scan_failed'        => __( 'could not be scanned safely (too large or unusual content), so it was not changed', 'transcodely-video' ),
			'not_found'          => __( 'not found', 'transcodely-video' ),
			'update_failed'      => __( 'update failed', 'transcodely-video' ),
		);
		echo '<ul>';
		foreach ( $skipped as $s ) {
			$reason = isset( $labels[ $s['reason'] ] ) ? $labels[ $s['reason'] ] : $s['reason'];
			/* translators: 1: post id, 2: reason. */
			echo '<li>' . esc_html( sprintf( __( 'Post %1$d: %2$s', 'transcodely-video' ), (int) $s['post_id'], $reason ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Recorded runs with Undo buttons.
	 *
	 * @return void
	 */
	private static function render_runs(): void {
		$runs = ( new Replacer() )->runs();
		if ( empty( $runs ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Previous runs', 'transcodely-video' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'transcodely-video' ) . '</th><th>' . esc_html__( 'Posts changed', 'transcodely-video' ) . '</th><th>' . esc_html__( 'State', 'transcodely-video' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $runs as $run ) {
			echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) $run['created_at'] ) ) . '</td>';
			echo '<td>' . esc_html( (string) count( $run['posts'] ) ) . '</td><td>';
			echo empty( $run['undone_at'] ) ? esc_html__( 'applied', 'transcodely-video' ) : esc_html__( 'undone', 'transcodely-video' );
			echo '</td><td>';
			if ( empty( $run['undone_at'] ) ) {
				echo '<form method="post" action="' . esc_url( self::page_url() ) . '">';
				self::action_fields( 'undo' );
				echo '<input type="hidden" name="transcodely_run" value="' . esc_attr( (string) $run['id'] ) . '" />';
				submit_button( __( 'Undo', 'transcodely-video' ), 'secondary small', 'submit', false );
				echo '</form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
