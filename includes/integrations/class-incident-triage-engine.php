<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * موتور ارکستراسیون واکنش به حادثه سئو (SEO Incident Response Triage):
 * ترکیب خودکار anomaly_detection، impact_watchdog، تغییرات اخیر Audit_Logger،
 * بررسی ایندکس‌پذیری/کنونیکال، گراف معماری سایت (Content_Indexer) و تطابق HTML زنده
 * (audit_stored_vs_rendered) در یک خروجی ساختاریافته با سطوح critical / recovery / warning.
 */
class Incident_Triage_Engine {

	public const STATE_HEALTHY  = 'healthy';
	public const STATE_WARNING  = 'warning';
	public const STATE_RECOVERY = 'recovery';
	public const STATE_CRITICAL = 'critical';

	private const MAX_CANDIDATE_POSTS     = 10;
	private const MAX_RENDERED_CHECKS     = 3;
	public const DEFAULT_TIME_BUDGET_SEC  = 8.0;

	private Content_Decay_Engine $decay_engine;
	private Audit_Logger $logger;
	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private ?GSC_Store $store;
	private ?Content_Indexer $indexer;
	private ?Tool_Rendered_Content $rendered_auditor;

	public function __construct(
		Content_Decay_Engine $decay_engine,
		Audit_Logger $logger,
		?Guard $guard = null,
		?SEO_Adapter_Interface $adapter = null,
		?GSC_Store $store = null,
		?Content_Indexer $indexer = null,
		?Tool_Rendered_Content $rendered_auditor = null
	) {
		$this->decay_engine     = $decay_engine;
		$this->logger           = $logger;
		$this->guard            = $guard ?? new Guard();
		$this->adapter          = $adapter ?? Native_Adapter::detect_active_adapter();
		$this->store            = $store;
		$this->indexer          = $indexer;
		$this->rendered_auditor = $rendered_auditor;
	}

