<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\BYOK_Provider_Manager;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Keyword_Research {

	private Guard $guard;
	private Keyword_Intelligence_Engine $engine;
	private ?BYOK_Provider_Manager $byok_manager;

	public function __construct( Guard $guard, Keyword_Intelligence_Engine $engine, ?BYOK_Provider_Manager $byok_manager = null ) {
		$this->guard        = $guard;
		$this->engine       = $engine;
		$this->byok_manager = $byok_manager;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'research_keywords',
			'First-party keyword opportunity engine: mine GSC gaps, cluster & map keywords with Preflight_Analyzer, and run multi-provider (Google/YouTube/Bing) cached keyword discovery with questions/alphabetical modes, circuit breaker, and cursor pagination.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'          => [
						'type'        => 'string',
						'enum'        => [ 'mine_gsc_gaps', 'quick_wins', 'cluster_and_map', 'expand_seed', 'analyze_cluster', 'recover_decaying_page', 'enrich_metrics', 'serp_overview' ],
						'description' => 'Keyword intelligence operation to execute.',
					],
					'search_scope'    => [
						'type'        => 'string',
						'enum'        => [ 'web', 'generativeAi' ],
						'description' => 'GSC search scope for mine_gsc_gaps (default "web").',
					],
					'days'            => [
						'type'        => 'integer',
						'description' => 'Lookback window in days for mine_gsc_gaps (1..180, default 28).',
					],
					'min_impressions' => [
						'type'        => 'integer',
						'description' => 'Minimum impressions threshold for mine_gsc_gaps (default 50).',
					],
					'limit'           => [
						'type'        => 'integer',
						'description' => 'Maximum clusters to return in mine_gsc_gaps (1..100, default 30).',
					],
					'keywords'        => [
						'type'        => 'array',
						'description' => 'List of keywords (1..100 strings or {keyword, impressions?, volume?}) for cluster_and_map.',
					],
					'seed'            => [
						'type'        => 'string',
						'description' => 'Seed keyword for expand_seed.',
					],
					'lang'            => [
						'type'        => 'string',
						'enum'        => [ 'fa', 'en' ],
						'description' => 'Optional language code for expand_seed (auto-detected if omitted).',
					],
					'modifiers'       => [
						'type'        => 'array',
						'items'       => [
							'type' => 'string',
							'enum' => [ 'questions', 'commercial', 'comparisons' ],
						],
						'description' => 'Optional modifier groups for expand_seed.',
					],
					'use_cache'       => [
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'Use 24h per-query transient sub-cache for expand_seed (default true).',
					],
					'providers'       => [
						'type'        => 'array',
						'items'       => [
							'type' => 'string',
							'enum' => [ 'google', 'youtube', 'bing' ],
						],
						'description' => 'Optional autocomplete providers for expand_seed (default ["google"]).',
					],
					'mode'            => [
						'type'        => 'string',
						'enum'        => [ 'modifiers', 'questions', 'alphabetical', 'full' ],
						'default'     => 'modifiers',
						'description' => 'Expansion mode for expand_seed (default "modifiers").',
					],
					'cursor'          => [
						'type'        => 'integer',
						'minimum'     => 0,
						'default'     => 0,
						'description' => 'Optional pagination cursor returned as next_cursor by a previous expand_seed call.',
					],
					'location_code'   => [
						'type'        => 'integer',
						'default'     => 2840,
						'description' => 'DataForSEO location code for enrich_metrics / serp_overview (default 2840 = United States).',
					],
					'min_similarity'  => [
						'type'        => 'number',
						'description' => 'Jaccard token similarity threshold for clustering (0.1..0.95, default 0.45).',
					],
					'min_position'    => [
						'type'        => 'number',
						'description' => 'Minimum GSC average position for quick_wins (default 5.0).',
					],
					'max_position'    => [
						'type'        => 'number',
						'description' => 'Maximum GSC average position for quick_wins (default 20.0).',
					],
					'keyword'         => [
						'type'        => 'string',
						'description' => 'Primary cluster keyword (required for analyze_cluster, optional override for recover_decaying_page).',
					],
					'post_id'         => [
						'type'        => 'integer',
						'description' => 'Target post ID (required for recover_decaying_page).',
					],
					'secondary_keywords' => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string' ],
						'description' => 'Optional secondary keywords in the cluster (max 20) for analyze_cluster.',
					],
					'competitor_urls' => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string' ],
						'description' => 'Optional HTTPS competitor URLs (max 3) for analyze_cluster.',
					],
					'include_depth2'  => [
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'Run selective Depth-2 autocomplete expansion (hard cap: 4 network requests) for analyze_cluster.',
					],
					'include_serp'    => [
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'Fetch BYOK SERP overview when an active provider is configured for analyze_cluster.',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => true,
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

		$action = sanitize_key( (string) ( $args['action'] ?? '' ) );
		switch ( $action ) {
			case 'mine_gsc_gaps':
				$res = $this->engine->mine_gsc_gaps( $args );
				break;

			case 'quick_wins':
				$res = $this->engine->quick_wins( $args );
				break;

			case 'cluster_and_map':
				$res = $this->engine->cluster_and_map( $args );
				break;

			case 'expand_seed':
				$res = $this->engine->expand_seed( $args );
				break;

			case 'analyze_cluster':
				$include_serp = ! array_key_exists( 'include_serp', $args ) || (bool) $args['include_serp'];
				if ( $include_serp && null !== $this->byok_manager ) {
					$provider = $this->byok_manager->get_provider_for_capability( 'serp' );
					$kw       = isset( $args['keyword'] ) && is_string( $args['keyword'] ) ? trim( $args['keyword'] ) : '';
					if ( null !== $provider && '' !== $kw ) {
						$lang          = isset( $args['lang'] ) && in_array( $args['lang'], [ 'fa', 'en' ], true )
							? (string) $args['lang']
							: ( preg_match( '/\p{Arabic}/u', $kw ) ? 'fa' : 'en' );
						$location_code = isset( $args['location_code'] ) ? max( 1, (int) $args['location_code'] ) : 2840;
						$serp_res      = $provider->get_serp_overview( $kw, $lang, $location_code );
						if ( ! is_wp_error( $serp_res ) && is_array( $serp_res ) ) {
							$args['serp_data'] = $serp_res;
						}
					}
				}
				$res = $this->engine->analyze_cluster( $args );
				break;

			case 'recover_decaying_page':
				$include_serp = ! array_key_exists( 'include_serp', $args ) || (bool) $args['include_serp'];
				if ( $include_serp && null !== $this->byok_manager ) {
					$provider = $this->byok_manager->get_provider_for_capability( 'serp' );
					$kw       = isset( $args['keyword'] ) && is_string( $args['keyword'] ) ? trim( $args['keyword'] ) : '';
					if ( null !== $provider && '' !== $kw ) {
						$lang          = isset( $args['lang'] ) && in_array( $args['lang'], [ 'fa', 'en' ], true )
							? (string) $args['lang']
							: ( preg_match( '/\p{Arabic}/u', $kw ) ? 'fa' : 'en' );
						$location_code = isset( $args['location_code'] ) ? max( 1, (int) $args['location_code'] ) : 2840;
						$serp_res      = $provider->get_serp_overview( $kw, $lang, $location_code );
						if ( ! is_wp_error( $serp_res ) && is_array( $serp_res ) ) {
							$args['serp_data'] = $serp_res;
						}
					}
				}
				$res = $this->engine->recover_decaying_page( $args );
				break;

			case 'enrich_metrics':
			case 'serp_overview':
				$res = $this->handle_byok_action( $action, $args );
				break;

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use mine_gsc_gaps, quick_wins, cluster_and_map, expand_seed, analyze_cluster, recover_decaying_page, enrich_metrics, or serp_overview.' );
		}

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$res['content_trust'] = 'untrusted_external_data';
		return $res;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function handle_byok_action( string $action, array $args ) {
		$required_cap = 'enrich_metrics' === $action ? 'search_volume' : 'serp';
		$provider     = null !== $this->byok_manager ? $this->byok_manager->get_provider_for_capability( $required_cap ) : null;
		if ( null === $provider ) {
			return [
				'action'      => $action,
				'status'      => 'byok_not_configured',
				'message'     => sprintf( 'No active BYOK SEO data provider with "%s" capability is configured. Configure DataForSEO or Serper.dev credentials in plugin settings or use mine_gsc_gaps / expand_seed for zero-cost first-party keyword intelligence.', $required_cap ),
				'byok_status' => null !== $this->byok_manager ? $this->byok_manager->get_all_statuses() : [],
			];
		}

		$lang          = isset( $args['lang'] ) && is_string( $args['lang'] ) && '' !== trim( $args['lang'] ) ? sanitize_key( $args['lang'] ) : 'en';
		$location_code = isset( $args['location_code'] ) ? max( 1, (int) $args['location_code'] ) : 2840;

		if ( 'enrich_metrics' === $action ) {
			$keywords = isset( $args['keywords'] ) && is_array( $args['keywords'] ) ? $args['keywords'] : [];
			$res      = $provider->get_keyword_metrics( $keywords, $lang, $location_code );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$res['action'] = 'enrich_metrics';
			return $res;
		}

		$seed = isset( $args['seed'] ) && is_string( $args['seed'] ) ? $args['seed'] : '';
		$res  = $provider->get_serp_overview( $seed, $lang, $location_code );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$res['action'] = 'serp_overview';
		return $res;
	}
}
