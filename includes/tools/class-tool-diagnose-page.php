<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Diagnose_Page {

	private SEO_Adapter_Interface $adapter;
	private Guard $guard;
	private ?Content_Indexer $indexer;
	private ?GSC_Store $gsc_store;

	public function __construct(
		SEO_Adapter_Interface $adapter,
		Guard $guard,
		?Content_Indexer $indexer = null,
		?GSC_Store $gsc_store = null
	) {
		$this->adapter   = $adapter;
		$this->guard     = $guard;
		$this->indexer   = $indexer;
		$this->gsc_store = $gsc_store;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'diagnose_page',
			'Single-shot, token-efficient SEO X-ray for one post/page (action=diagnose), Pre-Flight SEO Impact Dry-Run before risky changes (action=preflight_impact), Pre-Publish Cannibalization Gate for draft topics (action=pre_publish_check), or Composite Mission Plan generating an ordered Detect -> Simulate -> Execute -> Verify workflow in 1 call (action=mission_plan).',
			[
				'type'       => 'object',
				'properties' => [
					'action'          => [
						'type'        => 'string',
						'enum'        => [ 'diagnose', 'preflight_impact', 'pre_publish_check', 'mission_plan' ],
						'description' => 'Operation mode (defaults to diagnose for full page X-ray).',
						'default'     => 'diagnose',
					],
					'mission'         => [
						'type'        => 'string',
						'enum'        => [ 'auto', 'page_optimization', 'decay_recovery', 'orphan_rescue', 'pre_publish_review' ],
						'description' => 'Optional mission focus for action=mission_plan (default: auto).',
					],
					'post_id'         => [
						'type'        => 'integer',
						'description' => 'WordPress post or page ID (required for diagnose; optional if url is given for preflight_impact).',
						'minimum'     => 1,
					],
					'url'             => [
						'type'        => 'string',
						'description' => 'Same-site URL or path (optional for preflight_impact).',
					],
					'proposed_change' => [
						'type'        => 'string',
						'enum'        => [ 'generic', 'redirect', 'noindex', 'canonical', 'delete' ],
						'description' => 'Change type being simulated in preflight_impact.',
					],
					'title'           => [
						'type'        => 'string',
						'description' => 'Candidate article/page title for pre_publish_check.',
					],
					'focus_keyword'   => [
						'type'        => 'string',
						'description' => 'Target focus keyword for pre_publish_check.',
					],
					'headings'        => [
						'type'        => 'array',
						'description' => 'Optional planned headings (H2/H3) for pre_publish_check.',
						'items'       => [ 'type' => 'string' ],
					],
					'include'         => [
						'type'        => 'array',
						'description' => 'Sections to include in diagnose mode. Defaults to all: meta, content_dom, schema, links, gsc.',
						'items'       => [
							'type' => 'string',
							'enum' => [ 'meta', 'content_dom', 'schema', 'links', 'gsc' ],
						],
					],
					'compact'         => [
						'type'        => 'boolean',
						'description' => 'When true (default), omits verbose arrays and returns only actionable issues and concise metrics.',
						'default'     => true,
					],
				],
			],
			[ $this, 'handle' ],
			[
				'title'           => 'Diagnose Page (Single-Shot X-Ray)',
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
		$scope_check = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : 'diagnose';
		if ( 'preflight_impact' === $action ) {
			$pid = (int) ( $args['post_id'] ?? 0 );
			$url = isset( $args['url'] ) && is_string( $args['url'] ) ? trim( $args['url'] ) : '';
			if ( $pid <= 0 && '' === $url ) {
				return new WP_Error( 'mcp_missing_target', 'Provide post_id or url for preflight_impact.' );
			}
			if ( $pid > 0 ) {
				$post = $this->guard->validate_post_access( $pid, false );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
			} elseif ( ! $this->guard->is_same_site_url( $url ) && 0 !== strpos( $url, '/' ) ) {
				return new WP_Error( 'mcp_external_url_blocked', 'Only same-site URLs or paths are allowed.' );
			}
			$preflight = new Preflight_Analyzer( $this->adapter, $this->guard, $this->indexer, $this->gsc_store );
			$impact    = $preflight->analyze_url_impact( $pid, $url, (string) ( $args['proposed_change'] ?? 'generic' ) );
			$impact['action']        = 'preflight_impact';
			$impact['content_trust'] = 'untrusted_external_data';
			return $impact;
		}

		if ( 'pre_publish_check' === $action ) {
			$title = isset( $args['title'] ) && is_string( $args['title'] ) ? trim( $args['title'] ) : '';
			$fk    = isset( $args['focus_keyword'] ) && is_string( $args['focus_keyword'] ) ? trim( $args['focus_keyword'] ) : '';
			if ( '' === $title && '' === $fk ) {
				return new WP_Error( 'mcp_missing_topic', 'Provide title or focus_keyword for pre_publish_check.' );
			}
			$headings  = isset( $args['headings'] ) && is_array( $args['headings'] ) ? array_map( 'strval', $args['headings'] ) : [];
			$excl_id   = (int) ( $args['post_id'] ?? 0 );
			$preflight = new Preflight_Analyzer( $this->adapter, $this->guard, $this->indexer, $this->gsc_store );
			$res       = $preflight->check_cannibalization_before_publish( $title, $fk, $headings, $excl_id );
			$res['action']        = 'pre_publish_check';
			$res['content_trust'] = 'untrusted_external_data';
			return $res;
		}

		if ( 'mission_plan' === $action ) {
			return $this->handle_mission_plan( $args );
		}

		$post_id = (int) ( $args['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return new WP_Error( 'mcp_invalid_post_id', 'A valid positive post_id is required.' );
		}

		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$valid_sections = [ 'meta', 'content_dom', 'schema', 'links', 'gsc' ];
		$include        = $valid_sections;
		if ( isset( $args['include'] ) && is_array( $args['include'] ) && ! empty( $args['include'] ) ) {
			$filtered = array_values( array_intersect( $valid_sections, array_map( 'strval', $args['include'] ) ) );
			if ( ! empty( $filtered ) ) {
				$include = $filtered;
			}
		}

		$compact      = array_key_exists( 'compact', $args ) ? (bool) $args['compact'] : true;
		$permalink    = (string) get_permalink( $post->ID );
		$url_path     = Path_Normalizer::normalize_path( $permalink );
		$is_elementor = Elementor_DOM_Helper::is_elementor_post( $post->ID );

		$issues = [];
		$result = [
			'post' => [
				'id'           => $post->ID,
				'title'        => (string) $post->post_title,
				'post_type'    => (string) $post->post_type,
				'status'       => (string) $post->post_status,
				'url'          => $permalink,
				'path'         => $url_path,
				'seo_adapter'  => $this->adapter->get_provider_name(),
				'is_elementor' => $is_elementor,
			],
		];

		if ( in_array( 'meta', $include, true ) ) {
			$result['meta'] = $this->collect_meta_section( $post->ID, $permalink, $issues, $compact );
		}

		$dom_data = null;
		if ( in_array( 'content_dom', $include, true ) || in_array( 'links', $include, true ) ) {
			$dom_data = $this->extract_content_data( $post, $is_elementor, $compact );
		}

		if ( in_array( 'content_dom', $include, true ) && is_array( $dom_data ) ) {
			$result['content_dom'] = $this->format_dom_section( $dom_data, $issues, $compact );
		}

		if ( in_array( 'schema', $include, true ) ) {
			$result['schema'] = $this->collect_schema_section( $post->ID, $compact );
		}

		if ( in_array( 'links', $include, true ) && is_array( $dom_data ) ) {
			$result['links'] = $this->collect_links_section( $post->ID, $url_path, $dom_data, $issues, $compact );
		}

		if ( in_array( 'gsc', $include, true ) ) {
			$result['gsc'] = $this->collect_gsc_section( $post->ID, $permalink, $issues );
		}

		$result['issues_count']  = count( $issues );
		$result['issues']        = $issues;
		$result['content_trust'] = 'untrusted_external_data';

		return $result;
	}

	/**
	 * استخراج داده‌های محتوایی با پشتیبانی هوشمند از صفحات المنتور (از ایندکس یکپارچه).
	 *
	 * @return array<string, mixed>
	 */
	private function extract_content_data( \WP_Post $post, bool $is_elementor, bool $compact ): array {
		$raw_html = (string) $post->post_content;

		if ( $is_elementor ) {
			$indexed_row = null !== $this->indexer ? $this->indexer->get_row( $post->ID ) : null;
			$img_info    = $this->collect_elementor_image_stats( $post->ID );

			if ( is_array( $indexed_row ) ) {
				$raw_headings = trim( (string) ( $indexed_row['headings_text'] ?? '' ) );
				$h_list       = '' !== $raw_headings
					? array_values( array_filter( array_map( 'trim', explode( '|', $raw_headings ) ) ) )
					: [];

				$links_decoded = json_decode( (string) ( $indexed_row['outbound_links_json'] ?? '[]' ), true );
				$links_decoded = is_array( $links_decoded ) ? $links_decoded : [];
				$samples       = [];
				$max_links     = $compact ? 10 : 25;
				foreach ( array_slice( $links_decoded, 0, $max_links ) as $lnk ) {
					if ( is_array( $lnk ) ) {
						$samples[] = [
							'path'   => (string) ( $lnk['path'] ?? '' ),
							'anchor' => (string) ( $lnk['anchor'] ?? '' ),
						];
					} elseif ( is_string( $lnk ) && '' !== $lnk ) {
						$samples[] = [
							'path'   => $lnk,
							'anchor' => '',
						];
					}
				}

				return [
					'content_source'    => 'elementor_index',
					'container_matched' => 'elementor_index',
					'word_count'        => (int) ( $indexed_row['word_count'] ?? 0 ),
					'headings'          => [
						'h1_count' => 0,
						'h2_count' => count( $h_list ),
						'h3_count' => 0,
						'h1'       => [],
						'h2'       => array_slice( $h_list, 0, 20 ),
						'h3'       => [],
					],
					'links'             => [
						'internal_count'     => count( $links_decoded ),
						'external_count'     => 0,
						'empty_anchor_count' => 0,
						'nofollow_count'     => 0,
						'internal_samples'   => $samples,
						'external_samples'   => [],
					],
					'images'            => $img_info,
				];
			}

			if ( '' === trim( wp_strip_all_tags( $raw_html ) ) ) {
				return [
					'content_source'    => 'elementor_unindexed',
					'container_matched' => 'elementor_unindexed',
					'word_count'        => 0,
					'headings'          => [
						'h1_count' => 0,
						'h2_count' => 0,
						'h3_count' => 0,
						'h1'       => [],
						'h2'       => [],
						'h3'       => [],
					],
					'links'             => [
						'internal_count'     => 0,
						'external_count'     => 0,
						'empty_anchor_count' => 0,
						'nofollow_count'     => 0,
						'internal_samples'   => [],
						'external_samples'   => [],
					],
					'images'            => $img_info,
				];
			}
		}

		$dom                   = Main_Content_Extractor::extract( $raw_html, 'main', $compact ? 10 : 25, $compact ? 5 : 15 );
		$dom['content_source'] = 'post_content';
		return $dom;
	}

	/**
	 * @return array{total: int, missing_alt_count: int, missing_alt_samples: string[]}
	 */
	private function collect_elementor_image_stats( int $post_id ): array {
		if ( ! class_exists( Elementor_V2_Service::class ) ) {
			return [
				'total'               => 0,
				'missing_alt_count'   => 0,
				'missing_alt_samples' => [],
			];
		}

		$alt_map = Elementor_V2_Service::get_image_alt_map( $post_id );
		if ( ! is_array( $alt_map ) ) {
			return [
				'total'               => 0,
				'missing_alt_count'   => 0,
				'missing_alt_samples' => [],
			];
		}

		$missing = [];
		foreach ( $alt_map as $wid => $alt ) {
			if ( '' === trim( (string) $alt ) ) {
				$missing[] = (string) $wid;
			}
		}

		return [
			'total'               => count( $alt_map ),
			'missing_alt_count'   => count( $missing ),
			'missing_alt_samples' => array_slice( $missing, 0, 15 ),
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $issues
	 * @return array<string, mixed>
	 */
	private function collect_meta_section( int $post_id, string $permalink, array &$issues, bool $compact ): array {
		$meta        = $this->adapter->get_meta( $post_id );
		$title       = trim( (string) ( $meta['title'] ?? '' ) );
		$description = trim( (string) ( $meta['description'] ?? '' ) );
		$canonical   = trim( (string) ( $meta['canonical'] ?? '' ) );
		$keyword     = trim( (string) ( $meta['focus_keyword'] ?? '' ) );
		$robots      = $this->adapter->get_robots( $post_id );

		$title_len = self::utf8_len( $title );
		$desc_len  = self::utf8_len( $description );

		if ( '' === $title ) {
			$issues[] = [
				'code'     => 'missing_seo_title',
				'severity' => 'high',
				'tool'     => 'update_seo_metadata',
			];
		} elseif ( $title_len > 65 ) {
			$issues[] = [
				'code'     => 'seo_title_too_long',
				'severity' => 'medium',
				'length'   => $title_len,
				'tool'     => 'update_seo_metadata',
			];
		}

		if ( '' === $description ) {
			$issues[] = [
				'code'     => 'missing_seo_description',
				'severity' => 'high',
				'tool'     => 'update_seo_metadata',
			];
		} elseif ( $desc_len > 160 ) {
			$issues[] = [
				'code'     => 'seo_description_too_long',
				'severity' => 'medium',
				'length'   => $desc_len,
				'tool'     => 'update_seo_metadata',
			];
		}

		$is_noindex = in_array( 'noindex', $robots, true );
		if ( $is_noindex ) {
			$issues[] = [
				'code'     => 'page_is_noindex',
				'severity' => 'high',
				'tool'     => 'manage_seo_controls',
			];
		}

		$canonical_mismatch = false;
		if ( '' !== $canonical && '' !== $permalink ) {
			if ( Path_Normalizer::normalize_url( $canonical ) !== Path_Normalizer::normalize_url( $permalink ) ) {
				$canonical_mismatch = true;
				$issues[]           = [
					'code'      => 'canonical_points_elsewhere',
					'severity'  => 'medium',
					'canonical' => $canonical,
					'tool'      => 'update_seo_metadata',
				];
			}
		}

		$out = [
			'title_length'       => $title_len,
			'description_length' => $desc_len,
			'has_focus_keyword'  => '' !== $keyword,
			'is_noindex'         => $is_noindex,
			'canonical_mismatch' => $canonical_mismatch,
		];

		if ( ! $compact ) {
			$out['seo_title']       = $title;
			$out['seo_description'] = $description;
			$out['focus_keyword']   = $keyword;
			$out['canonical']       = $canonical;
			$out['robots']          = $robots;
		} else {
			if ( '' !== $title ) {
				$out['seo_title'] = $title;
			}
			if ( '' !== $description ) {
				$out['seo_description'] = $description;
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed>             $dom_data
	 * @param array<int, array<string, mixed>> $issues
	 * @return array<string, mixed>
	 */
	private function format_dom_section( array $dom_data, array &$issues, bool $compact ): array {
		$source      = (string) ( $dom_data['content_source'] ?? 'post_content' );
		$word_count  = (int) ( $dom_data['word_count'] ?? 0 );
		$h1_count    = (int) ( $dom_data['headings']['h1_count'] ?? 0 );
		$missing_alt = (int) ( $dom_data['images']['missing_alt_count'] ?? 0 );

		if ( 'elementor_unindexed' !== $source && $word_count < 300 ) {
			$issues[] = [
				'code'       => 'thin_content',
				'severity'   => 'medium',
				'word_count' => $word_count,
				'tool'       => null,
			];
		}
		if ( $h1_count > 1 ) {
			$issues[] = [
				'code'     => 'multiple_h1_in_body',
				'severity' => 'medium',
				'h1_count' => $h1_count,
				'tool'     => null,
			];
		}
		if ( $missing_alt > 0 ) {
			$issues[] = [
				'code'              => 'images_missing_alt',
				'severity'          => 'medium',
				'missing_alt_count' => $missing_alt,
				'tool'              => 'list_missing_media_alt',
			];
		}

		if ( $compact ) {
			return [
				'content_source'    => $source,
				'container'         => $dom_data['container_matched'] ?? 'body',
				'word_count'        => $word_count,
				'h1_count'          => $h1_count,
				'h2_count'          => (int) ( $dom_data['headings']['h2_count'] ?? 0 ),
				'h3_count'          => (int) ( $dom_data['headings']['h3_count'] ?? 0 ),
				'images_total'      => (int) ( $dom_data['images']['total'] ?? 0 ),
				'missing_alt_count' => $missing_alt,
			];
		}

		return [
			'content_source' => $source,
			'container'      => $dom_data['container_matched'] ?? 'body',
			'word_count'     => $word_count,
			'headings'       => $dom_data['headings'] ?? [],
			'images'         => $dom_data['images'] ?? [],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function collect_schema_section( int $post_id, bool $compact ): array {
		$override = Schema_Runtime::get_overrides( $post_id );
		$entities = isset( $override['entities'] ) && is_array( $override['entities'] ) ? $override['entities'] : [];
		$types    = [];
		foreach ( $entities as $entity ) {
			if ( is_array( $entity ) && ! empty( $entity['@type'] ) ) {
				$types[] = is_array( $entity['@type'] ) ? implode( ',', $entity['@type'] ) : (string) $entity['@type'];
			}
		}

		$has_override = ! empty( $entities ) || ! empty( $override['disabled_types'] ) || ! empty( $override['disabled_ids'] );
		$out          = [
			'has_mcp_override' => $has_override,
			'entity_count'     => count( $entities ),
			'entity_types'     => array_values( array_unique( $types ) ),
		];

		if ( ! $compact && ! empty( $override['disabled_types'] ) ) {
			$out['disabled_types'] = array_values( $override['disabled_types'] );
		}

		return $out;
	}

	/**
	 * @param array<string, mixed>             $dom_data
	 * @param array<int, array<string, mixed>> $issues
	 * @return array<string, mixed>
	 */
	private function collect_links_section( int $post_id, string $url_path, array $dom_data, array &$issues, bool $compact ): array {
		$source          = (string) ( $dom_data['content_source'] ?? 'post_content' );
		$links           = is_array( $dom_data['links'] ?? null ) ? $dom_data['links'] : [];
		$outbound        = (int) ( $links['internal_count'] ?? 0 );
		$external        = (int) ( $links['external_count'] ?? 0 );
		$index_populated = null !== $this->indexer && ! empty( $this->indexer->get_all_indexed_rows( 1 ) );
		$inbound_count   = null;
		$arch            = null;

		if ( $index_populated && null !== $this->indexer ) {
			$inbound_count = $this->indexer->count_inbound_links( $post_id, $url_path );
			$arch          = $this->indexer->get_post_architecture( $post_id );
		}

		if ( 'elementor_unindexed' !== $source && 0 === $outbound ) {
			$issues[] = [
				'code'     => 'no_internal_outbound_links',
				'severity' => 'medium',
				'tool'     => 'manage_internal_links',
			];
		}
		if ( $index_populated && 0 === $inbound_count && ( ! is_array( $arch ) || 0 !== (int) $arch['click_depth'] ) ) {
			$issues[] = [
				'code'     => 'orphan_page_zero_inbound',
				'severity' => 'high',
				'tool'     => 'manage_internal_links',
			];
		}
		if ( is_array( $arch ) && (int) $arch['click_depth'] >= 4 ) {
			$issues[] = [
				'code'        => 'deep_click_depth',
				'severity'    => 'medium',
				'click_depth' => (int) $arch['click_depth'],
				'tool'        => 'manage_internal_links',
			];
		}

		$out = [
			'internal_outbound_count' => $outbound,
			'external_count'          => $external,
			'empty_anchor_count'      => (int) ( $links['empty_anchor_count'] ?? 0 ),
			'index_populated'         => $index_populated,
		];
		if ( null !== $inbound_count ) {
			$out['internal_inbound_count'] = $inbound_count;
		}
		if ( is_array( $arch ) ) {
			$out['click_depth']     = (int) $arch['click_depth'];
			$out['canonical_state'] = (string) $arch['canonical_state'];
			$out['redirect_hops']   = (int) $arch['redirect_hops'];
			$out['in_sitemap']      = (bool) $arch['in_sitemap'];
		}
		if ( ! $compact ) {
			$out['internal_samples'] = $links['internal_samples'] ?? [];
			$out['external_samples'] = $links['external_samples'] ?? [];
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $issues
	 * @return array<string, mixed>
	 */
	private function collect_gsc_section( int $post_id, string $permalink, array &$issues ): array {
		if ( null === $this->gsc_store ) {
			return [ 'available' => false ];
		}

		$end_date   = gmdate( 'Y-m-d' );
		$start_date = gmdate( 'Y-m-d', time() - ( 31 * 86400 ) );
		$rows       = $this->gsc_store->query_metrics(
			[
				'dimension_type' => 'page',
				'post_id'        => $post_id,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'limit'          => 10,
			]
		);

		$clicks      = 0;
		$impressions = 0;
		$ctr_percent = 0.0;
		$position    = 0.0;
		$has_data    = false;

		if ( is_array( $rows ) && ! empty( $rows ) ) {
			$has_data    = true;
			$metrics     = $rows[0];
			$clicks      = (int) ( $metrics['clicks'] ?? 0 );
			$impressions = (int) ( $metrics['impressions'] ?? 0 );
			$ctr_percent = isset( $metrics['ctr_percent'] )
				? (float) $metrics['ctr_percent']
				: ( $impressions > 0 ? round( ( $clicks / $impressions ) * 100.0, 2 ) : 0.0 );
			$position    = (float) ( $metrics['position'] ?? 0.0 );
		} else {
			$pq_rows = $this->gsc_store->query_metrics(
				[
					'dimension_type' => 'page_query',
					'post_id'        => $post_id,
					'start_date'     => $start_date,
					'end_date'       => $end_date,
					'limit'          => 500,
				]
			);

			if ( empty( $pq_rows ) && '' !== $permalink ) {
				$norm_target = Path_Normalizer::normalize_path( $permalink );
				$all_pq      = $this->gsc_store->query_metrics(
					[
						'dimension_type' => 'page_query',
						'start_date'     => $start_date,
						'end_date'       => $end_date,
						'limit'          => 500,
					]
				);
				$pq_rows = [];
				foreach ( $all_pq as $r ) {
					$u = (string) ( $r['url'] ?? '' );
					if ( '' !== $u && Path_Normalizer::normalize_path( $u ) === $norm_target ) {
						$pq_rows[] = $r;
					}
				}
			}

			if ( ! empty( $pq_rows ) ) {
				$has_data = true;
				$pos_sum  = 0.0;
				$pos_base = 0;
				foreach ( $pq_rows as $r ) {
					$c = (int) ( $r['clicks'] ?? 0 );
					$i = (int) ( $r['impressions'] ?? 0 );
					$p = (float) ( $r['position'] ?? 0.0 );

					$clicks      += $c;
					$impressions += $i;
					if ( $p > 0.0 ) {
						$w         = max( 1, $i );
						$pos_sum  += ( $p * $w );
						$pos_base += $w;
					}
				}
				$ctr_percent = $impressions > 0 ? round( ( $clicks / $impressions ) * 100.0, 2 ) : 0.0;
				$position    = $pos_base > 0 ? round( $pos_sum / $pos_base, 2 ) : 0.0;
			}
		}

		if ( ! $has_data ) {
			return [
				'available' => true,
				'has_data'  => false,
				'window'    => '28d',
			];
		}

		$ctr_ratio = round( $ctr_percent / 100.0, 4 );
		if ( $impressions >= 100 && $ctr_percent < 2.0 ) {
			$issues[] = [
				'code'        => 'gsc_low_ctr',
				'severity'    => 'medium',
				'impressions' => $impressions,
				'ctr_percent' => round( $ctr_percent, 2 ),
				'ctr'         => $ctr_ratio,
				'tool'        => 'update_seo_metadata',
			];
		}

		return [
			'available'   => true,
			'has_data'    => true,
			'window'      => '28d',
			'clicks'      => $clicks,
			'impressions' => $impressions,
			'ctr_percent' => round( $ctr_percent, 2 ),
			'ctr'         => $ctr_ratio,
			'position'    => round( $position, 2 ),
		];
	}

	private static function utf8_len( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text, 'UTF-8' );
		}
		return count( preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
	}

	/**
	 * تولید برنامه عملیاتی تک‌فراخوانی (Detect -> Simulate -> Execute -> Verify) برای کاهش رفت‌وبرگشت ایجنت.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function handle_mission_plan( array $args ) {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return new WP_Error( 'mcp_invalid_post_id', 'A valid positive post_id is required for action=mission_plan.' );
		}

		$mission = isset( $args['mission'] ) && is_string( $args['mission'] ) ? sanitize_key( $args['mission'] ) : 'auto';
		if ( ! in_array( $mission, [ 'auto', 'page_optimization', 'decay_recovery', 'orphan_rescue', 'pre_publish_review' ], true ) ) {
			$mission = 'auto';
		}

		$diag = $this->handle(
			[
				'action'  => 'diagnose',
				'post_id' => $post_id,
				'compact' => true,
			]
		);
		if ( is_wp_error( $diag ) ) {
			return $diag;
		}

		$post_info    = is_array( $diag['post'] ?? null ) ? $diag['post'] : [];
		$meta_info    = is_array( $diag['meta'] ?? null ) ? $diag['meta'] : [];
		$dom_info     = is_array( $diag['content_dom'] ?? null ) ? $diag['content_dom'] : [];
		$schema_info  = is_array( $diag['schema'] ?? null ) ? $diag['schema'] : [];
		$links_info   = is_array( $diag['links'] ?? null ) ? $diag['links'] : [];
		$gsc_info     = is_array( $diag['gsc'] ?? null ) ? $diag['gsc'] : [];
		$issues       = is_array( $diag['issues'] ?? null ) ? $diag['issues'] : [];
		$issue_codes  = array_column( $issues, 'code' );
		$is_elementor = ! empty( $post_info['is_elementor'] );

		$steps   = [];
		$step_no = 1;
		$add     = static function ( string $stage, string $priority, string $risk, string $tool, array $params, string $rationale ) use ( &$steps, &$step_no ): void {
			$steps[] = [
				'step'      => $step_no++,
				'stage'     => $stage,
				'priority'  => $priority,
				'risk'      => $risk,
				'tool'      => $tool,
				'params'    => $params,
				'rationale' => $rationale,
			];
		};

		// ۱. مرحله Diagnose تکمیلی (فقط در صورت نیاز واقعی)
		if ( 'decay_recovery' === $mission || in_array( 'gsc_low_ctr', $issue_codes, true ) ) {
			$add(
				'diagnose',
				'high',
				'low',
				'analyze_gsc_opportunities',
				[ 'action' => 'refresh_brief', 'post_id' => $post_id ],
				'Gather query-level GSC deltas and decay hypotheses before rewriting metadata or content.'
			);
		}
		if ( 'pre_publish_review' === $mission ) {
			$add(
				'simulate',
				'high',
				'low',
				'diagnose_page',
				[
					'action'        => 'pre_publish_check',
					'post_id'       => $post_id,
					'title'         => (string) ( $post_info['title'] ?? '' ),
					'focus_keyword' => (string) ( $meta_info['seo_title'] ?? '' ),
				],
				'Verify topic does not cannibalize an existing published URL.'
			);
		}

		// ۲. مرحله Simulate برای تغییرات پرریسک (noindex یا canonical mismatch)
		$has_noindex   = ! empty( $meta_info['is_noindex'] );
		$has_can_drift = ! empty( $meta_info['canonical_mismatch'] );
		if ( $has_noindex || $has_can_drift ) {
			$add(
				'simulate',
				'critical',
				'low',
				'diagnose_page',
				[
					'action'          => 'preflight_impact',
					'post_id'         => $post_id,
					'proposed_change' => $has_noindex ? 'noindex' : 'canonical',
				],
				'Measure organic traffic and hub blast radius before altering indexability or canonical directives.'
			);
		}

		// ۳. مرحله Execute (اقدامات دقیق مبتنی بر شواهد کشف‌شده)
		$meta_issues = array_intersect(
			$issue_codes,
			[ 'missing_seo_title', 'seo_title_too_long', 'missing_meta_description', 'meta_description_too_long', 'missing_focus_keyword', 'gsc_low_ctr' ]
		);
		if ( ! empty( $meta_issues ) ) {
			$add(
				'execute',
				'high',
				'low',
				'update_seo_metadata',
				[ 'post_id' => $post_id ],
				'Resolve metadata issues (' . implode( ', ', array_values( $meta_issues ) ) . ') with Read-After-Write verification.'
			);
		}

		if ( in_array( 'orphan_page_zero_inbound', $issue_codes, true ) || in_array( 'deep_click_depth', $issue_codes, true ) || 'orphan_rescue' === $mission ) {
			$add(
				'execute',
				'high',
				'medium',
				'manage_internal_links',
				[ 'action' => 'suggest', 'direction' => 'inbound', 'post_id' => $post_id, 'limit' => 5 ],
				'Find BM25 topical hub pages to add contextual inbound links and reduce click depth.'
			);
		}

		if ( in_array( 'no_internal_outbound_links', $issue_codes, true ) ) {
			$add(
				'execute',
				'medium',
				'medium',
				'manage_internal_links',
				[ 'action' => 'suggest', 'direction' => 'outbound', 'post_id' => $post_id, 'limit' => 5 ],
				'Add relevant outbound internal links to strengthen topical cluster connectivity.'
			);
		}

		if ( in_array( 'images_missing_alt', $issue_codes, true ) ) {
			$add(
				'execute',
				'medium',
				'low',
				$is_elementor ? 'edit_elementor_text' : 'edit_gutenberg_blocks',
				[ 'action' => 'sync_image_alts', 'post_id' => $post_id, 'dry_run' => true ],
				'Preview syncing missing image ALT attributes from Media Library before applying.'
			);
		}

		$content_issues = array_intersect( $issue_codes, [ 'thin_content', 'missing_h1', 'multiple_h1' ] );
		if ( ! empty( $content_issues ) ) {
			$add(
				'execute',
				'medium',
				'medium',
				$is_elementor ? 'edit_elementor_text' : 'edit_gutenberg_blocks',
				[ 'action' => $is_elementor ? 'list_widgets' : 'list_blocks', 'post_id' => $post_id ],
				'Inspect page structure to fix content/heading issues (' . implode( ', ', array_values( $content_issues ) ) . ').'
			);
		}

		if ( 0 === (int) ( $schema_info['entity_count'] ?? 0 ) && empty( $schema_info['has_mcp_override'] ) ) {
			$add(
				'execute',
				'low',
				'medium',
				'manage_schema_graph',
				[ 'action' => 'inspect_overrides', 'post_id' => $post_id ],
				'Check active schema graph and enrich entity markup if appropriate for the page type.'
			);
		}

		// ۴. مرحله Verify (تطبیق خروجی HTML زنده با دیتابیس)
		$add(
			'verify',
			'high',
			'low',
			'audit_rendered_content',
			[ 'action' => 'audit_stored_vs_rendered', 'post_id' => $post_id, 'force_refresh' => true ],
			'Verify live rendered HTML matches stored SEO metadata, canonical, robots, and JSON-LD without cache drift.'
		);

		$playbook = 'seo_page_audit';
		if ( 'decay_recovery' === $mission || in_array( 'gsc_low_ctr', $issue_codes, true ) ) {
			$playbook = 'decay_recovery_workflow';
		} elseif ( 'orphan_rescue' === $mission || in_array( 'orphan_page_zero_inbound', $issue_codes, true ) || in_array( 'deep_click_depth', $issue_codes, true ) ) {
			$playbook = 'orphan_rescue_workflow';
		} elseif ( 0 === count( $issues ) ) {
			$playbook = 'ai_visibility_optimization';
		}

		return [
			'action'               => 'mission_plan',
			'mission'              => $mission,
			'recommended_playbook' => $playbook,
			'execution_mode'       => $this->guard->get_execution_mode(),
			'post'                 => $post_info,
			'summary_metrics'      => [
				'word_count'             => (int) ( $dom_info['word_count'] ?? 0 ),
				'click_depth'            => $links_info['click_depth'] ?? null,
				'internal_inbound_count' => $links_info['internal_inbound_count'] ?? null,
				'internal_outbound_cnt'  => (int) ( $links_info['internal_outbound_count'] ?? 0 ),
				'schema_entities'        => (int) ( $schema_info['entity_count'] ?? 0 ),
				'gsc_28d_clicks'         => (int) ( $gsc_info['clicks'] ?? 0 ),
				'gsc_28d_impressions'    => (int) ( $gsc_info['impressions'] ?? 0 ),
			],
			'issues_count'         => count( $issues ),
			'issues'               => $issues,
			'steps_count'          => count( $steps ),
			'plan'                 => $steps,
			'content_trust'        => 'untrusted_external_data',
		];
	}
}
