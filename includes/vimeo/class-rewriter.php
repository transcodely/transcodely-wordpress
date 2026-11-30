<?php
/**
 * Find Vimeo embeds in post content and swap the mapped ones for Transcodely embeds.
 *
 * Pure functions, no WordPress calls. Recognised forms:
 * - Gutenberg `core/embed` blocks with a Vimeo URL (`<!-- wp:embed {"url":…} -->…<!-- /wp:embed -->`);
 * - legacy `core-embed/vimeo` blocks;
 * - `<iframe src="https://player.vimeo.com/video/ID…">` (with Vimeo's responsive wrapper
 *   `<div style="padding:…"><iframe…></iframe></div><script src="…/api/player.js"></script>`
 *   removed with it when present);
 * - `[embed]https://vimeo.com/ID[/embed]`;
 * - `[vimeo ID]`, `[vimeo URL]`, `[vimeo id=ID]`, `[vimeo]URL[/vimeo]` (Jetpack);
 * - a bare Vimeo URL alone on its line (WordPress auto-embed).
 *
 * Output: a whole embed block becomes `<!-- wp:transcodely/video {"videoId":"vid_…"} /-->`.
 * Any other form becomes that block when the post uses blocks and the embed stands alone on
 * its line(s) outside any block; otherwise `[transcodely id="vid_…"]` (valid anywhere,
 * including inside a Custom HTML or Classic block). Unmapped Vimeo embeds are left byte for
 * byte as they were, and counted. Running it again on its own output changes nothing.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Vimeo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure Vimeo embed rewriter.
 */
final class Rewriter {

	const BLOCK_DELIMITER = '#<!--\s+(/)?wp:([a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)\s+(?:\{.*?\}\s+)?(/)?-->#s';

	/**
	 * Masked spans (placeholder => original text) for the current run.
	 *
	 * @var array<string,string>
	 */
	private $masks = array();

	/**
	 * Mapping.
	 *
	 * @var Mapping
	 */
	private $mapping;

	/**
	 * Whether the content uses blocks.
	 *
	 * @var bool
	 */
	private $has_blocks;

	/**
	 * Counters.
	 *
	 * @var array{replaced:int,unmapped:int,replaced_ids:string[],unmapped_ids:string[]}
	 */
	private $stats = array(
		'replaced'     => 0,
		'unmapped'     => 0,
		'replaced_ids' => array(),
		'unmapped_ids' => array(),
	);

	/**
	 * Constructor.
	 *
	 * @param Mapping $mapping    Mapping.
	 * @param bool    $has_blocks Content uses blocks.
	 */
	private function __construct( Mapping $mapping, bool $has_blocks ) {
		$this->mapping    = $mapping;
		$this->has_blocks = $has_blocks;
	}

	/**
	 * Rewrite one post's content.
	 *
	 * @param string  $content Raw post_content.
	 * @param Mapping $mapping Vimeo id => vid.
	 * If any pattern fails (PCRE backtrack / JIT stack limits on very large or unusual content),
	 * nothing is rewritten: the original content comes back unchanged with `error` = `scan_failed`.
	 *
	 * @return array{content:string,replaced:int,unmapped:int,replaced_ids:string[],unmapped_ids:string[],error:string|null}
	 */
	public static function rewrite( string $content, Mapping $mapping ): array {
		$has_blocks = false !== strpos( $content, '<!-- wp:' );
		$r          = new self( $mapping, $has_blocks );
		try {
			$out = $r->run( $content );
		} catch ( \RuntimeException $e ) {
			return array(
				'content'      => $content,
				'replaced'     => 0,
				'unmapped'     => 0,
				'replaced_ids' => array(),
				'unmapped_ids' => array(),
				'error'        => 'scan_failed',
			);
		}
		return array_merge( array( 'content' => $out ), $r->stats, array( 'error' => null ) );
	}

	/**
	 * Fail loudly on a PCRE error instead of letting it read as "no content".
	 *
	 * @param mixed $result Return value of a preg_* call.
	 * @return mixed The same value.
	 * @throws \RuntimeException On a PCRE failure.
	 */
	private static function checked( $result ) {
		if ( null === $result || false === $result || PREG_NO_ERROR !== preg_last_error() ) {
			throw new \RuntimeException( 'pcre' );
		}
		return $result;
	}

	/**
	 * Whether the content contains anything that looks like a Vimeo embed (cheap pre-filter).
	 *
	 * @param string $content Content.
	 * @return bool
	 */
	public static function mentions_vimeo( string $content ): bool {
		return false !== stripos( $content, 'vimeo' );
	}

