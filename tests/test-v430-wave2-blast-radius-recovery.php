<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Competitor_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Keyword_Research;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

function run_v430_wave2_blast_radius_recovery_tests(): void {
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

	$adapter       = new Native_Adapter();
	$auth          = new Auth();
	$guard         = new Guard( $auth, $adapter );
	$indexer       = new Content_Indexer( $guard, $adapter );
	$gsc           = new GSC_Store();
	$preflight     = new Preflight_Analyzer( $adapter, $guard, $indexer, $gsc );
	$rendered_tool = new Tool_Rendered_Content( $guard, $adapter );
	$comp_engine   = new Competitor_Intelligence_Engine( $guard, $adapter, $rendered_tool );
	$kw_engine     = new Keyword_Intelligence_Engine( $gsc, $indexer, $adapter, $preflight, $comp_engine );
	$tool          = new Tool_Keyword_Research( $guard, $kw_engine );

	// Seed target decaying post, inbound linking post, nav_menu_item, and WooCommerce product.
	$GLOBALS['wp_test_posts'][9201] = new WP_Post( [
		'ID'           => 9201,
		'post_title'   => 'راهنمای کامل ورزش در خانه',
		'post_content' => '<p>تمرینات خانگی بدون تجهیزات.</p>',
		'post_status'  => 'publish',
		'post_type'    => 'post',
		'post_name'    => 'home-workout-guide',
	] );
	$GLOBALS['wp_test_posts'][9202] = new WP_Post( [
		'ID'           => 9202,
		'post_title'   => 'بهترین برنامه تمرینی خانگی',
		'post_content' => '<p>برای اطلاعات بیشتر <a href="/home-workout-guide/">راهنمای ورزش در خانه</a> را ببینید.</p>',
		'post_status'  => 'publish',
		'post_type'    => 'post',
		'post_name'    => 'best-home-workout-plan',
	] );
	$GLOBALS['wp_test_posts'][9203] = new WP_Post( [
		'ID'          => 9203,
		'post_title'  => 'ورزش در خانه',
		'post_status' => 'publish',
		'post_type'   => 'nav_menu_item',
	] );
	update_post_meta( 9203, '_menu_item_object_id', 9201 );

	$GLOBALS['wp_test_posts'][9204] = new WP_Post( [
		'ID'          => 9204,
		'post_title'  => 'تردمیل خانگی تاشو',
		'post_status' => 'publish',
		'post_type'   => 'product',
		'post_name'   => 'folding-treadmill',
	] );
	update_post_meta( 9204, '_stock_status', 'instock' );

	$indexer->index_post( $GLOBALS['wp_test_posts'][9201], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][9202], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][9204], true );

	// Seed previous 28d (higher impressions) vs recent 28d (decayed impressions) for post 9201.
	global $wpdb;
	$wpdb->insert( $gsc->get_table_name(), [
		'metric_date'    => gmdate( 'Y-m-d', time() - ( 40 * 86400 ) ),
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'post_id'        => 9201,
		'page_url'       => 'https://example.com/home-workout-guide/',
		'query_text'     => 'تردمیل خانگی',
		'clicks'         => 60,
		'impressions'    => 2000,
		'ctr'            => 0.03,
		'position'       => 6.0,
	] );
	$wpdb->insert( $gsc->get_table_name(), [
		'metric_date'    => gmdate( 'Y-m-d', time() - ( 5 * 86400 ) ),
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'post_id'        => 9201,
		'page_url'       => 'https://example.com/home-workout-guide/',
		'query_text'     => 'تردمیل خانگی',
		'clicks'         => 12,
		'impressions'    => 800,
		'ctr'            => 0.015,
		'position'       => 11.5,
	] );

	// -------------------------------------------------------------------------
	// 1. Blast-Radius Analyzer in Preflight_Analyzer
	// -------------------------------------------------------------------------
	$blast = $preflight->analyze_blast_radius( 9201, '/home-workout-guide/', 'delete' );
	test_assert_true( isset( $blast['blast_radius']['blast_radius_score'] ), 'W2.1: analyze_blast_radius returns blast_radius block' );
	test_assert_true( (int) ( $blast['blast_radius']['inbound_links_count'] ?? 0 ) >= 1, 'W2.2: Detects inbound internal link from post 9202' );
	test_assert_true( count( (array) ( $blast['blast_radius']['menu_references'] ?? [] ) ) === 1, 'W2.3: Detects nav_menu_item reference to post 9201' );
	test_assert_true( (int) ( $blast['blast_radius']['blast_radius_score'] ?? 0 ) >= 30 && in_array( $blast['blast_radius']['blast_radius_band'] ?? '', [ 'medium', 'high', 'critical' ], true ), 'W2.4: Computes elevated blast_radius_score and band' );

	$prod_blast = $preflight->analyze_blast_radius( 9204, '/folding-treadmill/', 'redirect' );
	test_assert_same( true, $prod_blast['blast_radius']['woo_is_product'] ?? false, 'W2.5: Flags WooCommerce product in blast_radius' );
	test_assert_same( 'instock', $prod_blast['blast_radius']['woo_stock_status'] ?? '', 'W2.6: Reports instock status in blast_radius' );

	// -------------------------------------------------------------------------
	// 2. recover_decaying_page One-Click Pipeline
	// -------------------------------------------------------------------------
	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs   = $registry->get_definitions();
	$kr_def = $defs[0] ?? [];
	test_assert_true( in_array( 'recover_decaying_page', (array) ( $kr_def['inputSchema']['properties']['action']['enum'] ?? [] ), true ), 'W2.7: recover_decaying_page registered in research_keywords schema' );

	$err_missing = $tool->handle( [ 'action' => 'recover_decaying_page' ] );
	test_assert_true( is_wp_error( $err_missing ) && 'mcp_missing_post_id' === $err_missing->get_error_code(), 'W2.8: Missing post_id returns mcp_missing_post_id WP_Error' );

	$rec = $tool->handle( [
		'action'         => 'recover_decaying_page',
		'post_id'        => 9201,
		'include_depth2' => false,
	] );
	test_assert_true( ! is_wp_error( $rec ) && 'recover_decaying_page' === ( $rec['action'] ?? '' ), 'W2.9: recover_decaying_page succeeds' );
	test_assert_same( 'تردمیل خانگی', $rec['primary_keyword'] ?? '', 'W2.10: Auto-selects top GSC query as primary_keyword' );
	test_assert_same( 2000, $rec['decay_summary']['previous_28d_impressions'] ?? 0, 'W2.11: Computes previous_28d_impressions=2000' );
	test_assert_same( 800, $rec['decay_summary']['recent_28d_impressions'] ?? 0, 'W2.12: Computes recent_28d_impressions=800' );
	test_assert_same( 60.0, $rec['decay_summary']['drop_percent'] ?? 0.0, 'W2.13: Computes 60.0% impression drop' );
	test_assert_true( in_array( 'تردمیل خانگی', (array) ( $rec['decay_summary']['protect_queries'] ?? [] ), true ), 'W2.14: Preserves protect_queries[] to avoid traffic regression' );
	test_assert_true( is_array( $rec['blast_radius'] ?? null ) && is_array( $rec['cluster_analysis'] ?? null ), 'W2.15: Combines blast_radius and cluster_analysis in unified packet' );
	test_assert_true( ! empty( $rec['recommended_bundle_ops'] ) && 'compile_optimization_bundle' === ( $rec['next_step']['tool'] ?? '' ), 'W2.16: Produces ready-to-lint recommended_bundle_ops for compile_optimization_bundle' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v430_wave2_blast_radius_recovery_tests();
	printf(
		"v4.3.0 Wave 2 Blast-Radius & Recovery -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
