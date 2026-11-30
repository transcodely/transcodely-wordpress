<?php
/**
 * The Vimeo -> Transcodely mapping file produced by the Vimeo import (CSV or JSON).
 *
 * Accepted columns/keys (case-insensitive, spaces or dashes count as underscores):
 * `source_id` (the Vimeo id; `vimeo_id` is accepted too), `source_url` (or `vimeo_url`),
 * `external_id` (`vimeo:<digits>`), and `video_id` (or `transcodely_video_id`). Other
 * columns are ignored. A row needs at least one Vimeo id source; when they disagree the
 * row is bad. A row with a Vimeo id and an empty Transcodely id is a video the import did
 * not bring over: counted in not_imported(), not reported as a bad row.
 *
 * The file written by the API's `ImportService/ExportMapping` has the columns source_id,
 * source_url, external_id, title, status, video_id, player_url, embed_code,
 * video_visibility, file_quality, file_is_original, view_privacy, embed_privacy,
 * thumbnail_url, text_tracks_attached, error_code, not_imported_reason,
 * not_imported_message. Rows for failed items and for source videos that were not
 * imported have an empty video_id.
 *
 * CSV: UTF-8 with or without BOM, comma (or semicolon) separated, RFC 4180 quoting,
 * quoted fields may contain newlines. JSON: a list of objects, or an object holding
 * that list under `items`, `videos`, `mappings` or `data`.
 *
 * Pure PHP (no WordPress calls) so it is unit-testable.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Vimeo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parsed Vimeo -> Transcodely mapping.
 */
final class Mapping {

	const VIDEO_ID_PATTERN = '/^vid_[A-Za-z0-9_-]{1,40}$/';
	const VIMEO_ID_PATTERN = '/^[0-9]{1,15}$/';
	const MAX_ERRORS       = 200;

	/**
	 * Vimeo id (string of digits) => Transcodely video id.
	 *
	 * @var array<string,string>
	 */
	private $map = array();

	/**
	 * Bad rows: list of [ 'row' => int, 'message' => string ]. Row numbers are 1-based data rows
	 * (CSV: header is row 0; JSON: index + 1).
	 *
	 * @var array<int,array{row:int,message:string}>
	 */
	private $errors = array();

	/**
	 * Data rows seen.
	 *
	 * @var int
	 */
	private $rows = 0;

	/**
	 * Rows with a Vimeo id but no Transcodely id (skipped or failed in the import).
	 *
	 * @var int
	 */
	private $not_imported = 0;

	/**
	 * Build from an already-validated map (e.g. from a transient).
	 *
	 * @param array<string,string> $map Vimeo id => vid.
	 * @return Mapping
	 */
	public static function from_array( array $map ): Mapping {
		$m = new self();
		foreach ( $map as $vimeo => $vid ) {
			$vimeo = (string) $vimeo;
			if ( preg_match( self::VIMEO_ID_PATTERN, $vimeo ) && is_string( $vid ) && preg_match( self::VIDEO_ID_PATTERN, $vid ) ) {
				$m->map[ $vimeo ] = $vid;
			}
		}
		$m->rows = count( $m->map );
		return $m;
	}

	/**
	 * Parse a mapping file's contents.
	 *
	 * @param string $raw File contents.
	 * @return Mapping
	 */
	public static function parse( string $raw ): Mapping {
		$m = new self();
		if ( 0 === strpos( $raw, "\xEF\xBB\xBF" ) ) {
			$raw = substr( $raw, 3 );
		}
		$trimmed = ltrim( $raw );
		if ( '' === $trimmed ) {
			$m->error( 0, 'The file is empty.' );
			return $m;
		}
		if ( '[' === $trimmed[0] || '{' === $trimmed[0] ) {
			$m->parse_json( $trimmed );
		} else {
			$m->parse_csv( $raw );
		}
		return $m;
	}

	/**
	 * Vimeo id => vid.
	 *
	 * @return array<string,string>
	 */
	public function to_array(): array {
		return $this->map;
	}

	/**
	 * Transcodely id for a Vimeo id, or null.
	 *
	 * @param string $vimeo_id Digits.
	 * @return string|null
	 */
	public function lookup( string $vimeo_id ): ?string {
		return isset( $this->map[ $vimeo_id ] ) ? $this->map[ $vimeo_id ] : null;
	}

	/**
	 * Number of usable mappings.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->map );
	}

	/**
	 * Bad rows.
	 *
	 * @return array<int,array{row:int,message:string}>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * Data rows read (good and bad).
	 *
	 * @return int
	 */
	public function rows(): int {
		return $this->rows;
	}