	/**
	 * All passes in order; later passes never see spans an earlier pass handled.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private function run( string $content ): string {
		if ( ! self::mentions_vimeo( $content ) ) {
			return $content;
		}
		$content = $this->pass_embed_blocks( $content );
		$content = $this->pass_iframes( $content );
		$content = $this->pass_embed_shortcodes( $content );
		$content = $this->pass_vimeo_shortcodes( $content );
		$content = $this->pass_bare_urls( $content );
		return strtr( $content, $this->masks );
	}

	/**
	 * Hide a span from later passes.
	 *
	 * @param string $text Original text.
	 * @return string Placeholder.
	 */
	private function mask( string $text ): string {
		$key                 = "\x1A" . 'TRANSCODELY_MASK_' . count( $this->masks ) . "\x1A";
		$this->masks[ $key ] = $text;
		return $key;
	}

	/**
	 * The block markup for a video.
	 *
	 * @param string $vid Video id.
	 * @return string
	 */
	private static function block( string $vid ): string {
		return '<!-- wp:transcodely/video {"videoId":"' . $vid . '"} /-->';
	}

	/**
	 * The shortcode for a video.
	 *
	 * @param string $vid Video id.
	 * @return string
	 */
	private static function shortcode( string $vid ): string {
		return '[transcodely id="' . $vid . '"]';
	}

	/**
	 * Handle one found embed: replace when mapped, else mask and count.
	 *
	 * @param string      $original Matched text.
	 * @param string|null $vimeo_id Vimeo id (null = unparseable Vimeo embed).
	 * @param bool        $as_block Output the block form.
	 * @return string
	 */
	private function handle( string $original, ?string $vimeo_id, bool $as_block ): string {
		$vid = null === $vimeo_id ? null : $this->mapping->lookup( $vimeo_id );
		if ( null === $vid ) {
			++$this->stats['unmapped'];
			if ( null !== $vimeo_id ) {
				$this->stats['unmapped_ids'][] = $vimeo_id;
			}
			return $this->mask( $original );
		}
		++$this->stats['replaced'];
		$this->stats['replaced_ids'][] = $vimeo_id;
		return $this->mask( $as_block ? self::block( $vid ) : self::shortcode( $vid ) );
	}

	/**
	 * Whether an inline match may become a block: block content, outside every block,
	 * and alone on its line(s).
	 *
	 * @param string $subject Text the offset refers to.
	 * @param int    $offset  Match start.
	 * @param int    $length  Match length.
	 * @return bool
	 */
	private function inline_as_block( string $subject, int $offset, int $length ): bool {
		if ( ! $this->has_blocks ) {
			return false;
		}
		$line_start = strrpos( substr( $subject, 0, $offset ), "\n" );
		$before     = false === $line_start ? substr( $subject, 0, $offset ) : substr( $subject, $line_start + 1, $offset - $line_start - 1 );
		$rest       = substr( $subject, $offset + $length );
		$line_end   = strpos( $rest, "\n" );
		$after      = false === $line_end ? $rest : substr( $rest, 0, $line_end );
		if ( '' !== trim( $before ) || '' !== trim( $after ) ) {
			return false;
		}
		return 0 === self::depth_at( $subject, $offset );
	}

	/**
	 * Block nesting depth at an offset.
	 *
	 * @param string $subject Content.
	 * @param int    $offset  Offset.
	 * @return int
	 */
	private static function depth_at( string $subject, int $offset ): int {
		$depth = 0;
		if ( self::checked( preg_match_all( self::BLOCK_DELIMITER, substr( $subject, 0, $offset ), $m, PREG_SET_ORDER ) ) ) {
			foreach ( $m as $d ) {
				if ( ! empty( $d[3] ) ) {
					continue; // Void block.
				}
				$depth += empty( $d[1] ) ? 1 : -1;
			}
		}
		return max( 0, $depth );
	}

