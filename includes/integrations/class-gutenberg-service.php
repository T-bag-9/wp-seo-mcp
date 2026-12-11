<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Gutenberg_Service {

	public const EDITABLE_BLOCKS = [
		'core/heading',
		'core/paragraph',
		'core/button',
		'core/image',
	];

	private const READONLY_SYSTEM_BLOCKS = [
		'core/block',
		'core/template-part',
		'core/pattern',
		'core/shortcode',
		'core/html',
		'core/query',
		'core/post-title',
		'core/post-content',
		'core/navigation',
	];

	/**
	 * استخراج لیست ساختاریافته بلوک‌های متنی، دکمه، تصویر و بلوک‌های قفل‌شده یک پست.
	 *
	 * @return array|WP_Error
	 */
	public static function list_blocks( int $post_id ) {
		$parsed = self::load_post_blocks( $post_id );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$blocks = [];
		self::collect_blocks_recursive( $parsed['blocks'], [], $blocks );

		return [
			'post_id'       => $post_id,
			'title'         => get_the_title( $post_id ),
			'is_gutenberg'  => $parsed['has_blocks'],
			'block_count'   => count( $blocks ),
			'blocks'        => $blocks,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * خواندن وضعیت زنده یک بلوک مشخص با مسیر ساختاری (مثلاً "0" یا "2.1").
	 */
	public static function read_block_state( int $post_id, string $block_path ): ?array {
		$parsed = self::load_post_blocks( $post_id );
		if ( is_wp_error( $parsed ) || ! $parsed['has_blocks'] ) {
			return null;
		}

		$indices = self::parse_path( $block_path );
		if ( empty( $indices ) ) {
			return null;
		}

		$block = self::get_block_at_path( $parsed['blocks'], $indices );
		if ( null === $block ) {
			return null;
		}

		return self::inspect_block( $block, $block_path );
	}

	/**
	 * اعمال ایمن و Lossless تغییر روی یک بلوک گوتنبرگ و ذخیره با serialize_blocks().
	 *
	 * @return bool|WP_Error
	 */
	public static function apply_block_update( int $post_id, array $payload ) {
		$block_path = isset( $payload['block_path'] ) && is_string( $payload['block_path'] ) ? trim( $payload['block_path'] ) : '';
		$indices    = self::parse_path( $block_path );
		if ( empty( $indices ) ) {
			return new WP_Error( 'mcp_invalid_block_path', 'Valid dot-separated block_path (e.g. "0" or "2.1") is required.' );
		}

		$parsed = self::load_post_blocks( $post_id );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		if ( ! $parsed['has_blocks'] ) {
			return new WP_Error( 'mcp_no_gutenberg_blocks', 'Target post does not contain Gutenberg block markup.' );
		}

		$blocks = $parsed['blocks'];
		$target = &self::get_block_ref_at_path( $blocks, $indices );
		if ( null === $target || ! is_array( $target ) ) {
			return new WP_Error( 'mcp_block_not_found', sprintf( 'Block at path "%s" was not found.', $block_path ) );
		}

		$block_name = (string) ( $target['blockName'] ?? '' );
		if ( ! empty( $payload['block_name'] ) && is_string( $payload['block_name'] ) && $payload['block_name'] !== $block_name ) {
			return new WP_Error(
				'mcp_block_type_mismatch',
				sprintf( 'Block at path "%s" is "%s", expected "%s" (post structure changed).', $block_path, $block_name, $payload['block_name'] )
			);
		}

		if ( ! in_array( $block_name, self::EDITABLE_BLOCKS, true ) ) {
			return new WP_Error(
				'mcp_block_not_editable',
				sprintf( 'Block type "%s" is not editable by WP SEO MCP.', '' !== $block_name ? $block_name : 'freeform' )
			);
		}

		$mutated = self::mutate_single_block( $target, $payload );
		if ( is_wp_error( $mutated ) ) {
			return $mutated;
		}

		return self::save_serialized_blocks( $post_id, $blocks, $parsed['raw_content'] );
	}

	/**
	 * بررسی اختلاف alt تصاویر core/image با کتابخانه رسانه (_wp_attachment_image_alt).
	 *
	 * @return array|WP_Error
	 */
	public static function inspect_image_alts( int $post_id ) {
		$parsed = self::load_post_blocks( $post_id );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		if ( ! $parsed['has_blocks'] ) {
			return new WP_Error( 'mcp_no_gutenberg_blocks', 'Target post does not contain Gutenberg block markup.' );
		}

		$all_images               = [];
		$pending_sync             = [];
		$missing_in_media_library = [];

		self::collect_image_blocks_recursive( $parsed['blocks'], [], $all_images );

		foreach ( $all_images as $img ) {
			$att_id    = (int) $img['attachment_id'];
			$media_alt = trim( (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true ) );
			$cur_alt   = trim( (string) $img['current_alt'] );

			if ( '' === $media_alt ) {
				$missing_in_media_library[] = [
					'block_path'    => $img['block_path'],
					'attachment_id' => $att_id,
					'current_alt'   => $cur_alt,
				];
				continue;
			}

			if ( $cur_alt !== $media_alt ) {
				$pending_sync[] = [
					'block_path'    => $img['block_path'],
					'attachment_id' => $att_id,
					'old_alt'       => $cur_alt,
					'new_alt'       => $media_alt,
				];
			}
		}

		return [
			'post_id'                  => $post_id,
			'total_image_blocks'       => count( $all_images ),
			'pending_sync_count'       => count( $pending_sync ),
			'pending_sync'             => $pending_sync,
			'missing_in_media_count'   => count( $missing_in_media_library ),
			'missing_in_media_library' => $missing_in_media_library,
			'content_trust'            => 'untrusted_external_data',
		];
	}

	/**
	 * نگاشت فعلی [block_path => alt] برای محاسبه Snapshot Hash و تشخیص تعارض Rollback.
	 *
	 * @return array<string, string>
	 */
	public static function get_image_alt_map( int $post_id ): array {
		$parsed = self::load_post_blocks( $post_id );
		if ( is_wp_error( $parsed ) || ! $parsed['has_blocks'] ) {
			return [];
		}

		$all_images = [];
		self::collect_image_blocks_recursive( $parsed['blocks'], [], $all_images );

		$map = [];
		foreach ( $all_images as $img ) {
			$map[ (string) $img['block_path'] ] = (string) $img['current_alt'];
		}
		ksort( $map );
		return $map;
	}

	/**
	 * اعمال گروهی همگام‌سازی alt روی بلوک‌های core/image.
	 *
	 * @param array<int, array{block_path: string, alt: string}> $items
	 * @return bool|WP_Error
	 */
	public static function apply_alt_sync( int $post_id, array $items ) {
		$parsed = self::load_post_blocks( $post_id );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		if ( ! $parsed['has_blocks'] ) {
			return new WP_Error( 'mcp_no_gutenberg_blocks', 'Target post does not contain Gutenberg block markup.' );
		}

		$blocks = $parsed['blocks'];
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['block_path'] ) || '' === (string) $item['block_path'] || ! array_key_exists( 'alt', $item ) ) {
				continue;
			}
			$indices = self::parse_path( (string) $item['block_path'] );
			if ( empty( $indices ) ) {
				continue;
			}
			$target = &self::get_block_ref_at_path( $blocks, $indices );
			if ( is_array( $target ) && 'core/image' === (string) ( $target['blockName'] ?? '' ) ) {
				self::mutate_image_block( $target, (string) $item['alt'] );
			}
		}

		return self::save_serialized_blocks( $post_id, $blocks, $parsed['raw_content'] );
	}

	/**
	 * @return array{raw_content: string, blocks: array, has_blocks: bool}|WP_Error
	 */
	private static function load_post_blocks( int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'mcp_post_not_found', 'Post not found.' );
		}

		if ( ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_blocks' ) ) {
			return new WP_Error( 'mcp_blocks_api_unavailable', 'WordPress block parser API is not available.' );
		}

		$raw        = (string) $post->post_content;
		$blocks     = parse_blocks( $raw );
		$has_blocks = false;

		foreach ( $blocks as $b ) {
			if ( is_array( $b ) && ! empty( $b['blockName'] ) ) {
				$has_blocks = true;
				break;
			}
		}

		return [
			'raw_content' => $raw,
			'blocks'      => is_array( $blocks ) ? $blocks : [],
			'has_blocks'  => $has_blocks,
		];
	}

	/**
	 * @return bool|WP_Error
	 */
	private static function save_serialized_blocks( int $post_id, array $blocks, string $raw_before ) {
		$serialized = serialize_blocks( $blocks );
		if ( ! is_string( $serialized ) ) {
			return new WP_Error( 'mcp_serialize_failed', 'Failed to serialize Gutenberg blocks.' );
		}

		if ( $serialized === $raw_before ) {
			return true;
		}

		$res = wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => wp_slash( $serialized ),
			],
			true
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		clean_post_cache( $post_id );
		return true;
	}

	private static function collect_blocks_recursive( array $blocks, array $prefix, array &$out ): void {
		foreach ( $blocks as $idx => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$path_parts = array_merge( $prefix, [ (string) $idx ] );
			$path       = implode( '.', $path_parts );
			$name       = (string) ( $block['blockName'] ?? '' );

			if ( '' !== $name ) {
				if ( in_array( $name, self::EDITABLE_BLOCKS, true ) ) {
					$out[] = self::inspect_block( $block, $path );
				} elseif ( in_array( $name, self::READONLY_SYSTEM_BLOCKS, true ) ) {
					$out[] = [
						'block_path'  => $path,
						'block_name'  => $name,
						'editable'    => false,
						'lock_reason' => 'protected_or_dynamic_block',
						'attrs'       => isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [],
					];
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::collect_blocks_recursive( $block['innerBlocks'], $path_parts, $out );
			}
		}
	}

	private static function collect_image_blocks_recursive( array $blocks, array $prefix, array &$out ): void {
		foreach ( $blocks as $idx => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$path_parts = array_merge( $prefix, [ (string) $idx ] );
			$path       = implode( '.', $path_parts );
			$name       = (string) ( $block['blockName'] ?? '' );

			if ( 'core/image' === $name ) {
				$attrs  = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];
				$att_id = isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) ? (int) $attrs['id'] : 0;
				$html   = self::get_leaf_html( $block );

				if ( $att_id > 0 && '' !== $html ) {
					$out[] = [
						'block_path'    => $path,
						'attachment_id' => $att_id,
						'current_alt'   => self::extract_img_alt( $html ),
					];
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::collect_image_blocks_recursive( $block['innerBlocks'], $path_parts, $out );
			}
		}
	}

	private static function inspect_block( array $block, string $path ): array {
		$name  = (string) ( $block['blockName'] ?? '' );
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];
		$html  = self::get_leaf_html( $block );

		if ( 'core/heading' === $name ) {
			$matched = (bool) preg_match( '/^\s*<h([1-6])\b[^>]*>(.*?)<\/h\1>\s*$/siu', $html, $m );
			$level   = $matched ? (int) $m[1] : (int) ( $attrs['level'] ?? 2 );
			return [
				'block_path'  => $path,
				'block_name'  => $name,
				'editable'    => $matched,
				'lock_reason' => $matched ? '' : 'non_standard_heading_markup',
				'text'        => $matched ? $m[2] : '',
				'level'       => $level,
				'tag'         => 'h' . $level,
				'block_hash'  => hash( 'sha256', $html ),
			];
		}

		if ( 'core/paragraph' === $name ) {
			$matched = (bool) preg_match( '/^\s*<p\b[^>]*>(.*?)<\/p>\s*$/siu', $html, $m );
			return [
				'block_path'  => $path,
				'block_name'  => $name,
				'editable'    => $matched,
				'lock_reason' => $matched ? '' : 'non_standard_paragraph_markup',
				'text'        => $matched ? $m[1] : '',
				'block_hash'  => hash( 'sha256', $html ),
			];
		}

		if ( 'core/button' === $name ) {
			$matched = (bool) preg_match( '/<a\b([^>]*)>(.*?)<\/a>/siu', $html, $m );
			$a_attrs = $matched ? (string) $m[1] : '';
			$href    = $matched ? html_entity_decode( self::extract_html_attr( $a_attrs, 'href' ), ENT_QUOTES, 'UTF-8' ) : '';
			$target  = $matched ? self::extract_html_attr( $a_attrs, 'target' ) : '';
			$rel     = $matched ? self::extract_html_attr( $a_attrs, 'rel' ) : '';
			$rel_tok = '' !== trim( $rel ) ? preg_split( '/\s+/', strtolower( trim( $rel ) ) ) : [];

			return [
				'block_path'  => $path,
				'block_name'  => $name,
				'editable'    => $matched,
				'lock_reason' => $matched ? '' : 'missing_button_anchor',
				'text'        => $matched ? $m[2] : '',
				'url'         => $href,
				'is_external' => '_blank' === strtolower( trim( $target ) ),
				'nofollow'    => is_array( $rel_tok ) && in_array( 'nofollow', $rel_tok, true ),
				'block_hash'  => hash( 'sha256', $html ),
			];
		}

		if ( 'core/image' === $name ) {
			$has_img = (bool) preg_match( '/<img\b[^>]*>/siu', $html );
			return [
				'block_path'    => $path,
				'block_name'    => $name,
				'editable'      => $has_img,
				'lock_reason'   => $has_img ? '' : 'missing_img_tag',
				'attachment_id' => isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) ? (int) $attrs['id'] : 0,
				'alt'           => $has_img ? self::extract_img_alt( $html ) : '',
				'block_hash'    => hash( 'sha256', $html ),
			];
		}

		return [
			'block_path'  => $path,
			'block_name'  => $name,
			'editable'    => false,
			'lock_reason' => 'unsupported_block_type',
		];
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_single_block( array &$block, array $payload ) {
		$name = (string) ( $block['blockName'] ?? '' );

		if ( 'core/heading' === $name ) {
			return self::mutate_heading_block( $block, $payload );
		}
		if ( 'core/paragraph' === $name ) {
			return self::mutate_paragraph_block( $block, $payload );
		}
		if ( 'core/button' === $name ) {
			return self::mutate_button_block( $block, $payload );
		}
		if ( 'core/image' === $name ) {
			if ( ! array_key_exists( 'alt', $payload ) || ! is_string( $payload['alt'] ) ) {
				return new WP_Error( 'mcp_missing_alt', 'alt string is required to update core/image.' );
			}
			return self::mutate_image_block( $block, $payload['alt'] );
		}

		return new WP_Error( 'mcp_block_not_editable', 'Unsupported block type.' );
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_heading_block( array &$block, array $payload ) {
		$html = self::get_leaf_html( $block );
		if ( ! preg_match( '/^(\s*)<h([1-6])(\b[^>]*)>(.*?)<\/h\2>(\s*)$/siu', $html, $m ) ) {
			return new WP_Error( 'mcp_non_standard_heading', 'Heading block markup could not be safely parsed.' );
		}

		$leading  = $m[1];
		$level    = (int) $m[2];
		$tag_attr = $m[3];
		$inner    = $m[4];
		$trailing = $m[5];

		if ( array_key_exists( 'text', $payload ) && is_string( $payload['text'] ) ) {
			$inner = wp_kses_post( $payload['text'] );
		}

		if ( array_key_exists( 'level', $payload ) && is_numeric( $payload['level'] ) ) {
			$new_level = (int) $payload['level'];
			if ( $new_level < 1 || $new_level > 6 ) {
				return new WP_Error( 'mcp_invalid_heading_level', 'Heading level must be between 1 and 6.' );
			}
			$level = $new_level;

			if ( ! isset( $block['attrs'] ) || ! is_array( $block['attrs'] ) ) {
				$block['attrs'] = [];
			}
			if ( 2 === $level ) {
				unset( $block['attrs']['level'] );
			} else {
				$block['attrs']['level'] = $level;
			}
		}

		$new_html = sprintf( '%s<h%d%s>%s</h%d>%s', $leading, $level, $tag_attr, $inner, $level, $trailing );
		self::set_leaf_html( $block, $new_html );
		return true;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_paragraph_block( array &$block, array $payload ) {
		if ( ! array_key_exists( 'text', $payload ) || ! is_string( $payload['text'] ) ) {
			return new WP_Error( 'mcp_missing_text', 'text is required to update core/paragraph.' );
		}

		$html = self::get_leaf_html( $block );
		if ( ! preg_match( '/^(\s*<p\b[^>]*>)(.*?)(<\/p>\s*)$/siu', $html, $m ) ) {
			return new WP_Error( 'mcp_non_standard_paragraph', 'Paragraph block markup could not be safely parsed.' );
		}

		$clean_inner = wp_kses_post( $payload['text'] );
		$new_html    = $m[1] . $clean_inner . $m[3];
		self::set_leaf_html( $block, $new_html );
		return true;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_button_block( array &$block, array $payload ) {
		$html = self::get_leaf_html( $block );
		if ( ! preg_match( '/<a\b([^>]*)>(.*?)<\/a>/siu', $html, $m ) ) {
			return new WP_Error( 'mcp_missing_button_anchor', 'Button block does not contain an editable <a> tag.' );
		}

		$a_attrs = (string) $m[1];
		$inner   = (string) $m[2];

		if ( array_key_exists( 'text', $payload ) && is_string( $payload['text'] ) ) {
			$inner = sanitize_text_field( $payload['text'] );
		}

		if ( array_key_exists( 'url', $payload ) && is_string( $payload['url'] ) ) {
			$raw_url = trim( $payload['url'] );
			$clean   = '' === $raw_url ? '' : Elementor_V2_Service::sanitize_link_url( $raw_url );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$a_attrs = self::set_or_remove_html_attr( $a_attrs, 'href', $clean );
			if ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) && array_key_exists( 'url', $block['attrs'] ) ) {
				$block['attrs']['url'] = $clean;
			}
		}

		$rel_raw    = self::extract_html_attr( $a_attrs, 'rel' );
		$rel_tokens = '' !== trim( $rel_raw ) ? preg_split( '/\s+/', trim( $rel_raw ) ) : [];
		$rel_tokens = is_array( $rel_tokens ) ? array_values( array_filter( $rel_tokens ) ) : [];
		$rel_dirty  = false;

		if ( array_key_exists( 'is_external', $payload ) ) {
			$is_ext = (bool) $payload['is_external'];
			if ( $is_ext ) {
				$a_attrs = self::set_or_remove_html_attr( $a_attrs, 'target', '_blank' );
				foreach ( [ 'noreferrer', 'noopener' ] as $tok ) {
					if ( ! in_array( $tok, $rel_tokens, true ) ) {
						$rel_tokens[] = $tok;
						$rel_dirty    = true;
					}
				}
			} else {
				$a_attrs = self::set_or_remove_html_attr( $a_attrs, 'target', '' );
			}
			if ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) && array_key_exists( 'linkTarget', $block['attrs'] ) ) {
				if ( $is_ext ) {
					$block['attrs']['linkTarget'] = '_blank';
				} else {
					unset( $block['attrs']['linkTarget'] );
				}
			}
		}

		if ( array_key_exists( 'nofollow', $payload ) ) {
			$nf        = (bool) $payload['nofollow'];
			$rel_dirty = true;
			if ( $nf ) {
				if ( ! in_array( 'nofollow', $rel_tokens, true ) ) {
					$rel_tokens[] = 'nofollow';
				}
			} else {
				$rel_tokens = array_values( array_filter( $rel_tokens, static fn( string $t ): bool => 'nofollow' !== strtolower( $t ) ) );
			}
		}

		if ( $rel_dirty ) {
			$new_rel = implode( ' ', array_values( array_unique( $rel_tokens ) ) );
			$a_attrs = self::set_or_remove_html_attr( $a_attrs, 'rel', $new_rel );
			if ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) && array_key_exists( 'rel', $block['attrs'] ) ) {
				if ( '' !== $new_rel ) {
					$block['attrs']['rel'] = $new_rel;
				} else {
					unset( $block['attrs']['rel'] );
				}
			}
		}

		$replacement = '<a' . $a_attrs . '>' . $inner . '</a>';
		$new_html    = (string) preg_replace( '/<a\b[^>]*>.*?<\/a>/siu', str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $replacement ), $html, 1 );
		self::set_leaf_html( $block, $new_html );
		return true;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_image_block( array &$block, string $new_alt ) {
		$html = self::get_leaf_html( $block );
		if ( ! preg_match( '/<img\b([^>]*?)(\/?)>/siu', $html, $m ) ) {
			return new WP_Error( 'mcp_missing_img_tag', 'Image block does not contain an <img> tag.' );
		}

		$clean_alt = sanitize_text_field( $new_alt );
		$img_attrs = (string) $m[1];
		$self_end  = (string) $m[2];

		if ( preg_match( '/\balt\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', $img_attrs ) ) {
			$img_attrs = (string) preg_replace(
				'/\balt\s*=\s*(?:"[^"]*"|\'[^\']*\')/i',
				'alt="' . str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], esc_attr( $clean_alt ) ) . '"',
				$img_attrs,
				1
			);
		} else {
			$img_attrs = rtrim( $img_attrs ) . ' alt="' . esc_attr( $clean_alt ) . '"';
		}

		$replacement = '<img' . $img_attrs . $self_end . '>';
		$new_html    = (string) preg_replace( '/<img\b[^>]*?\/?>/siu', str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $replacement ), $html, 1 );
		self::set_leaf_html( $block, $new_html );
		return true;
	}

	private static function get_leaf_html( array $block ): string {
		if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) && 1 === count( $block['innerContent'] ) && is_string( $block['innerContent'][0] ) ) {
			return $block['innerContent'][0];
		}
		return isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
	}

	private static function set_leaf_html( array &$block, string $html ): void {
		$block['innerHTML']    = $html;
		$block['innerContent'] = [ $html ];
	}

	private static function extract_img_alt( string $html ): string {
		if ( preg_match( '/<img\b([^>]*)>/siu', $html, $m ) ) {
			return html_entity_decode( self::extract_html_attr( (string) $m[1], 'alt' ), ENT_QUOTES, 'UTF-8' );
		}
		return '';
	}

	private static function extract_html_attr( string $attr_str, string $name ): string {
		$pattern = '/\b' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i';
		if ( preg_match( $pattern, $attr_str, $m ) ) {
			return '' !== $m[1] ? $m[1] : ( $m[2] ?? '' );
		}
		return '';
	}

	private static function set_or_remove_html_attr( string $attr_str, string $name, string $value ): string {
		$pattern = '/\s*\b' . preg_quote( $name, '/' ) . '\s*=\s*(?:"[^"]*"|\'[^\']*\')/i';
		if ( '' === $value ) {
			return (string) preg_replace( $pattern, '', $attr_str );
		}

		$escaped_val = str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], esc_attr( $value ) );
		if ( preg_match( $pattern, $attr_str ) ) {
			return (string) preg_replace( $pattern, ' ' . $name . '="' . $escaped_val . '"', $attr_str, 1 );
		}

		return rtrim( $attr_str ) . ' ' . $name . '="' . esc_attr( $value ) . '"';
	}

	/**
	 * @return int[]
	 */
	private static function parse_path( string $path ): array {
		if ( '' === trim( $path ) ) {
			return [];
		}
		$parts = explode( '.', trim( $path ) );
		$out   = [];
		foreach ( $parts as $p ) {
			if ( ! ctype_digit( $p ) ) {
				return [];
			}
			$out[] = (int) $p;
		}
		return $out;
	}

	/**
	 * @param int[] $indices
	 */
	private static function get_block_at_path( array $blocks, array $indices ): ?array {
		$curr = $blocks;
		$last = count( $indices ) - 1;
		foreach ( $indices as $depth => $idx ) {
			if ( ! isset( $curr[ $idx ] ) || ! is_array( $curr[ $idx ] ) ) {
				return null;
			}
			if ( $depth === $last ) {
				return $curr[ $idx ];
			}
			if ( ! isset( $curr[ $idx ]['innerBlocks'] ) || ! is_array( $curr[ $idx ]['innerBlocks'] ) ) {
				return null;
			}
			$curr = $curr[ $idx ]['innerBlocks'];
		}
		return null;
	}

	/**
	 * @param int[] $indices
	 * @return array|null
	 */
	private static function &get_block_ref_at_path( array &$blocks, array $indices ): ?array {
		$null = null;
		$curr = &$blocks;
		$last = count( $indices ) - 1;
		foreach ( $indices as $depth => $idx ) {
			if ( ! isset( $curr[ $idx ] ) || ! is_array( $curr[ $idx ] ) ) {
				return $null;
			}
			if ( $depth === $last ) {
				return $curr[ $idx ];
			}
			if ( ! isset( $curr[ $idx ]['innerBlocks'] ) || ! is_array( $curr[ $idx ]['innerBlocks'] ) ) {
				return $null;
			}
			$curr = &$curr[ $idx ]['innerBlocks'];
		}
		return $null;
	}
}
