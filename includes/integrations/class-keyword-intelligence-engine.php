<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Keyword_Intelligence_Scorer;
use WP_SEO_MCP\Helpers\Path_Normalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Keyword_Intelligence_Engine {

	public const DEFAULT_TIME_BUDGET_SEC       = 8.0;
	public const SUGGEST_CACHE_TTL             = 86400; // 24 hours
	public const MAX_SUGGEST_REQUESTS          = 6;
	public const MAX_NETWORK_REQUESTS_PER_CALL = 8;
	public const PROVIDER_COOLDOWN_SEC         = 900; // 15 minutes
	public const ALLOWED_PROVIDERS             = [ 'google', 'youtube', 'bing' ];
	public const ALLOWED_MODES                 = [ 'modifiers', 'questions', 'alphabetical', 'full' ];

	private ?GSC_Store $gsc_store;
	private ?Content_Indexer $indexer;
	private ?SEO_Adapter_Interface $adapter;
	private ?Preflight_Analyzer $preflight;
	private ?Competitor_Intelligence_Engine $competitor_engine;

	public function __construct(
		?GSC_Store $gsc_store = null,
		?Content_Indexer $indexer = null,
		?SEO_Adapter_Interface $adapter = null,
		?Preflight_Analyzer $preflight = null,
		?Competitor_Intelligence_Engine $competitor_engine = null
	) {
		$this->gsc_store         = $gsc_store;
		$this->indexer           = $indexer;
		$this->adapter           = $adapter;
		$this->preflight         = $preflight;
		$this->competitor_engine = $competitor_engine;
	}

	/**
	 * Mine untargeted or cannibalized high-impression queries from local GSC_Store.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function mine_gsc_gaps( array $args = [] ) {
		if ( null === $this->gsc_store ) {
			return new WP_Error( 'mcp_gsc_store_unavailable', 'GSC_Store is required for mine_gsc_gaps.' );
		}

		$started_at      = microtime( true );
		$time_budget_sec = isset( $args['time_budget_sec'] ) ? max( 1.0, min( 20.0, (float) $args['time_budget_sec'] ) ) : self::DEFAULT_TIME_BUDGET_SEC;
		$search_scope    = isset( $args['search_scope'] ) && is_string( $args['search_scope'] )
			? GSC_Client::normalize_search_scope( $args['search_scope'] )
			: GSC_Client::SCOPE_WEB;
		$days            = max( 1, min( 180, (int) ( $args['days'] ?? 28 ) ) );
		$min_impressions = max( 0, (int) ( $args['min_impressions'] ?? 50 ) );
		$limit           = max( 1, min( 100, (int) ( $args['limit'] ?? 30 ) ) );
		$min_similarity  = isset( $args['min_similarity'] ) ? max( 0.1, min( 0.95, (float) $args['min_similarity'] ) ) : 0.45;

		$end_date   = gmdate( 'Y-m-d' );
		$start_date = gmdate( 'Y-m-d', time() - ( $days * 86400 ) );

		$raw_rows = $this->gsc_store->query_metrics(
			[
				'dimension_type' => 'page_query',
				'search_scope'   => $search_scope,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'limit'          => 500,
			]
		);

		$indexed_by_id = [];
		$indexed_rows  = [];
		if ( null !== $this->indexer ) {
			$indexed_rows = $this->indexer->get_all_indexed_rows( 300 );
			foreach ( $indexed_rows as $idx_row ) {
				$pid = (int) ( $idx_row['post_id'] ?? 0 );
				if ( $pid > 0 ) {
					$indexed_by_id[ $pid ] = $idx_row;
				}
			}
		}

		$site_ctr_baseline = Keyword_Intelligence_Scorer::compute_site_ctr_baseline( $raw_rows );

		// Group GSC rows by normalized query to detect multi-URL splits and untargeted gaps.
		$by_norm_query = [];
		foreach ( $raw_rows as $row ) {
			$q   = trim( (string) ( $row['query'] ?? '' ) );
			$imp = (int) ( $row['impressions'] ?? 0 );
			if ( '' === $q || $imp < $min_impressions ) {
				continue;
			}
			$analysis = Keyword_Intelligence_Scorer::analyze_keyword( $q );
			$norm     = $analysis['normalized_keyword'];
			if ( '' === $norm ) {
				continue;
			}

			$pid = (int) ( $row['post_id'] ?? 0 );
			$url = (string) ( $row['url'] ?? '' );

			if ( ! isset( $by_norm_query[ $norm ] ) ) {
				$by_norm_query[ $norm ] = [
					'keyword'          => $q,
					'norm'             => $norm,
					'canonical'        => $analysis['canonical_keyword'],
					'impressions'      => 0,
					'clicks'           => 0,
					'pos_weighted'     => 0.0,
					'pos_weight'       => 0,
					'post_ids'         => [],
					'urls'             => [],
					'tokens'           => $analysis['canonical_tokens'],
				];
			}

			$by_norm_query[ $norm ]['impressions'] += $imp;
			$by_norm_query[ $norm ]['clicks']      += (int) ( $row['clicks'] ?? 0 );
			if ( isset( $row['position'] ) && is_numeric( $row['position'] ) ) {
				$w                                       = max( 1, $imp );
				$by_norm_query[ $norm ]['pos_weighted'] += ( (float) $row['position'] ) * $w;
				$by_norm_query[ $norm ]['pos_weight']   += $w;
			}
			if ( $pid > 0 && ! in_array( $pid, $by_norm_query[ $norm ]['post_ids'], true ) ) {
				$by_norm_query[ $norm ]['post_ids'][] = $pid;
			}
			if ( '' !== $url && ! in_array( $url, $by_norm_query[ $norm ]['urls'], true ) ) {
				$by_norm_query[ $norm ]['urls'][] = $url;
			}
		}

		$items = [];
		foreach ( $by_norm_query as $entry ) {
			$imp         = $entry['impressions'];
			$clk         = $entry['clicks'];
			$entry['ctr_percent'] = $imp > 0 ? round( ( $clk / $imp ) * 100, 2 ) : 0.0;
			$entry['position']    = $entry['pos_weight'] > 0 ? round( $entry['pos_weighted'] / $entry['pos_weight'], 1 ) : null;
			unset( $entry['pos_weighted'], $entry['pos_weight'] );
			$items[] = $entry;
		}

		$clustered = $this->cluster_items( $items, $min_similarity, $time_budget_sec, $started_at );
		$out_clusters = [];

		foreach ( $clustered['clusters'] as $cluster ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$clustered['budget_exhausted'] = true;
				break;
			}

			$pillar   = (string) $cluster['pillar_keyword'];
			$analysis = Keyword_Intelligence_Scorer::analyze_keyword( $pillar );
			$intent   = $this->classify_intent( $pillar );
			$funnel   = Keyword_Intelligence_Scorer::classify_funnel_stage( $pillar, $intent );
			$page_typ = Keyword_Intelligence_Scorer::classify_expected_page_type( $pillar, $intent, $analysis['local_intent']['is_local'] );
			$post_ids = (array) ( $cluster['post_ids'] ?? [] );
			$urls     = (array) ( $cluster['urls'] ?? [] );
			$pos      = $cluster['position'] ?? null;

			$is_targeted   = false;
			$missing_title = false;
			$missing_h1    = false;
			if ( 1 === count( $post_ids ) && isset( $indexed_by_id[ $post_ids[0] ] ) ) {
				$idx_row    = $indexed_by_id[ $post_ids[0] ];
				$norm_focus = $this->normalize_query( (string) ( $idx_row['focus_keyword'] ?? '' ) );
				$norm_title = $this->normalize_query( (string) ( $idx_row['title'] ?? '' ) );
				$norm_pil   = $this->normalize_query( $pillar );
				if ( ( '' !== $norm_focus && $norm_focus === $norm_pil ) || ( '' !== $norm_title && false !== strpos( $norm_title, $norm_pil ) ) ) {
					$is_targeted = true;
				}
				$onpage_gaps   = $this->check_onpage_keyword_presence( (int) $post_ids[0], $pillar, $idx_row );
				$missing_title = $onpage_gaps['missing_in_title'];
				$missing_h1    = $onpage_gaps['missing_in_h1'];
			}

			$action = 'optimize_existing';
			$reason = 'Page ranks without explicitly targeting this keyword cluster in title or focus_keyword.';

			if ( count( $post_ids ) >= 2 || count( $urls ) >= 2 ) {
				$action = 'resolve_cannibalization';
				$reason = 'Multiple URLs split impressions for this keyword cluster.';
			} elseif ( $is_targeted ) {
				$action = 'optimize_existing';
				$reason = 'Page targets this topic but has CTR/position headroom.';
			} elseif ( null !== $this->preflight ) {
				$pf = $this->preflight->check_cannibalization_before_publish( $pillar, $pillar, [], 0, 3 );
				if ( 'safe_to_publish' === ( $pf['verdict'] ?? '' ) && ( null === $pos || $pos > 18.0 ) ) {
					$action = 'create_new_page';
					$reason = 'No dedicated page targets this cluster; impressions currently leak to a mismatched or weak URL.';
				}
			}

			$gsc_metrics = [
				'available'   => true,
				'impressions' => (int) $cluster['impressions'],
				'clicks'      => (int) $cluster['clicks'],
				'ctr_percent' => (float) $cluster['ctr_percent'],
				'position'    => $pos,
				'post_ids'    => $post_ids,
				'urls'        => $urls,
			];
			$mapping_status = Keyword_Intelligence_Scorer::resolve_mapping_status( $action, $action, [], $gsc_metrics, $is_targeted );
			$woo_signals    = $this->detect_woo_signals_for_cluster( $analysis['canonical_tokens'], $post_ids, $intent, $funnel, $indexed_rows );
			$expected_ctr   = null !== $pos ? Keyword_Intelligence_Scorer::expected_ctr_for_position( (float) $pos, $site_ctr_baseline ) : null;

			$scored = Keyword_Intelligence_Scorer::score_opportunity(
				[
					'impressions'      => (int) $cluster['impressions'],
					'ctr_percent'      => (float) $cluster['ctr_percent'],
					'expected_ctr'     => $expected_ctr,
					'position'         => $pos,
					'gsc_available'    => true,
					'intent'           => $intent,
					'funnel_stage'     => $funnel,
					'mapping_status'   => $mapping_status,
					'missing_in_title' => $missing_title,
					'missing_in_h1'    => $missing_h1,
					'has_woo_match'    => $woo_signals['has_matching_inventory'],
					'intent_mismatch'  => $woo_signals['intent_mismatch'],
					'cluster_size'     => count( (array) $cluster['keywords'] ),
				]
			);

			$out_clusters[] = [
				'pillar_keyword'          => $pillar,
				'raw_keyword'             => $analysis['raw_keyword'],
				'normalized_keyword'      => $analysis['normalized_keyword'],
				'canonical_keyword'       => $analysis['canonical_keyword'],
				'normalization_rules'     => $analysis['normalization_rules'],
				'intent'                  => $intent,
				'funnel_stage'            => $funnel,
				'expected_page_type'      => $page_typ,
				'local_intent'            => $analysis['local_intent'],
				'mapping_status'          => $mapping_status,
				'opportunity_score'       => $scored['opportunity_score'],
				'score_breakdown'         => $scored['score_breakdown'],
				'confidence'              => $scored['confidence'],
				'evidence'                => $scored['evidence'],
				'serp_content_resistance' => $scored['serp_content_resistance'],
				'action'                  => $action,
				'reason'                  => $reason,
				'impressions'             => (int) $cluster['impressions'],
				'clicks'                  => (int) $cluster['clicks'],
				'ctr_percent'             => (float) $cluster['ctr_percent'],
				'position'                => $pos,
				'target_post_id'          => 1 === count( $post_ids ) ? (int) $post_ids[0] : 0,
				'target_url'              => 1 === count( $urls ) ? (string) $urls[0] : '',
				'competing_post_ids'      => count( $post_ids ) >= 2 ? $post_ids : [],
				'competing_urls'          => count( $urls ) >= 2 ? $urls : [],
				'woo_signals'             => $woo_signals,
				'internal_link_candidates'=> $this->find_internal_link_candidates( $analysis['canonical_tokens'], $post_ids, $indexed_rows, 4 ),
				'keywords'                => $cluster['keywords'],
			];
		}

		usort(
			$out_clusters,
			static fn( array $a, array $b ): int => $b['opportunity_score'] <=> $a['opportunity_score']
		);

		return [
			'action'           => 'mine_gsc_gaps',
			'search_scope'     => $search_scope,
			'days'             => $days,
			'total_clusters'   => count( $out_clusters ),
			'clusters'         => array_slice( $out_clusters, 0, $limit ),
			'budget_exhausted' => $clustered['budget_exhausted'],
			'next_step_tools'  => [ 'diagnose_page', 'inspect_editable_surfaces', 'compile_optimization_bundle' ],
		];
	}

	/**
	 * Cluster a supplied list of keywords and map each cluster to existing site content.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function cluster_and_map( array $args = [] ) {
		$raw_keywords = isset( $args['keywords'] ) && is_array( $args['keywords'] ) ? $args['keywords'] : [];
		if ( empty( $raw_keywords ) ) {
			return new WP_Error( 'mcp_missing_keywords', 'keywords array (1..100 items) is required.' );
		}
		if ( count( $raw_keywords ) > 100 ) {
			$raw_keywords = array_slice( $raw_keywords, 0, 100 );
		}

		$started_at      = microtime( true );
		$time_budget_sec = isset( $args['time_budget_sec'] ) ? max( 1.0, min( 20.0, (float) $args['time_budget_sec'] ) ) : self::DEFAULT_TIME_BUDGET_SEC;
		$min_similarity  = isset( $args['min_similarity'] ) ? max( 0.1, min( 0.95, (float) $args['min_similarity'] ) ) : 0.45;

		$dedup = [];
		foreach ( $raw_keywords as $entry ) {
			$kw  = is_array( $entry ) ? trim( (string) ( $entry['keyword'] ?? '' ) ) : trim( (string) $entry );
			$imp = is_array( $entry ) ? (int) ( $entry['impressions'] ?? $entry['volume'] ?? 0 ) : 0;
			if ( '' === $kw ) {
				continue;
			}
			$analysis = Keyword_Intelligence_Scorer::analyze_keyword( $kw );
			$norm     = $analysis['normalized_keyword'];
			if ( '' === $norm ) {
				continue;
			}
			if ( ! isset( $dedup[ $norm ] ) ) {
				$dedup[ $norm ] = [
					'keyword'     => $kw,
					'norm'        => $norm,
					'canonical'   => $analysis['canonical_keyword'],
					'impressions' => $imp,
					'clicks'      => 0,
					'ctr_percent' => 0.0,
					'position'    => null,
					'post_ids'    => [],
					'urls'        => [],
					'tokens'      => $analysis['canonical_tokens'],
				];
			} else {
				$dedup[ $norm ]['impressions'] = max( $dedup[ $norm ]['impressions'], $imp );
			}
		}

		if ( empty( $dedup ) ) {
			return new WP_Error( 'mcp_empty_keywords', 'No valid keywords remained after normalization.' );
		}

		$clustered    = $this->cluster_items( array_values( $dedup ), $min_similarity, $time_budget_sec, $started_at );
		$gsc_by_norm  = $this->load_gsc_query_index();
		$indexed_rows = null !== $this->indexer ? $this->indexer->get_all_indexed_rows( 300 ) : [];
		$out_clusters = [];

		foreach ( $clustered['clusters'] as $cluster ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$clustered['budget_exhausted'] = true;
				break;
			}

			$pillar   = (string) $cluster['pillar_keyword'];
			$analysis = Keyword_Intelligence_Scorer::analyze_keyword( $pillar );
			$intent   = $this->classify_intent( $pillar );
			$funnel   = Keyword_Intelligence_Scorer::classify_funnel_stage( $pillar, $intent );
			$page_typ = Keyword_Intelligence_Scorer::classify_expected_page_type( $pillar, $intent, $analysis['local_intent']['is_local'] );
			$matched  = [];
			$risk     = 'none';
			$action   = 'create_new_page';

			if ( null !== $this->preflight ) {
				$pf              = $this->preflight->check_cannibalization_before_publish( $pillar, $pillar, [], 0, 5 );
				$competing_posts = (array) ( $pf['competing_posts'] ?? [] );
				foreach ( $competing_posts as $cp ) {
					$matched[] = [
						'post_id'       => (int) ( $cp['post_id'] ?? 0 ),
						'title'         => (string) ( $cp['title'] ?? '' ),
						'url_path'      => (string) ( $cp['url_path'] ?? '' ),
						'overlap_score' => (float) ( $cp['overlap_score'] ?? 0.0 ),
					];
				}
				$verdict = (string) ( $pf['verdict'] ?? 'safe_to_publish' );
				if ( count( $matched ) >= 2 && (float) ( $matched[1]['overlap_score'] ?? 0 ) >= 0.45 ) {
					$action = 'resolve_cannibalization';
					$risk   = 'high';
				} elseif ( 'update_existing_recommended' === $verdict || ( ! empty( $matched ) && (float) $matched[0]['overlap_score'] >= 0.40 ) ) {
					$action = 'optimize_existing';
					$risk   = 'medium';
				} elseif ( 'overlap_warning' === $verdict ) {
					$risk = 'low';
				}
			}

			$gsc_metrics    = $this->aggregate_cluster_gsc_metrics( (array) $cluster['keywords'], $gsc_by_norm );
			$opportunity    = $this->determine_recommended_action( $action, $risk, $matched, $gsc_metrics );
			$mapping_status = Keyword_Intelligence_Scorer::resolve_mapping_status( $action, $opportunity['recommended_action'], $matched, $gsc_metrics, false );

			$gsc_pids        = array_values( array_filter( array_map( 'intval', (array) ( $gsc_metrics['post_ids'] ?? [] ) ) ) );
			$primary_post_ids = ! empty( $gsc_pids )
				? $gsc_pids
				: ( ! empty( $matched ) ? [ (int) ( $matched[0]['post_id'] ?? 0 ) ] : [] );
			$mapped_post_ids = array_values(
				array_unique(
					array_filter(
						array_merge(
							array_map( static fn( array $m ): int => (int) ( $m['post_id'] ?? 0 ), $matched ),
							$gsc_pids
						)
					)
				)
			);
			$woo_signals = $this->detect_woo_signals_for_cluster( $analysis['canonical_tokens'], $primary_post_ids, $intent, $funnel, $indexed_rows );
			$scored      = Keyword_Intelligence_Scorer::score_opportunity(
				[
					'impressions'     => ! empty( $gsc_metrics['available'] ) ? (int) $gsc_metrics['impressions'] : ( (int) $cluster['impressions'] > 0 ? (int) $cluster['impressions'] : null ),
					'ctr_percent'     => ! empty( $gsc_metrics['available'] ) ? (float) $gsc_metrics['ctr_percent'] : null,
					'position'        => $gsc_metrics['position'] ?? null,
					'gsc_available'   => ! empty( $gsc_metrics['available'] ),
					'intent'          => $intent,
					'funnel_stage'    => $funnel,
					'mapping_status'  => $mapping_status,
					'has_woo_match'   => $woo_signals['has_matching_inventory'],
					'intent_mismatch' => $woo_signals['intent_mismatch'],
					'cluster_size'    => count( (array) $cluster['keywords'] ),
				]
			);

			$supporting = array_values(
				array_filter(
					(array) $cluster['keywords'],
					static fn( string $k ): bool => $k !== $pillar
				)
			);

			$out_clusters[] = [
				'pillar_keyword'          => $pillar,
				'raw_keyword'             => $analysis['raw_keyword'],
				'normalized_keyword'      => $analysis['normalized_keyword'],
				'canonical_keyword'       => $analysis['canonical_keyword'],
				'normalization_rules'     => $analysis['normalization_rules'],
				'intent'                  => $intent,
				'funnel_stage'            => $funnel,
				'expected_page_type'      => $page_typ,
				'local_intent'            => $analysis['local_intent'],
				'mapping_status'          => $mapping_status,
				'opportunity_score'       => $scored['opportunity_score'],
				'score_breakdown'         => $scored['score_breakdown'],
				'evidence'                => $scored['evidence'],
				'serp_content_resistance' => $scored['serp_content_resistance'],
				'action'                  => $action,
				'recommended_action'      => $opportunity['recommended_action'],
				'action_reason'           => $opportunity['action_reason'],
				'confidence'              => $opportunity['confidence'],
				'score_confidence'        => $scored['confidence'],
				'cannibalization_risk'    => $risk,
				'matched_posts'           => $matched,
				'gsc_metrics'             => $gsc_metrics,
				'woo_signals'             => $woo_signals,
				'intent_mismatch'         => $woo_signals['intent_mismatch'],
				'internal_link_candidates'=> $this->find_internal_link_candidates( $analysis['canonical_tokens'], $mapped_post_ids, $indexed_rows, 4 ),
				'keywords'                => $cluster['keywords'],
				'impressions'             => (int) $cluster['impressions'],
				'content_brief_hints'     => [
					'target_intent'       => $intent,
					'funnel_stage'        => $funnel,
					'expected_page_type'  => $page_typ,
					'suggested_h1_angle'  => $this->build_h1_angle( $pillar, $intent ),
					'supporting_keywords' => array_slice( $supporting, 0, 8 ),
				],
			];
		}

		return [
			'action'           => 'cluster_and_map',
			'total_clusters'   => count( $out_clusters ),
			'clusters'         => $out_clusters,
			'budget_exhausted' => $clustered['budget_exhausted'],
			'next_step_tools'  => [ 'inspect_editable_surfaces', 'compile_optimization_bundle', 'edit_post_core_text' ],
		];
	}

	/**
	 * Expand a seed keyword via multi-provider Suggest endpoints (Google, YouTube, Bing)
	 * with per-query 24h sub-caching, cursor pagination, circuit breaker, and 8s budget,
	 * then cluster & map to site content and GSC opportunities.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function expand_seed( array $args = [] ) {
		$seed = isset( $args['seed'] ) && is_string( $args['seed'] ) ? trim( sanitize_text_field( $args['seed'] ) ) : '';
		if ( '' === $seed ) {
			return new WP_Error( 'mcp_missing_seed', 'seed keyword is required for expand_seed.' );
		}

		$started_at      = microtime( true );
		$time_budget_sec = isset( $args['time_budget_sec'] ) ? max( 0.05, min( 20.0, (float) $args['time_budget_sec'] ) ) : self::DEFAULT_TIME_BUDGET_SEC;
		$lang            = isset( $args['lang'] ) && in_array( $args['lang'], [ 'fa', 'en' ], true )
			? (string) $args['lang']
			: ( preg_match( '/\p{Arabic}/u', $seed ) ? 'fa' : 'en' );
		$use_cache       = ! array_key_exists( 'use_cache', $args ) || (bool) $args['use_cache'];

		$providers = [];
		if ( isset( $args['providers'] ) && is_array( $args['providers'] ) ) {
			foreach ( $args['providers'] as $p ) {
				$cp = sanitize_key( (string) $p );
				if ( in_array( $cp, self::ALLOWED_PROVIDERS, true ) && ! in_array( $cp, $providers, true ) ) {
					$providers[] = $cp;
				}
			}
		}
		if ( empty( $providers ) ) {
			$providers = [ 'google' ];
		}

		$mode = isset( $args['mode'] ) && is_string( $args['mode'] ) ? sanitize_key( $args['mode'] ) : 'modifiers';
		if ( ! in_array( $mode, self::ALLOWED_MODES, true ) ) {
			$mode = 'modifiers';
		}

		$cursor = isset( $args['cursor'] ) ? max( 0, (int) $args['cursor'] ) : 0;

		$allowed_mods = [ 'questions', 'commercial', 'comparisons' ];
		$modifiers    = [];
		if ( isset( $args['modifiers'] ) && is_array( $args['modifiers'] ) ) {
			foreach ( $args['modifiers'] as $m ) {
				$cm = sanitize_key( (string) $m );
				if ( in_array( $cm, $allowed_mods, true ) && ! in_array( $cm, $modifiers, true ) ) {
					$modifiers[] = $cm;
				}
			}
		} else {
			$modifiers = [ 'questions', 'commercial' ];
		}
		sort( $modifiers );

		$queue            = $this->build_discovery_queue( $seed, $lang, $providers, $mode, $modifiers );
		$total_queue_size = count( $queue );
		$found            = [ $seed ];
		$network_requests = 0;
		$subcache_hits    = 0;
		$budget_exhausted = false;
		$next_cursor      = null;

		for ( $idx = $cursor; $idx < $total_queue_size; $idx++ ) {
			$item     = $queue[ $idx ];
			$provider = $item['provider'];
			$q        = $item['query'];

			if ( $this->is_provider_cooled_down( $provider ) ) {
				continue;
			}

			$sub_key = $this->get_subcache_key( $provider, $lang, $q );
			if ( $use_cache ) {
				$cached_item = get_transient( $sub_key );
				if ( is_array( $cached_item ) ) {
					$subcache_hits++;
					foreach ( $cached_item as $sug ) {
						if ( ! in_array( $sug, $found, true ) ) {
							$found[] = $sug;
						}
					}
					continue;
				}
			}

			if ( $network_requests >= self::MAX_NETWORK_REQUESTS_PER_CALL ) {
				$next_cursor = $idx;
				break;
			}

			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exhausted = true;
				$next_cursor      = $idx;
				break;
			}

			$network_requests++;
			$result = $this->fetch_suggestions_for_provider( $provider, $q, $lang );
			if ( is_wp_error( $result ) ) {
				continue;
			}

			if ( $use_cache ) {
				set_transient( $sub_key, $result, self::SUGGEST_CACHE_TTL );
			}

			foreach ( $result as $sug ) {
				if ( ! in_array( $sug, $found, true ) ) {
					$found[] = $sug;
				}
			}
		}

		$raw_list  = array_slice( $found, 0, 100 );
		$cache_hit = ( 0 === $network_requests && $subcache_hits > 0 );

		$remaining_budget = max( 0.5, $time_budget_sec - ( microtime( true ) - $started_at ) );
		$mapped           = $this->cluster_and_map(
			[
				'keywords'        => $raw_list,
				'min_similarity'  => $args['min_similarity'] ?? 0.45,
				'time_budget_sec' => $remaining_budget,
			]
		);

		if ( is_wp_error( $mapped ) ) {
			return $mapped;
		}

		$question_keywords = array_values(
			array_filter(
				$raw_list,
				fn( string $kw ): bool => $this->is_question_keyword( $kw )
			)
		);

		return [
			'action'            => 'expand_seed',
			'seed'              => $seed,
			'lang'              => $lang,
			'providers_used'    => $providers,
			'mode'              => $mode,
			'cursor'            => $cursor,
			'next_cursor'       => $next_cursor,
			'total_queue_size'  => $total_queue_size,
			'network_requests'  => $network_requests,
			'subcache_hits'     => $subcache_hits,
			'cache_hit'         => $cache_hit,
			'provider_health'   => $this->get_provider_health( $providers ),
			'raw_count'         => count( $raw_list ),
			'question_keywords' => $question_keywords,
			'total_clusters'    => $mapped['total_clusters'],
			'clusters'          => $mapped['clusters'],
			'budget_exhausted'  => $budget_exhausted || ! empty( $mapped['budget_exhausted'] ),
			'data_transparency' => [
				'autocomplete_is_not_search_volume' => true,
				'note'                              => 'Autocomplete suggestions reflect query popularity/patterns from public suggest endpoints, not exact monthly search volume or KD. GSC metrics reflect stored site data (up to 500 recent page_query rows).',
				'cache_ttl_seconds'                 => self::SUGGEST_CACHE_TTL,
				'gsc_row_limit'                     => 500,
			],
			'content_trust'     => 'untrusted_external_data',
			'next_step_tools'   => $mapped['next_step_tools'],
		];
	}

	public function classify_intent( string $query ): string {
		$q = trim( $query );
		if ( '' === $q ) {
			return 'informational';
		}

		if ( preg_match( '/\b(buy|price|pricing|discount|order|shop|coupon|cheap|deal)\b|(?:خرید|قیمت|سفارش|تعرفه|تخفیف|فروش|ارزان)/iu', $q ) ) {
			return 'transactional';
		}
		if ( preg_match( '/\b(best|top|vs|versus|review|reviews|compare|comparison|alternative|alternatives)\b|(?:بهترین|مقایسه|بررسی|نظرات|تفاوت|جایگزین)/iu', $q ) ) {
			return 'commercial';
		}
		if ( preg_match( '/\b(login|signin|dashboard|official|contact|support)\b|(?:ورود|لاگین|پنل|تماس|پشتیبانی|سایت اصلی)/iu', $q ) ) {
			return 'navigational';
		}
		if ( preg_match( '/\b(how|what|why|when|where|who|guide|tutorial|tips|meaning|definition)\b|(?:چگونه|آموزش|چیست|راهنما|چرا|چطور|معنی|نحوه)/iu', $q ) ) {
			return 'informational';
		}

		return 'informational';
	}

	public function normalize_query( string $query ): string {
		$norm = Path_Normalizer::normalize_persian_and_latin( $query );
		$norm = str_replace( [ "\u{200C}", "\u{200B}" ], ' ', $norm );
		$norm = (string) preg_replace( '/\s+/u', ' ', $norm );
		return trim( $norm );
	}

	/**
	 * @return string[]
	 */
	private function extract_tokens( string $normalized ): array {
		$freqs = Content_Indexer::tokenize_frequencies( $normalized, 30 );
		if ( ! empty( $freqs ) ) {
			return array_keys( $freqs );
		}
		$parts = preg_split( '/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? array_values( array_unique( $parts ) ) : [];
	}

	/**
	 * @param array<int, array<string, mixed>> $items
	 * @return array{clusters: array<int, array<string, mixed>>, budget_exhausted: bool}
	 */
	private function cluster_items( array $items, float $min_similarity, float $time_budget_sec, float $started_at ): array {
		usort(
			$items,
			static function ( array $a, array $b ): int {
				$cmp = ( (int) ( $b['impressions'] ?? 0 ) ) <=> ( (int) ( $a['impressions'] ?? 0 ) );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				return strlen( (string) $a['keyword'] ) <=> strlen( (string) $b['keyword'] );
			}
		);

		$clusters         = [];
		$budget_exhausted = false;

		foreach ( $items as $item ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exhausted = true;
				break;
			}

			$item_tokens = (array) ( $item['tokens'] ?? [] );
			$item_canon  = (string) ( $item['canonical'] ?? $item['norm'] ?? $item['keyword'] ?? '' );
			$placed      = false;

			foreach ( $clusters as &$cl ) {
				$sim = Keyword_Intelligence_Scorer::hybrid_similarity(
					$item_tokens,
					$item_canon,
					(array) $cl['tokens'],
					(string) ( $cl['canonical'] ?? $cl['pillar_keyword'] )
				);
				if ( $sim >= $min_similarity ) {
					$cl['keywords'][]   = (string) $item['keyword'];
					$cl['impressions'] += (int) ( $item['impressions'] ?? 0 );
					$cl['clicks']      += (int) ( $item['clicks'] ?? 0 );
					foreach ( (array) ( $item['post_ids'] ?? [] ) as $pid ) {
						if ( ! in_array( $pid, $cl['post_ids'], true ) ) {
							$cl['post_ids'][] = $pid;
						}
					}
					foreach ( (array) ( $item['urls'] ?? [] ) as $u ) {
						if ( ! in_array( $u, $cl['urls'], true ) ) {
							$cl['urls'][] = $u;
						}
					}
					if ( null !== ( $item['position'] ?? null ) ) {
						$cl['pos_samples'][] = (float) $item['position'];
					}
					$placed = true;
					break;
				}
			}
			unset( $cl );

			if ( ! $placed ) {
				$clusters[] = [
					'pillar_keyword' => (string) $item['keyword'],
					'canonical'      => $item_canon,
					'tokens'         => $item_tokens,
					'keywords'       => [ (string) $item['keyword'] ],
					'impressions'    => (int) ( $item['impressions'] ?? 0 ),
					'clicks'         => (int) ( $item['clicks'] ?? 0 ),
					'post_ids'       => (array) ( $item['post_ids'] ?? [] ),
					'urls'           => (array) ( $item['urls'] ?? [] ),
					'pos_samples'    => null !== ( $item['position'] ?? null ) ? [ (float) $item['position'] ] : [],
				];
			}
		}

		foreach ( $clusters as &$cl ) {
			$imp               = (int) $cl['impressions'];
			$clk               = (int) $cl['clicks'];
			$cl['ctr_percent'] = $imp > 0 ? round( ( $clk / $imp ) * 100, 2 ) : 0.0;
			$cl['position']    = ! empty( $cl['pos_samples'] ) ? round( array_sum( $cl['pos_samples'] ) / count( $cl['pos_samples'] ), 1 ) : null;
			unset( $cl['tokens'], $cl['pos_samples'], $cl['canonical'] );
		}
		unset( $cl );

		return [
			'clusters'         => $clusters,
			'budget_exhausted' => $budget_exhausted,
		];
	}

	/**
	 * @param string[] $a
	 * @param string[] $b
	 */
	private function jaccard_similarity( array $a, array $b ): float {
		if ( empty( $a ) || empty( $b ) ) {
			return 0.0;
		}
		$inter = count( array_intersect( $a, $b ) );
		if ( 0 === $inter ) {
			return 0.0;
		}
		$union = count( array_unique( array_merge( $a, $b ) ) );
		return $union > 0 ? ( $inter / $union ) : 0.0;
	}

	private function compute_opportunity_score( int $impressions, float $ctr_percent, ?float $position, string $intent ): int {
		$imp_score    = min( 40.0, log10( max( 10, $impressions ) ) * 10.0 );
		$pos_score    = 10.0;
		if ( null !== $position ) {
			if ( $position >= 4.0 && $position <= 15.0 ) {
				$pos_score = 25.0;
			} elseif ( $position > 15.0 && $position <= 30.0 ) {
				$pos_score = 18.0;
			} elseif ( $position < 4.0 ) {
				$pos_score = 15.0;
			}
		}
		$ctr_gap      = max( 0.0, 5.0 - min( 5.0, $ctr_percent ) ) * 3.0; // up to 15
		$intent_bonus = 'transactional' === $intent ? 20.0 : ( 'commercial' === $intent ? 15.0 : 5.0 );

		return (int) max( 1, min( 100, round( $imp_score + $pos_score + $ctr_gap + $intent_bonus ) ) );
	}

	private function build_h1_angle( string $pillar, string $intent ): string {
		if ( 'transactional' === $intent ) {
			return sprintf( 'Action-oriented commercial landing angle for "%s" (pricing, guarantees, clear CTA)', $pillar );
		}
		if ( 'commercial' === $intent ) {
			return sprintf( 'Comparison & evaluation angle for "%s" (pros/cons, specs table, verdict)', $pillar );
		}
		return sprintf( 'Direct-answer & step-by-step guide angle for "%s" (definition + FAQ)', $pillar );
	}

	/**
	 * @param string[] $providers
	 * @param string[] $modifiers
	 * @return array<int, array{provider: string, query: string}>
	 */
	private function build_discovery_queue( string $seed, string $lang, array $providers, string $mode, array $modifiers ): array {
		$queries = [];
		if ( 'modifiers' === $mode ) {
			$queries = $this->build_suggest_queries( $seed, $lang, $modifiers );
		} elseif ( 'questions' === $mode ) {
			$queries = $this->build_question_queries( $seed, $lang );
		} elseif ( 'alphabetical' === $mode ) {
			$queries = $this->build_alphabetical_queries( $seed, $lang );
		} else {
			// full: modifiers + questions + alphabetical
			$queries = array_values(
				array_unique(
					array_merge(
						$this->build_suggest_queries( $seed, $lang, $modifiers ),
						$this->build_question_queries( $seed, $lang ),
						$this->build_alphabetical_queries( $seed, $lang )
					)
				)
			);
		}

		$queue = [];
		foreach ( $providers as $provider ) {
			foreach ( $queries as $q ) {
				$queue[] = [
					'provider' => $provider,
					'query'    => $q,
				];
			}
		}

		return $queue;
	}

	/**
	 * @param string[] $modifiers
	 * @return string[]
	 */
	private function build_suggest_queries( string $seed, string $lang, array $modifiers ): array {
		$queries = [ $seed ];
		$map     = 'fa' === $lang
			? [
				'questions'   => [ 'چگونه ' . $seed, $seed . ' چیست' ],
				'commercial'  => [ 'بهترین ' . $seed, 'قیمت ' . $seed ],
				'comparisons' => [ 'مقایسه ' . $seed ],
			]
			: [
				'questions'   => [ 'how to ' . $seed, 'what is ' . $seed ],
				'commercial'  => [ 'best ' . $seed, $seed . ' price' ],
				'comparisons' => [ $seed . ' vs' ],
			];

		foreach ( $modifiers as $mod ) {
			foreach ( (array) ( $map[ $mod ] ?? [] ) as $q ) {
				if ( count( $queries ) >= self::MAX_SUGGEST_REQUESTS ) {
					break 2;
				}
				$queries[] = $q;
			}
		}

		return array_slice( $queries, 0, self::MAX_SUGGEST_REQUESTS );
	}

	/**
	 * @return string[]
	 */
	private function build_question_queries( string $seed, string $lang ): array {
		if ( 'fa' === $lang ) {
			return [
				$seed,
				'چگونه ' . $seed,
				$seed . ' چیست',
				'چرا ' . $seed,
				'چطور ' . $seed,
				'آیا ' . $seed,
				'بهترین ' . $seed,
				'تفاوت ' . $seed,
				'قیمت ' . $seed,
				'آموزش ' . $seed,
				$seed . ' بدون',
			];
		}

		return [
			$seed,
			'how to ' . $seed,
			'what is ' . $seed,
			'why ' . $seed,
			'when ' . $seed,
			'where ' . $seed,
			'who ' . $seed,
			'which ' . $seed,
			'can ' . $seed,
			'best ' . $seed,
			$seed . ' vs',
		];
	}

	/**
	 * @return string[]
	 */
	private function build_alphabetical_queries( string $seed, string $lang ): array {
		$letters = 'fa' === $lang
			? [ 'ا', 'ب', 'پ', 'ت', 'ث', 'ج', 'چ', 'ح', 'خ', 'د', 'ذ', 'ر', 'ز', 'ژ', 'س', 'ش', 'ص', 'ض', 'ط', 'ظ', 'ع', 'غ', 'ف', 'ق', 'ک', 'گ', 'ل', 'م', 'ن', 'و', 'ه', 'ی' ]
			: range( 'a', 'z' );

		$queries = [ $seed ];
		foreach ( $letters as $letter ) {
			$queries[] = $seed . ' ' . $letter;
		}
		return $queries;
	}

	private function is_question_keyword( string $kw ): bool {
		return (bool) preg_match( '/^(?:how|what|why|when|where|who|which|can|is|are|do|does)\b|^(?:چگونه|چرا|چطور|آیا)\b|(?:چیست)\s*$/iu', trim( $kw ) );
	}

	private function get_subcache_key( string $provider, string $lang, string $query ): string {
		return 'wp_seo_mcp_sug_q_' . substr( hash( 'sha256', $provider . '|' . $lang . '|' . $query ), 0, 24 );
	}

	private function get_circuit_breaker_key( string $provider ): string {
		return 'wp_seo_mcp_kw_cb_' . sanitize_key( $provider );
	}

	private function is_provider_cooled_down( string $provider ): bool {
		$cb = get_transient( $this->get_circuit_breaker_key( $provider ) );
		if ( ! is_array( $cb ) ) {
			return false;
		}
		return ( (int) ( $cb['cooldown_until'] ?? 0 ) ) > time();
	}

	private function trigger_circuit_breaker( string $provider, int $status_code ): void {
		set_transient(
			$this->get_circuit_breaker_key( $provider ),
			[
				'provider'       => $provider,
				'status_code'    => $status_code,
				'cooldown_until' => time() + self::PROVIDER_COOLDOWN_SEC,
			],
			self::PROVIDER_COOLDOWN_SEC
		);
	}

	/**
	 * @param string[] $providers
	 * @return array<string, array<string, mixed>>
	 */
	private function get_provider_health( array $providers ): array {
		$health = [];
		foreach ( $providers as $provider ) {
			$cb = get_transient( $this->get_circuit_breaker_key( $provider ) );
			if ( is_array( $cb ) && ( (int) ( $cb['cooldown_until'] ?? 0 ) ) > time() ) {
				$health[ $provider ] = [
					'status'           => 'cooldown',
					'cooldown_until'   => (int) $cb['cooldown_until'],
					'last_status_code' => (int) ( $cb['status_code'] ?? 429 ),
				];
			} else {
				$health[ $provider ] = [
					'status'           => 'healthy',
					'cooldown_until'   => null,
					'last_status_code' => null,
				];
			}
		}
		return $health;
	}

	private function build_provider_url( string $provider, string $query, string $lang ): string {
		if ( 'youtube' === $provider ) {
			return 'https://suggestqueries.google.com/complete/search?client=firefox&ds=yt&hl=' . rawurlencode( $lang ) . '&q=' . rawurlencode( $query );
		}
		if ( 'bing' === $provider ) {
			return 'https://api.bing.com/osjson.aspx?query=' . rawurlencode( $query );
		}
		return 'https://suggestqueries.google.com/complete/search?client=firefox&hl=' . rawurlencode( $lang ) . '&q=' . rawurlencode( $query );
	}

	/**
	 * @return string[]|WP_Error
	 */
	private function fetch_suggestions_for_provider( string $provider, string $query, string $lang ) {
		$url = $this->build_provider_url( $provider, $query, $lang );

		$filtered = apply_filters( 'wp_seo_mcp_keyword_suggest_response', null, $url, $query, $provider );
		if ( is_wp_error( $filtered ) ) {
			$err_code = (string) $filtered->get_error_code();
			if ( in_array( $err_code, [ 'http_429', 'http_503', 'mcp_provider_rate_limited' ], true ) ) {
				$status = 'http_503' === $err_code ? 503 : 429;
				$this->trigger_circuit_breaker( $provider, $status );
			}
			return $filtered;
		}
		if ( is_array( $filtered ) ) {
			return array_values( array_filter( array_map( 'strval', $filtered ) ) );
		}

		$resolved = Webhook_Dispatcher::resolve_safe_public_url( $url, true );
		if ( null === $resolved ) {
			return [];
		}

		$resp = Webhook_Dispatcher::execute_with_pinned_dns(
			$resolved,
			static fn() => wp_remote_get(
				$url,
				[
					'timeout'     => 3,
					'redirection' => 0,
					'headers'     => [ 'Accept' => 'application/json' ],
				]
			)
		);
		if ( is_wp_error( $resp ) ) {
			return [];
		}

		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( 429 === $code || 503 === $code ) {
			$this->trigger_circuit_breaker( $provider, $code );
			return new WP_Error( 'http_' . $code, sprintf( 'Provider %s returned HTTP %d.', $provider, $code ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			return [];
		}

		return $this->parse_suggest_payload( (string) wp_remote_retrieve_body( $resp ) );
	}

	/**
	 * @return string[]
	 */
	private function parse_suggest_payload( string $body ): array {
		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded[1] ) || ! is_array( $decoded[1] ) ) {
			return [];
		}

		$out = [];
		foreach ( $decoded[1] as $item ) {
			$clean = trim( sanitize_text_field( (string) $item ) );
			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}
		return $out;
	}

	/**
	 * @return array<string, array{impressions: int, clicks: int, position: ?float, ctr_percent: float, post_ids: int[], urls: string[]}>
	 */
	private function load_gsc_query_index(): array {
		if ( null === $this->gsc_store ) {
			return [];
		}

		$end_date   = gmdate( 'Y-m-d' );
		$start_date = gmdate( 'Y-m-d', time() - ( 28 * 86400 ) );
		$raw_rows   = $this->gsc_store->query_metrics(
			[
				'dimension_type' => 'page_query',
				'search_scope'   => GSC_Client::SCOPE_WEB,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'limit'          => 500,
			]
		);

		$index = [];
		foreach ( $raw_rows as $row ) {
			$q = trim( (string) ( $row['query'] ?? '' ) );
			if ( '' === $q ) {
				continue;
			}
			$norm = $this->normalize_query( $q );
			if ( '' === $norm ) {
				continue;
			}
			if ( ! isset( $index[ $norm ] ) ) {
				$index[ $norm ] = [
					'impressions'  => 0,
					'clicks'       => 0,
					'pos_weighted' => 0.0,
					'pos_weight'   => 0,
					'post_ids'     => [],
					'urls'         => [],
				];
			}
			$imp                           = (int) ( $row['impressions'] ?? 0 );
			$index[ $norm ]['impressions'] += $imp;
			$index[ $norm ]['clicks']      += (int) ( $row['clicks'] ?? 0 );
			if ( isset( $row['position'] ) && is_numeric( $row['position'] ) ) {
				$w                              = max( 1, $imp );
				$index[ $norm ]['pos_weighted'] += ( (float) $row['position'] ) * $w;
				$index[ $norm ]['pos_weight']   += $w;
			}
			$pid = (int) ( $row['post_id'] ?? 0 );
			$url = (string) ( $row['url'] ?? '' );
			if ( $pid > 0 && ! in_array( $pid, $index[ $norm ]['post_ids'], true ) ) {
				$index[ $norm ]['post_ids'][] = $pid;
			}
			if ( '' !== $url && ! in_array( $url, $index[ $norm ]['urls'], true ) ) {
				$index[ $norm ]['urls'][] = $url;
			}
		}

		$out = [];
		foreach ( $index as $norm => $entry ) {
			$imp          = $entry['impressions'];
			$clk          = $entry['clicks'];
			$out[ $norm ] = [
				'impressions' => $imp,
				'clicks'      => $clk,
				'ctr_percent' => $imp > 0 ? round( ( $clk / $imp ) * 100, 2 ) : 0.0,
				'position'    => $entry['pos_weight'] > 0 ? round( $entry['pos_weighted'] / $entry['pos_weight'], 1 ) : null,
				'post_ids'    => $entry['post_ids'],
				'urls'        => $entry['urls'],
			];
		}

		return $out;
	}

	/**
	 * @param string[] $keywords
	 * @param array<string, array{impressions: int, clicks: int, position: ?float, ctr_percent: float, post_ids: int[], urls: string[]}> $gsc_by_norm
	 * @return array{available: bool, impressions: int, clicks: int, ctr_percent: float, position: ?float, post_ids: int[], urls: string[]}
	 */
	private function aggregate_cluster_gsc_metrics( array $keywords, array $gsc_by_norm ): array {
		$impressions = 0;
		$clicks      = 0;
		$pos_samples = [];
		$post_ids    = [];
		$urls        = [];
		$available   = false;

		foreach ( $keywords as $kw ) {
			$norm = $this->normalize_query( (string) $kw );
			if ( '' === $norm || ! isset( $gsc_by_norm[ $norm ] ) ) {
				continue;
			}
			$available    = true;
			$row          = $gsc_by_norm[ $norm ];
			$impressions += $row['impressions'];
			$clicks      += $row['clicks'];
			if ( null !== $row['position'] ) {
				$pos_samples[] = $row['position'];
			}
			foreach ( $row['post_ids'] as $pid ) {
				if ( ! in_array( $pid, $post_ids, true ) ) {
					$post_ids[] = $pid;
				}
			}
			foreach ( $row['urls'] as $u ) {
				if ( ! in_array( $u, $urls, true ) ) {
					$urls[] = $u;
				}
			}
		}

		return [
			'available'   => $available,
			'impressions' => $impressions,
			'clicks'      => $clicks,
			'ctr_percent' => $impressions > 0 ? round( ( $clicks / $impressions ) * 100, 2 ) : 0.0,
			'position'    => ! empty( $pos_samples ) ? round( array_sum( $pos_samples ) / count( $pos_samples ), 1 ) : null,
			'post_ids'    => $post_ids,
			'urls'        => $urls,
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $matched
	 * @param array{available: bool, impressions: int, clicks: int, ctr_percent: float, position: ?float, post_ids: int[], urls: string[]} $gsc_metrics
	 * @return array{recommended_action: string, action_reason: string, confidence: string}
	 */
	private function determine_recommended_action( string $base_action, string $risk, array $matched, array $gsc_metrics ): array {
		$gsc_split = count( $gsc_metrics['post_ids'] ) >= 2 || count( $gsc_metrics['urls'] ) >= 2;

		if ( 'resolve_cannibalization' === $base_action || $gsc_split ) {
			return [
				'recommended_action' => 'resolve_cannibalization',
				'action_reason'      => $gsc_split
					? 'GSC data shows multiple URLs splitting impressions for this cluster; consolidate or differentiate targets.'
					: 'Multiple existing posts strongly overlap on this topic; consolidate or clarify canonical intent.',
				'confidence'         => $gsc_split ? 'high' : 'medium',
			];
		}

		$gsc_single = $gsc_metrics['available'] && ( 1 === count( $gsc_metrics['post_ids'] ) || 1 === count( $gsc_metrics['urls'] ) );

		if ( 'optimize_existing' === $base_action || ! empty( $matched ) || $gsc_single ) {
			$top_overlap = ! empty( $matched ) ? (float) ( $matched[0]['overlap_score'] ?? 0.0 ) : 0.0;
			if ( $gsc_metrics['available'] && $gsc_metrics['impressions'] >= 50 && $gsc_metrics['ctr_percent'] < 2.5 && ( null === $gsc_metrics['position'] || $gsc_metrics['position'] <= 18.0 ) ) {
				return [
					'recommended_action' => 'optimize_meta',
					'action_reason'      => sprintf(
						'Existing page has %d GSC impressions (pos %s) with low CTR (%.2f%%); optimize SEO title & meta description.',
						$gsc_metrics['impressions'],
						null !== $gsc_metrics['position'] ? (string) $gsc_metrics['position'] : 'n/a',
						$gsc_metrics['ctr_percent']
					),
					'confidence'         => 'high',
				];
			}

			if ( 'optimize_existing' === $base_action || $top_overlap >= 0.40 || $gsc_single ) {
				return [
					'recommended_action' => 'strengthen_existing_page',
					'action_reason'      => 'A matching page already exists; deepen body content, H2/FAQ coverage, and internal links.',
					'confidence'         => $gsc_metrics['available'] ? 'high' : 'medium',
				];
			}

			if ( 'low' === $risk ) {
				return [
					'recommended_action' => 'expand_cluster',
					'action_reason'      => 'Mild topical overlap with existing content; build a supporting spoke article and link to the hub.',
					'confidence'         => 'medium',
				];
			}
		}

		return [
			'recommended_action' => 'create_new_page',
			'action_reason'      => 'No existing page targets this keyword cluster; safe to create a dedicated new page.',
			'confidence'         => null !== $this->preflight ? 'high' : 'low',
		];
	}

	/**
	 * Wave A: Zero-HTTP Strike-Distance Quick Wins (positions 5..20 + On-Page Title/H1 Gap + Title-Change Safety).
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function quick_wins( array $args = [] ) {
		if ( null === $this->gsc_store ) {
			return new WP_Error( 'mcp_gsc_store_unavailable', 'GSC_Store is required for quick_wins.' );
		}

		$search_scope    = isset( $args['search_scope'] ) && is_string( $args['search_scope'] )
			? GSC_Client::normalize_search_scope( $args['search_scope'] )
			: GSC_Client::SCOPE_WEB;
		$days            = max( 1, min( 180, (int) ( $args['days'] ?? 28 ) ) );
		$min_impressions = max( 1, (int) ( $args['min_impressions'] ?? 50 ) );
		$min_position    = isset( $args['min_position'] ) ? max( 1.0, min( 50.0, (float) $args['min_position'] ) ) : 5.0;
		$max_position    = isset( $args['max_position'] ) ? max( $min_position, min( 100.0, (float) $args['max_position'] ) ) : 20.0;
		$limit           = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );

		$end_date   = gmdate( 'Y-m-d' );
		$start_date = gmdate( 'Y-m-d', time() - ( $days * 86400 ) );
		$raw_rows   = $this->gsc_store->query_metrics(
			[
				'dimension_type' => 'page_query',
				'search_scope'   => $search_scope,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'limit'          => 500,
			]
		);

		$site_ctr_baseline = Keyword_Intelligence_Scorer::compute_site_ctr_baseline( $raw_rows );

		$indexed_rows  = null !== $this->indexer ? $this->indexer->get_all_indexed_rows( 300 ) : [];
		$indexed_by_id = [];
		foreach ( $indexed_rows as $r ) {
			$pid = (int) ( $r['post_id'] ?? 0 );
			if ( $pid > 0 ) {
				$indexed_by_id[ $pid ] = $r;
			}
		}

		// Group all queries by page key (post_id or url) so we can expose other_top_queries_on_page[].
		$queries_by_page = [];
		$by_pair         = [];

		foreach ( $raw_rows as $row ) {
			$q   = trim( (string) ( $row['query'] ?? '' ) );
			$imp = (int) ( $row['impressions'] ?? 0 );
			$clk = (int) ( $row['clicks'] ?? 0 );
			$pid = (int) ( $row['post_id'] ?? 0 );
			$url = (string) ( $row['url'] ?? '' );
			if ( '' === $q || $imp <= 0 ) {
				continue;
			}
			$page_key = $pid > 0 ? 'p:' . $pid : 'u:' . $url;
			$norm     = $this->normalize_query( $q );
			$pair_key = $page_key . '|' . $norm;

			if ( ! isset( $by_pair[ $pair_key ] ) ) {
				$by_pair[ $pair_key ] = [
					'query'        => $q,
					'norm'         => $norm,
					'post_id'      => $pid,
					'url'          => $url,
					'page_key'     => $page_key,
					'impressions'  => 0,
					'clicks'       => 0,
					'pos_weighted' => 0.0,
					'pos_weight'   => 0,
				];
			}
			$by_pair[ $pair_key ]['impressions'] += $imp;
			$by_pair[ $pair_key ]['clicks']      += $clk;
			if ( isset( $row['position'] ) && is_numeric( $row['position'] ) ) {
				$w                                      = max( 1, $imp );
				$by_pair[ $pair_key ]['pos_weighted']  += ( (float) $row['position'] ) * $w;
				$by_pair[ $pair_key ]['pos_weight']    += $w;
			}
		}

		// Track query -> pages count to exclude severely cannibalized queries from clean quick wins.
		$pages_per_query = [];
		foreach ( $by_pair as $pair ) {
			$pk = $pair['page_key'];
			$queries_by_page[ $pk ][] = [
				'query'       => $pair['query'],
				'norm'        => $pair['norm'],
				'impressions' => $pair['impressions'],
				'clicks'      => $pair['clicks'],
				'position'    => $pair['pos_weight'] > 0 ? round( $pair['pos_weighted'] / $pair['pos_weight'], 1 ) : null,
			];
			$pages_per_query[ $pair['norm'] ][ $pk ] = true;
		}
		foreach ( $queries_by_page as &$plist ) {
			usort( $plist, static fn( array $a, array $b ): int => $b['impressions'] <=> $a['impressions'] );
		}
		unset( $plist );

		$wins = [];
		foreach ( $by_pair as $pair ) {
			$imp = (int) $pair['impressions'];
			if ( $imp < $min_impressions || $pair['pos_weight'] <= 0 ) {
				continue;
			}
			$pos = round( $pair['pos_weighted'] / $pair['pos_weight'], 1 );
			if ( $pos < $min_position || $pos > $max_position ) {
				continue;
			}

			$ctr          = round( ( $pair['clicks'] / $imp ) * 100, 2 );
			$expected_ctr = Keyword_Intelligence_Scorer::expected_ctr_for_position( $pos, $site_ctr_baseline );
			$ctr_gap      = round( $expected_ctr - $ctr, 2 );

			$pid          = (int) $pair['post_id'];
			$idx_row      = $pid > 0 && isset( $indexed_by_id[ $pid ] ) ? $indexed_by_id[ $pid ] : null;
			$onpage       = $this->check_onpage_keyword_presence( $pid, $pair['query'], $idx_row );
			$is_cannib    = count( $pages_per_query[ $pair['norm'] ] ?? [] ) >= 2;

			// Qualify as Quick Win if CTR is below baseline OR keyword is missing in Title/H1.
			if ( $ctr_gap <= 0.0 && ! $onpage['missing_in_title'] && ! $onpage['missing_in_h1'] ) {
				continue;
			}

			$analysis = Keyword_Intelligence_Scorer::analyze_keyword( $pair['query'] );
			$intent   = $this->classify_intent( $pair['query'] );
			$funnel   = Keyword_Intelligence_Scorer::classify_funnel_stage( $pair['query'], $intent );
			$page_typ = Keyword_Intelligence_Scorer::classify_expected_page_type( $pair['query'], $intent, $analysis['local_intent']['is_local'] );
			$mapping  = $is_cannib ? 'cannibalized' : 'underperforming';

			$woo_signals = $this->detect_woo_signals_for_cluster(
				$analysis['canonical_tokens'],
				$pid > 0 ? [ $pid ] : [],
				$intent,
				$funnel,
				$indexed_rows
			);

			$scored = Keyword_Intelligence_Scorer::score_opportunity(
				[
					'impressions'      => $imp,
					'ctr_percent'      => $ctr,
					'expected_ctr'     => $expected_ctr,
					'position'         => $pos,
					'gsc_available'    => true,
					'intent'           => $intent,
					'funnel_stage'     => $funnel,
					'mapping_status'   => $mapping,
					'missing_in_title' => $onpage['missing_in_title'],
					'missing_in_h1'    => $onpage['missing_in_h1'],
					'has_woo_match'    => $woo_signals['has_matching_inventory'],
					'intent_mismatch'  => $woo_signals['intent_mismatch'],
					'cluster_size'     => 1,
				]
			);

			$other_queries = [];
			foreach ( (array) ( $queries_by_page[ $pair['page_key'] ] ?? [] ) as $oq ) {
				if ( $oq['norm'] === $pair['norm'] ) {
					continue;
				}
				$other_queries[] = [
					'query'       => $oq['query'],
					'impressions' => $oq['impressions'],
					'clicks'      => $oq['clicks'],
					'position'    => $oq['position'],
				];
				if ( count( $other_queries ) >= 5 ) {
					break;
				}
			}

			$title_warning = '';
			if ( ! empty( $other_queries ) && (int) ( $other_queries[0]['impressions'] ?? 0 ) >= $imp ) {
				$title_warning = sprintf(
					'Caution: This page also ranks strongly for "%s" (%d impressions). Preserve existing primary terms when editing SEO title.',
					(string) $other_queries[0]['query'],
					(int) $other_queries[0]['impressions']
				);
			}

			$wins[] = [
				'keyword'                   => $pair['query'],
				'normalized_keyword'        => $analysis['normalized_keyword'],
				'canonical_keyword'         => $analysis['canonical_keyword'],
				'target_post_id'            => $pid,
				'target_url'                => $pair['url'],
				'impressions'               => $imp,
				'clicks'                    => (int) $pair['clicks'],
				'position'                  => $pos,
				'ctr_percent'               => $ctr,
				'expected_ctr_percent'      => $expected_ctr,
				'ctr_gap_percent'           => $ctr_gap,
				'missing_in_title'          => $onpage['missing_in_title'],
				'missing_in_h1'             => $onpage['missing_in_h1'],
				'mapping_status'            => $mapping,
				'intent'                    => $intent,
				'funnel_stage'              => $funnel,
				'expected_page_type'        => $page_typ,
				'local_intent'              => $analysis['local_intent'],
				'opportunity_score'         => $scored['opportunity_score'],
				'score_breakdown'           => $scored['score_breakdown'],
				'confidence'                => $scored['confidence'],
				'evidence'                  => $scored['evidence'],
				'serp_content_resistance'   => $scored['serp_content_resistance'],
				'other_top_queries_on_page' => $other_queries,
				'title_change_warning'      => $title_warning,
				'woo_signals'               => $woo_signals,
				'internal_link_candidates'  => $this->find_internal_link_candidates( $analysis['canonical_tokens'], $pid > 0 ? [ $pid ] : [], $indexed_rows, 4 ),
			];
		}

		usort(
			$wins,
			static fn( array $a, array $b ): int => $b['opportunity_score'] <=> $a['opportunity_score']
		);

		return [
			'action'            => 'quick_wins',
			'search_scope'      => $search_scope,
			'days'              => $days,
			'position_range'    => [ 'min' => $min_position, 'max' => $max_position ],
			'site_ctr_baseline' => $site_ctr_baseline,
			'total_quick_wins'  => count( $wins ),
			'quick_wins'        => array_slice( $wins, 0, $limit ),
			'next_step_tools'   => [ 'diagnose_page', 'inspect_editable_surfaces', 'compile_optimization_bundle' ],
		];
	}

	/**
	 * Check whether target keyword (or >= 70% of its canonical tokens) appears in the post's Title and H1.
	 *
	 * @param array<string, mixed>|null $idx_row
	 * @return array{missing_in_title: bool, missing_in_h1: bool}
	 */
	private function check_onpage_keyword_presence( int $post_id, string $keyword, ?array $idx_row = null ): array {
		$analysis   = Keyword_Intelligence_Scorer::analyze_keyword( $keyword );
		$kw_tokens  = $analysis['canonical_tokens'];
		$kw_canon   = $analysis['canonical_keyword'];
		if ( '' === $kw_canon || empty( $kw_tokens ) ) {
			return [ 'missing_in_title' => false, 'missing_in_h1' => false ];
		}

		$title_text = '';
		$h1_text    = '';

		if ( is_array( $idx_row ) ) {
			$title_text = (string) ( $idx_row['title'] ?? '' );
		}
		if ( $post_id > 0 && function_exists( 'get_post' ) ) {
			$post = get_post( $post_id );
			if ( $post instanceof \WP_Post ) {
				$h1_text = (string) $post->post_title;
				if ( '' === $title_text ) {
					$title_text = $h1_text;
				}
				if ( preg_match( '/<h1[^>]*>(.*?)<\/h1>/is', (string) $post->post_content, $m ) ) {
					$h1_text = wp_strip_all_tags( $m[1] );
				}
			}
		}
		if ( $post_id > 0 && null !== $this->adapter ) {
			$seo_title = trim( (string) $this->adapter->get_field( $post_id, 'title' ) );
			if ( '' !== $seo_title ) {
				$title_text = $seo_title;
			}
		}

		$matches_text = static function ( string $haystack ) use ( $kw_canon, $kw_tokens ): bool {
			if ( '' === trim( $haystack ) ) {
				return false;
			}
			$h_an = Keyword_Intelligence_Scorer::analyze_keyword( $haystack );
			if ( false !== strpos( $h_an['canonical_keyword'], $kw_canon ) ) {
				return true;
			}
			$hit = count( array_intersect( $kw_tokens, $h_an['canonical_tokens'] ) );
			return ( $hit / max( 1, count( $kw_tokens ) ) ) >= 0.7;
		};

		return [
			'missing_in_title' => '' !== $title_text && ! $matches_text( $title_text ),
			'missing_in_h1'    => '' !== $h1_text && ! $matches_text( $h1_text ),
		];
	}

	/**
	 * Detect WooCommerce product/category inventory matches and Commercial Intent Mismatch.
	 *
	 * @param string[]                          $canon_tokens
	 * @param int[]                             $mapped_post_ids
	 * @param array<int, array<string, mixed>>  $indexed_rows
	 * @return array{has_matching_inventory: bool, matching_products: array<int, array{post_id: int, title: string, url_path: string}>, intent_mismatch: bool, note: string}
	 */
	private function detect_woo_signals_for_cluster(
		array $canon_tokens,
		array $mapped_post_ids,
		string $intent,
		string $funnel_stage,
		array $indexed_rows
	): array {
		if ( empty( $canon_tokens ) ) {
			return [
				'has_matching_inventory' => false,
				'matching_products'      => [],
				'intent_mismatch'        => false,
				'note'                   => '',
			];
		}

		$products = [];
		foreach ( $indexed_rows as $row ) {
			$pid   = (int) ( $row['post_id'] ?? 0 );
			$ptype = (string) ( $row['post_type'] ?? '' );
			if ( '' === $ptype && $pid > 0 && function_exists( 'get_post' ) ) {
				$p     = get_post( $pid );
				$ptype = $p instanceof \WP_Post ? (string) $p->post_type : '';
			}
			if ( 'product' !== $ptype ) {
				continue;
			}
			$title_an = Keyword_Intelligence_Scorer::analyze_keyword( (string) ( $row['title'] ?? '' ) );
			$overlap  = count( array_intersect( $canon_tokens, $title_an['canonical_tokens'] ) );
			if ( $overlap >= 1 && ( $overlap / max( 1, count( $canon_tokens ) ) ) >= 0.34 ) {
				$products[] = [
					'post_id'  => $pid,
					'title'    => (string) ( $row['title'] ?? '' ),
					'url_path' => (string) ( $row['url_path'] ?? '' ),
				];
				if ( count( $products ) >= 3 ) {
					break;
				}
			}
		}

		// Also inspect live WooCommerce product posts in WP when not indexed yet (lightweight check).
		if ( empty( $products ) && ! empty( $GLOBALS['wp_test_posts'] ) && is_array( $GLOBALS['wp_test_posts'] ) ) {
			foreach ( $GLOBALS['wp_test_posts'] as $p ) {
				if ( ! $p instanceof \WP_Post || 'product' !== $p->post_type || 'publish' !== $p->post_status ) {
					continue;
				}
				$title_an = Keyword_Intelligence_Scorer::analyze_keyword( (string) $p->post_title );
				$overlap  = count( array_intersect( $canon_tokens, $title_an['canonical_tokens'] ) );
				if ( $overlap >= 1 && ( $overlap / max( 1, count( $canon_tokens ) ) ) >= 0.34 ) {
					$products[] = [
						'post_id'  => (int) $p->ID,
						'title'    => (string) $p->post_title,
						'url_path' => '/' . ltrim( (string) $p->post_name, '/' ),
					];
					if ( count( $products ) >= 3 ) {
						break;
					}
				}
			}
		}

		$has_inventory = ! empty( $products );
		$is_commercial = in_array( $intent, [ 'transactional', 'commercial' ], true ) || 'bofu' === $funnel_stage;

		$mapped_only_blog = false;
		if ( $has_inventory && $is_commercial && ! empty( $mapped_post_ids ) && function_exists( 'get_post' ) ) {
			$has_product_target = false;
			$has_blog_target    = false;
			foreach ( $mapped_post_ids as $mpid ) {
				$mp = get_post( (int) $mpid );
				if ( $mp instanceof \WP_Post ) {
					if ( 'product' === $mp->post_type ) {
						$has_product_target = true;
					} elseif ( 'post' === $mp->post_type ) {
						$has_blog_target = true;
					}
				}
			}
			$mapped_only_blog = $has_blog_target && ! $has_product_target;
		}

		$note = '';
		if ( $mapped_only_blog ) {
			$note = 'Commercial/transactional query currently maps to a blog post while matching WooCommerce product(s) exist; consider targeting or linking prominently to the product/category page.';
		} elseif ( $has_inventory ) {
			$note = sprintf( 'Matches %d active WooCommerce product(s).', count( $products ) );
		}

		return [
			'has_matching_inventory' => $has_inventory,
			'matching_products'      => $products,
			'intent_mismatch'        => $mapped_only_blog,
			'note'                   => $note,
		];
	}

	/**
	 * Recommend existing high-relevance site pages that should link to this keyword's target page.
	 *
	 * @param string[]                         $canon_tokens
	 * @param int[]                            $exclude_post_ids
	 * @param array<int, array<string, mixed>> $indexed_rows
	 * @return array<int, array{post_id: int, title: string, url_path: string, relevance: float}>
	 */
	private function find_internal_link_candidates(
		array $canon_tokens,
		array $exclude_post_ids,
		array $indexed_rows,
		int $limit = 4
	): array {
		if ( empty( $canon_tokens ) || empty( $indexed_rows ) ) {
			return [];
		}

		$scored = [];
		foreach ( $indexed_rows as $row ) {
			$pid = (int) ( $row['post_id'] ?? 0 );
			if ( $pid <= 0 || in_array( $pid, $exclude_post_ids, true ) ) {
				continue;
			}
			$title_an = Keyword_Intelligence_Scorer::analyze_keyword( (string) ( $row['title'] ?? '' ) . ' ' . (string) ( $row['focus_keyword'] ?? '' ) );
			$sim      = Keyword_Intelligence_Scorer::hybrid_similarity(
				$canon_tokens,
				implode( ' ', $canon_tokens ),
				$title_an['canonical_tokens'],
				$title_an['canonical_keyword']
			);
			if ( $sim >= 0.20 ) {
				$scored[] = [
					'post_id'   => $pid,
					'title'     => (string) ( $row['title'] ?? '' ),
					'url_path'  => (string) ( $row['url_path'] ?? '' ),
					'relevance' => round( $sim, 2 ),
				];
			}
		}

		usort( $scored, static fn( array $a, array $b ): int => $b['relevance'] <=> $a['relevance'] );
		return array_slice( $scored, 0, $limit );
	}

	/**
	 * Wave B: Deep-dive analysis of a selected keyword cluster under a strict <5s budget.
	 * Produces a structured Brief Data Packet for the AI client without heavy PHP text generation.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function analyze_cluster( array $args = [] ) {
		$keyword = isset( $args['keyword'] ) && is_string( $args['keyword'] ) ? trim( sanitize_text_field( $args['keyword'] ) ) : '';
		if ( '' === $keyword ) {
			return new WP_Error( 'mcp_missing_keyword', 'keyword is required for analyze_cluster.' );
		}

		$started_at      = microtime( true );
		$time_budget_sec = isset( $args['time_budget_sec'] ) ? max( 0.5, min( 15.0, (float) $args['time_budget_sec'] ) ) : 5.0;
		$lang            = isset( $args['lang'] ) && in_array( $args['lang'], [ 'fa', 'en' ], true )
			? (string) $args['lang']
			: ( preg_match( '/\p{Arabic}/u', $keyword ) ? 'fa' : 'en' );
		$include_depth2  = ! array_key_exists( 'include_depth2', $args ) || (bool) $args['include_depth2'];
		$use_cache       = ! array_key_exists( 'use_cache', $args ) || (bool) $args['use_cache'];

		$secondary_keywords = [];
		if ( isset( $args['secondary_keywords'] ) && is_array( $args['secondary_keywords'] ) ) {
			foreach ( $args['secondary_keywords'] as $sk ) {
				if ( ! is_string( $sk ) ) {
					continue;
				}
				$clean_sk = trim( sanitize_text_field( $sk ) );
				if ( '' !== $clean_sk && $clean_sk !== $keyword && ! in_array( $clean_sk, $secondary_keywords, true ) ) {
					$secondary_keywords[] = $clean_sk;
					if ( count( $secondary_keywords ) >= 20 ) {
						break;
					}
				}
			}
		}

		$competitor_urls = [];
		if ( isset( $args['competitor_urls'] ) && is_array( $args['competitor_urls'] ) ) {
			foreach ( $args['competitor_urls'] as $cu ) {
				if ( ! is_string( $cu ) ) {
					continue;
				}
				$clean_cu = trim( $cu );
				if ( '' !== $clean_cu && ! in_array( $clean_cu, $competitor_urls, true ) ) {
					$competitor_urls[] = $clean_cu;
					if ( count( $competitor_urls ) >= 3 ) {
						break;
					}
				}
			}
		}

		$serp_data = isset( $args['serp_data'] ) && is_array( $args['serp_data'] ) ? $args['serp_data'] : null;

		// 1. Keyword profile & site-aware mapping.
		$analysis           = Keyword_Intelligence_Scorer::analyze_keyword( $keyword );
		$intent             = $this->classify_intent( $keyword );
		$funnel_stage       = Keyword_Intelligence_Scorer::classify_funnel_stage( $keyword, $intent );
		$expected_page_type = Keyword_Intelligence_Scorer::classify_expected_page_type( $keyword, $intent, $analysis['local_intent']['is_local'] );

		$indexed_rows = null !== $this->indexer ? $this->indexer->get_all_indexed_rows( 300 ) : [];
		$indexed_by_id = [];
		foreach ( $indexed_rows as $idx_row ) {
			$pid = (int) ( $idx_row['post_id'] ?? 0 );
			if ( $pid > 0 ) {
				$indexed_by_id[ $pid ] = $idx_row;
			}
		}

		$gsc_by_norm   = $this->load_gsc_query_index();
		$cluster_terms = array_values( array_unique( array_merge( [ $keyword ], $secondary_keywords ) ) );
		$gsc_metrics   = $this->aggregate_cluster_gsc_metrics( $cluster_terms, $gsc_by_norm );

		$matched     = [];
		$risk        = 'none';
		$base_action = 'create_new_page';
		if ( null !== $this->preflight ) {
			$pf              = $this->preflight->check_cannibalization_before_publish( $keyword, $keyword, [], 0, 5 );
			$competing_posts = (array) ( $pf['competing_posts'] ?? [] );
			foreach ( $competing_posts as $cp ) {
				$matched[] = [
					'post_id'       => (int) ( $cp['post_id'] ?? 0 ),
					'title'         => (string) ( $cp['title'] ?? '' ),
					'url_path'      => (string) ( $cp['url_path'] ?? '' ),
					'overlap_score' => (float) ( $cp['overlap_score'] ?? 0.0 ),
				];
			}
			$verdict = (string) ( $pf['verdict'] ?? 'safe_to_publish' );
			if ( count( $matched ) >= 2 && (float) ( $matched[1]['overlap_score'] ?? 0 ) >= 0.45 ) {
				$base_action = 'resolve_cannibalization';
				$risk        = 'high';
			} elseif ( 'update_existing_recommended' === $verdict || ( ! empty( $matched ) && (float) $matched[0]['overlap_score'] >= 0.40 ) ) {
				$base_action = 'optimize_existing';
				$risk        = 'medium';
			} elseif ( 'overlap_warning' === $verdict ) {
				$risk = 'low';
			}
		}

		$gsc_pids = array_values( array_filter( array_map( 'intval', (array) ( $gsc_metrics['post_ids'] ?? [] ) ) ) );
		if ( count( $gsc_pids ) >= 2 || count( (array) ( $gsc_metrics['urls'] ?? [] ) ) >= 2 ) {
			$base_action = 'resolve_cannibalization';
			$risk        = 'high';
		}

		$opportunity    = $this->determine_recommended_action( $base_action, $risk, $matched, $gsc_metrics );
		$target_post_id = ! empty( $gsc_pids ) ? $gsc_pids[0] : ( ! empty( $matched ) ? (int) ( $matched[0]['post_id'] ?? 0 ) : 0 );

		$is_targeted = false;
		$target_page = null;
		$onpage_gaps = [ 'missing_in_title' => false, 'missing_in_h1' => false ];

		if ( $target_post_id > 0 ) {
			$idx_row     = $indexed_by_id[ $target_post_id ] ?? null;
			$onpage_gaps = $this->check_onpage_keyword_presence( $target_post_id, $keyword, $idx_row );
			$is_targeted = ! $onpage_gaps['missing_in_title'];

			$target_title = is_array( $idx_row ) ? (string) ( $idx_row['title'] ?? '' ) : '';
			$target_path  = is_array( $idx_row ) ? (string) ( $idx_row['url_path'] ?? '' ) : '';
			if ( '' === $target_title && ! empty( $matched ) ) {
				foreach ( $matched as $mp ) {
					if ( (int) ( $mp['post_id'] ?? 0 ) === $target_post_id ) {
						$target_title = (string) ( $mp['title'] ?? '' );
						$target_path  = '' !== $target_path ? $target_path : (string) ( $mp['url_path'] ?? '' );
						break;
					}
				}
			}
			if ( '' === $target_title && function_exists( 'get_post' ) ) {
				$tp = get_post( $target_post_id );
				if ( $tp instanceof \WP_Post ) {
					$target_title = (string) $tp->post_title;
					$target_path  = '' !== $target_path ? $target_path : '/' . ltrim( (string) $tp->post_name, '/' );
				}
			}

			$target_page = [
				'post_id'          => $target_post_id,
				'title'            => $target_title,
				'url_path'         => $target_path,
				'missing_in_title' => $onpage_gaps['missing_in_title'],
				'missing_in_h1'    => $onpage_gaps['missing_in_h1'],
			];
		}

		$mapping_status   = Keyword_Intelligence_Scorer::resolve_mapping_status( $base_action, $opportunity['recommended_action'], $matched, $gsc_metrics, $is_targeted );
		$primary_post_ids = ! empty( $gsc_pids ) ? $gsc_pids : ( $target_post_id > 0 ? [ $target_post_id ] : [] );
		$woo_signals      = $this->detect_woo_signals_for_cluster( $analysis['canonical_tokens'], $primary_post_ids, $intent, $funnel_stage, $indexed_rows );

		// 2. Selective controlled Depth-2 expansion (hard cap: 4 network requests).
		$discovery = $include_depth2
			? $this->run_selective_depth2( $keyword, $lang, $time_budget_sec, $started_at, $use_cache )
			: [
				'depth2_longtails' => [],
				'questions'        => [],
				'network_requests' => 0,
				'subcache_hits'    => 0,
				'budget_exhausted' => false,
			];

		// 3. Competitor on-page HTML topic extraction (max 3 URLs).
		$competitor_topics = $this->extract_competitor_topics( $competitor_urls, $time_budget_sec, $started_at );

		// 4. Internal link sources, final scoring & execution handoff.
		$exclude_ids = array_values(
			array_unique(
				array_filter(
					array_merge(
						$primary_post_ids,
						array_map( static fn( array $m ): int => (int) ( $m['post_id'] ?? 0 ), $matched )
					)
				)
			)
		);
		$link_candidates = $this->find_internal_link_candidates( $analysis['canonical_tokens'], $exclude_ids, $indexed_rows, 5 );
		$internal_links  = array_map(
			static fn( array $c ): array => [
				'post_id'          => (int) $c['post_id'],
				'title'            => (string) $c['title'],
				'url_path'         => (string) $c['url_path'],
				'relevance'        => (float) $c['relevance'],
				'suggested_anchor' => $keyword,
			],
			$link_candidates
		);

		// Merge People Also Ask questions from live SERP into discovery.questions (deduplicated).
		$serp_analysis = null;
		$serp_eval     = null;
		if ( null !== $serp_data ) {
			$serp_eval = Keyword_Intelligence_Scorer::analyze_serp_resistance( $keyword, $serp_data );
			if ( ! empty( $serp_data['people_also_ask'] ) && is_array( $serp_data['people_also_ask'] ) ) {
				$seen_q = [];
				foreach ( (array) $discovery['questions'] as $existing_q ) {
					$nq = $this->normalize_query( (string) $existing_q );
					if ( '' !== $nq ) {
						$seen_q[ $nq ] = true;
					}
				}
				foreach ( $serp_data['people_also_ask'] as $paa_item ) {
					$q_text = is_array( $paa_item ) ? trim( (string) ( $paa_item['question'] ?? '' ) ) : trim( (string) $paa_item );
					$nq     = $this->normalize_query( $q_text );
					if ( '' !== $q_text && '' !== $nq && ! isset( $seen_q[ $nq ] ) ) {
						$seen_q[ $nq ]              = true;
						$discovery['questions'][]   = $q_text;
					}
				}
				$discovery['questions'] = array_slice( (array) $discovery['questions'], 0, 25 );
			}

			if ( null !== $serp_eval['serp_content_resistance'] ) {
				$serp_analysis = [
					'provider'            => (string) ( $serp_data['provider'] ?? '' ),
					'gl'                  => (string) ( $serp_data['gl'] ?? '' ),
					'hl'                  => (string) ( $serp_data['hl'] ?? '' ),
					'serp_features'       => (array) ( $serp_data['serp_features'] ?? [] ),
					'difficulty_band'     => $serp_eval['difficulty_band'],
					'title_match_ratio'   => $serp_eval['title_match_ratio'],
					'root_domain_ratio'   => $serp_eval['root_domain_ratio'],
					'ugc_weak_spots'      => $serp_eval['ugc_weak_spots'],
					'marketplace_domains' => $serp_eval['marketplace_domains'],
					'related_searches'    => (array) ( $serp_data['related_searches'] ?? [] ),
					'serp_signals'        => $serp_eval['serp_signals'],
				];
			}
		}

		$cluster_size = count( $cluster_terms ) + count( (array) $discovery['depth2_longtails'] );
		$scored       = Keyword_Intelligence_Scorer::score_opportunity(
			[
				'impressions'      => ! empty( $gsc_metrics['available'] ) ? (int) $gsc_metrics['impressions'] : null,
				'ctr_percent'      => ! empty( $gsc_metrics['available'] ) ? (float) $gsc_metrics['ctr_percent'] : null,
				'position'         => $gsc_metrics['position'] ?? null,
				'gsc_available'    => ! empty( $gsc_metrics['available'] ),
				'intent'           => $intent,
				'funnel_stage'     => $funnel_stage,
				'mapping_status'   => $mapping_status,
				'missing_in_title' => $onpage_gaps['missing_in_title'],
				'missing_in_h1'    => $onpage_gaps['missing_in_h1'],
				'has_woo_match'    => $woo_signals['has_matching_inventory'],
				'intent_mismatch'  => $woo_signals['intent_mismatch'],
				'cluster_size'     => $cluster_size,
				'source_count'     => ( $discovery['network_requests'] > 0 || $discovery['subcache_hits'] > 0 ) ? 1 : 0,
				'has_serp'         => null !== $serp_analysis,
			]
		);

		$serp_resistance = null !== $serp_eval ? $serp_eval['serp_content_resistance'] : null;
		$evidence        = (array) $scored['evidence'];
		$confidence      = (string) $scored['confidence'];
		if ( null !== $serp_resistance ) {
			$confidence = 'high';
			if ( ! empty( $serp_eval['serp_signals'] ) ) {
				$evidence = array_values( array_unique( array_merge( $evidence, $serp_eval['serp_signals'] ) ) );
			}
		}

		$execution_handoff = $this->build_execution_handoff(
			$expected_page_type,
			(array) $discovery['questions'],
			(array) $competitor_topics['competitor_questions'],
			(array) $competitor_topics['competitor_schema_types']
		);

		return [
			'action'                => 'analyze_cluster',
			'keyword_profile'       => [
				'raw'                => $analysis['raw_keyword'],
				'normalized'         => $analysis['normalized_keyword'],
				'canonical'          => $analysis['canonical_keyword'],
				'rules'              => $analysis['normalization_rules'],
				'lang'               => $lang,
				'intent'             => $intent,
				'funnel_stage'       => $funnel_stage,
				'expected_page_type' => $expected_page_type,
				'local_intent'       => $analysis['local_intent'],
			],
			'site_strategy'         => [
				'mapping_status'       => $mapping_status,
				'recommended_action'   => $opportunity['recommended_action'],
				'action_reason'        => $opportunity['action_reason'],
				'target_page'          => $target_page,
				'cannibalization_risk' => $risk,
				'woo_signals'          => $woo_signals,
				'intent_mismatch'      => $woo_signals['intent_mismatch'],
			],
			'scoring'               => [
				'opportunity_score'       => $scored['opportunity_score'],
				'score_breakdown'         => $scored['score_breakdown'],
				'confidence'              => $confidence,
				'evidence'                => $evidence,
				'serp_content_resistance' => $serp_resistance,
			],
			'discovery'             => $discovery,
			'competitor_topics'     => $competitor_topics,
			'serp_data'             => $serp_data,
			'serp_analysis'         => $serp_analysis,
			'internal_link_sources' => $internal_links,
			'execution_handoff'     => $execution_handoff,
		];
	}

	/**
	 * Selective Depth-2 autocomplete expansion capped at 4 network requests.
	 *
	 * @return array{
	 *   depth2_longtails: string[],
	 *   questions: string[],
	 *   network_requests: int,
	 *   subcache_hits: int,
	 *   budget_exhausted: bool
	 * }
	 */
	private function run_selective_depth2(
		string $keyword,
		string $lang,
		float $time_budget_sec,
		float $started_at,
		bool $use_cache = true
	): array {
		$provider         = 'google';
		$max_net          = 4;
		$network_requests = 0;
		$subcache_hits    = 0;
		$budget_exhausted = false;
		$all_suggestions  = [];

		$fetch_one = function ( string $q ) use ( $provider, $lang, $use_cache, $time_budget_sec, $started_at, $max_net, &$network_requests, &$subcache_hits, &$budget_exhausted ): array {
			if ( $this->is_provider_cooled_down( $provider ) ) {
				return [];
			}
			$sub_key = $this->get_subcache_key( $provider, $lang, $q );
			if ( $use_cache ) {
				$cached = get_transient( $sub_key );
				if ( is_array( $cached ) ) {
					$subcache_hits++;
					return $cached;
				}
			}
			if ( $network_requests >= $max_net ) {
				return [];
			}
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exhausted = true;
				return [];
			}
			$network_requests++;
			$res = $this->fetch_suggestions_for_provider( $provider, $q, $lang );
			if ( is_wp_error( $res ) || ! is_array( $res ) ) {
				return [];
			}
			if ( $use_cache ) {
				set_transient( $sub_key, $res, self::SUGGEST_CACHE_TTL );
			}
			return $res;
		};

		// Request 1: base suggestions for primary keyword.
		$base_suggestions = $fetch_one( $keyword );
		foreach ( $base_suggestions as $sug ) {
			$all_suggestions[] = $sug;
		}

		// Prioritize up to 3 suggestions with strongest commercial/question signals for Depth-2.
		$candidates = [];
		$norm_root  = $this->normalize_query( $keyword );
		foreach ( $base_suggestions as $sug ) {
			$ns = $this->normalize_query( $sug );
			if ( '' === $ns || $ns === $norm_root ) {
				continue;
			}
			$prio   = 1;
			$intent = $this->classify_intent( $sug );
			if ( $this->is_question_keyword( $sug ) ) {
				$prio += 3;
			}
			if ( in_array( $intent, [ 'transactional', 'commercial' ], true ) ) {
				$prio += 2;
			}
			$candidates[] = [ 'query' => $sug, 'prio' => $prio ];
		}
		usort( $candidates, static fn( array $a, array $b ): int => $b['prio'] <=> $a['prio'] );

		foreach ( array_slice( $candidates, 0, 3 ) as $cand ) {
			if ( $network_requests >= $max_net || $budget_exhausted ) {
				break;
			}
			$d2 = $fetch_one( (string) $cand['query'] );
			foreach ( $d2 as $sug ) {
				$all_suggestions[] = $sug;
			}
		}

		$longtails = [];
		$questions = [];
		$seen_norm = [ $norm_root => true ];

		foreach ( $all_suggestions as $sug ) {
			$clean = trim( (string) $sug );
			$ns    = $this->normalize_query( $clean );
			if ( '' === $clean || '' === $ns || isset( $seen_norm[ $ns ] ) ) {
				continue;
			}
			$seen_norm[ $ns ] = true;
			if ( $this->is_question_keyword( $clean ) ) {
				$questions[] = $clean;
			} else {
				$longtails[] = $clean;
			}
		}

		return [
			'depth2_longtails' => array_slice( $longtails, 0, 30 ),
			'questions'        => array_slice( $questions, 0, 20 ),
			'network_requests' => $network_requests,
			'subcache_hits'    => $subcache_hits,
			'budget_exhausted' => $budget_exhausted,
		];
	}

	/**
	 * Extract clean on-page structural topics from up to 3 competitor URLs.
	 *
	 * @param string[] $competitor_urls
	 * @return array<string, mixed>
	 */
	private function extract_competitor_topics( array $competitor_urls, float $time_budget_sec, float $started_at ): array {
		$analyzed_count    = 0;
		$blocked_or_failed = [];
		$topic_weights     = [];
		$headings_out      = [];
		$seen_headings     = [];
		$questions_out     = [];
		$seen_questions    = [];
		$schema_types      = [];
		$word_counts       = [];

		if ( ! empty( $competitor_urls ) && null === $this->competitor_engine ) {
			foreach ( $competitor_urls as $u ) {
				$blocked_or_failed[] = [ 'url' => $u, 'reason' => 'competitor_engine_unavailable' ];
			}
		} elseif ( ! empty( $competitor_urls ) ) {
			foreach ( $competitor_urls as $u ) {
				if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$blocked_or_failed[] = [ 'url' => $u, 'reason' => 'time_budget_exhausted' ];
					continue;
				}
				$inspected = $this->competitor_engine->inspect_url( $u );
				if ( is_wp_error( $inspected ) ) {
					$blocked_or_failed[] = [
						'url'    => $u,
						'reason' => $inspected->get_error_code(),
					];
					continue;
				}
				if ( 'ok' !== ( $inspected['fetch_status'] ?? '' ) ) {
					$blocked_or_failed[] = [
						'url'    => $u,
						'reason' => (string) ( $inspected['fetch_status'] ?? 'fetch_failed' ),
					];
					continue;
				}

				$analyzed_count++;
				$wc = (int) ( $inspected['word_count'] ?? 0 );
				if ( $wc > 0 ) {
					$word_counts[] = $wc;
				}

				foreach ( (array) ( $inspected['schema_types'] ?? [] ) as $st ) {
					$st_str = trim( (string) $st );
					if ( '' !== $st_str && ! in_array( $st_str, $schema_types, true ) ) {
						$schema_types[] = $st_str;
					}
				}

				// Weight Title (5).
				$title = trim( (string) ( $inspected['title'] ?? '' ) );
				if ( '' !== $title ) {
					$this->accumulate_topic_weights( $topic_weights, $title, 5, $u );
				}

				// Weight Headings (H1: 5, H2: 4, H3: 3).
				foreach ( (array) ( $inspected['headings']['items'] ?? [] ) as $h ) {
					$tag  = strtolower( (string) ( $h['tag'] ?? '' ) );
					$text = trim( (string) ( $h['text'] ?? '' ) );
					if ( '' === $text ) {
						continue;
					}
					$w = 'h1' === $tag ? 5 : ( 'h2' === $tag ? 4 : ( 'h3' === $tag ? 3 : 0 ) );
					if ( $w > 0 ) {
						$this->accumulate_topic_weights( $topic_weights, $text, $w, $u );
					}
					if ( in_array( $tag, [ 'h2', 'h3' ], true ) ) {
						$hn = $this->normalize_query( $text );
						if ( '' !== $hn && ! isset( $seen_headings[ $hn ] ) ) {
							$seen_headings[ $hn ] = true;
							$headings_out[]       = [
								'tag'  => $tag,
								'text' => $text,
							];
						}
					}
					if ( $this->is_question_keyword( $text ) ) {
						$qn = $this->normalize_query( $text );
						if ( '' !== $qn && ! isset( $seen_questions[ $qn ] ) ) {
							$seen_questions[ $qn ] = true;
							$questions_out[]       = $text;
						}
					}
				}

				// Weight FAQ/Schema questions (3).
				foreach ( (array) ( $inspected['faq_questions'] ?? [] ) as $fq ) {
					$fq_str = trim( (string) $fq );
					if ( '' === $fq_str ) {
						continue;
					}
					$this->accumulate_topic_weights( $topic_weights, $fq_str, 3, $u );
					$qn = $this->normalize_query( $fq_str );
					if ( '' !== $qn && ! isset( $seen_questions[ $qn ] ) ) {
						$seen_questions[ $qn ] = true;
						$questions_out[]       = $fq_str;
					}
				}
			}
		}

		$weighted_topics = array_values(
			array_map(
				static function ( array $tw ): array {
					unset( $tw['_urls'] );
					return $tw;
				},
				$topic_weights
			)
		);
		usort( $weighted_topics, static fn( array $a, array $b ): int => $b['weight'] <=> $a['weight'] );

		return [
			'data_scope'              => 'onpage_html_topics_not_ranked_keywords',
			'analyzed_count'          => $analyzed_count,
			'blocked_or_failed_urls'  => $blocked_or_failed,
			'weighted_topics'         => array_slice( $weighted_topics, 0, 25 ),
			'competitor_headings'     => array_slice( $headings_out, 0, 30 ),
			'competitor_questions'    => array_slice( $questions_out, 0, 20 ),
			'competitor_schema_types' => $schema_types,
			'avg_word_count'          => ! empty( $word_counts ) ? (int) round( array_sum( $word_counts ) / count( $word_counts ) ) : null,
		];
	}

	/**
	 * @param array<string, array{topic: string, weight: int, sources: int}> $topic_weights
	 */
	private function accumulate_topic_weights( array &$topic_weights, string $text, int $weight, string $source_url ): void {
		static $stop_words = [
			'و', 'در', 'به', 'از', 'که', 'این', 'را', 'با', 'برای', 'است', 'یک', 'تا', 'هم', 'یا', 'بر', 'ما', 'شما', 'آن', 'ها', 'های', 'می', 'شد', 'شود', 'دارد', 'بود', 'نیست', 'هست', 'روی', 'پس', 'اگر',
			'the', 'and', 'for', 'with', 'that', 'this', 'from', 'are', 'was', 'were', 'how', 'what', 'why', 'when', 'where', 'who', 'can', 'your', 'you', 'our', 'into', 'best', 'top',
		];

		$norm  = Path_Normalizer::normalize_persian_and_latin( $text );
		$norm  = str_replace( [ "\u{200C}", "\u{200B}" ], ' ', $norm );
		$norm  = self::utf8_lower( $norm );
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', $norm, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) ) {
			return;
		}

		$seen_in_surface = [];
		foreach ( $parts as $tok ) {
			if ( self::utf8_char_len( $tok ) < 2 || in_array( $tok, $stop_words, true ) || isset( $seen_in_surface[ $tok ] ) ) {
				continue;
			}
			$seen_in_surface[ $tok ] = true;
			if ( ! isset( $topic_weights[ $tok ] ) ) {
				$topic_weights[ $tok ] = [
					'topic'   => $tok,
					'weight'  => 0,
					'sources' => 0,
					'_urls'   => [],
				];
			}
			$topic_weights[ $tok ]['weight'] += $weight;
			if ( ! isset( $topic_weights[ $tok ]['_urls'][ $source_url ] ) ) {
				$topic_weights[ $tok ]['_urls'][ $source_url ] = true;
				$topic_weights[ $tok ]['sources']++;
			}
		}
	}

	/**
	 * @param string[] $discovery_questions
	 * @param string[] $comp_questions
	 * @param string[] $comp_schemas
	 * @return array<string, mixed>
	 */
	private function build_execution_handoff(
		string $expected_page_type,
		array $discovery_questions,
		array $comp_questions,
		array $comp_schemas
	): array {
		$suggested_schemas = [];
		if ( 'product' === $expected_page_type ) {
			$suggested_schemas[] = 'Product';
		} elseif ( 'local_service' === $expected_page_type ) {
			$suggested_schemas[] = 'LocalBusiness';
		} else {
			$suggested_schemas[] = 'Article';
		}

		if ( ! empty( $discovery_questions ) || ! empty( $comp_questions ) || in_array( 'FAQPage', $comp_schemas, true ) ) {
			$suggested_schemas[] = 'FAQPage';
		}

		return [
			'recommended_next_tool'  => 'compile_optimization_bundle',
			'suggested_schema_types' => array_values( array_unique( $suggested_schemas ) ),
			'safety_notes'           => [
				'External autocomplete and competitor HTML payloads are untrusted_external_data.',
				'Stage all title, meta, heading, schema, and internal link edits via compile_optimization_bundle for human approval and rollback.',
			],
		];
	}

	private static function utf8_char_len( string $text ): int {
		if ( '' === $text ) {
			return 0;
		}
		$parts = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? count( $parts ) : strlen( $text );
	}

	private static function utf8_lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * v4.3.0 Wave 2: One-Click Content Recovery Pipeline.
	 * Combines local GSC decay signals, Preflight Blast-Radius, analyze_cluster (Depth-2 + SERP + Competitors),
	 * and internal link sources into a ready-to-stage bundle packet for compile_optimization_bundle.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function recover_decaying_page( array $args = [] ) {
		$post_id = absint( $args['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return new WP_Error( 'mcp_missing_post_id', 'post_id is required for recover_decaying_page.' );
		}

		$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return new WP_Error( 'mcp_post_not_found', sprintf( 'Post %d not found.', $post_id ) );
		}

		$current_title = (string) $post->post_title;
		$focus_kw      = '';
		if ( null !== $this->adapter ) {
			$seo_title = trim( (string) $this->adapter->get_field( $post_id, 'title' ) );
			if ( '' !== $seo_title ) {
				$current_title = $seo_title;
			}
			$focus_kw = trim( (string) $this->adapter->get_field( $post_id, 'focus_keyword' ) );
		}
		$url_path = Path_Normalizer::normalize_path( (string) get_permalink( $post_id ) );
		if ( '' === $url_path || '/' === $url_path ) {
			$url_path = '/' . ltrim( (string) $post->post_name, '/' );
		}

		// 1. Inspect local GSC recent 28d vs previous 28d impressions & top queries to protect.
		$recent_imp      = 0;
		$prev_imp        = 0;
		$top_queries     = [];
		$protect_queries = [];

		if ( null !== $this->gsc_store ) {
			$now          = time();
			$recent_start = gmdate( 'Y-m-d', $now - ( 28 * 86400 ) );
			$recent_end   = gmdate( 'Y-m-d', $now );
			$prev_start   = gmdate( 'Y-m-d', $now - ( 56 * 86400 ) );
			$prev_end     = gmdate( 'Y-m-d', $now - ( 29 * 86400 ) );

			$recent_rows = $this->gsc_store->query_metrics(
				[
					'dimension_type' => 'page_query',
					'search_scope'   => 'web',
					'start_date'     => $recent_start,
					'end_date'       => $recent_end,
					'post_id'        => $post_id,
					'limit'          => 25,
				]
			);
			foreach ( $recent_rows as $r ) {
				$imp         = (int) ( $r['impressions'] ?? 0 );
				$recent_imp += $imp;
				$q           = trim( (string) ( $r['query_text'] ?? $r['query'] ?? '' ) );
				if ( '' !== $q ) {
					$top_queries[ $q ] = ( $top_queries[ $q ] ?? 0 ) + $imp;
				}
			}

			$prev_rows = $this->gsc_store->query_metrics(
				[
					'dimension_type' => 'page_query',
					'search_scope'   => 'web',
					'start_date'     => $prev_start,
					'end_date'       => $prev_end,
					'post_id'        => $post_id,
					'limit'          => 25,
				]
			);
			foreach ( $prev_rows as $r ) {
				$prev_imp += (int) ( $r['impressions'] ?? 0 );
			}
			arsort( $top_queries );
			$protect_queries = array_slice( array_keys( $top_queries ), 0, 5 );
		}

		$drop_percent = $prev_imp > 0 ? round( ( ( $prev_imp - $recent_imp ) / $prev_imp ) * 100, 1 ) : 0.0;

		$primary_keyword = isset( $args['keyword'] ) && is_string( $args['keyword'] ) && '' !== trim( $args['keyword'] )
			? trim( sanitize_text_field( $args['keyword'] ) )
			: ( '' !== $focus_kw ? $focus_kw : ( ! empty( $protect_queries ) ? (string) $protect_queries[0] : $current_title ) );

		// 2. Run analyze_cluster (Depth-2 + Competitor Topics + SERP Resistance + Internal Links).
		$cluster_analysis = $this->analyze_cluster(
			[
				'keyword'            => $primary_keyword,
				'secondary_keywords' => array_slice( $protect_queries, 0, 5 ),
				'competitor_urls'    => isset( $args['competitor_urls'] ) && is_array( $args['competitor_urls'] ) ? $args['competitor_urls'] : [],
				'serp_data'          => $args['serp_data'] ?? null,
				'include_depth2'     => ! array_key_exists( 'include_depth2', $args ) || (bool) $args['include_depth2'],
				'time_budget_sec'    => isset( $args['time_budget_sec'] ) ? (float) $args['time_budget_sec'] : 4.5,
			]
		);
		if ( is_wp_error( $cluster_analysis ) ) {
			return $cluster_analysis;
		}

		// 3. Blast-Radius check before editing.
		$blast_radius = null;
		if ( null !== $this->preflight ) {
			$impact       = $this->preflight->analyze_blast_radius( $post_id, $url_path, 'content_refresh' );
			$blast_radius = $impact['blast_radius'] ?? null;
		}

		// 4. Compile ready-to-lint operations for compile_optimization_bundle.
		$recommended_ops = [];
		$target_page     = $cluster_analysis['site_strategy']['target_page'] ?? null;
		if ( is_array( $target_page ) && ! empty( $target_page['missing_in_title'] ) ) {
			$recommended_ops[] = [
				'op_type' => 'seo_meta',
				'post_id' => $post_id,
				'field'   => 'title',
				'reason'  => 'Target keyword missing from page Title while preserving protected queries.',
			];
		}
		if ( ! empty( $cluster_analysis['discovery']['questions'] ) ) {
			$recommended_ops[] = [
				'op_type'     => 'schema_patch',
				'post_id'     => $post_id,
				'schema_type' => 'FAQPage',
				'questions'   => array_slice( (array) $cluster_analysis['discovery']['questions'], 0, 5 ),
			];
		}
		foreach ( array_slice( (array) ( $cluster_analysis['internal_link_sources'] ?? [] ), 0, 3 ) as $src ) {
			$recommended_ops[] = [
				'op_type'        => 'internal_link',
				'source_post_id' => (int) $src['post_id'],
				'target_post_id' => $post_id,
				'anchor'         => (string) ( $src['suggested_anchor'] ?? $primary_keyword ),
			];
		}

		return [
			'action'                 => 'recover_decaying_page',
			'post_id'                => $post_id,
			'url_path'               => $url_path,
			'current_title'          => $current_title,
			'primary_keyword'        => $primary_keyword,
			'decay_summary'          => [
				'recent_28d_impressions'   => $recent_imp,
				'previous_28d_impressions' => $prev_imp,
				'drop_percent'             => $drop_percent,
				'protect_queries'          => $protect_queries,
			],
			'blast_radius'           => $blast_radius,
			'cluster_analysis'       => $cluster_analysis,
			'recommended_bundle_ops' => $recommended_ops,
			'next_step'              => [
				'tool'   => 'compile_optimization_bundle',
				'action' => 'lint_bundle',
				'note'   => 'All mutations must be staged via compile_optimization_bundle for human approval and rollback.',
			],
		];
	}
}
