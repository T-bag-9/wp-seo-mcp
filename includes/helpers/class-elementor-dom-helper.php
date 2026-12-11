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

	public static function resolve_text_key( string $widget_type, string $requested_field ): string {
		switch ( $widget_type ) {
			case 'heading':
				return 'title';
			case 'text-editor':
				return 'editor';
			case 'button':
				return 'text';
			case 'icon-box':
			case 'image-box':
				return 'description_text' === $requested_field ? 'description_text' : 'title_text';
			default:
				return '';
		}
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

				switch ( $widget_type ) {
					case 'heading':
						if ( isset( $settings['title']['$$type'] ) ) {
							return null;
						}
						return array_merge(
							$base_link,
							[
								'widget_id'       => $widget_id,
								'widget_type'     => $widget_type,
								'field'           => 'title',
								'text'            => (string) ( $settings['title'] ?? '' ),
								'tag'             => ! empty( $settings['header_size'] ) ? (string) $settings['header_size'] : 'h2',
								'is_dynamic_text' => ! empty( $dynamic['title'] ),
							]
						);

					case 'text-editor':
						if ( isset( $settings['editor']['$$type'] ) ) {
							return null;
						}
						return array_merge(
							$base_link,
							[
								'widget_id'       => $widget_id,
								'widget_type'     => $widget_type,
								'field'           => 'editor',
								'text'            => (string) ( $settings['editor'] ?? '' ),
								'tag'             => '',
								'is_dynamic_text' => ! empty( $dynamic['editor'] ),
							]
						);

					case 'button':
						if ( isset( $settings['text']['$$type'] ) ) {
							return null;
						}
						return array_merge(
							$base_link,
							[
								'widget_id'       => $widget_id,
								'widget_type'     => $widget_type,
								'field'           => 'text',
								'text'            => (string) ( $settings['text'] ?? '' ),
								'tag'             => '',
								'is_dynamic_text' => ! empty( $dynamic['text'] ),
							]
						);

					case 'icon-box':
					case 'image-box':
						$field = 'description_text' === $preferred_field ? 'description_text' : 'title_text';
						return array_merge(
							$base_link,
							[
								'widget_id'       => $widget_id,
								'widget_type'     => $widget_type,
								'field'           => $field,
								'text'            => (string) ( $settings[ $field ] ?? '' ),
								'tag'             => ! empty( $settings['title_size'] ) ? (string) $settings['title_size'] : 'h3',
								'is_dynamic_text' => ! empty( $dynamic[ $field ] ),
							]
						);

					default:
						return null;
				}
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

				$text_key = self::resolve_text_key( $widget_type, (string) ( $payload['field'] ?? '' ) );
				if ( '' === $text_key ) {
					return false;
				}

				if ( array_key_exists( 'text', $payload ) && is_string( $payload['text'] ) ) {
					if ( self::has_dynamic_tag( $el->settings, $text_key ) ) {
						return false;
					}
					if ( isset( $el->settings->{$text_key} ) && is_object( $el->settings->{$text_key} ) && isset( $el->settings->{$text_key}->{'$$type'} ) ) {
						return false;
					}
					$el->settings->{$text_key} = $payload['text'];
				}

				if ( array_key_exists( 'tag', $payload ) && is_string( $payload['tag'] ) && '' !== $payload['tag'] ) {
					if ( ! in_array( $payload['tag'], self::ALLOWED_TAGS, true ) ) {
						return false;
					}
					if ( 'heading' === $widget_type ) {
						$el->settings->header_size = $payload['tag'];
					} elseif ( in_array( $widget_type, [ 'icon-box', 'image-box' ], true ) ) {
						$el->settings->title_size = $payload['tag'];
					}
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
				if ( ! in_array( $widget_type, [ 'button', 'heading', 'icon-box', 'image-box' ], true ) ) {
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
