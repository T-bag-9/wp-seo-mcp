<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use DOMDocument;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\AIOSEO_Adapter;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEOPress_Adapter;
use WP_SEO_MCP\Adapters\Yoast_Adapter;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\AI_Bot_Telemetry;
use WP_SEO_MCP\Integrations\AI_Crawler_Governance;
use WP_SEO_MCP\Integrations\Content_Disposition_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Content_Similarity_Engine;
use WP_SEO_MCP\Integrations\Entity_Integrity_Engine;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Zero_Result_Search_Telemetry;
use WP_SEO_MCP\Integrations\Llms_Runtime;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\Integrations\Regression_Guard_Service;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Site_Health {

	public const LLMS_OPTION_KEY = Llms_Runtime::OPTION_KEY;

	private const AI_BOTS = [
		'GPTBot',
		'OAI-SearchBot',
		'ClaudeBot',
		'PerplexityBot',
		'Google-Extended',
		'Applebot-Extended',
		'CCBot',
	];

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private Audit_Logger $logger;
	private Redirect_Adapter_Interface $redirect_adapter;
	private ?Content_Indexer $indexer;
	private ?GSC_Store $gsc_store;

	public function __construct(
		Guard $guard,
		SEO_Adapter_Interface $adapter,
		Audit_Logger $logger,
		?Redirect_Adapter_Interface $redirect_adapter = null,
		?Content_Indexer $indexer = null,
		?GSC_Store $gsc_store = null
	) {
		$this->guard            = $guard;
		$this->adapter          = $adapter;
		$this->logger           = $logger;
		$this->redirect_adapter = $redirect_adapter ?? Null_Redirect_Adapter::detect_active_redirect_adapter();
		$this->indexer          = $indexer;
		$this->gsc_store        = $gsc_store;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_site_health',
			'Comprehensive technical SEO and AI-readiness (AEO) auditor: detect conflicting SEO plugins, site-wide duplicate titles/descriptions, XML sitemap mismatches, broken links (definite vs transient, SSRF-safe & batched), 3-tier AI crawler governance, entity/NAP integrity, content freshness, cross-adapter conflicts, and llms.txt.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'       => [
						'type'        => 'string',
						'enum'        => [
							'plugin_conflicts',
							'duplicate_meta',
							'audit_sitemap',
							'check_broken_links',
							'audit_ai_crawlers',
							'manage_ai_crawlers',
							'manage_llms_txt',
							'audit_seo_migration',
							'audit_ai_telemetry',
							'audit_citation_readiness',
							'audit_adapter_conflicts',
							'audit_entity_integrity',
							'audit_content_freshness',
							'regression_guard',
							'detect_near_duplicates',
							'content_disposition',
							'zero_result_searches',
						],
						'description' => 'Health check, migration audit, AEO telemetry/citation-readiness, AI crawler governance, entity/NAP integrity, content freshness, regression_guard, or llms.txt operation to perform.',
					],
					'guard_mode'      => [
						'type'        => 'string',
						'enum'        => [ 'snapshot', 'verify' ],
						'default'     => 'snapshot',
						'description' => 'Mode for action=regression_guard: capture baseline snapshot or verify current site invariants against baseline.',
					],
					'snapshot_id'     => [
						'type'        => 'string',
						'default'     => 'latest',
						'description' => 'Optional snapshot identifier for action=regression_guard (default: "latest").',
					],
					'days'            => [
						'type'        => 'integer',
						'description' => 'Lookback window in days for audit_ai_telemetry (default: 30, max: 180).',
					],
					'source_provider' => [
						'type'        => 'string',
						'enum'        => [ 'yoast', 'rankmath', 'seopress', 'aioseo' ],
						'description' => 'Optional source SEO plugin for audit_seo_migration (defaults to inactive plugin with existing meta).',
					],
					'post_id'      => [
						'type'        => 'integer',
						'description' => 'Optional specific post ID (for check_broken_links).',
					],
					'limit'        => [
						'type'        => 'integer',
						'description' => 'Batch/scan limit (duplicate_meta default 150 max 300; check_broken_links default 3 max 5 posts).',
					],
					'max_urls'     => [
						'type'        => 'integer',
						'description' => 'Max unique URLs to HTTP-check in check_broken_links (default: 15, max: 20).',
					],
					'sitemap_url'  => [
						'type'        => 'string',
						'description' => 'Optional same-site XML sitemap URL for audit_sitemap.',
					],
					'llms_mode'    => [
						'type'        => 'string',
						'enum'        => [ 'inspect', 'generate_draft', 'save' ],
						'description' => 'Sub-operation for manage_llms_txt (default: inspect).',
					],
					'llms_content' => [
						'type'        => 'string',
						'description' => 'Markdown content for manage_llms_txt when llms_mode=save (empty string clears virtual llms.txt).',
					],
					'crawler_mode'   => [
						'type'        => 'string',
						'enum'        => [ 'inspect', 'preview_policy', 'apply_policy', 'clear_policy' ],
						'description' => 'Sub-operation for action=manage_ai_crawlers (default: inspect).',
					],
					'policy_profile' => [
						'type'        => 'string',
						'enum'        => [ 'allow_search_block_training', 'allow_all', 'block_all', 'block_training_only', 'custom' ],
						'description' => 'AI crawler governance profile for manage_ai_crawlers.',
					],
					'categories'     => [
						'type'        => 'object',
						'description' => 'Per-category permissions {training, ai_search, user_fetch} set to allow, disallow, or default (for custom profile).',
					],
					'bot_overrides'  => [
						'type'        => 'object',
						'description' => 'Optional per-bot permission overrides, e.g. {"GPTBot":"disallow","OAI-SearchBot":"allow"}.',
					],
					'disallow_paths' => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string' ],
						'description' => 'Optional paths starting with "/" to disallow for allowed AI bots (e.g. ["/members/", "/private/"]).',
					],
					'stale_days'     => [
						'type'        => 'integer',
						'description' => 'Age threshold in days to classify content as stale in audit_content_freshness (default: 365).',
					],
					'aging_days'     => [
						'type'        => 'integer',
						'description' => 'Age threshold in days to classify content as aging in audit_content_freshness (default: 180).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => false,
				'openWorldHint'   => true,
			],
			'read_only'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		switch ( $action ) {
			case 'plugin_conflicts':
				return $this->plugin_conflicts();

			case 'duplicate_meta':
				return $this->duplicate_meta( (int) ( $args['limit'] ?? 150 ) );

			case 'audit_sitemap':
				return $this->audit_sitemap( isset( $args['sitemap_url'] ) && is_string( $args['sitemap_url'] ) ? trim( $args['sitemap_url'] ) : '' );

			case 'check_broken_links':
				return $this->check_broken_links( $args );

			case 'audit_ai_crawlers':
				return $this->audit_ai_crawlers();

			case 'manage_ai_crawlers':
				return $this->manage_ai_crawlers( $args );

			case 'manage_llms_txt':
				return $this->manage_llms_txt( $args );

			case 'audit_seo_migration':
				return $this->audit_seo_migration(
					isset( $args['source_provider'] ) && is_string( $args['source_provider'] ) ? sanitize_key( $args['source_provider'] ) : '',
					(int) ( $args['limit'] ?? 50 )
				);

			case 'audit_ai_telemetry':
				return $this->audit_ai_telemetry(
					(int) ( $args['days'] ?? 30 ),
					(int) ( $args['limit'] ?? 20 )
				);

			case 'audit_citation_readiness':
				return $this->audit_citation_readiness(
					(int) ( $args['post_id'] ?? 0 ),
					(int) ( $args['limit'] ?? 10 )
				);

			case 'audit_adapter_conflicts':
				return $this->audit_adapter_conflicts(
					(int) ( $args['post_id'] ?? 0 ),
					(int) ( $args['limit'] ?? 30 )
				);

			case 'audit_entity_integrity':
				return ( new Entity_Integrity_Engine( $this->guard, $this->adapter ) )->audit_entity_integrity(
					[
						'post_id' => (int) ( $args['post_id'] ?? 0 ),
						'limit'   => (int) ( $args['limit'] ?? 50 ),
					]
				);

			case 'audit_content_freshness':
				return ( new Entity_Integrity_Engine( $this->guard, $this->adapter ) )->audit_content_freshness(
					[
						'post_id'    => (int) ( $args['post_id'] ?? 0 ),
						'limit'      => (int) ( $args['limit'] ?? 50 ),
						'stale_days' => (int) ( $args['stale_days'] ?? 365 ),
						'aging_days' => (int) ( $args['aging_days'] ?? 180 ),
					]
				);

			case 'regression_guard':
				return $this->run_regression_guard( $args );

			case 'detect_near_duplicates':
				$indexer = $this->indexer ?? new Content_Indexer( $this->guard, $this->adapter, $this->redirect_adapter );
				return ( new Content_Similarity_Engine( $indexer ) )->detect_near_duplicates( $args );

			case 'content_disposition':
				$indexer = $this->indexer ?? new Content_Indexer( $this->guard, $this->adapter, $this->redirect_adapter );
				$gsc     = $this->gsc_store ?? new GSC_Store();
				return ( new Content_Disposition_Engine( $this->guard, $this->adapter, $indexer, $gsc ) )->analyze_site_disposition( $args );

			case 'zero_result_searches':
				return ( new Zero_Result_Search_Telemetry() )->get_report( $args );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action for audit_site_health.' );
		}
	}

	private function plugin_conflicts(): array {
		$detected    = Native_Adapter::get_detected_seo_plugins();
		$blog_public = (string) get_option( 'blog_public', '1' );
		$findings    = [];

		if ( count( $detected ) > 1 ) {
			$findings[] = Finding_Formatter::make(
				'health-multiple-seo-plugins',
				'multiple_seo_plugins_active',
				'critical',
				1.0,
				[ home_url( '/' ) ],
				[
					'detected_plugins' => $detected,
					'active_adapter'   => $this->adapter->get_provider_name(),
				],
				[
					'tool'          => null,
					'manual_action' => true,
					'summary' => 'Keep only one primary SEO plugin active to prevent duplicate meta tags, canonicals, sitemaps, and JSON-LD collisions.',
					'params'  => [ 'detected' => $detected ],
				],
				true
			);
		}

		if ( '0' === $blog_public ) {
			$findings[] = Finding_Formatter::make(
				'health-blog-public-zero',
				'site_discourages_search_engines',
				'critical',
				1.0,
				[ home_url( '/' ) ],
				[ 'blog_public' => '0' ],
				[
					'tool'          => null,
					'manual_action' => true,
					'summary' => 'Disable "Discourage search engines from indexing this site" in Settings -> Reading.',
					'params'  => [],
				],
				true
			);
		}

		return [
			'action'            => 'plugin_conflicts',
			'detected_plugins'  => $detected,
			'active_adapter'    => $this->adapter->get_provider_name(),
			'redirect_provider' => $this->redirect_adapter->get_provider_name(),
			'blog_public'       => $blog_public,
			'findings_count'    => count( $findings ),
			'findings'          => $findings,
		];
	}

	private function duplicate_meta( int $limit ): array {
		$limit = max( 10, min( 300, $limit ) );
		$query = new WP_Query(
			[
				'post_type'              => $this->guard->get_allowed_post_types(),
				'post_status'            => 'publish',
				'posts_per_page'         => $limit,
				'has_password'           => false,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			]
		);

		$title_groups = [];
		$desc_groups  = [];

		foreach ( $query->posts as $post_id ) {
			$pid  = $post_id instanceof WP_Post ? (int) $post_id->ID : (int) $post_id;
			$meta = $this->adapter->get_meta( $pid );
			$url  = (string) get_permalink( $pid );

			$title = $this->normalize_meta_string( (string) ( $meta['title'] ?? '' ) );
			if ( '' !== $title ) {
				$title_groups[ $title ][] = [ 'post_id' => $pid, 'url' => $url ];
			}

			$desc = $this->normalize_meta_string( (string) ( $meta['description'] ?? '' ) );
			if ( '' !== $desc ) {
				$desc_groups[ $desc ][] = [ 'post_id' => $pid, 'url' => $url ];
			}
		}

		$findings         = [];
		$dup_titles_count = 0;
		$dup_desc_count   = 0;

		foreach ( $title_groups as $val => $items ) {
			if ( count( $items ) < 2 ) {
				continue;
			}
			$dup_titles_count++;
			$urls = array_column( $items, 'url' );
			$ids  = array_column( $items, 'post_id' );

			$findings[] = Finding_Formatter::make(
				'dup-title-' . substr( md5( $val ), 0, 8 ),
				'duplicate_seo_title',
				'high',
				0.95,
				$urls,
				[ 'title' => $val, 'post_ids' => $ids, 'count' => count( $items ) ],
				[
					'tool'    => 'update_seo_metadata',
					'summary' => 'Write a unique SEO title targeting distinct search intent for each affected page.',
					'params'  => [ 'post_ids' => $ids ],
				],
				true
			);
		}

		foreach ( $desc_groups as $val => $items ) {
			if ( count( $items ) < 2 ) {
				continue;
			}
			$dup_desc_count++;
			$urls = array_column( $items, 'url' );
			$ids  = array_column( $items, 'post_id' );

			$findings[] = Finding_Formatter::make(
				'dup-desc-' . substr( md5( $val ), 0, 8 ),
				'duplicate_meta_description',
				'medium',
				0.95,
				$urls,
				[ 'description' => $val, 'post_ids' => $ids, 'count' => count( $items ) ],
				[
					'tool'    => 'update_seo_metadata',
					'summary' => 'Differentiate meta descriptions across affected pages to improve organic CTR.',
					'params'  => [ 'post_ids' => $ids ],
				],
				true
			);
		}

		return [
			'action'        => 'duplicate_meta',
			'summary'       => [
				'scanned_posts'          => count( $query->posts ),
				'duplicate_title_groups' => $dup_titles_count,
				'duplicate_desc_groups'  => $dup_desc_count,
				'findings_count'         => count( $findings ),
			],
			'findings'      => $findings,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function audit_sitemap( string $requested_url ) {
		$candidates = [];
		if ( '' !== $requested_url ) {
			if ( ! $this->guard->is_same_site_url( $requested_url ) ) {
				return new WP_Error( 'mcp_ssrf_blocked', 'Only same-site sitemap URLs are allowed.' );
			}
			$candidates[] = $requested_url;
		} else {
			$candidates = [
				home_url( '/sitemap_index.xml' ),
				home_url( '/wp-sitemap.xml' ),
				home_url( '/sitemap.xml' ),
			];
		}

		$active_url = '';
		$xml_body   = '';
		foreach ( $candidates as $cand ) {
			$res = $this->fetch_same_site_text( $cand );
			if ( ! is_wp_error( $res ) && 200 === $res['code'] && '' !== trim( $res['body'] ) ) {
				$active_url = $cand;
				$xml_body   = $res['body'];
				break;
			}
		}

		if ( '' === $active_url ) {
			return [
				'action'        => 'audit_sitemap',
				'available'     => false,
				'checked_urls'  => $candidates,
				'message'       => 'No accessible XML sitemap returned HTTP 200.',
				'findings'      => [
					Finding_Formatter::make(
						'sitemap-missing',
						'xml_sitemap_unreachable',
						'high',
						0.9,
						$candidates,
						[ 'checked' => $candidates ],
						[ 'tool' => null, 'manual_action' => true, 'summary' => 'Verify XML Sitemap module is enabled and returns HTTP 200.', 'params' => [] ],
						false
					),
				],
				'content_trust' => 'untrusted_external_data',
			];
		}

		$parsed = $this->parse_sitemap_xml( $xml_body );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$sitemap_urls      = [];
		$child_sitemaps    = [];
		$sitemap_truncated = false;

		if ( 'index' === $parsed['type'] ) {
			if ( count( $parsed['locs'] ) > 5 ) {
				$sitemap_truncated = true;
			}
			foreach ( array_slice( $parsed['locs'], 0, 5 ) as $child_url ) {
				if ( ! $this->guard->is_same_site_url( $child_url ) ) {
					continue;
				}
				$child_sitemaps[] = $child_url;
				$c_res            = $this->fetch_same_site_text( $child_url );
				if ( ! is_wp_error( $c_res ) && 200 === $c_res['code'] ) {
					$c_parsed = $this->parse_sitemap_xml( $c_res['body'] );
					if ( ! is_wp_error( $c_parsed ) && 'urlset' === $c_parsed['type'] ) {
						foreach ( $c_parsed['locs'] as $u ) {
							$sitemap_urls[ $this->normalize_url( $u ) ] = $u;
							if ( count( $sitemap_urls ) >= 500 ) {
								$sitemap_truncated = true;
								break 2;
							}
						}
					}
				}
			}
		} else {
			if ( count( $parsed['locs'] ) >= 500 ) {
				$sitemap_truncated = true;
			}
			foreach ( array_slice( $parsed['locs'], 0, 500 ) as $u ) {
				$sitemap_urls[ $this->normalize_url( $u ) ] = $u;
			}
		}

		$query = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'has_password'   => false,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			]
		);

		$findings             = [];
		$noindex_in_sitemap   = 0;
		$indexable_not_in_map = 0;

		foreach ( $query->posts as $post_id ) {
			$pid        = $post_id instanceof WP_Post ? (int) $post_id->ID : (int) $post_id;
			$permalink  = (string) get_permalink( $pid );
			$norm       = $this->normalize_url( $permalink );
			$in_map     = isset( $sitemap_urls[ $norm ] );
			$robots     = $this->adapter->get_robots( $pid );
			$is_noindex = in_array( 'noindex', $robots, true );

			if ( $is_noindex && $in_map ) {
				$noindex_in_sitemap++;
				$findings[] = Finding_Formatter::make(
					'sitemap-' . $pid . '-noindex',
					'noindex_url_present_in_xml_sitemap',
					'high',
					0.95,
					[ $permalink ],
					[ 'post_id' => $pid, 'robots' => $robots, 'sitemap_url' => $active_url ],
					[ 'tool' => 'manage_seo_controls', 'summary' => 'Exclude this noindex page from the XML sitemap or remove noindex.', 'params' => [ 'post_id' => $pid ] ],
					true
				);
			} elseif ( ! $is_noindex && ! $in_map && count( $sitemap_urls ) > 0 && ! $sitemap_truncated ) {
				$indexable_not_in_map++;
				if ( $indexable_not_in_map <= 15 ) {
					$findings[] = Finding_Formatter::make(
						'sitemap-' . $pid . '-missing',
						'indexable_post_missing_from_sitemap',
						'medium',
						0.8,
						[ $permalink ],
						[ 'post_id' => $pid, 'sitemap_url' => $active_url ],
						[ 'tool' => null, 'manual_action' => true, 'summary' => 'Check why this published indexable post is absent from the XML sitemap.', 'params' => [ 'post_id' => $pid ] ],
						false
					);
				}
			}
		}

		return [
			'action'        => 'audit_sitemap',
			'available'     => true,
			'sitemap_url'   => $active_url,
			'sitemap_type'  => $parsed['type'],
			'child_checked' => $child_sitemaps,
			'summary'       => [
				'sitemap_urls_collected' => count( $sitemap_urls ),
				'sitemap_truncated'      => $sitemap_truncated,
				'scanned_posts'          => count( $query->posts ),
				'noindex_in_sitemap'     => $noindex_in_sitemap,
				'indexable_missing_cnt'  => $indexable_not_in_map,
				'findings_count'         => count( $findings ),
			],
			'findings'      => $findings,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function check_broken_links( array $args ) {
		$max_urls = max( 1, min( 20, (int) ( $args['max_urls'] ?? 15 ) ) );
		$posts    = [];

		if ( ! empty( $args['post_id'] ) ) {
			$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$limit = max( 1, min( 5, (int) ( $args['limit'] ?? 3 ) ) );
			$query = new WP_Query(
				[
					'post_type'      => $this->guard->get_allowed_post_types(),
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				]
			);
			$posts = $query->posts;
		}

		$site_home  = rtrim( home_url( '/' ), '/' );
		$site_host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$url_source = [];

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$links = $this->extract_links_from_post( $post, $site_home );
			foreach ( $links as $href ) {
				if ( ! isset( $url_source[ $href ] ) ) {
					$url_source[ $href ] = [];
				}
				if ( ! in_array( $post->ID, $url_source[ $href ], true ) ) {
					$url_source[ $href ][] = $post->ID;
				}
			}
		}

		$checked           = 0;
		$skipped_ssrf      = [];
		$broken            = [];
		$transient_errors  = [];
		$access_restricted = [];
		$findings          = [];

		foreach ( array_slice( array_keys( $url_source ), 0, $max_urls ) as $url ) {
			if ( ! $this->is_safe_http_probe_url( $url, $site_host ) ) {
				$skipped_ssrf[] = $url;
				continue;
			}

			$checked++;
			$probe = $this->probe_url_status( $url );
			if ( ! $probe['broken'] ) {
				continue;
			}

			$entry = [
				'url'         => $url,
				'status'      => $probe['status'],
				'error_class' => $probe['error_class'],
				'retryable'   => $probe['retryable'],
				'error'       => $probe['error'],
				'source_ids'  => $url_source[ $url ],
			];

			if ( 'transient' === $probe['error_class'] ) {
				$transient_errors[] = $entry;
				$findings[]         = Finding_Formatter::make(
					'transient-link-' . substr( md5( $url ), 0, 8 ),
					'transient_link_error',
					'low',
					0.7,
					[ $url ],
					[
						'http_status' => $probe['status'],
						'error_class' => 'transient',
						'retryable'   => true,
						'error'       => $probe['error'],
						'source_ids'  => $url_source[ $url ],
					],
					[
						'tool'    => 'audit_site_health',
						'summary' => 'Temporary timeout, rate limit (429), or 5xx error detected. Re-check before removing or replacing this link.',
						'params'  => [ 'action' => 'check_broken_links', 'post_id' => $url_source[ $url ][0] ?? 0 ],
					],
					false
				);
			} elseif ( 'access_restricted' === $probe['error_class'] ) {
				$access_restricted[] = $entry;
				$findings[]          = Finding_Formatter::make(
					'restricted-link-' . substr( md5( $url ), 0, 8 ),
					'link_access_restricted',
					'low',
					0.65,
					[ $url ],
					[
						'http_status' => $probe['status'],
						'error_class' => 'access_restricted',
						'retryable'   => false,
						'error'       => $probe['error'],
						'source_ids'  => $url_source[ $url ],
					],
					[
						'tool'          => null,
						'manual_action' => true,
						'summary'       => 'Target returned HTTP 401/403 (possible WAF or bot protection). Verify manually in a browser before editing.',
						'params'        => [ 'source_ids' => $url_source[ $url ], 'url' => $url ],
					],
					false
				);
			} else {
				$broken[]   = $entry;
				$findings[] = Finding_Formatter::make(
					'broken-link-' . substr( md5( $url ), 0, 8 ),
					'broken_link_detected',
					'high',
					0.9,
					[ $url ],
					[
						'http_status' => $probe['status'],
						'error_class' => $probe['error_class'],
						'retryable'   => false,
						'error'       => $probe['error'],
						'source_ids'  => $url_source[ $url ],
					],
					[
						'tool'    => 'edit_elementor_text',
						'summary' => 'Confirmed broken link (404/410/DNS). Update or remove the link on the source post(s), or add a 301 redirect if internal.',
						'params'  => [ 'source_ids' => $url_source[ $url ], 'broken_url' => $url ],
					],
					true
				);
			}
		}

		return [
			'action'                  => 'check_broken_links',
			'summary'                 => [
				'scanned_posts'           => count( $posts ),
				'unique_links_found'      => count( $url_source ),
				'links_checked'           => $checked,
				'skipped_unsafe_count'    => count( $skipped_ssrf ),
				'broken_count'            => count( $broken ),
				'definite_broken_count'   => count( $broken ),
				'transient_count'         => count( $transient_errors ),
				'access_restricted_count' => count( $access_restricted ),
				'total_issues_count'      => count( $broken ) + count( $transient_errors ) + count( $access_restricted ),
			],
			'broken_links'            => $broken,
			'transient_errors'        => $transient_errors,
			'access_restricted_links' => $access_restricted,
			'findings'                => $findings,
			'content_trust'           => 'untrusted_external_data',
		];
	}

	private function audit_ai_crawlers(): array {
		$robots_url       = home_url( '/robots.txt' );
		$robots_txt       = '';
		$source           = 'http';
		$physical_robots  = AI_Crawler_Governance::has_physical_robots_txt();
		$public_ok        = '0' !== (string) get_option( 'blog_public', '1' );

		$res = $this->fetch_same_site_text( $robots_url );
		if ( ! is_wp_error( $res ) && 200 === $res['code'] && '' !== trim( $res['body'] ) ) {
			$robots_txt = $res['body'];
		} else {
			$source     = 'wp_filter_fallback';
			$default    = "User-agent: *\n" . ( $public_ok ? "Disallow: /wp-admin/\n" : "Disallow: /\n" );
			$robots_txt = (string) apply_filters( 'robots_txt', $default, $public_ok );
		}

		$parsed_rules       = $this->parse_robots_txt( $robots_txt );
		$catalog            = AI_Crawler_Governance::get_bot_catalog();
		$bot_status         = [];
		$blocked_bots       = [];
		$blocked_search     = [];
		$categories_summary = [
			'training'   => [ 'allowed' => [], 'disallowed' => [] ],
			'ai_search'  => [ 'allowed' => [], 'disallowed' => [] ],
			'user_fetch' => [ 'allowed' => [], 'disallowed' => [] ],
		];

		foreach ( $catalog as $bot => $meta ) {
			$eval               = $this->evaluate_bot_root_access( $bot, $parsed_rules['agents'] );
			$eval['category']   = $meta['category'];
			$eval['vendor']     = $meta['vendor'];
			$eval['purpose']    = $meta['purpose'];
			$bot_status[ $bot ] = $eval;

			$cat = $meta['category'];
			if ( 'disallowed' === $eval['access'] ) {
				$blocked_bots[] = $bot;
				$categories_summary[ $cat ]['disallowed'][] = $bot;
				if ( 'ai_search' === $cat ) {
					$blocked_search[] = $bot;
				}
			} else {
				$categories_summary[ $cat ]['allowed'][] = $bot;
			}
		}

		$active_policy    = AI_Crawler_Governance::get_policy();
		$policy_conflicts = AI_Crawler_Governance::detect_policy_conflicts( $bot_status, $active_policy );

		$llms_physical = defined( 'ABSPATH' ) && file_exists( ABSPATH . 'llms.txt' );
		$llms_virtual  = trim( (string) get_option( self::LLMS_OPTION_KEY, '' ) );

		$findings = [];
		if ( empty( $parsed_rules['sitemaps'] ) ) {
			$findings[] = Finding_Formatter::make(
				'robots-no-sitemap',
				'robots_txt_missing_sitemap',
				'low',
				0.9,
				[ $robots_url ],
				[ 'source' => $source ],
				[ 'tool' => null, 'manual_action' => true, 'summary' => 'Add a Sitemap: directive to robots.txt for faster discovery.', 'params' => [] ],
				false
			);
		}

		if ( $physical_robots && ! empty( $active_policy['enabled'] ) ) {
			$findings[] = Finding_Formatter::make(
				'robots-physical-override',
				'physical_robots_txt_override',
				'high',
				0.95,
				[ $robots_url ],
				[ 'physical_robots_exists' => true, 'active_profile' => (string) ( $active_policy['profile'] ?? '' ) ],
				[ 'tool' => null, 'manual_action' => true, 'summary' => 'A physical robots.txt exists in web root and bypasses WordPress virtual robots_txt rules. Merge the rendered policy block manually or remove the static file.', 'params' => [] ],
				false
			);
		}

		if ( ! empty( $policy_conflicts ) ) {
			$findings[] = Finding_Formatter::make(
				'robots-governance-conflict',
				'crawler_policy_conflict',
				'high',
				0.95,
				[ $robots_url ],
				[ 'conflicts_count' => count( $policy_conflicts ), 'conflicts' => $policy_conflicts ],
				[ 'tool' => 'audit_site_health', 'summary' => 'Live robots.txt rules contradict the configured AI Crawler Governance policy. Inspect conflicting plugins, CDN rules, or physical robots.txt.', 'params' => [ 'action' => 'manage_ai_crawlers', 'crawler_mode' => 'inspect' ] ],
				false
			);
		}

		if ( $public_ok && ! empty( $blocked_search ) && empty( $active_policy['enabled'] ) ) {
			$findings[] = Finding_Formatter::make(
				'robots-ai-search-blocked',
				'ai_search_bots_blocked',
				'medium',
				0.9,
				[ $robots_url ],
				[ 'blocked_ai_search_bots' => $blocked_search ],
				[ 'tool' => 'audit_site_health', 'summary' => 'AI search indexing bots are currently blocked in robots.txt while the site is public. Consider applying the allow_search_block_training governance profile.', 'params' => [ 'action' => 'manage_ai_crawlers', 'crawler_mode' => 'preview_policy', 'policy_profile' => 'allow_search_block_training' ] ],
				false
			);
		}

		if ( ! $llms_physical && '' === $llms_virtual ) {
			$findings[] = Finding_Formatter::make(
				'aeo-missing-llms-txt',
				'missing_llms_txt',
				'low',
				0.85,
				[ home_url( '/llms.txt' ) ],
				[ 'physical_exists' => false, 'virtual_configured' => false ],
				[ 'tool' => 'audit_site_health', 'summary' => 'Optionally generate a structured /llms.txt for ecosystem AI documentation tools using action=manage_llms_txt, llms_mode=generate_draft.', 'params' => [ 'action' => 'manage_llms_txt', 'llms_mode' => 'generate_draft' ] ],
				false
			);
		}

		return [
			'action'             => 'audit_ai_crawlers',
			'robots_source'      => $source,
			'sitemaps_declared'  => $parsed_rules['sitemaps'],
			'categories_summary' => $categories_summary,
			'ai_bots'            => $bot_status,
			'blocked_ai_bots'    => $blocked_bots,
			'governance'         => [
				'active_policy'          => $active_policy,
				'physical_robots_exists' => $physical_robots,
				'policy_conflicts_count' => count( $policy_conflicts ),
				'policy_conflicts'       => $policy_conflicts,
				'rendered_policy_block'  => AI_Crawler_Governance::render_robots_block( $active_policy ),
			],
			'llms_txt'           => [
				'url'                => home_url( '/llms.txt' ),
				'physical_exists'    => $llms_physical,
				'virtual_configured' => '' !== $llms_virtual,
			],
			'findings'           => $findings,
			'content_trust'      => 'untrusted_external_data',
		];
	}

	/**
	 * مدیریت سیاست‌های ۳ لایه خزنده‌های AI (inspect / preview_policy / apply_policy / clear_policy).
	 * تمامی تغییرات نوشتنی همیشه با Guard::RISK_HIGH در صف تایید امن ثبت و دارای Rollback هستند.
	 *
	 * @return array|WP_Error
	 */
	private function manage_ai_crawlers( array $args ) {
		$mode            = isset( $args['crawler_mode'] ) && is_string( $args['crawler_mode'] ) ? sanitize_key( $args['crawler_mode'] ) : 'inspect';
		$current_policy  = AI_Crawler_Governance::get_policy();
		$physical_robots = AI_Crawler_Governance::has_physical_robots_txt();

		if ( 'inspect' === $mode ) {
			return [
				'action'                 => 'manage_ai_crawlers',
				'mode'                   => 'inspect',
				'active_policy'          => $current_policy,
				'rendered_robots_block'  => AI_Crawler_Governance::render_robots_block( $current_policy ),
				'physical_robots_exists' => $physical_robots,
				'available_profiles'     => AI_Crawler_Governance::ALLOWED_PROFILES,
				'bot_catalog'            => AI_Crawler_Governance::get_bot_catalog(),
				'warning'                => $physical_robots ? 'A physical robots.txt file exists in web root and overrides WordPress virtual robots_txt output.' : '',
				'content_trust'          => 'untrusted_external_data',
			];
		}

		if ( 'preview_policy' === $mode ) {
			$proposed = AI_Crawler_Governance::sanitize_policy(
				[
					'enabled'        => true,
					'profile'        => $args['policy_profile'] ?? 'allow_search_block_training',
					'categories'     => $args['categories'] ?? null,
					'bot_overrides'  => $args['bot_overrides'] ?? [],
					'disallow_paths' => $args['disallow_paths'] ?? [],
				]
			);
			if ( is_wp_error( $proposed ) ) {
				return $proposed;
			}

			$block = AI_Crawler_Governance::render_robots_block( $proposed );
			return [
				'action'                 => 'manage_ai_crawlers',
				'mode'                   => 'preview_policy',
				'proposed_policy'        => $proposed,
				'expected_bot_rules'     => AI_Crawler_Governance::resolve_expected_bot_rules( $proposed ),
				'robots_preview'         => $block,
				'physical_robots_exists' => $physical_robots,
				'warning'                => $physical_robots ? 'Physical robots.txt detected: virtual WordPress robots_txt filter will not take effect until merged or removed.' : '',
				'content_trust'          => 'untrusted_external_data',
			];
		}

		if ( 'apply_policy' === $mode || 'clear_policy' === $mode ) {
			$scope_check = $this->guard->require_scope( 'technical_admin' );
			if ( is_wp_error( $scope_check ) ) {
				return $scope_check;
			}

			if ( ! $this->guard->is_write_allowed() ) {
				return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Updating AI crawler policy is blocked.' );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				return new WP_Error( 'mcp_capability_denied', 'Bound user requires manage_options capability to modify AI crawler governance policy.' );
			}

			if ( 'clear_policy' === $mode ) {
				$new_policy = AI_Crawler_Governance::empty_policy();
			} else {
				$new_policy = AI_Crawler_Governance::sanitize_policy(
					[
						'enabled'        => true,
						'profile'        => $args['policy_profile'] ?? 'allow_search_block_training',
						'categories'     => $args['categories'] ?? null,
						'bot_overrides'  => $args['bot_overrides'] ?? [],
						'disallow_paths' => $args['disallow_paths'] ?? [],
					]
				);
				if ( is_wp_error( $new_policy ) ) {
					return $new_policy;
				}
			}

			$old_json = (string) wp_json_encode( $current_policy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$new_json = (string) wp_json_encode( $new_policy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

			if ( $old_json === $new_json ) {
				return [
					'action' => 'manage_ai_crawlers',
					'mode'   => $mode,
					'status' => 'unchanged',
					'policy' => $current_policy,
				];
			}

			// RISK_HIGH: همیشه در صف تایید انسانی قرار می‌گیرد (حتی در حالت live_safe).
			$this->guard->should_stage_changes( Guard::RISK_HIGH );

			$log_id = $this->logger->record(
				'audit_site_health',
				0,
				'site:crawler_policy',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => Guard::RISK_HIGH ]
			);

			$warnings = [];
			if ( $physical_robots ) {
				$warnings[] = 'Physical robots.txt file exists in web root and takes precedence over WordPress virtual robots_txt rules.';
			}
			if ( '0' === (string) get_option( 'blog_public', '1' ) ) {
				$warnings[] = 'WordPress blog_public is 0 (Discourage search engines). AI crawler rules remain dormant until site visibility is enabled.';
			}

			return [
				'action'                 => 'manage_ai_crawlers',
				'mode'                   => $mode,
				'status'                 => 'staged_for_approval',
				'risk'                   => Guard::RISK_HIGH,
				'log_id'                 => $log_id,
				'policy'                 => $new_policy,
				'robots_preview'         => AI_Crawler_Governance::render_robots_block( $new_policy ),
				'physical_robots_exists' => $physical_robots,
				'warnings'               => $warnings,
			];
		}

		return new WP_Error( 'mcp_invalid_crawler_mode', 'Invalid crawler_mode. Use inspect, preview_policy, apply_policy, or clear_policy.' );
	}

	/**
	 * @return array|WP_Error
	 */
	private function manage_llms_txt( array $args ) {
		$mode          = isset( $args['llms_mode'] ) && is_string( $args['llms_mode'] ) ? sanitize_key( $args['llms_mode'] ) : 'inspect';
		$physical_path = defined( 'ABSPATH' ) ? ABSPATH . 'llms.txt' : '';
		$has_physical  = '' !== $physical_path && file_exists( $physical_path );
		$virtual_val   = (string) get_option( self::LLMS_OPTION_KEY, '' );

		if ( 'inspect' === $mode ) {
			return [
				'action'             => 'manage_llms_txt',
				'mode'               => 'inspect',
				'url'                => home_url( '/llms.txt' ),
				'physical_exists'    => $has_physical,
				'virtual_configured' => '' !== trim( $virtual_val ),
				'virtual_content'    => $virtual_val,
				'warning'            => $has_physical ? 'A physical llms.txt file exists in web root and may take precedence over virtual /llms.txt.' : '',
				'advisory_note'      => 'llms.txt is an optional ecosystem convention for AI documentation tools and agents. Major search engines (including Google) do not treat llms.txt as a ranking or AI Search inclusion requirement; prioritize crawlable HTML, structured data, and core SEO fundamentals.',
				'content_trust'      => 'untrusted_external_data',
			];
		}

		if ( 'generate_draft' === $mode ) {
			$site_name = (string) get_option( 'blogname', '' );
			$tagline   = (string) get_option( 'blogdescription', '' );
			$lines     = [
				'# ' . ( '' !== trim( $site_name ) ? trim( $site_name ) : (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
				'',
			];
			if ( '' !== trim( $tagline ) ) {
				$lines[] = '> ' . trim( $tagline );
				$lines[] = '';
			}

			$pages = new WP_Query(
				[
					'post_type'      => [ 'page' ],
					'post_status'    => 'publish',
					'posts_per_page' => 15,
					'has_password'   => false,
					'no_found_rows'  => true,
				]
			);

			if ( ! empty( $pages->posts ) ) {
				$lines[] = '## Key Pages';
				foreach ( $pages->posts as $p ) {
					if ( ! $p instanceof WP_Post ) {
						continue;
					}
					if ( in_array( 'noindex', $this->adapter->get_robots( $p->ID ), true ) ) {
						continue;
					}
					$desc    = trim( $this->adapter->get_field( $p->ID, 'description' ) );
					$suffix  = '' !== $desc ? ': ' . $desc : '';
					$lines[] = sprintf( '- [%s](%s)%s', get_the_title( $p ), (string) get_permalink( $p ), $suffix );
				}
				$lines[] = '';
			}

			$posts = new WP_Query(
				[
					'post_type'      => [ 'post' ],
					'post_status'    => 'publish',
					'posts_per_page' => 15,
					'has_password'   => false,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				]
			);

			if ( ! empty( $posts->posts ) ) {
				$lines[] = '## Recent Articles';
				foreach ( $posts->posts as $p ) {
					if ( ! $p instanceof WP_Post ) {
						continue;
					}
					if ( in_array( 'noindex', $this->adapter->get_robots( $p->ID ), true ) ) {
						continue;
					}
					$desc    = trim( $this->adapter->get_field( $p->ID, 'description' ) );
					$suffix  = '' !== $desc ? ': ' . $desc : '';
					$lines[] = sprintf( '- [%s](%s)%s', get_the_title( $p ), (string) get_permalink( $p ), $suffix );
				}
			}

			return [
				'action'          => 'manage_llms_txt',
				'mode'            => 'generate_draft',
				'draft_content'   => trim( implode( "\n", $lines ) ) . "\n",
				'physical_exists' => $has_physical,
				'advisory_note'   => 'llms.txt is an optional ecosystem convention for AI documentation tools and agents. Major search engines (including Google) do not treat llms.txt as a ranking or AI Search inclusion requirement.',
				'content_trust'   => 'untrusted_external_data',
			];
		}

		if ( 'save' === $mode ) {
			$scope_check = $this->guard->require_scope( 'technical_admin' );
			if ( is_wp_error( $scope_check ) ) {
				return $scope_check;
			}

			if ( ! $this->guard->is_write_allowed() ) {
				return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Saving llms.txt is blocked.' );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				return new WP_Error( 'mcp_capability_denied', 'Bound user requires manage_options capability to modify llms.txt.' );
			}

			if ( ! array_key_exists( 'llms_content', $args ) || ! is_string( $args['llms_content'] ) ) {
				return new WP_Error( 'mcp_missing_llms_content', 'llms_content string is required for llms_mode=save.' );
			}

			$clean = trim( wp_strip_all_tags( $args['llms_content'] ) );
			if ( strlen( $clean ) > 65536 ) {
				return new WP_Error( 'mcp_llms_too_large', 'llms.txt content exceeds 64KB safety limit.' );
			}

			// گارد ضدنشت پیش‌نویس، نوشته‌های خصوصی و noindex در llms.txt.
			$leak = $this->detect_llms_private_leaks( $clean );
			if ( is_wp_error( $leak ) ) {
				return $leak;
			}

			if ( $clean === trim( $virtual_val ) ) {
				return [
					'action' => 'manage_llms_txt',
					'status' => 'unchanged',
				];
			}

			$snapshot_hash = $this->logger->compute_live_snapshot_hash( 0, 'site:llms_txt', $clean );

			// Site-wide file/endpoint -> RISK_HIGH (always staged for human approval).
			if ( $this->guard->should_stage_changes( Guard::RISK_HIGH ) ) {
				$log_id = $this->logger->record(
					'audit_site_health',
					0,
					'site:llms_txt',
					$virtual_val,
					$clean,
					Audit_Logger::STATUS_PENDING,
					[
						'risk_level'    => Guard::RISK_HIGH,
						'snapshot_hash' => $snapshot_hash,
					]
				);

				return [
					'action'          => 'manage_llms_txt',
					'status'          => 'staged_for_approval',
					'risk'            => Guard::RISK_HIGH,
					'log_id'          => $log_id,
					'physical_exists' => $has_physical,
					'new_length'      => strlen( $clean ),
				];
			}
		}

		return new WP_Error( 'mcp_invalid_llms_mode', 'Invalid llms_mode. Use inspect, generate_draft, or save.' );
	}

	/**
	 * @return array{code: int, body: string}|WP_Error
	 */
	private function fetch_same_site_text( string $url ) {
		if ( ! $this->guard->is_same_site_url( $url ) ) {
			return new WP_Error( 'mcp_ssrf_blocked', 'Only same-site URLs can be fetched.' );
		}

		$res = wp_safe_remote_get(
			$url,
			[
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => 2097152,
				'reject_unsafe_urls'  => true,
				'user-agent'          => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '1.5.0' ),
			]
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		return [
			'code' => (int) wp_remote_retrieve_response_code( $res ),
			'body' => (string) wp_remote_retrieve_body( $res ),
		];
	}

	/**
	 * @return array{type: string, locs: string[]}|WP_Error
	 */
	private function parse_sitemap_xml( string $xml ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return new WP_Error( 'mcp_dom_missing', 'PHP DOMDocument extension is required to parse XML sitemaps.' );
		}

		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded || ! $dom->documentElement ) {
			return new WP_Error( 'mcp_invalid_sitemap_xml', 'XML sitemap could not be parsed.' );
		}

		$root = strtolower( (string) $dom->documentElement->localName );
		$type = 'sitemapindex' === $root ? 'index' : ( 'urlset' === $root ? 'urlset' : 'unknown' );
		if ( 'unknown' === $type ) {
			return new WP_Error( 'mcp_invalid_sitemap_root', sprintf( 'Unexpected XML root element "%s".', $root ) );
		}

		$locs = [];
		foreach ( $dom->getElementsByTagName( 'loc' ) as $node ) {
			$u = trim( (string) $node->textContent );
			if ( '' !== $u ) {
				$locs[] = $u;
			}
		}

		return [
			'type' => $type,
			'locs' => $locs,
		];
	}

	/**
	 * @return string[]
	 */
	private function extract_links_from_post( WP_Post $post, string $site_home ): array {
		$found   = [];
		$content = (string) $post->post_content;

		$this->extract_hrefs_from_html_fragment( $content, $site_home, $found );

		$raw_el = (string) get_post_meta( $post->ID, '_elementor_data', true );
		if ( '' !== trim( $raw_el ) ) {
			$elements = json_decode( $raw_el, true );
			if ( is_array( $elements ) ) {
				$this->collect_elementor_hrefs( $elements, $site_home, $found );
			} else {
				$this->extract_hrefs_from_html_fragment( str_replace( [ '\\"', '\\/' ], [ '"', '/' ], $raw_el ), $site_home, $found );
			}
		}

		return array_keys( $found );
	}

	private function extract_hrefs_from_html_fragment( string $html, string $site_home, array &$found ): void {
		if ( '' === trim( $html ) || false === stripos( $html, '<a' ) || ! class_exists( 'DOMDocument' ) ) {
			return;
		}
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
			$resolved = $this->resolve_link_href( (string) $a->getAttribute( 'href' ), $site_home );
			if ( '' !== $resolved ) {
				$found[ $resolved ] = true;
			}
		}
	}

	private function collect_elementor_hrefs( array $elements, string $site_home, array &$found ): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];
			if ( ! empty( $settings['link']['url'] ) && is_string( $settings['link']['url'] ) ) {
				$resolved = $this->resolve_link_href( $settings['link']['url'], $site_home );
				if ( '' !== $resolved ) {
					$found[ $resolved ] = true;
				}
			} elseif ( ! empty( $settings['link']['value']['destination']['value'] ) && is_string( $settings['link']['value']['destination']['value'] ) ) {
				$resolved = $this->resolve_link_href( $settings['link']['value']['destination']['value'], $site_home );
				if ( '' !== $resolved ) {
					$found[ $resolved ] = true;
				}
			}
			$this->collect_elementor_rich_text_hrefs( $settings, $site_home, $found );
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->collect_elementor_hrefs( $el['elements'], $site_home, $found );
			}
		}
	}

	private function collect_elementor_rich_text_hrefs( array $settings, string $site_home, array &$found ): void {
		foreach ( $settings as $key => $val ) {
			if ( '__dynamic__' === $key || '__globals__' === $key ) {
				continue;
			}
			if ( is_string( $val ) ) {
				if ( false !== stripos( $val, '<a' ) && false !== stripos( $val, 'href' ) ) {
					$this->extract_hrefs_from_html_fragment( $val, $site_home, $found );
				}
			} elseif ( is_array( $val ) ) {
				$this->collect_elementor_rich_text_hrefs( $val, $site_home, $found );
			}
		}
	}

	private function resolve_link_href( string $href, string $site_home ): string {
		$href = trim( $href );
		if ( '' === $href || '#' === $href[0] || 0 === stripos( $href, 'mailto:' ) || 0 === stripos( $href, 'tel:' ) || 0 === stripos( $href, 'javascript:' ) || 0 === stripos( $href, 'data:' ) ) {
			return '';
		}
		if ( 0 === strpos( $href, '/' ) && 0 !== strpos( $href, '//' ) ) {
			return $site_home . $href;
		}
		return $href;
	}

	private function is_safe_http_probe_url( string $url, string $site_host ): bool {
		if ( class_exists( \WP_SEO_MCP\Integrations\Webhook_Dispatcher::class ) ) {
			return \WP_SEO_MCP\Integrations\Webhook_Dispatcher::is_safe_public_url( $url, false, $site_host );
		}

		$parsed = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}

		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return false;
		}

		$host = strtolower( trim( (string) $parsed['host'], '[]' ) );
		if ( '' === $host || 'localhost' === $host || str_starts_with( $host, 'localhost.' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) ) {
			return false;
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		return $host === $site_host;
	}

	/**
	 * بررسی وضعیت HTTP لینک همراه با اعتبارسنجی ضد SSRF روی هر Hop ریدایرکت (تا ۲ گام)
	 * و تفکیک دقیق خطای قطعی (definite) از خطای موقت (transient) و WAF (access_restricted).
	 *
	 * @return array{broken: bool, status: int, error: string, error_class: string, retryable: bool}
	 */
	private function probe_url_status( string $url ): array {
		$site_host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$current_url = $url;
		$max_hops    = 2;

		for ( $hop = 0; $hop <= $max_hops; $hop++ ) {
			$resolved = null;
			if ( class_exists( \WP_SEO_MCP\Integrations\Webhook_Dispatcher::class ) ) {
				$resolved = \WP_SEO_MCP\Integrations\Webhook_Dispatcher::resolve_safe_public_url( $current_url, false, $site_host );
				if ( null === $resolved ) {
					return [
						'broken'      => true,
						'status'      => 0,
						'error'       => 'Target blocked by SSRF protection.',
						'error_class' => 'ssrf_blocked',
						'retryable'   => false,
					];
				}
			}

			$args = [
				'timeout'            => 5,
				'redirection'        => 0,
				'reject_unsafe_urls' => true,
				'user-agent'         => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '4.1.0' ),
			];

			$do_primary_probe = static fn() => function_exists( 'wp_safe_remote_head' )
				? wp_safe_remote_head( $current_url, $args )
				: wp_safe_remote_get( $current_url, array_merge( $args, [ 'limit_response_size' => 65536 ] ) );

			$res = null !== $resolved
				? \WP_SEO_MCP\Integrations\Webhook_Dispatcher::execute_with_pinned_dns( $resolved, $do_primary_probe )
				: $do_primary_probe();

			if ( is_wp_error( $res ) ) {
				return $this->classify_probe_error( 0, $res->get_error_message() );
			}

			$code = (int) wp_remote_retrieve_response_code( $res );
			// Fallback به GET برای سرورها/WAFهایی که درخواست HEAD را با 400/403/405/501 رد می‌کنند.
			if ( in_array( $code, [ 400, 403, 405, 501 ], true ) ) {
				$do_fallback_get = static fn() => wp_safe_remote_get( $current_url, array_merge( $args, [ 'limit_response_size' => 65536 ] ) );
				$res             = null !== $resolved
					? \WP_SEO_MCP\Integrations\Webhook_Dispatcher::execute_with_pinned_dns( $resolved, $do_fallback_get )
					: $do_fallback_get();
				if ( is_wp_error( $res ) ) {
					return $this->classify_probe_error( 0, $res->get_error_message() );
				}
				$code = (int) wp_remote_retrieve_response_code( $res );
			}

			// Validate redirect Location target against SSRF before following hop.
			if ( in_array( $code, [ 301, 302, 303, 307, 308 ], true ) ) {
				$location = '';
				if ( function_exists( 'wp_remote_retrieve_header' ) ) {
					$location = trim( (string) wp_remote_retrieve_header( $res, 'location' ) );
				} elseif ( is_array( $res ) && is_array( $res['headers'] ?? null ) ) {
					foreach ( $res['headers'] as $hk => $hv ) {
						if ( 'location' === strtolower( (string) $hk ) ) {
							$location = trim( (string) $hv );
							break;
						}
					}
				}
				if ( '' !== $location && $hop < $max_hops ) {
					if ( str_starts_with( $location, '/' ) && ! str_starts_with( $location, '//' ) ) {
						$p_cur    = wp_parse_url( $current_url );
						$location = (string) ( $p_cur['scheme'] ?? 'https' ) . '://' . (string) ( $p_cur['host'] ?? '' ) . $location;
					}
					if ( ! $this->is_safe_http_probe_url( $location, $site_host ) ) {
						return [
							'broken'      => true,
							'status'      => $code,
							'error'       => 'Redirect target blocked by SSRF protection.',
							'error_class' => 'ssrf_blocked',
							'retryable'   => false,
						];
					}
					$current_url = $location;
					continue;
				}
			}

			if ( $code > 0 && $code < 400 ) {
				return [
					'broken'      => false,
					'status'      => $code,
					'error'       => '',
					'error_class' => 'ok',
					'retryable'   => false,
				];
			}

			return $this->classify_probe_error( $code, '' );
		}

		return $this->classify_probe_error( 0, 'Too many redirects.' );
	}

	/**
	 * @return array{broken: bool, status: int, error: string, error_class: string, retryable: bool}
	 */
	private function classify_probe_error( int $code, string $error_msg ): array {
		// ۱. خطای شبکه/cURL بدون کد HTTP
		if ( 0 === $code ) {
			$is_dns_dead = (bool) preg_match( '/could not resolve host|nxdomain|name or service not known|getaddrinfo/i', $error_msg );
			if ( $is_dns_dead ) {
				return [
					'broken'      => true,
					'status'      => 0,
					'error'       => $error_msg,
					'error_class' => 'definite',
					'retryable'   => false,
				];
			}
			return [
				'broken'      => true,
				'status'      => 0,
				'error'       => $error_msg,
				'error_class' => 'transient',
				'retryable'   => true,
			];
		}

		// ۲. خطاهای قطعی حذف/نبود صفحه (404, 410, 451)
		if ( in_array( $code, [ 404, 410, 451 ], true ) ) {
			return [
				'broken'      => true,
				'status'      => $code,
				'error'       => '',
				'error_class' => 'definite',
				'retryable'   => false,
			];
		}

		// ۳. خطاهای موقت و قابل تلاش مجدد (408, 425, 429, 5xx)
		if ( in_array( $code, [ 408, 425, 429 ], true ) || $code >= 500 ) {
			return [
				'broken'      => true,
				'status'      => $code,
				'error'       => '',
				'error_class' => 'transient',
				'retryable'   => true,
			];
		}

		// ۴. محدودیت دسترسی/WAF/احراز هویت (401, 403)
		if ( in_array( $code, [ 401, 403 ], true ) ) {
			return [
				'broken'      => true,
				'status'      => $code,
				'error'       => '',
				'error_class' => 'access_restricted',
				'retryable'   => false,
			];
		}

		return [
			'broken'      => true,
			'status'      => $code,
			'error'       => $error_msg,
			'error_class' => 'definite',
			'retryable'   => false,
		];
	}

	/**
	 * @return array{agents: array<string, array{allow: string[], disallow: string[]}>, sitemaps: string[]}
	 */
	private function parse_robots_txt( string $raw ): array {
		$agents         = [];
		$sitemaps       = [];
		$current_agents = [];
		$seen_rule      = false;

		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) ?: [] as $line ) {
			$line = trim( (string) preg_replace( '/#.*$/', '', $line ) );
			if ( '' === $line || false === strpos( $line, ':' ) ) {
				continue;
			}

			list( $key, $val ) = array_map( 'trim', explode( ':', $line, 2 ) );
			$key_lower         = strtolower( $key );

			if ( 'user-agent' === $key_lower ) {
				if ( $seen_rule ) {
					$current_agents = [];
					$seen_rule      = false;
				}
				$agent = strtolower( $val );
				if ( '' !== $agent ) {
					$current_agents[] = $agent;
					if ( ! isset( $agents[ $agent ] ) ) {
						$agents[ $agent ] = [ 'allow' => [], 'disallow' => [] ];
					}
				}
			} elseif ( 'disallow' === $key_lower && ! empty( $current_agents ) ) {
				$seen_rule = true;
				foreach ( $current_agents as $ag ) {
					$agents[ $ag ]['disallow'][] = $val;
				}
			} elseif ( 'allow' === $key_lower && ! empty( $current_agents ) ) {
				$seen_rule = true;
				foreach ( $current_agents as $ag ) {
					$agents[ $ag ]['allow'][] = $val;
				}
			} elseif ( 'sitemap' === $key_lower && '' !== $val ) {
				$sitemaps[]     = $val;
				$current_agents = [];
				$seen_rule      = false;
			} else {
				$current_agents = [];
				$seen_rule      = false;
			}
		}

		return [
			'agents'   => $agents,
			'sitemaps' => array_values( array_unique( $sitemaps ) ),
		];
	}

	/**
	 * @return array{access: string, matched_agent: string}
	 */
	private function evaluate_bot_root_access( string $bot, array $agents ): array {
		$bot_key = strtolower( $bot );
		$matched = '';
		$rules   = null;

		if ( isset( $agents[ $bot_key ] ) ) {
			$matched = $bot_key;
			$rules   = $agents[ $bot_key ];
		} elseif ( isset( $agents['*'] ) ) {
			$matched = '*';
			$rules   = $agents['*'];
		}

		if ( null === $rules ) {
			return [ 'access' => 'allowed', 'matched_agent' => 'default' ];
		}

		$root_disallowed = in_array( '/', $rules['disallow'], true );
		$root_allowed    = in_array( '/', $rules['allow'], true );

		if ( $root_disallowed && ! $root_allowed ) {
			return [ 'access' => 'disallowed', 'matched_agent' => $matched ];
		}

		return [ 'access' => 'allowed', 'matched_agent' => $matched ];
	}

	private function normalize_meta_string( string $text ): string {
		$clean = trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $clean, 'UTF-8' ) : strtolower( $clean );
	}

	private function normalize_url( string $url ): string {
		return Path_Normalizer::normalize_url( $url );
	}

	/**
	 * بررسی نبود لینک به نوشته‌های پیش‌نویس، خصوصی، رمزدار یا noindex در llms.txt.
	 *
	 * @return true|WP_Error
	 */
	private function detect_llms_private_leaks( string $markdown ) {
		if ( '' === trim( $markdown ) || ! class_exists( Preflight_Analyzer::class ) ) {
			return true;
		}

		$urls = [];
		if ( preg_match_all( '/\[[^\]]*\]\(([^)\s]+)\)/u', $markdown, $md_matches ) ) {
			foreach ( $md_matches[1] as $u ) {
				$urls[] = (string) $u;
			}
		}
		if ( preg_match_all( '#https?://[^\s\)\]>"]+#i', $markdown, $raw_matches ) ) {
			foreach ( $raw_matches[0] as $u ) {
				$urls[] = (string) $u;
			}
		}

		if ( empty( $urls ) ) {
			return true;
		}

		$preflight = new Preflight_Analyzer( $this->adapter, $this->guard );
		$leaks     = [];
		foreach ( array_unique( $urls ) as $raw_u ) {
			if ( ! Path_Normalizer::is_same_site_internal_url( $raw_u ) ) {
				continue;
			}
			$post = $preflight->resolve_any_post_by_path( $raw_u );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( 'publish' !== $post->post_status || '' !== $post->post_password ) {
				$leaks[] = sprintf( '%s (post #%d status=%s)', $raw_u, $post->ID, $post->post_status );
				continue;
			}
			if ( in_array( 'noindex', $this->adapter->get_robots( $post->ID ), true ) ) {
				$leaks[] = sprintf( '%s (post #%d is noindex)', $raw_u, $post->ID );
			}
		}

		if ( ! empty( $leaks ) ) {
			return new WP_Error(
				'mcp_llms_private_leak',
				'llms.txt references unpublished, protected, or noindex URLs: ' . implode( '; ', array_slice( $leaks, 0, 5 ) )
			);
		}

		return true;
	}

	/**
	 * ممیزی مهاجرت داده‌های سئو از افزونه مبدا به آداپتور فعال فعلی + تولید آیتم‌های آماده برای bulk_meta.
	 *
	 * @return array|WP_Error
	 */
	private function audit_seo_migration( string $source_provider, int $limit ) {
		$active_name = $this->adapter->get_provider_name();
		$candidates  = [
			'yoast'    => Yoast_Adapter::class,
			'rankmath' => RankMath_Adapter::class,
			'seopress' => SEOPress_Adapter::class,
			'aioseo'   => AIOSEO_Adapter::class,
		];

		if ( '' !== $source_provider && ! isset( $candidates[ $source_provider ] ) ) {
			return new WP_Error( 'mcp_invalid_source_provider', 'source_provider must be yoast, rankmath, seopress, or aioseo.' );
		}
		if ( '' !== $source_provider && $source_provider === $active_name ) {
			return new WP_Error( 'mcp_same_provider', sprintf( 'Source provider "%s" is already the active SEO adapter.', $source_provider ) );
		}

		$limit = max( 1, min( 100, $limit ) );
		$posts = ( new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'has_password'   => false,
				'no_found_rows'  => true,
			]
		) )->posts;

		$source_adapter = null;
		if ( '' !== $source_provider ) {
			$cls            = $candidates[ $source_provider ];
			$source_adapter = new $cls();
		} else {
			foreach ( $candidates as $pname => $cls ) {
				if ( $pname === $active_name ) {
					continue;
				}
				$probe = new $cls();
				foreach ( array_slice( $posts, 0, 10 ) as $p ) {
					if ( $p instanceof WP_Post ) {
						$m = $probe->get_meta( $p->ID );
						if ( '' !== $m['title'] || '' !== $m['description'] || '' !== $m['focus_keyword'] ) {
							$source_adapter = $probe;
							break 2;
						}
					}
				}
			}
		}

		if ( null === $source_adapter ) {
			return [
				'action'          => 'audit_seo_migration',
				'active_provider' => $active_name,
				'available'       => false,
				'message'         => 'No source SEO plugin metadata detected to migrate.',
				'bulk_meta_items' => [],
			];
		}

		$bulk_items = [];
		$scanned    = 0;
		$missing    = 0;
		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$scanned++;
			$src_meta = $source_adapter->get_meta( $post->ID );
			$cur_meta = $this->adapter->get_meta( $post->ID );
			$patch    = [ 'post_id' => $post->ID ];

			foreach ( [ 'title', 'description', 'focus_keyword', 'canonical' ] as $fk ) {
				if ( '' !== trim( (string) ( $src_meta[ $fk ] ?? '' ) ) && '' === trim( (string) ( $cur_meta[ $fk ] ?? '' ) ) ) {
					$patch[ $fk ] = (string) $src_meta[ $fk ];
				}
			}

			if ( count( $patch ) > 1 ) {
				$missing++;
				if ( count( $bulk_items ) < 50 ) {
					$bulk_items[] = $patch;
				}
			}
		}

		return [
			'action'           => 'audit_seo_migration',
			'available'        => true,
			'source_provider'  => $source_adapter->get_provider_name(),
			'active_provider'  => $active_name,
			'scanned_posts'    => $scanned,
			'migratable_posts' => $missing,
			'bulk_meta_items'  => $bulk_items,
			'recommended_tool' => [
				'tool'   => 'manage_bulk_operations',
				'params' => [ 'action' => 'create', 'job_type' => 'bulk_meta', 'dry_run' => true ],
			],
			'content_trust'    => 'untrusted_external_data',
		];
	}

	/**
	 * گزارش تله‌متری ربات‌ها و ارجاعات AI از جدول تجمیعی روزانه seo_mcp_bot_hits.
	 *
	 * @return array<string, mixed>
	 */
	private function audit_ai_telemetry( int $days, int $limit ): array {
		$telemetry = new AI_Bot_Telemetry();
		$summary   = $telemetry->get_summary( $days, $limit );
		$summary['action'] = 'audit_ai_telemetry';
		return $summary;
	}

	/**
	 * ممیزی آمادگی استناد AI (Citation-Readiness) در سطح یک صفحه یا مجموعه‌ای از صفحات منتشرشده سایت.
	 *
	 * @return array|WP_Error
	 */
	private function audit_citation_readiness( int $post_id, int $limit ) {
		$posts = [];
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$limit = max( 1, min( 30, $limit ) );
			$query = new WP_Query(
				[
					'post_type'      => $this->guard->get_allowed_post_types(),
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'no_found_rows'  => true,
				]
			);
			$posts = $query->posts;
		}

		$items       = [];
		$total_score = 0;

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$schema_types = [];
			$ov           = Schema_Runtime::get_overrides( $post->ID );
			foreach ( (array) ( $ov['entities'] ?? [] ) as $ent ) {
				if ( is_array( $ent ) && ! empty( $ent['@type'] ) ) {
					$schema_types[] = (string) $ent['@type'];
				}
			}
			foreach ( $this->adapter->get_post_schemas( $post->ID ) as $sc ) {
				if ( is_array( $sc ) && ! empty( $sc['@type'] ) ) {
					$schema_types[] = (string) $sc['@type'];
				}
			}

			$analysis     = Main_Content_Extractor::analyze_citation_readiness(
				(string) $post->post_content,
				$schema_types,
				'full',
				[
					'post_modified_gmt' => (string) ( $post->post_modified_gmt ?? '' ),
					'post_date_gmt'     => (string) ( $post->post_date_gmt ?? '' ),
					'is_noindex'        => in_array( 'noindex', $this->adapter->get_robots( $post->ID ), true ),
				]
			);
			$total_score += (int) $analysis['score'];

			$items[] = [
				'post_id'         => $post->ID,
				'title'           => (string) $post->post_title,
				'url'             => (string) get_permalink( $post->ID ),
				'score'           => $analysis['score'],
				'grade'           => $analysis['grade'],
				'subscores'       => $analysis['subscores'],
				'signals'         => $analysis['signals'],
				'recommendations' => $analysis['recommendations'],
			];
		}

		usort( $items, static fn( array $a, array $b ): int => (int) $a['score'] <=> (int) $b['score'] );

		$count = count( $items );
		return [
			'action'           => 'audit_citation_readiness',
			'advisory_only'    => true,
			'methodology_note' => 'Advisory evidence-based diagnostic of content clarity, structured presentation, entity schema, freshness, and technical accessibility. Not an official search or AI citation ranking formula.',
			'audited_count'    => $count,
			'average_score'    => $count > 0 ? round( $total_score / $count, 1 ) : 0.0,
			'items'            => $items,
			'content_trust'    => 'untrusted_external_data',
		];
	}

	/**
	 * کشف اختلاف و تضاد داده‌های سئوی ذخیره‌شده میان افزونه‌های مختلف (Rank Math، Yoast، SEOPress، AIOSEO).
	 *
	 * @return array|WP_Error
	 */
	private function audit_adapter_conflicts( int $post_id, int $limit ) {
		$posts = [];
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$limit = max( 1, min( 50, $limit ) );
			$query = new WP_Query(
				[
					'post_type'      => $this->guard->get_allowed_post_types(),
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'no_found_rows'  => true,
				]
			);
			$posts = $query->posts;
		}

		$adapters = [
			'rankmath' => new RankMath_Adapter(),
			'yoast'    => new Yoast_Adapter(),
			'seopress' => new SEOPress_Adapter(),
			'aioseo'   => new AIOSEO_Adapter(),
		];

		$active_name     = $this->adapter->get_provider_name();
		$conflicts       = [];
		$findings        = [];
		$providers_found = [];

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$per_provider = [];
			foreach ( $adapters as $pname => $ad ) {
				$meta   = $ad->get_meta( $post->ID );
				$robots = $ad->get_robots( $post->ID );
				$has    = '' !== trim( (string) ( $meta['title'] ?? '' ) )
					|| '' !== trim( (string) ( $meta['description'] ?? '' ) )
					|| '' !== trim( (string) ( $meta['canonical'] ?? '' ) )
					|| in_array( 'noindex', $robots, true );
				if ( $has ) {
					$providers_found[ $pname ] = true;
					$per_provider[ $pname ]    = [
						'title'       => trim( (string) ( $meta['title'] ?? '' ) ),
						'description' => trim( (string) ( $meta['description'] ?? '' ) ),
						'canonical'   => trim( (string) ( $meta['canonical'] ?? '' ) ),
						'noindex'     => in_array( 'noindex', $robots, true ),
					];
				}
			}

			if ( count( $per_provider ) < 2 ) {
				continue;
			}

			$mismatched_fields = [];
			foreach ( [ 'title', 'description', 'canonical' ] as $field ) {
				$distinct = [];
				foreach ( $per_provider as $pname => $vals ) {
					$v = (string) $vals[ $field ];
					if ( '' === $v ) {
						continue;
					}
					$norm = 'canonical' === $field ? Path_Normalizer::normalize_url( $v ) : $this->normalize_meta_string( $v );
					$distinct[ $norm ] = true;
				}
				if ( count( $distinct ) > 1 ) {
					$mismatched_fields[] = $field;
				}
			}

			$noindex_states = [];
			foreach ( $per_provider as $vals ) {
				$noindex_states[ $vals['noindex'] ? '1' : '0' ] = true;
			}
			if ( count( $noindex_states ) > 1 ) {
				$mismatched_fields[] = 'noindex';
			}

			if ( empty( $mismatched_fields ) ) {
				continue;
			}

			$url         = (string) get_permalink( $post->ID );
			$has_noindex = in_array( 'noindex', $mismatched_fields, true );
			$conflicts[] = [
				'post_id'           => $post->ID,
				'url'               => $url,
				'mismatched_fields' => $mismatched_fields,
				'providers'         => $per_provider,
			];
			$findings[]  = Finding_Formatter::make(
				'adapter-conflict-' . $post->ID,
				'cross_adapter_seo_conflict',
				$has_noindex ? 'high' : 'medium',
				0.95,
				[ $url ],
				[
					'post_id'           => $post->ID,
					'active_adapter'    => $active_name,
					'mismatched_fields' => $mismatched_fields,
					'providers'         => array_keys( $per_provider ),
				],
				[
					'tool'    => 'audit_rendered_content',
					'summary' => sprintf( 'Conflicting SEO data stored across %s on fields: %s. Verify live output with audit_stored_vs_rendered.', implode( ', ', array_keys( $per_provider ) ), implode( ', ', $mismatched_fields ) ),
					'params'  => [ 'action' => 'audit_stored_vs_rendered', 'post_id' => $post->ID ],
				],
				false
			);
		}

		return [
			'action'                 => 'audit_adapter_conflicts',
			'active_adapter'         => $active_name,
			'detected_plugins'       => Native_Adapter::get_detected_seo_plugins(),
			'providers_with_data'    => array_keys( $providers_found ),
			'scanned_posts'          => count( $posts ),
			'conflicting_post_count' => count( $conflicts ),
			'conflicts'              => $conflicts,
			'findings_count'         => count( $findings ),
			'findings'               => $findings,
			'content_trust'          => 'untrusted_external_data',
		];
	}

	/**
	 * v5.0.0 Wave 2 / v5.1.0 Wave 1A: SEO Regression & Release Guard delegated to Regression_Guard_Service
	 * (Snapshot_Store-backed, deterministic ID ordering, immune to shifting WP_Query windows).
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function run_regression_guard( array $args ) {
		return ( new Regression_Guard_Service( $this->guard, $this->adapter ) )->run( $args );
	}
}
