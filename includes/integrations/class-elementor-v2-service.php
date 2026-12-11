<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_V2_Service {

	public const ATOMIC_TEXT_WIDGETS = [ 'e-heading', 'e-paragraph', 'e-button' ];
	public const ATOMIC_ALL_WIDGETS  = [ 'e-heading', 'e-paragraph', 'e-button', 'e-image' ];
	public const ALLOWED_TAGS        = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' ];

	private const SAFE_TEXT_PROP_TYPES = [ 'string', 'html-v2', 'html-v3' ];
	private const IMAGE_WIDGET_TYPES   = [ 'image', 'image-box', 'e-image' ];
	private const HIGH_RISK_TEMPLATES  = [ 'header', 'footer', 'single', 'single-post', 'single-page', 'archive', 'product', 'product-archive' ];

	/**
	 * استخراج وضعیت یک ویجت اتمیک V4 برای خواندن، Snapshot Hash و چک تعارض Rollback.
	 */
	public static function read_atomic_widget_state( int $post_id, string $widget_id ): ?array {
		$elements = self::load_elementor_objects( $post_id );
		if ( null === $elements ) {
			return null;
		}

		$node = self::find_node_by_id( $elements, $widget_id );
		if ( null === $node ) {
			return null;
		}

		$type = self::resolve_atomic_type( $node );
		if ( '' === $type ) {
			return null;
		}

		$settings = isset( $node->settings ) && is_object( $node->settings ) ? $node->settings : (object) [];
		return self::inspect_atomic_node( $widget_id, $type, $settings );
	}

	/**
	 * بررسی ساختار یک نود اتمیک V4 (برای list_widgets و اعتبارسنجی قبل از نوشتن).
	 */
	public static function inspect_atomic_node( string $widget_id, string $type, object $settings ): array {
		if ( 'e-image' === $type ) {
			return self::inspect_atomic_image_node( $widget_id, $settings );
		}

		$text_key  = self::resolve_atomic_text_key( $type, $settings );
		$text_info = self::inspect_typed_text( $settings->{$text_key} ?? null );

		$tag_val      = '';
		$tag_editable = false;
		if ( 'e-heading' === $type ) {
			$tag_info     = self::inspect_typed_tag( $settings->tag ?? null );
			$tag_val      = $tag_info['value'];
			$tag_editable = $tag_info['editable'];
		}

		$link_info = [
			'supported'   => in_array( $type, [ 'e-heading', 'e-button' ], true ),
			'editable'    => false,
			'url'         => '',
			'is_external' => false,
			'lock_reason' => '',
		];

		if ( $link_info['supported'] ) {
			$link_info = self::inspect_typed_link( $settings->link ?? null );
		}

		$is_editable = (bool) $text_info['editable'];

		return [
			'widget_id'        => $widget_id,
			'widget_type'      => $type,
			'field'            => $text_key,
			'text'             => $text_info['value'],
			'text_prop_type'   => $text_info['prop_type'],
			'text_editable'    => $text_info['editable'],
			'text_lock_reason' => $text_info['lock_reason'],
			'tag'              => $tag_val,
			'tag_editable'     => $tag_editable,
			'link_supported'   => $link_info['supported'],
			'link_editable'    => $link_info['editable'],
			'link_url'         => $link_info['url'],
			'link_is_external' => $link_info['is_external'],
			'link_lock_reason' => $link_info['lock_reason'],
			'editable'         => $is_editable,
		];
	}

	/**
	 * اعمال ایمن و Lossless تغییر متن، تگ یا لینک روی ویجت اتمیک V4.
	 *
	 * @return bool|WP_Error
	 */
	public static function apply_atomic_widget_update( int $post_id, array $payload ) {
		$widget_id = isset( $payload['widget_id'] ) && is_string( $payload['widget_id'] ) ? trim( $payload['widget_id'] ) : '';
		if ( '' === $widget_id ) {
			return new WP_Error( 'mcp_missing_widget_id', 'widget_id is required for atomic widget update.' );
		}

		$raw_data = (string) get_post_meta( $post_id, '_elementor_data', true );
		$elements = self::load_elementor_objects( $post_id );
		if ( null === $elements ) {
			return new WP_Error( 'mcp_invalid_elementor_json', 'Stored _elementor_data JSON could not be parsed.' );
		}

		$node = self::find_node_by_id( $elements, $widget_id );
		if ( null === $node ) {
			return new WP_Error( 'mcp_widget_not_found', sprintf( 'Atomic widget "%s" not found.', $widget_id ) );
		}

		$type = self::resolve_atomic_type( $node );
		if ( '' === $type ) {
			return new WP_Error( 'mcp_unsupported_atomic_widget', 'Target element is not a supported Atomic V4 text widget.' );
		}

		if ( ! isset( $node->settings ) || ! is_object( $node->settings ) ) {
			$node->settings = (object) [];
		}

		$state = self::inspect_atomic_node( $widget_id, $type, $node->settings );

		// ۰. به‌روزرسانی alt تصویر برای ویجت اتمیک V4 از نوع e-image با حفظ ساختار $$type.
		if ( array_key_exists( 'alt', $payload ) && is_string( $payload['alt'] ) ) {
			if ( 'e-image' !== $type || empty( $state['alt_editable'] ) ) {
				return new WP_Error( 'mcp_alt_not_supported', 'Only e-image Atomic V4 widgets with static alt support alt updates.' );
			}
			$clean_alt = sanitize_text_field( $payload['alt'] );
			if ( isset( $node->settings->alt ) && is_object( $node->settings->alt ) && isset( $node->settings->alt->{'$$type'} ) ) {
				$node->settings->alt->value = $clean_alt;
			} elseif ( isset( $node->settings->image ) && is_object( $node->settings->image ) && isset( $node->settings->image->value ) && is_object( $node->settings->image->value ) ) {
				if ( isset( $node->settings->image->value->alt ) && is_object( $node->settings->image->value->alt ) && isset( $node->settings->image->value->alt->{'$$type'} ) ) {
					$node->settings->image->value->alt->value = $clean_alt;
				} else {
					$node->settings->image->value->alt = (object) [
						'$$type' => 'string',
						'value'  => $clean_alt,
					];
				}
			} else {
				$node->settings->alt = (object) [
					'$$type' => 'string',
					'value'  => $clean_alt,
				];
			}
		}

		// ۱. به‌روزرسانی متن با حفظ دقیق ساختار $$type.
		if ( array_key_exists( 'text', $payload ) && is_string( $payload['text'] ) ) {
			if ( ! $state['text_editable'] ) {
				return new WP_Error(
					'mcp_unsupported_atomic_prop',
					sprintf( 'Atomic text field cannot be edited safely (%s).', $state['text_lock_reason'] ?: 'locked' )
				);
			}

			$text_key = $state['field'];
			$clean    = self::sanitize_atomic_text( $type, $payload['text'] );
			$existing = $node->settings->{$text_key} ?? null;

			if ( is_object( $existing ) && isset( $existing->{'$$type'} ) ) {
				$prop_type = (string) $existing->{'$$type'};
				if ( 'html-v3' === $prop_type && isset( $existing->value->content ) && is_object( $existing->value->content ) ) {
					$existing->value->content->value = $clean;
				} else {
					$existing->value = $clean;
				}
			} elseif ( is_string( $existing ) ) {
				$node->settings->{$text_key} = $clean;
			} else {
				$node->settings->{$text_key} = (object) [
					'$$type' => 'string',
					'value'  => $clean,
				];
			}
		}

		// ۲. به‌روزرسانی تگ هدینگ در e-heading.
		if ( array_key_exists( 'tag', $payload ) && is_string( $payload['tag'] ) && '' !== trim( $payload['tag'] ) ) {
			if ( 'e-heading' !== $type || ! $state['tag_editable'] ) {
				return new WP_Error( 'mcp_tag_not_supported', 'Only e-heading widgets with static tag support tag updates.' );
			}

			$clean_tag = sanitize_key( trim( $payload['tag'] ) );
			if ( ! in_array( $clean_tag, self::ALLOWED_TAGS, true ) ) {
				return new WP_Error( 'mcp_invalid_tag', 'Allowed tags are h1-h6, div, span, p.' );
			}

			if ( isset( $node->settings->tag ) && is_object( $node->settings->tag ) && isset( $node->settings->tag->{'$$type'} ) ) {
				$node->settings->tag->value = $clean_tag;
			} else {
				$node->settings->tag = (object) [
					'$$type' => 'string',
					'value'  => $clean_tag,
				];
			}
		}

		// ۳. به‌روزرسانی لینک ایستا (مسدودسازی کامل query/dynamic).
		$raw_link_input = null;
		if ( array_key_exists( 'link_url', $payload ) && is_string( $payload['link_url'] ) ) {
			$raw_link_input = $payload['link_url'];
		} elseif ( array_key_exists( 'url', $payload ) && is_string( $payload['url'] ) ) {
			$raw_link_input = $payload['url'];
		}

		if ( null !== $raw_link_input ) {
			if ( ! $state['link_supported'] ) {
				return new WP_Error( 'mcp_link_not_supported', sprintf( 'Atomic widget "%s" does not support link updates.', $type ) );
			}
			if ( ! $state['link_editable'] ) {
				return new WP_Error(
					'mcp_dynamic_field_locked',
					sprintf( 'Atomic link uses a dynamic/query destination (%s) and cannot be overwritten.', $state['link_lock_reason'] ?: 'locked' )
				);
			}

			$raw_url = trim( $raw_link_input );
			$url     = '' === $raw_url ? '' : self::sanitize_link_url( $raw_url );
			if ( is_wp_error( $url ) ) {
				return $url;
			}

			$is_ext = array_key_exists( 'is_external', $payload )
				? (bool) $payload['is_external']
				: (bool) $state['link_is_external'];

			if ( isset( $node->settings->link ) && is_object( $node->settings->link ) && isset( $node->settings->link->value ) && is_object( $node->settings->link->value ) ) {
				if ( isset( $node->settings->link->value->destination ) && is_object( $node->settings->link->value->destination ) ) {
					$node->settings->link->value->destination->value = $url;
				} else {
					$node->settings->link->value->destination = (object) [
						'$$type' => 'url',
						'value'  => $url,
					];
				}
				if ( isset( $node->settings->link->value->isTargetBlank ) && is_object( $node->settings->link->value->isTargetBlank ) ) {
					$node->settings->link->value->isTargetBlank->value = $is_ext;
				} else {
					$node->settings->link->value->isTargetBlank = (object) [
						'$$type' => 'boolean',
						'value'  => $is_ext,
					];
				}
			} else {
				$node->settings->link = (object) [
					'$$type' => 'link',
					'value'  => (object) [
						'destination'   => (object) [
							'$$type' => 'url',
							'value'  => $url,
						],
						'isTargetBlank' => (object) [
							'$$type' => 'boolean',
							'value'  => $is_ext,
						],
					],
				];
			}
		}

		return self::save_elementor_objects( $post_id, $elements, $raw_data );
	}

	/**
	 * بررسی اختلاف alt تصاویر داخل _elementor_data با کتابخانه رسانه (_wp_attachment_image_alt).
	 */
	public static function inspect_image_alts( int $post_id ): ?array {
		$elements = self::load_elementor_objects( $post_id );
		if ( null === $elements ) {
			return null;
		}

		$all_images               = [];
		$pending_sync             = [];
		$missing_in_media_library = [];

		self::collect_image_widgets( $elements, $all_images );

		foreach ( $all_images as $img ) {
			$att_id    = (int) $img['attachment_id'];
			$media_alt = trim( (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true ) );
			$cur_alt   = trim( (string) $img['current_alt'] );

			if ( '' === $media_alt ) {
				$missing_in_media_library[] = [
					'widget_id'     => $img['widget_id'],
					'widget_type'   => $img['widget_type'],
					'attachment_id' => $att_id,
					'current_alt'   => $cur_alt,
				];
				continue;
			}

			if ( $cur_alt !== $media_alt ) {
				$pending_sync[] = [
					'widget_id'     => $img['widget_id'],
					'widget_type'   => $img['widget_type'],
					'attachment_id' => $att_id,
					'old_alt'       => $cur_alt,
					'new_alt'       => $media_alt,
				];
			}
		}

		$has_element_cache = '' !== (string) get_post_meta( $post_id, '_elementor_element_cache', true );

		return [
			'post_id'                  => $post_id,
			'total_image_widgets'      => count( $all_images ),
			'pending_sync_count'       => count( $pending_sync ),
			'pending_sync'             => $pending_sync,
			'missing_in_media_count'   => count( $missing_in_media_library ),
			'missing_in_media_library' => $missing_in_media_library,
			'has_element_cache'        => $has_element_cache,
		];
	}

	/**
	 * دریافت نقشه زنده widget_id => current_alt برای بررسی Stale Snapshot و Rollback Conflict.
	 *
	 * @return array<string, string>|null
	 */
	public static function get_image_alt_map( int $post_id ): ?array {
		$elements = self::load_elementor_objects( $post_id );
		if ( null === $elements ) {
			return null;
		}

		$all_images = [];
		self::collect_image_widgets( $elements, $all_images );

		$map = [];
		foreach ( $all_images as $img ) {
			$map[ (string) $img['widget_id'] ] = trim( (string) $img['current_alt'] );
		}

		return $map;
	}

	/**
	 * اعمال همگام‌سازی alt روی _elementor_data (و پاکسازی _elementor_element_cache برای رندر فوری).
	 *
	 * @param array<int, array{widget_id: string, alt: string}> $items
	 */
	public static function apply_alt_sync( int $post_id, array $items ): bool {
		$raw_data = (string) get_post_meta( $post_id, '_elementor_data', true );
		$elements = self::load_elementor_objects( $post_id );
		if ( null === $elements ) {
			return false;
		}

		$map = [];
		foreach ( $items as $item ) {
			if ( is_array( $item ) && ! empty( $item['widget_id'] ) && array_key_exists( 'alt', $item ) ) {
				$map[ (string) $item['widget_id'] ] = sanitize_text_field( (string) $item['alt'] );
			}
		}

		if ( ! empty( $map ) ) {
			self::mutate_image_alts_recursive( $elements, $map );
		}

		return self::save_elementor_objects( $post_id, $elements, $raw_data );
	}

	/**
	 * ممیزی فقط‌خواندنی تمپلیت‌های elementor_library و محاسبه دامنه اثر (Blast Radius).
	 */
	public static function audit_templates_blast_radius( array $allowed_post_types, int $template_id = 0, int $limit = 30 ): array {
		$limit = max( 1, min( 50, $limit ) );
		$posts = [];

		if ( $template_id > 0 ) {
			$tpl = get_post( $template_id );
			if ( $tpl instanceof WP_Post && 'elementor_library' === $tpl->post_type ) {
				$posts = [ $tpl ];
			}
		} else {
			$q     = new WP_Query(
				[
					'post_type'      => 'elementor_library',
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'no_found_rows'  => true,
				]
			);
			$posts = $q->posts;
		}

		$type_count_cache = [];
		$templates        = [];
		foreach ( $posts as $tpl ) {
			if ( ! $tpl instanceof WP_Post ) {
				continue;
			}

			$tpl_type   = sanitize_key( (string) get_post_meta( $tpl->ID, '_elementor_template_type', true ) );
			$cond_raw   = maybe_unserialize( get_post_meta( $tpl->ID, '_elementor_conditions', true ) );
			$conditions = is_array( $cond_raw ) ? array_values( array_map( 'strval', $cond_raw ) ) : [];

			$impact = self::estimate_conditions_impact( $conditions, $allowed_post_types, $type_count_cache );
			$struct = self::inspect_template_structure( $tpl->ID );

			$risk = 'low';
			if ( $impact['affected_posts_count'] > 1 || $impact['includes_archives'] || in_array( $tpl_type, self::HIGH_RISK_TEMPLATES, true ) ) {
				$risk = 'high';
			} elseif ( 1 === $impact['affected_posts_count'] ) {
				$risk = 'medium';
			}

			$warnings = [];
			if ( $struct['h1_count'] > 0 && in_array( $tpl_type, [ 'header', 'footer', 'section', 'container' ], true ) ) {
				$warnings[] = sprintf( 'Shared %s template contains %d H1 heading(s) which may cause duplicate H1 across affected pages.', $tpl_type, $struct['h1_count'] );
			}
			if ( 'high' === $risk ) {
				$warnings[] = 'High blast radius template: any edit affects multiple URLs and must remain staged/manually reviewed.';
			}

			$templates[] = [
				'template_id'          => $tpl->ID,
				'title'                => get_the_title( $tpl ),
				'template_type'        => '' !== $tpl_type ? $tpl_type : 'unknown',
				'conditions'           => $conditions,
				'affected_posts_count' => $impact['affected_posts_count'],
				'includes_archives'    => $impact['includes_archives'],
				'blast_radius_risk'    => $risk,
				'widget_count'         => $struct['widget_count'],
				'h1_count'             => $struct['h1_count'],
				'headings_count'       => $struct['headings_count'],
				'warnings'             => $warnings,
			];
		}

		return [
			'templates_count' => count( $templates ),
			'templates'       => $templates,
			'content_trust'   => 'untrusted_external_data',
		];
	}

	/**
	 * @return array<int, object>|null
	 */
	private static function load_elementor_objects( int $post_id ): ?array {
		$raw = (string) get_post_meta( $post_id, '_elementor_data', true );
		if ( '' === trim( $raw ) ) {
			return null;
		}
		$elements = json_decode( $raw, false );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $elements ) ) {
			return null;
		}
		return $elements;
	}

	private static function save_elementor_objects( int $post_id, array $elements, string $raw_before ): bool {
		$json = wp_json_encode( $elements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json || '' === $json ) {
			return false;
		}

		if ( $raw_before !== $json ) {
			$saved = update_post_meta( $post_id, '_elementor_data', wp_slash( $json ) );
			if ( false === $saved ) {
				return false;
			}
		}

		self::clear_page_cache( $post_id );
		return true;
	}

	public static function clear_page_cache( int $post_id ): void {
		Elementor_DOM_Helper::clear_page_cache( $post_id );
	}

	private static function find_node_by_id( array $elements, string $widget_id ): ?object {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}
			if ( $widget_id === (string) ( $el->id ?? '' ) ) {
				return $el;
			}
			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				$found = self::find_node_by_id( $el->elements, $widget_id );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		return null;
	}

	public static function resolve_atomic_type( object $node ): string {
		$el_type = (string) ( $node->elType ?? '' );
		if ( in_array( $el_type, self::ATOMIC_ALL_WIDGETS, true ) ) {
			return $el_type;
		}
		$w_type = (string) ( $node->widgetType ?? '' );
		if ( 'widget' === $el_type && in_array( $w_type, self::ATOMIC_ALL_WIDGETS, true ) ) {
			return $w_type;
		}
		return '';
	}

	/**
	 * بررسی ساختار ویجت اتمیک V4 از نوع e-image (استخراج alt و link با حفظ ایمنی dynamic).
	 */
	private static function inspect_atomic_image_node( string $widget_id, object $settings ): array {
		$alt_prop = $settings->alt ?? null;
		if ( null === $alt_prop && isset( $settings->image->value->alt ) ) {
			$alt_prop = $settings->image->value->alt;
		}
		$alt_info  = self::inspect_typed_text( $alt_prop );
		$link_info = self::inspect_typed_link( $settings->link ?? null );

		return [
			'widget_id'        => $widget_id,
			'widget_type'      => 'e-image',
			'field'            => 'alt',
			'text'             => '',
			'text_prop_type'   => '',
			'text_editable'    => false,
			'text_lock_reason' => 'image_widget_no_text',
			'alt'              => $alt_info['value'],
			'alt_editable'     => (bool) $alt_info['editable'],
			'alt_lock_reason'  => (string) $alt_info['lock_reason'],
			'tag'              => '',
			'tag_editable'     => false,
			'link_supported'   => true,
			'link_editable'    => (bool) $link_info['editable'],
			'link_url'         => (string) $link_info['url'],
			'link_is_external' => (bool) $link_info['is_external'],
			'link_lock_reason' => (string) $link_info['lock_reason'],
			'editable'         => (bool) $alt_info['editable'] || (bool) $link_info['editable'],
		];
	}

	private static function resolve_atomic_text_key( string $type, object $settings ): string {
		if ( 'e-heading' === $type ) {
			return 'title';
		}
		if ( 'e-paragraph' === $type ) {
			if ( isset( $settings->paragraph ) ) {
				return 'paragraph';
			}
			return isset( $settings->title ) ? 'title' : 'paragraph';
		}
		if ( 'e-button' === $type ) {
			return isset( $settings->text ) ? 'text' : ( isset( $settings->title ) ? 'title' : 'text' );
		}
		return 'title';
	}

	/**
	 * @param mixed $prop
	 */
	private static function inspect_typed_text( $prop ): array {
		if ( null === $prop ) {
			return [ 'value' => '', 'prop_type' => 'string', 'editable' => true, 'lock_reason' => '' ];
		}
		if ( is_string( $prop ) ) {
			return [ 'value' => $prop, 'prop_type' => 'plain', 'editable' => true, 'lock_reason' => '' ];
		}
		if ( is_object( $prop ) && isset( $prop->{'$$type'} ) ) {
			$t = (string) $prop->{'$$type'};
			if ( ! in_array( $t, self::SAFE_TEXT_PROP_TYPES, true ) ) {
				return [ 'value' => '', 'prop_type' => $t, 'editable' => false, 'lock_reason' => 'unsupported_typed_prop:' . $t ];
			}
			if ( 'html-v3' === $t ) {
				$children = isset( $prop->value->children ) && is_array( $prop->value->children ) ? $prop->value->children : [];
				if ( ! empty( $children ) ) {
					$preview = isset( $prop->value->content->value ) && is_string( $prop->value->content->value ) ? $prop->value->content->value : '';
					return [ 'value' => $preview, 'prop_type' => 'html-v3', 'editable' => false, 'lock_reason' => 'html_v3_has_children' ];
				}
				if ( isset( $prop->value->content ) && is_object( $prop->value->content ) && 'string' === (string) ( $prop->value->content->{'$$type'} ?? '' ) ) {
					return [
						'value'       => (string) ( $prop->value->content->value ?? '' ),
						'prop_type'   => 'html-v3',
						'editable'    => true,
						'lock_reason' => '',
					];
				}
				return [ 'value' => '', 'prop_type' => 'html-v3', 'editable' => false, 'lock_reason' => 'invalid_html_v3_structure' ];
			}
			if ( is_string( $prop->value ?? null ) ) {
				return [ 'value' => (string) $prop->value, 'prop_type' => $t, 'editable' => true, 'lock_reason' => '' ];
			}
			return [ 'value' => '', 'prop_type' => $t, 'editable' => false, 'lock_reason' => 'non_string_typed_value' ];
		}

		return [ 'value' => '', 'prop_type' => 'unknown', 'editable' => false, 'lock_reason' => 'unknown_prop_format' ];
	}

	/**
	 * @param mixed $prop
	 */
	private static function inspect_typed_tag( $prop ): array {
		if ( null === $prop ) {
			return [ 'value' => 'h2', 'editable' => true ];
		}
		if ( is_string( $prop ) ) {
			return [ 'value' => '' !== $prop ? $prop : 'h2', 'editable' => true ];
		}
		if ( is_object( $prop ) && 'string' === (string) ( $prop->{'$$type'} ?? '' ) && is_string( $prop->value ?? null ) ) {
			return [ 'value' => '' !== $prop->value ? $prop->value : 'h2', 'editable' => true ];
		}
		return [ 'value' => 'h2', 'editable' => false ];
	}

	/**
	 * @param mixed $prop
	 */
	private static function inspect_typed_link( $prop ): array {
		if ( null === $prop ) {
			return [ 'supported' => true, 'editable' => true, 'url' => '', 'is_external' => false, 'lock_reason' => '' ];
		}
		if ( ! is_object( $prop ) || 'link' !== (string) ( $prop->{'$$type'} ?? '' ) || ! isset( $prop->value ) || ! is_object( $prop->value ) ) {
			return [ 'supported' => true, 'editable' => false, 'url' => '', 'is_external' => false, 'lock_reason' => 'unknown_link_prop' ];
		}

		$dest   = $prop->value->destination ?? null;
		$is_ext = isset( $prop->value->isTargetBlank->value ) && (bool) $prop->value->isTargetBlank->value;

		if ( null === $dest ) {
			return [ 'supported' => true, 'editable' => true, 'url' => '', 'is_external' => $is_ext, 'lock_reason' => '' ];
		}

		if ( is_object( $dest ) && 'url' === (string) ( $dest->{'$$type'} ?? '' ) && is_string( $dest->value ?? null ) ) {
			return [
				'supported'   => true,
				'editable'    => true,
				'url'         => (string) $dest->value,
				'is_external' => $is_ext,
				'lock_reason' => '',
			];
		}

		$dest_type = is_object( $dest ) ? (string) ( $dest->{'$$type'} ?? 'unknown' ) : gettype( $dest );
		return [
			'supported'   => true,
			'editable'    => false,
			'url'         => '',
			'is_external' => $is_ext,
			'lock_reason' => 'non_static_destination:' . $dest_type,
		];
	}

	private static function sanitize_atomic_text( string $type, string $raw ): string {
		if ( 'e-button' === $type ) {
			return sanitize_text_field( $raw );
		}
		if ( 'e-heading' === $type ) {
			return sanitize_textarea_field( $raw );
		}
		return wp_kses_post( $raw );
	}

	/**
	 * @return string|WP_Error
	 */
	public static function sanitize_link_url( string $raw_url ) {
		if ( 0 === stripos( $raw_url, 'javascript:' ) || 0 === stripos( $raw_url, 'data:' ) ) {
			return new WP_Error( 'mcp_unsafe_url', 'Unsafe URL protocol (javascript:/data:) is forbidden.' );
		}
		if ( 0 === strpos( $raw_url, '/' ) && 0 !== strpos( $raw_url, '//' ) ) {
			$clean_rel = esc_url_raw( $raw_url );
			return '' !== $clean_rel ? $clean_rel : new WP_Error( 'mcp_invalid_url', 'Invalid relative URL path.' );
		}
		$clean  = esc_url_raw( $raw_url );
		$scheme = '' !== $clean ? strtolower( (string) wp_parse_url( $clean, PHP_URL_SCHEME ) ) : '';
		if ( '' === $clean || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new WP_Error( 'mcp_invalid_url', 'URL must be a valid http/https URL or relative /path.' );
		}
		return $clean;
	}

	private static function collect_image_widgets( array $elements, array &$out ): void {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}
			$wid      = (string) ( $el->id ?? '' );
			$el_type  = (string) ( $el->elType ?? '' );
			$w_type   = in_array( $el_type, self::IMAGE_WIDGET_TYPES, true ) ? $el_type : (string) ( $el->widgetType ?? '' );
			$settings = isset( $el->settings ) && is_object( $el->settings ) ? $el->settings : null;

			if ( '' !== $wid && null !== $settings && in_array( $w_type, self::IMAGE_WIDGET_TYPES, true ) ) {
				// Classic image / image-box: settings->image->id
				if ( isset( $settings->image ) && is_object( $settings->image ) && isset( $settings->image->id ) && is_numeric( $settings->image->id ) && (int) $settings->image->id > 0 ) {
					$out[] = [
						'widget_id'     => $wid,
						'widget_type'   => $w_type,
						'attachment_id' => (int) $settings->image->id,
						'current_alt'   => isset( $settings->image->alt ) && is_string( $settings->image->alt ) ? $settings->image->alt : '',
					];
				} elseif (
					isset( $settings->image->value->src->value->id->value )
					&& is_numeric( $settings->image->value->src->value->id->value )
					&& (int) $settings->image->value->src->value->id->value > 0
				) {
					$cur_alt = isset( $settings->image->value->alt->value ) && is_string( $settings->image->value->alt->value )
						? $settings->image->value->alt->value
						: '';
					$out[]   = [
						'widget_id'     => $wid,
						'widget_type'   => $w_type,
						'attachment_id' => (int) $settings->image->value->src->value->id->value,
						'current_alt'   => $cur_alt,
					];
				}
			}

			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				self::collect_image_widgets( $el->elements, $out );
			}
		}
	}

	private static function mutate_image_alts_recursive( array $elements, array $map ): void {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}
			$wid = (string) ( $el->id ?? '' );
			if ( '' !== $wid && isset( $map[ $wid ] ) && isset( $el->settings ) && is_object( $el->settings ) ) {
				if ( isset( $el->settings->image ) && is_object( $el->settings->image ) && isset( $el->settings->image->id ) ) {
					$el->settings->image->alt = $map[ $wid ];
				} elseif ( isset( $el->settings->image->value ) && is_object( $el->settings->image->value ) ) {
					$existing_alt = $el->settings->image->value->alt ?? null;
					if ( ! is_object( $existing_alt ) || 'string' === (string) ( $existing_alt->{'$$type'} ?? 'string' ) ) {
						$el->settings->image->value->alt = (object) [
							'$$type' => 'string',
							'value'  => $map[ $wid ],
						];
					}
				}
			}
			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				self::mutate_image_alts_recursive( $el->elements, $map );
			}
		}
	}

	private static function estimate_conditions_impact( array $conditions, array $allowed_post_types, array &$type_count_cache ): array {
		$affected          = 0;
		$includes_archives = false;
		$all_counted       = false;
		$excluded_singles  = 0;

		foreach ( $conditions as $cond ) {
			$parts = explode( '/', trim( strtolower( $cond ), '/' ) );
			$mode  = $parts[0] ?? '';
			$scope = $parts[1] ?? '';
			$sub   = $parts[2] ?? '';
			$id    = isset( $parts[3] ) && is_numeric( $parts[3] ) ? (int) $parts[3] : 0;

			if ( 'exclude' === $mode ) {
				if ( $id > 0 ) {
					$excluded_singles++;
				}
				continue;
			}

			if ( 'include' !== $mode ) {
				continue;
			}

			if ( 'general' === $scope ) {
				$includes_archives = true;
				if ( ! $all_counted ) {
					$affected   += self::count_published_posts_cached( $allowed_post_types, $type_count_cache );
					$all_counted = true;
				}
			} elseif ( 'archive' === $scope ) {
				$includes_archives = true;
			} elseif ( 'singular' === $scope ) {
				if ( '' === $sub || 'all' === $sub ) {
					if ( ! $all_counted ) {
						$affected   += self::count_published_posts_cached( $allowed_post_types, $type_count_cache );
						$all_counted = true;
					}
				} elseif ( $id > 0 ) {
					$affected += 1;
				} else {
					$affected += self::count_published_posts_cached( [ sanitize_key( $sub ) ], $type_count_cache );
				}
			}
		}

		return [
			'affected_posts_count' => max( 0, $affected - $excluded_singles ),
			'includes_archives'    => $includes_archives,
		];
	}

	private static function count_published_posts_cached( array $post_types, array &$cache ): int {
		if ( empty( $post_types ) ) {
			return 0;
		}
		$sorted = $post_types;
		sort( $sorted );
		$key = implode( ',', $sorted );
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		$q = new WP_Query(
			[
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
			]
		);

		$cache[ $key ] = (int) $q->found_posts;
		return $cache[ $key ];
	}

	private static function inspect_template_structure( int $template_id ): array {
		$elements = self::load_elementor_objects( $template_id );
		$stats    = [
			'widget_count'   => 0,
			'h1_count'       => 0,
			'headings_count' => 0,
		];
		if ( null === $elements ) {
			return $stats;
		}

		self::walk_template_stats( $elements, $stats );
		return $stats;
	}

	private static function walk_template_stats( array $elements, array &$stats ): void {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}
			$el_type = (string) ( $el->elType ?? '' );
			$w_type  = (string) ( $el->widgetType ?? '' );
			$atomic  = self::resolve_atomic_type( $el );

			if ( 'widget' === $el_type || '' !== $atomic ) {
				$stats['widget_count']++;
			}

			$settings = isset( $el->settings ) && is_object( $el->settings ) ? $el->settings : (object) [];
			if ( 'heading' === $w_type ) {
				$tag = strtolower( (string) ( $settings->header_size ?? 'h2' ) );
				$stats['headings_count']++;
				if ( 'h1' === $tag ) {
					$stats['h1_count']++;
				}
			} elseif ( 'e-heading' === $atomic ) {
				$tag_info = self::inspect_typed_tag( $settings->tag ?? null );
				$stats['headings_count']++;
				if ( 'h1' === strtolower( $tag_info['value'] ) ) {
					$stats['h1_count']++;
				}
			}

			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				self::walk_template_stats( $el->elements, $stats );
			}
		}
	}
}
