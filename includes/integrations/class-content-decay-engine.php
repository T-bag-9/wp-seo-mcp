<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Content_Decay_Engine {

	public const ATTRIBUTION_NOTE = 'Observed correlation relative to site-wide baseline over the same date window; does not prove sole causation due to external SERP changes, seasonality, and competitor activity.';

	private GSC_Client $client;
	private Audit_Logger $logger;
	private ?GSC_Store $store;
	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private ?Content_Indexer $indexer;

	/** @var array<string, array{clicks: int, impressions: int, ctr_percent: float, days_count: int}> */
	private array $site_window_cache = [];

	public function __construct(
		GSC_Client $client,
		Audit_Logger $logger,
		?GSC_Store $store = null,
		?Guard $guard = null,
		?SEO_Adapter_Interface $adapter = null,
		?Content_Indexer $indexer = null
	) {
		$this->client  = $client;
		$this->logger  = $logger;
		$this->store   = $store;
		$this->guard   = $guard ?? new Guard();
		$this->adapter = $adapter ?? Native_Adapter::detect_active_adapter();
		$this->indexer = $indexer;
	}

	/**
	 * تحلیل افت عملکرد در سطح کلمه کلیدی (یا جفت صفحه-کلیدواژه) با بازه تاریخی قابل تنظیم.
	 *
	 * @return array|WP_Error
	 */
	public function analyze_keyword_decay( array $args ) {
		$ranges = $this->resolve_comparison_ranges( $args );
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

		$min_prev_clicks = max( 0, (int) ( $args['min_prev_clicks'] ?? 3 ) );
		$min_prev_imp    = max( 1, (int) ( $args['min_prev_impressions'] ?? 50 ) );
		$min_drop_pct    = max( 5.0, min( 95.0, (float) ( $args['min_drop_percent'] ?? 25.0 ) ) );
		$limit           = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );

		$curr_fetch = $this->fetch_period_metrics( 'page_query', $ranges['curr_start'], $ranges['curr_end'], $post_id, $target_url, 500 );
		if ( is_wp_error( $curr_fetch ) ) {
			return $curr_fetch;
		}

		$prev_fetch = $this->fetch_period_metrics( 'page_query', $ranges['prev_start'], $ranges['prev_end'], $post_id, $target_url, 500 );
		if ( is_wp_error( $prev_fetch ) ) {
			return $prev_fetch;
		}

		$curr_map = [];
		foreach ( $curr_fetch['rows'] as $r ) {
			$key = $this->build_pair_key( (string) ( $r['url'] ?? '' ), (string) ( $r['query'] ?? '' ) );
			if ( '' !== $key ) {
				$curr_map[ $key ] = $r;
			}
		}

		$declining = [];
		foreach ( $prev_fetch['rows'] as $prev ) {
			$url   = (string) ( $prev['url'] ?? '' );
			$query = (string) ( $prev['query'] ?? '' );
			if ( '' === $query ) {
				continue;
			}

			$prev_clicks = (int) ( $prev['clicks'] ?? 0 );
			$prev_imp    = (int) ( $prev['impressions'] ?? 0 );
			$prev_ctr    = (float) ( $prev['ctr_percent'] ?? 0.0 );
			$prev_pos    = (float) ( $prev['position'] ?? 0.0 );

			if ( $prev_clicks < $min_prev_clicks && $prev_imp < $min_prev_imp ) {
				continue;
			}

			$key  = $this->build_pair_key( $url, $query );
			$curr = $curr_map[ $key ] ?? [
				'clicks'      => 0,
				'impressions' => 0,
				'ctr_percent' => 0.0,
				'position'    => 0.0,
			];

			$curr_clicks = (int) ( $curr['clicks'] ?? 0 );
			$curr_imp    = (int) ( $curr['impressions'] ?? 0 );
			$curr_ctr    = (float) ( $curr['ctr_percent'] ?? 0.0 );
			$curr_pos    = (float) ( $curr['position'] ?? 0.0 );

			$clicks_pct = $prev_clicks > 0 ? round( ( ( $curr_clicks - $prev_clicks ) / $prev_clicks ) * 100.0, 1 ) : 0.0;
			$imp_pct    = $prev_imp > 0 ? round( ( ( $curr_imp - $prev_imp ) / $prev_imp ) * 100.0, 1 ) : 0.0;
			$ctr_delta  = round( $curr_ctr - $prev_ctr, 2 );
			$pos_delta  = ( $prev_pos > 0.0 && $curr_pos > 0.0 ) ? round( $curr_pos - $prev_pos, 1 ) : null;

			$clicks_dropped = $prev_clicks >= max( 1, $min_prev_clicks ) && $clicks_pct <= -$min_drop_pct;
			$imp_dropped    = $prev_imp >= $min_prev_imp && $imp_pct <= -$min_drop_pct;
			$rank_slipped   = null !== $pos_delta && $pos_delta >= 2.0;

			if ( ! $clicks_dropped && ! $imp_dropped && ! $rank_slipped ) {
				continue;
			}

			$signal   = $this->classify_decay_signal( $clicks_dropped, $imp_dropped, $pos_delta, $ctr_delta );
			$severity = $this->classify_decay_severity( $prev_clicks, $curr_clicks, $clicks_pct, $pos_delta );

			$pid = ! empty( $prev['post_id'] ) ? (int) $prev['post_id'] : ( '' !== $url ? (int) url_to_postid( $url ) : 0 );

			$declining[] = [
				'query'               => $query,
				'url'                 => $url,
				'post_id'             => $pid > 0 ? $pid : null,
				'severity'            => $severity,
				'decay_signal'        => $signal,
				'clicks_lost'         => max( 0, $prev_clicks - $curr_clicks ),
				'prev_clicks'         => $prev_clicks,
				'curr_clicks'         => $curr_clicks,
				'clicks_change_pct'   => $clicks_pct,
				'prev_impressions'    => $prev_imp,
				'curr_impressions'    => $curr_imp,
				'impressions_chg_pct' => $imp_pct,
				'prev_ctr_percent'    => $prev_ctr,
				'curr_ctr_percent'    => $curr_ctr,
				'ctr_delta_points'    => $ctr_delta,
				'prev_position'       => $prev_pos,
				'curr_position'       => $curr_pos,
				'position_delta'      => $pos_delta,
			];
		}

		usort(
			$declining,
			static function ( array $a, array $b ): int {
				if ( $a['clicks_lost'] !== $b['clicks_lost'] ) {
					return $b['clicks_lost'] <=> $a['clicks_lost'];
				}
				return $a['impressions_chg_pct'] <=> $b['impressions_chg_pct'];
			}
		);

		$declining = array_slice( $declining, 0, $limit );

		$out = [
			'action'           => 'keyword_decay',
			'post_id'          => $post_id > 0 ? $post_id : null,
			'data_source'      => $curr_fetch['source'] === $prev_fetch['source'] ? $curr_fetch['source'] : 'mixed_store_and_api',
			'evidence_type'    => 'verified_gsc_metrics',
			'current_range'    => [ 'start' => $ranges['curr_start'], 'end' => $ranges['curr_end'] ],
			'prev_range'       => [ 'start' => $ranges['prev_start'], 'end' => $ranges['prev_end'] ],
			'count'            => count( $declining ),
			'declining_rows'   => $declining,
			'methodology_note' => 'Metrics reflect observed Search Console period deltas only; decay_signal classifies statistical patterns, not proven causation.',
			'content_trust'    => 'untrusted_external_data',
		];

		if ( '' !== $ranges['overlap_warning'] ) {
			$out['range_overlap_warning'] = $ranges['overlap_warning'];
		}

		return $out;
	}

	/**
	 * تولید Content Refresh Brief ساختاریافته با تفکیک دقیق داده‌های تاییدشده GSC از فرضیه‌های تحلیلی.
	 *
	 * @return array|WP_Error
	 */
	public function generate_refresh_brief( int $post_id, array $args = [] ) {
		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$ranges = $this->resolve_comparison_ranges( $args );
		if ( is_wp_error( $ranges ) ) {
			return $ranges;
		}

		$permalink = (string) get_permalink( $post->ID );
		$norm_self = Content_Indexer::normalize_path( $permalink );

		// ۱. داده‌های تاییدشده GSC در سطح صفحه و کلیدواژه.
		$curr_page_fetch = $this->fetch_period_metrics( 'page', $ranges['curr_start'], $ranges['curr_end'], $post->ID, $permalink, 10 );
		if ( is_wp_error( $curr_page_fetch ) ) {
			return $curr_page_fetch;
		}
		$prev_page_fetch = $this->fetch_period_metrics( 'page', $ranges['prev_start'], $ranges['prev_end'], $post->ID, $permalink, 10 );
		if ( is_wp_error( $prev_page_fetch ) ) {
			return $prev_page_fetch;
		}

		$curr_page = $this->sum_metric_rows( $curr_page_fetch['rows'] );
		$prev_page = $this->sum_metric_rows( $prev_page_fetch['rows'] );

		$clicks_pct = $prev_page['clicks'] > 0
			? round( ( ( $curr_page['clicks'] - $prev_page['clicks'] ) / $prev_page['clicks'] ) * 100.0, 1 )
			: 0.0;
		$imp_pct    = $prev_page['impressions'] > 0
			? round( ( ( $curr_page['impressions'] - $prev_page['impressions'] ) / $prev_page['impressions'] ) * 100.0, 1 )
			: 0.0;
		$pos_delta  = ( $prev_page['position'] > 0.0 && $curr_page['position'] > 0.0 )
			? round( $curr_page['position'] - $prev_page['position'], 1 )
			: null;

		$kw_decay          = $this->analyze_keyword_decay(
			array_merge(
				$args,
				[
					'post_id'              => $post->ID,
					'limit'                => 10,
					'min_prev_clicks'      => (int) ( $args['min_prev_clicks'] ?? 2 ),
					'min_prev_impressions' => (int) ( $args['min_prev_impressions'] ?? 30 ),
				]
			)
		);
		$declining_queries = is_wp_error( $kw_decay ) ? [] : (array) ( $kw_decay['declining_rows'] ?? [] );

		// کلیدواژه‌های Quick Win (رتبه ۴ تا ۲۰) روی همین صفحه.
		$curr_kw_fetch = $this->fetch_period_metrics( 'page_query', $ranges['curr_start'], $ranges['curr_end'], $post->ID, $permalink, 100 );
		$curr_kw_rows  = is_wp_error( $curr_kw_fetch ) ? [] : (array) $curr_kw_fetch['rows'];
		$quick_wins    = [];
		$tracked_qs    = [];

		foreach ( $curr_kw_rows as $kr ) {
			$q   = (string) ( $kr['query'] ?? '' );
			$pos = (float) ( $kr['position'] ?? 0.0 );
			$imp = (int) ( $kr['impressions'] ?? 0 );
			if ( '' !== $q ) {
				$tracked_qs[ Content_Indexer::normalize_persian_and_latin( $q ) ] = $q;
			}
			if ( $imp >= 25 && $pos >= 4.0 && $pos <= 20.0 ) {
				$quick_wins[] = [
					'query'       => $q,
					'clicks'      => (int) ( $kr['clicks'] ?? 0 ),
					'impressions' => $imp,
					'ctr_percent' => (float) ( $kr['ctr_percent'] ?? 0.0 ),
					'position'    => $pos,
				];
			}
		}
		usort( $quick_wins, static fn( array $a, array $b ): int => $b['impressions'] <=> $a['impressions'] );
		$quick_wins = array_slice( $quick_wins, 0, 8 );

		// بررسی کانبالیزیشن از جدول محلی GSC در صورت وجود داده.
		$cannibalization = $this->detect_page_cannibalization( $post->ID, $norm_self, array_keys( $tracked_qs ), $ranges['curr_start'], $ranges['curr_end'] );

		// ۲. وضعیت محتوا، تازگی، متا و لینک داخلی صفحه.
		$seo_meta            = $this->adapter->get_meta( $post->ID );
		$robots              = $this->adapter->get_robots( $post->ID );
		$content_snapshot    = $this->build_content_snapshot( $post, $norm_self );
		$days_since_modified = $this->compute_days_since_modified( $post );
		$recent_edits        = $this->get_recent_post_edits( $post->ID );

		// ۳. تولید فرضیه‌های تشخیصی (جدا از داده‌های تاییدشده) + اقدامات پیشنهادی ابزارمحور.
		$hypotheses = [];
		$actions    = [];

		if ( null !== $pos_delta && $pos_delta >= 1.5 ) {
			$hypotheses[] = [
				'code'       => 'possible_ranking_loss',
				'confidence' => 'medium',
				'basis'      => sprintf( 'Average page position worsened by +%.1f (from %.1f to %.1f).', $pos_delta, $prev_page['position'], $curr_page['position'] ),
				'note'       => 'Hypothesis only: could reflect competitor content updates, SERP layout changes, or algorithm shifts.',
			];
		}

		if ( $prev_page['clicks'] >= 5 && $clicks_pct <= -20.0 && $imp_pct >= -10.0 && ( null === $pos_delta || $pos_delta < 1.5 ) ) {
			$hypotheses[] = [
				'code'       => 'possible_ctr_mismatch',
				'confidence' => 'medium',
				'basis'      => sprintf( 'Clicks fell %.1f%% while impressions changed %.1f%% with stable ranking.', $clicks_pct, $imp_pct ),
				'note'       => 'Hypothesis only: title/meta snippet or SERP features (AI Overviews/ads) may be reducing click share.',
			];
			$actions[] = [
				'priority' => 'high',
				'tool'     => 'update_seo_metadata',
				'summary'  => 'Test a sharper SEO title and meta description aligned with the top declining/quick-win queries.',
				'params'   => [ 'post_id' => $post->ID ],
			];
		}

		if ( ! empty( $cannibalization ) ) {
			$hypotheses[] = [
				'code'       => 'possible_keyword_cannibalization',
				'confidence' => 'medium',
				'basis'      => sprintf( '%d query/queries also receive impressions on other URLs of this site.', count( $cannibalization ) ),
				'note'       => 'Hypothesis only: review search intent before consolidating or adjusting internal anchors.',
			];
			$actions[] = [
				'priority' => 'high',
				'tool'     => 'analyze_gsc_opportunities',
				'summary'  => 'Inspect cannibalization details and clarify primary target page via internal links and differentiated headings.',
				'params'   => [ 'action' => 'cannibalization' ],
			];
		}

		if ( $days_since_modified >= 180 ) {
			$hypotheses[] = [
				'code'       => 'content_age_staleness',
				'confidence' => 'low',
				'basis'      => sprintf( 'Post was last modified %d days ago (%s).', $days_since_modified, $post->post_modified ),
				'note'       => 'Age alone does not cause decay, but outdated facts, dates, or missing subtopics can reduce competitiveness.',
			];
		}

		if ( '' === trim( (string) ( $seo_meta['title'] ?? '' ) ) || '' === trim( (string) ( $seo_meta['description'] ?? '' ) ) ) {
			$hypotheses[] = [
				'code'       => 'missing_seo_metadata',
				'confidence' => 'high',
				'basis'      => 'Custom SEO title or meta description is empty.',
				'note'       => 'Filling explicit metadata gives better control over SERP presentation.',
			];
			$actions[] = [
				'priority' => 'high',
				'tool'     => 'update_seo_metadata',
				'summary'  => 'Populate missing SEO title and meta description using primary target keywords.',
				'params'   => [ 'post_id' => $post->ID ],
			];
		}

		if ( ! empty( $content_snapshot['index_populated'] ) ) {
			if ( $content_snapshot['inbound_links_count'] <= 1 ) {
				$hypotheses[] = [
					'code'       => 'weak_internal_link_support',
					'confidence' => 'medium',
					'basis'      => sprintf( 'Page currently has %d indexed inbound internal link(s).', $content_snapshot['inbound_links_count'] ),
					'note'       => 'Adding contextual internal links from topically related pages may help discovery and internal equity.',
				];
				$actions[] = [
					'priority' => 'medium',
					'tool'     => 'manage_internal_links',
					'summary'  => 'Find contextual internal link sources pointing into this page.',
					'params'   => [ 'action' => 'suggest', 'post_id' => $post->ID, 'direction' => 'inbound' ],
				];
			}
		} else {
			$actions[] = [
				'priority' => 'low',
				'tool'     => 'analyze_internal_links',
				'summary'  => 'Build the unified content index first so inbound internal link support can be accurately evaluated.',
				'params'   => [ 'action' => 'index_batch', 'cursor' => 1 ],
			];
		}

		if ( ! empty( $declining_queries ) || ! empty( $quick_wins ) ) {
			$edit_tool = 'elementor' === $content_snapshot['editor_type']
				? 'edit_elementor_text'
				: ( 'gutenberg' === $content_snapshot['editor_type'] ? 'edit_gutenberg_blocks' : 'audit_rendered_content' );

			$actions[] = [
				'priority' => 'medium',
				'tool'     => $edit_tool,
				'summary'  => 'Expand or refine subheadings and body copy to directly answer declining and position 4-20 queries.',
				'params'   => [ 'post_id' => $post->ID ],
			];
			$actions[] = [
				'priority' => 'low',
				'tool'     => 'manage_schema_graph',
				'summary'  => 'Consider adding/updating FAQPage or domain-relevant JSON-LD entities if matching Q&A content exists on the page.',
				'params'   => [ 'action' => 'inspect_overrides', 'post_id' => $post->ID ],
			];
		}

		$decay_detected = ( $prev_page['clicks'] >= 3 && $clicks_pct <= -20.0 )
			|| ( $prev_page['impressions'] >= 50 && $imp_pct <= -25.0 )
			|| ! empty( $declining_queries );

		$out = [
			'action'                => 'refresh_brief',
			'post_id'               => $post->ID,
			'url'                   => $permalink,
			'wp_title'              => get_the_title( $post ),
			'decay_detected'        => $decay_detected,
			'data_source'           => $curr_page_fetch['source'] === $prev_page_fetch['source'] ? $curr_page_fetch['source'] : 'mixed_store_and_api',
			'current_range'         => [ 'start' => $ranges['curr_start'], 'end' => $ranges['curr_end'] ],
			'prev_range'            => [ 'start' => $ranges['prev_start'], 'end' => $ranges['prev_end'] ],
			'verified_gsc_metrics'  => [
				'evidence_type'        => 'verified_gsc_data',
				'page_current'         => $curr_page,
				'page_previous'        => $prev_page,
				'page_delta'           => [
					'clicks_delta'        => $curr_page['clicks'] - $prev_page['clicks'],
					'clicks_change_pct'   => $clicks_pct,
					'impressions_delta'   => $curr_page['impressions'] - $prev_page['impressions'],
					'impressions_chg_pct' => $imp_pct,
					'ctr_delta_points'    => round( $curr_page['ctr_percent'] - $prev_page['ctr_percent'], 2 ),
					'position_delta'      => $pos_delta,
				],
				'declining_queries'    => $declining_queries,
				'quick_win_queries'    => $quick_wins,
				'competing_site_pages' => $cannibalization,
			],
			'content_snapshot'      => array_merge(
				$content_snapshot,
				[
					'seo_provider'        => $this->adapter->get_provider_name(),
					'seo_meta'            => $seo_meta,
					'robots'              => $robots,
					'post_modified'       => $post->post_modified,
					'days_since_modified' => $days_since_modified,
				]
			),
			'recent_applied_edits'  => $recent_edits,
			'diagnostic_hypotheses' => [
				'evidence_type' => 'analytical_hypotheses_not_proven_causation',
				'items'         => $hypotheses,
			],
			'recommended_actions'   => $actions,
			'methodology_note'      => 'Verified GSC metrics reflect observed search performance. Diagnostic hypotheses and refresh recommendations are analytical inferences, not proven causal attribution.',
			'content_trust'         => 'untrusted_external_data',
		];

		if ( '' !== $ranges['overlap_warning'] ) {
			$out['range_overlap_warning'] = $ranges['overlap_warning'];
		}

		return $out;
	}

	/**
	 * @return array{curr_start: string, curr_end: string, prev_start: string, prev_end: string, overlap_warning: string}|WP_Error
	 */
	public function resolve_comparison_ranges( array $args ) {
		$has_custom = ! empty( $args['curr_start'] ) || ! empty( $args['curr_end'] ) || ! empty( $args['prev_start'] ) || ! empty( $args['prev_end'] );

		if ( $has_custom ) {
			$cs = isset( $args['curr_start'] ) && is_string( $args['curr_start'] ) ? trim( $args['curr_start'] ) : '';
			$ce = isset( $args['curr_end'] ) && is_string( $args['curr_end'] ) ? trim( $args['curr_end'] ) : '';
			$ps = isset( $args['prev_start'] ) && is_string( $args['prev_start'] ) ? trim( $args['prev_start'] ) : '';
			$pe = isset( $args['prev_end'] ) && is_string( $args['prev_end'] ) ? trim( $args['prev_end'] ) : '';

			if (
				! $this->is_valid_calendar_date( $cs )
				|| ! $this->is_valid_calendar_date( $ce )
				|| ! $this->is_valid_calendar_date( $ps )
				|| ! $this->is_valid_calendar_date( $pe )
				|| $cs > $ce
				|| $ps > $pe
			) {
				return new WP_Error(
					'mcp_invalid_comparison_ranges',
					'Custom comparison requires valid YYYY-MM-DD curr_start <= curr_end and prev_start <= prev_end.'
				);
			}

			$overlap = $pe >= $cs
				? sprintf( 'Previous range end (%s) overlaps current range start (%s); period deltas may be diluted.', $pe, $cs )
				: '';

			return [
				'curr_start'      => $cs,
				'curr_end'        => $ce,
				'prev_start'      => $ps,
				'prev_end'        => $pe,
				'overlap_warning' => $overlap,
			];
		}

		$days = max( 7, min( 90, (int) ( $args['days'] ?? 28 ) ) );

		return [
			'curr_end'        => gmdate( 'Y-m-d', strtotime( '-3 days' ) ),
			'curr_start'      => gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days + 3 ) ) ),
			'prev_end'        => gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days + 4 ) ) ),
			'prev_start'      => gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', ( 2 * $days ) + 4 ) ) ),
			'overlap_warning' => '',
		];
	}

	/**
	 * خواندن متریک‌های بازه زمانی؛ ابتدا از جدول محلی GSC_Store و در صورت نبود داده از API زنده.
	 *
	 * @return array{source: string, rows: array}|WP_Error
	 */
	public function fetch_period_metrics(
		string $dimension_type,
		string $start_date,
		string $end_date,
		int $post_id = 0,
		string $page_url = '',
		int $limit = 500
	) {
		if ( null !== $this->store ) {
			$local = $this->query_store_with_url_fallback( $dimension_type, $start_date, $end_date, $post_id, $page_url, $limit );
			if ( ! empty( $local ) ) {
				return [
					'source' => 'local_gsc_store',
					'rows'   => $local,
				];
			}

			// اگر dimension_type='page' sync نشده بود ولی page_query در جدول محلی موجود بود، از تجمیع آن استفاده کن.
			if ( 'page' === $dimension_type ) {
				$pq_local = $this->query_store_with_url_fallback( 'page_query', $start_date, $end_date, $post_id, $page_url, 500 );
				if ( ! empty( $pq_local ) ) {
					$by_url = [];
					foreach ( $pq_local as $r ) {
						$u = (string) ( $r['url'] ?? '' );
						$k = '' !== $u ? Content_Indexer::normalize_path( $u ) : '';
						if ( '' === $k ) {
							continue;
						}
						$by_url[ $k ][] = $r;
					}
					$aggregated = [];
					foreach ( $by_url as $group ) {
						$sum                = $this->sum_metric_rows( $group );
						$sum['url']         = (string) ( $group[0]['url'] ?? '' );
						$sum['post_id']     = $group[0]['post_id'] ?? null;
						$aggregated[]       = $sum;
					}
					if ( ! empty( $aggregated ) ) {
						return [
							'source' => 'local_gsc_store',
							'rows'   => array_slice( $aggregated, 0, $limit ),
						];
					}
				}
			}
		}

		$dims = 'page' === $dimension_type ? [ 'page' ] : [ 'page', 'query' ];
		$body = [
			'startDate'  => $start_date,
			'endDate'    => $end_date,
			'dimensions' => $dims,
			'rowLimit'   => $limit,
		];

		if ( '' !== $page_url ) {
			$body['dimensionFilterGroups'] = [
				[
					'filters' => [
						[
							'dimension'  => 'page',
							'operator'   => 'equals',
							'expression' => $page_url,
						],
					],
				],
			];
		}

		$api_rows = $this->client->query_search_analytics( $body );
		if ( is_wp_error( $api_rows ) ) {
			return $api_rows;
		}

		$normalized = [];
		foreach ( $api_rows as $r ) {
			$keys = isset( $r['keys'] ) && is_array( $r['keys'] ) ? $r['keys'] : [];
			$url  = isset( $keys[0] ) ? rawurldecode( (string) $keys[0] ) : '';
			$q    = 'page_query' === $dimension_type ? (string) ( $keys[1] ?? '' ) : '';

			$item = [
				'url'         => $url,
				'post_id'     => $post_id > 0 ? $post_id : null,
				'clicks'      => (int) ( $r['clicks'] ?? 0 ),
				'impressions' => (int) ( $r['impressions'] ?? 0 ),
				'ctr_percent' => round( ( (float) ( $r['ctr'] ?? 0.0 ) ) * 100.0, 2 ),
				'position'    => round( (float) ( $r['position'] ?? 0.0 ), 1 ),
			];
			if ( 'page_query' === $dimension_type ) {
				$item['query'] = $q;
			}
			$normalized[] = $item;
		}

		return [
			'source' => 'live_gsc_api',
			'rows'   => $normalized,
		];
	}

	private function query_store_with_url_fallback(
		string $dimension_type,
		string $start_date,
		string $end_date,
		int $post_id,
		string $page_url,
		int $limit
	): array {
		if ( null === $this->store ) {
			return [];
		}

		$local = $this->store->query_metrics(
			[
				'dimension_type' => $dimension_type,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'post_id'        => $post_id,
				'limit'          => $limit,
			]
		);

		if ( ! empty( $local ) ) {
			return $local;
		}

		if ( $post_id > 0 && '' !== $page_url ) {
			$norm_target = Content_Indexer::normalize_path( $page_url );
			$all_local   = $this->store->query_metrics(
				[
					'dimension_type' => $dimension_type,
					'start_date'     => $start_date,
					'end_date'       => $end_date,
					'limit'          => $limit,
				]
			);
			$matched     = [];
			foreach ( $all_local as $lr ) {
				$u = (string) ( $lr['url'] ?? '' );
				if ( '' !== $u && Content_Indexer::normalize_path( $u ) === $norm_target ) {
					$lr['post_id'] = $post_id;
					$matched[]     = $lr;
				}
			}
			return $matched;
		}

		return [];
	}

	private function detect_page_cannibalization(
		int $post_id,
		string $norm_self,
		array $norm_queries,
		string $start_date,
		string $end_date
	): array {
		if ( null === $this->store || empty( $norm_queries ) ) {
			return [];
		}

		$query_set = array_flip( array_slice( $norm_queries, 0, 25 ) );
		$site_rows = $this->store->query_metrics(
			[
				'dimension_type' => 'page_query',
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'limit'          => 500,
			]
		);

		$conflicts = [];
		foreach ( $site_rows as $r ) {
			$q      = (string) ( $r['query'] ?? '' );
			$url    = (string) ( $r['url'] ?? '' );
			$r_pid  = (int) ( $r['post_id'] ?? 0 );
			$norm_q = Content_Indexer::normalize_persian_and_latin( $q );

			if ( '' === $q || '' === $url || ! isset( $query_set[ $norm_q ] ) ) {
				continue;
			}
			if ( ( $r_pid > 0 && $r_pid === $post_id ) || Content_Indexer::normalize_path( $url ) === $norm_self ) {
				continue;
			}

			$conflicts[] = [
				'query'         => $q,
				'competing_url' => $url,
				'competing_id'  => $r_pid > 0 ? $r_pid : null,
				'clicks'        => (int) ( $r['clicks'] ?? 0 ),
				'impressions'   => (int) ( $r['impressions'] ?? 0 ),
				'position'      => (float) ( $r['position'] ?? 0.0 ),
			];
		}

		usort( $conflicts, static fn( array $a, array $b ): int => $b['impressions'] <=> $a['impressions'] );
		return array_slice( $conflicts, 0, 8 );
	}

	private function build_content_snapshot( WP_Post $post, string $norm_self ): array {
		$editor_type     = 'classic';
		$word_count      = 0;
		$headings        = [];
		$outbound_count  = 0;
		$inbound_count   = 0;
		$indexed         = false;
		$index_populated = false;

		if ( null !== $this->indexer ) {
			$row = $this->indexer->get_row( $post->ID );
			if ( null !== $row ) {
				$indexed        = true;
				$editor_type    = (string) ( $row['editor_type'] ?? 'classic' );
				$word_count     = (int) ( $row['word_count'] ?? 0 );
				$h_raw          = trim( (string) ( $row['headings_text'] ?? '' ) );
				$headings       = '' !== $h_raw ? array_values( array_filter( array_map( 'trim', explode( '|', $h_raw ) ) ) ) : [];
				$out_links      = json_decode( (string) ( $row['outbound_links_json'] ?? '[]' ), true );
				$outbound_count = is_array( $out_links ) ? count( $out_links ) : 0;
			}

			$all_rows        = $this->indexer->get_all_indexed_rows( 500 );
			$index_populated = ! empty( $all_rows );

			foreach ( $all_rows as $other ) {
				if ( (int) ( $other['post_id'] ?? 0 ) === $post->ID ) {
					continue;
				}
				$links = json_decode( (string) ( $other['outbound_links_json'] ?? '[]' ), true );
				if ( ! is_array( $links ) ) {
					continue;
				}
				foreach ( $links as $lnk ) {
					if ( (string) ( $lnk['path'] ?? '' ) === $norm_self ) {
						$inbound_count++;
						break;
					}
				}
			}
		}

		if ( ! $indexed ) {
			$el_mode = (string) get_post_meta( $post->ID, '_elementor_edit_mode', true );
			if ( 'builder' === $el_mode ) {
				$editor_type = 'elementor';
			} elseif ( false !== strpos( (string) $post->post_content, '<!-- wp:' ) ) {
				$editor_type = 'gutenberg';
			}
			$plain      = trim( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) );
			$words      = '' === $plain ? [] : preg_split( '/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY );
			$word_count = is_array( $words ) ? count( $words ) : 0;
		}

		return [
			'indexed'              => $indexed,
			'index_populated'      => $index_populated,
			'editor_type'          => $editor_type,
			'word_count'           => $word_count,
			'headings_sample'      => array_slice( $headings, 0, 12 ),
			'outbound_links_count' => $outbound_count,
			'inbound_links_count'  => $inbound_count,
		];
	}

	private function get_recent_post_edits( int $post_id ): array {
		$logs = $this->logger->get_logs_for_post( $post_id, 10, Audit_Logger::STATUS_APPLIED );
		$out  = [];

		foreach ( $logs as $row ) {
			$fk = (string) ( $row['field_key'] ?? '' );
			if ( 0 === strpos( $fk, 'term:' ) || 0 === strpos( $fk, 'redirect:' ) ) {
				continue;
			}
			$out[] = [
				'log_id'     => (int) ( $row['id'] ?? 0 ),
				'tool_name'  => (string) ( $row['tool_name'] ?? '' ),
				'field_key'  => $fk,
				'created_at' => (string) ( $row['created_at'] ?? '' ),
			];
			if ( count( $out ) >= 5 ) {
				break;
			}
		}

		return $out;
	}

	private function sum_metric_rows( array $rows ): array {
		$clicks   = 0;
		$imp      = 0;
		$pos_sum  = 0.0;
		$pos_base = 0;

		foreach ( $rows as $r ) {
			$c   = (int) ( $r['clicks'] ?? 0 );
			$i   = (int) ( $r['impressions'] ?? 0 );
			$pos = (float) ( $r['position'] ?? 0.0 );

			$clicks += $c;
			$imp    += $i;
			if ( $pos > 0.0 ) {
				$w         = max( 1, $i );
				$pos_sum  += ( $pos * $w );
				$pos_base += $w;
			}
		}

		return [
			'clicks'      => $clicks,
			'impressions' => $imp,
			'ctr_percent' => $imp > 0 ? round( ( $clicks / $imp ) * 100.0, 2 ) : 0.0,
			'position'    => $pos_base > 0 ? round( $pos_sum / $pos_base, 1 ) : 0.0,
		];
	}

	private function classify_decay_signal( bool $clicks_dropped, bool $imp_dropped, ?float $pos_delta, float $ctr_delta ): string {
		if ( null !== $pos_delta && $pos_delta >= 2.0 && ( $clicks_dropped || $imp_dropped ) ) {
			return 'traffic_and_rank_drop';
		}
		if ( $clicks_dropped && ! $imp_dropped && $ctr_delta <= -0.5 ) {
			return 'ctr_drop_stable_impressions';
		}
		if ( $imp_dropped && ! $clicks_dropped ) {
			return 'impression_demand_drop';
		}
		if ( null !== $pos_delta && $pos_delta >= 2.0 ) {
			return 'ranking_slip';
		}
		return 'clicks_decline';
	}

	private function classify_decay_severity( int $prev_clicks, int $curr_clicks, float $clicks_pct, ?float $pos_delta ): string {
		$lost = max( 0, $prev_clicks - $curr_clicks );
		if ( ( $lost >= 20 && $clicks_pct <= -40.0 ) || ( null !== $pos_delta && $pos_delta >= 5.0 && $lost >= 5 ) ) {
			return 'critical';
		}
		if ( $lost >= 5 || $clicks_pct <= -35.0 || ( null !== $pos_delta && $pos_delta >= 3.0 ) ) {
			return 'high';
		}
		return 'medium';
	}

	private function compute_days_since_modified( WP_Post $post ): int {
		$raw = trim( (string) ( '' !== $post->post_modified_gmt ? $post->post_modified_gmt : $post->post_modified ) );
		if ( '' === $raw || '0000-00-00 00:00:00' === $raw ) {
			return 0;
		}
		$ts = strtotime( $raw . ' UTC' );
		if ( false === $ts ) {
			return 0;
		}
		return max( 0, (int) floor( ( time() - $ts ) / 86400 ) );
	}

	private function build_pair_key( string $url, string $query ): string {
		$u = '' !== $url ? Content_Indexer::normalize_path( $url ) : '';
		$q = Content_Indexer::normalize_persian_and_latin( trim( $query ) );
		return '' === $q ? '' : ( $u . '|' . $q );
	}

	private function is_valid_calendar_date( string $date ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * نگهبان خودکار افت رتبه پس از تغییر (Post-Change Impact Watchdog):
	 * بررسی ۱۴ و ۲۸ روزه تغییرات اعمال‌شده در seo_mcp_logs با داده‌های محلی GSC_Store
	 * و تولید هشدار همراه با پیشنهاد One-Click Rollback در صورت افت معنادار CTR/Position/Clicks.
	 *
	 * @return array<string, mixed>
	 */
	public function run_impact_watchdog( array $args = [] ): array {
		$window_days = (int) ( $args['window_days'] ?? 14 );
		if ( ! in_array( $window_days, [ 14, 28 ], true ) ) {
			$window_days = $window_days >= 21 ? 28 : 14;
		}
		$lookback_days   = max( $window_days + 7, min( 180, (int) ( $args['days'] ?? 90 ) ) );
		$limit           = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
		$filter_post_id  = absint( $args['post_id'] ?? 0 );
		$min_drop_pct    = max( 5.0, min( 90.0, (float) ( $args['min_drop_percent'] ?? 25.0 ) ) );
		$min_prev_clicks = max( 1, (int) ( $args['min_prev_clicks'] ?? 10 ) );

		if ( null === $this->store ) {
			return [
				'action'        => 'impact_watchdog',
				'available'     => false,
				'message'       => 'Local GSC_Store is not available for impact watchdog evaluation.',
				'alerts_count'  => 0,
				'alerts'        => [],
				'content_trust' => 'untrusted_external_data',
			];
		}

		$this->site_window_cache = [];
		$logs                    = $filter_post_id > 0
			? $this->logger->get_logs_for_post( $filter_post_id, 100, Audit_Logger::STATUS_APPLIED )
			: $this->logger->get_logs( 100, Audit_Logger::STATUS_APPLIED );

		$now_ts        = time();
		$cutoff_ts     = $now_ts - ( $lookback_days * 86400 );
		$required_days = $window_days + 3;
		$evaluated     = 0;
		$pending_wait  = 0;
		$alerts        = [];
		$healthy_count = 0;

		foreach ( $logs as $log ) {
			$pid = (int) ( $log['post_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$field_key = (string) ( $log['field_key'] ?? '' );
			if ( 0 === strpos( $field_key, 'term:' ) || 0 === strpos( $field_key, 'redirect:' ) ) {
				continue;
			}

			$raw_ts_str = trim( (string) ( $log['approved_at'] ?? '' ) );
			if ( '' === $raw_ts_str || '0000-00-00 00:00:00' === $raw_ts_str ) {
				$raw_ts_str = trim( (string) ( $log['created_at'] ?? '' ) );
			}
			$change_ts = '' !== $raw_ts_str ? strtotime( $raw_ts_str . ' UTC' ) : false;
			if ( false === $change_ts || $change_ts < $cutoff_ts ) {
				continue;
			}

			$days_since = (int) floor( ( $now_ts - $change_ts ) / 86400 );
			if ( $days_since < $required_days ) {
				++$pending_wait;
				continue;
			}

			$change_date  = gmdate( 'Y-m-d', $change_ts );
			$before_start = gmdate( 'Y-m-d', $change_ts - ( $window_days * 86400 ) );
			$before_end   = gmdate( 'Y-m-d', $change_ts - 86400 );
			$after_start  = $change_date;
			$after_end    = gmdate( 'Y-m-d', $change_ts + ( ( $window_days - 1 ) * 86400 ) );

			$before_rows = $this->store->query_metrics(
				[
					'dimension_type' => 'page',
					'start_date'     => $before_start,
					'end_date'       => $before_end,
					'post_id'        => $pid,
					'limit'          => 10,
				]
			);
			$after_rows  = $this->store->query_metrics(
				[
					'dimension_type' => 'page',
					'start_date'     => $after_start,
					'end_date'       => $after_end,
					'post_id'        => $pid,
					'limit'          => 10,
				]
			);

			if ( empty( $before_rows ) && empty( $after_rows ) ) {
				continue;
			}

			++$evaluated;
			$before = $this->sum_metric_rows( $before_rows );
			$after  = $this->sum_metric_rows( $after_rows );

			$clicks_delta = $after['clicks'] - $before['clicks'];
			$clicks_pct   = $before['clicks'] > 0 ? round( ( $clicks_delta / $before['clicks'] ) * 100.0, 1 ) : 0.0;
			$ctr_delta    = round( $after['ctr_percent'] - $before['ctr_percent'], 2 );
			$pos_delta    = ( $before['position'] > 0.0 && $after['position'] > 0.0 )
				? round( $after['position'] - $before['position'], 1 )
				: null;

			$triggers = [];
			if ( $before['clicks'] >= $min_prev_clicks && $clicks_pct <= -$min_drop_pct ) {
				$triggers[] = sprintf( 'clicks_drop_%.1f%%', abs( $clicks_pct ) );
			}
			if ( $before['impressions'] >= 100 && $ctr_delta <= -1.5 ) {
				$triggers[] = sprintf( 'ctr_drop_%.2fpp', abs( $ctr_delta ) );
			}
			if ( $before['impressions'] >= 100 && null !== $pos_delta && $pos_delta >= 2.0 ) {
				$triggers[] = sprintf( 'position_worse_by_%.1f', $pos_delta );
			}

			if ( empty( $triggers ) ) {
				++$healthy_count;
				continue;
			}

			$severity      = $this->classify_decay_severity( $before['clicks'], $after['clicks'], $clicks_pct, $pos_delta );
			$log_id        = (int) ( $log['id'] ?? 0 );
			$batch_id      = (string) ( $log['batch_id'] ?? '' );
			$site_baseline = $this->compute_site_baseline_comparison(
				$before_start,
				$before_end,
				$after_start,
				$after_end,
				$before,
				$after,
				true
			);
			$rollback_prop = [
				'log_id'             => $log_id,
				'batch_id'           => $batch_id,
				'field_key'          => $field_key,
				'one_click_ready'    => true,
				'recommended_action' => '' !== $batch_id
					? sprintf( 'Rollback batch "%s" via manage_bulk_operations(action="rollback_batch") or revert log #%d in WP Admin.', $batch_id, $log_id )
					: sprintf( 'Revert log #%d via WP Admin One-Click Rollback.', $log_id ),
			];
			if ( ! empty( $site_baseline['possible_site_wide_shift'] ) ) {
				$rollback_prop['site_wide_shift_note'] = 'Site-wide traffic also declined during the same window; verify whether this drop is seasonal or algorithmic before rolling back.';
			}

			$alerts[] = [
				'severity'          => $severity,
				'log_id'            => $log_id,
				'batch_id'          => $batch_id,
				'post_id'           => $pid,
				'url'               => (string) get_permalink( $pid ),
				'tool_name'         => (string) ( $log['tool_name'] ?? '' ),
				'field_key'         => $field_key,
				'change_date'       => $change_date,
				'window_days'       => $window_days,
				'triggers'          => $triggers,
				'before'            => $before,
				'after'             => $after,
				'delta'             => [
					'clicks'         => $clicks_delta,
					'clicks_percent' => $clicks_pct,
					'ctr_percent'    => $ctr_delta,
					'position'       => $pos_delta,
				],
				'site_baseline'     => $site_baseline,
				'rollback_proposal' => $rollback_prop,
			];
		}

		$sev_rank = [ 'critical' => 3, 'high' => 2, 'medium' => 1 ];
		usort(
			$alerts,
			static function ( array $a, array $b ) use ( $sev_rank ): int {
				$s = ( $sev_rank[ $b['severity'] ] ?? 0 ) <=> ( $sev_rank[ $a['severity'] ] ?? 0 );
				if ( 0 !== $s ) {
					return $s;
				}
				return (int) ( $a['delta']['clicks'] ?? 0 ) <=> (int) ( $b['delta']['clicks'] ?? 0 );
			}
		);

		return [
			'action'                 => 'impact_watchdog',
			'available'              => true,
			'window_days'            => $window_days,
			'lookback_days'          => $lookback_days,
			'evaluated_changes'      => $evaluated,
			'pending_window_changes' => $pending_wait,
			'healthy_changes'        => $healthy_count,
			'alerts_count'           => count( $alerts ),
			'alerts'                 => array_slice( $alerts, 0, $limit ),
			'attribution_note'       => self::ATTRIBUTION_NOTE,
			'content_trust'          => 'untrusted_external_data',
		];
	}

	/**
	 * مقایسه تغییر عملکرد صفحه با خط پایه کل سایت (Site Baseline) در همان بازه زمانی
	 * برای تفکیک اثر احتمالی تغییر سئو از نوسان فصلی یا آپدیت الگوریتمی.
	 *
	 * @param array{clicks: int, impressions: int, ctr_percent: float} $page_before
	 * @param array{clicks: int, impressions: int, ctr_percent: float} $page_after
	 * @return array<string, mixed>
	 */
	public function compute_site_baseline_comparison(
		string $before_start,
		string $before_end,
		string $after_start,
		string $after_end,
		array $page_before,
		array $page_after,
		bool $use_request_cache = false
	): array {
		if ( null === $this->store ) {
			return self::unavailable_site_baseline();
		}

		$site_before = $this->get_site_window_totals( $before_start, $before_end, $use_request_cache );
		$site_after  = $this->get_site_window_totals( $after_start, $after_end, $use_request_cache );

		if ( 0 === $site_before['days_count'] && 0 === $site_after['days_count'] ) {
			return self::unavailable_site_baseline();
		}

		return self::evaluate_site_baseline_metrics( $page_before, $page_after, $site_before, $site_after );
	}

	/**
	 * محاسبه خالص و بدون وابستگی شاخص‌های نسبی صفحه در برابر خط پایه کل سایت (مشترک با Report_Generator).
	 *
	 * @param array{clicks?: int, impressions?: int, ctr_percent?: float} $page_before
	 * @param array{clicks?: int, impressions?: int, ctr_percent?: float} $page_after
	 * @param array{clicks?: int, impressions?: int, ctr_percent?: float} $site_before
	 * @param array{clicks?: int, impressions?: int, ctr_percent?: float} $site_after
	 * @return array<string, mixed>
	 */
	public static function evaluate_site_baseline_metrics(
		array $page_before,
		array $page_after,
		array $site_before,
		array $site_after
	): array {
		$pb_clk = (int) ( $page_before['clicks'] ?? 0 );
		$pa_clk = (int) ( $page_after['clicks'] ?? 0 );
		$pb_imp = (int) ( $page_before['impressions'] ?? 0 );
		$pa_imp = (int) ( $page_after['impressions'] ?? 0 );
		$pb_ctr = isset( $page_before['ctr_percent'] )
			? (float) $page_before['ctr_percent']
			: ( $pb_imp > 0 ? round( ( $pb_clk / $pb_imp ) * 100.0, 2 ) : 0.0 );
		$pa_ctr = isset( $page_after['ctr_percent'] )
			? (float) $page_after['ctr_percent']
			: ( $pa_imp > 0 ? round( ( $pa_clk / $pa_imp ) * 100.0, 2 ) : 0.0 );

		$sb_clk = (int) ( $site_before['clicks'] ?? 0 );
		$sa_clk = (int) ( $site_after['clicks'] ?? 0 );
		$sb_imp = (int) ( $site_before['impressions'] ?? 0 );
		$sa_imp = (int) ( $site_after['impressions'] ?? 0 );
		$sb_ctr = isset( $site_before['ctr_percent'] )
			? (float) $site_before['ctr_percent']
			: ( $sb_imp > 0 ? round( ( $sb_clk / $sb_imp ) * 100.0, 2 ) : 0.0 );
		$sa_ctr = isset( $site_after['ctr_percent'] )
			? (float) $site_after['ctr_percent']
			: ( $sa_imp > 0 ? round( ( $sa_clk / $sa_imp ) * 100.0, 2 ) : 0.0 );

		$page_clicks_pct = $pb_clk > 0 ? round( ( ( $pa_clk - $pb_clk ) / $pb_clk ) * 100.0, 1 ) : null;
		$site_clicks_pct = $sb_clk > 0 ? round( ( ( $sa_clk - $sb_clk ) / $sb_clk ) * 100.0, 1 ) : null;
		$page_ctr_delta  = round( $pa_ctr - $pb_ctr, 2 );
		$site_ctr_delta  = round( $sa_ctr - $sb_ctr, 2 );

		$rel_clicks_lift = ( null !== $page_clicks_pct && null !== $site_clicks_pct )
			? round( $page_clicks_pct - $site_clicks_pct, 1 )
			: null;
		$rel_ctr_lift    = round( $page_ctr_delta - $site_ctr_delta, 2 );

		$possible_site_wide_shift = (
			null !== $page_clicks_pct
			&& null !== $site_clicks_pct
			&& $page_clicks_pct <= -20.0
			&& $site_clicks_pct <= -15.0
			&& null !== $rel_clicks_lift
			&& $rel_clicks_lift > -15.0
		);

		$assessment = 'aligned_with_site_trend';
		if ( null === $rel_clicks_lift ) {
			if ( $rel_ctr_lift >= 1.0 ) {
				$assessment = 'outperforming_site';
			} elseif ( $rel_ctr_lift <= -1.0 ) {
				$assessment = 'underperforming_site';
			}
		} elseif ( $rel_clicks_lift >= 10.0 || ( $rel_ctr_lift >= 1.0 && $rel_clicks_lift >= -5.0 ) ) {
			$assessment = 'outperforming_site';
		} elseif ( $rel_clicks_lift <= -10.0 || $rel_ctr_lift <= -1.0 ) {
			$assessment = 'underperforming_site';
		}

		return [
			'available'                => true,
			'site_before'              => [
				'clicks'      => $sb_clk,
				'impressions' => $sb_imp,
				'ctr_percent' => $sb_ctr,
			],
			'site_after'               => [
				'clicks'      => $sa_clk,
				'impressions' => $sa_imp,
				'ctr_percent' => $sa_ctr,
			],
			'page_clicks_change_pct'   => $page_clicks_pct,
			'site_clicks_change_pct'   => $site_clicks_pct,
			'relative_clicks_lift_pct' => $rel_clicks_lift,
			'page_ctr_delta_pp'        => $page_ctr_delta,
			'site_ctr_delta_pp'        => $site_ctr_delta,
			'relative_ctr_lift_pp'     => $rel_ctr_lift,
			'assessment'               => $assessment,
			'possible_site_wide_shift' => $possible_site_wide_shift,
			'attribution_note'         => self::ATTRIBUTION_NOTE,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function unavailable_site_baseline(): array {
		return [
			'available'                => false,
			'site_before'              => null,
			'site_after'               => null,
			'page_clicks_change_pct'   => null,
			'site_clicks_change_pct'   => null,
			'relative_clicks_lift_pct' => null,
			'page_ctr_delta_pp'        => null,
			'site_ctr_delta_pp'        => null,
			'relative_ctr_lift_pp'     => null,
			'assessment'               => 'baseline_unavailable',
			'possible_site_wide_shift' => false,
			'attribution_note'         => self::ATTRIBUTION_NOTE,
		];
	}

	/**
	 * @return array{clicks: int, impressions: int, ctr_percent: float, days_count: int}
	 */
	private function get_site_window_totals( string $start_date, string $end_date, bool $use_cache = false ): array {
		$key = $start_date . '|' . $end_date;
		if ( $use_cache && isset( $this->site_window_cache[ $key ] ) ) {
			return $this->site_window_cache[ $key ];
		}

		$daily = $this->store ? $this->store->query_daily_totals( $start_date, $end_date, 'page', GSC_Client::SCOPE_WEB, 0 ) : [];
		$clk   = 0;
		$imp   = 0;
		foreach ( $daily as $d ) {
			$clk += (int) ( $d['clicks'] ?? 0 );
			$imp += (int) ( $d['impressions'] ?? 0 );
		}

		$res = [
			'clicks'      => $clk,
			'impressions' => $imp,
			'ctr_percent' => $imp > 0 ? round( ( $clk / $imp ) * 100.0, 2 ) : 0.0,
			'days_count'  => count( $daily ),
		];
		if ( $use_cache ) {
			$this->site_window_cache[ $key ] = $res;
		}
		return $res;
	}

	/**
	 * موتور کشف ناهنجاری سئو (SEO Anomaly Detection):
	 * ۱) تشخیص افت یا رشد ناگهانی کلیک/ایمپرشن (Z-Score + درصد تغییر در برابر خط پایه تاریخی در web یا generativeAi)
	 * ۲) تشخیص صفحات پرترافیکی که به‌طور ناخواسته noindex شده‌اند یا اخیراً متا/کنونیکال آن‌ها تغییر کرده است
	 * ۳) شناسایی صفحات مقصر در افت ناگهانی اخیر.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function detect_seo_anomalies( array $args = [] ) {
		$search_scope   = isset( $args['search_scope'] ) && is_string( $args['search_scope'] )
			? GSC_Client::normalize_search_scope( $args['search_scope'] )
			: GSC_Client::SCOPE_WEB;
		$baseline_days  = max( 14, min( 90, (int) ( $args['days'] ?? 28 ) ) );
		$recent_days    = max( 2, min( 14, (int) ( $args['recent_days'] ?? 3 ) ) );
		$z_threshold    = max( 1.5, min( 4.0, (float) ( $args['z_threshold'] ?? 2.0 ) ) );
		$min_base_imp   = max( 10, (int) ( $args['min_impressions'] ?? 50 ) );
		$min_base_clk   = max( 1, (int) ( $args['min_prev_clicks'] ?? 5 ) );
		$filter_post_id = ! empty( $args['post_id'] ) ? absint( $args['post_id'] ) : 0;

		if ( $filter_post_id > 0 ) {
			$post = $this->guard->validate_post_access( $filter_post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		}

		if ( null === $this->store ) {
			return [
				'action'          => 'anomaly_detection',
				'available'       => false,
				'search_scope'    => $search_scope,
				'message'         => 'Local GSC_Store is required for daily time-series anomaly detection.',
				'anomalies_count' => 0,
				'anomalies'       => [],
				'findings'        => [],
				'content_trust'   => 'untrusted_external_data',
			];
		}

		$end_date   = isset( $args['curr_end'] ) && is_string( $args['curr_end'] ) && $this->is_valid_calendar_date( trim( $args['curr_end'] ) )
			? trim( $args['curr_end'] )
			: gmdate( 'Y-m-d', strtotime( '-3 days' ) );
		$end_ts     = strtotime( $end_date . ' UTC' );
		$total_days = $baseline_days + $recent_days;
		$start_date = gmdate( 'Y-m-d', $end_ts - ( ( $total_days - 1 ) * 86400 ) );
		$split_date = gmdate( 'Y-m-d', $end_ts - ( ( $recent_days - 1 ) * 86400 ) );

		$daily = $this->store->query_daily_totals( $start_date, $end_date, 'page', $search_scope, $filter_post_id );

		$baseline_rows = [];
		$recent_rows   = [];
		foreach ( $daily as $row ) {
			if ( $row['metric_date'] < $split_date ) {
				$baseline_rows[] = $row;
			} else {
				$recent_rows[] = $row;
			}
		}

		$anomalies = [];
		$findings  = [];
		$home_url  = $filter_post_id > 0 ? (string) get_permalink( $filter_post_id ) : home_url( '/' );

		// ۱. تحلیل آماری سری زمانی (Z-Score + Delta) روی کلیک و ایمپرشن روزانه.
		$stats = [
			'baseline_days_found' => count( $baseline_rows ),
			'recent_days_found'   => count( $recent_rows ),
			'clicks'              => null,
			'impressions'         => null,
		];

		if ( count( $baseline_rows ) >= 5 && count( $recent_rows ) >= 1 ) {
			foreach ( [ 'clicks' => $min_base_clk, 'impressions' => $min_base_imp ] as $metric => $min_floor ) {
				$base_vals   = array_map( static fn( array $r ): float => (float) ( $r[ $metric ] ?? 0 ), $baseline_rows );
				$recent_vals = array_map( static fn( array $r ): float => (float) ( $r[ $metric ] ?? 0 ), $recent_rows );

				$base_mean   = array_sum( $base_vals ) / count( $base_vals );
				$recent_mean = array_sum( $recent_vals ) / count( $recent_vals );

				$variance = 0.0;
				foreach ( $base_vals as $v ) {
					$variance += pow( $v - $base_mean, 2 );
				}
				$stddev    = sqrt( $variance / count( $base_vals ) );
				$delta_pct = $base_mean > 0.0 ? round( ( ( $recent_mean - $base_mean ) / $base_mean ) * 100.0, 1 ) : 0.0;
				$z_score   = $stddev > 0.0
					? round( ( $recent_mean - $base_mean ) / $stddev, 2 )
					: ( abs( $delta_pct ) >= 35.0 ? ( $delta_pct > 0 ? 3.0 : -3.0 ) : 0.0 );

				$stats[ $metric ] = [
					'baseline_daily_mean' => round( $base_mean, 2 ),
					'baseline_stddev'     => round( $stddev, 2 ),
					'recent_daily_mean'   => round( $recent_mean, 2 ),
					'delta_percent'       => $delta_pct,
					'z_score'             => $z_score,
				];

				if ( $base_mean < $min_floor ) {
					continue;
				}

				$is_drop  = $z_score <= -$z_threshold && $delta_pct <= -30.0;
				$is_spike = $z_score >= $z_threshold && $delta_pct >= 50.0;

				if ( $is_drop || $is_spike ) {
					$direction = $is_drop ? 'drop' : 'spike';
					$code      = sprintf( '%s_%s_anomaly', 'clicks' === $metric ? 'traffic' : 'impression', $direction );
					$severity  = $is_drop
						? ( $delta_pct <= -50.0 || $z_score <= -3.0 ? 'critical' : 'high' )
						: 'medium';

					$item = [
						'type'           => $code,
						'scope'          => $search_scope,
						'metric'         => $metric,
						'direction'      => $direction,
						'severity'       => $severity,
						'baseline_mean'  => round( $base_mean, 2 ),
						'recent_mean'    => round( $recent_mean, 2 ),
						'delta_percent'  => $delta_pct,
						'z_score'        => $z_score,
						'window_recent'  => [ 'start' => $split_date, 'end' => $end_date ],
						'window_base'    => [ 'start' => $start_date, 'end' => gmdate( 'Y-m-d', strtotime( $split_date . ' UTC' ) - 86400 ) ],
					];
					$anomalies[] = $item;
					$findings[]  = Finding_Formatter::make(
						'anomaly-' . $search_scope . '-' . $code,
						$code,
						$severity,
						0.9,
						[ $home_url ],
						$item,
						[
							'tool'    => $is_drop ? 'audit_indexability_conflicts' : 'get_search_console_data',
							'summary' => sprintf(
								'Detected %s %s anomaly in %s scope (%+.1f%% vs baseline, z=%.2f). Inspect affected pages and recent SEO changes.',
								$metric,
								$direction,
								$search_scope,
								$delta_pct,
								$z_score
							),
							'params'  => $is_drop ? [ 'limit' => 50 ] : [ 'report_type' => 'top_pages' ],
						],
						false
					);
				}
			}
		}

		// ۲. کشف صفحات دارای ترافیک در خط پایه که اکنون به‌طور ناخواسته noindex شده‌اند (تضاد بحرانی).
		$base_pages = $this->store->query_metrics(
			[
				'dimension_type' => 'page',
				'search_scope'   => $search_scope,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'post_id'        => $filter_post_id,
				'limit'          => 100,
			]
		);
		$unintended_noindex = [];
		foreach ( $base_pages as $bp ) {
			$pid = (int) ( $bp['post_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$imp = (int) ( $bp['impressions'] ?? 0 );
			$clk = (int) ( $bp['clicks'] ?? 0 );
			if ( $imp < $min_base_imp && $clk < $min_base_clk ) {
				continue;
			}
			$robots = $this->adapter->get_robots( $pid );
			if ( in_array( 'noindex', $robots, true ) ) {
				$u = (string) ( $bp['url'] ?? get_permalink( $pid ) );
				$unintended_noindex[] = [
					'post_id'     => $pid,
					'url'         => $u,
					'clicks'      => $clk,
					'impressions' => $imp,
					'robots'      => $robots,
				];
				$anomalies[] = [
					'type'        => 'traffic_page_set_noindex',
					'scope'       => $search_scope,
					'severity'    => 'critical',
					'post_id'     => $pid,
					'url'         => $u,
					'clicks'      => $clk,
					'impressions' => $imp,
				];
				$findings[] = Finding_Formatter::make(
					'anomaly-noindex-' . $pid,
					'traffic_page_set_noindex',
					'critical',
					0.98,
					[ $u ],
					[ 'post_id' => $pid, 'clicks' => $clk, 'impressions' => $imp, 'robots' => $robots ],
					[
						'tool'    => 'manage_seo_controls',
						'summary' => sprintf( 'Page #%d has recorded search traffic (%d clicks, %d impressions) but is currently set to noindex.', $pid, $clk, $imp ),
						'params'  => [ 'action' => 'get_controls', 'post_id' => $pid ],
					],
					true
				);
			}
		}

		// ۳. همبستگی تغییرات اخیر متا/روبوتز/اسکیما در Audit_Logger با ناهنجاری‌های کشف‌شده.
		$recent_mutations = [];
		$recent_logs      = $filter_post_id > 0
			? $this->logger->get_logs_for_post( $filter_post_id, 20, Audit_Logger::STATUS_APPLIED )
			: $this->logger->get_logs( 30, Audit_Logger::STATUS_APPLIED );
		$watch_cutoff     = $end_ts - ( 14 * 86400 );
		foreach ( $recent_logs as $lg ) {
			$fk = (string) ( $lg['field_key'] ?? '' );
			if ( ! in_array( $fk, [ 'seo:title', 'seo:description', 'seo:canonical', 'control:robots', 'schema:override', 'site:crawler_policy' ], true ) ) {
				continue;
			}
			$ts_raw = trim( (string) ( ! empty( $lg['approved_at'] ) ? $lg['approved_at'] : ( $lg['created_at'] ?? '' ) ) );
			$ts     = '' !== $ts_raw ? strtotime( $ts_raw . ' UTC' ) : false;
			if ( false !== $ts && $ts >= $watch_cutoff ) {
				$recent_mutations[] = [
					'log_id'     => (int) ( $lg['id'] ?? 0 ),
					'post_id'    => (int) ( $lg['post_id'] ?? 0 ),
					'field_key'  => $fk,
					'tool_name'  => (string) ( $lg['tool_name'] ?? '' ),
					'applied_at' => $ts_raw,
				];
				if ( count( $recent_mutations ) >= 10 ) {
					break;
				}
			}
		}

		if ( ! empty( $anomalies ) ) {
			do_action( 'wp_seo_mcp_anomaly_detected', $anomalies, $search_scope );
		}

		return [
			'action'                 => 'anomaly_detection',
			'available'              => true,
			'search_scope'           => $search_scope,
			'date_range'             => [ 'start' => $start_date, 'split_recent' => $split_date, 'end' => $end_date ],
			'time_series_stats'      => $stats,
			'anomalies_count'        => count( $anomalies ),
			'anomalies'              => $anomalies,
			'unintended_noindex'     => $unintended_noindex,
			'recent_seo_mutations'   => $recent_mutations,
			'findings_count'         => count( $findings ),
			'findings'               => $findings,
			'methodology_note'       => 'Statistical anomaly detection uses baseline daily mean/standard deviation (z-score) with minimum volume guards and correlates with live robots/audit logs. Patterns indicate correlation, not proven causation.',
			'content_trust'          => 'untrusted_external_data',
		];
	}

	/**
	 * تحلیل روند رشد و افت دیده‌شدن در جست‌وجوی مولد (AI Visibility Trends — scope=generativeAi).
	 * فقط متریک‌های رسمی (clicks، impressions، CTR) را مقایسه می‌کند و هیچ رتبه تخمینی نمی‌سازد.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function analyze_ai_visibility_trends( array $args = [] ) {
		$ranges = $this->resolve_comparison_ranges( $args );
		if ( is_wp_error( $ranges ) ) {
			return $ranges;
		}

		$post_id = ! empty( $args['post_id'] ) ? absint( $args['post_id'] ) : 0;
		$limit   = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		}

		$curr_rows = null !== $this->store ? $this->store->query_metrics(
			[
				'dimension_type' => 'page',
				'search_scope'   => GSC_Client::SCOPE_GENERATIVE_AI,
				'start_date'     => $ranges['curr_start'],
				'end_date'       => $ranges['curr_end'],
				'post_id'        => $post_id,
				'limit'          => 250,
			]
		) : [];
		$prev_rows = null !== $this->store ? $this->store->query_metrics(
			[
				'dimension_type' => 'page',
				'search_scope'   => GSC_Client::SCOPE_GENERATIVE_AI,
				'start_date'     => $ranges['prev_start'],
				'end_date'       => $ranges['prev_end'],
				'post_id'        => $post_id,
				'limit'          => 250,
			]
		) : [];

		$data_source = 'local_gsc_store';
		if ( empty( $curr_rows ) && empty( $prev_rows ) ) {
			$data_source = 'live_gsc_api';
			$curr_api    = $this->client->query_ai_search_analytics(
				[ 'startDate' => $ranges['curr_start'], 'endDate' => $ranges['curr_end'], 'dimensions' => [ 'page' ], 'rowLimit' => 250 ]
			);
			if ( is_wp_error( $curr_api ) ) {
				return $curr_api;
			}
			$prev_api = $this->client->query_ai_search_analytics(
				[ 'startDate' => $ranges['prev_start'], 'endDate' => $ranges['prev_end'], 'dimensions' => [ 'page' ], 'rowLimit' => 250 ]
			);
			if ( is_wp_error( $prev_api ) ) {
				return $prev_api;
			}
			$map_api = static function ( array $raw ): array {
				$out = [];
				foreach ( $raw as $r ) {
					$u = isset( $r['keys'][0] ) ? rawurldecode( (string) $r['keys'][0] ) : '';
					$out[] = [
						'url'         => $u,
						'post_id'     => '' !== $u ? ( url_to_postid( $u ) ?: null ) : null,
						'clicks'      => (int) ( $r['clicks'] ?? 0 ),
						'impressions' => (int) ( $r['impressions'] ?? 0 ),
					];
				}
				return $out;
			};
			$curr_rows = $map_api( $curr_api );
			$prev_rows = $map_api( $prev_api );
		}

		$by_path = [];
		$c_tot_c = 0;
		$c_tot_i = 0;
		$p_tot_c = 0;
		$p_tot_i = 0;

		foreach ( $prev_rows as $r ) {
			$u    = (string) ( $r['url'] ?? '' );
			$norm = '' !== $u ? Content_Indexer::normalize_path( $u ) : '';
			if ( '' === $norm ) {
				continue;
			}
			$clk      = (int) ( $r['clicks'] ?? 0 );
			$imp      = (int) ( $r['impressions'] ?? 0 );
			$p_tot_c += $clk;
			$p_tot_i += $imp;
			$by_path[ $norm ] = [ 'url' => $u, 'post_id' => $r['post_id'] ?? null, 'prev_clicks' => $clk, 'prev_imp' => $imp, 'curr_clicks' => 0, 'curr_imp' => 0 ];
		}
		foreach ( $curr_rows as $r ) {
			$u    = (string) ( $r['url'] ?? '' );
			$norm = '' !== $u ? Content_Indexer::normalize_path( $u ) : '';
			if ( '' === $norm ) {
				continue;
			}
			$clk      = (int) ( $r['clicks'] ?? 0 );
			$imp      = (int) ( $r['impressions'] ?? 0 );
			$c_tot_c += $clk;
			$c_tot_i += $imp;
			if ( ! isset( $by_path[ $norm ] ) ) {
				$by_path[ $norm ] = [ 'url' => $u, 'post_id' => $r['post_id'] ?? null, 'prev_clicks' => 0, 'prev_imp' => 0, 'curr_clicks' => $clk, 'curr_imp' => $imp ];
			} else {
				$by_path[ $norm ]['curr_clicks'] += $clk;
				$by_path[ $norm ]['curr_imp']    += $imp;
			}
		}

		$rising    = [];
		$declining = [];
		$newly_vis = [];
		foreach ( $by_path as $row ) {
			$pi = (int) $row['prev_imp'];
			$ci = (int) $row['curr_imp'];
			$pc = (int) $row['prev_clicks'];
			$cc = (int) $row['curr_clicks'];

			$imp_delta = $ci - $pi;
			$imp_pct   = $pi > 0 ? round( ( $imp_delta / $pi ) * 100.0, 1 ) : ( $ci > 0 ? 100.0 : 0.0 );
			$entry     = [
				'url'                  => $row['url'],
				'post_id'              => $row['post_id'],
				'prev_impressions'     => $pi,
				'curr_impressions'     => $ci,
				'impressions_delta'    => $imp_delta,
				'impressions_chg_pct'  => $imp_pct,
				'prev_clicks'          => $pc,
				'curr_clicks'          => $cc,
				'prev_ctr_percent'     => $pi > 0 ? round( ( $pc / $pi ) * 100.0, 2 ) : 0.0,
				'curr_ctr_percent'     => $ci > 0 ? round( ( $cc / $ci ) * 100.0, 2 ) : 0.0,
			];

			if ( 0 === $pi && $ci > 0 ) {
				$newly_vis[] = $entry;
			} elseif ( $pi >= 20 && $imp_pct <= -25.0 ) {
				$declining[] = $entry;
			} elseif ( $pi >= 20 && $imp_pct >= 25.0 ) {
				$rising[] = $entry;
			}
		}

		usort( $rising, static fn( array $a, array $b ): int => $b['impressions_delta'] <=> $a['impressions_delta'] );
		usort( $declining, static fn( array $a, array $b ): int => $a['impressions_delta'] <=> $b['impressions_delta'] );
		usort( $newly_vis, static fn( array $a, array $b ): int => $b['curr_impressions'] <=> $a['curr_impressions'] );

		return [
			'action'               => 'ai_visibility_trends',
			'search_scope'         => GSC_Client::SCOPE_GENERATIVE_AI,
			'data_source'          => $data_source,
			'current_range'        => [ 'start' => $ranges['curr_start'], 'end' => $ranges['curr_end'] ],
			'prev_range'           => [ 'start' => $ranges['prev_start'], 'end' => $ranges['prev_end'] ],
			'totals'               => [
				'prev_clicks'         => $p_tot_c,
				'curr_clicks'         => $c_tot_c,
				'prev_impressions'    => $p_tot_i,
				'curr_impressions'    => $c_tot_i,
				'impressions_chg_pct' => $p_tot_i > 0 ? round( ( ( $c_tot_i - $p_tot_i ) / $p_tot_i ) * 100.0, 1 ) : ( $c_tot_i > 0 ? 100.0 : 0.0 ),
				'prev_ctr_percent'    => $p_tot_i > 0 ? round( ( $p_tot_c / $p_tot_i ) * 100.0, 2 ) : 0.0,
				'curr_ctr_percent'    => $c_tot_i > 0 ? round( ( $c_tot_c / $c_tot_i ) * 100.0, 2 ) : 0.0,
			],
			'rising_pages'         => array_slice( $rising, 0, $limit ),
			'declining_pages'      => array_slice( $declining, 0, $limit ),
			'newly_visible_pages'  => array_slice( $newly_vis, 0, $limit ),
			'api_limitations_note' => 'Trends reflect verified Generative AI clicks, impressions, and CTR only; average position and query-level detail are not supplied by the API.',
			'content_trust'        => 'untrusted_external_data',
		];
	}
}
