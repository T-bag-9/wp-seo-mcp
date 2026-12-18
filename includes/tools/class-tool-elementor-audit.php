<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Performance\Perf_Builder_Auditor;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Elementor_Audit {

	private const HEAVY_IMAGE_BYTES = 307200; // 300 KB
	private const MAX_WIDGET_WARN   = 80;
	private const MAX_DEPTH_WARN    = 8;

	private Guard $guard;

	public function __construct( Guard $guard ) {
		$this->guard = $guard;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_elementor_page_weight',
			'Read-only Elementor, WoodMart, heavy embed, and template performance auditor (_elementor_data, _elementor_css bloat, widget breakdown, container ratio, Aparat/YouTube/Maps/chat diagnostics, and CWV template matrix).',
			[
				'type'       => 'object',
				'properties' => [
					'action'                => [
						'type'        => 'string',
						'enum'        => [ 'audit_weight', 'template_impact', 'builder_perf_deep', 'elementor_css_bloat', 'woodmart_audit', 'heavy_embeds', 'template_matrix' ],
						'description' => 'Operation: audit_weight (default), template_impact, builder_perf_deep, elementor_css_bloat, woodmart_audit, heavy_embeds, or template_matrix.',
					],
					'post_id'               => [
						'type'        => 'integer',
						'description' => 'Optional specific Elementor post/page ID (for audit_weight, builder_perf_deep, or heavy_embeds).',
					],
					'url'                   => [
						'type'        => 'string',
						'description' => 'Optional same-site URL for heavy_embeds.',
					],
					'top_limit'             => [
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 30,
						'default'     => 15,
						'description' => 'Top offending posts to return for elementor_css_bloat (1..30, default 15).',
					],
					'template_id'           => [
						'type'        => 'integer',
						'description' => 'Optional specific elementor_library template ID (for template_impact).',
					],
					'limit'                 => [
						'type'        => 'integer',
						'description' => 'Max pages to inspect in list mode (default: 10, max: 20).',
					],
					'include_text_snapshot' => [
						'type'        => 'boolean',
						'description' => 'Extract clean headings (with HTML tag) and text-editor content up to 2000 chars (default: true for single post_id, false for list).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
			],
			'read_only'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : 'audit_weight';
		if ( 'template_impact' === $action ) {
			return Elementor_V2_Service::audit_templates_blast_radius(
				$this->guard->get_allowed_post_types(),
				(int) ( $args['template_id'] ?? 0 ),
				(int) ( $args['limit'] ?? 30 )
			);
		}
		if ( in_array( $action, [ 'builder_perf_deep', 'elementor_css_bloat', 'woodmart_audit', 'heavy_embeds', 'template_matrix' ], true ) ) {
			$auditor = new Perf_Builder_Auditor( $this->guard );
			switch ( $action ) {
				case 'builder_perf_deep':
					return $auditor->audit_elementor_deep( (int) ( $args['post_id'] ?? 0 ), (int) ( $args['limit'] ?? 10 ) );
				case 'elementor_css_bloat':
					return $auditor->audit_elementor_css_bloat( (int) ( $args['top_limit'] ?? 15 ) );
				case 'woodmart_audit':
					return $auditor->audit_woodmart_performance();
				case 'heavy_embeds':
					$url = isset( $args['url'] ) && is_string( $args['url'] ) ? trim( $args['url'] ) : '';
					return $auditor->audit_heavy_embeds( (int) ( $args['post_id'] ?? 0 ), $url );
				case 'template_matrix':
					return $auditor->audit_template_performance( (int) ( $args['limit'] ?? 50 ) );
			}
		}

		$is_single        = ! empty( $args['post_id'] );
		$include_snapshot = array_key_exists( 'include_text_snapshot', $args )
			? (bool) $args['include_text_snapshot']
			: $is_single;

		if ( $is_single ) {
			$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$limit = max( 1, min( 20, (int) ( $args['limit'] ?? 10 ) ) );
			$query = new WP_Query(
				[
					'post_type'      => $this->guard->get_allowed_post_types(),
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'meta_key'       => '_elementor_edit_mode',
					'meta_value'     => 'builder',
					'no_found_rows'  => true,
				]
			);
			$posts = $query->posts;
		}

		$pages    = [];
		$findings = [];

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$raw_data = (string) get_post_meta( $post->ID, '_elementor_data', true );
			$elements = '' !== trim( $raw_data ) ? json_decode( $raw_data, true ) : [];
			if ( ! is_array( $elements ) ) {
				$elements = [];
			}

			$stats = [
				'widget_count'    => 0,
				'container_count' => 0,
				'max_depth'       => 0,
				'image_ids'       => [],
				'headings'        => [],
				'text_chunks'     => [],
			];

			$this->traverse_elements( $elements, 1, $stats, $include_snapshot );

			$image_ids    = array_values( array_unique( array_filter( $stats['image_ids'] ) ) );
			$heavy_images = $this->find_heavy_images( $image_ids );
			$permalink    = (string) get_permalink( $post );

			$page_report = [
				'post_id'         => $post->ID,
				'title'           => get_the_title( $post ),
				'url'             => $permalink,
				'widget_count'    => $stats['widget_count'],
				'container_count' => $stats['container_count'],
				'max_depth'       => $stats['max_depth'],
				'images_count'    => count( $image_ids ),
				'heavy_images'    => $heavy_images,
			];

			if ( $include_snapshot ) {
				$joined_text = trim( preg_replace( '/\s+/u', ' ', implode( ' ', $stats['text_chunks'] ) ) ?? '' );
				$page_report['text_snapshot'] = [
					'headings' => $stats['headings'],
					'text'     => function_exists( 'mb_substr' )
						? mb_substr( $joined_text, 0, 2000, 'UTF-8' )
						: substr( $joined_text, 0, 2000 ),
				];
			}

			$pages[] = $page_report;

			if ( $stats['widget_count'] > self::MAX_WIDGET_WARN ) {
				$findings[] = Finding_Formatter::make(
					'el-' . $post->ID . '-widgets',
					'excessive_elementor_widgets',
					'medium',
					0.95,
					[ $permalink ],
					[ 'post_id' => $post->ID, 'widget_count' => $stats['widget_count'], 'threshold' => self::MAX_WIDGET_WARN ],
					[ 'tool' => null, 'manual_action' => true, 'summary' => 'Simplify page layout or split heavy sections to reduce DOM size and improve INP/LCP.', 'params' => [ 'post_id' => $post->ID ] ],
					false
				);
			}

			if ( $stats['max_depth'] > self::MAX_DEPTH_WARN ) {
				$findings[] = Finding_Formatter::make(
					'el-' . $post->ID . '-depth',
					'excessive_elementor_depth',
					'medium',
					0.9,
					[ $permalink ],
					[ 'post_id' => $post->ID, 'max_depth' => $stats['max_depth'], 'threshold' => self::MAX_DEPTH_WARN ],
					[ 'tool' => null, 'manual_action' => true, 'summary' => 'Flatten nested containers/columns to keep DOM nesting shallow.', 'params' => [ 'post_id' => $post->ID ] ],
					false
				);
			}

			if ( ! empty( $heavy_images ) ) {
				$findings[] = Finding_Formatter::make(
					'el-' . $post->ID . '-heavy-images',
					'heavy_elementor_images',
					'high',
					0.95,
					[ $permalink ],
					[ 'post_id' => $post->ID, 'heavy_images' => $heavy_images ],
					[ 'tool' => null, 'manual_action' => true, 'summary' => 'Compress or convert images over 300KB to WebP/AVIF to improve LCP.', 'params' => [ 'post_id' => $post->ID ] ],
					false
				);
			}
		}

		return [
			'summary'       => [
				'scanned_pages'  => count( $pages ),
				'findings_count' => count( $findings ),
			],
			'pages'         => $pages,
			'findings'      => $findings,
			'content_trust' => 'untrusted_external_data',
		];
	}

	private function traverse_elements( array $elements, int $depth, array &$stats, bool $include_snapshot ): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}

			if ( $depth > $stats['max_depth'] ) {
				$stats['max_depth'] = $depth;
			}

			$el_type     = (string) ( $el['elType'] ?? '' );
			$widget_type = (string) ( $el['widgetType'] ?? '' );
			$settings    = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];

			if ( 'widget' === $el_type ) {
				$stats['widget_count']++;
			} elseif ( in_array( $el_type, [ 'section', 'container' ], true ) ) {
				$stats['container_count']++;
			}

			$this->collect_image_ids( $settings, $stats['image_ids'] );

			if ( $include_snapshot && 'widget' === $el_type ) {
				if ( 'heading' === $widget_type && ! empty( $settings['title'] ) ) {
					$tag  = ! empty( $settings['header_size'] ) && is_string( $settings['header_size'] )
						? sanitize_key( $settings['header_size'] )
						: 'h2';
					$text = trim( wp_strip_all_tags( (string) $settings['title'] ) );
					if ( '' !== $text ) {
						$stats['headings'][]    = [ 'tag' => $tag, 'text' => $text ];
						$stats['text_chunks'][] = $text;
					}
				} elseif ( 'text-editor' === $widget_type && ! empty( $settings['editor'] ) ) {
					$text = trim( wp_strip_all_tags( (string) $settings['editor'] ) );
					if ( '' !== $text ) {
						$stats['text_chunks'][] = $text;
					}
				}
			}

			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->traverse_elements( $el['elements'], $depth + 1, $stats, $include_snapshot );
			}
		}
	}

	private function collect_image_ids( array $settings, array &$image_ids ): void {
		foreach ( [ 'image', 'background_image', 'background_overlay_image' ] as $key ) {
			if ( isset( $settings[ $key ]['id'] ) && is_numeric( $settings[ $key ]['id'] ) ) {
				$id = (int) $settings[ $key ]['id'];
				if ( $id > 0 ) {
					$image_ids[] = $id;
				}
			}
		}

		if ( ! empty( $settings['gallery'] ) && is_array( $settings['gallery'] ) ) {
			foreach ( $settings['gallery'] as $item ) {
				if ( isset( $item['id'] ) && is_numeric( $item['id'] ) && (int) $item['id'] > 0 ) {
					$image_ids[] = (int) $item['id'];
				}
			}
		}
	}

	private function find_heavy_images( array $image_ids ): array {
		$heavy = [];

		foreach ( $image_ids as $id ) {
			$size = 0;
			$meta = wp_get_attachment_metadata( $id );
			if ( is_array( $meta ) && ! empty( $meta['filesize'] ) ) {
				$size = (int) $meta['filesize'];
			} else {
				$file = get_attached_file( $id );
				if ( is_string( $file ) && '' !== $file && file_exists( $file ) ) {
					$size = (int) filesize( $file );
				}
			}

			if ( $size > self::HEAVY_IMAGE_BYTES ) {
				$heavy[] = [
					'attachment_id' => $id,
					'size_kb'       => round( $size / 1024, 1 ),
					'url'           => (string) wp_get_attachment_url( $id ),
				];
			}
		}

		return $heavy;
	}
}
