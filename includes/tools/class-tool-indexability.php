<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Indexability {

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private ?Content_Indexer $indexer;
	private ?Redirect_Adapter_Interface $redirect_adapter;
	private ?GSC_Client $gsc_client;

	public function __construct(
		Guard $guard,
		?SEO_Adapter_Interface $adapter = null,
		?Content_Indexer $indexer = null,
		?Redirect_Adapter_Interface $redirect_adapter = null,
		?GSC_Client $gsc_client = null
	) {
		$this->guard            = $guard;
		$this->adapter          = $adapter ?? Native_Adapter::detect_active_adapter();
		$this->indexer          = $indexer;
		$this->redirect_adapter = $redirect_adapter;
		$this->gsc_client       = $gsc_client;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_indexability_conflicts',
			'Audit WordPress site visibility (blog_public) and published posts for indexability conflicts (action=indexability_conflicts, default), or run deep Multilingual SEO Intelligence auditing bidirectional hreflang return tags, x-default, canonical alignment, and untranslated SEO meta across WPML/Polylang pairs (action=multilingual_audit).',
			[
				'type'       => 'object',
				'properties' => [
					'action'                 => [
						'type'        => 'string',
						'enum'        => [ 'indexability_conflicts', 'multilingual_audit', 'analyze_facet_surface' ],
						'default'     => 'indexability_conflicts',
						'description' => 'Operation mode: indexability_conflicts (default), multilingual_audit, or analyze_facet_surface (WooCommerce/WP facet & parameter crawl guard).',
					],
					'post_id'                => [
						'type'        => 'integer',
						'description' => 'Optional specific post ID to inspect in action=multilingual_audit.',
					],
					'limit'                  => [
						'type'        => 'integer',
						'description' => 'Maximum number of published posts to inspect (default: 50, max: 100; max 15 for multilingual_audit).',
					],
					'post_type'              => [
						'type'        => 'string',
						'description' => 'Optional allowed post type filter (e.g., post, page).',
					],
					'include_hreflang'       => [
						'type'        => 'boolean',
						'description' => 'Inspect rendered <link rel="alternate" hreflang="..."> tags on sampled pages (auto-enabled when WPML/Polylang is active).',
					],
					'include_architecture'   => [
						'type'        => 'boolean',
						'description' => 'Cross-check canonicals, redirects, and BFS click depth against the unified Site Architecture Graph when indexed (default: true).',
					],
					'include_url_inspection' => [
						'type'        => 'boolean',
						'description' => 'Opt-in live check via Google URL Inspection API (24h cached, quota-safe) on top sampled posts when GSC is configured (default: false).',
					],
					'inspection_limit'       => [
						'type'        => 'integer',
						'description' => 'Max posts to inspect via Google URL Inspection API when include_url_inspection=true (1..5, default: 3).',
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
	 * @return array<string, mixed>|\WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : 'indexability_conflicts';
		if ( 'multilingual_audit' === $action ) {
			return $this->audit_multilingual_seo( $args );
		}
		if ( 'analyze_facet_surface' === $action ) {
			return $this->analyze_facet_surface( $args );
		}

		$limit         = max( 1, min( 100, (int) ( $args['limit'] ?? 50 ) ) );
		$allowed_types = $this->guard->get_allowed_post_types();
		$post_types    = $allowed_types;

		if ( ! empty( $args['post_type'] ) && is_string( $args['post_type'] ) ) {
			$requested = sanitize_key( $args['post_type'] );
			if ( in_array( $requested, $allowed_types, true ) ) {
				$post_types = [ $requested ];
			}
		}

		$findings    = [];
		$blog_public = (string) get_option( 'blog_public', '1' );

		if ( '0' === $blog_public ) {
			$findings[] = Finding_Formatter::make(
				'site-blog-public-disabled',
				'site_discourages_search_engines',
				'critical',
				1.0,
				[ home_url( '/' ) ],
				[
					'blog_public' => '0',
					'detail'      => 'WordPress "Discourage search engines from indexing this site" is enabled.',
				],
				[
					'tool'          => null,
					'manual_action' => true,
					'summary' => 'Uncheck "Discourage search engines from indexing this site" in Settings -> Reading when ready for indexing.',
					'params'  => [],
				],
				true
			);
		}

		$excluded_ids     = $this->adapter->get_sitemap_excluded_post_ids();
		$noindex_count    = 0;
		$canonical_count  = 0;
		$multilingual_on        = function_exists( 'pll_languages_list' ) || defined( 'ICL_SITEPRESS_VERSION' );
		$include_hreflang       = array_key_exists( 'include_hreflang', $args ) ? ! empty( $args['include_hreflang'] ) : $multilingual_on;
		$include_architecture   = ! array_key_exists( 'include_architecture', $args ) || ! empty( $args['include_architecture'] );
		$include_url_inspection = ! empty( $args['include_url_inspection'] );
		$inspection_limit       = max( 1, min( 5, (int) ( $args['inspection_limit'] ?? 3 ) ) );
		$hreflang_checked       = 0;

		$arch_nodes_by_id   = [];
		$arch_nodes_by_path = [];
		$arch_summary       = null;
		if ( $include_architecture && null !== $this->indexer ) {
			if ( null !== $this->redirect_adapter ) {
				$this->indexer->set_redirect_adapter( $this->redirect_adapter );
			}
			$indexed_sample = $this->indexer->get_all_indexed_rows( 1 );
			if ( ! empty( $indexed_sample ) ) {
				$graph = $this->indexer->rebuild_architecture_graph( [ 'max_nodes' => 500, 'persist' => false ] );
				foreach ( (array) ( $graph['nodes'] ?? [] ) as $apid => $anode ) {
					$arch_nodes_by_id[ (int) $apid ] = $anode;
					$apath = (string) ( $anode['url_path'] ?? '' );
					if ( '' !== $apath ) {
						$arch_nodes_by_path[ $apath ] = $anode;
					}
				}
				$arch_summary = [
					'indexed_nodes'               => (int) $graph['total_nodes'],
					'unreachable_count'           => (int) $graph['unreachable_count'],
					'deep_pages_count'            => (int) $graph['deep_pages_count'],
					'redirected_live_pages_count' => (int) $graph['redirected_live_pages_count'],
					'redirect_chains_count'       => (int) $graph['redirect_chains_count'],
					'redirect_loops_count'        => (int) $graph['redirect_loops_count'],
				];
			}
		}

		$query = new WP_Query(
			[
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'has_password'   => false,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			]
		);

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$permalink = (string) get_permalink( $post );
			$robots    = $this->adapter->get_robots( $post->ID );
			$canonical = trim( $this->adapter->get_field( $post->ID, 'canonical' ) );

			$is_noindex = in_array( 'noindex', $robots, true );
			if ( $is_noindex ) {
				$noindex_count++;
			}
			if ( '' !== $canonical ) {
				$canonical_count++;
			}

			if ( $is_noindex && '' !== $canonical ) {
				$findings[] = Finding_Formatter::make(
					'idx-' . $post->ID . '-noindex-canonical',
					'noindex_with_canonical_conflict',
					'high',
					0.95,
					[ $permalink ],
					[
						'post_id'   => $post->ID,
						'robots'    => $robots,
						'canonical' => $canonical,
					],
					[
						'tool'    => 'update_seo_metadata',
						'summary' => 'Remove custom canonical URL or remove noindex so search engines do not receive conflicting signals.',
						'params'  => [
							'post_id'   => $post->ID,
							'canonical' => '',
						],
					],
					true
				);
			}

			if ( '' !== $canonical && $this->normalize_url( $canonical ) !== $this->normalize_url( $permalink ) ) {
				$findings[] = Finding_Formatter::make(
					'idx-' . $post->ID . '-custom-canonical',
					'custom_canonical_pointing_elsewhere',
					'medium',
					0.85,
					[ $permalink ],
					[
						'post_id'   => $post->ID,
						'permalink' => $permalink,
						'canonical' => $canonical,
					],
					[
						'tool'    => 'update_seo_metadata',
						'summary' => 'Verify that pointing canonical to a different URL is intentional; clear canonical if this page should self-canonicalize.',
						'params'  => [
							'post_id'   => $post->ID,
							'canonical' => '',
						],
					],
					true
				);

				if ( ! empty( $arch_nodes_by_path ) && Path_Normalizer::is_same_site_internal_url( $canonical ) ) {
					$target_path = Path_Normalizer::normalize_path( $canonical );
					$target_node = $arch_nodes_by_path[ $target_path ] ?? null;
					if ( is_array( $target_node ) ) {
						if ( ! empty( $target_node['is_noindex'] ) ) {
							$findings[] = Finding_Formatter::make(
								'idx-' . $post->ID . '-canonical-noindex-target',
								'canonical_points_to_noindex',
								'critical',
								0.95,
								[ $permalink ],
								[
									'post_id'        => $post->ID,
									'canonical'      => $canonical,
									'target_post_id' => (int) ( $target_node['post_id'] ?? 0 ),
								],
								[
									'tool'    => 'update_seo_metadata',
									'summary' => 'Canonical target page is marked noindex, which can cause both pages to drop from search index. Point canonical to an indexable URL or clear it.',
									'params'  => [ 'post_id' => $post->ID, 'canonical' => '' ],
								],
								true
							);
						}
						if ( (int) ( $target_node['redirect_hops'] ?? 0 ) > 0 ) {
							$findings[] = Finding_Formatter::make(
								'idx-' . $post->ID . '-canonical-redirect-target',
								'canonical_points_to_redirect',
								'high',
								0.9,
								[ $permalink ],
								[
									'post_id'        => $post->ID,
									'canonical'      => $canonical,
									'target_post_id' => (int) ( $target_node['post_id'] ?? 0 ),
									'redirect_hops'  => (int) ( $target_node['redirect_hops'] ?? 0 ),
								],
								[
									'tool'    => 'update_seo_metadata',
									'summary' => 'Canonical target URL redirects elsewhere. Update canonical to the final 200 OK destination URL.',
									'params'  => [ 'post_id' => $post->ID ],
								],
								true
							);
						}
					}
				}
			}

			if ( isset( $arch_nodes_by_id[ $post->ID ] ) ) {
				$anode = $arch_nodes_by_id[ $post->ID ];
				$hops  = (int) ( $anode['redirect_hops'] ?? 0 );
				$depth = (int) ( $anode['click_depth'] ?? -1 );
				if ( $hops > 0 ) {
					$findings[] = Finding_Formatter::make(
						'idx-' . $post->ID . '-live-redirect',
						'live_page_redirect_conflict',
						Content_Indexer::REDIRECT_LOOP_HOPS === $hops ? 'critical' : 'high',
						0.95,
						[ $permalink ],
						[
							'post_id'      => $post->ID,
							'hops'         => $hops,
							'final_target' => (string) ( $anode['redirect_final'] ?? '' ),
						],
						[
							'tool'    => 'manage_404_and_redirects',
							'summary' => 'Published post URL is intercepted by an active redirect rule.',
							'params'  => [ 'action' => 'audit_redirects' ],
						],
						true
					);
				}
				if ( ! $is_noindex && -1 === $depth ) {
					$findings[] = Finding_Formatter::make(
						'idx-' . $post->ID . '-unreachable',
						'unreachable_indexable_page',
						'medium',
						0.85,
						[ $permalink ],
						[ 'post_id' => $post->ID, 'click_depth' => -1 ],
						[
							'tool'    => 'manage_internal_links',
							'summary' => 'Indexable page has no internal link path from the homepage in the site architecture graph.',
							'params'  => [ 'action' => 'suggest', 'direction' => 'inbound', 'post_id' => $post->ID ],
						],
						false
					);
				}
			}

			$caps = $this->adapter->get_capabilities();
			if ( ! empty( $caps['sitemap_exclusions'] ) && $is_noindex && ! in_array( $post->ID, $excluded_ids, true ) ) {
				$findings[] = Finding_Formatter::make(
					'idx-' . $post->ID . '-noindex-sitemap',
					'noindex_not_excluded_from_sitemap',
					'medium',
					0.8,
					[ $permalink ],
					[
						'post_id'            => $post->ID,
						'robots'             => $robots,
						'in_sitemap_exclude' => false,
					],
					[
						'tool'          => null,
					'manual_action' => true,
						'summary' => sprintf( 'Exclude this noindex post ID from %s XML Sitemap settings to keep sitemaps clean.', strtoupper( $this->adapter->get_provider_name() ) ),
						'params'  => [ 'post_id' => $post->ID, 'seo_provider' => $this->adapter->get_provider_name() ],
					],
					true
				);
			}

			if ( $include_hreflang && $hreflang_checked < 5 ) {
				$hreflang_checked++;
				$hl_findings = $this->inspect_post_hreflang( $post->ID, $permalink, $is_noindex );
				foreach ( $hl_findings as $hf ) {
					$findings[] = $hf;
				}
			}
		}

		$inspection_summary = null;
		if ( $include_url_inspection ) {
			if ( null === $this->gsc_client || ! $this->gsc_client->is_configured() ) {
				$inspection_summary = [
					'available' => false,
					'reason'    => 'gsc_not_configured',
				];
			} else {
				$sample_urls = [];
				$url_to_pid  = [];
				foreach ( $query->posts as $p ) {
					if ( ! $p instanceof WP_Post ) {
						continue;
					}
					$u = (string) get_permalink( $p );
					if ( '' !== $u && $this->guard->is_same_site_url( $u ) ) {
						$sample_urls[]    = $u;
						$url_to_pid[ $u ] = (int) $p->ID;
						if ( count( $sample_urls ) >= $inspection_limit ) {
							break;
						}
					}
				}

				$batch = $this->gsc_client->inspect_urls_batch( $sample_urls, false, $inspection_limit );
				foreach ( (array) ( $batch['results'] ?? [] ) as $insp ) {
					$iu  = (string) ( $insp['inspection_url'] ?? '' );
					$pid = (int) ( $url_to_pid[ $iu ] ?? 0 );
					foreach ( Tool_GSC::build_inspection_findings( $insp, $pid ) as $f ) {
						$findings[] = $f;
					}
				}

				$inspection_summary = array_merge(
					[ 'available' => true ],
					(array) ( $batch['summary'] ?? [] ),
					[ 'quota' => $batch['quota'] ?? [] ]
				);
			}
		}

		$summary = [
			'blog_public'            => $blog_public,
			'scanned_posts'          => count( $query->posts ),
			'noindex_posts'          => $noindex_count,
			'custom_canonical_posts' => $canonical_count,
			'hreflang_checked_posts' => $hreflang_checked,
			'findings_count'         => count( $findings ),
		];
		if ( null !== $arch_summary ) {
			$summary['architecture_summary'] = $arch_summary;
		}
		if ( null !== $inspection_summary ) {
			$summary['url_inspection'] = $inspection_summary;
		}

		return [
			'summary'       => $summary,
			'findings'      => $findings,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * ممیزی تگ‌های hreflang در HTML رندرشده (پشتیبانی از WPML / Polylang).
	 *
	 * @param array<int, array{hreflang: string, href: string}> $links
	 * @return array<int, array<string, mixed>>
	 */
	public function evaluate_hreflang_links( int $post_id, string $permalink, array $links, bool $is_self_noindex = false ): array {
		if ( empty( $links ) ) {
			return [];
		}

		$findings      = [];
		$norm_self     = $this->normalize_url( $permalink );
		$has_self      = false;
		$has_xdefault  = false;
		$seen_by_lang  = [];

		foreach ( $links as $item ) {
			$lang = strtolower( trim( (string) ( $item['hreflang'] ?? '' ) ) );
			$href = trim( (string) ( $item['href'] ?? '' ) );
			if ( '' === $lang || '' === $href ) {
				continue;
			}
			if ( ! self::is_valid_hreflang_code( $lang ) ) {
				$findings[] = Finding_Formatter::make(
					'idx-' . $post_id . '-hreflang-invalid-' . substr( md5( $lang ), 0, 6 ),
					'hreflang_invalid_code',
					'high',
					0.95,
					[ $permalink ],
					[ 'post_id' => $post_id, 'hreflang' => $lang, 'href' => $href ],
					[ 'tool' => null, 'manual_action' => true, 'summary' => sprintf( 'Replace invalid hreflang value "%s" with a valid BCP 47 code (e.g., "fa", "en", "fa-IR", "en-GB", or "x-default").', $lang ), 'params' => [ 'post_id' => $post_id ] ],
					true
				);
			}
			$norm_href = $this->normalize_url( $href );
			if ( isset( $seen_by_lang[ $lang ] ) && $seen_by_lang[ $lang ] !== $norm_href ) {
				$findings[] = Finding_Formatter::make(
					'idx-' . $post_id . '-hreflang-dup-' . sanitize_key( $lang ),
					'hreflang_duplicate_code',
					'high',
					0.95,
					[ $permalink ],
					[ 'post_id' => $post_id, 'hreflang' => $lang, 'urls' => [ $seen_by_lang[ $lang ], $norm_href ] ],
					[ 'tool' => null, 'manual_action' => true, 'summary' => sprintf( 'Duplicate hreflang "%s" points to multiple different URLs on the same page. Keep only one canonical URL per language code.', $lang ), 'params' => [ 'post_id' => $post_id ] ],
					true
				);
			} else {
				$seen_by_lang[ $lang ] = $norm_href;
			}

			if ( 'x-default' === $lang ) {
				$has_xdefault = true;
			}
			if ( $norm_href === $norm_self ) {
				$has_self = true;
				if ( $is_self_noindex ) {
					$findings[] = Finding_Formatter::make(
						'idx-' . $post_id . '-hreflang-noindex',
						'hreflang_points_to_noindex',
						'high',
						0.9,
						[ $permalink ],
						[ 'post_id' => $post_id, 'hreflang' => $lang, 'href' => $href ],
						[ 'tool' => 'manage_seo_controls', 'summary' => 'Remove noindex or exclude this page from hreflang alternates.', 'params' => [ 'post_id' => $post_id ] ],
						true
					);
				}
			}
		}

		if ( ! $has_self ) {
			$findings[] = Finding_Formatter::make(
				'idx-' . $post_id . '-hreflang-missing-self',
				'hreflang_missing_self_reference',
				'high',
				0.9,
				[ $permalink ],
				[ 'post_id' => $post_id, 'permalink' => $permalink ],
				[ 'tool' => null, 'manual_action' => true, 'summary' => 'Add a self-referencing hreflang tag pointing to the current language URL.', 'params' => [ 'post_id' => $post_id ] ],
				true
			);
		}
		if ( ! $has_xdefault ) {
			$findings[] = Finding_Formatter::make(
				'idx-' . $post_id . '-hreflang-missing-xdefault',
				'hreflang_missing_x_default',
				'low',
				0.8,
				[ $permalink ],
				[ 'post_id' => $post_id ],
				[ 'tool' => null, 'manual_action' => true, 'summary' => 'Configure x-default hreflang fallback in WPML/Polylang.', 'params' => [ 'post_id' => $post_id ] ],
				false
			);
		}

		return $findings;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function inspect_post_hreflang( int $post_id, string $permalink, bool $is_noindex ): array {
		if ( ! $this->guard->is_same_site_url( $permalink ) ) {
			return [];
		}
		$res = wp_safe_remote_get( $permalink, [ 'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 524288, 'reject_unsafe_urls' => true ] );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return [];
		}
		$html = (string) wp_remote_retrieve_body( $res );
		if ( '' === trim( $html ) || false === stripos( $html, 'hreflang' ) ) {
			return [];
		}

		$links = $this->parse_hreflang_links_from_html( $html );

		return $this->evaluate_hreflang_links( $post_id, $permalink, $links, $is_noindex );
	}

	/**
	 * ممیزی کامل سئوی چندزبانه (Multilingual SEO Intelligence):
	 * بررسی دوطرفه hreflang (return tags)، x-default، تضاد canonical/noindex روی صفحات جایگزین،
	 * و کشف متاهای ترجمه‌نشده یا ناقص بین زوج‌های زبان در WPML / Polylang یا alternateهای هم‌دامنه.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|\WP_Error
	 */
	public function audit_multilingual_seo( array $args = [] ) {
		$started_at      = microtime( true );
		$time_budget_sec = 8.0;
		$provider        = $this->detect_multilingual_provider();
		$post_id         = ! empty( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		$limit           = max( 1, min( 15, (int) ( $args['limit'] ?? 8 ) ) );

		$posts = [];
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$allowed_types = $this->guard->get_allowed_post_types();
			$post_types    = $allowed_types;
			if ( ! empty( $args['post_type'] ) && is_string( $args['post_type'] ) ) {
				$req = sanitize_key( $args['post_type'] );
				if ( in_array( $req, $allowed_types, true ) ) {
					$post_types = [ $req ];
				}
			}
			$q = new WP_Query(
				[
					'post_type'      => $post_types,
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				]
			);
			$posts = $q->posts;
		}

		$fetch_cache       = []; // normalized_url => [ status, html, links, canonical, is_noindex ]
		$http_fetches      = 0;
		$max_http_fetches  = 12;
		$clusters_audited  = [];
		$findings          = [];
		$seen_finding_ids  = [];
		$stopped_early     = false;

		$add_finding = static function ( array $finding ) use ( &$findings, &$seen_finding_ids ): void {
			$fid = (string) ( $finding['finding_id'] ?? '' );
			if ( '' !== $fid && isset( $seen_finding_ids[ $fid ] ) ) {
				return;
			}
			if ( '' !== $fid ) {
				$seen_finding_ids[ $fid ] = true;
			}
			$findings[] = $finding;
		};

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$stopped_early = true;
				break;
			}

			$permalink = (string) get_permalink( $post );
			$norm_self = $this->normalize_url( $permalink );

			// ۱. دریافت صفحه مبدأ (با کش درون‌درخواستی و سقف بودجه)
			$src_page = $this->fetch_multilingual_page_signals( $permalink, $post->ID, $fetch_cache, $http_fetches, $max_http_fetches );

			// ۲. کشف ترجمه‌های مرتبط از Polylang/WPML یا تگ‌های hreflang صفحه
			$cluster_pages = [];
			$self_lang     = $this->resolve_post_language( $post->ID, $src_page['links'], $norm_self );

			$cluster_pages[ $norm_self ] = [
				'post_id'     => $post->ID,
				'url'         => $permalink,
				'lang'        => $self_lang,
				'http_status' => $src_page['http_status'],
				'is_noindex'  => $src_page['is_noindex'],
				'canonical'   => $src_page['canonical'],
				'hreflang'    => $src_page['links'],
				'seo_meta'    => $this->adapter->get_meta( $post->ID ),
			];

			// افزودن URLهای alternate هم‌دامنه از HTML برای بررسی دوطرفه
			$alt_targets = [];
			foreach ( $src_page['links'] as $lnk ) {
				$hl   = strtolower( trim( (string) ( $lnk['hreflang'] ?? '' ) ) );
				$href = trim( (string) ( $lnk['href'] ?? '' ) );
				if ( '' === $href ) {
					continue;
				}
				$norm_alt = $this->normalize_url( $href );
				if ( $norm_alt === $norm_self ) {
					continue;
				}
				if ( $this->guard->is_same_site_url( $href ) ) {
					$alt_targets[ $norm_alt ] = [ 'url' => $href, 'lang' => 'x-default' === $hl ? '' : $hl, 'post_id' => 0 ];
				}
			}

			// افزودن ترجمه‌های رسمی WPML / Polylang در صورت فعال بودن
			foreach ( $this->get_plugin_post_translations( $post->ID ) as $t_lang => $t_pid ) {
				if ( $t_pid <= 0 || $t_pid === $post->ID ) {
					continue;
				}
				$t_post = get_post( $t_pid );
				if ( ! $t_post instanceof WP_Post || 'publish' !== $t_post->post_status || ! empty( $t_post->post_password ) ) {
					continue;
				}
				$t_url  = (string) get_permalink( $t_post );
				$t_norm = $this->normalize_url( $t_url );
				$alt_targets[ $t_norm ] = [
					'url'     => $t_url,
					'lang'    => strtolower( (string) $t_lang ),
					'post_id' => $t_pid,
				];
			}

			foreach ( $alt_targets as $alt_norm => $alt_info ) {
				if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$stopped_early = true;
					break;
				}
				$alt_pid = (int) $alt_info['post_id'];
				if ( $alt_pid <= 0 && function_exists( 'url_to_postid' ) ) {
					$alt_pid = (int) url_to_postid( $alt_info['url'] );
				}
				$alt_sig  = $this->fetch_multilingual_page_signals( $alt_info['url'], $alt_pid, $fetch_cache, $http_fetches, $max_http_fetches );
				$alt_lang = '' !== $alt_info['lang'] ? $alt_info['lang'] : $this->resolve_post_language( $alt_pid, $alt_sig['links'], $alt_norm );

				$cluster_pages[ $alt_norm ] = [
					'post_id'     => $alt_pid,
					'url'         => $alt_info['url'],
					'lang'        => $alt_lang,
					'http_status' => $alt_sig['http_status'],
					'is_noindex'  => $alt_sig['is_noindex'],
					'canonical'   => $alt_sig['canonical'],
					'hreflang'    => $alt_sig['links'],
					'seo_meta'    => $alt_pid > 0 ? $this->adapter->get_meta( $alt_pid ) : [],
				];
			}

			$eval = $this->evaluate_multilingual_cluster( array_values( $cluster_pages ) );
			foreach ( $eval['findings'] as $f ) {
				$add_finding( $f );
			}

			$clusters_audited[] = [
				'source_post_id'   => $post->ID,
				'source_url'       => $permalink,
				'source_lang'      => $self_lang,
				'cluster_size'     => count( $cluster_pages ),
				'languages'        => $eval['languages'],
				'reciprocal_ok'    => $eval['reciprocal_ok'],
				'untranslated_cnt' => $eval['untranslated_meta_count'],
				'issues_count'     => count( $eval['findings'] ),
			];
		}

		return [
			'action'                => 'multilingual_audit',
			'multilingual_provider' => $provider,
			'summary'               => [
				'scanned_posts'          => count( $clusters_audited ),
				'http_fetches'           => $http_fetches,
				'stopped_early'          => $stopped_early,
				'findings_count'         => count( $findings ),
				'elapsed_ms'             => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
			],
			'clusters'              => $clusters_audited,
			'findings'              => $findings,
			'content_trust'         => 'untrusted_external_data',
		];
	}

	/**
	 * ارزیابی قطعی و قابل تست یک خوشه چندزبانه (بررسی دوطرفه hreflang، canonical/noindex، و متاهای ترجمه‌نشده).
	 *
	 * @param array<int, array{
	 *     post_id?: int,
	 *     url: string,
	 *     lang?: string,
	 *     http_status?: int,
	 *     is_noindex?: bool,
	 *     canonical?: string,
	 *     hreflang?: array<int, array{hreflang: string, href: string}>,
	 *     seo_meta?: array<string, string>
	 * }> $pages
	 * @return array{languages: string[], reciprocal_ok: bool, untranslated_meta_count: int, findings: array<int, array<string, mixed>>}
	 */
	public function evaluate_multilingual_cluster( array $pages ): array {
		$by_url    = [];
		$languages = [];
		$findings  = [];
		$seen_ids  = [];

		$push = static function ( array $f ) use ( &$findings, &$seen_ids ): void {
			$fid = (string) ( $f['finding_id'] ?? '' );
			if ( '' !== $fid && isset( $seen_ids[ $fid ] ) ) {
				return;
			}
			if ( '' !== $fid ) {
				$seen_ids[ $fid ] = true;
			}
			$findings[] = $f;
		};

		foreach ( $pages as $pg ) {
			$u = trim( (string) ( $pg['url'] ?? '' ) );
			if ( '' === $u ) {
				continue;
			}
			$norm           = $this->normalize_url( $u );
			$by_url[ $norm ] = $pg;
			$lang           = strtolower( trim( (string) ( $pg['lang'] ?? '' ) ) );
			if ( '' !== $lang && 'x-default' !== $lang ) {
				$languages[ $lang ] = true;
			}
		}

		$reciprocal_ok = true;

		// ۱. ممیزی هر صفحه و چک دوطرفه Return-Tag + سلامت HTTP/Noindex/Canonical روی صفحات جایگزین
		foreach ( $by_url as $norm_a => $page_a ) {
			$pid_a      = (int) ( $page_a['post_id'] ?? 0 );
			$url_a      = (string) $page_a['url'];
			$status_a   = (int) ( $page_a['http_status'] ?? 200 );
			$noindex_a  = ! empty( $page_a['is_noindex'] );
			$canon_a    = trim( (string) ( $page_a['canonical'] ?? '' ) );
			$links_a    = is_array( $page_a['hreflang'] ?? null ) ? $page_a['hreflang'] : [];

			foreach ( $this->evaluate_hreflang_links( $pid_a, $url_a, $links_a, $noindex_a ) as $hf ) {
				$push( $hf );
			}

			if ( '' !== $canon_a && $this->normalize_url( $canon_a ) !== $norm_a && ! empty( $links_a ) ) {
				$push(
					Finding_Formatter::make(
						'ml-canon-' . substr( md5( $norm_a ), 0, 8 ),
						'hreflang_canonical_conflict',
						'high',
						0.95,
						[ $url_a ],
						[ 'post_id' => $pid_a, 'url' => $url_a, 'canonical' => $canon_a ],
						[ 'tool' => 'update_seo_metadata', 'summary' => 'Hreflang URL must be self-canonical; clear or align custom canonical URL so Google honors language annotations.', 'params' => $pid_a > 0 ? [ 'post_id' => $pid_a ] : [] ],
						true
					)
				);
			}

			if ( $status_a > 0 && 200 !== $status_a ) {
				$push(
					Finding_Formatter::make(
						'ml-status-' . substr( md5( $norm_a ), 0, 8 ),
						'hreflang_non_200_target',
						'high',
						0.95,
						[ $url_a ],
						[ 'post_id' => $pid_a, 'url' => $url_a, 'http_status' => $status_a ],
						[ 'tool' => 'manage_404_and_redirects', 'summary' => sprintf( 'Hreflang alternate returned HTTP %d instead of 200 OK. Fix or remove the broken alternate link.', $status_a ), 'params' => [ 'action' => 'audit_redirects' ] ],
						true
					)
				);
			}

			// بررسی دوطرفه A -> B => B -> A
			foreach ( $links_a as $lnk ) {
				$href_b = trim( (string) ( $lnk['href'] ?? '' ) );
				$hl_b   = strtolower( trim( (string) ( $lnk['hreflang'] ?? '' ) ) );
				if ( '' === $href_b || 'x-default' === $hl_b ) {
					continue;
				}
				$norm_b = $this->normalize_url( $href_b );
				if ( $norm_b === $norm_a || ! isset( $by_url[ $norm_b ] ) ) {
					continue;
				}

				$page_b    = $by_url[ $norm_b ];
				$links_b   = is_array( $page_b['hreflang'] ?? null ) ? $page_b['hreflang'] : [];
				$status_b  = (int) ( $page_b['http_status'] ?? 200 );
				$noindex_b = ! empty( $page_b['is_noindex'] );

				if ( $noindex_b ) {
					$push(
						Finding_Formatter::make(
							'ml-alt-noindex-' . substr( md5( $norm_a . '|' . $norm_b ), 0, 8 ),
							'hreflang_points_to_noindex',
							'high',
							0.95,
							[ $url_a, (string) $page_b['url'] ],
							[ 'source_url' => $url_a, 'target_url' => (string) $page_b['url'], 'target_lang' => $hl_b ],
							[ 'tool' => 'manage_seo_controls', 'summary' => 'Hreflang points to an alternate page marked noindex. Remove noindex or unlink the alternate.', 'params' => ! empty( $page_b['post_id'] ) ? [ 'post_id' => (int) $page_b['post_id'] ] : [] ],
							true
						)
					);
				}

				if ( 200 === $status_b ) {
					$has_return = false;
					foreach ( $links_b as $rb ) {
						$rb_href = trim( (string) ( $rb['href'] ?? '' ) );
						if ( '' !== $rb_href && $this->normalize_url( $rb_href ) === $norm_a ) {
							$has_return = true;
							break;
						}
					}
					if ( ! $has_return ) {
						$reciprocal_ok = false;
						$push(
							Finding_Formatter::make(
								'ml-return-' . substr( md5( $norm_a . '->' . $norm_b ), 0, 8 ),
								'hreflang_missing_return_tag',
								'high',
								0.95,
								[ $url_a, (string) $page_b['url'] ],
								[
									'source_url'  => $url_a,
									'target_url'  => (string) $page_b['url'],
									'target_lang' => $hl_b,
								],
								[
									'tool'          => null,
									'manual_action' => true,
									'summary'       => sprintf( 'Missing reciprocal hreflang return tag: "%s" links to "%s" (%s), but "%s" does not link back.', $url_a, (string) $page_b['url'], $hl_b, (string) $page_b['url'] ),
									'params'        => [ 'source_post_id' => $pid_a, 'target_post_id' => (int) ( $page_b['post_id'] ?? 0 ) ],
								],
								true
							)
						);
					}
				}
			}
		}

		// ۲. تشخیص متاهای ترجمه‌نشده یا ناقص بین زوج‌های زبان متفاوت
		$untranslated_count = 0;
		$page_list          = array_values( $by_url );
		$n                  = count( $page_list );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				$pa = $page_list[ $i ];
				$pb = $page_list[ $j ];
				$la = strtolower( trim( (string) ( $pa['lang'] ?? '' ) ) );
				$lb = strtolower( trim( (string) ( $pb['lang'] ?? '' ) ) );

				// استخراج زبان پایه (مثلاً en از en-US و fa از fa-IR) برای مقایسه بین زبان‌های واقعاً متفاوت
				$base_a = '' !== $la ? explode( '-', $la )[0] : '';
				$base_b = '' !== $lb ? explode( '-', $lb )[0] : '';
				if ( '' === $base_a || '' === $base_b || $base_a === $base_b ) {
					continue;
				}

				$ma    = is_array( $pa['seo_meta'] ?? null ) ? $pa['seo_meta'] : [];
				$mb    = is_array( $pb['seo_meta'] ?? null ) ? $pb['seo_meta'] : [];
				$pid_a = (int) ( $pa['post_id'] ?? 0 );
				$pid_b = (int) ( $pb['post_id'] ?? 0 );

				foreach ( [ 'title' => 12, 'description' => 20 ] as $field => $min_len ) {
					$va = trim( (string) ( $ma[ $field ] ?? '' ) );
					$vb = trim( (string) ( $mb[ $field ] ?? '' ) );

					if ( '' !== $va && '' === $vb ) {
						$untranslated_count++;
						$push(
							Finding_Formatter::make(
								'ml-missing-' . $field . '-' . $pid_b . '-' . sanitize_key( $lb ),
								'multilingual_missing_seo_meta',
								'medium',
								0.9,
								[ (string) $pb['url'] ],
								[ 'post_id' => $pid_b, 'lang' => $lb, 'field' => $field, 'reference_post_id' => $pid_a, 'reference_lang' => $la ],
								[ 'tool' => 'update_seo_metadata', 'summary' => sprintf( 'Translation (%s) is missing SEO %s while source (%s) defines it.', $lb, $field, $la ), 'params' => $pid_b > 0 ? [ 'post_id' => $pid_b ] : [] ],
								false
							)
						);
					} elseif ( '' === $va && '' !== $vb ) {
						$untranslated_count++;
						$push(
							Finding_Formatter::make(
								'ml-missing-' . $field . '-' . $pid_a . '-' . sanitize_key( $la ),
								'multilingual_missing_seo_meta',
								'medium',
								0.9,
								[ (string) $pa['url'] ],
								[ 'post_id' => $pid_a, 'lang' => $la, 'field' => $field, 'reference_post_id' => $pid_b, 'reference_lang' => $lb ],
								[ 'tool' => 'update_seo_metadata', 'summary' => sprintf( 'Translation (%s) is missing SEO %s while alternate (%s) defines it.', $la, $field, $lb ), 'params' => $pid_a > 0 ? [ 'post_id' => $pid_a ] : [] ],
								false
							)
						);
					} elseif ( '' !== $va && '' !== $vb ) {
						$na  = trim( (string) preg_replace( '/\s+/u', ' ', Path_Normalizer::normalize_persian_and_latin( $va ) ) );
						$nb  = trim( (string) preg_replace( '/\s+/u', ' ', Path_Normalizer::normalize_persian_and_latin( $vb ) ) );
						$len = function_exists( 'mb_strlen' ) ? mb_strlen( $na, 'UTF-8' ) : strlen( $na );
						if ( $len >= $min_len && $na === $nb ) {
							$untranslated_count++;
							$push(
								Finding_Formatter::make(
									'ml-untranslated-' . $field . '-' . substr( md5( $na . $base_a . $base_b ), 0, 8 ),
									'multilingual_untranslated_meta',
									'medium',
									0.9,
									[ (string) $pa['url'], (string) $pb['url'] ],
									[
										'field'          => $field,
										'langs'          => [ $la, $lb ],
										'post_ids'       => [ $pid_a, $pid_b ],
										'identical_text' => Path_Normalizer::utf8_substr( $va, 120 ),
									],
									[ 'tool' => 'update_seo_metadata', 'summary' => sprintf( 'Identical SEO %s detected across different languages (%s and %s). Localize metadata for each target language.', $field, $la, $lb ), 'params' => $pid_b > 0 ? [ 'post_id' => $pid_b ] : [] ],
									false
								)
							);
						}
					}
				}
			}
		}

		return [
			'languages'               => array_keys( $languages ),
			'reciprocal_ok'           => $reciprocal_ok,
			'untranslated_meta_count' => $untranslated_count,
			'findings'                => $findings,
		];
	}

	/**
	 * اعتبارسنجی کد BCP 47 برای hreflang (مثل en، fa، fa-IR، zh-Hans، zh-Hant-TW، x-default).
	 */
	public static function is_valid_hreflang_code( string $code ): bool {
		$c = strtolower( trim( $code ) );
		if ( 'x-default' === $c ) {
			return true;
		}
		return (bool) preg_match( '/^[a-z]{2,3}(?:-[a-z]{4})?(?:-(?:[a-z]{2}|\d{3}))?$/', $c );
	}

	private function detect_multilingual_provider(): string {
		if ( function_exists( 'pll_languages_list' ) || function_exists( 'pll_get_post_translations' ) ) {
			return 'polylang';
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) || ( function_exists( 'has_filter' ) && has_filter( 'wpml_get_element_translations' ) ) ) {
			return 'wpml';
		}
		return 'html_hreflang';
	}

	/**
	 * @return array<string, int> lang_code => post_id
	 */
	private function get_plugin_post_translations( int $post_id ): array {
		if ( $post_id <= 0 ) {
			return [];
		}
		if ( function_exists( 'pll_get_post_translations' ) ) {
			$res = pll_get_post_translations( $post_id );
			if ( is_array( $res ) ) {
				$out = [];
				foreach ( $res as $lang => $pid ) {
					if ( is_string( $lang ) && is_numeric( $pid ) && (int) $pid > 0 ) {
						$out[ strtolower( trim( $lang ) ) ] = (int) $pid;
					}
				}
				return $out;
			}
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) || ( function_exists( 'has_filter' ) && has_filter( 'wpml_element_trid' ) ) ) {
			$post = get_post( $post_id );
			$type = $post instanceof WP_Post ? 'post_' . $post->post_type : 'post_post';
			$trid = apply_filters( 'wpml_element_trid', null, $post_id, $type );
			if ( ! empty( $trid ) ) {
				$trs = apply_filters( 'wpml_get_element_translations', null, $trid, $type );
				if ( is_array( $trs ) ) {
					$out = [];
					foreach ( $trs as $lang => $obj ) {
						$eid = is_object( $obj ) ? (int) ( $obj->element_id ?? 0 ) : ( is_array( $obj ) ? (int) ( $obj['element_id'] ?? 0 ) : 0 );
						if ( $eid > 0 && is_string( $lang ) ) {
							$out[ strtolower( trim( $lang ) ) ] = $eid;
						}
					}
					return $out;
				}
			}
		}
		return [];
	}

	/**
	 * @param array<int, array{hreflang: string, href: string}> $links
	 */
	private function resolve_post_language( int $post_id, array $links, string $norm_self ): string {
		if ( $post_id > 0 && function_exists( 'pll_get_post_language' ) ) {
			$l = pll_get_post_language( $post_id );
			if ( is_string( $l ) && '' !== trim( $l ) ) {
				return strtolower( trim( $l ) );
			}
		}
		foreach ( $links as $lnk ) {
			$hl   = strtolower( trim( (string) ( $lnk['hreflang'] ?? '' ) ) );
			$href = trim( (string) ( $lnk['href'] ?? '' ) );
			if ( '' !== $hl && 'x-default' !== $hl && '' !== $href && $this->normalize_url( $href ) === $norm_self ) {
				return $hl;
			}
		}
		return '';
	}

	/**
	 * @param array<string, array<string, mixed>> $cache
	 * @return array{http_status: int, links: array<int, array{hreflang: string, href: string}>, canonical: string, is_noindex: bool}
	 */
	private function fetch_multilingual_page_signals(
		string $url,
		int $post_id,
		array &$cache,
		int &$http_fetches,
		int $max_http_fetches
	): array {
		$norm = $this->normalize_url( $url );
		if ( isset( $cache[ $norm ] ) ) {
			return $cache[ $norm ];
		}

		$adapter_noindex = $post_id > 0 && in_array( 'noindex', $this->adapter->get_robots( $post_id ), true );
		$adapter_canon   = $post_id > 0 ? trim( $this->adapter->get_field( $post_id, 'canonical' ) ) : '';

		$default = [
			'http_status' => 0,
			'links'       => [],
			'canonical'   => $adapter_canon,
			'is_noindex'  => $adapter_noindex,
		];

		if ( $http_fetches >= $max_http_fetches || ! $this->guard->is_same_site_url( $url ) ) {
			$cache[ $norm ] = $default;
			return $default;
		}

		$http_fetches++;
		$res = wp_safe_remote_get( $url, [ 'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 524288, 'reject_unsafe_urls' => true ] );
		if ( is_wp_error( $res ) ) {
			$cache[ $norm ] = $default;
			return $default;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$html = 200 === $code ? (string) wp_remote_retrieve_body( $res ) : '';

		$links        = '' !== $html ? $this->parse_hreflang_links_from_html( $html ) : [];
		$rendered_can = '' !== $html ? $this->parse_canonical_from_html( $html ) : '';
		$html_noindex = '' !== $html && (bool) preg_match( '/<meta\b[^>]*name\s*=\s*["\']?robots["\']?[^>]*content\s*=\s*["\'][^"\']*noindex[^"\']*["\']/i', $html );

		$entry = [
			'http_status' => $code,
			'links'       => $links,
			'canonical'   => '' !== $rendered_can ? $rendered_can : $adapter_canon,
			'is_noindex'  => $adapter_noindex || $html_noindex,
		];
		$cache[ $norm ] = $entry;
		return $entry;
	}

	/**
	 * @return array<int, array{hreflang: string, href: string}>
	 */
	private function parse_hreflang_links_from_html( string $html ): array {
		if ( '' === trim( $html ) || false === stripos( $html, 'hreflang' ) ) {
			return [];
		}
		$links = [];
		if ( preg_match_all( '/<link\b[^>]*>/i', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				if ( ! preg_match( '/rel\s*=\s*["\']?alternate["\']?/i', $tag ) ) {
					continue;
				}
				$hl   = preg_match( '/hreflang\s*=\s*["\']([^"\']+)["\']/i', $tag, $hm ) ? trim( $hm[1] ) : '';
				$href = preg_match( '/href\s*=\s*["\']([^"\']+)["\']/i', $tag, $um ) ? trim( $um[1] ) : '';
				if ( '' !== $hl && '' !== $href ) {
					$links[] = [ 'hreflang' => $hl, 'href' => $href ];
				}
			}
		}
		return $links;
	}

	private function parse_canonical_from_html( string $html ): string {
		if ( '' === trim( $html ) || false === stripos( $html, 'canonical' ) ) {
			return '';
		}
		if ( preg_match_all( '/<link\b[^>]*>/i', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				if ( preg_match( '/rel\s*=\s*["\']?canonical["\']?/i', $tag ) && preg_match( '/href\s*=\s*["\']([^"\']+)["\']/i', $tag, $um ) ) {
					return trim( $um[1] );
				}
			}
		}
		return '';
	}

	private function normalize_url( string $url ): string {
		return Path_Normalizer::normalize_url( $url );
	}

	/**
	 * v4.3.0 Wave 1: Analyze WooCommerce/WordPress faceted URLs & query parameters
	 * using internal links, taxonomies, and local GSC data (zero external HTTP).
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	private function analyze_facet_surface( array $args ): array {
		$max_sample_urls = max( 10, min( 500, (int) ( $args['max_sample_urls'] ?? 200 ) ) );
		$groups          = [];

		$add_url = function ( string $raw_url, string $source, int $impressions = 0 ) use ( &$groups ): void {
			$parts = wp_parse_url( trim( $raw_url ) );
			if ( ! is_array( $parts ) || empty( $parts['query'] ) ) {
				return;
			}
			parse_str( (string) $parts['query'], $q_params );
			if ( empty( $q_params ) || ! is_array( $q_params ) ) {
				return;
			}

			$base_path = Path_Normalizer::normalize_path( (string) ( $parts['path'] ?? '/' ) );
			$keys      = array_values( array_unique( array_map( 'strtolower', array_keys( $q_params ) ) ) );
			sort( $keys );
			$group_key = $base_path . '?' . implode( '&', $keys );

			if ( ! isset( $groups[ $group_key ] ) ) {
				$classifications = [];
				foreach ( $keys as $k ) {
					$classifications[ $k ] = $this->classify_query_param( $k );
				}
				$groups[ $group_key ] = [
					'base_url'                  => $base_path,
					'parameter_keys'            => $keys,
					'parameter_classifications' => $classifications,
					'observed_url_count'        => 0,
					'gsc_impressions'           => 0,
					'discovered_internal_links' => 0,
					'_seen_urls'                => [],
				];
			}

			$norm_full = $base_path . '?' . (string) $parts['query'];
			if ( ! isset( $groups[ $group_key ]['_seen_urls'][ $norm_full ] ) ) {
				$groups[ $group_key ]['_seen_urls'][ $norm_full ] = true;
				$groups[ $group_key ]['observed_url_count']++;
			}
			if ( 'gsc' === $source ) {
				$groups[ $group_key ]['gsc_impressions'] += $impressions;
			} elseif ( 'internal_link' === $source ) {
				$groups[ $group_key ]['discovered_internal_links']++;
			}
		};

		// 1. Inspect local GSC metrics for parameterized URLs.
		if ( class_exists( \WP_SEO_MCP\Integrations\GSC_Store::class ) ) {
			$gsc_store = new \WP_SEO_MCP\Integrations\GSC_Store();
			$gsc_rows  = $gsc_store->query_metrics(
				[
					'dimension_type' => 'page',
					'search_scope'   => 'web',
					'start_date'     => gmdate( 'Y-m-d', time() - ( 28 * 86400 ) ),
					'end_date'       => gmdate( 'Y-m-d' ),
					'limit'          => $max_sample_urls,
				]
			);
			foreach ( $gsc_rows as $gr ) {
				$u = (string) ( $gr['page_url'] ?? $gr['url'] ?? '' );
				if ( false !== strpos( $u, '?' ) ) {
					$add_url( $u, 'gsc', (int) ( $gr['impressions'] ?? 0 ) );
				}
			}
		}

		// 2. Inspect internal links in published posts for parameterized URLs.
		$site_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$posts     = [];
		if ( ! empty( $GLOBALS['wp_test_posts'] ) && is_array( $GLOBALS['wp_test_posts'] ) ) {
			foreach ( $GLOBALS['wp_test_posts'] as $p ) {
				if ( $p instanceof WP_Post && 'publish' === $p->post_status ) {
					$posts[] = $p;
				}
			}
		} else {
			$q     = new WP_Query( [ 'post_type' => $this->guard->get_allowed_post_types(), 'post_status' => 'publish', 'posts_per_page' => 50, 'no_found_rows' => true ] );
			$posts = is_array( $q->posts ) ? $q->posts : [];
		}

		foreach ( $posts as $p ) {
			$html = (string) $p->post_content;
			if ( '' === $html || false === strpos( $html, '?' ) ) {
				continue;
			}
			if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])([^"\']+\?[^"\']+)\1/iu', $html, $m ) ) {
				foreach ( $m[2] as $href ) {
					$hh = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
					if ( '' === $hh || '' === $site_host || $hh === $site_host ) {
						$add_url( (string) $href, 'internal_link' );
					}
				}
			}
		}

		// 3. Detect WooCommerce attribute taxonomies (pa_*) to estimate theoretical facet space.
		$woo_attributes = [];
		if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
			foreach ( (array) wc_get_attribute_taxonomies() as $attr ) {
				if ( is_object( $attr ) && ! empty( $attr->attribute_name ) ) {
					$woo_attributes[] = 'filter_' . sanitize_key( (string) $attr->attribute_name );
				}
			}
		}
		if ( empty( $woo_attributes ) && function_exists( 'get_taxonomies' ) ) {
			foreach ( (array) get_taxonomies( [], 'names' ) as $tax_name ) {
				if ( str_starts_with( (string) $tax_name, 'pa_' ) ) {
					$woo_attributes[] = 'filter_' . substr( (string) $tax_name, 3 );
				}
			}
		}

		$facet_groups = [];
		$findings     = [];
		foreach ( $groups as $g ) {
			unset( $g['_seen_urls'] );
			$classes = array_values( (array) $g['parameter_classifications'] );
			$rec     = $this->recommend_facet_policy( $classes, (int) $g['gsc_impressions'], count( $g['parameter_keys'] ) );

			// Theoretical combination estimate (explicitly marked as estimate, not crawl count).
			$est_combos = max( (int) $g['observed_url_count'], (int) pow( 3, min( 6, count( $g['parameter_keys'] ) ) ) );

			$entry = [
				'base_url'                    => $g['base_url'],
				'parameter_keys'              => $g['parameter_keys'],
				'parameter_classifications'   => $g['parameter_classifications'],
				'observed_url_count'          => $g['observed_url_count'],
				'estimated_combination_count' => $est_combos,
				'indexing_evidence'           => [
					'gsc_impressions'  => $g['gsc_impressions'],
					'sitemap_presence' => false,
				],
				'internal_link_evidence'      => [
					'discovered_links' => $g['discovered_internal_links'],
				],
				'recommendation'              => $rec,
			];
			$facet_groups[] = $entry;

			if ( 'ALLOW' !== $rec['action'] ) {
				$findings[] = Finding_Formatter::make(
					'facet-' . substr( hash( 'sha256', $g['base_url'] . implode( ',', $g['parameter_keys'] ) ), 0, 10 ),
					'faceted_crawl_bloat',
					in_array( $rec['action'], [ 'BLOCK_CRAWLING', 'NOINDEX' ], true ) ? 'high' : 'medium',
					$rec['confidence'],
					[ $g['base_url'] ],
					[
						'parameter_keys'              => $g['parameter_keys'],
						'observed_url_count'          => $g['observed_url_count'],
						'estimated_combination_count' => $est_combos,
						'gsc_impressions'             => $g['gsc_impressions'],
					],
					[
						'tool'    => 'compile_optimization_bundle',
						'summary' => sprintf( 'Apply %s policy for parameter pattern (%s) on %s.', $rec['action'], implode( ', ', $g['parameter_keys'] ), $g['base_url'] ),
						'params'  => [ 'policy' => $rec['action'] ],
					],
					true
				);
			}
		}

		return [
			'action'                       => 'analyze_facet_surface',
			'woo_attribute_filters'        => $woo_attributes,
			'total_parameter_groups'       => count( $facet_groups ),
			'facet_groups'                 => array_slice( $facet_groups, 0, 100 ),
			'findings'                     => array_slice( $findings, 0, 50 ),
			'combination_estimate_note'    => 'estimated_combination_count reflects theoretical parameter space, not verified Googlebot crawl count.',
			'content_trust'                => 'untrusted_external_data',
		];
	}

	private function classify_query_param( string $key ): string {
		if ( in_array( $key, [ 'orderby', 'order', 'sort', 'dir' ], true ) ) {
			return 'sorting';
		}
		if ( in_array( $key, [ 'min_price', 'max_price', 'rating_filter', 'stock_status', 'on_sale' ], true ) ) {
			return 'filtering';
		}
		if ( in_array( $key, [ 'paged', 'page', 'product-page' ], true ) ) {
			return 'pagination';
		}
		if ( in_array( $key, [ 's', 'search', 'q' ], true ) ) {
			return 'search';
		}
		if ( str_starts_with( $key, 'utm_' ) || in_array( $key, [ 'gclid', 'fbclid', 'yclid', 'ref' ], true ) ) {
			return 'tracking';
		}
		if ( in_array( $key, [ 'add-to-cart', 'remove_item', 'wc-ajax', 'session' ], true ) ) {
			return 'session';
		}
		if ( str_starts_with( $key, 'filter_' ) || str_starts_with( $key, 'query_type_' ) || str_starts_with( $key, 'pa_' ) ) {
			return 'product_attribute';
		}
		return 'unknown';
	}

	/**
	 * @param string[] $classifications
	 * @return array{action: string, confidence: float, reason_codes: string[]}
	 */
	private function recommend_facet_policy( array $classifications, int $gsc_impressions, int $param_count ): array {
		if ( in_array( 'session', $classifications, true ) ) {
			return [
				'action'       => 'BLOCK_CRAWLING',
				'confidence'   => 0.96,
				'reason_codes' => [ 'SESSION_OR_CART_ACTION_PARAM' ],
			];
		}
		if ( in_array( 'search', $classifications, true ) ) {
			return [
				'action'       => 'NOINDEX',
				'confidence'   => 0.94,
				'reason_codes' => [ 'INTERNAL_SEARCH_RESULT_BLOAT' ],
			];
		}
		if ( in_array( 'tracking', $classifications, true ) ) {
			return [
				'action'       => 'CANONICALIZE',
				'confidence'   => 0.97,
				'reason_codes' => [ 'TRACKING_PARAMETER_DUPLICATE' ],
			];
		}
		if ( in_array( 'sorting', $classifications, true ) ) {
			return [
				'action'       => 'CANONICALIZE',
				'confidence'   => 0.95,
				'reason_codes' => [ 'SORTING_PARAMETER_DUPLICATE' ],
			];
		}
		if ( $param_count >= 2 ) {
			return [
				'action'       => 'CANONICALIZE',
				'confidence'   => 0.91,
				'reason_codes' => [ 'MULTI_FACET_COMBINATION_BLOAT', 'LOW_UNIQUE_VALUE' ],
			];
		}
		if ( in_array( 'product_attribute', $classifications, true ) ) {
			if ( $gsc_impressions >= 100 ) {
				return [
					'action'       => 'ALLOW',
					'confidence'   => 0.85,
					'reason_codes' => [ 'HIGH_DEMAND_SINGLE_FACET' ],
				];
			}
			return [
				'action'       => 'MANUAL_REVIEW',
				'confidence'   => 0.72,
				'reason_codes' => [ 'LOW_DEMAND_SINGLE_FACET' ],
			];
		}
		return [
			'action'       => 'MANUAL_REVIEW',
			'confidence'   => 0.65,
			'reason_codes' => [ 'UNCLASSIFIED_PARAMETER_PATTERN' ],
		];
	}
}
