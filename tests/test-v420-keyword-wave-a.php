<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Keyword_Intelligence_Scorer;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Keyword_Research;

function run_v420_keyword_wave_a_tests(): void {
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

	// =========================================================================
	// 1. Persian Search Intelligence (Normalization, Stemmer, Bilingual, Local)
	// =========================================================================
	$a1 = Keyword_Intelligence_Scorer::analyze_keyword( 'چجوری سئو وردپرس رو یاد بگیرم' );
	$a2 = Keyword_Intelligence_Scorer::analyze_keyword( 'چگونه SEO WordPress یاد بگیرم' );
	test_assert_same( 'چجوری سئو وردپرس رو یاد بگیرم', $a1['raw_keyword'], 'WA.1: Preserves raw_keyword untouched' );
	test_assert_true( in_array( 'colloquial_fold', $a1['normalization_rules'], true ), 'WA.2: Records colloquial_fold rule for چجوری' );
	test_assert_true( in_array( 'bilingual_synonym', $a1['normalization_rules'], true ), 'WA.3: Records bilingual_synonym rule for سئو/وردپرس' );
	test_assert_true( false !== strpos( $a1['canonical_keyword'], 'seo' ) && false !== strpos( $a1['canonical_keyword'], 'wordpress' ), 'WA.4: Canonicalizes سئو and وردپرس to seo and wordpress' );

	$sim_bilingual = Keyword_Intelligence_Scorer::hybrid_similarity(
		$a1['canonical_tokens'],
		$a1['canonical_keyword'],
		$a2['canonical_tokens'],
		$a2['canonical_keyword']
	);
	test_assert_true( $sim_bilingual >= 0.55, 'WA.5: Hybrid similarity clusters Persian/English equivalents together' );

	$stemmed = Keyword_Intelligence_Scorer::stem_persian_token( 'آموزشهای' );
	test_assert_same( 'آموزش', $stemmed, 'WA.6: Lightweight Persian stemmer strips های suffix safely' );
	test_assert_same( 'ها', Keyword_Intelligence_Scorer::stem_persian_token( 'ها' ), 'WA.7: Stemmer never corrupts short words' );

	$local = Keyword_Intelligence_Scorer::analyze_keyword( 'طراحی سایت در تهران' );
	test_assert_true( $local['local_intent']['is_local'], 'WA.8: Detects Iranian local intent (تهران)' );
	test_assert_same( [ 'تهران' ], $local['local_intent']['locations'], 'WA.9: Extracts exact detected city' );

	// =========================================================================
	// 2. Independent Intent vs Funnel Stage vs Expected Page Type
	// =========================================================================
	test_assert_same( 'bofu', Keyword_Intelligence_Scorer::classify_funnel_stage( 'خرید افزونه سئو وردپرس', 'transactional' ), 'WA.10: Buy query -> bofu' );
	test_assert_same( 'mofu', Keyword_Intelligence_Scorer::classify_funnel_stage( 'بهترین افزونه سئو وردپرس', 'commercial' ), 'WA.11: Best query -> mofu' );
	test_assert_same( 'tofu', Keyword_Intelligence_Scorer::classify_funnel_stage( 'سئو چیست', 'informational' ), 'WA.12: Definition query -> tofu' );
	test_assert_same( 'local_service', Keyword_Intelligence_Scorer::classify_expected_page_type( 'طراحی سایت در تهران', 'commercial', true ), 'WA.13: Local query -> local_service' );
	test_assert_same( 'service_pricing', Keyword_Intelligence_Scorer::classify_expected_page_type( 'قیمت طراحی سایت', 'transactional', false ), 'WA.14: Service pricing query -> service_pricing' );
	test_assert_same( 'comparison', Keyword_Intelligence_Scorer::classify_expected_page_type( 'مقایسه یواست و رنک مث', 'commercial', false ), 'WA.15: Comparison query -> comparison' );

	// =========================================================================
	// 3. 4-Component Explainable Opportunity Score + Confidence + Null KD
	// =========================================================================
	$sc_high = Keyword_Intelligence_Scorer::score_opportunity( [
		'impressions'      => 1400,
		'ctr_percent'      => 0.8,
		'expected_ctr'     => 2.5,
		'position'         => 11.2,
		'gsc_available'    => true,
		'intent'           => 'transactional',
		'funnel_stage'     => 'bofu',
		'mapping_status'   => 'underperforming',
		'missing_in_title' => true,
		'missing_in_h1'    => true,
		'has_woo_match'    => true,
		'intent_mismatch'  => true,
		'cluster_size'     => 3,
	] );
	test_assert_true( $sc_high['opportunity_score'] >= 75 && $sc_high['opportunity_score'] <= 100, 'WA.16: Strong BOFU strike-distance gap scores >= 75' );
	test_assert_same( 'high', $sc_high['confidence'], 'WA.17: High GSC + WooCommerce evidence yields confidence=high' );
	test_assert_same( null, $sc_high['serp_content_resistance'], 'WA.18: serp_content_resistance stays null when no SERP data is present' );
	test_assert_true(
		isset(
			$sc_high['score_breakdown']['demand_evidence'],
			$sc_high['score_breakdown']['business_value'],
			$sc_high['score_breakdown']['content_gap'],
			$sc_high['score_breakdown']['rankability']
		) && count( $sc_high['evidence'] ) >= 3,
		'WA.19: score_breakdown has all 4 components and explainable evidence[]'
	);

	$sc_low = Keyword_Intelligence_Scorer::score_opportunity( [
		'gsc_available'  => false,
		'intent'         => 'informational',
		'funnel_stage'   => 'tofu',
		'mapping_status' => 'uncovered',
		'cluster_size'   => 1,
		'source_count'   => 0,
	] );
	test_assert_same( 'insufficient', $sc_low['confidence'], 'WA.20: Single keyword without GSC/SERP yields confidence=insufficient' );

	// =========================================================================
	// 4. Site-Aware Mapping, WooCommerce Intent Mismatch, Internal Links & quick_wins
	// =========================================================================
	$adapter   = new Native_Adapter();
	$auth      = new Auth();
	$guard     = new Guard( $auth );
	$indexer   = new Content_Indexer( $guard, $adapter );
	$gsc_store = new GSC_Store();
	$preflight = new Preflight_Analyzer( $adapter, $guard, $indexer, $gsc_store );
	$engine    = new Keyword_Intelligence_Engine( $gsc_store, $indexer, $adapter, $preflight );
	$tool      = new Tool_Keyword_Research( $guard, $engine );

	// Verify quick_wins is registered in schema.
	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs   = $registry->get_definitions();
	$kw_def = $defs[0] ?? [];
	test_assert_true(
		in_array( 'quick_wins', (array) ( $kw_def['inputSchema']['properties']['action']['enum'] ?? [] ), true ),
		'WA.21: quick_wins action registered in research_keywords schema'
	);

	// Seed blog post, WooCommerce product, and supporting guide.
	$GLOBALS['wp_test_posts'][6101] = new WP_Post( [
		'ID'           => 6101,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'treadmill-guide',
		'post_title'   => 'راهنمای ورزش در خانه',
		'post_content' => '<h1>ورزش خانگی برای لاغری</h1><p>مقاله درباره خرید تردمیل خانگی و تمرین روزانه.</p>',
	] );
	$GLOBALS['wp_test_posts'][6102] = new WP_Post( [
		'ID'           => 6102,
		'post_type'    => 'product',
		'post_status'  => 'publish',
		'post_name'    => 'home-treadmill-pro',
		'post_title'   => 'تردمیل خانگی حرفه‌ای مدل X1',
		'post_content' => '<p>فروش تردمیل خانگی با گارانتی و ارسال فوری.</p>',
	] );
	$GLOBALS['wp_test_posts'][6103] = new WP_Post( [
		'ID'           => 6103,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'best-treadmill-tips',
		'post_title'   => 'نکات انتخاب تردمیل خانگی مناسب',
		'post_content' => '<p>چگونه تردمیل خانگی مناسب انتخاب کنیم.</p>',
	] );
	$indexer->index_post( $GLOBALS['wp_test_posts'][6101], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][6102], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][6103], true );

	// Seed GSC data: blog post 6101 ranks pos 12 for 'خرید تردمیل خانگی' (missing from title & H1, low CTR)
	// AND also ranks strongly for 'ورزش در خانه' (2500 impressions -> triggers title_change_warning!).
	global $wpdb;
	$today = gmdate( 'Y-m-d', time() - 86400 );
	$wpdb->insert( $gsc_store->get_table_name(), [
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'metric_date'    => $today,
		'post_id'        => 6101,
		'page_url'       => 'https://example.com/treadmill-guide',
		'query_text'     => 'خرید تردمیل خانگی',
		'clicks'         => 6,
		'impressions'    => 1200,
		'ctr'            => 0.5,
		'position'       => 12.0,
	] );
	$wpdb->insert( $gsc_store->get_table_name(), [
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'metric_date'    => $today,
		'post_id'        => 6101,
		'page_url'       => 'https://example.com/treadmill-guide',
		'query_text'     => 'ورزش در خانه',
		'clicks'         => 250,
		'impressions'    => 2500,
		'ctr'            => 10.0,
		'position'       => 2.5,
	] );

	// Test quick_wins (zero HTTP calls).
	$GLOBALS['wp_test_http_calls'] = [];
	$qw = $tool->handle( [ 'action' => 'quick_wins', 'days' => 28, 'min_impressions' => 50 ] );
	test_assert_true( ! is_wp_error( $qw ) && 'quick_wins' === ( $qw['action'] ?? '' ), 'WA.22: quick_wins executes cleanly' );
	test_assert_same( 0, count( $GLOBALS['wp_test_http_calls'] ), 'WA.23: quick_wins makes 0 HTTP calls' );
	test_assert_same( 1, (int) ( $qw['total_quick_wins'] ?? 0 ), 'WA.24: quick_wins filters strictly to Strike-Distance 5..20' );

	$win = $qw['quick_wins'][0] ?? [];
	test_assert_same( 'خرید تردمیل خانگی', $win['keyword'] ?? '', 'WA.25: Identifies strike-distance commercial query' );
	test_assert_same( true, $win['missing_in_title'] ?? false, 'WA.26: Detects keyword missing from page Title' );
	test_assert_same( true, $win['missing_in_h1'] ?? false, 'WA.27: Detects keyword missing from page H1' );
	test_assert_true( ( $win['ctr_gap_percent'] ?? 0 ) > 0, 'WA.28: Computes positive ctr_gap_percent below baseline' );
	test_assert_same( true, $win['woo_signals']['has_matching_inventory'] ?? false, 'WA.29: Detects matching WooCommerce product 6102' );
	test_assert_same( true, $win['woo_signals']['intent_mismatch'] ?? false, 'WA.30: Flags WooCommerce intent_mismatch (blog post ranking while product exists)' );
	test_assert_same( 'ورزش در خانه', $win['other_top_queries_on_page'][0]['query'] ?? '', 'WA.31: Surfaces other_top_queries_on_page to protect existing traffic' );
	test_assert_true( '' !== ( $win['title_change_warning'] ?? '' ), 'WA.32: Emits title_change_warning when page has higher-impression query' );
	test_assert_true( ! empty( $win['internal_link_candidates'] ), 'WA.33: Suggests internal_link_candidates from Content_Indexer' );

	// Test bilingual clustering + Wave A fields in cluster_and_map.
	$cm = $tool->handle( [
		'action'   => 'cluster_and_map',
		'keywords' => [
			'سئو وردپرس',
			'SEO WordPress',
			'خرید تردمیل خانگی',
		],
	] );
	test_assert_true( ! is_wp_error( $cm ) && 2 === (int) ( $cm['total_clusters'] ?? 0 ), 'WA.34: cluster_and_map merges Persian سئو وردپرس with English SEO WordPress into 1 cluster' );
	$cl_map = [];
	foreach ( (array) ( $cm['clusters'] ?? [] ) as $cl ) {
		$cl_map[ (string) $cl['pillar_keyword'] ] = $cl;
	}
	$treadmill_cl = $cl_map['خرید تردمیل خانگی'] ?? [];
	test_assert_same( 'bofu', $treadmill_cl['funnel_stage'] ?? '', 'WA.35: cluster_and_map exposes funnel_stage=bofu' );
	test_assert_same( 'underperforming', $treadmill_cl['mapping_status'] ?? '', 'WA.36: cluster_and_map exposes canonical mapping_status=underperforming' );
	test_assert_true( ( $treadmill_cl['opportunity_score'] ?? 0 ) >= 60, 'WA.37: cluster_and_map computes 4-component opportunity_score' );
	test_assert_same( true, $treadmill_cl['intent_mismatch'] ?? false, 'WA.38: cluster_and_map flags WooCommerce intent_mismatch' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v420_keyword_wave_a_tests();
	printf(
		"Wave A Keyword Intelligence -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