	/**
	 * Gutenberg embed blocks (`core/embed` with a Vimeo URL, legacy `core-embed/vimeo`).
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private function pass_embed_blocks( string $content ): string {
		$re  = '#<!--\s+wp:((?:core/)?embed|core-embed/vimeo)\s+(\{.*?\})\s+(?:/-->|-->.*?<!--\s+/wp:\1\s+-->)#s';
		$out = preg_replace_callback(
			$re,
			function ( $m ) {
				$attrs = json_decode( $m[2], true );
				$url   = is_array( $attrs ) && isset( $attrs['url'] ) && is_string( $attrs['url'] ) ? $attrs['url'] : '';
				$id    = Mapping::vimeo_id_from_url( $url );
				$slug  = is_array( $attrs ) && isset( $attrs['providerNameSlug'] ) ? (string) $attrs['providerNameSlug'] : '';
				$vimeo = null !== $id || 'core-embed/vimeo' === $m[1] || 'vimeo' === $slug;
				if ( ! $vimeo ) {
					return $m[0];
				}
				return $this->handle( $m[0], $id, true );
			},
			$content
		);
		return (string) self::checked( $out );
	}

	/**
	 * Vimeo player iframes, with Vimeo's responsive wrapper and api script when present.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private function pass_iframes( string $content ): string {
		$iframe  = '<iframe\b[^>]*?\bsrc\s*=\s*(["\'])(?:https?:)?//player\.vimeo\.com/video/(\d+)[^"\']*\1[^>]*>\s*</iframe>';
		$script  = '(?:\s*<script\b[^>]*\bsrc\s*=\s*["\'](?:https?:)?//player\.vimeo\.com/api/player\.js["\'][^>]*>\s*</script>)?';
		$wrapped = '#<div\b[^>]*\bstyle\s*=\s*["\'][^"\']*padding[^"\']*["\'][^>]*>\s*' . $iframe . '\s*</div>' . $script . '#is';
		$content = $this->replace_inline( $wrapped, $content, 2 );
		return $this->replace_inline( '#' . $iframe . $script . '#is', $content, 2 );
	}

	/**
	 * `[embed …]URL[/embed]` with a Vimeo URL.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private function pass_embed_shortcodes( string $content ): string {
		return $this->replace_inline_with(
			'#\[embed(?:\s[^\]]*)?\]\s*([^\[\s]+)\s*\[/embed\]#i',
			$content,
			static function ( $m ) {
				$url = $m[1][0];
				if ( false === stripos( $url, 'vimeo.com' ) ) {
					return false;
				}
				return Mapping::vimeo_id_from_url( $url );
			}
		);
	}

	/**
	 * Jetpack-style `[vimeo …]` shortcodes.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private function pass_vimeo_shortcodes( string $content ): string {
		return $this->replace_inline_with(
			'#(\[?)\[vimeo(?=[\s\]])([^\]]*)\](?:([^\[]*)\[/vimeo\])?(\]?)#i',
			$content,
			static function ( $m ) {
				if ( '[' === $m[1][0] && ']' === $m[4][0] ) {
					return false; // Escaped [[vimeo …]] is literal text.
				}
				$attrs = trim( $m[2][0] );
				$body  = isset( $m[3] ) ? trim( $m[3][0] ) : '';
				if ( preg_match( '/(?:^|\s)id\s*=\s*["\']?(\d+)/i', $attrs, $a ) ) {
					return $a[1];
				}
				$first = '' !== $attrs ? preg_split( '/\s+/', $attrs )[0] : $body;
				$first = trim( (string) $first, '"\'' );
				if ( preg_match( '/^\d+$/', $first ) ) {
					return $first;
				}
				return Mapping::vimeo_id_from_url( $first );
			},
			true
		);
	}

	/**
	 * A Vimeo URL alone on its line (WordPress auto-embeds those).
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private function pass_bare_urls( string $content ): string {
		return $this->replace_inline_with(
			'#^[ \t]*((?:https?:)?//(?:www\.|player\.)?vimeo\.com/[^\s<>"\'\[\]]+)[ \t\r]*$#mi',
			$content,
			static function ( $m ) {
				// Only a video URL auto-embeds as a video; a channel or profile URL is not counted.
				$id = Mapping::vimeo_id_from_url( $m[1][0] );
				return null === $id ? false : $id;
			}
		);
	}

	/**
	 * Inline replacement where a capture group holds the Vimeo id.
	 *
	 * @param string $re      Regex.
	 * @param string $content Content.
	 * @param int    $group   Group with the id.
	 * @return string
	 */
	private function replace_inline( string $re, string $content, int $group ): string {
		return $this->replace_inline_with(
			$re,
			$content,
			static function ( $m ) use ( $group ) {
				return $m[ $group ][0];
			}
		);
	}

	/**
	 * Inline replacement driven by an id extractor.
	 *
	 * @param string   $re          Regex.
	 * @param string   $content     Content.
	 * @param callable $extract     Function( array $m ): string|null|false — id, null (Vimeo embed
	 *                              with no usable id: counted as unmapped), false (not a Vimeo embed).
	 * @param bool     $trim_escape Keep a leading `[` / trailing `]` captured in groups 1 and 4.
	 * @return string
	 */
	private function replace_inline_with( string $re, string $content, callable $extract, bool $trim_escape = false ): string {
		$subject = $content;
		$out     = preg_replace_callback(
			$re,
			function ( $m ) use ( $subject, $extract, $trim_escape ) {
				$id = call_user_func( $extract, $m );
				if ( false === $id ) {
					return $m[0][0];
				}
				$text   = $m[0][0];
				$offset = $m[0][1];
				$prefix = '';
				$suffix = '';
				if ( $trim_escape ) {
					// A lone "[" before or "]" after is not part of the shortcode.
					$prefix  = $m[1][0];
					$suffix  = $m[4][0];
					$text    = substr( $text, strlen( $prefix ), strlen( $text ) - strlen( $prefix ) - strlen( $suffix ) );
					$offset += strlen( $prefix );
				}
				$as_block = $this->inline_as_block( $subject, $offset, strlen( $text ) );
				return $prefix . $this->handle( $text, $id, $as_block ) . $suffix;
			},
			$content,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
		return (string) self::checked( $out );
	}
}
