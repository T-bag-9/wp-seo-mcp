<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Content_Quality_Analyzer;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;
use function WP_SEO_MCP\get_settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Report_Generator {

	public const BRANDING_OPTION_KEY = 'wp_seo_mcp_report_branding';

	public const ALLOWED_TYPES   = [ 'executive_health', 'change_impact', 'internal_links', 'handover_pack', 'measure_batch_impact', 'seo_performance_executive' ];
	public const ALLOWED_FORMATS = [ 'json', 'html', 'csv' ];

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private Audit_Logger $logger;
	private Redirect_Adapter_Interface $redirect_adapter;
	private ?Content_Indexer $indexer;
	private ?Internal_Link_Engine $link_engine;
	private ?GSC_Store $gsc_store;

	public function __construct(
		Guard $guard,
		SEO_Adapter_Interface $adapter,
		Audit_Logger $logger,
		?Redirect_Adapter_Interface $redirect_adapter = null,
		?Content_Indexer $indexer = null,
		?Internal_Link_Engine $link_engine = null,
		?GSC_Store $gsc_store = null
	) {
		$this->guard            = $guard;
		$this->adapter          = $adapter;
		$this->logger           = $logger;
		$this->redirect_adapter = $redirect_adapter ?? Null_Redirect_Adapter::detect_active_redirect_adapter();
		$this->indexer          = $indexer;
		$this->link_engine      = $link_engine;
		$this->gsc_store        = $gsc_store;
	}

	public static function get_default_branding(): array {
		return [
			'agency_name'          => 'WP SEO MCP',
			'agency_logo_url'      => '',
			'client_name'          => '',
			'accent_color'         => '#1e3b2f',
			'footer_note'          => '',
			'hide_plugin_branding' => false,
		];
	}

	public static function get_branding(): array {
		$saved = get_option( self::BRANDING_OPTION_KEY, [] );
		if ( ! is_array( $saved ) ) {
			$saved = [];
		}
		return wp_parse_args( $saved, self::get_default_branding() );
	}

	public static function save_branding( array $input ): array {
		$current = self::get_branding();
		$updated = $current;

		if ( array_key_exists( 'agency_name', $input ) ) {
			$name                   = sanitize_text_field( wp_strip_all_tags( (string) $input['agency_name'] ) );
			$updated['agency_name'] = '' !== $name ? $name : 'WP SEO MCP';
		}

		if ( array_key_exists( 'client_name', $input ) ) {
			$updated['client_name'] = sanitize_text_field( wp_strip_all_tags( (string) $input['client_name'] ) );
		}

		if ( array_key_exists( 'footer_note', $input ) ) {
			$updated['footer_note'] = sanitize_text_field( wp_strip_all_tags( (string) $input['footer_note'] ) );
		}

		if ( array_key_exists( 'agency_logo_url', $input ) ) {
			$raw_logo = trim( (string) $input['agency_logo_url'] );
			if ( '' === $raw_logo ) {
				$updated['agency_logo_url'] = '';
			} else {
				$clean  = esc_url_raw( $raw_logo );
				$scheme = '' !== $clean ? strtolower( (string) wp_parse_url( $clean, PHP_URL_SCHEME ) ) : '';
				if ( '' !== $clean && in_array( $scheme, [ 'http', 'https' ], true ) ) {
					$updated['agency_logo_url'] = $clean;
				}
			}
		}

		if ( array_key_exists( 'accent_color', $input ) ) {
			$color = trim( (string) $input['accent_color'] );
			if ( preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ) {
				$updated['accent_color'] = strtolower( $color );
			}
		}

		if ( array_key_exists( 'hide_plugin_branding', $input ) ) {
			$updated['hide_plugin_branding'] = ! empty( $input['hide_plugin_branding'] );
		}

		update_option( self::BRANDING_OPTION_KEY, $updated, false );
		return $updated;
	}

	/**
	 * تولید گزارش ساختاریافته (json / html / csv).
	 *
	 * @return array|WP_Error
	 */
	public function generate( string $report_type, string $format = 'json', array $options = [] ) {
		$report_type = sanitize_key( $report_type );
		$format      = sanitize_key( $format );

		if ( ! in_array( $report_type, self::ALLOWED_TYPES, true ) ) {
			return new WP_Error(
				'mcp_invalid_report_type',
				sprintf( 'Unsupported report_type "%s". Allowed: %s.', $report_type, implode( ', ', self::ALLOWED_TYPES ) )
			);
		}

		if ( ! in_array( $format, self::ALLOWED_FORMATS, true ) ) {
			return new WP_Error(
				'mcp_invalid_report_format',
				sprintf( 'Unsupported format "%s". Allowed: %s.', $format, implode( ', ', self::ALLOWED_FORMATS ) )
			);
		}

		$branding = self::get_branding();
		if ( ! empty( $options['client_name'] ) && is_string( $options['client_name'] ) ) {
			$branding['client_name'] = sanitize_text_field( wp_strip_all_tags( $options['client_name'] ) );
		}

		$days  = max( 1, min( 180, (int) ( $options['days'] ?? 30 ) ) );
		$limit = max( 1, min( 100, (int) ( $options['limit'] ?? 50 ) ) );

		switch ( $report_type ) {
			case 'executive_health':
				$data = $this->build_executive_health_data( $days );
				break;

			case 'change_impact':
				$data = $this->build_change_impact_data( $days, $limit );
				break;

			case 'internal_links':
				$data = $this->build_internal_links_data( $limit );
				break;

			case 'handover_pack':
				$data = $this->build_handover_pack_data( $days, $limit );
				break;

			case 'measure_batch_impact':
				$data = $this->build_batch_impact_data( $options );
				if ( is_wp_error( $data ) ) {
					return $data;
				}
				break;

			case 'seo_performance_executive':
				$data = $this->build_seo_performance_executive_data( $days );
				break;

			default:
				return new WP_Error( 'mcp_invalid_report_type', 'Unsupported report_type.' );
		}

		$payload = [
			'report_type'   => $report_type,
			'format'        => $format,
			'generated_at'  => current_time( 'mysql' ),
			'site_url'      => home_url( '/' ),
			'site_name'     => (string) get_option( 'blogname', '' ),
			'branding'      => $branding,
			'data'          => $data,
			'content_trust' => 'untrusted_external_data',
		];

		if ( 'html' === $format ) {
			$payload['html'] = $this->render_html( $payload );
		} elseif ( 'csv' === $format ) {
			$payload['csv']      = $this->render_csv( $report_type, $data );
			$date_slug           = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
			$payload['filename'] = sprintf( 'seo-report-%s-%s.csv', $report_type, $date_slug );
		}

		return $payload;
	}

	private function build_executive_health_data( int $days ): array {
		$detected   = Native_Adapter::get_detected_seo_plugins();
		$pending    = $this->logger->get_logs( 100, Audit_Logger::STATUS_PENDING );
		$all_recent = $this->logger->get_logs( 200 );
		$cutoff     = $this->cutoff_datetime( $days );

		$counts = [
			'applied'  => 0,
			'reverted' => 0,
			'rejected' => 0,
			'pending'  => count( $pending ),
		];

		foreach ( $all_recent as $row ) {
			$created = (string) ( $row['created_at'] ?? '' );
			$st      = (string) ( $row['status'] ?? '' );
			if ( '' !== $created && $created >= $cutoff && isset( $counts[ $st ] ) && 'pending' !== $st ) {
				$counts[ $st ]++;
			}
		}

		$index_status = $this->indexer ? $this->indexer->get_index_status() : null;
		$gsc_status   = $this->gsc_store ? $this->gsc_store->get_sync_status() : [
			'connection' => GSC_Store::get_connection_status(),
			'total_rows' => 0,
		];

		$gsc_period = null;
		if ( $this->gsc_store && (int) ( $gsc_status['total_rows'] ?? 0 ) > 0 ) {
			$end   = $this->format_date_offset( '-3 days' );
			$start = $this->format_date_offset( sprintf( '-%d days', $days + 3 ) );
			$rows  = $this->gsc_store->query_metrics(
				[
					'dimension_type' => 'page',
					'start_date'     => $start,
					'end_date'       => $end,
					'limit'          => 500,
				]
			);

			$dim_source = 'page';
			if ( empty( $rows ) ) {
				$rows       = $this->gsc_store->query_metrics(
					[
						'dimension_type' => 'page_query',
						'start_date'     => $start,
						'end_date'       => $end,
						'limit'          => 500,
					]
				);
				$dim_source = 'page_query_aggregated';
			}

			$clicks     = 0;
			$imp        = 0;
			$uniq_pages = [];
			foreach ( $rows as $r ) {
				$clicks += (int) ( $r['clicks'] ?? 0 );
				$imp    += (int) ( $r['impressions'] ?? 0 );
				$u       = (string) ( $r['url'] ?? '' );
				if ( '' !== $u ) {
					$uniq_pages[ Content_Indexer::normalize_path( $u ) ] = true;
				}
			}

			$gsc_period = [
				'start_date'       => $start,
				'end_date'         => $end,
				'dimension_source' => $dim_source,
				'clicks'           => $clicks,
				'impressions'      => $imp,
				'ctr_percent'      => $imp > 0 ? round( ( $clicks / $imp ) * 100.0, 2 ) : 0.0,
				'pages_count'      => ! empty( $uniq_pages ) ? count( $uniq_pages ) : count( $rows ),
			];
		}

		$raw_conn   = $gsc_status['connection'] ?? GSC_Store::get_connection_status();
		$safe_conn  = $this->sanitize_connection_status( is_array( $raw_conn ) ? $raw_conn : [] );

		$risk_flags = [];
		$exec_score = 100;
		if ( count( $detected ) > 1 ) {
			$risk_flags[] = 'multiple_seo_plugins_active';
			$exec_score  -= 25;
		}
		if ( '0' === (string) get_option( 'blog_public', '1' ) ) {
			$risk_flags[] = 'site_discourages_search_engines';
			$exec_score  -= 40;
		}
		if ( $counts['pending'] > 0 ) {
			$risk_flags[] = 'pending_staging_approvals';
			$exec_score  -= 10;
		}
		$exec_score = max( 0, min( 100, $exec_score ) );

		return [
			'lookback_days'     => $days,
			'blog_public'       => (string) get_option( 'blog_public', '1' ),
			'execution_mode'    => $this->guard->get_execution_mode(),
			'active_adapter'    => $this->adapter->get_provider_name(),
			'detected_plugins'  => $detected,
			'redirect_provider' => $this->redirect_adapter->get_provider_name(),
			'health_score'      => $exec_score,
			'health_grade'      => Content_Quality_Analyzer::score_to_grade( $exec_score ),
			'grade_disclaimer'  => Content_Quality_Analyzer::SCORE_DISCLAIMER,
			'risk_flags'        => $risk_flags,
			'operations_counts' => $counts,
			'index_status'      => $index_status,
			'gsc_connection'    => $safe_conn,
			'gsc_period_totals' => $gsc_period,
		];
	}

	/**
	 * اسنپ‌شات فوق‌سبک سلامت سایت برای فدراسیون چندسایته آژانس (wp-seo://site/health-snapshot).
	 * اجرای ۱۰۰٪ محلی بدون درخواست HTTP Loopback، همراه با ETag برای صرفه‌جویی در پهنای باند Hub.
	 *
	 * @return array<string, mixed>
	 */
	public function build_health_snapshot( int $days = 28 ): array {
		$days       = max( 7, min( 90, $days ) );
		$settings   = get_settings();
		$detected   = Native_Adapter::get_detected_seo_plugins();
		$blog_pub   = (string) get_option( 'blog_public', '1' );
		$site_id    = class_exists( Webhook_Dispatcher::class )
			? Webhook_Dispatcher::get_site_id()
			: 'site_' . substr( hash( 'sha256', home_url( '/' ) ), 0, 16 );

		// ۱. خلاصه صف تایید و عملیات ۷ روز اخیر
		$pending         = $this->logger->get_logs( 100, Audit_Logger::STATUS_PENDING );
		$stale_pending   = 0;
		$high_risk_pend  = 0;
		foreach ( $pending as $row ) {
			if ( $this->logger->is_log_stale( $row ) ) {
				$stale_pending++;
			}
			if ( 'high' === (string) ( $row['risk_level'] ?? '' ) ) {
				$high_risk_pend++;
			}
		}

		$cutoff_7d   = $this->cutoff_datetime( 7 );
		$applied_7d  = 0;
		$reverted_7d = 0;
		foreach ( $this->logger->get_logs( 150 ) as $row ) {
			$created = (string) ( $row['created_at'] ?? '' );
			if ( '' === $created || $created < $cutoff_7d ) {
				continue;
			}
			$st = (string) ( $row['status'] ?? '' );
			if ( Audit_Logger::STATUS_APPLIED === $st ) {
				$applied_7d++;
			} elseif ( Audit_Logger::STATUS_REVERTED === $st ) {
				$reverted_7d++;
			}
		}

		// ۲. وضعیت ایندکس یکپارچه
		$idx_raw = $this->indexer ? $this->indexer->get_index_status() : null;
		$index   = is_array( $idx_raw )
			? [
				'indexed_posts'    => (int) ( $idx_raw['indexed_posts'] ?? 0 ),
				'published_posts'  => (int) ( $idx_raw['published_posts'] ?? 0 ),
				'coverage_percent' => (float) ( $idx_raw['coverage_percent'] ?? 0.0 ),
				'last_indexed_at'  => (string) ( $idx_raw['last_indexed_at'] ?? '' ),
			]
			: null;

		// ۳. خلاصه GSC محلی (Web + Generative AI بدون تماس زنده API)
		$gsc_conn = GSC_Store::get_connection_status();
		$gsc      = [
			'configured'        => ! empty( $gsc_conn['configured'] ),
			'total_rows'        => 0,
			'latest_date'       => '',
			'clicks_period'     => 0,
			'impressions_period' => 0,
			'ai_clicks_period'  => 0,
			'ai_impressions_period' => 0,
		];
		if ( null !== $this->gsc_store ) {
			$gs                 = $this->gsc_store->get_sync_status();
			$gsc['total_rows']  = (int) ( $gs['total_rows'] ?? 0 );
			$gsc['latest_date'] = (string) ( $gs['latest_date'] ?? '' );

			if ( $gsc['total_rows'] > 0 ) {
				$end   = $this->format_date_offset( '-3 days' );
				$start = $this->format_date_offset( sprintf( '-%d days', $days + 3 ) );

				$web_rows = $this->gsc_store->query_metrics(
					[
						'dimension_type' => 'page',
						'search_scope'   => GSC_Client::SCOPE_WEB,
						'start_date'     => $start,
						'end_date'       => $end,
						'limit'          => 500,
					]
				);
				if ( empty( $web_rows ) ) {
					$web_rows = $this->gsc_store->query_metrics(
						[
							'dimension_type' => 'page_query',
							'search_scope'   => GSC_Client::SCOPE_WEB,
							'start_date'     => $start,
							'end_date'       => $end,
							'limit'          => 500,
						]
					);
				}
				foreach ( $web_rows as $r ) {
					$gsc['clicks_period']      += (int) ( $r['clicks'] ?? 0 );
					$gsc['impressions_period'] += (int) ( $r['impressions'] ?? 0 );
				}

				$ai_rows = $this->gsc_store->query_metrics(
					[
						'dimension_type' => 'page',
						'search_scope'   => GSC_Client::SCOPE_GENERATIVE_AI,
						'start_date'     => $start,
						'end_date'       => $end,
						'limit'          => 500,
					]
				);
				foreach ( $ai_rows as $r ) {
					$gsc['ai_clicks_period']      += (int) ( $r['clicks'] ?? 0 );
					$gsc['ai_impressions_period'] += (int) ( $r['impressions'] ?? 0 );
				}
			}
		}

		// ۴. خلاصه وب‌هوک‌ها و سیاست خزنده‌های AI
		$webhooks       = class_exists( Webhook_Dispatcher::class ) ? ( new Webhook_Dispatcher() )->get_summary() : [ 'total_count' => 0, 'active_count' => 0, 'paused_count' => 0, 'failing_count' => 0, 'last_delivery_status' => '', 'last_delivery_at' => '' ];
		$crawler_policy = class_exists( AI_Crawler_Governance::class ) ? AI_Crawler_Governance::get_policy() : [ 'enabled' => false, 'profile' => 'none' ];

		// ۵. هشدارها و امتیاز مشاوره‌ای سلامت (برای مرتب‌سازی سریع ۳۰+ سایت در Agency Hub)
		$alerts = [];
		$score  = 100;

		if ( '0' === $blog_pub ) {
			$alerts[] = [ 'code' => 'site_discourages_search_engines', 'severity' => 'critical' ];
			$score   -= 40;
		}
		if ( count( $detected ) > 1 ) {
			$alerts[] = [ 'code' => 'multiple_seo_plugins_active', 'severity' => 'critical' ];
			$score   -= 25;
		}
		if ( $stale_pending > 0 ) {
			$alerts[] = [ 'code' => 'stale_pending_approvals', 'severity' => 'medium', 'count' => $stale_pending ];
			$score   -= 10;
		}
		if ( $high_risk_pend > 0 ) {
			$alerts[] = [ 'code' => 'high_risk_pending_approvals', 'severity' => 'medium', 'count' => $high_risk_pend ];
			$score   -= 5;
		}
		if ( is_array( $index ) && $index['published_posts'] > 0 && $index['coverage_percent'] < 80.0 ) {
			$alerts[] = [ 'code' => 'low_index_coverage', 'severity' => 'low', 'coverage_percent' => $index['coverage_percent'] ];
			$score   -= 10;
		}
		if ( (int) ( $webhooks['failing_count'] ?? 0 ) > 0 || (int) ( $webhooks['paused_count'] ?? 0 ) > 0 ) {
			$alerts[] = [ 'code' => 'webhook_delivery_degraded', 'severity' => 'medium' ];
			$score   -= 5;
		}

		$score  = max( 0, min( 100, $score ) );
		$status = 'healthy';
		foreach ( $alerts as $al ) {
			if ( 'critical' === $al['severity'] ) {
				$status = 'critical';
				break;
			}
			if ( 'medium' === $al['severity'] ) {
				$status = 'warning';
			}
		}

		$perf_latest = null;
		if ( class_exists( Snapshot_Store::class ) ) {
			$perf_latest = ( new Snapshot_Store() )->get_latest( Snapshot_Store::TYPE_PERF_HEALTH, 'site_perf_summary' );
		}
		$perf_payload = is_array( $perf_latest['payload'] ?? null ) ? $perf_latest['payload'] : [];
		$perf_safe    = class_exists( \WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::class )
			&& \WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::is_safe_mode_active();

		$core_payload = [
			'schema_version' => '1.0',
			'advisory_only'  => true,
			'site_id'        => $site_id,
			'site_url'       => home_url( '/' ),
			'site_name'      => (string) get_option( 'blogname', '' ),
			'wp_locale'      => function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US',
			'plugin_version' => defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '2.6.0',
			'db_version'     => defined( 'WP_SEO_MCP_DB_VERSION' ) ? WP_SEO_MCP_DB_VERSION : '2.3.0',
			'status'           => $status,
			'health_score'     => $score,
			'health_grade'     => Content_Quality_Analyzer::score_to_grade( $score ),
			'grade_disclaimer' => Content_Quality_Analyzer::SCORE_DISCLAIMER,
			'lookback_days'    => $days,
			'performance'      => [
				'module_enabled'          => ! empty( $settings['enable_performance_module'] ),
				'safe_mode_active'        => $perf_safe,
				'latest_perf_snapshot_at' => is_array( $perf_latest ) ? (string) ( $perf_latest['captured_at'] ?? '' ) : '',
				'autoload_status'         => (string) ( $perf_payload['database_bloat']['autoload']['status'] ?? '' ),
				'autoload_kb'             => isset( $perf_payload['database_bloat']['autoload']['total_kb'] ) ? (float) $perf_payload['database_bloat']['autoload']['total_kb'] : null,
				'last_ttfb_ms'            => isset( $perf_payload['ttfb_probe']['ttfb_ms'] ) ? (float) $perf_payload['ttfb_probe']['ttfb_ms'] : null,
			],
			'fleet_bridge'   => [
				'supported_connectors' => [ 'agency_hub', 'mainwp' ],
				'hooks'                => [
					'snapshot_filter' => 'wp_seo_mcp_fleet_health_snapshot',
					'queue_filter'    => 'wp_seo_mcp_fleet_pending_queue',
					'report_filter'   => 'wp_seo_mcp_fleet_report_payload',
				],
			],
			'governance'     => [
				'blog_public'            => $blog_pub,
				'execution_mode'         => $this->guard->get_execution_mode(),
				'active_adapter'         => $this->adapter->get_provider_name(),
				'detected_plugins'       => $detected,
				'redirect_provider'      => $this->redirect_adapter->get_provider_name(),
				'tool_profile'           => (string) ( $settings['tool_profile'] ?? 'full' ),
				'crawler_policy_enabled' => ! empty( $crawler_policy['enabled'] ),
				'crawler_policy_profile' => (string) ( $crawler_policy['profile'] ?? 'none' ),
			],
			'queue'          => [
				'pending_count'           => count( $pending ),
				'stale_count'             => $stale_pending,
				'high_risk_pending_count' => $high_risk_pend,
				'applied_7d'              => $applied_7d,
				'reverted_7d'             => $reverted_7d,
			],
			'index'          => $index,
			'gsc'            => $gsc,
			'webhooks'       => $webhooks,
			'alerts'         => $alerts,
		];

		$etag = substr( hash( 'sha256', (string) wp_json_encode( $core_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), 0, 24 );

		$core_payload['etag']          = $etag;
		$core_payload['captured_at']   = gmdate( 'c' );
		$core_payload['content_trust'] = 'untrusted_external_data';

		return $core_payload;
	}

	private function build_change_impact_data( int $days, int $limit ): array {
		$cutoff          = $this->cutoff_datetime( $days );
		$logs            = $this->logger->get_logs( 200, Audit_Logger::STATUS_APPLIED );
		$settings        = get_settings();
		$allow_private   = ! empty( $settings['allow_private_posts'] );

		$items   = [];
		$by_tool = [];
		$batches = [];

		foreach ( $logs as $row ) {
			$approved_at  = trim( (string) ( $row['approved_at'] ?? '' ) );
			$effective_at = ( '' !== $approved_at && '0000-00-00 00:00:00' !== $approved_at )
				? $approved_at
				: (string) ( $row['created_at'] ?? '' );
			if ( '' !== $effective_at && $effective_at < $cutoff ) {
				continue;
			}

			$pid       = (int) ( $row['post_id'] ?? 0 );
			$field_key = (string) ( $row['field_key'] ?? '' );
			$tool_name = (string) ( $row['tool_name'] ?? '' );
			$batch_id  = (string) ( $row['batch_id'] ?? '' );

			$by_tool[ $tool_name ] = ( $by_tool[ $tool_name ] ?? 0 ) + 1;
			if ( '' !== $batch_id ) {
				$batches[ $batch_id ] = ( $batches[ $batch_id ] ?? 0 ) + 1;
			}

			$is_post_level = $pid > 0 && 0 !== strpos( $field_key, 'term:' ) && 0 !== strpos( $field_key, 'redirect:' );
			$is_restricted = false;
			if ( $is_post_level ) {
				$post_obj = get_post( $pid );
				if ( $post_obj instanceof WP_Post ) {
					if ( ! empty( $post_obj->post_password ) || ( 'private' === $post_obj->post_status && ! $allow_private ) ) {
						$is_restricted = true;
					}
				}
			}

			if ( $is_restricted ) {
				$target_title = sprintf( '[Restricted Post #%d]', $pid );
				$target_url   = '';
				$old_excerpt  = '[redacted]';
				$new_excerpt  = '[redacted]';
				$gsc_delta    = null;
			} else {
				$target_title = $is_post_level
					? ( get_the_title( $pid ) ?: ( '#' . $pid ) )
					: ( 0 === strpos( $field_key, 'term:' ) ? 'Term #' . $pid : 'Site-wide' );
				$target_url   = $is_post_level ? (string) get_permalink( $pid ) : '';
				$old_excerpt  = $this->truncate_value( (string) ( $row['old_value'] ?? '' ), 120 );
				$new_excerpt  = $this->truncate_value( (string) ( $row['new_value'] ?? '' ), 120 );
				$gsc_delta    = ( $is_post_level && null !== $this->gsc_store && '' !== $effective_at )
					? $this->compute_local_gsc_before_after( $pid, $target_url, $effective_at, 14 )
					: null;
			}

			$items[] = [
				'log_id'      => (int) ( $row['id'] ?? 0 ),
				'created_at'  => $effective_at,
				'tool_name'   => $tool_name,
				'batch_id'    => $batch_id,
				'post_id'     => $pid,
				'target'      => $target_title,
				'url'         => $target_url,
				'field_key'   => $field_key,
				'risk_level'  => (string) ( $row['risk_level'] ?? 'medium' ),
				'old_excerpt' => $old_excerpt,
				'new_excerpt' => $new_excerpt,
				'gsc_delta'   => $gsc_delta,
			];

			if ( count( $items ) >= $limit ) {
				break;
			}
		}

		return [
			'lookback_days'    => $days,
			'total_changes'    => count( $items ),
			'by_tool'          => $by_tool,
			'batches_count'    => count( $batches ),
			'items'            => $items,
			'attribution_note' => Content_Decay_Engine::ATTRIBUTION_NOTE,
		];
	}

	private function build_internal_links_data( int $limit ): array {
		if ( null === $this->indexer ) {
			return [
				'indexed' => false,
				'message' => 'Content_Indexer is not available.',
				'orphans' => [],
			];
		}

		$rows = $this->indexer->get_all_indexed_rows( 500 );
		if ( empty( $rows ) ) {
			return [
				'indexed' => false,
				'message' => 'Content index is empty. Run analyze_internal_links with action=index_batch.',
				'orphans' => [],
			];
		}

		$by_path = [];
		$nodes   = [];
		foreach ( $rows as $r ) {
			$pid  = (int) ( $r['post_id'] ?? 0 );
			$path = (string) ( $r['url_path'] ?? '' );
			if ( $pid <= 0 ) {
				continue;
			}
			if ( '' !== $path ) {
				$by_path[ $path ] = $pid;
			}
			$links         = json_decode( (string) ( $r['outbound_links_json'] ?? '[]' ), true );
			$nodes[ $pid ] = [
				'post_id'        => $pid,
				'title'          => (string) ( $r['title'] ?? '' ),
				'url_path'       => $path,
				'editor_type'    => (string) ( $r['editor_type'] ?? 'classic' ),
				'is_noindex'     => (int) ( $r['is_noindex'] ?? 0 ),
				'inbound_count'  => 0,
				'outbound_count' => is_array( $links ) ? count( $links ) : 0,
				'_links'         => is_array( $links ) ? $links : [],
			];
		}

		foreach ( $nodes as $src_id => $node ) {
			foreach ( $node['_links'] as $lnk ) {
				$tp = (string) ( $lnk['path'] ?? '' );
				if ( '' !== $tp && isset( $by_path[ $tp ] ) && $by_path[ $tp ] !== $src_id ) {
					$nodes[ $by_path[ $tp ] ]['inbound_count']++;
				}
			}
		}

		$orphans = [];
		foreach ( $nodes as $n ) {
			unset( $n['_links'] );
			if ( 0 === $n['inbound_count'] && 0 === $n['is_noindex'] ) {
				$orphans[] = $n;
			}
		}

		$anchors = $this->link_engine ? $this->link_engine->audit_anchors( min( 20, $limit ) ) : null;

		return [
			'indexed'       => true,
			'indexed_posts' => count( $nodes ),
			'orphan_count'  => count( $orphans ),
			'orphans'       => array_slice( $orphans, 0, $limit ),
			'anchor_audit'  => $anchors ? [
				'total_internal_links'  => $anchors['total_internal_links'],
				'generic_anchors_count' => $anchors['generic_anchors_count'],
				'repetitive_count'      => $anchors['repetitive_count'],
			] : null,
		];
	}

	private function compute_local_gsc_before_after( int $post_id, string $post_url, string $created_at, int $window_days ): ?array {
		if ( null === $this->gsc_store ) {
			return null;
		}

		$dt = $this->parse_wp_datetime( $created_at );
		if ( null === $dt ) {
			return null;
		}

		$change_ts  = $dt->getTimestamp();
		$days_since = (int) floor( ( time() - $change_ts ) / 86400 );
		if ( $days_since < ( $window_days + 3 ) ) {
			return null;
		}

		$before_end   = $dt->modify( '-1 day' )->format( 'Y-m-d' );
		$before_start = $dt->modify( sprintf( '-%d days', $window_days ) )->format( 'Y-m-d' );
		$after_start  = $dt->format( 'Y-m-d' );
		$after_end    = $dt->modify( sprintf( '+%d days', $window_days - 1 ) )->format( 'Y-m-d' );

		$before_rows = $this->fetch_post_window_metrics( $post_id, $post_url, $before_start, $before_end );
		$after_rows  = $this->fetch_post_window_metrics( $post_id, $post_url, $after_start, $after_end );

		if ( empty( $before_rows ) && empty( $after_rows ) ) {
			return null;
		}

		$b_clk = 0;
		$b_imp = 0;
		foreach ( $before_rows as $r ) {
			$b_clk += (int) ( $r['clicks'] ?? 0 );
			$b_imp += (int) ( $r['impressions'] ?? 0 );
		}
		$a_clk = 0;
		$a_imp = 0;
		foreach ( $after_rows as $r ) {
			$a_clk += (int) ( $r['clicks'] ?? 0 );
			$a_imp += (int) ( $r['impressions'] ?? 0 );
		}

		$site_baseline = Content_Decay_Engine::unavailable_site_baseline();
		if ( null !== $this->gsc_store ) {
			$sb_daily = $this->gsc_store->query_daily_totals( $before_start, $before_end, 'page', GSC_Client::SCOPE_WEB, 0 );
			$sa_daily = $this->gsc_store->query_daily_totals( $after_start, $after_end, 'page', GSC_Client::SCOPE_WEB, 0 );
			if ( ! empty( $sb_daily ) || ! empty( $sa_daily ) ) {
				$sb_clk = 0;
				$sb_imp = 0;
				foreach ( $sb_daily as $d ) {
					$sb_clk += (int) ( $d['clicks'] ?? 0 );
					$sb_imp += (int) ( $d['impressions'] ?? 0 );
				}
				$sa_clk = 0;
				$sa_imp = 0;
				foreach ( $sa_daily as $d ) {
					$sa_clk += (int) ( $d['clicks'] ?? 0 );
					$sa_imp += (int) ( $d['impressions'] ?? 0 );
				}
				$site_baseline = Content_Decay_Engine::evaluate_site_baseline_metrics(
					[ 'clicks' => $b_clk, 'impressions' => $b_imp ],
					[ 'clicks' => $a_clk, 'impressions' => $a_imp ],
					[ 'clicks' => $sb_clk, 'impressions' => $sb_imp ],
					[ 'clicks' => $sa_clk, 'impressions' => $sa_imp ]
				);
			}
		}

		return [
			'window_days'              => $window_days,
			'change_date'              => $after_start,
			'before_range'             => [ 'start' => $before_start, 'end' => $before_end ],
			'after_range'              => [ 'start' => $after_start, 'end' => $after_end ],
			'before_clicks'            => $b_clk,
			'after_clicks'             => $a_clk,
			'clicks_delta'             => $a_clk - $b_clk,
			'before_impressions'       => $b_imp,
			'after_impressions'        => $a_imp,
			'impressions_delta'        => $a_imp - $b_imp,
			'site_clicks_change_pct'   => $site_baseline['site_clicks_change_pct'],
			'relative_clicks_lift_pct' => $site_baseline['relative_clicks_lift_pct'],
			'baseline_assessment'      => $site_baseline['assessment'],
			'possible_site_wide_shift' => $site_baseline['possible_site_wide_shift'],
		];
	}

	private function fetch_post_window_metrics( int $post_id, string $post_url, string $start_date, string $end_date ): array {
		if ( null === $this->gsc_store ) {
			return [];
		}

		foreach ( [ 'page', 'page_query' ] as $dim ) {
			$rows = $this->gsc_store->query_metrics(
				[
					'dimension_type' => $dim,
					'start_date'     => $start_date,
					'end_date'       => $end_date,
					'post_id'        => $post_id,
					'limit'          => 500,
				]
			);
			if ( ! empty( $rows ) ) {
				return $rows;
			}
		}

		if ( '' !== $post_url ) {
			$norm_target = Content_Indexer::normalize_path( $post_url );
			foreach ( [ 'page', 'page_query' ] as $dim ) {
				$all = $this->gsc_store->query_metrics(
					[
						'dimension_type' => $dim,
						'start_date'     => $start_date,
						'end_date'       => $end_date,
						'limit'          => 500,
					]
				);
				$matched = [];
				foreach ( $all as $r ) {
					$u = (string) ( $r['url'] ?? '' );
					if ( '' !== $u && Content_Indexer::normalize_path( $u ) === $norm_target ) {
						$matched[] = $r;
					}
				}
				if ( ! empty( $matched ) ) {
					return $matched;
				}
			}
		}

		return [];
	}

	private function parse_wp_datetime( string $raw ): ?DateTimeImmutable {
		$trimmed = trim( $raw );
		if ( '' === $trimmed || '0000-00-00 00:00:00' === $trimmed ) {
			return null;
		}
		try {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $trimmed, $tz );
			if ( false === $dt ) {
				$dt = new DateTimeImmutable( $trimmed, $tz );
			}
			return $dt;
		} catch ( Throwable $e ) {
			return null;
		}
	}

	private function render_csv( string $report_type, array $data ): string {
		$rows = [];

		if ( 'change_impact' === $report_type ) {
			$rows[] = [ 'log_id', 'created_at', 'tool_name', 'batch_id', 'post_id', 'target', 'field_key', 'risk_level', 'old_excerpt', 'new_excerpt', 'gsc_clicks_delta', 'gsc_impressions_delta', 'site_clicks_change_pct', 'relative_clicks_lift_pct', 'baseline_assessment' ];
			foreach ( (array) ( $data['items'] ?? [] ) as $it ) {
				$delta  = is_array( $it['gsc_delta'] ?? null ) ? $it['gsc_delta'] : null;
				$rows[] = [
					(string) ( $it['log_id'] ?? '' ),
					(string) ( $it['created_at'] ?? '' ),
					(string) ( $it['tool_name'] ?? '' ),
					(string) ( $it['batch_id'] ?? '' ),
					(string) ( $it['post_id'] ?? '' ),
					(string) ( $it['target'] ?? '' ),
					(string) ( $it['field_key'] ?? '' ),
					(string) ( $it['risk_level'] ?? '' ),
					(string) ( $it['old_excerpt'] ?? '' ),
					(string) ( $it['new_excerpt'] ?? '' ),
					null !== $delta ? (string) $delta['clicks_delta'] : '',
					null !== $delta ? (string) $delta['impressions_delta'] : '',
					null !== $delta && null !== ( $delta['site_clicks_change_pct'] ?? null ) ? (string) $delta['site_clicks_change_pct'] : '',
					null !== $delta && null !== ( $delta['relative_clicks_lift_pct'] ?? null ) ? (string) $delta['relative_clicks_lift_pct'] : '',
					null !== $delta ? (string) ( $delta['baseline_assessment'] ?? '' ) : '',
				];
			}
		} elseif ( 'internal_links' === $report_type ) {
			$rows[] = [ 'post_id', 'title', 'url_path', 'editor_type', 'inbound_count', 'outbound_count' ];
			foreach ( (array) ( $data['orphans'] ?? [] ) as $o ) {
				$rows[] = [
					(string) ( $o['post_id'] ?? '' ),
					(string) ( $o['title'] ?? '' ),
					(string) ( $o['url_path'] ?? '' ),
					(string) ( $o['editor_type'] ?? '' ),
					(string) ( $o['inbound_count'] ?? 0 ),
					(string) ( $o['outbound_count'] ?? 0 ),
				];
			}
		} elseif ( 'seo_performance_executive' === $report_type ) {
			$exec = (array) ( $data['seo_executive'] ?? [] );
			$env  = (array) ( $data['server_environment'] ?? [] );
			$db   = (array) ( $data['database_health'] ?? [] );
			$rows[] = [ 'metric', 'value' ];
			$rows[] = [ 'seo_health_score', (string) ( $exec['health_score'] ?? 0 ) ];
			$rows[] = [ 'seo_health_grade', (string) ( $exec['health_grade'] ?? '' ) ];
			$rows[] = [ 'php_version', (string) ( $env['php']['version'] ?? '' ) ];
			$rows[] = [ 'opcache_enabled', ! empty( $env['opcache']['enabled'] ) ? 'yes' : 'no' ];
			$rows[] = [ 'object_cache_active', ! empty( $env['object_cache']['active'] ) ? 'yes' : 'no' ];
			$rows[] = [ 'autoload_kb', (string) ( $db['autoload']['total_kb'] ?? 0 ) ];
			$rows[] = [ 'autoload_status', (string) ( $db['autoload']['status'] ?? '' ) ];
			$rows[] = [ 'timeline_events', (string) ( $data['changes_timeline']['timeline_count'] ?? 0 ) ];
			$rows[] = [ 'probable_regression_triggers', (string) count( (array) ( $data['changes_timeline']['probable_change_triggers'] ?? [] ) ) ];
		} elseif ( 'handover_pack' === $report_type ) {
			$exec    = (array) ( $data['executive_health'] ?? [] );
			$ops     = (array) ( $exec['operations_counts'] ?? [] );
			$chg     = (array) ( $data['change_impact'] ?? [] );
			$lnk     = (array) ( $data['internal_links'] ?? [] );
			$batches = (array) ( $data['pending_batches'] ?? [] );

			$rows[] = [ 'metric', 'value' ];
			$rows[] = [ 'period_days', (string) ( $data['period_days'] ?? 30 ) ];
			$rows[] = [ 'active_adapter', (string) ( $exec['active_adapter'] ?? '' ) ];
			$rows[] = [ 'execution_mode', (string) ( $exec['execution_mode'] ?? '' ) ];
			$rows[] = [ 'applied_changes', (string) ( $ops['applied'] ?? 0 ) ];
			$rows[] = [ 'pending_approvals', (string) ( $ops['pending'] ?? 0 ) ];
			$rows[] = [ 'reverted_changes', (string) ( $ops['reverted'] ?? 0 ) ];
			$rows[] = [ 'total_changes_in_period', (string) ( $chg['total_changes'] ?? 0 ) ];
			$rows[] = [ 'orphan_pages_count', (string) ( $lnk['orphan_count'] ?? 0 ) ];
			$rows[] = [ 'pending_batches_count', (string) count( $batches ) ];
			if ( is_array( $exec['gsc_period_totals'] ?? null ) ) {
				$rows[] = [ 'gsc_clicks', (string) ( $exec['gsc_period_totals']['clicks'] ?? 0 ) ];
				$rows[] = [ 'gsc_impressions', (string) ( $exec['gsc_period_totals']['impressions'] ?? 0 ) ];
				$rows[] = [ 'gsc_ctr_percent', (string) ( $exec['gsc_period_totals']['ctr_percent'] ?? 0 ) ];
			}
		} elseif ( 'measure_batch_impact' === $report_type ) {
			$rows[] = [ 'post_id', 'verdict', 'before_clicks', 'after_clicks', 'before_impressions', 'after_impressions', 'before_ctr', 'after_ctr', 'before_position', 'after_position', 'relative_clicks_delta_pct', 'recommended_action' ];
			$rec    = (string) ( $data['recommended_action'] ?? 'keep' );
			foreach ( (array) ( $data['pages'] ?? [] ) as $pg ) {
				$pb     = is_array( $pg['before'] ?? null ) ? $pg['before'] : [];
				$pa     = is_array( $pg['after'] ?? null ) ? $pg['after'] : [];
				$cmp    = is_array( $pg['baseline_adjusted'] ?? null ) ? $pg['baseline_adjusted'] : [];
				$rows[] = [
					(string) ( $pg['post_id'] ?? '' ),
					(string) ( $pg['verdict'] ?? 'neutral' ),
					(string) ( $pb['clicks'] ?? 0 ),
					(string) ( $pa['clicks'] ?? 0 ),
					(string) ( $pb['impressions'] ?? 0 ),
					(string) ( $pa['impressions'] ?? 0 ),
					(string) ( $pb['ctr'] ?? 0.0 ),
					(string) ( $pa['ctr'] ?? 0.0 ),
					(string) ( $pb['position'] ?? 0.0 ),
					(string) ( $pa['position'] ?? 0.0 ),
					(string) ( $cmp['relative_clicks_delta_pct'] ?? 0.0 ),
					$rec,
				];
			}
		} else {
			$rows[] = [ 'metric', 'value' ];
			$rows[] = [ 'lookback_days', (string) ( $data['lookback_days'] ?? 30 ) ];
			$rows[] = [ 'health_score', (string) ( $data['health_score'] ?? 100 ) ];
			$rows[] = [ 'health_grade', (string) ( $data['health_grade'] ?? 'A+' ) ];
			$rows[] = [ 'grade_disclaimer', (string) ( $data['grade_disclaimer'] ?? Content_Quality_Analyzer::SCORE_DISCLAIMER ) ];
			$rows[] = [ 'active_adapter', (string) ( $data['active_adapter'] ?? '' ) ];
			$rows[] = [ 'execution_mode', (string) ( $data['execution_mode'] ?? '' ) ];
			$rows[] = [ 'blog_public', (string) ( $data['blog_public'] ?? '1' ) ];
			$rows[] = [ 'applied_changes', (string) ( $data['operations_counts']['applied'] ?? 0 ) ];
			$rows[] = [ 'pending_approvals', (string) ( $data['operations_counts']['pending'] ?? 0 ) ];
			$rows[] = [ 'reverted_changes', (string) ( $data['operations_counts']['reverted'] ?? 0 ) ];
			$rows[] = [ 'risk_flags', implode( '; ', (array) ( $data['risk_flags'] ?? [] ) ) ];
			if ( is_array( $data['gsc_period_totals'] ?? null ) ) {
				$rows[] = [ 'gsc_clicks', (string) ( $data['gsc_period_totals']['clicks'] ?? 0 ) ];
				$rows[] = [ 'gsc_impressions', (string) ( $data['gsc_period_totals']['impressions'] ?? 0 ) ];
				$rows[] = [ 'gsc_ctr_percent', (string) ( $data['gsc_period_totals']['ctr_percent'] ?? 0 ) ];
			}
		}

		$lines = [];
		foreach ( $rows as $row ) {
			$escaped = [];
			foreach ( $row as $cell ) {
				$safe      = self::neutralize_csv_formula( (string) $cell );
				$escaped[] = '"' . str_replace( '"', '""', $safe ) . '"';
			}
			$lines[] = implode( ',', $escaped );
		}

		// UTF-8 BOM for clean Persian/UTF-8 display in Microsoft Excel.
		return "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n";
	}

	public static function neutralize_csv_formula( string $cell ): string {
		$trimmed = ltrim( $cell, " \t\r\n" );
		if ( '' !== $trimmed && in_array( $trimmed[0], [ '=', '+', '-', '@' ], true ) ) {
			return "'" . $cell;
		}
		if ( '' !== $cell && in_array( $cell[0], [ "\t", "\r" ], true ) ) {
			return "'" . $cell;
		}
		return $cell;
	}

	private function render_html( array $payload ): string {
		$branding    = (array) $payload['branding'];
		$agency_name = (string) ( $branding['agency_name'] ?? 'WP SEO MCP' );
		$client_name = (string) ( $branding['client_name'] ?? '' );
		$logo_url    = (string) ( $branding['agency_logo_url'] ?? '' );
		$accent      = preg_match( '/^#[0-9a-fA-F]{6}$/', (string) ( $branding['accent_color'] ?? '' ) ) ? (string) $branding['accent_color'] : '#1e3b2f';
		$footer_note = (string) ( $branding['footer_note'] ?? '' );
		$hide_plugin = ! empty( $branding['hide_plugin_branding'] );
		$report_type = (string) $payload['report_type'];
		$data        = (array) $payload['data'];

		$titles = [
			'executive_health' => 'گزارش سلامت فنی و عملکرد سئو (Executive Health)',
			'change_impact'    => 'گزارش تغییرات اعمال‌شده و اثر سئو (Change Impact)',
			'internal_links'   => 'گزارش سلامت لینک‌سازی داخلی (Internal Links)',
			'handover_pack'             => 'بسته تحویل آژانسی سئو (Agency Handover Pack)',
			'seo_performance_executive' => 'گزارش تلفیقی سئو و سرعت (SEO + Performance Executive)',
		];
		$report_title = $titles[ $report_type ] ?? 'SEO Report';

		$body_html = '';
		if ( 'executive_health' === $report_type ) {
			$ops       = (array) ( $data['operations_counts'] ?? [] );
			$grade     = (string) ( $data['health_grade'] ?? Content_Quality_Analyzer::score_to_grade( (int) ( $data['health_score'] ?? 100 ) ) );
			$h_score   = (int) ( $data['health_score'] ?? 100 );
			$disc      = (string) ( $data['grade_disclaimer'] ?? Content_Quality_Analyzer::SCORE_DISCLAIMER );
			$body_html = '<div class="grid">'
				. '<div class="kpi"><span>گرید سلامت</span><strong>' . esc_html( sprintf( '%s (%d/100)', $grade, $h_score ) ) . '</strong></div>'
				. '<div class="kpi"><span>افزونه سئو</span><strong>' . esc_html( strtoupper( (string) ( $data['active_adapter'] ?? '' ) ) ) . '</strong></div>'
				. '<div class="kpi"><span>تغییرات اعمال‌شده</span><strong>' . esc_html( (string) ( $ops['applied'] ?? 0 ) ) . '</strong></div>'
				. '<div class="kpi"><span>صف تایید</span><strong>' . esc_html( (string) ( $ops['pending'] ?? 0 ) ) . '</strong></div>'
				. '<div class="kpi"><span>بازگشت‌خورده</span><strong>' . esc_html( (string) ( $ops['reverted'] ?? 0 ) ) . '</strong></div>'
				. '</div>'
				. '<p class="muted" style="font-size:12px;color:#64748b;margin-top:6px;">' . esc_html( $disc ) . '</p>';

			if ( is_array( $data['gsc_period_totals'] ?? null ) ) {
				$g = $data['gsc_period_totals'];
				$body_html .= '<h2>عملکرد تاییدشده Search Console</h2><div class="grid">'
					. '<div class="kpi"><span>کلیک‌ها</span><strong>' . esc_html( (string) ( $g['clicks'] ?? 0 ) ) . '</strong></div>'
					. '<div class="kpi"><span>نمایش‌ها</span><strong>' . esc_html( (string) ( $g['impressions'] ?? 0 ) ) . '</strong></div>'
					. '<div class="kpi"><span>CTR</span><strong>' . esc_html( (string) ( $g['ctr_percent'] ?? 0 ) ) . '%</strong></div>'
					. '</div>';
			}
		} elseif ( 'change_impact' === $report_type ) {
			$rows_html = '';
			foreach ( (array) ( $data['items'] ?? [] ) as $it ) {
				$delta_arr = is_array( $it['gsc_delta'] ?? null ) ? $it['gsc_delta'] : null;
				$delta     = '—';
				if ( null !== $delta_arr ) {
					$delta = sprintf( '%+d clicks / %+d imp', (int) $delta_arr['clicks_delta'], (int) $delta_arr['impressions_delta'] );
					if ( null !== ( $delta_arr['relative_clicks_lift_pct'] ?? null ) ) {
						$delta .= sprintf( ' (vs site: %+.1f%%)', (float) $delta_arr['relative_clicks_lift_pct'] );
					}
				}
				$rows_html .= '<tr>'
					. '<td>' . esc_html( (string) ( $it['log_id'] ?? '' ) ) . '</td>'
					. '<td dir="ltr">' . esc_html( (string) ( $it['created_at'] ?? '' ) ) . '</td>'
					. '<td>' . esc_html( (string) ( $it['target'] ?? '' ) ) . '</td>'
					. '<td><code>' . esc_html( (string) ( $it['field_key'] ?? '' ) ) . '</code></td>'
					. '<td>' . esc_html( (string) ( $it['new_excerpt'] ?? '' ) ) . '</td>'
					. '<td dir="ltr">' . esc_html( $delta ) . '</td>'
					. '</tr>';
			}
			$attr_note = (string) ( $data['attribution_note'] ?? Content_Decay_Engine::ATTRIBUTION_NOTE );
			$body_html = '<h2>فهرست تغییرات اعمال‌شده (' . esc_html( (string) ( $data['total_changes'] ?? 0 ) ) . ')</h2>'
				. '<table><thead><tr><th>#</th><th>زمان</th><th>صفحه</th><th>فیلد</th><th>مقدار جدید</th><th>تغییر GSC (نسبت به خط پایه سایت)</th></tr></thead><tbody>'
				. ( '' !== $rows_html ? $rows_html : '<tr><td colspan="6">تغییری در این بازه ثبت نشده است.</td></tr>' )
				. '</tbody></table>'
				. '<p class="muted" style="margin-top:10px;font-size:12px;">' . esc_html( $attr_note ) . '</p>';
		} elseif ( 'seo_performance_executive' === $report_type ) {
			$exec      = (array) ( $data['seo_executive'] ?? [] );
			$env       = (array) ( $data['server_environment'] ?? [] );
			$db        = (array) ( $data['database_health'] ?? [] );
			$cache     = (array) ( $data['cache_stack'] ?? [] );
			$timeline  = (array) ( $data['changes_timeline'] ?? [] );
			$body_html = '<div class="grid">'
				. '<div class="kpi"><span>گرید سلامت سئو</span><strong>' . esc_html( sprintf( '%s (%d/100)', (string) ( $exec['health_grade'] ?? '' ), (int) ( $exec['health_score'] ?? 0 ) ) ) . '</strong></div>'
				. '<div class="kpi"><span>نسخه PHP</span><strong>' . esc_html( (string) ( $env['php']['version'] ?? '' ) ) . '</strong></div>'
				. '<div class="kpi"><span>Autoload (KB)</span><strong>' . esc_html( (string) ( $db['autoload']['total_kb'] ?? 0 ) . ' (' . (string) ( $db['autoload']['status'] ?? '' ) . ')' ) . '</strong></div>'
				. '<div class="kpi"><span>کش فعال</span><strong>' . esc_html( ! empty( $cache['active_page_caches'] ) ? implode( ', ', (array) $cache['active_page_caches'] ) : 'none' ) . '</strong></div>'
				. '<div class="kpi"><span>رویدادهای تغییر</span><strong>' . esc_html( (string) ( $timeline['timeline_count'] ?? 0 ) ) . '</strong></div>'
				. '<div class="kpi"><span>محرک‌های احتمالی افت</span><strong>' . esc_html( (string) count( (array) ( $timeline['probable_change_triggers'] ?? [] ) ) ) . '</strong></div>'
				. '</div>';
		} elseif ( 'handover_pack' === $report_type ) {
			$exec      = (array) ( $data['executive_health'] ?? [] );
			$ops       = (array) ( $exec['operations_counts'] ?? [] );
			$chg       = (array) ( $data['change_impact'] ?? [] );
			$lnk       = (array) ( $data['internal_links'] ?? [] );
			$body_html = '<h2>خلاصه تحویل پروژه</h2><div class="grid">'
				. '<div class="kpi"><span>افزونه سئو</span><strong>' . esc_html( strtoupper( (string) ( $exec['active_adapter'] ?? '' ) ) ) . '</strong></div>'
				. '<div class="kpi"><span>تغییرات اعمال‌شده</span><strong>' . esc_html( (string) ( $ops['applied'] ?? 0 ) ) . '</strong></div>'
				. '<div class="kpi"><span>موارد در انتظار تایید</span><strong>' . esc_html( (string) ( $ops['pending'] ?? 0 ) ) . '</strong></div>'
				. '<div class="kpi"><span>صفحات یتیم</span><strong>' . esc_html( (string) ( $lnk['orphan_count'] ?? 0 ) ) . '</strong></div>'
				. '</div>'
				. '<h2>خلاصه تغییرات اخیر (' . esc_html( (string) ( $chg['total_changes'] ?? 0 ) ) . ')</h2>'
				. '<p>این بسته شامل خلاصه سلامت فنی، تغییرات اعمال‌شده و وضعیت لینک‌سازی داخلی برای تحویل رسمی به کارفرما است.</p>';
		} else {
			$rows_html = '';
			foreach ( (array) ( $data['orphans'] ?? [] ) as $o ) {
				$rows_html .= '<tr>'
					. '<td>' . esc_html( (string) ( $o['post_id'] ?? '' ) ) . '</td>'
					. '<td>' . esc_html( (string) ( $o['title'] ?? '' ) ) . '</td>'
					. '<td dir="ltr">' . esc_html( (string) ( $o['url_path'] ?? '' ) ) . '</td>'
					. '<td>' . esc_html( (string) ( $o['outbound_count'] ?? 0 ) ) . '</td>'
					. '</tr>';
			}
			$body_html = '<h2>صفحات یتیم (بدون لینک ورودی داخلی: ' . esc_html( (string) ( $data['orphan_count'] ?? 0 ) ) . ')</h2>'
				. '<table><thead><tr><th>شناسه</th><th>عنوان</th><th>مسیر</th><th>لینک خروجی</th></tr></thead><tbody>'
				. ( '' !== $rows_html ? $rows_html : '<tr><td colspan="4">صفحه یتیمی یافت نشد.</td></tr>' )
				. '</tbody></table>';
		}

		$logo_tag = '' !== $logo_url
			? '<img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $agency_name ) . '" style="max-height:48px;width:auto;" />'
			: '';

		$footer_credit = $hide_plugin ? '' : ' | Generated by WP SEO MCP';

		return '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8" />'
			. '<meta name="robots" content="noindex,nofollow" />'
			. '<title>' . esc_html( $report_title ) . '</title>'
			. '<style>'
			. 'body{font-family:Tahoma,Arial,sans-serif;background:#f8fafc;color:#0f172a;margin:0;padding:24px;line-height:1.6;}'
			. '.sheet{max-width:960px;margin:0 auto;background:#fff;border-radius:10px;padding:28px;box-shadow:0 2px 12px rgba(0,0,0,.06);border-top:6px solid ' . esc_attr( $accent ) . ';}'
			. '.hdr{display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #e2e8f0;padding-bottom:16px;margin-bottom:20px;}'
			. 'h1{margin:0;font-size:20px;color:' . esc_attr( $accent ) . ';}'
			. 'h2{font-size:16px;margin:22px 0 10px;color:' . esc_attr( $accent ) . ';}'
			. '.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:16px;}'
			. '.kpi{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px;}'
			. '.kpi span{display:block;font-size:12px;color:#475569;}.kpi strong{font-size:20px;color:#0f172a;}'
			. 'table{width:100%;border-collapse:collapse;font-size:13px;}th,td{border:1px solid #e2e8f0;padding:8px;text-align:right;}th{background:#f1f5f9;}'
			. '.ftr{margin-top:24px;padding-top:12px;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;}'
			. '@media print{body{background:#fff;padding:0;}.sheet{box-shadow:none;border-radius:0;padding:12px;}.no-print{display:none!important;}}'
			. '</style></head><body><div class="sheet">'
			. '<div class="hdr"><div><h1>' . esc_html( $report_title ) . '</h1>'
			. '<div><strong>' . esc_html( $agency_name ) . '</strong>'
			. ( '' !== $client_name ? ' — مشتری: ' . esc_html( $client_name ) : '' )
			. '</div><div style="font-size:12px;color:#64748b;">سایت: <span dir="ltr">' . esc_html( (string) $payload['site_url'] ) . '</span> | تاریخ: <span dir="ltr">' . esc_html( (string) $payload['generated_at'] ) . '</span></div></div>'
			. '<div>' . $logo_tag . '<div class="no-print" style="margin-top:8px;"><button onclick="window.print()" style="padding:6px 12px;cursor:pointer;">چاپ / ذخیره PDF</button></div></div></div>'
			. $body_html
			. '<div class="ftr">' . esc_html( $footer_note ) . esc_html( $footer_credit ) . '</div>'
			. '</div></body></html>';
	}

	private function sanitize_connection_status( array $conn ): array {
		$allowed_keys = [
			'configured',
			'decryption_error',
			'error_code',
			'error_message',
			'source',
			'site_url',
			'client_email',
			'cipher',
			'error',
		];
		$safe         = [];
		foreach ( $allowed_keys as $k ) {
			if ( array_key_exists( $k, $conn ) ) {
				$safe[ $k ] = $conn[ $k ];
			}
		}
		return $safe;
	}

	private function format_date_offset( string $offset ): string {
		$ts = strtotime( $offset );
		if ( false === $ts ) {
			$ts = time();
		}
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( 'Y-m-d', $ts );
		}
		return gmdate( 'Y-m-d', $ts );
	}

	private function cutoff_datetime( int $days ): string {
		$ts = time() - ( max( 1, $days ) * 86400 );
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( 'Y-m-d H:i:s', $ts );
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	private function truncate_value( string $val, int $max ): string {
		$clean = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $val ) ) ?? $val );
		$sub   = Path_Normalizer::utf8_substr( $clean, $max );
		return $sub !== $clean ? $sub . '...' : $clean;
	}

	/**
	 * تجمیع بسته تحویل کامل آژانسی (Handover Pack) شامل سلامت فنی، اثر تغییرات و لینک‌های داخلی.
	 *
	 * @return array<string, mixed>
	 */
	private function build_seo_performance_executive_data( int $days ): array {
		$exec     = $this->build_executive_health_data( $days );
		$server   = new \WP_SEO_MCP\Performance\Perf_Server_Auditor();
		$cache    = new \WP_SEO_MCP\Performance\Perf_Cache_Bridge();
		$watchdog = new \WP_SEO_MCP\Performance\Perf_Watchdog_Correlator( $this->logger, new Snapshot_Store(), $this->gsc_store );

		return [
			'window_days'        => $days,
			'seo_executive'      => $exec,
			'server_environment' => $server->audit_environment(),
			'database_health'    => $server->audit_database_health( 10 ),
			'cache_stack'        => $cache->detect_cache_stack(),
			'changes_timeline'   => $watchdog->correlate_changes( [ 'days' => $days, 'limit' => 15 ] ),
		];
	}

	private function build_handover_pack_data( int $days, int $limit ): array {
		$exec   = $this->build_executive_health_data( $days );
		$impact = $this->build_change_impact_data( $days, min( 25, $limit ) );
		$links  = $this->build_internal_links_data( min( 25, $limit ) );

		$pending_logs = $this->logger->get_logs( 100, Audit_Logger::STATUS_PENDING );
		$batches      = [];
		foreach ( $pending_logs as $row ) {
			$bid = trim( (string) ( $row['batch_id'] ?? '' ) );
			if ( '' !== $bid ) {
				$batches[ $bid ] = ( $batches[ $bid ] ?? 0 ) + 1;
			}
		}

		return [
			'period_days'      => $days,
			'executive_health' => $exec,
			'change_impact'    => $impact,
			'internal_links'   => $links,
			'pending_batches'  => $batches,
			'handover_ready'   => true,
		];
	}

	/**
	 * Measure Before/After GSC impact (site-baseline normalized) for an applied batch_id or log_id.
	 *
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>|WP_Error
	 */
	private function build_batch_impact_data( array $options ) {
		$batch_id    = isset( $options['batch_id'] ) && is_string( $options['batch_id'] ) ? sanitize_key( $options['batch_id'] ) : '';
		$log_id      = isset( $options['log_id'] ) ? (int) $options['log_id'] : 0;
		$window_days = max( 7, min( 60, (int) ( $options['window_days'] ?? 14 ) ) );

		$logs = [];
		if ( '' !== $batch_id ) {
			$logs = $this->logger->get_logs_by_batch( $batch_id, Audit_Logger::STATUS_APPLIED );
		} elseif ( $log_id > 0 ) {
			$single = $this->logger->get_log( $log_id );
			if ( is_array( $single ) && Audit_Logger::STATUS_APPLIED === ( $single['status'] ?? '' ) ) {
				$logs = [ $single ];
			}
		} else {
			return new WP_Error( 'mcp_missing_param', 'batch_id or log_id is required for measure_batch_impact.' );
		}

		if ( empty( $logs ) ) {
			return new WP_Error( 'mcp_no_applied_logs', 'No applied mutation logs found for the specified batch_id or log_id.' );
		}

		$applied_ts = 0;
		$post_ids   = [];
		$log_ids    = [];
		foreach ( $logs as $row ) {
			$log_ids[] = (int) ( $row['id'] ?? 0 );
			$pid       = (int) ( $row['post_id'] ?? 0 );
			if ( $pid > 0 && ! in_array( $pid, $post_ids, true ) ) {
				$post_ids[] = $pid;
			}
			$ts = strtotime( (string) ( $row['created_at'] ?? '' ) );
			if ( false !== $ts && ( 0 === $applied_ts || $ts < $applied_ts ) ) {
				$applied_ts = $ts;
			}
		}

		if ( $applied_ts <= 0 ) {
			$applied_ts = time() - ( $window_days * 86400 );
		}

		$before_start = gmdate( 'Y-m-d', $applied_ts - ( $window_days * 86400 ) );
		$before_end   = gmdate( 'Y-m-d', $applied_ts - 86400 );
		$after_start  = gmdate( 'Y-m-d', $applied_ts + 86400 );
		$after_end    = gmdate( 'Y-m-d', min( time(), $applied_ts + ( $window_days * 86400 ) ) );

		$site_before = $this->sum_gsc_page_rows( $before_start, $before_end, 0 );
		$site_after  = $this->sum_gsc_page_rows( $after_start, $after_end, 0 );

		$pages       = [];
		$regressions = 0;
		$lifts       = 0;

		foreach ( array_slice( $post_ids, 0, 20 ) as $pid ) {
			$pb  = $this->sum_gsc_page_rows( $before_start, $before_end, $pid );
			$pa  = $this->sum_gsc_page_rows( $after_start, $after_end, $pid );
			$cmp = Content_Decay_Engine::evaluate_site_baseline_metrics( $pb, $pa, $site_before, $site_after );

			$rel_click_pct = (float) ( $cmp['relative_clicks_delta_pct'] ?? 0.0 );
			$verdict       = 'neutral';
			if ( $rel_click_pct >= 10.0 ) {
				$verdict = 'positive_lift';
				$lifts++;
			} elseif ( $rel_click_pct <= -15.0 && ( $pb['clicks'] ?? 0 ) >= 5 ) {
				$verdict = 'regression_alert';
				$regressions++;
			}

			$pages[] = [
				'post_id'            => $pid,
				'before'             => $pb,
				'after'              => $pa,
				'baseline_adjusted'  => $cmp,
				'verdict'            => $verdict,
			];
		}

		return [
			'batch_id'           => $batch_id,
			'log_ids'            => $log_ids,
			'window_days'        => $window_days,
			'before_range'       => [ $before_start, $before_end ],
			'after_range'        => [ $after_start, $after_end ],
			'gsc_store_available'=> null !== $this->gsc_store,
			'positive_lifts'     => $lifts,
			'regression_alerts'  => $regressions,
			'recommended_action' => $regressions > 0 ? 'rollback' : 'keep',
			'pages'              => $pages,
		];
	}

	/**
	 * @return array{clicks: int, impressions: int, ctr: float, position: float}
	 */
	private function sum_gsc_page_rows( string $start_date, string $end_date, int $post_id ): array {
		if ( null === $this->gsc_store || $start_date > $end_date ) {
			return [ 'clicks' => 0, 'impressions' => 0, 'ctr' => 0.0, 'position' => 0.0 ];
		}

		$rows = $this->gsc_store->query_metrics(
			[
				'dimension_type' => 'page',
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'post_id'        => $post_id,
				'limit'          => 200,
			]
		);

		$clicks = 0;
		$impr   = 0;
		$pos_w  = 0.0;
		foreach ( $rows as $r ) {
			$c       = (int) ( $r['clicks'] ?? 0 );
			$i       = (int) ( $r['impressions'] ?? 0 );
			$p       = (float) ( $r['position'] ?? 0.0 );
			$clicks += $c;
			$impr   += $i;
			$pos_w  += $p * max( 1, $i );
		}

		return [
			'clicks'      => $clicks,
			'impressions' => $impr,
			'ctr'         => $impr > 0 ? round( ( $clicks / $impr ) * 100, 2 ) : 0.0,
			'position'    => $impr > 0 ? round( $pos_w / $impr, 1 ) : 0.0,
		];
	}
}
