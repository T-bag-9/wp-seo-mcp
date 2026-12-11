<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_CWV {

	private const PSI_ENDPOINT      = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
	private const CACHE_TTL         = 86400; // 24 hours
	private const HEAVY_IMAGE_BYTES = 307200; // 300 KB
	public const HISTORY_OPTION_KEY = 'wp_seo_mcp_cwv_history';
	private const MAX_SNAPSHOTS_PER_KEY = 30;
	private const MAX_TRACKED_KEYS      = 100;

	private Guard $guard;

	public function __construct( Guard $guard ) {
		$this->guard = $guard;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_core_web_vitals',
			'Fetch Google PageSpeed Insights v5 (separated CrUX field data + Lighthouse lab scores + bottlenecks) with 24h cache and dated historical snapshots, inspect CWV trends (get_vitals_history), or correlate CWV with Elementor DOM weight.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'        => [
						'type'        => 'string',
						'enum'        => [ 'get_page_vitals', 'get_vitals_history', 'compare_with_elementor_weight' ],
						'description' => 'Operation to perform.',
					],
					'post_id'       => [
						'type'        => 'integer',
						'description' => 'WordPress post or page ID (takes priority over url).',
					],
					'url'           => [
						'type'        => 'string',
						'description' => 'Same-site URL to inspect if post_id is not provided.',
					],
					'strategy'      => [
						'type'        => 'string',
						'enum'        => [ 'mobile', 'desktop' ],
						'description' => 'Device strategy (default: mobile).',
					],
					'force_refresh' => [
						'type'        => 'boolean',
						'description' => 'Bypass 24-hour transient cache (default: false).',
					],
					'limit'         => [
						'type'        => 'integer',
						'description' => 'Max historical snapshots to return for get_vitals_history (1..30, default: 10).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'openWorldHint'   => true,
			]
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action   = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';
		$strategy = isset( $args['strategy'] ) && is_string( $args['strategy'] ) && 'desktop' === strtolower( $args['strategy'] )
			? 'desktop'
			: 'mobile';

		if ( 'get_page_vitals' === $action ) {
			return $this->get_page_vitals( $args, $strategy );
		}

		if ( 'get_vitals_history' === $action ) {
			return $this->get_vitals_history( $args, $strategy );
		}

		if ( 'compare_with_elementor_weight' === $action ) {
			return $this->compare_with_elementor_weight( (int) ( $args['post_id'] ?? 0 ), $strategy, ! empty( $args['force_refresh'] ) );
		}

		return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use get_page_vitals, get_vitals_history, or compare_with_elementor_weight.' );
	}

	/**
	 * @return array|WP_Error
	 */
	public function get_page_vitals( array $args, string $strategy = 'mobile' ) {
		$url = '';
		if ( ! empty( $args['post_id'] ) ) {
			$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$url = (string) get_permalink( $post->ID );
		} elseif ( ! empty( $args['url'] ) && is_string( $args['url'] ) ) {
			$url = trim( $args['url'] );
		}

		if ( '' === $url ) {
			return new WP_Error( 'mcp_missing_url', 'Provide either post_id or same-site url.' );
		}

		if ( ! $this->guard->is_same_site_url( $url ) ) {
			return new WP_Error( 'mcp_ssrf_blocked', 'Only URLs matching the site host can be audited.' );
		}

		$force_refresh = ! empty( $args['force_refresh'] );
		$cache_key     = 'wp_seo_mcp_psi_' . md5( $url . '|' . $strategy );

		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$query_params = [
			'url'      => $url,
			'strategy' => $strategy,
			'category' => [ 'performance', 'seo', 'accessibility', 'best-practices' ],
		];

		if ( defined( 'WP_SEO_MCP_PSI_API_KEY' ) && '' !== trim( (string) WP_SEO_MCP_PSI_API_KEY ) ) {
			$query_params['key'] = trim( (string) WP_SEO_MCP_PSI_API_KEY );
		}

		$request_url = $this->build_psi_url( $query_params );
		$response    = wp_remote_get(
			$request_url,
			[
				'timeout'    => 25,
				'user-agent' => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '1.3.0' ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 429 === $code ) {
			return new WP_Error(
				'psi_rate_limited',
				'Google PageSpeed Insights rate limit (429) reached. Configure a free WP_SEO_MCP_PSI_API_KEY constant in wp-config.php.'
			);
		}

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) ) {
			$msg = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'Unexpected PSI API response.';
			return new WP_Error( 'psi_api_error', sprintf( 'PSI API error (%d): %s', $code, $msg ) );
		}

		$summary           = $this->parse_psi_response( $body, $url, $strategy );
		$summary['cached'] = false;

		$resolved_post_id = ! empty( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		$this->record_history_snapshot( $summary, $resolved_post_id );

		set_transient( $cache_key, $summary, self::CACHE_TTL );

		return $summary;
	}

	/**
	 * ثبت اسنپ‌شات تاریخ‌دار CWV با تفکیک دقیق داده‌های Field (CrUX) و Lab (Lighthouse).
	 */
	public function record_history_snapshot( array $summary, int $post_id = 0, ?string $recorded_at = null ): void {
		$url      = (string) ( $summary['url'] ?? '' );
		$strategy = 'desktop' === ( $summary['strategy'] ?? '' ) ? 'desktop' : 'mobile';
		if ( '' === trim( $url ) ) {
			return;
		}

		$norm_url = Path_Normalizer::normalize_url( $url );
		$key      = md5( $norm_url . '|' . $strategy );
		$ts_iso   = ( is_string( $recorded_at ) && '' !== trim( $recorded_at ) )
			? trim( $recorded_at )
			: ( (string) ( $summary['captured_at'] ?? gmdate( 'c' ) ) );
		$date_str = substr( $ts_iso, 0, 10 );

		$field_scope = (string) ( $summary['field_data_scope'] ?? 'unavailable' );
		$fm          = is_array( $summary['field_metrics'] ?? null ) ? $summary['field_metrics'] : [];
		$ls          = is_array( $summary['lab_scores'] ?? null ) ? $summary['lab_scores'] : [];
		$lm          = is_array( $summary['lab_metrics'] ?? null ) ? $summary['lab_metrics'] : [];

		$snapshot = [
			'recorded_at' => $ts_iso,
			'date'        => $date_str,
			'post_id'     => $post_id,
			'url'         => $url,
			'strategy'    => $strategy,
			'field_data'  => [
				'available'    => 'unavailable' !== $field_scope && ( null !== ( $fm['lcp'] ?? null ) || null !== ( $fm['inp'] ?? null ) || null !== ( $fm['cls'] ?? null ) ),
				'scope'        => $field_scope,
				'lcp_ms'       => isset( $fm['lcp']['p75'] ) && is_numeric( $fm['lcp']['p75'] ) ? (int) round( (float) $fm['lcp']['p75'] ) : null,
				'lcp_category' => (string) ( $fm['lcp']['category'] ?? '' ),
				'inp_ms'       => isset( $fm['inp']['p75'] ) && is_numeric( $fm['inp']['p75'] ) ? (int) round( (float) $fm['inp']['p75'] ) : null,
				'inp_category' => (string) ( $fm['inp']['category'] ?? '' ),
				'cls'          => isset( $fm['cls']['p75'] ) && is_numeric( $fm['cls']['p75'] ) ? round( (float) $fm['cls']['p75'], 3 ) : null,
				'cls_category' => (string) ( $fm['cls']['category'] ?? '' ),
			],
			'lab_data'    => [
				'performance'    => $ls['performance'] ?? null,
				'seo'            => $ls['seo'] ?? null,
				'accessibility'  => $ls['accessibility'] ?? null,
				'best_practices' => $ls['best_practices'] ?? null,
				'lcp_ms'         => $lm['lcp_ms'] ?? null,
				'tbt_ms'         => $lm['tbt_ms'] ?? null,
				'cls'            => $lm['cls'] ?? null,
				'fcp_ms'         => $lm['fcp_ms'] ?? null,
			],
		];

		$store = get_option( self::HISTORY_OPTION_KEY, [] );
		if ( ! is_array( $store ) ) {
			$store = [];
		}

		$list = isset( $store[ $key ] ) && is_array( $store[ $key ] ) ? $store[ $key ] : [];

		// جلوگیری از انباشت اسنپ‌شات‌های کاملاً تکراری در همان روز.
		$count = count( $list );
		if ( $count > 0 ) {
			$last = $list[ $count - 1 ];
			if (
				(string) ( $last['date'] ?? '' ) === $date_str
				&& ( $last['field_data'] ?? null ) === $snapshot['field_data']
				&& ( $last['lab_data'] ?? null ) === $snapshot['lab_data']
			) {
				$list[ $count - 1 ]['recorded_at'] = $ts_iso;
			} else {
				$list[] = $snapshot;
			}
		} else {
			$list[] = $snapshot;
		}

		if ( count( $list ) > self::MAX_SNAPSHOTS_PER_KEY ) {
			$list = array_slice( $list, -self::MAX_SNAPSHOTS_PER_KEY );
		}

		unset( $store[ $key ] );
		$store[ $key ] = $list;

		if ( count( $store ) > self::MAX_TRACKED_KEYS ) {
			$store = array_slice( $store, -self::MAX_TRACKED_KEYS, null, true );
		}

		update_option( self::HISTORY_OPTION_KEY, $store, false );
	}

	/**
	 * دریافت تاریخچه و روند مجزای داده‌های Field (CrUX) و Lab (Lighthouse) برای یک آدرس.
	 *
	 * @return array|WP_Error
	 */
	public function get_vitals_history( array $args, string $strategy = 'mobile' ) {
		$url     = '';
		$post_id = 0;
		if ( ! empty( $args['post_id'] ) ) {
			$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$post_id = (int) $post->ID;
			$url     = (string) get_permalink( $post->ID );
		} elseif ( ! empty( $args['url'] ) && is_string( $args['url'] ) ) {
			$url = trim( $args['url'] );
		}

		if ( '' === $url ) {
			return new WP_Error( 'mcp_missing_url', 'Provide either post_id or same-site url.' );
		}

		if ( ! $this->guard->is_same_site_url( $url ) ) {
			return new WP_Error( 'mcp_ssrf_blocked', 'Only URLs matching the site host can be audited.' );
		}

		$limit    = max( 1, min( self::MAX_SNAPSHOTS_PER_KEY, (int) ( $args['limit'] ?? 10 ) ) );
		$norm_url = Path_Normalizer::normalize_url( $url );
		$key      = md5( $norm_url . '|' . $strategy );

		$store = get_option( self::HISTORY_OPTION_KEY, [] );
		$all   = ( is_array( $store ) && isset( $store[ $key ] ) && is_array( $store[ $key ] ) ) ? $store[ $key ] : [];
		$slice = array_values( array_slice( $all, -$limit ) );
		$cnt   = count( $slice );

		$latest   = $cnt > 0 ? $slice[ $cnt - 1 ] : null;
		$previous = $cnt > 1 ? $slice[ $cnt - 2 ] : null;

		$field_trend = [ 'status' => 'insufficient_data' ];
		$lab_trend   = [ 'status' => 'insufficient_data' ];

		if ( is_array( $latest ) && is_array( $previous ) ) {
			$lf = $latest['field_data'] ?? [];
			$pf = $previous['field_data'] ?? [];
			if ( ! empty( $lf['available'] ) && ! empty( $pf['available'] ) ) {
				$f_lcp_delta = ( isset( $lf['lcp_ms'], $pf['lcp_ms'] ) && is_numeric( $lf['lcp_ms'] ) && is_numeric( $pf['lcp_ms'] ) )
					? ( (int) $lf['lcp_ms'] - (int) $pf['lcp_ms'] )
					: null;
				$f_inp_delta = ( isset( $lf['inp_ms'], $pf['inp_ms'] ) && is_numeric( $lf['inp_ms'] ) && is_numeric( $pf['inp_ms'] ) )
					? ( (int) $lf['inp_ms'] - (int) $pf['inp_ms'] )
					: null;
				$f_cls_delta = ( isset( $lf['cls'], $pf['cls'] ) && is_numeric( $lf['cls'] ) && is_numeric( $pf['cls'] ) )
					? round( (float) $lf['cls'] - (float) $pf['cls'], 3 )
					: null;

				$f_status = 'stable';
				if ( ( null !== $f_lcp_delta && $f_lcp_delta >= 200 ) || ( null !== $f_inp_delta && $f_inp_delta >= 40 ) || ( null !== $f_cls_delta && $f_cls_delta >= 0.03 ) ) {
					$f_status = 'regressed';
				} elseif ( ( null !== $f_lcp_delta && $f_lcp_delta <= -200 ) || ( null !== $f_inp_delta && $f_inp_delta <= -40 ) || ( null !== $f_cls_delta && $f_cls_delta <= -0.03 ) ) {
					$f_status = 'improved';
				}

				$field_trend = [
					'status'       => $f_status,
					'lcp_delta_ms' => $f_lcp_delta,
					'inp_delta_ms' => $f_inp_delta,
					'cls_delta'    => $f_cls_delta,
					'from_date'    => (string) ( $previous['date'] ?? '' ),
					'to_date'      => (string) ( $latest['date'] ?? '' ),
				];
			} else {
				$field_trend = [
					'status' => 'field_data_unavailable',
					'note'   => 'CrUX real-user field data was unavailable in one or both compared snapshots.',
				];
			}

			$ll = $latest['lab_data'] ?? [];
			$pl = $previous['lab_data'] ?? [];
			$l_perf_delta = ( isset( $ll['performance'], $pl['performance'] ) && is_numeric( $ll['performance'] ) && is_numeric( $pl['performance'] ) )
				? ( (int) $ll['performance'] - (int) $pl['performance'] )
				: null;
			$l_lcp_delta  = ( isset( $ll['lcp_ms'], $pl['lcp_ms'] ) && is_numeric( $ll['lcp_ms'] ) && is_numeric( $pl['lcp_ms'] ) )
				? ( (int) $ll['lcp_ms'] - (int) $pl['lcp_ms'] )
				: null;
			$l_tbt_delta  = ( isset( $ll['tbt_ms'], $pl['tbt_ms'] ) && is_numeric( $ll['tbt_ms'] ) && is_numeric( $pl['tbt_ms'] ) )
				? ( (int) $ll['tbt_ms'] - (int) $pl['tbt_ms'] )
				: null;
			$l_cls_delta  = ( isset( $ll['cls'], $pl['cls'] ) && is_numeric( $ll['cls'] ) && is_numeric( $pl['cls'] ) )
				? round( (float) $ll['cls'] - (float) $pl['cls'], 3 )
				: null;

			$l_status = 'stable';
			if ( ( null !== $l_perf_delta && $l_perf_delta <= -5 ) || ( null !== $l_lcp_delta && $l_lcp_delta >= 300 ) ) {
				$l_status = 'regressed';
			} elseif ( ( null !== $l_perf_delta && $l_perf_delta >= 5 ) || ( null !== $l_lcp_delta && $l_lcp_delta <= -300 ) ) {
				$l_status = 'improved';
			}

			$lab_trend = [
				'status'            => $l_status,
				'performance_delta' => $l_perf_delta,
				'lcp_delta_ms'      => $l_lcp_delta,
				'tbt_delta_ms'      => $l_tbt_delta,
				'cls_delta'         => $l_cls_delta,
				'from_date'         => (string) ( $previous['date'] ?? '' ),
				'to_date'           => (string) ( $latest['date'] ?? '' ),
			];
		}

		return [
			'action'               => 'get_vitals_history',
			'post_id'              => $post_id,
			'url'                  => $url,
			'strategy'             => $strategy,
			'snapshots_count'      => $cnt,
			'total_stored'         => count( $all ),
			'latest'               => $latest,
			'previous'             => $previous,
			'trend'                => [
				'field_crux'     => $field_trend,
				'lab_lighthouse' => $lab_trend,
			],
			'snapshots'            => $slice,
			'data_separation_note' => 'CrUX Field data reflects 28-day rolling real-user p75 metrics and should be evaluated separately from single-run Lighthouse Lab simulations.',
			'content_trust'        => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function compare_with_elementor_weight( int $post_id, string $strategy, bool $force_refresh ) {
		if ( $post_id <= 0 ) {
			return new WP_Error( 'mcp_missing_post_id', 'post_id is required for compare_with_elementor_weight.' );
		}

		$vitals = $this->get_page_vitals(
			[
				'post_id'       => $post_id,
				'force_refresh' => $force_refresh,
			],
			$strategy
		);
		if ( is_wp_error( $vitals ) ) {
			return $vitals;
		}

		$raw_data = (string) get_post_meta( $post_id, '_elementor_data', true );
		$elements = '' !== trim( $raw_data ) ? json_decode( $raw_data, true ) : [];
		if ( ! is_array( $elements ) ) {
			$elements = [];
		}

		$stats = [
			'widget_count'    => 0,
			'container_count' => 0,
			'max_depth'       => 0,
			'image_ids'       => [],
		];
		$this->traverse_elementor_stats( $elements, 1, $stats );

		$heavy_count = 0;
		foreach ( array_unique( array_filter( $stats['image_ids'] ) ) as $img_id ) {
			$meta = wp_get_attachment_metadata( $img_id );
			$size = is_array( $meta ) && ! empty( $meta['filesize'] ) ? (int) $meta['filesize'] : 0;
			if ( 0 === $size ) {
				$file = get_attached_file( $img_id );
				if ( is_string( $file ) && '' !== $file && file_exists( $file ) ) {
					$size = (int) filesize( $file );
				}
			}
			if ( $size > self::HEAVY_IMAGE_BYTES ) {
				$heavy_count++;
			}
		}

		$perf_score = $vitals['lab_scores']['performance'] ?? null;
		$lcp_ms     = $vitals['lab_metrics']['lcp_ms'] ?? null;
		$notes      = [];

		if ( $stats['widget_count'] > 80 && null !== $perf_score && $perf_score < 70 ) {
			$notes[] = sprintf( 'High Elementor widget count (%d) correlates with low mobile performance (%d).', $stats['widget_count'], $perf_score );
		}
		if ( $heavy_count > 0 && null !== $lcp_ms && $lcp_ms > 2500 ) {
			$notes[] = sprintf( '%d heavy image(s) >300KB likely contribute to slow LCP (%d ms).', $heavy_count, $lcp_ms );
		}
		if ( empty( $notes ) ) {
			$notes[] = 'No severe Elementor weight-to-CWV bottleneck correlation detected.';
		}

		return [
			'post_id'          => $post_id,
			'strategy'         => $strategy,
			'elementor_weight' => [
				'widget_count'       => $stats['widget_count'],
				'container_count'    => $stats['container_count'],
				'max_depth'          => $stats['max_depth'],
				'heavy_images_count' => $heavy_count,
			],
			'vitals'           => $vitals,
			'correlation'      => $notes,
		];
	}

	public function parse_psi_response( array $body, string $url, string $strategy ): array {
		$field_scope = 'unavailable';
		$crux_source = [];

		if ( ! empty( $body['loadingExperience']['metrics'] ) && is_array( $body['loadingExperience']['metrics'] ) ) {
			$field_scope = 'url';
			$crux_source = $body['loadingExperience']['metrics'];
		} elseif ( ! empty( $body['originLoadingExperience']['metrics'] ) && is_array( $body['originLoadingExperience']['metrics'] ) ) {
			$field_scope = 'origin';
			$crux_source = $body['originLoadingExperience']['metrics'];
		}

		$field_metrics = [
			'lcp' => $this->extract_crux_metric( $crux_source, 'LARGEST_CONTENTFUL_PAINT_MS' ),
			'inp' => $this->extract_crux_metric( $crux_source, 'INTERACTION_TO_NEXT_PAINT' ),
			'cls' => $this->extract_crux_metric( $crux_source, 'CUMULATIVE_LAYOUT_SHIFT_SCORE', true ),
		];

		$lh         = isset( $body['lighthouseResult'] ) && is_array( $body['lighthouseResult'] ) ? $body['lighthouseResult'] : [];
		$categories = isset( $lh['categories'] ) && is_array( $lh['categories'] ) ? $lh['categories'] : [];
		$audits     = isset( $lh['audits'] ) && is_array( $lh['audits'] ) ? $lh['audits'] : [];

		$lab_scores = [
			'performance'    => $this->score_to_100( $categories['performance']['score'] ?? null ),
			'seo'            => $this->score_to_100( $categories['seo']['score'] ?? null ),
			'accessibility'  => $this->score_to_100( $categories['accessibility']['score'] ?? null ),
			'best_practices' => $this->score_to_100( $categories['best-practices']['score'] ?? null ),
		];

		$lab_metrics = [
			'lcp_ms' => isset( $audits['largest-contentful-paint']['numericValue'] ) ? (int) round( (float) $audits['largest-contentful-paint']['numericValue'] ) : null,
			'tbt_ms' => isset( $audits['total-blocking-time']['numericValue'] ) ? (int) round( (float) $audits['total-blocking-time']['numericValue'] ) : null,
			'cls'    => isset( $audits['cumulative-layout-shift']['numericValue'] ) ? round( (float) $audits['cumulative-layout-shift']['numericValue'], 3 ) : null,
			'fcp_ms' => isset( $audits['first-contentful-paint']['numericValue'] ) ? (int) round( (float) $audits['first-contentful-paint']['numericValue'] ) : null,
		];

		$lcp_el = '';
		if ( ! empty( $audits['largest-contentful-paint-element']['details']['items'][0]['node']['snippet'] ) ) {
			$lcp_el = (string) $audits['largest-contentful-paint-element']['details']['items'][0]['node']['snippet'];
		}

		$heaviest_requests = [];
		$net_items         = $audits['network-requests']['details']['items'] ?? [];
		if ( is_array( $net_items ) ) {
			usort(
				$net_items,
				static function ( $a, $b ): int {
					return ( (int) ( $b['transferSize'] ?? 0 ) ) <=> ( (int) ( $a['transferSize'] ?? 0 ) );
				}
			);
			foreach ( array_slice( $net_items, 0, 5 ) as $item ) {
				if ( ! empty( $item['url'] ) ) {
					$heaviest_requests[] = [
						'url'         => (string) $item['url'],
						'transfer_kb' => round( ( (int) ( $item['transferSize'] ?? 0 ) ) / 1024, 1 ),
						'type'        => (string) ( $item['resourceType'] ?? '' ),
					];
				}
			}
		}

		$cls_culprits = [];
		$cls_items    = $audits['layout-shift-elements']['details']['items']
			?? $audits['layout-shifts']['details']['items']
			?? [];
		foreach ( array_slice( (array) $cls_items, 0, 5 ) as $item ) {
			if ( ! empty( $item['node']['snippet'] ) ) {
				$cls_culprits[] = [
					'snippet' => (string) $item['node']['snippet'],
					'score'   => round( (float) ( $item['score'] ?? 0.0 ), 4 ),
				];
			}
		}

		$render_blocking = [];
		foreach ( array_slice( (array) ( $audits['render-blocking-resources']['details']['items'] ?? [] ), 0, 5 ) as $item ) {
			if ( ! empty( $item['url'] ) ) {
				$render_blocking[] = [
					'url'       => (string) $item['url'],
					'wasted_ms' => (int) round( (float) ( $item['wastedMs'] ?? 0 ) ),
				];
			}
		}

		$captured_at = gmdate( 'c' );
		$has_field   = 'unavailable' !== $field_scope && ( null !== $field_metrics['lcp'] || null !== $field_metrics['inp'] || null !== $field_metrics['cls'] );

		return [
			'url'              => $url,
			'strategy'         => $strategy,
			'captured_at'      => $captured_at,
			'field_data_scope' => $field_scope,
			'field_metrics'    => $field_metrics,
			'lab_scores'       => $lab_scores,
			'lab_metrics'      => $lab_metrics,
			'data_sources'     => [
				'field_crux'     => [
					'available' => $has_field,
					'scope'     => $field_scope,
					'window'    => '28d_rolling_p75',
					'metrics'   => $field_metrics,
				],
				'lab_lighthouse' => [
					'run_type' => 'synthetic_single_run',
					'scores'   => $lab_scores,
					'metrics'  => $lab_metrics,
				],
			],
			'bottlenecks'      => [
				'lcp_element'     => $lcp_el,
				'heaviest_assets' => $heaviest_requests,
				'cls_culprits'    => $cls_culprits,
				'render_blocking' => $render_blocking,
			],
		];
	}

	private function extract_crux_metric( array $metrics, string $key, bool $is_cls = false ): ?array {
		if ( empty( $metrics[ $key ] ) || ! is_array( $metrics[ $key ] ) ) {
			return null;
		}
		$p75 = $metrics[ $key ]['percentile'] ?? null;
		return [
			'p75'      => $is_cls && is_numeric( $p75 ) ? round( ( (float) $p75 ) / 100, 2 ) : $p75,
			'category' => (string) ( $metrics[ $key ]['category'] ?? '' ),
		];
	}

	private function score_to_100( $score ): ?int {
		return is_numeric( $score ) ? (int) round( (float) $score * 100 ) : null;
	}

	private function build_psi_url( array $params ): string {
		$parts = [];
		foreach ( $params as $k => $v ) {
			if ( is_array( $v ) ) {
				foreach ( $v as $item ) {
					$parts[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $item );
				}
			} else {
				$parts[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $v );
			}
		}
		return self::PSI_ENDPOINT . '?' . implode( '&', $parts );
	}

	private function traverse_elementor_stats( array $elements, int $depth, array &$stats ): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			if ( $depth > $stats['max_depth'] ) {
				$stats['max_depth'] = $depth;
			}
			$el_type  = (string) ( $el['elType'] ?? '' );
			$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];

			if ( 'widget' === $el_type ) {
				$stats['widget_count']++;
			} elseif ( in_array( $el_type, [ 'section', 'container' ], true ) ) {
				$stats['container_count']++;
			}

			foreach ( [ 'image', 'background_image', 'background_overlay_image' ] as $k ) {
				if ( isset( $settings[ $k ]['id'] ) && is_numeric( $settings[ $k ]['id'] ) && (int) $settings[ $k ]['id'] > 0 ) {
					$stats['image_ids'][] = (int) $settings[ $k ]['id'];
				}
			}

			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->traverse_elementor_stats( $el['elements'], $depth + 1, $stats );
			}
		}
	}
}