	/**
	 * اجرای کامل تریاژ حادثه سئو برای کل سایت یا یک صفحه مشخص.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function triage( array $args = [] ) {
		$started_at      = microtime( true );
		$time_budget_sec = isset( $args['time_budget_sec'] )
			? max( 0.0, min( 30.0, (float) $args['time_budget_sec'] ) )
			: self::DEFAULT_TIME_BUDGET_SEC;
		$budget_exceeded = false;
		$skipped_stages  = [];

		$post_id = ! empty( $args['post_id'] ) ? absint( $args['post_id'] ) : 0;
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		}

		$search_scope           = isset( $args['search_scope'] ) && is_string( $args['search_scope'] )
			? GSC_Client::normalize_search_scope( $args['search_scope'] )
			: GSC_Client::SCOPE_WEB;
		$days                   = max( 14, min( 90, (int) ( $args['days'] ?? 28 ) ) );
		$recent_days            = max( 2, min( 14, (int) ( $args['recent_days'] ?? 3 ) ) );
		$limit                  = max( 1, min( 25, (int) ( $args['limit'] ?? 10 ) ) );
		$include_rendered_check = ! empty( $args['include_rendered_check'] );

		// ۱. اجرای تشخیص ناهنجاری (Z-Score + unintended noindex + recent SEO mutations).
		$anomaly_res = $this->decay_engine->detect_seo_anomalies(
			array_merge(
				$args,
				[
					'search_scope' => $search_scope,
					'days'         => $days,
					'recent_days'  => $recent_days,
					'post_id'      => $post_id,
				]
			)
		);
		if ( is_wp_error( $anomaly_res ) ) {
			return $anomaly_res;
		}

		// ۲. اجرای نگهبان اثر تغییرات قبلی (Impact Watchdog) برای کشف رگرسیون قابل Rollback (تحت بودجه زمانی ۸ ثانیه‌ای).
		if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
			$budget_exceeded  = true;
			$skipped_stages[] = 'impact_watchdog';
			$watchdog_res     = [ 'alerts' => [] ];
		} else {
			$watchdog_res = $this->decay_engine->run_impact_watchdog(
				[
					'post_id'          => $post_id,
					'window_days'      => max( 7, min( 28, (int) ( $args['window_days'] ?? 14 ) ) ),
					'days'             => max( 28, min( 180, $days * 2 ) ),
					'limit'            => $limit,
					'min_drop_percent' => (float) ( $args['min_drop_percent'] ?? 25.0 ),
					'min_prev_clicks'  => (int) ( $args['min_prev_clicks'] ?? 10 ),
				]
			);
		}

		$anomalies          = isset( $anomaly_res['anomalies'] ) && is_array( $anomaly_res['anomalies'] ) ? $anomaly_res['anomalies'] : [];
		$unintended_noindex = isset( $anomaly_res['unintended_noindex'] ) && is_array( $anomaly_res['unintended_noindex'] ) ? $anomaly_res['unintended_noindex'] : [];
		$watchdog_alerts    = isset( $watchdog_res['alerts'] ) && is_array( $watchdog_res['alerts'] ) ? $watchdog_res['alerts'] : [];

		// ۳. بررسی تغییرات اعمال‌شده اخیر در Audit_Logger (۱۴ روز اخیر) جهت همبستگی علت و Rollback.
		$recent_mutations = $this->collect_recent_mutations( $post_id, 14 );
		$mutations_by_pid = [];
		foreach ( $recent_mutations as $mut ) {
			$mpid = (int) ( $mut['post_id'] ?? 0 );
			if ( $mpid > 0 ) {
				$mutations_by_pid[ $mpid ][] = $mut;
			}
		}

		// ۴. جمع‌آوری صفحات کاندیدا برای بررسی عمیق ایندکس‌پذیری، کنونیکال، گراف معماری و HTML زنده.
		$candidate_ids = $this->collect_candidate_post_ids( $post_id, $unintended_noindex, $watchdog_alerts, $recent_mutations );

		$probable_causes  = [];
		$findings         = [];
		$rollback_options = [];
		$rendered_checks  = [];
		$signals          = [
			'blog_public'            => (string) get_option( 'blog_public', '1' ),
			'anomalies_count'        => count( $anomalies ),
			'unintended_noindex_cnt' => count( $unintended_noindex ),
			'watchdog_alerts_count'  => count( $watchdog_alerts ),
			'recent_mutations_count' => count( $recent_mutations ),
			'candidate_posts_count'  => count( $candidate_ids ),
			'rendered_checks_run'    => 0,
			'rendered_drifts_count'  => 0,
		];

		$has_critical_blocker = false;
		$has_drop_anomaly     = false;
		$has_critical_drop    = false;
		$has_spike_anomaly    = false;
		$has_recovery_path    = false;

		foreach ( $anomalies as $an ) {
			$dir = (string) ( $an['direction'] ?? '' );
			$sev = (string) ( $an['severity'] ?? '' );
			if ( 'drop' === $dir ) {
				$has_drop_anomaly = true;
				if ( 'critical' === $sev ) {
					$has_critical_drop = true;
				}
			} elseif ( 'spike' === $dir ) {
				$has_spike_anomaly = true;
			}
		}

		// ۵. بررسی بحرانی کل سایت: blog_public = 0.
		if ( '0' === $signals['blog_public'] ) {
			$has_critical_blocker = true;
			$probable_causes[]    = [
				'cause_id'           => 'site_discouraging_search_engines',
				'category'           => 'indexability',
				'severity'           => 'critical',
				'confidence'         => 0.99,
				'summary'            => 'WordPress option blog_public is set to 0 ("Discourage search engines from indexing this site").',
				'affected_post_ids'  => $post_id > 0 ? [ $post_id ] : [],
				'evidence'           => [ 'blog_public' => '0' ],
				'rollback_candidate' => null,
			];
			$findings[]           = Finding_Formatter::make(
				'incident-blog-public-zero',
				'site_discouraging_search_engines',
				'critical',
				0.99,
				[ home_url( '/' ) ],
				[ 'blog_public' => '0' ],
				[
					'tool'          => null,
					'manual_action' => true,
					'summary'       => 'Uncheck "Discourage search engines from indexing this site" in WordPress Settings -> Reading immediately.',
					'params'        => [],
				],
				true
			);
		}

		// ۶. بررسی صفحات پرترافیک noindex شده (از anomaly_detection یا صفحه هدف).
		$noindex_pids = [];
		foreach ( $unintended_noindex as $un ) {
			$upid = (int) ( $un['post_id'] ?? 0 );
			if ( $upid > 0 ) {
				$noindex_pids[ $upid ] = $un;
			}
		}
		foreach ( $candidate_ids as $cid ) {
			$robots = $this->adapter->get_robots( $cid );
			if ( in_array( 'noindex', $robots, true ) && ! isset( $noindex_pids[ $cid ] ) ) {
				$noindex_pids[ $cid ] = [
					'post_id'     => $cid,
					'url'         => (string) get_permalink( $cid ),
					'clicks'      => 0,
					'impressions' => 0,
					'robots'      => $robots,
				];
			}
		}

		if ( ! empty( $noindex_pids ) ) {
			$has_critical_blocker = true;
			$pids_list            = array_keys( $noindex_pids );
			$rb_cand              = $this->find_matching_rollback( $pids_list, [ 'control:robots' ], $mutations_by_pid );
			if ( null !== $rb_cand ) {
				$rollback_options[] = $rb_cand;
				$has_recovery_path  = true;
			}

			$probable_causes[] = [
				'cause_id'           => 'unintended_noindex_on_target_pages',
				'category'           => 'indexability',
				'severity'           => 'critical',
				'confidence'         => 0.96,
				'summary'            => sprintf( '%d inspected/traffic page(s) currently have a noindex robots directive.', count( $pids_list ) ),
				'affected_post_ids'  => $pids_list,
				'evidence'           => array_values( $noindex_pids ),
				'rollback_candidate' => $rb_cand,
			];
			$findings[]        = Finding_Formatter::make(
				'incident-unintended-noindex',
				'unintended_noindex_on_target_pages',
				'critical',
				0.96,
				array_values( array_map( static fn( array $x ): string => (string) ( $x['url'] ?? '' ), $noindex_pids ) ),
				[ 'post_ids' => $pids_list, 'correlated_mutation' => $rb_cand ],
				[
					'tool'    => 'manage_seo_controls',
					'summary' => 'Review and remove unintended noindex directives (or revert the correlated robots mutation via Rollback).',
					'params'  => [ 'action' => 'get_controls', 'post_id' => $pids_list[0] ],
				],
				true
			);
		}

		// ۷. بررسی کنونیکال غیرخودارجاع + گراف معماری سایت (click_depth / redirect_hops / orphans).
		$canonical_issues    = [];
		$redirect_issues     = [];
		$architecture_issues = [];
		$has_redirect_loop   = false;

		foreach ( $candidate_ids as $cid ) {
			$permalink = (string) get_permalink( $cid );
			$meta      = $this->adapter->get_meta( $cid );
			$canonical = trim( (string) ( $meta['canonical'] ?? '' ) );

			if ( '' !== $canonical && '' !== $permalink ) {
				if ( Path_Normalizer::normalize_url( $canonical ) !== Path_Normalizer::normalize_url( $permalink ) ) {
					$canonical_issues[] = [
						'post_id'   => $cid,
						'url'       => $permalink,
						'canonical' => $canonical,
					];
				}
			}

			if ( null !== $this->indexer ) {
				$idx_row = $this->indexer->get_row( $cid );
				if ( is_array( $idx_row ) ) {
					$depth   = isset( $idx_row['click_depth'] ) ? (int) $idx_row['click_depth'] : 0;
					$inbound = isset( $idx_row['inbound_count'] ) ? (int) $idx_row['inbound_count'] : 0;
					$hops    = isset( $idx_row['redirect_hops'] ) ? (int) $idx_row['redirect_hops'] : 0;

					if ( $hops >= 1 ) {
						$is_loop = ( $hops >= Content_Indexer::REDIRECT_LOOP_HOPS );
						if ( $is_loop ) {
							$has_redirect_loop    = true;
							$has_critical_blocker = true;
						}
						$redirect_issues[] = [
							'post_id'       => $cid,
							'url'           => $permalink,
							'redirect_hops' => $hops,
							'is_loop'       => $is_loop,
						];
					}

					if ( -1 === $depth || $depth >= 4 || ( 0 === $inbound && $depth > 0 ) ) {
						$architecture_issues[] = [
							'post_id'       => $cid,
							'url'           => $permalink,
							'click_depth'   => $depth,
							'inbound_count' => $inbound,
							'issue'         => -1 === $depth ? 'unreachable_from_home' : ( $depth >= 4 ? 'deep_click_depth' : 'zero_inbound_links' ),
						];
					}
				}
			}
		}

		if ( ! empty( $canonical_issues ) ) {
			$c_pids            = array_values( array_map( static fn( array $x ): int => (int) $x['post_id'], $canonical_issues ) );
			$rb_cand           = $this->find_matching_rollback( $c_pids, [ 'seo:canonical' ], $mutations_by_pid );
			if ( null !== $rb_cand ) {
				$rollback_options[] = $rb_cand;
				$has_recovery_path  = true;
			}
			$probable_causes[] = [
				'cause_id'           => 'non_self_canonical_misdirection',
				'category'           => 'canonical',
				'severity'           => $has_drop_anomaly ? 'high' : 'medium',
				'confidence'         => 0.85,
				'summary'            => sprintf( '%d page(s) point rel="canonical" to a different URL, which can consolidate rankings away.', count( $c_pids ) ),
				'affected_post_ids'  => $c_pids,
				'evidence'           => $canonical_issues,
				'rollback_candidate' => $rb_cand,
			];
			$findings[]        = Finding_Formatter::make(
				'incident-canonical-misdirection',
				'non_self_canonical_misdirection',
				$has_drop_anomaly ? 'high' : 'medium',
				0.85,
				array_values( array_map( static fn( array $x ): string => (string) $x['url'], $canonical_issues ) ),
				[ 'items' => $canonical_issues ],
				[
					'tool'    => 'audit_indexability_conflicts',
					'summary' => 'Verify whether custom non-self canonical URLs are intentional or clear them to restore self-referencing canonicals.',
					'params'  => [ 'include_architecture' => true ],
				],
				false
			);
		}

		if ( ! empty( $redirect_issues ) ) {
			$r_pids            = array_values( array_map( static fn( array $x ): int => (int) $x['post_id'], $redirect_issues ) );
			$sev               = $has_redirect_loop ? 'critical' : 'high';
			$probable_causes[] = [
				'cause_id'           => $has_redirect_loop ? 'redirect_loop_on_live_page' : 'redirected_live_page_conflict',
				'category'           => 'architecture',
				'severity'           => $sev,
				'confidence'         => 0.92,
				'summary'            => sprintf( '%d published page(s) are intercepted by active redirect rules (%s).', count( $r_pids ), $has_redirect_loop ? 'including a redirect loop' : 'redirect chain/hop' ),
				'affected_post_ids'  => $r_pids,
				'evidence'           => $redirect_issues,
				'rollback_candidate' => null,
			];
			$findings[]        = Finding_Formatter::make(
				'incident-redirect-conflict',
				$has_redirect_loop ? 'redirect_loop_on_live_page' : 'redirected_live_page_conflict',
				$sev,
				0.92,
				array_values( array_map( static fn( array $x ): string => (string) $x['url'], $redirect_issues ) ),
				[ 'items' => $redirect_issues ],
				[
					'tool'    => 'manage_404_and_redirects',
					'summary' => 'Audit active redirects to eliminate loops or accidental redirects on live published URLs.',
					'params'  => [ 'action' => 'audit_redirects' ],
				],
				false
			);
		}

		if ( ! empty( $architecture_issues ) ) {
			$a_pids            = array_values( array_map( static fn( array $x ): int => (int) $x['post_id'], $architecture_issues ) );
			$probable_causes[] = [
				'cause_id'           => 'architecture_orphan_or_deep_page',
				'category'           => 'architecture',
				'severity'           => 'medium',
				'confidence'         => 0.8,
				'summary'            => sprintf( '%d candidate page(s) are unreachable (click_depth=-1), orphan, or buried deep in the Site Architecture Graph.', count( $a_pids ) ),
				'affected_post_ids'  => $a_pids,
				'evidence'           => $architecture_issues,
				'rollback_candidate' => null,
			];
			$findings[]        = Finding_Formatter::make(
				'incident-architecture-isolation',
				'architecture_orphan_or_deep_page',
				'medium',
				0.8,
				array_values( array_map( static fn( array $x ): string => (string) $x['url'], $architecture_issues ) ),
				[ 'items' => $architecture_issues ],
				[
					'tool'    => 'manage_internal_links',
					'summary' => 'Use BM25 inbound link suggestions to reconnect isolated or deep pages to topical hubs.',
					'params'  => [ 'action' => 'suggest', 'direction' => 'inbound', 'post_id' => $a_pids[0] ],
				],
				false
			);
		}

		// ۸. بررسی تطابق HTML زنده (اختیاری — Opt-in با سقف حداکثر ۳ صفحه جهت سرعت روی هاست اشتراکی).
		if ( $include_rendered_check && ! empty( $candidate_ids ) ) {
			$auditor = $this->rendered_auditor ?? new Tool_Rendered_Content( $this->guard, $this->adapter );
			$drifted = [];
			$has_rendered_noindex_drift = false;

			$renderable_ids = [];
			foreach ( $candidate_ids as $cid ) {
				$cpost = get_post( $cid );
				if ( $cpost instanceof WP_Post && 'attachment' === $cpost->post_type ) {
					continue;
				}
				$renderable_ids[] = $cid;
				if ( count( $renderable_ids ) >= self::MAX_RENDERED_CHECKS ) {
					break;
				}
			}

			foreach ( $renderable_ids as $cid ) {
				if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$budget_exceeded  = true;
					$skipped_stages[] = 'rendered_html_drift';
					break;
				}
				$signals['rendered_checks_run']++;
				$chk = $auditor->audit_stored_vs_rendered( $cid, false, 'main' );
				if ( is_wp_error( $chk ) ) {
					$rendered_checks[] = [
						'post_id' => $cid,
						'error'   => $chk->get_error_message(),
					];
					continue;
				}
				$drift_cnt = (int) ( $chk['drift_count'] ?? 0 );
				$drifts    = isset( $chk['drifts'] ) && is_array( $chk['drifts'] ) ? $chk['drifts'] : [];
				$rendered_checks[] = [
					'post_id'     => $cid,
					'in_sync'     => ! empty( $chk['in_sync'] ),
					'drift_count' => $drift_cnt,
					'drift_codes' => array_values( array_map( static fn( array $d ): string => (string) ( $d['code'] ?? '' ), $drifts ) ),
				];
				if ( $drift_cnt > 0 ) {
					$signals['rendered_drifts_count'] += $drift_cnt;
					$drifted[] = [
						'post_id' => $cid,
						'url'     => (string) ( $chk['url'] ?? get_permalink( $cid ) ),
						'drifts'  => $drifts,
					];
					foreach ( $drifts as $d ) {
						if ( 'robots_noindex_drift' === (string) ( $d['code'] ?? '' ) || 'noindex_drift' === (string) ( $d['code'] ?? '' ) ) {
							$has_rendered_noindex_drift = true;
							$has_critical_blocker       = true;
						}
					}
				}
			}

			if ( ! empty( $drifted ) ) {
				$d_pids            = array_values( array_map( static fn( array $x ): int => (int) $x['post_id'], $drifted ) );
				$sev               = $has_rendered_noindex_drift ? 'critical' : 'high';
				$probable_causes[] = [
					'cause_id'           => 'live_rendered_html_drift',
					'category'           => 'rendered_drift',
					'severity'           => $sev,
					'confidence'         => 0.93,
					'summary'            => sprintf( 'Live rendered HTML diverges from stored SEO metadata on %d checked page(s) (stale cache, theme filter, or conflicting plugin).', count( $d_pids ) ),
					'affected_post_ids'  => $d_pids,
					'evidence'           => $drifted,
					'rollback_candidate' => null,
				];
				$findings[]        = Finding_Formatter::make(
					'incident-rendered-drift',
					'live_rendered_html_drift',
					$sev,
					0.93,
					array_values( array_map( static fn( array $x ): string => (string) $x['url'], $drifted ) ),
					[ 'items' => $drifted ],
					[
						'tool'    => 'audit_rendered_content',
						'summary' => 'Purge page cache and inspect conflicting SEO plugins or theme header hooks causing stored-vs-rendered drift.',
						'params'  => [ 'action' => 'audit_stored_vs_rendered', 'post_id' => $d_pids[0], 'force_refresh' => true ],
					],
					false
				);
			}
		}

		// ۹. همبستگی رگرسیون‌های کشف‌شده توسط Impact Watchdog (آماده Rollback تکی یا دسته‌ای).
		if ( ! empty( $watchdog_alerts ) ) {
			$has_recovery_path = true;
			$w_pids            = [];
			foreach ( $watchdog_alerts as $wa ) {
				$wpid = (int) ( $wa['post_id'] ?? 0 );
				if ( $wpid > 0 ) {
					$w_pids[] = $wpid;
				}
				$rb = isset( $wa['rollback_proposal'] ) && is_array( $wa['rollback_proposal'] ) ? $wa['rollback_proposal'] : null;
				if ( null !== $rb ) {
					$rollback_options[] = [
						'log_id'     => (int) ( $rb['log_id'] ?? 0 ),
						'batch_id'   => (string) ( $rb['batch_id'] ?? '' ),
						'post_id'    => $wpid,
						'field_key'  => (string) ( $rb['field_key'] ?? '' ),
						'source'     => 'impact_watchdog',
						'confidence' => 0.85,
					];
				}
			}
			$w_pids = array_values( array_unique( $w_pids ) );

			$probable_causes[] = [
				'cause_id'           => 'recent_seo_mutation_regression',
				'category'           => 'recent_mutation',
				'severity'           => 'high',
				'confidence'         => 0.85,
				'summary'            => sprintf( 'Impact Watchdog flagged %d applied SEO change(s) followed by measurable click/CTR/position drops; one-click or batch rollback is available.', count( $watchdog_alerts ) ),
				'affected_post_ids'  => $w_pids,
				'evidence'           => array_slice( $watchdog_alerts, 0, 5 ),
				'rollback_candidate' => $rollback_options[0] ?? null,
			];
			$first_rb = $rollback_options[0] ?? [];
			$has_batch = '' !== (string) ( $first_rb['batch_id'] ?? '' );
			$findings[] = Finding_Formatter::make(
				'incident-mutation-regression',
				'recent_seo_mutation_regression',
				'high',
				0.85,
				array_values( array_unique( array_map( static fn( array $x ): string => (string) ( $x['url'] ?? '' ), array_slice( $watchdog_alerts, 0, 5 ) ) ) ),
				[ 'alerts_count' => count( $watchdog_alerts ), 'top_rollback' => $first_rb ],
				[
					'tool'    => $has_batch ? 'manage_bulk_operations' : 'analyze_gsc_opportunities',
					'summary' => $has_batch
						? sprintf( 'Consider rolling back batch "%s" via manage_bulk_operations(action="rollback_batch") after reviewing before/after metrics.', (string) $first_rb['batch_id'] )
						: sprintf( 'Review log #%d before/after impact and revert via WP Admin One-Click Rollback if appropriate.', (int) ( $first_rb['log_id'] ?? 0 ) ),
					'params'  => $has_batch
						? [ 'action' => 'rollback_batch', 'batch_id' => (string) $first_rb['batch_id'] ]
						: [ 'action' => 'before_after', 'log_id' => (int) ( $first_rb['log_id'] ?? 0 ) ],
				],
				true
			);
		}

		// ۱۰. اگر افت آماری رخ داده اما هیچ نقص فنی/تغییر داخلی پیدا نشده -> فرضیه بیرونی/الگوریتمی/فصلی.
		if ( $has_drop_anomaly && empty( $probable_causes ) ) {
			$probable_causes[] = [
				'cause_id'           => 'external_serp_or_demand_shift',
				'category'           => 'external_or_algorithm',
				'severity'           => $has_critical_drop ? 'high' : 'medium',
				'confidence'         => 0.6,
				'summary'            => 'Significant search traffic drop detected with no local indexability, canonical, redirect, or recent SEO mutation blocker found; investigate seasonality, SERP layout/AI Overview changes, or external ranking shifts.',
				'affected_post_ids'  => $post_id > 0 ? [ $post_id ] : [],
				'evidence'           => [ 'anomalies' => $anomalies ],
				'rollback_candidate' => null,
			];
		}

		// ۱۱. رتبه‌بندی علت‌ها بر اساس شدت و درجه اطمینان.
		$sev_rank = [ 'critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1 ];
		usort(
			$probable_causes,
			static function ( array $a, array $b ) use ( $sev_rank ): int {
				$s = ( $sev_rank[ $b['severity'] ?? 'low' ] ?? 0 ) <=> ( $sev_rank[ $a['severity'] ?? 'low' ] ?? 0 );
				if ( 0 !== $s ) {
					return $s;
				}
				return (float) ( $b['confidence'] ?? 0.0 ) <=> (float) ( $a['confidence'] ?? 0.0 );
			}
		);

		// ۱۲. تعیین وضعیت نهایی حادثه (critical / recovery / warning / healthy).
		$incident_state = self::STATE_HEALTHY;
		if ( $has_critical_blocker || ( $has_critical_drop && ! empty( $probable_causes ) ) ) {
			$incident_state = self::STATE_CRITICAL;
		} elseif ( $has_recovery_path || ! empty( $rollback_options ) ) {
			$incident_state = self::STATE_RECOVERY;
		} elseif ( $has_drop_anomaly || $has_spike_anomaly || ! empty( $probable_causes ) ) {
			$incident_state = self::STATE_WARNING;
		}

		// ۱۳. تولید برنامه اصلاح و بازیابی مرحله‌بندی‌شده (Contain -> Rollback/Simulate -> Fix -> Verify).
		$remediation_plan = $this->build_remediation_plan(
			$incident_state,
			$probable_causes,
			$rollback_options,
			$candidate_ids,
			$post_id
		);

		$elapsed_ms = (int) round( ( microtime( true ) - $started_at ) * 1000 );

		return [
			'action'                => 'incident_triage',
			'incident_state'        => $incident_state,
			'triage_tiers'          => [ self::STATE_WARNING, self::STATE_CRITICAL, self::STATE_RECOVERY ],
			'scope'                 => $post_id > 0 ? 'single_post' : 'site_wide',
			'post_id'               => $post_id > 0 ? $post_id : null,
			'search_scope'          => $search_scope,
			'date_range'            => $anomaly_res['date_range'] ?? [],
			'signals_summary'       => $signals,
			'probable_causes_count' => count( $probable_causes ),
			'probable_causes'       => array_slice( $probable_causes, 0, $limit ),
			'rollback_options'      => array_slice( $rollback_options, 0, 5 ),
			'remediation_plan'      => $remediation_plan,
			'anomalies'             => $anomalies,
			'rendered_checks'       => $rendered_checks,
			'findings_count'        => count( $findings ),
			'findings'              => $findings,
			'partial'               => $budget_exceeded,
			'budget_exceeded'       => $budget_exceeded,
			'skipped_stages'        => array_values( array_unique( $skipped_stages ) ),
			'time_budget_sec'       => $time_budget_sec,
			'elapsed_ms'            => $elapsed_ms,
			'methodology_note'      => 'Incident triage synthesizes verified GSC time-series anomalies, Audit_Logger mutations, adapter robots/canonical state, Site Architecture Graph rows, and optional live HTML drift checks. Probable causes reflect observable correlations and do not claim proven external search algorithm causation.',
			'content_trust'         => 'untrusted_external_data',
		];
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function collect_recent_mutations( int $post_id, int $lookback_days ): array {
		$logs = $post_id > 0
			? $this->logger->get_logs_for_post( $post_id, 30, Audit_Logger::STATUS_APPLIED )
			: $this->logger->get_logs( 50, Audit_Logger::STATUS_APPLIED );

		$cutoff = time() - ( $lookback_days * 86400 );
		$out    = [];
		foreach ( $logs as $lg ) {
			$ts_raw = trim( (string) ( ! empty( $lg['approved_at'] ) ? $lg['approved_at'] : ( $lg['created_at'] ?? '' ) ) );
			$ts     = '' !== $ts_raw ? strtotime( $ts_raw . ' UTC' ) : false;
			if ( false !== $ts && $ts < $cutoff ) {
				continue;
			}
			$out[] = [
				'log_id'     => (int) ( $lg['id'] ?? 0 ),
				'batch_id'   => (string) ( $lg['batch_id'] ?? '' ),
				'post_id'    => (int) ( $lg['post_id'] ?? 0 ),
				'field_key'  => (string) ( $lg['field_key'] ?? '' ),
				'tool_name'  => (string) ( $lg['tool_name'] ?? '' ),
				'applied_at' => $ts_raw,
			];
			if ( count( $out ) >= 20 ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $unintended_noindex
	 * @param array<int, array<string, mixed>> $watchdog_alerts
	 * @param array<int, array<string, mixed>> $recent_mutations
	 * @return int[]
	 */
	private function collect_candidate_post_ids(
		int $post_id,
		array $unintended_noindex,
		array $watchdog_alerts,
		array $recent_mutations
	): array {
		if ( $post_id > 0 ) {
			return [ $post_id ];
		}

		$ids = [];
		foreach ( $unintended_noindex as $u ) {
			$pid = (int) ( $u['post_id'] ?? 0 );
			if ( $pid > 0 ) {
				$ids[ $pid ] = true;
			}
		}
		foreach ( $watchdog_alerts as $w ) {
			$pid = (int) ( $w['post_id'] ?? 0 );
			if ( $pid > 0 ) {
				$ids[ $pid ] = true;
			}
		}
		foreach ( $recent_mutations as $m ) {
			$pid = (int) ( $m['post_id'] ?? 0 );
			if ( $pid > 0 ) {
				$ids[ $pid ] = true;
			}
		}

		$list = array_keys( $ids );
		$safe = [];
		foreach ( $list as $cand_id ) {
			$check = $this->guard->validate_post_access( $cand_id, false );
			if ( ! is_wp_error( $check ) && 'attachment' !== $check->post_type ) {
				$safe[] = $cand_id;
				if ( count( $safe ) >= self::MAX_CANDIDATE_POSTS ) {
					break;
				}
			}
		}

		return $safe;
	}

