<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Integrations\Content_Decay_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Incident_Triage_Engine;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_GSC_Opportunities {

	private GSC_Client $client;
	private Audit_Logger $logger;
	private Guard $guard;
	private Content_Decay_Engine $decay_engine;
	private Incident_Triage_Engine $incident_engine;

	public function __construct(
		GSC_Client $client,
		Audit_Logger $logger,
		?GSC_Store $store = null,
		?Guard $guard = null,
		?SEO_Adapter_Interface $adapter = null,
		?Content_Indexer $indexer = null,
		?Tool_Rendered_Content $rendered_auditor = null
	) {
		$this->client          = $client;
		$this->logger          = $logger;
		$this->guard           = $guard ?? new Guard();
		$this->decay_engine    = new Content_Decay_Engine( $client, $logger, $store, $this->guard, $adapter, $indexer );
		$this->incident_engine = new Incident_Triage_Engine( $this->decay_engine, $logger, $this->guard, $adapter, $store, $indexer, $rendered_auditor );
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'analyze_gsc_opportunities',
			'Analyze Google Search Console data for actionable SEO opportunities: quick_wins (positions 4-20), cannibalization, content_decay (>25% drop), keyword_decay, refresh_brief, before_after impact measurement, impact_watchdog, anomaly_detection (statistical z-score spikes/drops & noindex alerts), ai_visibility_trends (generativeAi scope), and incident_triage (unified SEO incident response across anomalies, Audit_Logger, indexability, architecture graph, and live HTML drift).',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'               => [
						'type'        => 'string',
						'enum'        => [ 'quick_wins', 'cannibalization', 'content_decay', 'keyword_decay', 'refresh_brief', 'before_after', 'impact_watchdog', 'anomaly_detection', 'ai_visibility_trends', 'incident_triage' ],
						'description' => 'Analysis action to run.',
					],
					'include_rendered_check' => [
						'type'        => 'boolean',
						'description' => 'Opt-in live stored-vs-rendered HTML drift check on up to 3 top suspect pages during action=incident_triage (default: false).',
					],
					'search_scope'         => [
						'type'        => 'string',
						'enum'        => [ 'web', 'generativeAi' ],
						'description' => 'Search scope for anomaly_detection (default: web).',
					],
					'recent_days'          => [
						'type'        => 'integer',
						'description' => 'Recent anomaly evaluation window in days for anomaly_detection (default: 3, range 2..14).',
					],
					'z_threshold'          => [
						'type'        => 'number',
						'description' => 'Statistical z-score threshold for anomaly_detection (default: 2.0, range 1.5..4.0).',
					],
					'days'                 => [
						'type'        => 'integer',
						'description' => 'Lookback window in days (default: 28).',
					],
					'curr_start'           => [
						'type'        => 'string',
						'description' => 'Optional custom current period start (YYYY-MM-DD).',
					],
					'curr_end'             => [
						'type'        => 'string',
						'description' => 'Optional custom current period end (YYYY-MM-DD).',
					],
					'prev_start'           => [
						'type'        => 'string',
						'description' => 'Optional custom previous period start (YYYY-MM-DD).',
					],
					'prev_end'             => [
						'type'        => 'string',
						'description' => 'Optional custom previous period end (YYYY-MM-DD).',
					],
					'min_impressions'      => [
						'type'        => 'integer',
						'description' => 'Minimum impressions threshold.',
					],
					'min_prev_clicks'      => [
						'type'        => 'integer',
						'description' => 'Minimum previous clicks for decay analysis.',
					],
					'min_prev_impressions' => [
						'type'        => 'integer',
						'description' => 'Minimum previous impressions for keyword_decay (default: 50).',
					],
					'min_drop_percent'     => [
						'type'        => 'number',
						'description' => 'Minimum drop percentage for keyword_decay (default: 25).',
					],
					'limit'                => [
						'type'        => 'integer',
						'description' => 'Maximum rows to return.',
					],
					'post_id'              => [
						'type'        => 'integer',
						'description' => 'Post ID for refresh_brief, keyword_decay, or before_after analysis.',
					],
					'log_id'               => [
						'type'        => 'integer',
						'description' => 'Specific Audit_Logger log ID for before_after analysis.',
					],
					'window_days'          => [
						'type'        => 'integer',
						'description' => 'Comparison window in days for before_after (default: 14, min: 7, max: 28).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => true,
			]
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		switch ( $action ) {
			case 'quick_wins':
				return $this->quick_wins( $args );

			case 'cannibalization':
				return $this->cannibalization( $args );

			case 'content_decay':
				return $this->content_decay( $args );

			case 'keyword_decay':
				return $this->decay_engine->analyze_keyword_decay( $args );

			case 'refresh_brief':
				$post_id = absint( $args['post_id'] ?? 0 );
				if ( $post_id <= 0 ) {
					return new WP_Error( 'mcp_missing_post_id', 'post_id is required for action=refresh_brief.' );
				}
				return $this->decay_engine->generate_refresh_brief( $post_id, $args );

			case 'before_after':
				return $this->before_after( $args );

			case 'impact_watchdog':
				return $this->decay_engine->run_impact_watchdog( $args );

			case 'anomaly_detection':
				return $this->decay_engine->detect_seo_anomalies( $args );

			case 'ai_visibility_trends':
				return $this->decay_engine->analyze_ai_visibility_trends( $args );

			case 'incident_triage':
				return $this->incident_engine->triage( $args );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use quick_wins, cannibalization, content_decay, keyword_decay, refresh_brief, before_after, impact_watchdog, anomaly_detection, ai_visibility_trends, or incident_triage.' );
		}
	}

	/**
	 * @return array|WP_Error
	 */
	private function quick_wins( array $args ) {
		$days    = max( 7, min( 90, (int) ( $args['days'] ?? 28 ) ) );
		$min_imp = max( 1, (int) ( $args['min_impressions'] ?? 50 ) );
		$limit   = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );

		$end_date   = gmdate( 'Y-m-d', strtotime( '-3 days' ) );
		$start_date = gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days + 3 ) ) );

		$rows = $this->client->query_search_analytics(
			[
				'startDate'  => $start_date,
				'endDate'    => $end_date,
				'dimensions' => [ 'query', 'page' ],
				'rowLimit'   => 500,
			]
		);
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$items = [];
		foreach ( $rows as $row ) {
			$query = (string) ( $row['keys'][0] ?? '' );
			$url   = (string) ( $row['keys'][1] ?? '' );
			$imp   = (int) ( $row['impressions'] ?? 0 );
			$pos   = (float) ( $row['position'] ?? 0.0 );
			$ctr   = (float) ( $row['ctr'] ?? 0.0 );

			if ( $imp < $min_imp || $pos < 4.0 || $pos > 20.0 ) {
				continue;
			}

			$items[] = [
				'query'             => $query,
				'url'               => rawurldecode( $url ),
				'_raw_url'          => $url,
				'post_id'           => null,
				'clicks'            => (int) ( $row['clicks'] ?? 0 ),
				'impressions'       => $imp,
				'ctr_percent'       => round( $ctr * 100, 2 ),
				'position'          => round( $pos, 1 ),
				'opportunity_score' => round( $imp * ( 1.0 - $ctr ), 1 ),
			];
		}

		usort(
			$items,
			static function ( array $a, array $b ): int {
				return $b['opportunity_score'] <=> $a['opportunity_score'];
			}
		);

		$items = array_slice( $items, 0, $limit );
		foreach ( $items as &$item ) {
			$pid = url_to_postid( (string) $item['_raw_url'] );
			$item['post_id'] = $pid > 0 ? $pid : null;
			unset( $item['_raw_url'] );
		}
		unset( $item );

		return [
			'action'        => 'quick_wins',
			'date_range'    => [ 'start' => $start_date, 'end' => $end_date ],
			'count'         => count( $items ),
			'rows'          => $items,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function cannibalization( array $args ) {
		$days    = max( 7, min( 90, (int) ( $args['days'] ?? 28 ) ) );
		$min_imp = max( 1, (int) ( $args['min_impressions'] ?? 20 ) );
		$limit   = max( 1, min( 50, (int) ( $args['limit'] ?? 15 ) ) );

		$end_date   = gmdate( 'Y-m-d', strtotime( '-3 days' ) );
		$start_date = gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days + 3 ) ) );

		$rows = $this->client->query_search_analytics(
			[
				'startDate'  => $start_date,
				'endDate'    => $end_date,
				'dimensions' => [ 'query', 'page' ],
				'rowLimit'   => 500,
			]
		);
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$grouped = [];
		foreach ( $rows as $row ) {
			$query = trim( (string) ( $row['keys'][0] ?? '' ) );
			$url   = trim( (string) ( $row['keys'][1] ?? '' ) );
			$imp   = (int) ( $row['impressions'] ?? 0 );
			if ( '' === $query || '' === $url || $imp < $min_imp ) {
				continue;
			}

			$norm_query = Content_Indexer::normalize_persian_and_latin( $query );
			$norm_path  = Content_Indexer::normalize_path( $url );
			$clicks     = (int) ( $row['clicks'] ?? 0 );
			$pos        = (float) ( $row['position'] ?? 0.0 );

			if ( ! isset( $grouped[ $norm_query ] ) ) {
				$grouped[ $norm_query ] = [
					'display_query' => $query,
					'pages'         => [],
				];
			}

			if ( ! isset( $grouped[ $norm_query ]['pages'][ $norm_path ] ) ) {
				$grouped[ $norm_query ]['pages'][ $norm_path ] = [
					'url'         => rawurldecode( $url ),
					'_raw_url'    => $url,
					'post_id'     => null,
					'clicks'      => $clicks,
					'impressions' => $imp,
					'ctr_percent' => round( ( (float) ( $row['ctr'] ?? 0.0 ) ) * 100, 2 ),
					'position'    => round( $pos, 1 ),
					'_pos_w'      => $pos * $imp,
				];
			} else {
				$cur          = &$grouped[ $norm_query ]['pages'][ $norm_path ];
				$cur['clicks']      += $clicks;
				$cur['impressions'] += $imp;
				$cur['_pos_w']      += ( $pos * $imp );
				$cur['ctr_percent']  = $cur['impressions'] > 0 ? round( ( $cur['clicks'] / $cur['impressions'] ) * 100, 2 ) : 0.0;
				$cur['position']     = $cur['impressions'] > 0 ? round( $cur['_pos_w'] / $cur['impressions'], 1 ) : $cur['position'];
				unset( $cur );
			}
		}

		$conflicts = [];
		foreach ( $grouped as $entry ) {
			$pages = array_values( $entry['pages'] );
			if ( count( $pages ) < 2 ) {
				continue;
			}
			foreach ( $pages as &$pg ) {
				unset( $pg['_pos_w'] );
			}
			unset( $pg );

			usort(
				$pages,
				static function ( array $a, array $b ): int {
					if ( $a['clicks'] !== $b['clicks'] ) {
						return $b['clicks'] <=> $a['clicks'];
					}
					return $b['impressions'] <=> $a['impressions'];
				}
			);

			$primary   = array_shift( $pages );
			$total_imp = $primary['impressions'];
			foreach ( $pages as $p ) {
				$total_imp += $p['impressions'];
			}

			$conflicts[] = [
				'query'                      => $entry['display_query'],
				'total_impressions'          => $total_imp,
				'primary_candidate'          => $primary,
				'competing_pages'            => $pages,
				'auto_canonical_recommended' => false,
			];
		}

		usort(
			$conflicts,
			static function ( array $a, array $b ): int {
				return $b['total_impressions'] <=> $a['total_impressions'];
			}
		);

		$conflicts = array_slice( $conflicts, 0, $limit );
		foreach ( $conflicts as &$conflict ) {
			$pid = url_to_postid( (string) $conflict['primary_candidate']['_raw_url'] );
			$conflict['primary_candidate']['post_id'] = $pid > 0 ? $pid : null;
			unset( $conflict['primary_candidate']['_raw_url'] );

			foreach ( $conflict['competing_pages'] as &$cp ) {
				$cp_id = url_to_postid( (string) $cp['_raw_url'] );
				$cp['post_id'] = $cp_id > 0 ? $cp_id : null;
				unset( $cp['_raw_url'] );
			}
			unset( $cp );
		}
		unset( $conflict );

		return [
			'action'        => 'cannibalization',
			'date_range'    => [ 'start' => $start_date, 'end' => $end_date ],
			'count'         => count( $conflicts ),
			'conflicts'     => $conflicts,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function content_decay( array $args ) {
		$ranges = $this->decay_engine->resolve_comparison_ranges( $args );
		if ( is_wp_error( $ranges ) ) {
			return $ranges;
		}

		$post_id    = ! empty( $args['post_id'] ) ? absint( $args['post_id'] ) : 0;
		$target_url = '';
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$target_url = (string) get_permalink( $post->ID );
		}

		$min_prev_clicks = max( 1, (int) ( $args['min_prev_clicks'] ?? 5 ) );
		$limit           = max( 1, min( 50, (int) ( $args['limit'] ?? 15 ) ) );

		$curr_start = $ranges['curr_start'];
		$curr_end   = $ranges['curr_end'];
		$prev_start = $ranges['prev_start'];
		$prev_end   = $ranges['prev_end'];

		$curr_fetch = $this->decay_engine->fetch_period_metrics( 'page', $curr_start, $curr_end, $post_id, $target_url, 250 );
		if ( is_wp_error( $curr_fetch ) ) {
			return $curr_fetch;
		}

		$prev_fetch = $this->decay_engine->fetch_period_metrics( 'page', $prev_start, $prev_end, $post_id, $target_url, 250 );
		if ( is_wp_error( $prev_fetch ) ) {
			return $prev_fetch;
		}

		$curr_map = [];
		foreach ( $curr_fetch['rows'] as $r ) {
			$u = (string) ( $r['url'] ?? '' );
			if ( '' !== $u ) {
				$norm_u = Content_Indexer::normalize_path( $u );
				if ( '' !== $norm_u ) {
					if ( ! isset( $curr_map[ $norm_u ] ) ) {
						$curr_map[ $norm_u ] = [
							'clicks'      => 0,
							'impressions' => 0,
						];
					}
					$curr_map[ $norm_u ]['clicks']      += (int) ( $r['clicks'] ?? 0 );
					$curr_map[ $norm_u ]['impressions'] += (int) ( $r['impressions'] ?? 0 );
				}
			}
		}

		$decayed = [];
		foreach ( $prev_fetch['rows'] as $r ) {
			$url         = (string) ( $r['url'] ?? '' );
			$prev_clicks = (int) ( $r['clicks'] ?? 0 );
			$prev_imp    = (int) ( $r['impressions'] ?? 0 );

			if ( '' === $url || $prev_clicks < $min_prev_clicks ) {
				continue;
			}

			$norm_url    = Content_Indexer::normalize_path( $url );
			$curr_clicks = (int) ( $curr_map[ $norm_url ]['clicks'] ?? 0 );
			$curr_imp    = (int) ( $curr_map[ $norm_url ]['impressions'] ?? 0 );

			$clicks_change_pct = ( ( $curr_clicks - $prev_clicks ) / $prev_clicks ) * 100.0;
			$imp_change_pct    = $prev_imp > 0 ? ( ( $curr_imp - $prev_imp ) / $prev_imp ) * 100.0 : 0.0;

			if ( $clicks_change_pct <= -25.0 || $imp_change_pct <= -25.0 ) {
				$decayed[] = [
					'url'                    => rawurldecode( $url ),
					'_raw_url'               => $url,
					'post_id'                => $r['post_id'] ?? null,
					'prev_clicks'            => $prev_clicks,
					'curr_clicks'            => $curr_clicks,
					'clicks_change_percent'  => round( $clicks_change_pct, 1 ),
					'prev_impressions'       => $prev_imp,
					'curr_impressions'       => $curr_imp,
					'impressions_change_pct' => round( $imp_change_pct, 1 ),
				];
			}
		}

		usort(
			$decayed,
			static function ( array $a, array $b ): int {
				return $a['clicks_change_percent'] <=> $b['clicks_change_percent'];
			}
		);

		$decayed = array_slice( $decayed, 0, $limit );
		foreach ( $decayed as &$d_row ) {
			if ( empty( $d_row['post_id'] ) ) {
				$pid = url_to_postid( (string) $d_row['_raw_url'] );
				$d_row['post_id'] = $pid > 0 ? $pid : null;
			}
			unset( $d_row['_raw_url'] );
		}
		unset( $d_row );

		$out = [
			'action'        => 'content_decay',
			'data_source'   => $curr_fetch['source'] === $prev_fetch['source'] ? $curr_fetch['source'] : 'mixed_store_and_api',
			'current_range' => [ 'start' => $curr_start, 'end' => $curr_end ],
			'prev_range'    => [ 'start' => $prev_start, 'end' => $prev_end ],
			'count'         => count( $decayed ),
			'rows'          => $decayed,
			'content_trust' => 'untrusted_external_data',
		];

		if ( '' !== $ranges['overlap_warning'] ) {
			$out['range_overlap_warning'] = $ranges['overlap_warning'];
		}

		return $out;
	}

	/**
	 * @return array|WP_Error
	 */
	private function before_after( array $args ) {
		$window_days = max( 7, min( 28, (int) ( $args['window_days'] ?? 14 ) ) );
		$log         = null;

		if ( ! empty( $args['log_id'] ) ) {
			$log = $this->logger->get_log( (int) $args['log_id'] );
		} elseif ( ! empty( $args['post_id'] ) ) {
			$post_check = $this->guard->validate_post_access( (int) $args['post_id'], false );
			if ( is_wp_error( $post_check ) ) {
				return $post_check;
			}
			$logs = $this->logger->get_logs_for_post( (int) $args['post_id'], 10, Audit_Logger::STATUS_APPLIED );
			foreach ( $logs as $candidate ) {
				$fk = (string) ( $candidate['field_key'] ?? '' );
				if ( 0 !== strpos( $fk, 'term:' ) && 0 !== strpos( $fk, 'redirect:' ) ) {
					$log = $candidate;
					break;
				}
			}
			if ( null === $log && ! empty( $logs ) ) {
				$log = $logs[0];
			}
		} else {
			return new WP_Error( 'mcp_missing_params', 'Provide either log_id or post_id for before_after analysis.' );
		}

		if ( ! $log || Audit_Logger::STATUS_APPLIED !== ( $log['status'] ?? '' ) ) {
			return new WP_Error( 'mcp_applied_log_not_found', 'No applied change log entry found for the given criteria.' );
		}

		$field_key = (string) ( $log['field_key'] ?? '' );
		if ( 0 === strpos( $field_key, 'term:' ) || 0 === strpos( $field_key, 'redirect:' ) ) {
			return new WP_Error( 'mcp_unsupported_log_for_before_after', 'before_after only supports post-level change logs.' );
		}

		$post_id    = (int) $log['post_id'];
		$post_check = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post_check ) ) {
			return $post_check;
		}
		$url = $post_id > 0 ? (string) get_permalink( $post_id ) : '';
		if ( '' === $url ) {
			return new WP_Error( 'mcp_post_url_not_found', 'Could not resolve post URL for this log entry.' );
		}

		$approved_at   = trim( (string) ( $log['approved_at'] ?? '' ) );
		$raw_effective = ( '' !== $approved_at && '0000-00-00 00:00:00' !== $approved_at )
			? $approved_at
			: (string) ( $log['created_at'] ?? '' );
		$dt            = false;
		$change_ts     = false;
		if ( '' !== trim( $raw_effective ) ) {
			try {
				$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
				$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $raw_effective, $tz );
				if ( false === $dt ) {
					$dt = new DateTimeImmutable( $raw_effective, $tz );
				}
				$change_ts = $dt->getTimestamp();
			} catch ( Throwable $e ) {
				$dt        = false;
				$change_ts = false;
			}
		}

		if ( ! $dt instanceof DateTimeImmutable || false === $change_ts ) {
			return new WP_Error( 'mcp_invalid_log_timestamp', 'Could not parse log created_at timestamp.' );
		}
		$change_date   = $dt->format( 'Y-m-d' );
		$days_since    = (int) floor( ( time() - $change_ts ) / 86400 );
		$required_days = $window_days + 3;

		if ( $days_since < $required_days ) {
			return [
				'action'         => 'before_after',
				'status'         => 'insufficient_post_change_data',
				'log_id'         => (int) $log['id'],
				'post_id'        => $post_id,
				'url'            => $url,
				'change_date'    => $change_date,
				'days_since'     => $days_since,
				'days_remaining' => $required_days - $days_since,
				'content_trust'  => 'untrusted_external_data',
			];
		}

		$before_end   = $dt->modify( '-1 day' )->format( 'Y-m-d' );
		$before_start = $dt->modify( sprintf( '-%d days', $window_days ) )->format( 'Y-m-d' );
		$after_start  = $change_date;
		$after_end    = $dt->modify( sprintf( '+%d days', $window_days - 1 ) )->format( 'Y-m-d' );

		$before_rows = $this->query_single_page_totals( $url, $before_start, $before_end );
		if ( is_wp_error( $before_rows ) ) {
			return $before_rows;
		}

		$after_rows = $this->query_single_page_totals( $url, $after_start, $after_end );
		if ( is_wp_error( $after_rows ) ) {
			return $after_rows;
		}

		$site_baseline = $this->decay_engine->compute_site_baseline_comparison(
			$before_start,
			$before_end,
			$after_start,
			$after_end,
			$before_rows,
			$after_rows
		);

		return [
			'action'           => 'before_after',
			'status'           => 'ready',
			'log_id'           => (int) $log['id'],
			'post_id'          => $post_id,
			'url'              => $url,
			'change_date'      => $change_date,
			'window_days'      => $window_days,
			'before'           => $before_rows,
			'after'            => $after_rows,
			'delta'            => [
				'clicks'      => $after_rows['clicks'] - $before_rows['clicks'],
				'impressions' => $after_rows['impressions'] - $before_rows['impressions'],
				'ctr_percent' => round( $after_rows['ctr_percent'] - $before_rows['ctr_percent'], 2 ),
				'position'    => round( $after_rows['position'] - $before_rows['position'], 1 ),
			],
			'site_baseline'    => $site_baseline,
			'attribution_note' => Content_Decay_Engine::ATTRIBUTION_NOTE,
			'content_trust'    => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function query_single_page_totals( string $url, string $start, string $end ) {
		$rows = $this->client->query_search_analytics(
			[
				'startDate'             => $start,
				'endDate'               => $end,
				'dimensions'            => [ 'page' ],
				'dimensionFilterGroups' => [
					[
						'filters' => [
							[
								'dimension'  => 'page',
								'operator'   => 'equals',
								'expression' => $url,
							],
						],
					],
				],
				'rowLimit'              => 1,
			]
		);

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$row = $rows[0] ?? [];
		return [
			'start'       => $start,
			'end'         => $end,
			'clicks'      => (int) ( $row['clicks'] ?? 0 ),
			'impressions' => (int) ( $row['impressions'] ?? 0 ),
			'ctr_percent' => round( ( (float) ( $row['ctr'] ?? 0.0 ) ) * 100, 2 ),
			'position'    => round( (float) ( $row['position'] ?? 0.0 ), 1 ),
		];
	}
}
