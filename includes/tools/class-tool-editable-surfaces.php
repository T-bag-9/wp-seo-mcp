<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Integrations\Classic_HTML_Service;
use WP_SEO_MCP\Integrations\Gutenberg_Service;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Editable_Surfaces {

	private const ALL_SECTIONS = [
		'core',
		'content',
		'seo_meta',
		'media',
		'schema',
		'custom_meta',
	];

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;

	public function __construct( Guard $guard, SEO_Adapter_Interface $adapter ) {
		$this->guard   = $guard;
		$this->adapter = $adapter;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'inspect_editable_surfaces',
			'Discover all editable text surfaces on a WordPress post/page (core title/excerpt, active page builder or block/HTML slots, SEO metadata, media metadata, schema overrides/patches, and allowlisted custom meta) with the exact MCP tool name for each surface.',
			[
				'type'       => 'object',
				'required'   => [ 'post_id' ],
				'properties' => [
					'post_id'           => [
						'type'        => 'integer',
						'description' => 'Target WordPress post or page ID.',
					],
					'include'           => [
						'type'        => 'array',
						'items'       => [
							'type' => 'string',
							'enum' => self::ALL_SECTIONS,
						],
						'description' => 'Optional subset of sections to include (defaults to all: core, content, seo_meta, media, schema, custom_meta).',
					],
					'max_content_slots' => [
						'type'        => 'integer',
						'default'     => 50,
						'description' => 'Maximum number of content slots (widgets/blocks/HTML nodes) to return (10..150, default 50).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			],
			'read_only'
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function handle( array $args ) {
		$scope = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$post_id = (int) ( $args['post_id'] ?? 0 );
		$post    = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$include = self::ALL_SECTIONS;
		if ( isset( $args['include'] ) && is_array( $args['include'] ) && ! empty( $args['include'] ) ) {
			$filtered = [];
			foreach ( $args['include'] as $sec ) {
				$clean = sanitize_key( (string) $sec );
				if ( in_array( $clean, self::ALL_SECTIONS, true ) && ! in_array( $clean, $filtered, true ) ) {
					$filtered[] = $clean;
				}
			}
			if ( ! empty( $filtered ) ) {
				$include = $filtered;
			}
		}

		$max_slots = isset( $args['max_content_slots'] ) ? (int) $args['max_content_slots'] : 50;
		$max_slots = max( 10, min( 150, $max_slots ) );

		$editor_info = $this->detect_editor_mode( $post );

		$out = [
			'post_id'                  => $post->ID,
			'post_type'                => (string) $post->post_type,
			'post_status'              => (string) $post->post_status,
			'editor_mode'              => $editor_info['editor_mode'],
			'recommended_content_tool' => $editor_info['recommended_content_tool'],
		];

		foreach ( $include as $section ) {
			switch ( $section ) {
				case 'core':
					$out['core'] = [
						'tool'         => 'edit_post_core_text',
						'post_title'   => (string) $post->post_title,
						'post_excerpt' => (string) $post->post_excerpt,
						'content_hash' => hash(
							'sha256',
							(string) wp_json_encode(
								[
									'post_title'   => (string) $post->post_title,
									'post_excerpt' => (string) $post->post_excerpt,
								],
								JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
							)
						),
					];
					break;

				case 'content':
					$out['content'] = $this->collect_content_surface( $post, $editor_info, $max_slots );
					break;

				case 'seo_meta':
					$out['seo_meta'] = [
						'tool'          => 'update_seo_metadata',
						'provider'      => $this->adapter->get_provider_name(),
						'title'         => $this->adapter->get_field( $post->ID, 'title' ),
						'description'   => $this->adapter->get_field( $post->ID, 'description' ),
						'focus_keyword' => $this->adapter->get_field( $post->ID, 'focus_keyword' ),
						'canonical'     => $this->adapter->get_field( $post->ID, 'canonical' ),
					];
					break;

				case 'media':
					$out['media'] = $this->collect_media_surface( $post->ID );
					break;

				case 'schema':
					$overrides = Schema_Runtime::get_overrides( $post->ID );
					$entities  = [];
					foreach ( (array) ( $overrides['entities'] ?? [] ) as $ek => $ent ) {
						$entities[] = [
							'entity_key' => (string) $ek,
							'@type'      => is_array( $ent ) ? (string) ( $ent['@type'] ?? '' ) : '',
						];
					}
					$out['schema'] = [
						'tool'                 => 'manage_schema_graph',
						'provider_schema_keys' => $this->adapter->get_post_schema_keys( $post->ID ),
						'override_entities'    => $entities,
						'text_patches'         => array_keys( (array) ( $overrides['text_patches'] ?? [] ) ),
					];
					break;

				case 'custom_meta':
					$out['custom_meta'] = $this->collect_custom_meta_surface( $post->ID );
					break;
			}
		}

		$out['translation_twins'] = $this->detect_translation_twins( $post->ID, (string) $post->post_type );
		$out['content_trust']     = 'untrusted_external_data';
		return $out;
	}

	/**
	 * Detect Polylang / WPML translation twin posts for multilingual parity awareness.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function detect_translation_twins( int $post_id, string $post_type = 'post' ): array {
		$twins = [];

		if ( function_exists( 'pll_get_post_translations' ) ) {
			$map = pll_get_post_translations( $post_id );
			if ( is_array( $map ) ) {
				foreach ( $map as $lang => $tid ) {
					$tid = (int) $tid;
					if ( $tid > 0 && $tid !== $post_id ) {
						$twins[] = [
							'provider' => 'polylang',
							'lang'     => (string) $lang,
							'post_id'  => $tid,
							'title'    => (string) get_the_title( $tid ),
						];
					}
				}
			}
			return $twins;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$trid = apply_filters( 'wpml_element_trid', null, $post_id, 'post_' . $post_type );
			if ( $trid ) {
				$translations = apply_filters( 'wpml_get_element_translations', null, $trid, 'post_' . $post_type );
				if ( is_array( $translations ) ) {
					foreach ( $translations as $lang => $obj ) {
						$tid = is_object( $obj ) ? (int) ( $obj->element_id ?? 0 ) : ( is_array( $obj ) ? (int) ( $obj['element_id'] ?? 0 ) : 0 );
						if ( $tid > 0 && $tid !== $post_id ) {
							$twins[] = [
								'provider' => 'wpml',
								'lang'     => (string) $lang,
								'post_id'  => $tid,
								'title'    => (string) get_the_title( $tid ),
							];
						}
					}
				}
			}
		}

		return $twins;
	}

	/**
	 * @return array{editor_mode: string, recommended_content_tool: string}
	 */
	private function detect_editor_mode( WP_Post $post ): array {
		if ( Elementor_DOM_Helper::is_elementor_post( $post->ID ) ) {
			return [
				'editor_mode'              => 'elementor',
				'recommended_content_tool' => 'edit_elementor_text',
			];
		}

		$raw = (string) $post->post_content;
		$is_gb = function_exists( 'has_blocks' )
			? has_blocks( $raw )
			: ( false !== strpos( $raw, '<!-- wp:' ) );
		if ( $is_gb ) {
			return [
				'editor_mode'              => 'gutenberg',
				'recommended_content_tool' => 'edit_gutenberg_blocks',
			];
		}

		if ( '' !== trim( $raw ) ) {
			return [
				'editor_mode'              => 'classic_html',
				'recommended_content_tool' => 'edit_classic_html_text',
			];
		}

		return [
			'editor_mode'              => 'empty',
			'recommended_content_tool' => '',
		];
	}

	/**
	 * @param array{editor_mode: string, recommended_content_tool: string} $editor_info
	 * @return array<string, mixed>
	 */
	private function collect_content_surface( WP_Post $post, array $editor_info, int $max_slots ): array {
		$mode  = $editor_info['editor_mode'];
		$tool  = $editor_info['recommended_content_tool'];
		$slots = [];

		if ( 'elementor' === $mode ) {
			$loaded = Elementor_DOM_Helper::load_lossless( $post->ID );
			if ( ! is_wp_error( $loaded ) && is_array( $loaded['elements'] ?? null ) ) {
				$this->collect_elementor_slots( $loaded['elements'], $slots );
			}
		} elseif ( 'gutenberg' === $mode ) {
			$listed = Gutenberg_Service::list_blocks( $post->ID );
			if ( ! is_wp_error( $listed ) && is_array( $listed['blocks'] ?? null ) ) {
				$slots = $listed['blocks'];
			}
		} elseif ( 'classic_html' === $mode ) {
			$listed = Classic_HTML_Service::list_nodes( $post->ID );
			if ( ! is_wp_error( $listed ) && is_array( $listed['nodes'] ?? null ) ) {
				$slots = $listed['nodes'];
			}
		}

		$total    = count( $slots );
		$editable = 0;
		foreach ( $slots as $s ) {
			if ( is_array( $s ) && ! empty( $s['editable'] ) ) {
				$editable++;
			}
		}

		return [
			'tool'           => $tool,
			'editor_mode'    => $mode,
			'total_slots'    => $total,
			'editable_slots' => $editable,
			'truncated'      => $total > $max_slots,
			'slots'          => array_slice( $slots, 0, $max_slots ),
		];
	}

	/**
	 * @param array<int, mixed> $elements
	 * @param array<int, array<string, mixed>> $out
	 */
	private function collect_elementor_slots( array $elements, array &$out ): void {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}
			if ( 'widget' === (string) ( $el->elType ?? '' ) ) {
				$w_type = (string) ( $el->widgetType ?? '' );
				$schema = Elementor_DOM_Helper::get_widget_schema( $w_type );
				if ( null !== $schema ) {
					$settings = isset( $el->settings ) && is_object( $el->settings ) ? $el->settings : new \stdClass();
					$fields   = [];
					$editable = false;

					foreach ( (array) ( $schema['fields'] ?? [] ) as $fk => $f_type ) {
						$locked = Elementor_DOM_Helper::has_dynamic_tag( $settings, (string) $fk );
						if ( 'image' === $w_type && 'caption' === $fk && Elementor_DOM_Helper::is_image_caption_locked( $settings ) ) {
							$locked = true;
						}
						if ( ! $locked ) {
							$editable = true;
						}
						$fields[ (string) $fk ] = [
							'editable' => ! $locked,
							'preview'  => self::truncate_preview( wp_strip_all_tags( (string) ( $settings->{$fk} ?? '' ) ), 120 ),
						];
					}

					foreach ( (array) ( $schema['repeaters'] ?? [] ) as $rep_key => $rep_cfg ) {
						$items = isset( $settings->{$rep_key} ) && is_array( $settings->{$rep_key} ) ? $settings->{$rep_key} : [];
						foreach ( $items as $idx => $item ) {
							if ( ! is_object( $item ) ) {
								continue;
							}
							foreach ( (array) ( $rep_cfg['fields'] ?? [] ) as $sub_key => $sub_type ) {
								$path   = "{$rep_key}[{$idx}].{$sub_key}";
								$locked = Elementor_DOM_Helper::has_dynamic_tag( $settings, (string) $rep_key )
									|| Elementor_DOM_Helper::has_dynamic_tag( $item, (string) $sub_key );
								if ( ! $locked ) {
									$editable = true;
								}
								$fields[ $path ] = [
									'editable' => ! $locked,
									'preview'  => self::truncate_preview( wp_strip_all_tags( (string) ( $item->{$sub_key} ?? '' ) ), 120 ),
								];
							}
						}
					}

					$out[] = [
						'widget_id'   => (string) ( $el->id ?? '' ),
						'widget_type' => $w_type,
						'editable'    => $editable,
						'fields'      => $fields,
					];
				}
			}

			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				$this->collect_elementor_slots( $el->elements, $out );
			}
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function collect_media_surface( int $post_id ): array {
		$seen        = [];
		$items       = [];
		$featured_id = function_exists( 'get_post_thumbnail_id' ) ? (int) get_post_thumbnail_id( $post_id ) : 0;

		if ( $featured_id > 0 ) {
			$seen[ $featured_id ] = true;
			$feat_post            = get_post( $featured_id );
			if ( $feat_post instanceof WP_Post && 'attachment' === $feat_post->post_type ) {
				$items[] = $this->format_media_item( $feat_post, true );
			}
		}

		$query = new WP_Query(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'post_status'    => 'inherit',
				'post_parent'    => $post_id,
				'posts_per_page' => 50,
			]
		);

		foreach ( (array) $query->posts as $att ) {
			if ( ! $att instanceof WP_Post || isset( $seen[ $att->ID ] ) ) {
				continue;
			}
			$seen[ $att->ID ] = true;
			$items[]          = $this->format_media_item( $att, false );
		}

		return [
			'tool'  => 'update_media_alt',
			'count' => count( $items ),
			'items' => $items,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function format_media_item( WP_Post $att, bool $is_featured ): array {
		$alt = (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true );
		return [
			'attachment_id' => $att->ID,
			'is_featured'   => $is_featured,
			'alt_text'      => $alt,
			'title'         => (string) $att->post_title,
			'caption'       => (string) $att->post_excerpt,
			'description'   => (string) $att->post_content,
			'missing_alt'   => '' === trim( $alt ),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function collect_custom_meta_surface( int $post_id ): array {
		$allowlist = Tool_Site_Meta_Text::get_allowed_custom_meta_keys();
		$fields    = [];

		foreach ( $allowlist as $meta_key ) {
			$raw         = get_post_meta( $post_id, $meta_key, true );
			$is_non_scal = is_array( $raw ) || is_object( $raw ) || ( is_string( $raw ) && function_exists( 'is_serialized' ) && is_serialized( $raw ) );
			$fields[]    = [
				'meta_key'    => $meta_key,
				'editable'    => ! $is_non_scal,
				'lock_reason' => $is_non_scal ? 'non_scalar_value' : '',
				'value'       => $is_non_scal ? null : (string) $raw,
			];
		}

		return [
			'tool'                 => 'edit_site_and_meta_text',
			'allowlist_configured' => ! empty( $allowlist ),
			'fields'               => $fields,
		];
	}

	private static function truncate_preview( string $text, int $limit ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}
}
