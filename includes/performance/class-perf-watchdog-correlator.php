<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Performance;

use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Snapshot_Store;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\Security\Audit_Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post-Incident "What Changed?" Timeline Correlator and Dual SEO + Performance Watchdog.
 * Fuses Audit_Logger mutations, Snapshot_Store deltas, and environment fingerprint drift.
 */
class Perf_Watchdog_Correlator {

	private Audit_Logger $logger;
	private Snapshot_Store $snapshots;
	private ?GSC_Store $gsc_store;
	private ?Webhook_Dispatcher $webhooks;

	public function __construct(
		Audit_Logger $logger,
		?Snapshot_Store $snapshots = null,
		?GSC_Store $gsc_store = null,
		?Webhook_Dispatcher $webhooks = null
	) {
		$this->logger    = $logger;
		$this->snapshots = $snapshots ?? new Snapshot_Store();
		$this->gsc_store = $gsc_store;
		$this->webhooks  = $webhooks;
	}

	/**
	 * Build a chronological "What Changed?" timeline fusing mutations, snapshots, and env drift.
	 *
	 * @param array<string, mixed> $args {
	 *     @type int $days    Lookback window (1..90, default 14).
	 *     @type int $post_id Optional post ID filter.
	 *     @type int $limit   Max timeline entries (1..100, default 30).
	 * }
	 * @return array<string, mixed>
	 */
	public function correlate_changes( array $args = [] ): array {
		$days      = max( 1, min( 90, (int) ( $args['days'] ?? 14 ) ) );
		$post_id   = max( 0, (int) ( $args['post_id'] ?? 0 ) );
		$limit     = max( 1, min( 100, (int) ( $args['limit'] ?? 30 ) ) );
		$cutoff_ts = time() - ( $days * 86400 );

		$timeline  = [];
		$mutations = [];
		$snaps     = [];

		// 1. Applied/reverted mutations from Audit_Logger.
		$raw_logs = $post_id > 0
			? $this->logger->get_logs_for_post( $post_id, $limit, '' )
			: $this->logger->get_logs( $limit * 2 );

		foreach ( is_array( $raw_logs ) ? $raw_logs : [] as $log ) {
			if ( ! is_array( $log ) ) {
				continue;
			}
			$st = (string) ( $log['status'] ?? '' );
			if ( ! in_array( $st, [ Audit_Logger::STATUS_APPLIED, Audit_Logger::STATUS_REVERTED ], true ) ) {
				continue;
			}
			$ts_str = (string) ( $log['applied_at'] ?? $log['created_at'] ?? '' );
			$ts     = '' !== $ts_str ? (int) strtotime( $ts_str ) : 0;
			if ( $ts > 0 && $ts < $cutoff_ts ) {
				continue;
			}

			$entry = [
				'type'      => 'mutation',
				'timestamp' => $ts > 0 ? gmdate( 'c', $ts ) : $ts_str,
				'_ts'       => $ts,
				'log_id'    => (int) ( $log['id'] ?? 0 ),
				'post_id'   => (int) ( $log['post_id'] ?? 0 ),
				'tool_name' => (string) ( $log['tool_name'] ?? '' ),
				'field_key' => (string) ( $log['field_key'] ?? '' ),
				'status'    => $st,
			];
			$timeline[]  = $entry;
			$mutations[] = $entry;
		}

		// 2. Performance, CWV, and Regression snapshots from Snapshot_Store.
		$snap_types = [
			Snapshot_Store::TYPE_PERF_HEALTH,
			Snapshot_Store::TYPE_CWV_MOBILE,
			Snapshot_Store::TYPE_CWV_DESKTOP,
			Snapshot_Store::TYPE_REGRESSION_BASELINE,
		];
		$target_key = $post_id > 0 ? 'post_' . $post_id . '_mobile' : 'site_perf_summary';

		foreach ( $snap_types as $st_type ) {
			if ( Snapshot_Store::TYPE_PERF_HEALTH === $st_type ) {
				$history = $this->snapshots->get_history( $st_type, 'site_perf_summary', 10 );
				if ( empty( $history ) ) {
					$history = $this->snapshots->get_history( $st_type, 'perf_full_summary', 10 );
				}
			} elseif ( Snapshot_Store::TYPE_REGRESSION_BASELINE === $st_type ) {
				$history = $this->snapshots->get_history( $st_type, 'latest', 10 );
			} else {
				$strategy   = Snapshot_Store::TYPE_CWV_DESKTOP === $st_type ? 'desktop' : 'mobile';
				$target_url = $post_id > 0 ? (string) get_permalink( $post_id ) : home_url( '/' );
				$md5_key    = md5( Path_Normalizer::normalize_url( $target_url ) . '|' . $strategy );
				$history    = $this->snapshots->get_history( $st_type, $md5_key, 10 );
				if ( empty( $history ) ) {
					$fallback_key = $post_id > 0 ? 'post_' . $post_id . '_' . $strategy : 'site_perf_summary';
					$history      = $this->snapshots->get_history( $st_type, $fallback_key, 10 );
				}
			}
			usort( $history, static fn( array $a, array $b ): int => strcmp( (string) ( $b['captured_at'] ?? '' ), (string) ( $a['captured_at'] ?? '' ) ) );

			for ( $i = 0; $i < count( $history ); $i++ ) {
				$cur    = $history[ $i ];
				$prev   = $history[ $i + 1 ] ?? null;
				$ts_str = (string) ( $cur['captured_at'] ?? '' );
				$ts     = '' !== $ts_str ? (int) strtotime( $ts_str ) : 0;
				if ( $ts > 0 && $ts < $cutoff_ts ) {
					continue;
				}

				$cur_pl = is_array( $cur['payload'] ?? null ) ? $cur['payload'] : [];
				$prv_pl = is_array( $prev['payload'] ?? null ) ? $prev['payload'] : [];
				$deltas = $this->compute_snapshot_deltas( $st_type, $cur_pl, $prv_pl );

				$entry = [
					'type'          => 'snapshot',
					'snapshot_type' => $st_type,
					'timestamp'     => $ts > 0 ? gmdate( 'c', $ts ) : $ts_str,
					'_ts'           => $ts,
					'deltas'        => $deltas,
					'regressed'     => ! empty( $deltas['regressed'] ),
				];
				$timeline[] = $entry;
				$snaps[]    = $entry;
			}
		}

		// 3. Environment fingerprint drift vs latest perf_health snapshot.
		$env_drift   = $this->detect_environment_drift();
		$active_diff = $env_drift['drifted'] ?? false;
		if ( $active_diff ) {
			$timeline[] = [
				'type'      => 'env_drift',
				'timestamp' => gmdate( 'c' ),
				'_ts'       => time(),
				'drift'     => $env_drift,
			];
		}

		// 4. Identify probable_change_triggers (mutation/env_drift within 72h prior to regression).
		$triggers = [];
		$findings = [];
		foreach ( $snaps as $snap ) {
			if ( empty( $snap['regressed'] ) ) {
				continue;
			}
			$snap_ts = (int) ( $snap['_ts'] ?? 0 );
			foreach ( $mutations as $mut ) {
				$mut_ts = (int) ( $mut['_ts'] ?? 0 );
				$gap    = $snap_ts - $mut_ts;
				if ( $mut_ts > 0 && $snap_ts > 0 && $gap >= 0 && $gap <= 259200 ) { // 72h
					$triggers[] = [
						'snapshot_type' => $snap['snapshot_type'],
						'snapshot_at'   => $snap['timestamp'],
						'deltas'        => $snap['deltas'],
						'mutation'      => [
							'log_id'    => $mut['log_id'],
							'field_key' => $mut['field_key'],
							'tool_name' => $mut['tool_name'],
							'post_id'   => $mut['post_id'],
							'at'        => $mut['timestamp'],
						],
						'hours_before'  => round( $gap / 3600, 1 ),
					];
					$findings[] = Finding_Formatter::make(
						'corr-trigger-' . $mut['log_id'] . '-' . $snap['snapshot_type'],
						'probable_regression_trigger',
						'high',
						0.8,
						[],
						end( $triggers ),
						[ 'summary' => sprintf( 'Performance regression (%s) occurred %.1fh after mutation #%d (%s). Consider rolling back log #%d.', $snap['snapshot_type'], $gap / 3600, $mut['log_id'], $mut['field_key'], $mut['log_id'] ) ],
						true
					);
				}
			}
			if ( $active_diff ) {
				$triggers[] = [
					'snapshot_type' => $snap['snapshot_type'],
					'snapshot_at'   => $snap['timestamp'],
					'env_drift'     => $env_drift,
				];
			}
		}

		usort( $timeline, static fn( array $a, array $b ): int => ( (int) ( $b['_ts'] ?? 0 ) ) <=> ( (int) ( $a['_ts'] ?? 0 ) ) );
		$timeline = array_slice( $timeline, 0, $limit );
		foreach ( $timeline as &$item ) {
			unset( $item['_ts'] );
		}
		unset( $item );

		return [
			'days'                     => $days,
			'timeline_count'           => count( $timeline ),
			'timeline'                 => $timeline,
			'env_drift'                => $env_drift,
			'probable_change_triggers' => $triggers,
			'findings'                 => $findings,
		];
	}