	/**
	 * @param int[]                                         $post_ids
	 * @param string[]                                      $field_keys
	 * @param array<int, array<int, array<string, mixed>>> $mutations_by_pid
	 * @return array<string, mixed>|null
	 */
	private function find_matching_rollback( array $post_ids, array $field_keys, array $mutations_by_pid ): ?array {
		foreach ( $post_ids as $pid ) {
			foreach ( ( $mutations_by_pid[ $pid ] ?? [] ) as $mut ) {
				if ( in_array( (string) ( $mut['field_key'] ?? '' ), $field_keys, true ) ) {
					return [
						'log_id'     => (int) ( $mut['log_id'] ?? 0 ),
						'batch_id'   => (string) ( $mut['batch_id'] ?? '' ),
						'post_id'    => $pid,
						'field_key'  => (string) ( $mut['field_key'] ?? '' ),
						'source'     => 'recent_audit_log',
						'confidence' => 0.9,
					];
				}
			}
		}

		return null;
	}

	/**
	 * @param array<int, array<string, mixed>> $causes
	 * @param array<int, array<string, mixed>> $rollback_options
	 * @param int[]                            $candidate_ids
	 * @return array<int, array<string, mixed>>
	 */
	private function build_remediation_plan(
		string $incident_state,
		array $causes,
		array $rollback_options,
		array $candidate_ids,
		int $post_id
	): array {
		if ( self::STATE_HEALTHY === $incident_state ) {
			return [];
		}

		$plan = [];
		$step = 1;

		// ۱. اگر گزینه Rollback آماده (دسته یا تکی) وجود دارد -> اولویت بازیابی فوری.
		if ( ! empty( $rollback_options ) ) {
			$top_rb   = $rollback_options[0];
			$batch_id = (string) ( $top_rb['batch_id'] ?? '' );
			$log_id   = (int) ( $top_rb['log_id'] ?? 0 );
			if ( '' !== $batch_id ) {
				$plan[] = [
					'step'              => $step++,
					'stage'             => 'rollback',
					'priority'          => 'critical',
					'tool'              => 'manage_bulk_operations',
					'params'            => [ 'action' => 'rollback_batch', 'batch_id' => $batch_id ],
					'rationale'         => sprintf( 'Revert correlated bulk batch "%s" to restore previous verified SEO state.', $batch_id ),
					'requires_approval' => true,
				];
			} elseif ( $log_id > 0 ) {
				$plan[] = [
					'step'              => $step++,
					'stage'             => 'rollback',
					'priority'          => 'high',
					'tool'              => 'analyze_gsc_opportunities',
					'params'            => [ 'action' => 'before_after', 'log_id' => $log_id ],
					'rationale'         => sprintf( 'Inspect before/after metrics for log #%d and trigger One-Click Rollback in WP Admin Activity Center if regression is confirmed.', $log_id ),
					'requires_approval' => false,
				];
			}
		}

		// ۲. اقدامات هدفمند بر اساس علت‌های شناسایی‌شده.
		foreach ( array_slice( $causes, 0, 4 ) as $cause ) {
			$cid   = (string) ( $cause['cause_id'] ?? '' );
			$apids = isset( $cause['affected_post_ids'] ) && is_array( $cause['affected_post_ids'] ) ? $cause['affected_post_ids'] : [];
			$first = ! empty( $apids ) ? (int) $apids[0] : $post_id;

			if ( 'site_discouraging_search_engines' === $cid ) {
				$plan[] = [
					'step'              => $step++,
					'stage'             => 'contain',
					'priority'          => 'critical',
					'tool'              => null,
					'params'            => [],
					'rationale'         => 'Disable "Discourage search engines from indexing this site" in WordPress Settings -> Reading.',
					'requires_approval' => true,
				];
			} elseif ( 'unintended_noindex_on_target_pages' === $cid && $first > 0 ) {
				$plan[] = [
					'step'              => $step++,
					'stage'             => 'simulate',
					'priority'          => 'critical',
					'tool'              => 'diagnose_page',
					'params'            => [ 'action' => 'preflight_impact', 'post_id' => $first, 'proposed_change' => 'noindex' ],
					'rationale'         => sprintf( 'Verify traffic/link blast radius on post #%d before staging robots restore via manage_seo_controls.', $first ),
					'requires_approval' => false,
				];
			} elseif ( 'non_self_canonical_misdirection' === $cid && $first > 0 ) {
				$plan[] = [
					'step'              => $step++,
					'stage'             => 'fix',
					'priority'          => 'high',
					'tool'              => 'audit_indexability_conflicts',
					'params'            => [ 'include_architecture' => true, 'limit' => 50 ],
					'rationale'         => 'Audit and restore self-referencing canonical URLs where non-self canonicals were not intended.',
					'requires_approval' => false,
				];
			} elseif ( in_array( $cid, [ 'redirect_loop_on_live_page', 'redirected_live_page_conflict' ], true ) ) {
				$plan[] = [
					'step'              => $step++,
					'stage'             => 'fix',
					'priority'          => 'critical',
					'tool'              => 'manage_404_and_redirects',
					'params'            => [ 'action' => 'audit_redirects' ],
					'rationale'         => 'Identify and remove redirect loops or rules intercepting live published URLs.',
					'requires_approval' => false,
				];
			} elseif ( 'architecture_orphan_or_deep_page' === $cid && $first > 0 ) {
				$plan[] = [
					'step'              => $step++,
					'stage'             => 'fix',
					'priority'          => 'medium',
					'tool'              => 'manage_internal_links',
					'params'            => [ 'action' => 'suggest', 'direction' => 'inbound', 'post_id' => $first, 'limit' => 5 ],
					'rationale'         => sprintf( 'Add contextual internal links into isolated/deep page #%d to restore crawl paths.', $first ),
					'requires_approval' => false,
				];
			}
		}

		// ۳. مرحله تایید نهایی (Verify) روی HTML زنده صفحه اصلی یا اولین صفحه متاثر.
		$verify_pid = $post_id > 0 ? $post_id : (int) ( $candidate_ids[0] ?? 0 );
		if ( $verify_pid > 0 ) {
			$plan[] = [
				'step'              => $step++,
				'stage'             => 'verify',
				'priority'          => 'high',
				'tool'              => 'audit_rendered_content',
				'params'            => [ 'action' => 'audit_stored_vs_rendered', 'post_id' => $verify_pid, 'force_refresh' => true ],
				'rationale'         => sprintf( 'Confirm live rendered HTML for post #%d matches stored SEO metadata, robots, and canonical after recovery.', $verify_pid ),
				'requires_approval' => false,
			];
		}

		return $plan;
	}
}