	/**
	 * Rows for Vimeo videos the import did not bring over (empty Transcodely id).
	 *
	 * @return int
	 */
	public function not_imported(): int {
		return $this->not_imported;
	}

	/**
	 * Vimeo numeric id from a Vimeo URL, or null when the URL is not a Vimeo video URL.
	 * Handles vimeo.com/ID, vimeo.com/ID/HASH, player.vimeo.com/video/ID, and the channel,
	 * group, album, showcase and manage paths.
	 *
	 * @param string $url URL (scheme optional).
	 * @return string|null
	 */
	public static function vimeo_id_from_url( string $url ): ?string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES ) );
		if ( '' === $url ) {
			return null;
		}
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure PHP, no WordPress here.
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] );
		if ( ! in_array( $host, array( 'vimeo.com', 'www.vimeo.com', 'player.vimeo.com' ), true ) ) {
			return null;
		}
		$path     = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		$patterns = array(
			'#^/video/(\d+)$#',                                 // player.vimeo.com/video/ID.
			'#^/(\d+)(?:/[A-Za-z0-9]+)?$#',                     // vimeo.com/ID, vimeo.com/ID/HASH.
			'#^/channels/[^/]+/(\d+)$#',                        // vimeo.com/channels/name/ID.
			'#^/groups/[^/]+/videos/(\d+)$#',                   // vimeo.com/groups/name/videos/ID.
			'#^/(?:album|showcase)/\d+/video/(\d+)$#',          // vimeo.com/showcase/N/video/ID.
			'#^/manage/videos/(\d+)(?:/[A-Za-z0-9]+)?$#',       // vimeo.com/manage/videos/ID.
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $path, $m ) && preg_match( self::VIMEO_ID_PATTERN, $m[1] ) ) {
				return ltrim( $m[1], '0' ) === '' ? null : $m[1];
			}
		}
		return null;
	}

	/**
	 * Normalise a header / key name.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	private static function key( string $name ): string {
		$name = strtolower( trim( $name, " \t\n\r\0\x0B\"'" ) );
		return (string) preg_replace( '/[\s\-]+/', '_', $name );
	}

	/**
	 * Record a bad row.
	 *
	 * @param int    $row     Row number.
	 * @param string $message Message.
	 * @return void
	 */
	private function error( int $row, string $message ): void {
		if ( count( $this->errors ) < self::MAX_ERRORS ) {
			$this->errors[] = array(
				'row'     => $row,
				'message' => $message,
			);
		}
	}

	/**
	 * Validate and add one record.
	 *
	 * @param int                  $row    Row number.
	 * @param array<string,string> $record Normalised keys => values.
	 * @return void
	 */
	private function add( int $row, array $record ): void {
		++$this->rows;
		$vid = '';
		foreach ( array( 'transcodely_video_id', 'video_id', 'transcodely_id' ) as $k ) {
			if ( isset( $record[ $k ] ) && '' !== trim( (string) $record[ $k ] ) ) {
				$vid = trim( (string) $record[ $k ] );
				break;
			}
		}
		$vimeo_raw    = self::first( $record, array( 'source_id', 'vimeo_id' ) );
		$url_raw      = self::first( $record, array( 'source_url', 'vimeo_url' ) );
		$external_raw = isset( $record['external_id'] ) ? trim( (string) $record['external_id'] ) : '';

		if ( '' !== $vid && ! preg_match( self::VIDEO_ID_PATTERN, $vid ) ) {
			$this->error( $row, 'Invalid Transcodely video id (expected vid_…).' );
			return;
		}

		// Every Vimeo id the row states must agree: vimeo_id, the id in vimeo_url, and
		// external_id `vimeo:<digits>` (the import's dedupe key).
		$candidates = array();
		if ( '' !== $vimeo_raw ) {
			if ( ! preg_match( self::VIMEO_ID_PATTERN, $vimeo_raw ) ) {
				$this->error( $row, 'Invalid Vimeo id (expected digits).' );
				return;
			}
			$candidates[] = $vimeo_raw;
		}
		if ( '' !== $url_raw ) {
			$from_url = self::vimeo_id_from_url( $url_raw );
			if ( null === $from_url ) {
				$this->error( $row, 'Not a Vimeo video URL.' );
				return;
			}
			$candidates[] = $from_url;
		}
		if ( '' !== $external_raw ) {
			if ( ! preg_match( '/^vimeo:([0-9]{1,15})$/', $external_raw, $em ) ) {
				$this->error( $row, 'external_id is not of the form vimeo:<digits>.' );
				return;
			}
			$candidates[] = $em[1];
		}
		if ( empty( $candidates ) ) {
			$this->error( $row, '' === $vid ? 'Missing Transcodely video id.' : 'Missing Vimeo id and Vimeo URL.' );
			return;
		}
		if ( count( array_unique( $candidates ) ) > 1 ) {
			$this->error( $row, 'Vimeo id, Vimeo URL and external_id disagree.' );
			return;
		}
		$vimeo = $candidates[0];

		if ( '' === $vid ) {
			// A video the import skipped or failed: nothing to map it to. Informational, not a bad row.
			++$this->not_imported;
			return;
		}
		if ( isset( $this->map[ $vimeo ] ) && $this->map[ $vimeo ] !== $vid ) {
			$this->error( $row, sprintf( 'Vimeo video %s is already mapped to %s.', $vimeo, $this->map[ $vimeo ] ) );
			return;
		}
		$this->map[ $vimeo ] = $vid;
	}

	/**
	 * First non-empty value among several column names.
	 *
	 * @param array<string,string> $record Normalised keys => values.
	 * @param string[]             $keys   Column names, in order of preference.
	 * @return string Trimmed value, or ''.
	 */
	private static function first( array $record, array $keys ): string {
		foreach ( $keys as $k ) {
			if ( isset( $record[ $k ] ) && '' !== trim( (string) $record[ $k ] ) ) {
				return trim( (string) $record[ $k ] );
			}
		}
		return '';
	}

	/**
	 * CSV body.
	 *
	 * @param string $raw Contents without BOM.
	 * @return void
	 */
	private function parse_csv( string $raw ): void {
		$first_line = strtok( $raw, "\r\n" );
		$delimiter  = ',';
		if ( false !== $first_line && false === strpos( $first_line, ',' ) && false !== strpos( $first_line, ';' ) ) {
			$delimiter = ';';
		}

		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream.
		fwrite( $stream, $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- in-memory stream.
		rewind( $stream );

		$header = null;
		$row    = 0;
		while ( true ) {
			$fields = fgetcsv( $stream, 0, $delimiter, '"', '' );
			if ( false === $fields ) {
				break;
			}
			if ( array( null ) === $fields ) {
				continue; // Blank line.
			}
			if ( null === $header ) {
				$header = array_map( array( self::class, 'key' ), $fields );
				$known  = array_intersect( $header, array( 'source_id', 'source_url', 'vimeo_id', 'vimeo_url', 'external_id', 'transcodely_video_id', 'video_id', 'transcodely_id' ) );
				if ( empty( $known ) ) {
					$this->error( 0, 'No header row with source_id / source_url and video_id columns.' );
					break;
				}
				continue;
			}
			++$row;
			$record = array();
			foreach ( $header as $i => $name ) {
				if ( '' !== $name && isset( $fields[ $i ] ) && ! isset( $record[ $name ] ) ) {
					$record[ $name ] = (string) $fields[ $i ];
				}
			}
			$this->add( $row, $record );
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory stream.
	}

	/**
	 * JSON body.
	 *
	 * @param string $raw Contents.
	 * @return void
	 */
	private function parse_json( string $raw ): void {
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			$this->error( 0, 'The file is not valid JSON.' );
			return;
		}
		$list = null;
		if ( array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
			$list = $data;
		} else {
			foreach ( array( 'items', 'videos', 'mappings', 'data' ) as $k ) {
				if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
					$list = $data[ $k ];
					break;
				}
			}
		}
		if ( null === $list ) {
			$this->error( 0, 'Expected a list of mappings.' );
			return;
		}
		$row = 0;
		foreach ( $list as $item ) {
			++$row;
			if ( ! is_array( $item ) ) {
				++$this->rows;
				$this->error( $row, 'Not an object.' );
				continue;
			}
			$record = array();
			foreach ( $item as $k => $v ) {
				$name = self::key( (string) $k );
				if ( is_int( $v ) || is_float( $v ) ) {
					$v = is_float( $v ) ? sprintf( '%.0f', $v ) : (string) $v;
				}
				if ( is_string( $v ) && ! isset( $record[ $name ] ) ) {
					$record[ $name ] = $v;
				}
			}
			$this->add( $row, $record );
		}
	}
}