	/**
	 * Run dual SEO + Performance watchdog comparing latest vs previous snapshots.
	 *
	 * @param array<string, mixed> $args {
	 *     @type bool $dispatch_webhook When true and regressions found, enqueues perf.regression_detected.
	 * }
	 * @return array<string, mixed>
	 */
	public function run_dual_watchdog( array $args = [] ): array {
		$dispatch_webhook = ! empty( $args['dispatch_webhook'] );
		$perf_regressed   = false;
		$seo_regressed    = false;
		$deltas           = [];
		$findings         = [];

		$perf_hist = $this->snapshots->get_history( Snapshot_Store::TYPE_PERF_HEALTH, 'site_perf_summary', 2 );
		usort( $perf_hist, static fn( array $a, array $b ): int => strcmp( (string) ( $b['captured_at'] ?? '' ), (string) ( $a['captured_at'] ?? '' ) ) );
		if ( count( $perf_hist ) >= 2 ) {
			$pd = $this->compute_snapshot_deltas(
				Snapshot_Store::TYPE_PERF_HEALTH,
				is_array( $perf_hist[0]['payload'] ?? null ) ? $perf_hist[0]['payload'] : [],
				is_array( $perf_hist[1]['payload'] ?? null ) ? $perf_hist[1]['payload'] : []
			);
			$deltas['perf_health'] = $pd;
			if ( ! empty( $pd['regressed'] ) ) {
				$perf_regressed = true;
				$findings[]     = Finding_Formatter::make(
					'watchdog-perf-reg',
					'performance_regression_detected',
					'high',
					0.9,
					[],
					$pd,
					[ 'summary' => 'Performance health regression detected vs previous snapshot (TTFB/autoload jump).' ],
					false
				);
			}
		}

		$cwv_md5_key = md5( Path_Normalizer::normalize_url( home_url( '/' ) ) . '|mobile' );
		$cwv_hist    = $this->snapshots->get_history( Snapshot_Store::TYPE_CWV_MOBILE, $cwv_md5_key, 2 );
		if ( empty( $cwv_hist ) ) {
			$cwv_hist = $this->snapshots->get_history( Snapshot_Store::TYPE_CWV_MOBILE, 'site_cwv_mobile', 2 );
		}
		usort( $cwv_hist, static fn( array $a, array $b ): int => strcmp( (string) ( $b['captured_at'] ?? '' ), (string) ( $a['captured_at'] ?? '' ) ) );
		if ( count( $cwv_hist ) >= 2 ) {
			$cd = $this->compute_snapshot_deltas(
				Snapshot_Store::TYPE_CWV_MOBILE,
				is_array( $cwv_hist[0]['payload'] ?? null ) ? $cwv_hist[0]['payload'] : [],
				is_array( $cwv_hist[1]['payload'] ?? null ) ? $cwv_hist[1]['payload'] : []
			);
			$deltas['cwv_mobile'] = $cd;
			if ( ! empty( $cd['regressed'] ) ) {
				$perf_regressed = true;
				$findings[]     = Finding_Formatter::make(
					'watchdog-cwv-reg',
					'cwv_regression_detected',
					'high',
					0.9,
					[],
					$cd,
					[ 'summary' => 'Core Web Vitals regression detected (LCP jump >= 300ms).' ],
					false
				);
			}
		}

		$reg_hist = $this->snapshots->get_history( Snapshot_Store::TYPE_REGRESSION_BASELINE, 'latest', 1 );
		if ( ! empty( $reg_hist[0]['payload'] ) && is_array( $reg_hist[0]['payload'] ) ) {
			$reg_cnt = (int) ( $reg_hist[0]['payload']['regressions_count'] ?? 0 );
			if ( $reg_cnt > 0 ) {
				$seo_regressed       = true;
				$deltas['seo_guard'] = [ 'regressions_count' => $reg_cnt ];
				$findings[]          = Finding_Formatter::make(
					'watchdog-seo-reg',
					'seo_invariant_regression_detected',
					'high',
					0.95,
					[],
					[ 'regressions_count' => $reg_cnt ],
					[ 'summary' => sprintf( 'SEO regression guard reported %d invariant regression(s).', $reg_cnt ) ],
					false
				);
			}
		}

		$webhook_result = null;
		if ( ( $perf_regressed || $seo_regressed ) && $dispatch_webhook ) {
			$wh = $this->webhooks ?? new Webhook_Dispatcher();
			$webhook_result = $wh->enqueue_event(
				'perf.regression_detected',
				[
					'perf_regressed' => $perf_regressed,
					'seo_regressed'  => $seo_regressed,
					'deltas'         => $deltas,
				]
			);
		}

		return [
			'perf_regressed'   => $perf_regressed,
			'seo_regressed'    => $seo_regressed,
			'deltas'           => $deltas,
			'webhook_dispatch' => $webhook_result,
			'findings'         => $findings,
		];
	}

