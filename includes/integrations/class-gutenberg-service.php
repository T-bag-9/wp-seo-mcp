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
		'core/list-item',
		'core/quote',
		'core/details',
		'core/table',
	];

	private const INLINE_ALLOWED_HTML = [
		'a'      => [
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
		],
		'strong' => [],
		'b'      => [],
		'em'     => [],
		'i'      => [],
		'code'   => [],
		'br'     => [],
		'span'   => [
			'class' => true,
		],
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
				self::mutate_image_block( $target, [ 'alt' => (string) $item['alt'] ] );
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
				'caption'       => $has_img ? self::extract_figcaption( $html ) : '',
				'block_hash'    => hash( 'sha256', $html ),
			];
		}

		if ( 'core/list-item' === $name ) {
			if ( ! empty( $block['innerBlocks'] ) ) {
				return [
					'block_path'  => $path,
					'block_name'  => $name,
					'editable'    => false,
					'lock_reason' => 'nested_inner_blocks',
					'text'        => '',
					'block_hash'  => hash( 'sha256', $html ),
				];
			}
			if ( preg_match( '/<(?:ul|ol)\b/i', $html ) || preg_match( '/\[[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', $html ) ) {
				return [
					'block_path'  => $path,
					'block_name'  => $name,
					'editable'    => false,
					'lock_reason' => 'nested_list_or_shortcode',
					'text'        => '',
					'block_hash'  => hash( 'sha256', $html ),
				];
			}
			$matched = (bool) preg_match( '/^\s*<li\b[^>]*>(.*?)<\/li>\s*$/siu', $html, $m );
			return [
				'block_path'  => $path,
				'block_name'  => $name,
				'editable'    => $matched,
				'lock_reason' => $matched ? '' : 'non_standard_list_item_markup',
				'text'        => $matched ? $m[1] : '',
				'block_hash'  => hash( 'sha256', $html ),
			];
		}

		if ( 'core/quote' === $name ) {
			$parts = self::parse_quote_block( $block );
			return [
				'block_path'       => $path,
				'block_name'       => $name,
				'editable'         => $parts['editable'],
				'lock_reason'      => $parts['lock_reason'],
				'has_inner_blocks' => $parts['has_inner_blocks'],
				'text'             => $parts['text'],
				'citation'         => $parts['citation'],
				'block_hash'       => hash( 'sha256', $parts['raw_hash_input'] ),
			];
		}

		if ( 'core/details' === $name ) {
			$raw_html = self::get_raw_html_for_container( $block );
			$matched  = (bool) preg_match( '/<summary\b[^>]*>(.*?)<\/summary>/siu', $raw_html, $m );
			return [
				'block_path'       => $path,
				'block_name'       => $name,
				'editable'         => $matched,
				'lock_reason'      => $matched ? '' : 'missing_summary_tag',
				'has_inner_blocks' => ! empty( $block['innerBlocks'] ),
				'summary'          => $matched ? $m[1] : '',
				'block_hash'       => hash( 'sha256', $raw_html ),
			];
		}

		if ( 'core/table' === $name ) {
			$has_table = (bool) preg_match( '/<table\b[^>]*>.*?<\/table>/siu', $html );
			$sections  = $has_table ? self::parse_table_sections( $html ) : [ 'head' => [], 'body' => [], 'foot' => [] ];
			return [
				'block_path'  => $path,
				'block_name'  => $name,
				'editable'    => $has_table,
				'lock_reason' => $has_table ? '' : 'missing_table_tag',
				'sections'    => $sections,
				'block_hash'  => hash( 'sha256', $html ),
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
			$has_alt     = array_key_exists( 'alt', $payload ) && is_string( $payload['alt'] );
			$has_caption = array_key_exists( 'caption', $payload ) && is_string( $payload['caption'] );
			if ( ! $has_alt && ! $has_caption ) {
				return new WP_Error( 'mcp_missing_alt', 'alt or caption string is required to update core/image.' );
			}
			return self::mutate_image_block( $block, $payload );
		}
		if ( 'core/list-item' === $name ) {
			return self::mutate_list_item_block( $block, $payload );
		}
		if ( 'core/quote' === $name ) {
			return self::mutate_quote_block( $block, $payload );
		}
		if ( 'core/details' === $name ) {
			return self::mutate_details_block( $block, $payload );
		}
		if ( 'core/table' === $name ) {
			return self::mutate_table_block( $block, $payload );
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
	private static function mutate_image_block( array &$block, array $payload ) {
		$html = self::get_leaf_html( $block );
		if ( ! preg_match( '/<img\b([^>]*?)(\/?)>/siu', $html, $m ) ) {
			return new WP_Error( 'mcp_missing_img_tag', 'Image block does not contain an <img> tag.' );
		}

		$new_html = $html;

		if ( array_key_exists( 'alt', $payload ) && is_string( $payload['alt'] ) ) {
			$clean_alt = sanitize_text_field( $payload['alt'] );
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
			$new_html    = (string) preg_replace( '/<img\b[^>]*?\/?>/siu', str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $replacement ), $new_html, 1 );
		}

		if ( array_key_exists( 'caption', $payload ) && is_string( $payload['caption'] ) ) {
			$clean_caption = trim( wp_kses( $payload['caption'], self::INLINE_ALLOWED_HTML ) );
			if ( '' === $clean_caption ) {
				$new_html = (string) preg_replace( '/<figcaption\b[^>]*>.*?<\/figcaption>/siu', '', $new_html, 1 );
			} elseif ( preg_match( '/<figcaption\b([^>]*)>.*?<\/figcaption>/siu', $new_html, $cm ) ) {
				$cap_rep  = '<figcaption' . $cm[1] . '>' . $clean_caption . '</figcaption>';
				$new_html = (string) preg_replace( '/<figcaption\b[^>]*>.*?<\/figcaption>/siu', str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $cap_rep ), $new_html, 1 );
			} elseif ( preg_match( '/<\/figure>/i', $new_html ) ) {
				$cap_rep  = '<figcaption class="wp-element-caption">' . $clean_caption . '</figcaption></figure>';
				$new_html = (string) preg_replace( '/<\/figure>/i', str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $cap_rep ), $new_html, 1 );
			} else {
				$new_html .= '<figcaption class="wp-element-caption">' . $clean_caption . '</figcaption>';
			}
		}

		self::set_leaf_html( $block, $new_html );
		return true;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_list_item_block( array &$block, array $payload ) {
		if ( ! empty( $block['innerBlocks'] ) ) {
			return new WP_Error( 'mcp_block_locked', 'core/list-item with nested innerBlocks cannot be edited directly.' );
		}
		if ( ! array_key_exists( 'text', $payload ) || ! is_string( $payload['text'] ) ) {
			return new WP_Error( 'mcp_missing_text', 'text is required to update core/list-item.' );
		}

		$html = self::get_leaf_html( $block );
		if ( preg_match( '/<(?:ul|ol)\b/i', $html ) || preg_match( '/\[[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', $html ) ) {
			return new WP_Error( 'mcp_block_locked', 'core/list-item containing nested lists or shortcodes is locked.' );
		}
		if ( ! preg_match( '/^(\s*<li\b[^>]*>)(.*?)(<\/li>\s*)$/siu', $html, $m ) ) {
			return new WP_Error( 'mcp_non_standard_list_item', 'List item block markup could not be safely parsed.' );
		}

		$clean_inner = wp_kses( $payload['text'], self::INLINE_ALLOWED_HTML );
		self::set_leaf_html( $block, $m[1] . $clean_inner . $m[3] );
		return true;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_quote_block( array &$block, array $payload ) {
		$parts = self::parse_quote_block( $block );
		if ( ! $parts['editable'] ) {
			return new WP_Error( 'mcp_non_standard_quote', 'Quote block markup could not be safely parsed.' );
		}

		if ( $parts['has_inner_blocks'] ) {
			if ( array_key_exists( 'text', $payload ) ) {
				return new WP_Error( 'mcp_quote_has_inner_blocks', 'This core/quote uses innerBlocks; edit the inner core/paragraph block directly or pass citation only.' );
			}
			if ( ! array_key_exists( 'citation', $payload ) || ! is_string( $payload['citation'] ) ) {
				return new WP_Error( 'mcp_missing_citation', 'citation string is required when updating a quote with innerBlocks.' );
			}

			$clean_cite = trim( wp_kses( $payload['citation'], self::INLINE_ALLOWED_HTML ) );
			$updated    = false;
			if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
				for ( $i = count( $block['innerContent'] ) - 1; $i >= 0; $i-- ) {
					if ( is_string( $block['innerContent'][ $i ] ) && false !== stripos( $block['innerContent'][ $i ], '</blockquote>' ) ) {
						$block['innerContent'][ $i ] = self::replace_cite_before_closing( $block['innerContent'][ $i ], $clean_cite, '</blockquote>' );
						$updated                     = true;
						break;
					}
				}
			}
			if ( ! $updated ) {
				return new WP_Error( 'mcp_non_standard_quote', 'Quote closing wrapper could not be located.' );
			}
			$block['innerHTML'] = self::replace_cite_before_closing( (string) ( $block['innerHTML'] ?? '' ), $clean_cite, '</blockquote>' );
			return true;
		}

		$html = self::get_leaf_html( $block );
		if ( ! preg_match( '/^(\s*<blockquote\b[^>]*>)(.*?)(<\/blockquote>\s*)$/siu', $html, $m ) ) {
			return new WP_Error( 'mcp_non_standard_quote', 'Quote block markup could not be safely parsed.' );
		}

		$open  = $m[1];
		$inner = $m[2];
		$close = $m[3];

		$cite_fragment = '';
		if ( preg_match( '/(<cite\b[^>]*>.*?<\/cite>)/siu', $inner, $cm ) ) {
			$cite_fragment = $cm[1];
			$body_fragment = (string) preg_replace( '/<cite\b[^>]*>.*?<\/cite>/siu', '', $inner, 1 );
		} else {
			$body_fragment = $inner;
		}

		if ( array_key_exists( 'text', $payload ) && is_string( $payload['text'] ) ) {
			$clean_text = wp_kses_post( $payload['text'] );
			if ( preg_match( '/^\s*<p\b([^>]*)>.*?<\/p>\s*$/siu', $body_fragment, $pm ) && false === stripos( $clean_text, '<p' ) ) {
				$body_fragment = '<p' . $pm[1] . '>' . $clean_text . '</p>';
			} else {
				$body_fragment = $clean_text;
			}
		}

		if ( array_key_exists( 'citation', $payload ) && is_string( $payload['citation'] ) ) {
			$clean_cite = trim( wp_kses( $payload['citation'], self::INLINE_ALLOWED_HTML ) );
			if ( '' === $clean_cite ) {
				$cite_fragment = '';
			} else {
				$cite_fragment = '<cite>' . $clean_cite . '</cite>';
			}
		}

		self::set_leaf_html( $block, $open . $body_fragment . $cite_fragment . $close );
		return true;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_details_block( array &$block, array $payload ) {
		if ( ! array_key_exists( 'summary', $payload ) || ! is_string( $payload['summary'] ) ) {
			return new WP_Error( 'mcp_missing_summary', 'summary string is required to update core/details.' );
		}

		$clean_summary = sanitize_text_field( wp_strip_all_tags( $payload['summary'] ) );
		$pattern       = '/(<summary\b[^>]*>)(.*?)(<\/summary>)/siu';
		$callback      = static fn( array $m ): string => $m[1] . esc_html( $clean_summary ) . $m[3];

		$found = false;
		if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
			foreach ( $block['innerContent'] as $i => $chunk ) {
				if ( is_string( $chunk ) && preg_match( $pattern, $chunk ) ) {
					$block['innerContent'][ $i ] = (string) preg_replace_callback( $pattern, $callback, $chunk, 1 );
					$found                       = true;
					break;
				}
			}
		}

		$inner_html = isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
		if ( preg_match( $pattern, $inner_html ) ) {
			$block['innerHTML'] = (string) preg_replace_callback( $pattern, $callback, $inner_html, 1 );
			$found              = true;
		}

		if ( ! $found ) {
			return new WP_Error( 'mcp_missing_summary_tag', 'Details block does not contain an editable <summary> tag.' );
		}

		return true;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function mutate_table_block( array &$block, array $payload ) {
		if ( ! array_key_exists( 'text', $payload ) || ! is_string( $payload['text'] ) ) {
			return new WP_Error( 'mcp_missing_text', 'text is required to update core/table cell.' );
		}

		$section = isset( $payload['table_section'] ) && is_string( $payload['table_section'] )
			? strtolower( trim( $payload['table_section'] ) )
			: 'body';
		if ( ! in_array( $section, [ 'head', 'body', 'foot' ], true ) ) {
			return new WP_Error( 'mcp_invalid_table_section', 'table_section must be one of head, body, foot.' );
		}

		$row_idx = isset( $payload['row'] ) && is_numeric( $payload['row'] ) ? (int) $payload['row'] : -1;
		$col_idx = isset( $payload['col'] ) && is_numeric( $payload['col'] ) ? (int) $payload['col'] : -1;
		if ( $row_idx < 0 || $col_idx < 0 ) {
			return new WP_Error( 'mcp_table_cell_out_of_bounds', 'row and col must be non-negative integers.' );
		}

		$html        = self::get_leaf_html( $block );
		$section_tag = 't' . $section;
		$sec_pattern = '/(<' . $section_tag . '\b[^>]*>)(.*?)(<\/' . $section_tag . '>)/siu';
		if ( ! preg_match( $sec_pattern, $html, $sm, PREG_OFFSET_CAPTURE ) ) {
			return new WP_Error( 'mcp_table_cell_out_of_bounds', sprintf( 'Table section %s does not exist.', $section ) );
		}

		$sec_inner = (string) $sm[2][0];
		if ( ! preg_match_all( '/(<tr\b[^>]*>)(.*?)(<\/tr>)/siu', $sec_inner, $rm, PREG_OFFSET_CAPTURE ) || ! isset( $rm[0][ $row_idx ] ) ) {
			return new WP_Error( 'mcp_table_cell_out_of_bounds', sprintf( 'Table row %s[%d] is out of bounds.', $section, $row_idx ) );
		}

		$row_inner = (string) $rm[2][ $row_idx ][0];
		if ( ! preg_match_all( '/(<t[hd]\b[^>]*>)(.*?)(<\/t[hd]>)/siu', $row_inner, $cm, PREG_OFFSET_CAPTURE ) || ! isset( $cm[0][ $col_idx ] ) ) {
			return new WP_Error( 'mcp_table_cell_out_of_bounds', sprintf( 'Table cell %s[%d][%d] is out of bounds.', $section, $row_idx, $col_idx ) );
		}

		$clean_cell  = wp_kses( $payload['text'], self::INLINE_ALLOWED_HTML );
		$cell_open   = (string) $cm[1][ $col_idx ][0];
		$cell_close  = (string) $cm[3][ $col_idx ][0];
		$cell_start  = (int) $cm[0][ $col_idx ][1];
		$cell_len    = strlen( (string) $cm[0][ $col_idx ][0] );
		$new_row_in  = substr_replace( $row_inner, $cell_open . $clean_cell . $cell_close, $cell_start, $cell_len );

		$row_open    = (string) $rm[1][ $row_idx ][0];
		$row_close   = (string) $rm[3][ $row_idx ][0];
		$row_start   = (int) $rm[0][ $row_idx ][1];
		$row_len     = strlen( (string) $rm[0][ $row_idx ][0] );
		$new_sec_in  = substr_replace( $sec_inner, $row_open . $new_row_in . $row_close, $row_start, $row_len );

		$sec_open    = (string) $sm[1][0];
		$sec_close   = (string) $sm[3][0];
		$sec_start   = (int) $sm[0][1];
		$sec_len     = strlen( (string) $sm[0][0] );
		$new_html    = substr_replace( $html, $sec_open . $new_sec_in . $sec_close, $sec_start, $sec_len );

		self::set_leaf_html( $block, $new_html );
		return true;
	}

	/**
	 * Read a single table cell's inner HTML for mutation verification/rollback.
	 *
	 * @return string|WP_Error
	 */
	public static function read_table_cell( int $post_id, string $block_path, string $section, int $row, int $col ) {
		$state = self::read_block_state( $post_id, $block_path );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( 'core/table' !== ( $state['block_name'] ?? '' ) ) {
			return new WP_Error( 'mcp_block_not_table', 'Target block is not core/table.' );
		}
		$sections = $state['sections'] ?? [];
		if ( ! isset( $sections[ $section ][ $row ][ $col ]['text'] ) ) {
			return new WP_Error( 'mcp_table_cell_out_of_bounds', sprintf( 'Table cell %s[%d][%d] is out of bounds.', $section, $row, $col ) );
		}
		return (string) $sections[ $section ][ $row ][ $col ]['text'];
	}

	private static function parse_quote_block( array $block ): array {
		$has_inner = ! empty( $block['innerBlocks'] );
		$raw_html  = self::get_raw_html_for_container( $block );

		if ( $has_inner ) {
			$citation = '';
			if ( preg_match( '/<cite\b[^>]*>(.*?)<\/cite>/siu', $raw_html, $cm ) ) {
				$citation = $cm[1];
			}
			return [
				'editable'         => false !== stripos( $raw_html, '<blockquote' ),
				'lock_reason'      => false !== stripos( $raw_html, '<blockquote' ) ? '' : 'non_standard_quote_markup',
				'has_inner_blocks' => true,
				'text'             => '',
				'citation'         => $citation,
				'raw_hash_input'   => $raw_html,
			];
		}

		$html    = self::get_leaf_html( $block );
		$matched = (bool) preg_match( '/^\s*<blockquote\b[^>]*>(.*?)<\/blockquote>\s*$/siu', $html, $m );
		$inner   = $matched ? $m[1] : '';
		$cite    = '';
		$text    = $inner;

		if ( $matched && preg_match( '/<cite\b[^>]*>(.*?)<\/cite>/siu', $inner, $cm ) ) {
			$cite = $cm[1];
			$text = trim( (string) preg_replace( '/<cite\b[^>]*>.*?<\/cite>/siu', '', $inner, 1 ) );
		}

		return [
			'editable'         => $matched,
			'lock_reason'      => $matched ? '' : 'non_standard_quote_markup',
			'has_inner_blocks' => false,
			'text'             => $text,
			'citation'         => $cite,
			'raw_hash_input'   => $html,
		];
	}

	private static function parse_table_sections( string $html ): array {
		$out = [
			'head' => [],
			'body' => [],
			'foot' => [],
		];

		foreach ( [ 'head' => 'thead', 'body' => 'tbody', 'foot' => 'tfoot' ] as $key => $tag ) {
			if ( ! preg_match( '/<' . $tag . '\b[^>]*>(.*?)<\/' . $tag . '>/siu', $html, $sm ) ) {
				continue;
			}
			if ( ! preg_match_all( '/<tr\b[^>]*>(.*?)<\/tr>/siu', (string) $sm[1], $rm ) ) {
				continue;
			}
			foreach ( $rm[1] as $r_idx => $row_html ) {
				$row_cells = [];
				if ( preg_match_all( '/<(t[hd])\b[^>]*>(.*?)<\/\1>/siu', (string) $row_html, $cm ) ) {
					foreach ( $cm[2] as $c_idx => $cell_html ) {
						$row_cells[] = [
							'row'  => (int) $r_idx,
							'col'  => (int) $c_idx,
							'tag'  => strtolower( (string) $cm[1][ $c_idx ] ),
							'text' => (string) $cell_html,
						];
					}
				}
				$out[ $key ][] = $row_cells;
			}
		}

		return $out;
	}

	private static function extract_figcaption( string $html ): string {
		if ( preg_match( '/<figcaption\b[^>]*>(.*?)<\/figcaption>/siu', $html, $m ) ) {
			return (string) $m[1];
		}
		return '';
	}

	private static function get_raw_html_for_container( array $block ): string {
		if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) && ! empty( $block['innerContent'] ) ) {
			$chunks = array_values( array_filter( $block['innerContent'], 'is_string' ) );
			if ( ! empty( $chunks ) ) {
				return implode( '', $chunks );
			}
		}
		return isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
	}

	public static function sanitize_inline_html( string $html ): string {
		return trim( wp_kses( $html, self::INLINE_ALLOWED_HTML ) );
	}

	private static function replace_cite_before_closing( string $html, string $clean_cite, string $closing_tag ): string {
		if ( '' === $clean_cite ) {
			return (string) preg_replace( '/<cite\b[^>]*>.*?<\/cite>/siu', '', $html, 1 );
		}
		if ( preg_match( '/<cite\b([^>]*)>.*?<\/cite>/siu', $html, $cm ) ) {
			$rep = '<cite' . $cm[1] . '>' . $clean_cite . '</cite>';
			return (string) preg_replace( '/<cite\b[^>]*>.*?<\/cite>/siu', str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $rep ), $html, 1 );
		}
		$rep = '<cite>' . $clean_cite . '</cite>' . $closing_tag;
		return (string) preg_replace( '/' . preg_quote( $closing_tag, '/' ) . '/i', str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $rep ), $html, 1 );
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
