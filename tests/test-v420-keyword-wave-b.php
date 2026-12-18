<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\BYOK_Provider_Manager;
use WP_SEO_MCP\Integrations\Competitor_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\DataForSEO_Provider;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Keyword_Research;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

function run_v420_keyword_wave_b_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page', 'product' ],
	] );

	Webhook_Dispatcher::set_dns_resolver(
		static function ( string $host ): array {
			$h = strtolower( $host );
			if ( in_array( $h, [ 'internal.corp', 'metadata.google.internal' ], true ) ) {
				return [ '127.0.0.1' ];
			}
			return [ '93.184.216.34' ];
		}
	);

	$adapter       = new Native_Adapter();
	$auth          = new Auth();
	$guard         = new Guard( $auth, $adapter );
	$indexer       = new Content_Indexer( $guard, $adapter );
	$gsc           = new GSC_Store();
	$preflight     = new Preflight_Analyzer( $adapter, $guard, $indexer, $gsc );
	$rendered_tool = new Tool_Rendered_Content( $guard, $adapter );
	$comp_engine   = new Competitor_Intelligence_Engine( $guard, $adapter, $rendered_tool );
	$engine        = new Keyword_Intelligence_Engine( $gsc, $indexer, $adapter, $preflight, $comp_engine );
	$byok_manager  = new BYOK_Provider_Manager();
	$byok_manager->register_provider( new DataForSEO_Provider() );
	$tool          = new Tool_Keyword_Research( $guard, $engine, $byok_manager );

	// -------------------------------------------------------------------------
	// 1. Schema registration for analyze_cluster
	// -------------------------------------------------------------------------
	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs   = $registry->get_definitions();
	$kr_def = null;
	foreach ( $defs as $d ) {
		if ( 'research_keywords' === ( $d['name'] ?? '' ) ) {
			$kr_def = $d;
			break;
		}
	}
	test_assert_true( null !== $kr_def, 'WB.1: research_keywords tool registered' );
	$action_enum = (array) ( $kr_def['inputSchema']['properties']['action']['enum'] ?? [] );
	test_assert_true( in_array( 'analyze_cluster', $action_enum, true ), 'WB.2: analyze_cluster present in action enum' );
	test_assert_true( isset( $kr_def['inputSchema']['properties']['keyword'], $kr_def['inputSchema']['properties']['competitor_urls'], $kr_def['inputSchema']['properties']['include_depth2'], $kr_def['inputSchema']['properties']['include_serp'] ), 'WB.3: analyze_cluster schema properties registered' );

	// Missing keyword error
	$err_missing = $tool->handle( [ 'action' => 'analyze_cluster' ] );
	test_assert_true( is_wp_error( $err_missing ) && 'mcp_missing_keyword' === $err_missing->get_error_code(), 'WB.4: Missing keyword returns mcp_missing_keyword WP_Error' );

	// -------------------------------------------------------------------------
	// Seed site posts, Content_Indexer, WooCommerce product & GSC metrics
	// -------------------------------------------------------------------------
	$GLOBALS['wp_test_posts'][7101] = new WP_Post( [
		'ID'           => 7101,
		'post_title'   => 'راهنمای کامل ورزش در خانه',
		'post_content' => '<h1>نکات تمرین خانگی</h1><p>معرفی تجهیزات ورزشی خانگی برای شروع.</p>',
		'post_status'  => 'publish',
		'post_type'    => 'post',
		'post_name'    => 'home-workout-guide',
	] );
	$GLOBALS['wp_test_posts'][7102] = new WP_Post( [
		'ID'           => 7102,
		'post_title'   => 'تردمیل خانگی تاشو مدل Pro',
		'post_content' => '<p>مشخصات و خرید تردمیل خانگی تاشو.</p>',
		'post_status'  => 'publish',
		'post_type'    => 'product',
		'post_name'    => 'folding-home-treadmill-pro',
	] );
	$GLOBALS['wp_test_posts'][7103] = new WP_Post( [
		'ID'           => 7103,
		'post_title'   => 'بهترین تردمیل خانگی برای آپارتمان',
		'post_content' => '<p>مقایسه مدل های کم صدا و راهنمای انتخاب تردمیل خانگی.</p>',
		'post_status'  => 'publish',
		'post_type'    => 'post',
		'post_name'    => 'best-apartment-treadmill',
	] );

	$indexer->index_post( $GLOBALS['wp_test_posts'][7101], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][7102], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][7103], true );

	global $wpdb;
	$wpdb->insert( $gsc->get_table_name(), [
		'metric_date'    => gmdate( 'Y-m-d', time() - 86400 ),
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'post_id'        => 7101,
		'page_url'       => 'https://example.com/home-workout-guide/',
		'query_text'     => 'خرید تردمیل خانگی',
		'clicks'         => 9,
		'impressions'    => 1100,
		'ctr'            => 0.0082,
		'position'       => 11.4,
	] );

	// -------------------------------------------------------------------------
	// 2. Full analyze_cluster WITHOUT competitor_urls and WITHOUT BYOK
	// -------------------------------------------------------------------------
	$res_no_ext = $tool->handle( [
		'action'         => 'analyze_cluster',
		'keyword'        => 'خرید تردمیل خانگی',
		'include_depth2' => false,
		'include_serp'   => true,
	] );
	test_assert_true( ! is_wp_error( $res_no_ext ), 'WB.5: analyze_cluster succeeds without competitors or BYOK' );
	test_assert_same( 'analyze_cluster', $res_no_ext['action'] ?? '', 'WB.6: Returns action=analyze_cluster' );
	test_assert_true( array_key_exists( 'serp_data', $res_no_ext ) && null === $res_no_ext['serp_data'], 'WB.7: serp_data is null when BYOK is not configured' );
	test_assert_true( array_key_exists( 'serp_content_resistance', (array) ( $res_no_ext['scoring'] ?? [] ) ) && null === $res_no_ext['scoring']['serp_content_resistance'], 'WB.8: serp_content_resistance stays strictly null without SERP data' );
	test_assert_same( false, $res_no_ext['discovery']['budget_exhausted'] ?? true, 'WB.9: budget_exhausted is false' );
	test_assert_same( 'bofu', $res_no_ext['keyword_profile']['funnel_stage'] ?? '', 'WB.10: Detects funnel_stage=bofu' );
	test_assert_same( true, $res_no_ext['site_strategy']['woo_signals']['has_matching_inventory'] ?? false, 'WB.11: Detects matching WooCommerce product 7102' );
	test_assert_same( true, $res_no_ext['site_strategy']['intent_mismatch'] ?? false, 'WB.12: Detects intent_mismatch (blog post 7101 ranking while product 7102 exists)' );
	test_assert_same( true, $res_no_ext['site_strategy']['target_page']['missing_in_title'] ?? false, 'WB.13: Flags target_page.missing_in_title' );

	// -------------------------------------------------------------------------
	// 3. Selective Depth-2 autocomplete expansion (hard cap: 4 network requests)
	// -------------------------------------------------------------------------
	$suggest_calls = 0;
	add_filter(
		'wp_seo_mcp_keyword_suggest_response',
		static function ( $pre, string $url, string $query, string $provider ) use ( &$suggest_calls ) {
			$suggest_calls++;
			if ( 'خرید تردمیل خانگی' === $query ) {
				return [
					'خرید تردمیل خانگی ارزان',
					'بهترین تردمیل خانگی کدام است',
					'قیمت تردمیل خانگی تاشو',
					'تردمیل خانگی دست دوم',
					'چگونه تردمیل خانگی انتخاب کنیم',
				];
			}
			return [
				$query . ' دیجی کالا',
				'آیا ' . $query . ' خوب است؟',
			];
		},
		10,
		4
	);

	$res_d2 = $tool->handle( [
		'action'         => 'analyze_cluster',
		'keyword'        => 'خرید تردمیل خانگی',
		'include_depth2' => true,
		'use_cache'      => false,
	] );
	test_assert_true( ! is_wp_error( $res_d2 ), 'WB.14: Depth-2 analyze_cluster succeeds' );
	test_assert_true( $suggest_calls <= 4 && (int) ( $res_d2['discovery']['network_requests'] ?? 0 ) <= 4, 'WB.15: Selective Depth-2 strictly respects 4-request network cap' );
	test_assert_true( ! empty( $res_d2['discovery']['depth2_longtails'] ), 'WB.16: Populates depth2_longtails[]' );
	test_assert_true( ! empty( $res_d2['discovery']['questions'] ), 'WB.17: Separates questions[] from longtails' );

	// -------------------------------------------------------------------------
	// 4. Competitor topics extraction + SSRF filtering + data_scope notice
	// -------------------------------------------------------------------------
	$comp_words = implode( ' ', array_fill( 0, 80, 'تردمیل' ) );
	add_filter(
		'wp_seo_mcp_competitor_fetch_response',
		static function ( $pre, string $url ) use ( $comp_words ) {
			if ( false !== strpos( $url, 'comp-a.example.com' ) ) {
				$json_ld = wp_json_encode( [
					'@context'   => 'https://schema.org',
					'@type'      => 'FAQPage',
					'mainEntity' => [
						[
							'@type' => 'Question',
							'name'  => 'تردمیل خانگی چند وات مصرف دارد؟',
						],
					],
				] );
				$html = '<!DOCTYPE html><html><head>'
					. '<title>راهنمای جامع تردمیل خانگی</title>'
					. '<script type="application/ld+json">' . $json_ld . '</script>'
					. '</head><body><main>'
					. '<h1>انتخاب تردمیل خانگی مناسب</h1>'
					. '<h2>قدرت موتور و تحمل وزن</h2>'
					. '<h3>ابعاد و قابلیت تاشو</h3>'
					. '<p>' . $comp_words . '</p>'
					. '</main></body></html>';
				return [ 'code' => 200, 'headers' => [], 'body' => $html ];
			}
			return null;
		},
		10,
		2
	);

	$res_comp = $tool->handle( [
		'action'          => 'analyze_cluster',
		'keyword'         => 'خرید تردمیل خانگی',
		'include_depth2'  => false,
		'competitor_urls' => [
			'https://comp-a.example.com/treadmill-guide',
			'http://127.0.0.1/ssrf-target',
		],
	] );
	test_assert_true( ! is_wp_error( $res_comp ), 'WB.18: analyze_cluster with mixed valid + SSRF competitor URLs succeeds' );
	$ct = (array) ( $res_comp['competitor_topics'] ?? [] );
	test_assert_same( 'onpage_html_topics_not_ranked_keywords', $ct['data_scope'] ?? '', 'WB.19: Explicit data_scope=onpage_html_topics_not_ranked_keywords present' );
	test_assert_same( 1, $ct['analyzed_count'] ?? 0, 'WB.20: Analyzes 1 valid HTTPS competitor URL' );
	test_assert_true( count( (array) ( $ct['blocked_or_failed_urls'] ?? [] ) ) === 1 && 'mcp_ssrf_blocked' === ( $ct['blocked_or_failed_urls'][0]['reason'] ?? '' ), 'WB.21: Invalid/loopback URL blocked via SSRF guard' );
	test_assert_true( ! empty( $ct['weighted_topics'] ) && (int) ( $ct['weighted_topics'][0]['weight'] ?? 0 ) >= 5, 'WB.22: Extracts weighted_topics with Title/H1/H2/FAQ weighting' );
	test_assert_true( in_array( 'تردمیل خانگی چند وات مصرف دارد؟', (array) ( $ct['competitor_questions'] ?? [] ), true ), 'WB.23: Extracts FAQPage JSON-LD question into competitor_questions' );
	test_assert_true( ( $ct['avg_word_count'] ?? 0 ) >= 80, 'WB.24: Computes avg_word_count from successful competitor pages' );

	// -------------------------------------------------------------------------
	// 5. Internal link sources & execution handoff
	// -------------------------------------------------------------------------
	test_assert_true( ! empty( $res_comp['internal_link_sources'] ), 'WB.25: Populates internal_link_sources[] from Content_Indexer' );
	test_assert_same( 'خرید تردمیل خانگی', $res_comp['internal_link_sources'][0]['suggested_anchor'] ?? '', 'WB.26: internal_link_sources includes suggested_anchor' );
	test_assert_same( 'compile_optimization_bundle', $res_comp['execution_handoff']['recommended_next_tool'] ?? '', 'WB.27: execution_handoff points to compile_optimization_bundle' );
	test_assert_true( in_array( 'FAQPage', (array) ( $res_comp['execution_handoff']['suggested_schema_types'] ?? [] ), true ), 'WB.28: execution_handoff suggests FAQPage schema when questions are detected' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v420_keyword_wave_b_tests();
	printf(
		"Wave B Keyword Intelligence -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