	/**
	 * @param array<string, mixed> $cur
	 * @param array<string, mixed> $prev
	 * @return array<string, mixed>
	 */
	private function compute_snapshot_deltas( string $type, array $cur, array $prev ): array {
		$out = [ 'regressed' => false ];
		if ( empty( $prev ) ) {
			return $out;
		}

		if ( Snapshot_Store::TYPE_PERF_HEALTH === $type ) {
			$cur_ttfb  = (int) ( $cur['ttfb_probe']['ttfb_ms'] ?? $cur['ttfb_ms'] ?? 0 );
			$prv_ttfb  = (int) ( $prev['ttfb_probe']['ttfb_ms'] ?? $prev['ttfb_ms'] ?? 0 );
			$cur_auto  = (float) ( $cur['database_bloat']['autoload']['total_kb'] ?? $cur['autoload_kb'] ?? 0.0 );
			$prv_auto  = (float) ( $prev['database_bloat']['autoload']['total_kb'] ?? $prev['autoload_kb'] ?? 0.0 );
			$ttfb_diff = $cur_ttfb - $prv_ttfb;
			$auto_diff = round( $cur_auto - $prv_auto, 2 );

			$out['ttfb_delta_ms']     = $ttfb_diff;
			$out['autoload_delta_kb'] = $auto_diff;
			if ( ( $prv_ttfb > 0 && $ttfb_diff >= 250 ) || ( $prv_auto > 0 && $auto_diff >= 200.0 ) ) {
				$out['regressed'] = true;
			}
		} elseif ( in_array( $type, [ Snapshot_Store::TYPE_CWV_MOBILE, Snapshot_Store::TYPE_CWV_DESKTOP ], true ) ) {
			$cur_lcp  = (float) ( $cur['lab_metrics']['lcp_ms'] ?? $cur['field_metrics']['lcp_ms'] ?? $cur['lcp_ms'] ?? 0.0 );
			$prv_lcp  = (float) ( $prev['lab_metrics']['lcp_ms'] ?? $prev['field_metrics']['lcp_ms'] ?? $prev['lcp_ms'] ?? 0.0 );
			$lcp_diff = round( $cur_lcp - $prv_lcp, 1 );

			$out['lcp_delta_ms'] = $lcp_diff;
			if ( $prv_lcp > 0.0 && $lcp_diff >= 300.0 ) {
				$out['regressed'] = true;
			}
		}

		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function detect_environment_drift(): array {
		$latest = $this->snapshots->get_latest( Snapshot_Store::TYPE_PERF_HEALTH, 'site_perf_summary' );
		if ( ! is_array( $latest ) || ! is_array( $latest['payload'] ?? null ) ) {
			return [ 'drifted' => false, 'changes' => [] ];
		}

		$payload      = $latest['payload'];
		$env_fp       = is_array( $payload['environment_fingerprint'] ?? null ) ? $payload['environment_fingerprint'] : [];
		$snap_plugins = is_array( $payload['active_plugins'] ?? null )
			? $payload['active_plugins']
			: ( is_array( $env_fp['active_plugins'] ?? null ) ? $env_fp['active_plugins'] : null );
		$cur_plugins  = get_option( 'active_plugins', [] );
		$changes      = [];

		if ( null !== $snap_plugins && is_array( $cur_plugins ) ) {
			$added   = array_values( array_diff( $cur_plugins, $snap_plugins ) );
			$removed = array_values( array_diff( $snap_plugins, $cur_plugins ) );
			if ( ! empty( $added ) ) {
				$changes['plugins_activated'] = $added;
			}
			if ( ! empty( $removed ) ) {
				$changes['plugins_deactivated'] = $removed;
			}
		}

		$snap_stylesheet = (string) ( $payload['stylesheet'] ?? $env_fp['stylesheet'] ?? '' );
		$cur_stylesheet  = (string) get_option( 'stylesheet', '' );
		if ( '' !== $snap_stylesheet && '' !== $cur_stylesheet && $snap_stylesheet !== $cur_stylesheet ) {
			$changes['theme_changed'] = [
				'from' => $snap_stylesheet,
				'to'   => $cur_stylesheet,
			];
		}

		$snap_wp = (string) ( $payload['wp_version'] ?? $env_fp['wp_version'] ?? '' );
		$cur_wp  = isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
		if ( '' !== $snap_wp && '' !== $cur_wp && $snap_wp !== $cur_wp ) {
			$changes['wp_version_changed'] = [
				'from' => $snap_wp,
				'to'   => $cur_wp,
			];
		}

		return [
			'drifted' => ! empty( $changes ),
			'changes' => $changes,
		];
	}
}
