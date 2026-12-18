<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Indexability;
use WP_SEO_MCP\Tools\Tool_Redirects;

function run_v430_wave1_crawl_hygiene_tests(): void {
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

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$logger  = new Audit_Logger( $adapter, $auth );
	$indexer = new Content_Indexer( $guard, $adapter );

	// Mock Redirect Adapter with a 2-hop chain and a 2-node loop.
	$mock_redirect_adapter = new class() implements Redirect_Adapter_Interface {
		public function get_provider_name(): string { return 'mock_redirects'; }
		public function supports_404_logs(): bool { return false; }
		public function get_404_logs( int $limit ): array { return []; }
		public function supports_redirects(): bool { return true; }
		public function get_active_redirects( int $limit = 200 ): array {
			return [
				[ 'id' => 1, 'patterns' => [ '/old-product/' ], 'url_to' => '/product-v2/', 'header_code' => 301 ],
				[ 'id' => 2, 'patterns' => [ '/product-v2/' ], 'url_to' => '/product-final/', 'header_code' => 301 ],
				[ 'id' => 3, 'patterns' => [ '/loop-a/' ], 'url_to' => '/loop-b/', 'header_code' => 301 ],
				[ 'id' => 4, 'patterns' => [ '/loop-b/' ], 'url_to' => '/loop-a/', 'header_code' => 301 ],
			];
		}
		public function redirect_exists( string $source_uri ): bool { return false; }
		public function insert_redirect( array $payload ) { return 1; }
		public function rollback_redirect( string $redirect_ref ): bool { return true; }
	};

	$GLOBALS['wp_test_posts'][9101] = new WP_Post( [
		'ID'           => 9101,
		'post_title'   => 'راهنمای خرید محصول',
		'post_content' => '<p>برای مشاهده <a href="/old-product/">محصول قدیمی</a> و همچنین <a href="/loop-a/">لینک حلقه</a> و <a href="https://external.example.com/out">لینک خارجی</a> کلیک کنید.</p>',
		'post_status'  => 'publish',
		'post_type'    => 'post',
		'post_name'    => 'buying-guide',
	] );
	$GLOBALS['wp_test_posts'][9102] = new WP_Post( [
		'ID'           => 9102,
		'post_title'   => 'فروشگاه کفش',
		'post_content' => '<p>فیلترها: <a href="/shop/?filter_color=black&filter_size=xl&orderby=price">مرتب سازی</a> و <a href="/shop/?add-to-cart=99">افزودن</a></p>',
		'post_status'  => 'publish',
		'post_type'    => 'page',
		'post_name'    => 'shop',
	] );

	// -------------------------------------------------------------------------
	// 1. repair_internal_redirect_graph (Tool_Redirects)
	// -------------------------------------------------------------------------
	$redir_tool = new Tool_Redirects( $guard, $logger, $mock_redirect_adapter, $adapter, $indexer );
	$registry   = new Tool_Registry();
	$redir_tool->register( $registry );

	$dry_res = $redir_tool->handle( [
		'action'  => 'repair_internal_redirect_graph',
		'dry_run' => true,
	] );
	test_assert_true( ! is_wp_error( $dry_res ), 'W1.1: repair_internal_redirect_graph dry_run succeeds' );
	test_assert_same( 2, $dry_res['redirected_links_found'] ?? 0, 'W1.2: Detects 2 internal redirected links (ignores external link)' );
	test_assert_same( 1, $dry_res['chains_resolved'] ?? 0, 'W1.3: Resolves 2-hop chain (/old-product/ -> /product-v2/ -> /product-final/)' );
	test_assert_same( 1, $dry_res['loops_detected'] ?? 0, 'W1.4: Detects 1 redirect loop (/loop-a/ <-> /loop-b/)' );
	test_assert_same( '/product-final/', $dry_res['findings'][0]['final_target'] ?? '', 'W1.5: Flattens chain to /product-final/' );
	test_assert_same( true, $dry_res['findings'][1]['is_loop'] ?? false, 'W1.6: Flags loop finding with is_loop=true' );
	test_assert_same( [], $dry_res['staged_log_ids'] ?? [ 1 ], 'W1.7: dry_run=true stages zero logs' );

	// Stage non-loop link repair when dry_run=false
	$stage_res = $redir_tool->handle( [
		'action'  => 'repair_internal_redirect_graph',
		'dry_run' => false,
	] );
	test_assert_true( ! is_wp_error( $stage_res ) && count( (array) ( $stage_res['staged_log_ids'] ?? [] ) ) === 1, 'W1.8: dry_run=false stages internal_link:rewrite in Audit_Logger' );
	$staged_log = $logger->get_log( (int) $stage_res['staged_log_ids'][0] );
	test_assert_true( is_array( $staged_log ) && Audit_Logger::STATUS_PENDING === $staged_log['status'] && false !== strpos( (string) $staged_log['new_value'], '/product-final/' ), 'W1.9: Staged rewrite replaces /old-product/ with /product-final/ in pending queue' );

	// -------------------------------------------------------------------------
	// 2. analyze_facet_surface (Tool_Indexability)
	// -------------------------------------------------------------------------
	$gsc = new GSC_Store();
	global $wpdb;
	$wpdb->insert( $gsc->get_table_name(), [
		'metric_date'    => gmdate( 'Y-m-d', time() - 86400 ),
		'dimension_type' => 'page',
		'search_scope'   => 'web',
		'post_id'        => 9102,
		'page_url'       => 'https://example.com/shop/?filter_brand=nike',
		'query_text'     => '',
		'clicks'         => 35,
		'impressions'    => 650,
		'ctr'            => 0.053,
		'position'       => 6.5,
	] );

	$idx_tool = new Tool_Indexability( $guard, $adapter, $indexer, $mock_redirect_adapter );
	$idx_tool->register( $registry );

	$facet_res = $idx_tool->handle( [ 'action' => 'analyze_facet_surface' ] );
	test_assert_true( ! is_wp_error( $facet_res ) && 'analyze_facet_surface' === ( $facet_res['action'] ?? '' ), 'W1.10: analyze_facet_surface succeeds' );
	test_assert_true( (int) ( $facet_res['total_parameter_groups'] ?? 0 ) >= 3, 'W1.11: Groups parameterized URLs from GSC and internal links' );

	$by_params = [];
	foreach ( (array) ( $facet_res['facet_groups'] ?? [] ) as $fg ) {
		$by_params[ implode( ',', (array) ( $fg['parameter_keys'] ?? [] ) ) ] = $fg;
	}

	$multi_facet = $by_params['filter_color,filter_size,orderby'] ?? [];
	test_assert_same( 'CANONICALIZE', $multi_facet['recommendation']['action'] ?? '', 'W1.12: Multi-facet + orderby recommends CANONICALIZE' );

	$session_facet = $by_params['add-to-cart'] ?? [];
	test_assert_same( 'BLOCK_CRAWLING', $session_facet['recommendation']['action'] ?? '', 'W1.13: add-to-cart action param recommends BLOCK_CRAWLING' );

	$high_demand_facet = $by_params['filter_brand'] ?? [];
	test_assert_same( 'ALLOW', $high_demand_facet['recommendation']['action'] ?? '', 'W1.14: High-demand single product attribute (650 GSC impressions) recommends ALLOW' );
	test_assert_true( ! empty( $facet_res['findings'] ) && isset( $facet_res['combination_estimate_note'] ), 'W1.15: Emits Finding_Formatter findings and explicit combination estimate disclaimer' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v430_wave1_crawl_hygiene_tests();
	printf(
		"v4.3.0 Wave 1 Crawl Hygiene -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
