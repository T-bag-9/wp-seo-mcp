<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Helpers;

use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_DOM_Helper {

	public const ALLOWED_TAGS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' ];

	/**
	 * جدول نگاشت متمرکز ویجت‌های کلاسیک و ویجت‌های قالب (مانند wd_title وودمارت).
	 * قابل توسعه از طریق فیلتر wp_seo_mcp_elementor_widget_map.
	 */
	private const WIDGET_SCHEMA_MAP = [
		'heading'     => [
			'fields'                       => [ 'title' => 'textarea' ],
			'default_field'                => 'title',
			'tag_key'                      => 'header_size',
			'default_tag'                  => 'h2',
			'supports_link'                => true,
			'require_field_on_text_update' => false,
		],
		'text-editor' => [
			'fields'                       => [ 'editor' => 'kses_post' ],
			'default_field'                => 'editor',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => false,
			'require_field_on_text_update' => false,
		],
		'button'      => [
			'fields'                       => [ 'text' => 'text' ],
			'default_field'                => 'text',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => true,
			'require_field_on_text_update' => false,
		],
		'icon-box'    => [
			'fields'                       => [
				'title_text'       => 'textarea',
				'description_text' => 'kses_post',
			],
			'default_field'                => 'title_text',
			'tag_key'                      => 'title_size',
			'default_tag'                  => 'h3',
			'supports_link'                => true,
			'require_field_on_text_update' => true,
		],
		'image-box'   => [
			'fields'                       => [
				'title_text'       => 'textarea',
				'description_text' => 'kses_post',
			],
			'default_field'                => 'title_text',
			'tag_key'                      => 'title_size',
			'default_tag'                  => 'h3',
			'supports_link'                => true,
			'require_field_on_text_update' => true,
		],
		'wd_title'          => [
			'fields'                       => [
				'title'       => 'textarea',
				'subtitle'    => 'textarea',
				'after_title' => 'kses_post',
			],
			'default_field'                => 'title',
			'tag_key'                      => 'tag',
			'default_tag'                  => 'h4',
			'supports_link'                => false,
			'require_field_on_text_update' => false,
		],
		'call-to-action'    => [
			'fields'                       => [
				'title'        => 'textarea',
				'description'  => 'kses_post',
				'button'       => 'text',
				'ribbon_title' => 'text',
			],
			'default_field'                => 'title',
			'tag_key'                      => 'title_tag',
			'default_tag'                  => 'h2',
			'supports_link'                => true,
			'require_field_on_text_update' => true,
		],
		'testimonial'       => [
			'fields'                       => [
				'testimonial_content' => 'kses_post',
				'testimonial_name'    => 'text',
				'testimonial_job'     => 'text',
			],
			'default_field'                => 'testimonial_content',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
		],
		'alert'             => [
			'fields'                       => [
				'alert_title'       => 'textarea',
				'alert_description' => 'kses_post',
			],
			'default_field'                => 'alert_title',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
		],
		'blockquote'        => [
			'fields'                       => [
				'blockquote_content' => 'kses_post',
				'author_name'        => 'text',
				'tweet_button_label' => 'text',
			],
			'default_field'                => 'blockquote_content',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
		],
		'counter'           => [
			'fields'                       => [
				'title'  => 'textarea',
				'prefix' => 'text',
				'suffix' => 'text',
			],
			'default_field'                => 'title',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => false,
			'require_field_on_text_update' => false,
		],
		'animated-headline' => [
			'fields'                       => [
				'before_text'      => 'text',
				'highlighted_text' => 'text',
				'rotating_text'    => 'textarea',
				'after_text'       => 'text',
			],
			'default_field'                => 'highlighted_text',
			'tag_key'                      => 'tag',
			'default_tag'                  => 'h3',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
		],
		'image'             => [
			'fields'                       => [ 'caption' => 'textarea' ],
			'default_field'                => 'caption',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => false,
			'require_field_on_text_update' => false,
		],
		'accordion'         => [
			'fields'                       => [],
			'default_field'                => '',
			'tag_key'                      => 'title_html_tag',
			'default_tag'                  => 'div',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
			'repeaters'                    => [
				'tabs' => [
					'tab_title'   => 'textarea',
					'tab_content' => 'kses_post',
				],
			],
		],
		'toggle'            => [
			'fields'                       => [],
			'default_field'                => '',
			'tag_key'                      => 'title_html_tag',
			'default_tag'                  => 'div',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
			'repeaters'                    => [
				'tabs' => [
					'tab_title'   => 'textarea',
					'tab_content' => 'kses_post',
				],
			],
		],
		'tabs'              => [
			'fields'                       => [],
			'default_field'                => '',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
			'repeaters'                    => [
				'tabs' => [
					'tab_title'   => 'textarea',
					'tab_content' => 'kses_post',
				],
			],
		],
		'icon-list'         => [
			'fields'                       => [],
			'default_field'                => '',
			'tag_key'                      => '',
			'default_tag'                  => '',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
			'repeaters'                    => [
				'icon_list' => [
					'text' => 'textarea',
				],
			],
		],
		'price-table'       => [
			'fields'                       => [
				'heading'                => 'textarea',
				'sub_heading'            => 'textarea',
				'button_text'            => 'text',
				'footer_additional_info' => 'kses_post',
				'ribbon_title'           => 'text',
			],
			'default_field'                => 'heading',
			'tag_key'                      => 'heading_tag',
			'default_tag'                  => 'h3',
			'supports_link'                => false,
			'require_field_on_text_update' => true,
			'repeaters'                    => [
				'features_list' => [
					'item_text' => 'textarea',
				],
			],
		],
	];

	/**
	 * دریافت نقشه کامل ویجت‌های قابل ویرایش (با پشتیبانی از فیلتر توسعه‌دهندگان).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_widget_schema_map(): array {
		$map = self::WIDGET_SCHEMA_MAP;
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'wp_seo_mcp_elementor_widget_map', $map );
			if ( is_array( $filtered ) ) {
				$validated = [];
				foreach ( $filtered as $type => $cfg ) {
					if ( ! is_string( $type ) || '' === $type || ! is_array( $cfg ) ) {
						continue;
					}
					$fields    = isset( $cfg['fields'] ) && is_array( $cfg['fields'] ) ? $cfg['fields'] : [];
					$repeaters = isset( $cfg['repeaters'] ) && is_array( $cfg['repeaters'] ) ? $cfg['repeaters'] : [];
					$def_field = isset( $cfg['default_field'] ) && is_string( $cfg['default_field'] ) ? $cfg['default_field'] : '';
					if ( empty( $fields ) && empty( $repeaters ) ) {
						continue;
					}
					if ( ! empty( $fields ) && '' === $def_field ) {
						continue;
					}
					$validated[ $type ] = [
						'fields'                       => $fields,
						'default_field'                => $def_field,
						'tag_key'                      => isset( $cfg['tag_key'] ) && is_string( $cfg['tag_key'] ) ? $cfg['tag_key'] : '',
						'default_tag'                  => isset( $cfg['default_tag'] ) && is_string( $cfg['default_tag'] ) ? $cfg['default_tag'] : '',
						'supports_link'                => ! empty( $cfg['supports_link'] ),
						'require_field_on_text_update' => ! empty( $cfg['require_field_on_text_update'] ),
						'repeaters'                    => $repeaters,
					];
				}
				if ( ! empty( $validated ) ) {
					return $validated;
				}
			}
		}

		return $map;
	}

	/**
	 * دریافت اسکیمای یک ویجت خاص از نقشه متمرکز.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get_widget_schema( string $widget_type ): ?array {
		$map = self::get_widget_schema_map();
		return $map[ $widget_type ] ?? null;
	}

	public static function is_elementor_post( int $post_id ): bool {
		if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return true;
		}
		$raw = (string) get_post_meta( $post_id, '_elementor_data', true );
		return '' !== trim( $raw );
	}

	/**
	 * بارگذاری درخت _elementor_data به‌صورت Lossless (stdClass برای حفظ آبجکت‌های خالی {}).
	 *
	 * @return array{raw: string, elements: array}|WP_Error
	 */
	public static function load_lossless( int $post_id ) {
		$raw_data = (string) get_post_meta( $post_id, '_elementor_data', true );
		if ( '' === trim( $raw_data ) ) {
			return new WP_Error( 'mcp_no_elementor_data', 'This post does not contain _elementor_data.' );
		}

		$elements = json_decode( $raw_data, false );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $elements ) || empty( $elements ) ) {
			return new WP_Error( 'mcp_invalid_elementor_json', 'Stored _elementor_data JSON could not be parsed.' );
		}

		return [
			'raw'      => $raw_data,
			'elements' => $elements,
		];
	}

	/**
	 * ذخیره Lossless درخت _elementor_data همراه با پاکسازی کش صفحه المنتور.
	 *
	 * @return true|WP_Error
	 */
	public static function save_lossless( int $post_id, array $elements, string $raw_data = '' ) {
		$json = wp_json_encode( $elements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json || '' === $json ) {
			return new WP_Error( 'mcp_elementor_encode_failed', 'Failed to encode _elementor_data.' );
		}

		if ( '' === $raw_data || $raw_data !== $json ) {
			$saved = update_post_meta( $post_id, '_elementor_data', wp_slash( $json ) );
			if ( false === $saved ) {
				return new WP_Error( 'mcp_elementor_save_failed', 'Failed to save _elementor_data.' );
			}
		}

		self::clear_page_cache( $post_id );

		return true;
	}

	/**
	 * پاکسازی کش CSS و المنتور صفحه پس از ویرایش.
	 */
	public static function clear_page_cache( int $post_id ): void {
		delete_post_meta( $post_id, '_elementor_css' );
		delete_post_meta( $post_id, '_elementor_element_cache' );
		clean_post_cache( $post_id );

		try {
			if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
				( new \Elementor\Core\Files\CSS\Post( $post_id ) )->delete();
			} elseif ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			}
		} catch ( Throwable $e ) {
			// Cache clearing errors must never break the MCP response.
		}
	}

	/**
	 * خواندن وضعیت زنده یک ویجت کلاسیک در _elementor_data.
	 */
	public static function read_widget_state( int $post_id, string $widget_id, string $preferred_field = '' ): ?array {
		$raw_data = (string) get_post_meta( $post_id, '_elementor_data', true );
		if ( '' === trim( $raw_data ) ) {
			return null;
		}

		$elements = json_decode( $raw_data, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $elements ) || empty( $elements ) ) {
			return null;
		}

		return self::find_widget_recursive( $elements, $widget_id, $preferred_field );
	}

	/**
	 * به‌روزرسانی ایمن متن و تگ عنوان یک ویجت کلاسیک المنتور همراه با پاکسازی کش صفحه.
	 */
	public static function update_widget_text( int $post_id, array $payload ): bool {
		$widget_id = isset( $payload['widget_id'] ) && is_string( $payload['widget_id'] ) ? $payload['widget_id'] : '';
		if ( '' === $widget_id ) {
			return false;
		}

		if ( array_key_exists( 'tag', $payload ) && is_string( $payload['tag'] ) && '' !== $payload['tag'] ) {
			if ( ! in_array( $payload['tag'], self::ALLOWED_TAGS, true ) ) {
				return false;
			}
		}

		$loaded = self::load_lossless( $post_id );
		if ( is_wp_error( $loaded ) ) {
			return false;
		}

		$updated = self::apply_widget_text_recursive( $loaded['elements'], $widget_id, $payload );
		if ( ! $updated ) {
			return false;
		}

		return true === self::save_lossless( $post_id, $loaded['elements'], $loaded['raw'] );
	}

	/**
	 * به‌روزرسانی اتمیک و یک‌باره چند ویجت کلاسیک/قالبی در یک تراکنش واحد (All-or-Nothing)
	 * با یک بار رمزگشایی Lossless، یک بار ذخیره _elementor_data و یک بار پاک‌سازی کش صفحه.
	 *
	 * @param array<int, array<string, mixed>> $items
	 */
	public static function update_widgets_batch( int $post_id, array $items ): bool {
		if ( empty( $items ) ) {
			return false;
		}

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				return false;
			}
			$wid = isset( $item['widget_id'] ) && is_string( $item['widget_id'] ) ? $item['widget_id'] : '';
			if ( '' === $wid ) {
				return false;
			}
			if ( array_key_exists( 'tag', $item ) && is_string( $item['tag'] ) && '' !== $item['tag'] ) {
				if ( ! in_array( $item['tag'], self::ALLOWED_TAGS, true ) ) {
					return false;
				}
			}
		}

		$loaded = self::load_lossless( $post_id );
		if ( is_wp_error( $loaded ) ) {
			return false;
		}

		foreach ( $items as $item ) {
			$wid = (string) $item['widget_id'];
			if ( ! self::apply_widget_text_recursive( $loaded['elements'], $wid, $item ) ) {
				return false; // All-or-Nothing: abort before writing to DB
			}
		}

		return true === self::save_lossless( $post_id, $loaded['elements'], $loaded['raw'] );
	}

	/**
	 * به‌روزرسانی ایمن لینک یک ویجت کلاسیک المنتور همراه با پاکسازی کش صفحه.
	 */
	public static function update_widget_link( int $post_id, array $payload ): bool {
		$widget_id = isset( $payload['widget_id'] ) && is_string( $payload['widget_id'] ) ? $payload['widget_id'] : '';
		if ( '' === $widget_id ) {
			return false;
		}

		$loaded = self::load_lossless( $post_id );
		if ( is_wp_error( $loaded ) ) {
			return false;
		}

		$updated = self::apply_widget_link_recursive( $loaded['elements'], $widget_id, $payload );
		if ( ! $updated ) {
			return false;
		}

		return true === self::save_lossless( $post_id, $loaded['elements'], $loaded['raw'] );
	}

	public static function has_dynamic_tag( object $settings, string $key ): bool {
		if ( ! isset( $settings->__dynamic__ ) ) {
			return false;
		}
		if ( is_object( $settings->__dynamic__ ) ) {
			return ! empty( $settings->__dynamic__->{$key} );
		}
		if ( is_array( $settings->__dynamic__ ) ) {
			return ! empty( $settings->__dynamic__[ $key ] );
		}
		return false;
	}

	/**
	 * تجزیه مسیر فیلدهای Repeater به فرمت "<repeater_key>[<index>].<sub_field>".
	 *
	 * @return array{repeater_key: string, index: int, sub_field: string}|null
	 */
	public static function parse_repeater_path( string $field ): ?array {
		if ( 1 !== preg_match( '/^([a-zA-Z0-9_]+)\[(\d+)\]\.([a-zA-Z0-9_]+)$/', trim( $field ), $m ) ) {
			return null;
		}
		return [
			'repeater_key' => $m[1],
			'index'        => (int) $m[2],
			'sub_field'    => $m[3],
		];
	}

	/**
	 * بررسی معتبر بودن نام فیلد (ساده یا مسیر Repeater) در اسکیمای ویجت.
	 */
	public static function is_valid_widget_field( string $widget_type, string $field ): bool {
		$schema = self::get_widget_schema( $widget_type );
		if ( null === $schema || '' === $field ) {
			return false;
		}
		if ( isset( $schema['fields'][ $field ] ) ) {
			return true;
		}
		$rep = self::parse_repeater_path( $field );
		if ( null !== $rep ) {
			return isset( $schema['repeaters'][ $rep['repeater_key'] ][ $rep['sub_field'] ] );
		}
		return false;
	}

	/**
	 * دریافت نوع پاک‌ساز ('text' | 'textarea' | 'kses_post') برای یک فیلد ساده یا Repeater.
	 */
	public static function get_field_sanitizer( string $widget_type, string $field ): string {
		$schema = self::get_widget_schema( $widget_type );
		if ( null === $schema ) {
			return 'kses_post';
		}
		if ( isset( $schema['fields'][ $field ] ) ) {
			return (string) $schema['fields'][ $field ];
		}
		$rep = self::parse_repeater_path( $field );
		if ( null !== $rep && isset( $schema['repeaters'][ $rep['repeater_key'] ][ $rep['sub_field'] ] ) ) {
			return (string) $schema['repeaters'][ $rep['repeater_key'] ][ $rep['sub_field'] ];
		}
		return 'kses_post';
	}

	/**
	 * بررسی اینکه آیا ویجت image از کپشن کتابخانه رسانه (attachment) استفاده می‌کند و قفل است یا خیر.
	 *
	 * @param array<string, mixed>|object $settings
	 */
	public static function is_image_caption_locked( $settings ): bool {
		if ( is_array( $settings ) ) {
			return 'attachment' === (string) ( $settings['caption_source'] ?? '' );
		}
		if ( is_object( $settings ) ) {
			return 'attachment' === (string) ( $settings->caption_source ?? '' );
		}
		return false;
	}

	public static function resolve_text_key( string $widget_type, string $requested_field ): string {
		$schema = self::get_widget_schema( $widget_type );
		if ( null === $schema ) {
			return '';
		}

		if ( '' !== $requested_field ) {
			if ( isset( $schema['fields'][ $requested_field ] ) ) {
				return $requested_field;
			}
			$rep = self::parse_repeater_path( $requested_field );
			if ( null !== $rep && isset( $schema['repeaters'][ $rep['repeater_key'] ][ $rep['sub_field'] ] ) ) {
				return $requested_field;
			}
			return '';
		}

		return (string) ( $schema['default_field'] ?? '' );
	}

	private static function find_widget_recursive( array $elements, string $widget_id, string $preferred_field ): ?array {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}

			if ( 'widget' === ( $el['elType'] ?? '' ) && $widget_id === ( $el['id'] ?? '' ) ) {
				$widget_type = (string) ( $el['widgetType'] ?? '' );
				$settings    = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];
				$dynamic     = isset( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ? $settings['__dynamic__'] : [];
				$link        = isset( $settings['link'] ) && is_array( $settings['link'] ) ? $settings['link'] : [];

				$base_link = [
					'link_url'         => (string) ( $link['url'] ?? '' ),
					'link_is_external' => (string) ( $link['is_external'] ?? '' ),
					'link_nofollow'    => (string) ( $link['nofollow'] ?? '' ),
					'is_dynamic_link'  => ! empty( $dynamic['link'] ),
				];

				$schema = self::get_widget_schema( $widget_type );
				if ( null === $schema ) {
					return null;
				}

				$field = self::resolve_text_key( $widget_type, $preferred_field );
				$rep   = '' !== $field ? self::parse_repeater_path( $field ) : null;

				// برای ویجت‌های فقط-Repeater در حالت read-only لینک/تگ بدون field مشخص، اجازه خواندن تگ را می‌دهیم.
				if ( '' === $field && '' === $preferred_field && ! empty( $schema['repeaters'] ) ) {
					$tag_key = (string) ( $schema['tag_key'] ?? '' );
					$tag     = '';
					if ( '' !== $tag_key ) {
						$raw_tag = $settings[ $tag_key ] ?? '';
						$tag     = is_string( $raw_tag ) && '' !== trim( $raw_tag ) ? $raw_tag : (string) ( $schema['default_tag'] ?? '' );
					}
					return array_merge(
						$base_link,
						[
							'widget_id'       => $widget_id,
							'widget_type'     => $widget_type,
							'field'           => '',
							'text'            => '',
							'tag'             => $tag,
							'is_dynamic_text' => false,
						]
					);
				}

				if ( '' === $field ) {
					return null;
				}

				$text_val    = '';
				$is_dyn_text = false;
				if ( null !== $rep ) {
					$rkey = $rep['repeater_key'];
					$idx  = $rep['index'];
					$sub  = $rep['sub_field'];
					if ( ! isset( $settings[ $rkey ] ) || ! is_array( $settings[ $rkey ] ) || ! isset( $settings[ $rkey ][ $idx ] ) || ! is_array( $settings[ $rkey ][ $idx ] ) ) {
						return null;
					}
					$item = $settings[ $rkey ][ $idx ];
					if ( isset( $item[ $sub ] ) && is_array( $item[ $sub ] ) && isset( $item[ $sub ]['$$type'] ) ) {
						return null;
					}
					$item_dyn    = isset( $item['__dynamic__'] ) && is_array( $item['__dynamic__'] ) ? $item['__dynamic__'] : [];
					$is_dyn_text = ! empty( $dynamic[ $rkey ] ) || ! empty( $item_dyn[ $sub ] );
					$text_val    = isset( $item[ $sub ] ) && is_scalar( $item[ $sub ] ) ? (string) $item[ $sub ] : '';
				} else {
					if ( isset( $settings[ $field ] ) && is_array( $settings[ $field ] ) && isset( $settings[ $field ]['$$type'] ) ) {
						return null;
					}
					$is_dyn_text = ! empty( $dynamic[ $field ] );
					$text_val    = isset( $settings[ $field ] ) && is_scalar( $settings[ $field ] ) ? (string) $settings[ $field ] : '';
				}

				$tag_key = (string) ( $schema['tag_key'] ?? '' );
				$tag     = '';
				if ( '' !== $tag_key ) {
					$raw_tag = $settings[ $tag_key ] ?? '';
					if ( is_array( $raw_tag ) && isset( $raw_tag['$$type'] ) ) {
						return null;
					}
					$tag = is_string( $raw_tag ) && '' !== trim( $raw_tag )
						? $raw_tag
						: (string) ( $schema['default_tag'] ?? '' );
				}

				return array_merge(
					$base_link,
					[
						'widget_id'         => $widget_id,
						'widget_type'       => $widget_type,
						'field'             => $field,
						'text'              => $text_val,
						'tag'               => $tag,
						'is_dynamic_text'   => $is_dyn_text,
						'is_caption_locked' => 'image' === $widget_type && self::is_image_caption_locked( $settings ),
					]
				);
			}

			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$found = self::find_widget_recursive( $el['elements'], $widget_id, $preferred_field );
				if ( null !== $found ) {
					return $found;
				}
			}
		}

		return null;
	}

	private static function apply_widget_text_recursive( array $elements, string $widget_id, array $payload ): bool {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}

			if ( 'widget' === ( $el->elType ?? '' ) && $widget_id === ( $el->id ?? '' ) ) {
				$widget_type = (string) ( $el->widgetType ?? '' );
				if ( ! isset( $el->settings ) || ! is_object( $el->settings ) ) {
					$el->settings = (object) [];
				}

				$schema   = self::get_widget_schema( $widget_type );
				if ( null === $schema ) {
					return false;
				}

				$req_field = (string) ( $payload['field'] ?? '' );
				$text_key  = self::resolve_text_key( $widget_type, $req_field );
				$has_text  = array_key_exists( 'text', $payload ) && is_string( $payload['text'] );
				$has_tag   = array_key_exists( 'tag', $payload ) && is_string( $payload['tag'] ) && '' !== $payload['tag'];

				if ( $has_text ) {
					if ( '' === $text_key ) {
						return false;
					}
					if ( 'image' === $widget_type && self::is_image_caption_locked( $el->settings ) ) {
						return false;
					}
					$rep = self::parse_repeater_path( $text_key );
					if ( null !== $rep ) {
						$rkey = $rep['repeater_key'];
						$idx  = $rep['index'];
						$sub  = $rep['sub_field'];
						if ( self::has_dynamic_tag( $el->settings, $rkey ) ) {
							return false;
						}
						if ( ! isset( $el->settings->{$rkey} ) || ! is_array( $el->settings->{$rkey} ) || ! isset( $el->settings->{$rkey}[ $idx ] ) || ! is_object( $el->settings->{$rkey}[ $idx ] ) ) {
							return false;
						}
						$item_obj = $el->settings->{$rkey}[ $idx ];
						if ( self::has_dynamic_tag( $item_obj, $sub ) ) {
							return false;
						}
						if ( isset( $item_obj->{$sub} ) && is_object( $item_obj->{$sub} ) && isset( $item_obj->{$sub}->{'$$type'} ) ) {
							return false;
						}
						$item_obj->{$sub} = $payload['text'];
					} else {
						if ( self::has_dynamic_tag( $el->settings, $text_key ) ) {
							return false;
						}
						if ( isset( $el->settings->{$text_key} ) && is_object( $el->settings->{$text_key} ) && isset( $el->settings->{$text_key}->{'$$type'} ) ) {
							return false;
						}
						$el->settings->{$text_key} = $payload['text'];
					}
				} elseif ( '' !== $req_field && '' === $text_key ) {
					return false;
				}

				if ( $has_tag ) {
					if ( ! in_array( $payload['tag'], self::ALLOWED_TAGS, true ) ) {
						return false;
					}
					$tag_key = (string) ( $schema['tag_key'] ?? '' );
					if ( '' === $tag_key ) {
						return false;
					}
					$el->settings->{$tag_key} = $payload['tag'];
				}

				return true;
			}

			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				if ( self::apply_widget_text_recursive( $el->elements, $widget_id, $payload ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private static function apply_widget_link_recursive( array $elements, string $widget_id, array $payload ): bool {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}

			if ( 'widget' === ( $el->elType ?? '' ) && $widget_id === ( $el->id ?? '' ) ) {
				$widget_type = (string) ( $el->widgetType ?? '' );
				$schema      = self::get_widget_schema( $widget_type );
				if ( null === $schema || empty( $schema['supports_link'] ) ) {
					return false;
				}

				if ( ! isset( $el->settings ) || ! is_object( $el->settings ) ) {
					$el->settings = (object) [];
				}

				if ( self::has_dynamic_tag( $el->settings, 'link' ) ) {
					return false;
				}

				if ( ! isset( $el->settings->link ) || ! is_object( $el->settings->link ) ) {
					$el->settings->link = (object) [];
				}

				$el->settings->link->url         = (string) ( $payload['url'] ?? '' );
				$el->settings->link->is_external = (string) ( $payload['is_external'] ?? '' );
				$el->settings->link->nofollow    = (string) ( $payload['nofollow'] ?? '' );

				return true;
			}

			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				if ( self::apply_widget_link_recursive( $el->elements, $widget_id, $payload ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
