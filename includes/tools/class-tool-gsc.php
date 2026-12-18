<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_GSC {

	private GSC_Client $client;

	private Guard $guard;

	private GSC_Store $store;

	public function __construct( GSC_Client $client, ?Guard $guard = null, ?GSC_Store $store = null ) {
		$this->client = $client;
		$this->guard  = $guard ?? new Guard();
		$this->store  = $store ?? new GSC_Store();
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'get_search_console_data',
			'Fetch real Google Search Console performance data (clicks, impressions, CTR, average position), sync historical ranges into local storage, query stored GSC metrics, or run quota-managed Google URL Inspection (24h cache + googleCanonical vs userCanonical).',
			[
				'type'       => 'object',
				'properties' => [
					'report_type'     => [
						'type'        => 'string',
						'enum'        => [
							'low_ctr_opportunities',
							'top_pages',
							'top_queries',
							'page_queries',
							'sync_history',
							'sync_status',
							'stored_metrics',
							'inspect_url',
							'inspect_urls_batch',
							'inspection_quota',
							'ai_search_performance',
							'compare_ai_vs_organic',
							'segment_performance',
						],
						'description' => 'Type of GSC report, local sync, AI Search analytics, or URL Inspection operation (default: low_ctr_opportunities).',
					],
					'search_scope'    => [
						'type'        => 'string',
						'enum'        => [ 'web', 'generativeAi' ],
						'description' => 'Search Console scope for sync_history or stored_metrics (default: web; generativeAi supports page-level clicks, impressions, and CTR only).',
					],
					'days'            => [
						'type'        => 'integer',
						'description' => 'Lookback window in days (default: 28, min: 7, max: 90).',
					],
					'start_date'      => [
						'type'        => 'string',
						'description' => 'Optional YYYY-MM-DD start date (for sync_history or stored_metrics).',
					],
					'end_date'        => [
						'type'        => 'string',
						'description' => 'Optional YYYY-MM-DD end date (for sync_history or stored_metrics).',
					],
					'dimension_type'  => [
						'type'        => 'string',
						'enum'        => [ 'page', 'query', 'page_query' ],
						'description' => 'Dimension granularity for sync_history or stored_metrics (default: page_query).',
					],
					'row_limit'       => [
						'type'        => 'integer',
						'description' => 'Rows per API page for sync_history (1..1000, default: 500).',
					],
					'start_row'       => [
						'type'        => 'integer',
						'description' => 'Zero-based pagination offset for sync_history (default: 0).',
					],
					'post_id'         => [
						'type'        => 'integer',
						'description' => 'Optional WordPress post ID (used with page_queries, stored_metrics, or inspect_url).',
					],
					'post_ids'        => [
						'type'        => 'array',
						'items'       => [ 'type' => 'integer' ],
						'description' => 'List of up to 10 WordPress post IDs for report_type=inspect_urls_batch.',
					],
					'page_url'        => [
						'type'        => 'string',
						'description' => 'Optional exact same-site page URL (used with page_queries or inspect_url if post_id is not given).',
					],
					'force_refresh'   => [
						'type'        => 'boolean',
						'description' => 'Bypass 24-hour transient cache for inspect_url / inspect_urls_batch (default: false).',
					],
					'min_impressions' => [
						'type'        => 'integer',
						'description' => 'Minimum impressions filter for low_ctr_opportunities (default: 100).',
					],
					'max_ctr_percent' => [
						'type'        => 'number',
						'description' => 'Maximum CTR percentage threshold for low_ctr_opportunities (default: 3.5).',
					],
					'limit'           => [
						'type'        => 'integer',
						'description' => 'Maximum rows to return (default: 20, max: 50; up to 500 for stored_metrics).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => true,
			],
			'read_only'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$report_type = isset( $args['report_type'] ) && is_string( $args['report_type'] )
			? sanitize_key( $args['report_type'] )
			: 'low_ctr_opportunities';

		if ( 'sync_status' === $report_type ) {
			return $this->store->get_sync_status();
		}

		if ( 'inspection_quota' === $report_type ) {
			return [
				'report_type'   => 'inspection_quota',
				'configured'    => $this->client->is_configured(),
				'quota'         => $this->client->get_inspection_quota_status(),
				'content_trust' => 'untrusted_external_data',
			];
		}

		if ( 'inspect_url' === $report_type ) {
			return $this->handle_inspect_url( $args );
		}

		if ( 'inspect_urls_batch' === $report_type ) {
			return $this->handle_inspect_urls_batch( $args );
		}

		if ( 'ai_search_performance' === $report_type ) {
			return $this->handle_ai_search_performance( $args );
		}

		if ( 'compare_ai_vs_organic' === $report_type ) {
			return $this->handle_compare_ai_vs_organic( $args );
		}

		if ( 'segment_performance' === $report_type ) {
			return $this->handle_segment_performance( $args );
		}

		if ( 'stored_metrics' === $report_type ) {
			if ( ! empty( $args['post_id'] ) ) {
				$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
			}
			$rows = $this->store->query_metrics( $args );
			return [
				'report_type'   => 'stored_metrics',
				'count'         => count( $rows ),
				'rows'          => $rows,
				'content_trust' => 'untrusted_external_data',
			];
		}

		if ( 'sync_history' === $report_type ) {
			$scope = $this->guard->require_scope( 'technical_admin' );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			if ( ! $this->guard->is_token_authenticated() && ! current_user_can( 'manage_options' ) ) {
				return new WP_Error(
					'mcp_capability_denied',
					'Administrator (manage_options) capability is required for sync_history.',
					[ 'status' => 403 ]
				);
			}
			if ( ! $this->guard->is_write_allowed() ) {
				return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Syncing GSC history is blocked.' );
			}

			$end_date       = isset( $args['end_date'] ) && is_string( $args['end_date'] ) && '' !== trim( $args['end_date'] )
				? trim( $args['end_date'] )
				: gmdate( 'Y-m-d', strtotime( '-3 days' ) );
			$start_date     = isset( $args['start_date'] ) && is_string( $args['start_date'] ) && '' !== trim( $args['start_date'] )
				? trim( $args['start_date'] )
				: gmdate( 'Y-m-d', strtotime( '-31 days' ) );
			$dimension_type = isset( $args['dimension_type'] ) && is_string( $args['dimension_type'] ) ? $args['dimension_type'] : 'page_query';
			$search_scope   = isset( $args['search_scope'] ) && is_string( $args['search_scope'] ) ? $args['search_scope'] : GSC_Client::SCOPE_WEB;
			if ( GSC_Client::SCOPE_GENERATIVE_AI === GSC_Client::normalize_search_scope( $search_scope ) && ! isset( $args['dimension_type'] ) ) {
				$dimension_type = 'page';
			}
			$row_limit      = (int) ( $args['row_limit'] ?? 500 );
			$start_row      = (int) ( $args['start_row'] ?? 0 );

			return $this->store->sync_date_range( $this->client, $start_date, $end_date, $dimension_type, $row_limit, $start_row, $search_scope );
		}

		$days  = max( 7, min( 90, (int) ( $args['days'] ?? 28 ) ) );
		$limit = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );

		$end_date   = gmdate( 'Y-m-d', strtotime( '-3 days' ) );
		$start_date = gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days + 3 ) ) );

		$request_body = [
			'startDate' => $start_date,
			'endDate'   => $end_date,
			'rowLimit'  => 'low_ctr_opportunities' === $report_type ? 250 : $limit,
		];

		switch ( $report_type ) {
			case 'top_queries':
				$request_body['dimensions'] = [ 'query' ];
				break;

			case 'page_queries':
				$target_url = '';
				if ( ! empty( $args['post_id'] ) ) {
					$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					$target_url = (string) get_permalink( $post->ID );
				} elseif ( ! empty( $args['page_url'] ) && is_string( $args['page_url'] ) ) {
					$target_url = esc_url_raw( trim( $args['page_url'] ) );
				}

				if ( '' === $target_url ) {
					return new WP_Error( 'gsc_missing_page', 'Provide either post_id or page_url for page_queries report.' );
				}

				$request_body['dimensions']            = [ 'query' ];
				$request_body['dimensionFilterGroups'] = [
					[
						'filters' => [
							[
								'dimension'  => 'page',
								'operator'   => 'equals',
								'expression' => $target_url,
							],
						],
					],
				];
				break;

			case 'top_pages':
			case 'low_ctr_opportunities':
			default:
				$request_body['dimensions'] = [ 'page' ];
				break;
		}

		$rows = $this->client->query_search_analytics( $request_body );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$formatted = [];
		$min_imp   = max( 1, (int) ( $args['min_impressions'] ?? 100 ) );
		$max_ctr   = max( 0.1, (float) ( $args['max_ctr_percent'] ?? 3.5 ) );

		foreach ( $rows as $row ) {
			$key         = isset( $row['keys'][0] ) ? (string) $row['keys'][0] : '';
			$clicks      = (int) ( $row['clicks'] ?? 0 );
			$impressions = (int) ( $row['impressions'] ?? 0 );
			$ctr_percent = round( ( (float) ( $row['ctr'] ?? 0 ) ) * 100, 2 );
			$position    = round( (float) ( $row['position'] ?? 0 ), 1 );

			if ( 'low_ctr_opportunities' === $report_type ) {
				if ( $impressions < $min_imp || $ctr_percent > $max_ctr || $position > 20.0 ) {
					continue;
				}
			}

			$item = [
				'clicks'      => $clicks,
				'impressions' => $impressions,
				'ctr_percent' => $ctr_percent,
				'position'    => $position,
			];

			if ( in_array( $report_type, [ 'top_pages', 'low_ctr_opportunities' ], true ) ) {
				$post_id         = url_to_postid( $key );
				$item['url']     = rawurldecode( $key );
				$item['post_id'] = $post_id > 0 ? $post_id : null;
				if ( $post_id > 0 ) {
					$item['wp_title'] = get_the_title( $post_id );
				}
			} else {
				$item['query'] = $key;
			}

			$formatted[] = $item;
		}

		if ( 'low_ctr_opportunities' === $report_type ) {
			usort(
				$formatted,
				static function ( array $a, array $b ): int {
					return $b['impressions'] <=> $a['impressions'];
				}
			);
			$formatted = array_slice( $formatted, 0, $limit );
		}

		return [
			'report_type'   => $report_type,
			'date_range'    => [
				'start' => $start_date,
				'end'   => $end_date,
			],
			'count'         => count( $formatted ),
			'rows'          => $formatted,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * اجرای Google URL Inspection برای یک post_id یا URL هم‌دامنه با گارد دسترسی و SSRF.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function handle_inspect_url( array $args ) {
		$target_url = '';
		$post_id    = 0;

		if ( ! empty( $args['post_id'] ) ) {
			$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$post_id    = (int) $post->ID;
			$target_url = (string) get_permalink( $post->ID );
		} elseif ( ! empty( $args['page_url'] ) && is_string( $args['page_url'] ) ) {
			$target_url = trim( $args['page_url'] );
		}

		if ( '' === $target_url ) {
			return new WP_Error( 'gsc_missing_page', 'Provide either post_id or same-site page_url for report_type=inspect_url.' );
		}

		if ( ! $this->guard->is_same_site_url( $target_url ) ) {
			return new WP_Error( 'mcp_ssrf_blocked', 'Only URLs matching the site host can be inspected.' );
		}

		$force_refresh = ! empty( $args['force_refresh'] );
		$inspection    = $this->client->inspect_url( $target_url, $force_refresh );
		if ( is_wp_error( $inspection ) ) {
			return $inspection;
		}

		$findings = self::build_inspection_findings( $inspection, $post_id );

		return array_merge(
			[
				'report_type' => 'inspect_url',
				'post_id'     => $post_id > 0 ? $post_id : null,
			],
			$inspection,
			[
				'findings_count' => count( $findings ),
				'findings'       => $findings,
				'content_trust'  => 'untrusted_external_data',
			]
		);
	}

	/**
	 * بررسی دسته‌ای حداکثر ۱۰ پست از طریق URL Inspection API با رعایت مجوز و سهمیه.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function handle_inspect_urls_batch( array $args ) {
		$raw_ids = isset( $args['post_ids'] ) && is_array( $args['post_ids'] ) ? $args['post_ids'] : [];
		if ( empty( $raw_ids ) ) {
			return new WP_Error( 'gsc_missing_post_ids', 'Provide post_ids (1..10 integers) for report_type=inspect_urls_batch.' );
		}

		$urls        = [];
		$url_to_pid  = [];
		$skipped     = [];

		foreach ( array_slice( array_values( array_unique( array_map( 'intval', $raw_ids ) ) ), 0, 10 ) as $pid ) {
			if ( $pid <= 0 ) {
				continue;
			}
			$post = $this->guard->validate_post_access( $pid, false );
			if ( is_wp_error( $post ) ) {
				$skipped[ $pid ] = [
					'code'    => $post->get_error_code(),
					'message' => $post->get_error_message(),
				];
				continue;
			}
			$u = (string) get_permalink( $post->ID );
			if ( '' !== $u && $this->guard->is_same_site_url( $u ) ) {
				$urls[]           = $u;
				$url_to_pid[ $u ] = (int) $post->ID;
			}
		}

		$force_refresh = ! empty( $args['force_refresh'] );
		$batch         = $this->client->inspect_urls_batch( $urls, $force_refresh, 10 );

		$findings = [];
		foreach ( $batch['results'] as &$item ) {
			$iu              = (string) ( $item['inspection_url'] ?? '' );
			$pid             = (int) ( $url_to_pid[ $iu ] ?? 0 );
			$item['post_id'] = $pid > 0 ? $pid : null;
			foreach ( self::build_inspection_findings( $item, $pid ) as $f ) {
				$findings[] = $f;
			}
		}
		unset( $item );

		return [
			'report_type'    => 'inspect_urls_batch',
			'summary'        => $batch['summary'],
			'quota'          => $batch['quota'],
			'results'        => $batch['results'],
			'errors'         => $batch['errors'],
			'skipped_posts'  => $skipped,
			'findings_count' => count( $findings ),
			'findings'       => $findings,
			'content_trust'  => 'untrusted_external_data',
		];
	}

	/**
	 * تبدیل خروجی URL Inspection به Findingهای استاندارد و قابل اقدام (قابل استفاده مشترک در Tool_Indexability).
	 *
	 * @param array<string, mixed> $inspection
	 * @return array<int, array<string, mixed>>
	 */
	public static function build_inspection_findings( array $inspection, int $post_id = 0 ): array {
		$url = (string) ( $inspection['inspection_url'] ?? '' );
		$idx = is_array( $inspection['index_status'] ?? null ) ? $inspection['index_status'] : [];
		if ( '' === $url || empty( $idx ) ) {
			return [];
		}

		$findings       = [];
		$id_suffix      = $post_id > 0 ? (string) $post_id : substr( md5( $url ), 0, 8 );
		$verdict        = (string) ( $idx['verdict'] ?? '' );
		$is_indexed     = ! empty( $idx['is_indexed'] );
		$coverage_state = (string) ( $idx['coverage_state'] ?? '' );
		$indexing_state = (string) ( $idx['indexing_state'] ?? '' );
		$robots_state   = (string) ( $idx['robots_txt_state'] ?? '' );
		$fetch_state    = (string) ( $idx['page_fetch_state'] ?? '' );
		$google_can     = (string) ( $idx['google_canonical'] ?? '' );
		$user_can       = (string) ( $idx['user_canonical'] ?? '' );
		$canon_match    = $idx['canonical_match'] ?? null;

		if ( ! $is_indexed && '' !== $verdict && 'VERDICT_UNSPECIFIED' !== $verdict ) {
			$rec_tool = 'diagnose_page';
			$rec_args = $post_id > 0 ? [ 'post_id' => $post_id ] : [ 'url' => $url ];
			if ( 'DISALLOWED' === $robots_state || 'BLOCKED_BY_ROBOTS_TXT' === $indexing_state ) {
				$rec_tool = 'audit_site_health';
				$rec_args = [ 'action' => 'audit_ai_crawlers' ];
			} elseif ( 'BLOCKED_BY_META_TAG' === $indexing_state || 'BLOCKED_BY_HTTP_HEADER' === $indexing_state ) {
				$rec_tool = 'manage_seo_controls';
				$rec_args = [ 'action' => 'get_controls', 'post_id' => $post_id ];
			}

			$findings[] = Finding_Formatter::make(
				'gsc-insp-not-indexed-' . $id_suffix,
				'google_url_not_indexed',
				'FAIL' === $verdict ? 'high' : 'medium',
				0.95,
				[ $url ],
				[
					'post_id'        => $post_id > 0 ? $post_id : null,
					'verdict'        => $verdict,
					'coverage_state' => $coverage_state,
					'indexing_state' => $indexing_state,
					'page_fetch'     => $fetch_state,
					'last_crawl'     => (string) ( $idx['last_crawl_time'] ?? '' ),
				],
				[
					'tool'    => $rec_tool,
					'summary' => sprintf( 'Google reports URL is not indexed (%s). Inspect crawlability, canonical, robots, and content quality.', '' !== $coverage_state ? $coverage_state : $verdict ),
					'params'  => $rec_args,
				],
				false
			);
		}

		if ( false === $canon_match && '' !== $google_can ) {
			$findings[] = Finding_Formatter::make(
				'gsc-insp-canonical-' . $id_suffix,
				'google_canonical_mismatch',
				'high',
				0.95,
				[ $url ],
				[
					'post_id'          => $post_id > 0 ? $post_id : null,
					'user_canonical'   => '' !== $user_can ? $user_can : $url,
					'google_canonical' => $google_can,
					'reason'           => (string) ( $idx['canonical_mismatch_reason'] ?? 'google_selected_different_canonical' ),
				],
				[
					'tool'    => 'update_seo_metadata',
					'summary' => sprintf( 'Google selected "%s" as canonical instead of "%s". Align internal links, redirects, and canonical tags.', $google_can, '' !== $user_can ? $user_can : $url ),
					'params'  => $post_id > 0 ? [ 'post_id' => $post_id ] : [],
				],
				true
			);
		}

		if ( 'DISALLOWED' === $robots_state ) {
			$findings[] = Finding_Formatter::make(
				'gsc-insp-robots-' . $id_suffix,
				'google_robots_blocked',
				'high',
				0.95,
				[ $url ],
				[
					'post_id'          => $post_id > 0 ? $post_id : null,
					'robots_txt_state' => $robots_state,
				],
				[
					'tool'    => 'audit_site_health',
					'summary' => 'Googlebot reports this URL is disallowed by robots.txt. Review robots.txt rules immediately.',
					'params'  => [ 'action' => 'audit_ai_crawlers' ],
				],
				true
			);
		}

		if ( '' !== $fetch_state && ! in_array( $fetch_state, [ 'SUCCESSFUL', 'PAGE_FETCH_STATE_UNSPECIFIED' ], true ) ) {
			$findings[] = Finding_Formatter::make(
				'gsc-insp-fetch-' . $id_suffix,
				'google_page_fetch_failed',
				'high',
				0.95,
				[ $url ],
				[
					'post_id'          => $post_id > 0 ? $post_id : null,
					'page_fetch_state' => $fetch_state,
					'coverage_state'   => $coverage_state,
				],
				[
					'tool'    => 'audit_rendered_content',
					'summary' => sprintf( 'Googlebot page fetch failed with state "%s". Verify live HTTP response and rendered content.', $fetch_state ),
					'params'  => $post_id > 0 ? [ 'action' => 'audit_page', 'post_id' => $post_id, 'force_refresh' => true ] : [],
				],
				false
			);
		}

		return $findings;
	}

	/**
	 * دریافت عملکرد جست‌وجوی مولد (Generative AI: AI Overviews / AI Mode) فقط بر اساس متریک‌های رسمی API
	 * (کلیک، ایمپرشن و CTR — بدون تخمین میانگین رتبه یا کوئری).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function handle_ai_search_performance( array $args ) {
		$days       = max( 7, min( 90, (int) ( $args['days'] ?? 28 ) ) );
		$limit      = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
		$end_date   = isset( $args['end_date'] ) && is_string( $args['end_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $args['end_date'] ) )
			? trim( $args['end_date'] )
			: gmdate( 'Y-m-d', strtotime( '-3 days' ) );
		$start_date = isset( $args['start_date'] ) && is_string( $args['start_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $args['start_date'] ) )
			? trim( $args['start_date'] )
			: gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days + 3 ) ) );

		$post_id = ! empty( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		}

		$source = 'local_gsc_store';
		$rows   = $this->store->query_metrics(
			[
				'dimension_type' => 'page',
				'search_scope'   => GSC_Client::SCOPE_GENERATIVE_AI,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'post_id'        => $post_id,
				'limit'          => $limit,
			]
		);

		if ( empty( $rows ) ) {
			$source = 'live_gsc_api';
			$body   = [
				'startDate'  => $start_date,
				'endDate'    => $end_date,
				'dimensions' => [ 'page' ],
				'rowLimit'   => $limit,
			];
			if ( $post_id > 0 ) {
				$body['dimensionFilterGroups'] = [
					[
						'filters' => [
							[
								'dimension'  => 'page',
								'operator'   => 'equals',
								'expression' => (string) get_permalink( $post_id ),
							],
						],
					],
				];
			}
			$api_rows = $this->client->query_ai_search_analytics( $body );
			if ( is_wp_error( $api_rows ) ) {
				return $api_rows;
			}
			$rows = [];
			foreach ( $api_rows as $r ) {
				$u   = isset( $r['keys'][0] ) ? (string) $r['keys'][0] : '';
				$pid = '' !== $u ? url_to_postid( $u ) : 0;
				$clk = (int) ( $r['clicks'] ?? 0 );
				$imp = (int) ( $r['impressions'] ?? 0 );
				$rows[] = [
					'url'         => rawurldecode( $u ),
					'post_id'     => $pid > 0 ? $pid : null,
					'clicks'      => $clk,
					'impressions' => $imp,
					'ctr_percent' => $imp > 0 ? round( ( $clk / $imp ) * 100.0, 2 ) : round( ( (float) ( $r['ctr'] ?? 0.0 ) ) * 100.0, 2 ),
				];
			}
		}

		$total_clicks = 0;
		$total_imp    = 0;
		$clean_rows   = [];
		foreach ( $rows as $r ) {
			$clk          = (int) ( $r['clicks'] ?? 0 );
			$imp          = (int) ( $r['impressions'] ?? 0 );
			$total_clicks += $clk;
			$total_imp    += $imp;
			$pid          = ! empty( $r['post_id'] ) ? (int) $r['post_id'] : null;
			$entry        = [
				'url'         => (string) ( $r['url'] ?? '' ),
				'post_id'     => $pid,
				'clicks'      => $clk,
				'impressions' => $imp,
				'ctr_percent' => $imp > 0 ? round( ( $clk / $imp ) * 100.0, 2 ) : 0.0,
			];
			if ( null !== $pid ) {
				$entry['wp_title'] = get_the_title( $pid );
			}
			$clean_rows[] = $entry;
		}

		return [
			'report_type'          => 'ai_search_performance',
			'search_scope'         => GSC_Client::SCOPE_GENERATIVE_AI,
			'data_source'          => $source,
			'date_range'           => [ 'start' => $start_date, 'end' => $end_date ],
			'totals'               => [
				'clicks'          => $total_clicks,
				'impressions'     => $total_imp,
				'ctr_percent'     => $total_imp > 0 ? round( ( $total_clicks / $total_imp ) * 100.0, 2 ) : 0.0,
				'pages_with_data' => count( $clean_rows ),
			],
			'count'                => count( $clean_rows ),
			'rows'                 => $clean_rows,
			'api_limitations_note' => 'Google Generative AI Search Console scope provides clicks, impressions, and CTR only; average position and query-by-query breakdowns are intentionally omitted because the API does not supply them.',
			'content_trust'        => 'untrusted_external_data',
		];
	}

	/**
	 * مقایسه واقعی عملکرد جست‌وجوی ارگانیک (web) در برابر جست‌وجوی مولد (generativeAi)
	 * و شناسایی صفحات با پتانسیل دیده‌شدن در AI Search.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function handle_compare_ai_vs_organic( array $args ) {
		$days       = max( 7, min( 90, (int) ( $args['days'] ?? 28 ) ) );
		$limit      = max( 1, min( 50, (int) ( $args['limit'] ?? 25 ) ) );
		$end_date   = isset( $args['end_date'] ) && is_string( $args['end_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $args['end_date'] ) )
			? trim( $args['end_date'] )
			: gmdate( 'Y-m-d', strtotime( '-3 days' ) );
		$start_date = isset( $args['start_date'] ) && is_string( $args['start_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $args['start_date'] ) )
			? trim( $args['start_date'] )
			: gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days + 3 ) ) );

		$post_id = ! empty( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		}

		$web_rows = $this->fetch_scope_page_rows( GSC_Client::SCOPE_WEB, $start_date, $end_date, $post_id, 250 );
		if ( is_wp_error( $web_rows ) ) {
			return $web_rows;
		}
		$ai_rows = $this->fetch_scope_page_rows( GSC_Client::SCOPE_GENERATIVE_AI, $start_date, $end_date, $post_id, 250 );
		if ( is_wp_error( $ai_rows ) ) {
			return $ai_rows;
		}

		$merged      = [];
		$web_tot_clk = 0;
		$web_tot_imp = 0;
		$ai_tot_clk  = 0;
		$ai_tot_imp  = 0;

		foreach ( $web_rows['rows'] as $r ) {
			$u    = (string) ( $r['url'] ?? '' );
			$norm = '' !== $u ? Content_Indexer::normalize_path( $u ) : '';
			if ( '' === $norm ) {
				continue;
			}
			$clk          = (int) ( $r['clicks'] ?? 0 );
			$imp          = (int) ( $r['impressions'] ?? 0 );
			$web_tot_clk += $clk;
			$web_tot_imp += $imp;
			$merged[ $norm ] = [
				'url'             => $u,
				'post_id'         => $r['post_id'] ?? null,
				'organic_clicks'  => $clk,
				'organic_imp'     => $imp,
				'ai_clicks'       => 0,
				'ai_imp'          => 0,
			];
		}

		foreach ( $ai_rows['rows'] as $r ) {
			$u    = (string) ( $r['url'] ?? '' );
			$norm = '' !== $u ? Content_Indexer::normalize_path( $u ) : '';
			if ( '' === $norm ) {
				continue;
			}
			$clk         = (int) ( $r['clicks'] ?? 0 );
			$imp         = (int) ( $r['impressions'] ?? 0 );
			$ai_tot_clk += $clk;
			$ai_tot_imp += $imp;
			if ( ! isset( $merged[ $norm ] ) ) {
				$merged[ $norm ] = [
					'url'             => $u,
					'post_id'         => $r['post_id'] ?? null,
					'organic_clicks'  => 0,
					'organic_imp'     => 0,
					'ai_clicks'       => $clk,
					'ai_imp'          => $imp,
				];
			} else {
				$merged[ $norm ]['ai_clicks'] += $clk;
				$merged[ $norm ]['ai_imp']    += $imp;
				if ( empty( $merged[ $norm ]['post_id'] ) && ! empty( $r['post_id'] ) ) {
					$merged[ $norm ]['post_id'] = $r['post_id'];
				}
			}
		}

		$comparison    = [];
		$opportunities = [];
		foreach ( $merged as $item ) {
			$o_imp = (int) $item['organic_imp'];
			$o_clk = (int) $item['organic_clicks'];
			$a_imp = (int) $item['ai_imp'];
			$a_clk = (int) $item['ai_clicks'];

			$o_ctr    = $o_imp > 0 ? round( ( $o_clk / $o_imp ) * 100.0, 2 ) : 0.0;
			$a_ctr    = $a_imp > 0 ? round( ( $a_clk / $a_imp ) * 100.0, 2 ) : 0.0;
			$tot_imp  = $o_imp + $a_imp;
			$ai_share = $tot_imp > 0 ? round( ( $a_imp / $tot_imp ) * 100.0, 1 ) : 0.0;

			$row = [
				'url'                  => $item['url'],
				'post_id'              => $item['post_id'],
				'organic'              => [ 'clicks' => $o_clk, 'impressions' => $o_imp, 'ctr_percent' => $o_ctr ],
				'generative_ai'        => [ 'clicks' => $a_clk, 'impressions' => $a_imp, 'ctr_percent' => $a_ctr ],
				'ai_impressions_share' => $ai_share,
				'ctr_gap_points'       => round( $a_ctr - $o_ctr, 2 ),
			];
			$comparison[] = $row;

			if ( $o_imp >= 100 && 0 === $a_imp ) {
				$opportunities[] = [
					'url'                 => $item['url'],
					'post_id'             => $item['post_id'],
					'organic_impressions' => $o_imp,
					'organic_clicks'      => $o_clk,
					'reason'              => 'Strong organic visibility with zero recorded Generative AI impressions.',
				];
			}
		}

		usort(
			$comparison,
			static fn( array $a, array $b ): int => ( (int) $b['generative_ai']['impressions'] + (int) $b['organic']['impressions'] ) <=> ( (int) $a['generative_ai']['impressions'] + (int) $a['organic']['impressions'] )
		);
		usort( $opportunities, static fn( array $a, array $b ): int => (int) $b['organic_impressions'] <=> (int) $a['organic_impressions'] );

		$all_imp = $web_tot_imp + $ai_tot_imp;
		$all_clk = $web_tot_clk + $ai_tot_clk;

		return [
			'report_type'              => 'compare_ai_vs_organic',
			'date_range'               => [ 'start' => $start_date, 'end' => $end_date ],
			'data_sources'             => [
				'organic'       => $web_rows['source'],
				'generative_ai' => $ai_rows['source'],
			],
			'totals'                   => [
				'organic'              => [
					'clicks'      => $web_tot_clk,
					'impressions' => $web_tot_imp,
					'ctr_percent' => $web_tot_imp > 0 ? round( ( $web_tot_clk / $web_tot_imp ) * 100.0, 2 ) : 0.0,
				],
				'generative_ai'        => [
					'clicks'      => $ai_tot_clk,
					'impressions' => $ai_tot_imp,
					'ctr_percent' => $ai_tot_imp > 0 ? round( ( $ai_tot_clk / $ai_tot_imp ) * 100.0, 2 ) : 0.0,
				],
				'ai_impressions_share' => $all_imp > 0 ? round( ( $ai_tot_imp / $all_imp ) * 100.0, 1 ) : 0.0,
				'ai_clicks_share'      => $all_clk > 0 ? round( ( $ai_tot_clk / $all_clk ) * 100.0, 1 ) : 0.0,
			],
			'count'                    => count( array_slice( $comparison, 0, $limit ) ),
			'pages'                    => array_slice( $comparison, 0, $limit ),
			'ai_visibility_gaps_count' => count( $opportunities ),
			'ai_visibility_gaps'       => array_slice( $opportunities, 0, 15 ),
			'api_limitations_note'     => 'Comparison uses verified clicks, impressions, and CTR only; Generative AI scope does not provide average position or query-level breakdown.',
			'content_trust'            => 'untrusted_external_data',
		];
	}

	/**
	 * @return array{source: string, rows: array<int, array<string, mixed>>}|WP_Error
	 */
	private function fetch_scope_page_rows( string $scope, string $start_date, string $end_date, int $post_id, int $limit ) {
		$local = $this->store->query_metrics(
			[
				'dimension_type' => 'page',
				'search_scope'   => $scope,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'post_id'        => $post_id,
				'limit'          => $limit,
			]
		);
		if ( ! empty( $local ) ) {
			return [ 'source' => 'local_gsc_store', 'rows' => $local ];
		}

		$body = [
			'startDate'  => $start_date,
			'endDate'    => $end_date,
			'dimensions' => [ 'page' ],
			'rowLimit'   => $limit,
		];
		if ( $post_id > 0 ) {
			$body['dimensionFilterGroups'] = [
				[
					'filters' => [
						[
							'dimension'  => 'page',
							'operator'   => 'equals',
							'expression' => (string) get_permalink( $post_id ),
						],
					],
				],
			];
		}

		$api_rows = GSC_Client::SCOPE_GENERATIVE_AI === $scope
			? $this->client->query_ai_search_analytics( $body )
			: $this->client->query_search_analytics( $body );

		if ( is_wp_error( $api_rows ) ) {
			return $api_rows;
		}

		$out = [];
		foreach ( $api_rows as $r ) {
			$u   = isset( $r['keys'][0] ) ? (string) $r['keys'][0] : '';
			$pid = '' !== $u ? url_to_postid( $u ) : 0;
			$out[] = [
				'url'         => rawurldecode( $u ),
				'post_id'     => $pid > 0 ? $pid : null,
				'clicks'      => (int) ( $r['clicks'] ?? 0 ),
				'impressions' => (int) ( $r['impressions'] ?? 0 ),
			];
		}

		return [ 'source' => 'live_gsc_api', 'rows' => $out ];
	}

	/**
	 * Segment local GSC performance by post_type, editor (elementor/gutenberg/classic), and template.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	private function handle_segment_performance( array $args ): array {
		$days       = max( 7, min( 180, (int) ( $args['days'] ?? 28 ) ) );
		$start_date = gmdate( 'Y-m-d', time() - ( $days * 86400 ) );
		$end_date   = gmdate( 'Y-m-d' );

		$rows = $this->store->query_metrics(
			[
				'dimension_type' => 'page',
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'limit'          => 500,
			]
		);
		if ( empty( $rows ) ) {
			$rows = $this->store->query_metrics(
				[
					'dimension_type' => 'page_query',
					'start_date'     => $start_date,
					'end_date'       => $end_date,
					'limit'          => 500,
				]
			);
		}

		// Aggregate by page_url / post_id first so page_query fallback doesn't double-count pages.
		$pages = [];
		foreach ( $rows as $r ) {
			$pid = (int) ( $r['post_id'] ?? 0 );
			$url = (string) ( $r['page_url'] ?? '' );
			if ( $pid <= 0 && '' !== $url && function_exists( 'url_to_postid' ) ) {
				$pid = (int) url_to_postid( $url );
			}
			$key = $pid > 0 ? 'id:' . $pid : 'url:' . $url;
			if ( ! isset( $pages[ $key ] ) ) {
				$pages[ $key ] = [
					'post_id'     => $pid,
					'clicks'      => 0,
					'impressions' => 0,
					'pos_sum'     => 0.0,
				];
			}
			$imp = (int) ( $r['impressions'] ?? 0 );
			$pages[ $key ]['clicks']      += (int) ( $r['clicks'] ?? 0 );
			$pages[ $key ]['impressions'] += $imp;
			$pages[ $key ]['pos_sum']     += (float) ( $r['position'] ?? 0.0 ) * max( 1, $imp );
		}

		$buckets = [
			'by_post_type' => [],
			'by_editor'    => [],
			'by_template'  => [],
		];

		$accumulate = static function ( array &$group, string $seg_key, int $clicks, int $imp, float $pos_sum ): void {
			if ( ! isset( $group[ $seg_key ] ) ) {
				$group[ $seg_key ] = [
					'segment'      => $seg_key,
					'pages_count'  => 0,
					'clicks'       => 0,
					'impressions'  => 0,
					'_pos_sum'     => 0.0,
				];
			}
			$group[ $seg_key ]['pages_count']++;
			$group[ $seg_key ]['clicks']      += $clicks;
			$group[ $seg_key ]['impressions'] += $imp;
			$group[ $seg_key ]['_pos_sum']    += $pos_sum;
		};

		foreach ( $pages as $pg ) {
			$pid  = (int) $pg['post_id'];
			$post = $pid > 0 ? get_post( $pid ) : null;

			$pt       = 'other_or_unmapped';
			$editor   = 'unmapped';
			$template = 'default';

			if ( $post ) {
				$raw_pt = sanitize_key( (string) ( $post->post_type ?? 'post' ) );
				$pt     = in_array( $raw_pt, [ 'post', 'page', 'product' ], true ) ? $raw_pt : 'other_or_unmapped';

				$el_mode = (string) get_post_meta( $pid, '_elementor_edit_mode', true );
				if ( 'builder' === $el_mode || '' !== (string) get_post_meta( $pid, '_elementor_data', true ) ) {
					$editor = 'elementor';
				} elseif ( false !== strpos( (string) ( $post->post_content ?? '' ), '<!-- wp:' ) ) {
					$editor = 'gutenberg';
				} else {
					$editor = 'classic';
				}

				$tpl      = trim( (string) get_post_meta( $pid, '_wp_page_template', true ) );
				$template = '' !== $tpl ? $tpl : 'default';
			}

			$accumulate( $buckets['by_post_type'], $pt, $pg['clicks'], $pg['impressions'], $pg['pos_sum'] );
			$accumulate( $buckets['by_editor'], $editor, $pg['clicks'], $pg['impressions'], $pg['pos_sum'] );
			$accumulate( $buckets['by_template'], $template, $pg['clicks'], $pg['impressions'], $pg['pos_sum'] );
		}

		foreach ( $buckets as &$group ) {
			foreach ( $group as &$seg ) {
				$imp               = max( 1, (int) $seg['impressions'] );
				$seg['ctr_percent'] = $seg['impressions'] > 0 ? round( ( $seg['clicks'] / $seg['impressions'] ) * 100, 2 ) : 0.0;
				$seg['avg_position'] = round( $seg['_pos_sum'] / $imp, 2 );
				unset( $seg['_pos_sum'] );
			}
			unset( $seg );
		}
		unset( $group );

		$findings = [];
		if ( count( $buckets['by_editor'] ) >= 2 ) {
			$editors_with_imp = array_filter( $buckets['by_editor'], static fn( array $s ): bool => $s['impressions'] >= 100 && 'unmapped' !== $s['segment'] );
			if ( count( $editors_with_imp ) >= 2 ) {
				usort( $editors_with_imp, static fn( array $a, array $b ): int => $a['ctr_percent'] <=> $b['ctr_percent'] );
				$weakest   = $editors_with_imp[0];
				$strongest = $editors_with_imp[ count( $editors_with_imp ) - 1 ];
				if ( $strongest['ctr_percent'] > ( $weakest['ctr_percent'] * 1.5 ) ) {
					$findings[] = Finding_Formatter::make(
						'gsc-seg-editor-ctr',
						'segment_ctr_disparity',
						'low',
						0.8,
						[],
						[ 'weakest' => $weakest, 'strongest' => $strongest ],
						[ 'summary' => sprintf( 'Editor segment "%s" has %.2f%% CTR across %d impressions vs %.2f%% for "%s". Review titles/rich snippets on %s pages.', $weakest['segment'], $weakest['ctr_percent'], $weakest['impressions'], $strongest['ctr_percent'], $strongest['segment'], $weakest['segment'] ) ],
						false
					);
				}
			}
		}

		return [
			'report_type'   => 'segment_performance',
			'days'          => $days,
			'pages_count'   => count( $pages ),
			'by_post_type'  => $buckets['by_post_type'],
			'by_editor'     => $buckets['by_editor'],
			'by_template'   => $buckets['by_template'],
			'findings'      => $findings,
			'content_trust' => 'untrusted_external_data',
		];
	}
}
