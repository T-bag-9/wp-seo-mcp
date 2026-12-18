<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Redirect_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Content_Similarity_Engine;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\WooCommerce_Revenue_Engine;
use WP_SEO_MCP\Integrations\Zero_Result_Search_Telemetry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC;
use WP_SEO_MCP\Tools\Tool_Redirects;
use WP_SEO_MCP\Tools\Tool_WooCommerce_SEO;

if ( ! defined( 'ABSPATH' ) ) {
	require_once __DIR__ . '/bootstrap.php';
}

function run_v520_wave2b_commerce_and_search_tests(): void {
	wp_seo_mcp_test_reset();
	\WP_SEO_MCP\activate_plugin();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$logger  = new Audit_Logger( $adapter, $auth );
	$indexer = new Content_Indexer( $guard, $adapter );
	$gsc     = new GSC_Store();

	// =========================================================================
	// 1. Version 5.2.0 & readme.txt Sync
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '5.2.0', '>=' ), 'W2B.1: WP_SEO_MCP_VERSION is >= 5.2.0' );
	$readme = (string) file_get_contents( WP_SEO_MCP_DIR . 'readme.txt' );
	test_assert_true( (bool) preg_match( '/Stable tag:\s*5\.\d+\.\d+/', $readme ), 'W2B.2: readme.txt Stable tag is 5.x' );

	// =========================================================================
	// 2. Cosine Norm Fix in Content_Similarity_Engine (>= 0.99 with DF pruning)
	// =========================================================================
	$norm_docs = [];
	for ( $i = 1; $i <= 14; $i++ ) {
		$norm_docs[] = [
			'post_id'      => 3000 + $i,
			'post_type'    => 'post',
			'url_path'     => '/common-' . $i . '/',
			'title'        => 'Common ' . $i,
			'tokens_json'  => wp_json_encode( [ 'commonword' => 10, 'unique_' . $i => 2, 'topic_' . $i => 2 ] ),
			'word_count'   => 100,
			'content_hash' => 'h_' . $i,
		];
	}
	// Two identical-token docs sharing the high-DF token 'commonword' (16/16 > 30%) + rare tokens (2/16 <= 30%).
	$norm_docs[] = [
		'post_id'      => 3015,
		'post_type'    => 'post',
		'url_path'     => '/dup-a/',
		'title'        => 'Dup A',
		'tokens_json'  => wp_json_encode( [ 'commonword' => 20, 'espresso' => 4, 'grinder' => 4 ] ),
		'word_count'   => 100,
		'content_hash' => 'h_diff_a',
	];
	$norm_docs[] = [
		'post_id'      => 3016,
		'post_type'    => 'post',
		'url_path'     => '/dup-b/',
		'title'        => 'Dup B',
		'tokens_json'  => wp_json_encode( [ 'commonword' => 20, 'espresso' => 4, 'grinder' => 4 ] ),
		'word_count'   => 100,
		'content_hash' => 'h_diff_b',
	];
	$GLOBALS['wpdb']->tables['wp_seo_mcp_index'] = $norm_docs;
	$sim_res = ( new Content_Similarity_Engine( $indexer ) )->detect_near_duplicates( [ 'min_similarity' => 0.70, 'min_words' => 40 ] );
	$pair_ab = $sim_res['pairs'][0] ?? [];
	test_assert_true( (float) ( $pair_ab['similarity'] ?? 0.0 ) >= 0.99, 'W2B.3: Cosine norm fix yields >= 0.99 on identical vectors even when high-DF tokens are pruned' );

	// =========================================================================
	// 3. True WooCommerce Organic Revenue Attribution (HPOS, Classic & Fallback)
	// =========================================================================
	if ( ! class_exists( 'WooCommerce', false ) ) {
		eval( 'class WooCommerce {}' );
	}
	$GLOBALS['wp_test_posts'][501] = new WP_Post( [ 'ID' => 501, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Espresso Grinder Pro', 'post_name' => 'espresso-grinder-pro' ] );

	$rev_engine = new WooCommerce_Revenue_Engine( $guard, $adapter, $gsc );

	// 3a. Unavailable fallback
	$GLOBALS['wpdb']->tables['wp_wc_order_product_lookup'] = [];
	$attr_none = $rev_engine->analyze_organic_revenue_attribution( [ 'days' => 30 ] );
	test_assert_same( false, $attr_none['attribution_available'] ?? true, 'W2B.4: Returns attribution_available=false when no Order Attribution metadata exists' );
	test_assert_same( 'unavailable_fallback_to_correlation', $attr_none['attribution_mode'] ?? '', 'W2B.5: Explicit unavailable_fallback_to_correlation mode' );

	// 3b. HPOS Order Attribution
	$now_dt = gmdate( 'Y-m-d H:i:s', time() - 86400 );
	$GLOBALS['wpdb']->tables['wp_wc_orders'] = [
		[ 'id' => 8001, 'status' => 'wc-completed' ],
		[ 'id' => 8002, 'status' => 'wc-completed' ],
	];
	$GLOBALS['wpdb']->tables['wp_wc_orders_meta'] = [
		[ 'order_id' => 8001, 'meta_key' => '_wc_order_attribution_source_type', 'meta_value' => 'organic' ],
		[ 'order_id' => 8001, 'meta_key' => '_wc_order_attribution_utm_source', 'meta_value' => 'google' ],
		[ 'order_id' => 8002, 'meta_key' => '_wc_order_attribution_source_type', 'meta_value' => 'utm' ],
	];
	$GLOBALS['wpdb']->tables['wp_wc_order_product_lookup'] = [
		[ 'order_id' => 8001, 'product_id' => 501, 'product_net_revenue' => 250.0, 'product_qty' => 2, 'date_created' => $now_dt ],
		[ 'order_id' => 8002, 'product_id' => 501, 'product_net_revenue' => 250.0, 'product_qty' => 2, 'date_created' => $now_dt ],
	];
	$GLOBALS['wpdb']->tables['wp_seo_mcp_gsc_metrics'] = [
		[
			'metric_date'    => gmdate( 'Y-m-d', time() - 5 * 86400 ),
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'post_id'        => 501,
			'page_url'       => 'https://example.com/product/espresso-grinder-pro/',
			'clicks'         => 42,
			'impressions'    => 950,
			'ctr'            => 0.044,
			'position'       => 4.2,
			'url_hash'       => 'u501',
			'query_hash'     => '',
		],
	];
	$attr_hpos = $rev_engine->analyze_organic_revenue_attribution( [ 'days' => 30 ] );
	test_assert_same( true, $attr_hpos['attribution_available'] ?? false, 'W2B.6: HPOS organic attribution succeeds' );
	test_assert_same( 'hpos_order_attribution', $attr_hpos['attribution_source'] ?? '', 'W2B.7: Uses hpos_order_attribution source' );
	test_assert_same( 250.0, (float) ( $attr_hpos['summary']['total_organic_revenue'] ?? 0.0 ), 'W2B.8: Sums only organic orders ($250 of $500)' );
	test_assert_same( 50.0, (float) ( $attr_hpos['summary']['organic_revenue_share_pct'] ?? 0.0 ), 'W2B.9: Computes 50% organic revenue share' );
	test_assert_same( 'google', $attr_hpos['by_source'][0]['source'] ?? '', 'W2B.10: Breaks down by utm_source=google' );
	test_assert_true( (int) ( $attr_hpos['products'][0]['gsc_clicks'] ?? 0 ) > 0 && (int) ( $attr_hpos['products'][0]['gsc_impressions'] ?? 0 ) > 0, 'W2B.10b: Cross-references GSC clicks and impressions on attributed product' );

	// 3c. Classic postmeta fallback
	unset( $GLOBALS['wpdb']->tables['wp_wc_orders'], $GLOBALS['wpdb']->tables['wp_wc_orders_meta'] );
	$GLOBALS['wp_test_posts'][8003] = new WP_Post( [ 'ID' => 8003, 'post_type' => 'shop_order', 'post_status' => 'wc-completed' ] );
	$GLOBALS['wp_test_post_meta'][8003]['_wc_order_attribution_source_type'] = 'organic';
	$GLOBALS['wp_test_post_meta'][8003]['_wc_order_attribution_utm_source']  = 'bing';
	$GLOBALS['wpdb']->tables['wp_wc_order_product_lookup'] = [
		[ 'order_id' => 8003, 'product_id' => 501, 'product_net_revenue' => 120.0, 'product_qty' => 1, 'date_created' => $now_dt ],
	];
	$attr_classic = $rev_engine->analyze_organic_revenue_attribution( [ 'days' => 30 ] );
	test_assert_same( 'classic_order_attribution', $attr_classic['attribution_source'] ?? '', 'W2B.11: Falls back to classic_order_attribution' );
	test_assert_same( 120.0, (float) ( $attr_classic['summary']['total_organic_revenue'] ?? 0.0 ), 'W2B.12: Classic attribution sums organic revenue' );

	// =========================================================================
	// 4. Zero_Result_Search_Telemetry: Opt-In, Filters, Normalization, Retention
	// =========================================================================
	$defaults = \WP_SEO_MCP\get_default_settings();
	test_assert_same( false, $defaults['enable_zero_result_search_telemetry'] ?? true, 'W2B.13: enable_zero_result_search_telemetry defaults to false' );
	$GLOBALS['wp_test_actions'] = [];
	$zrs                        = new Zero_Result_Search_Telemetry();
	$zrs->register();
	test_assert_true( empty( $GLOBALS['wp_test_actions']['template_redirect'] ), 'W2B.14: Zero frontend hooks registered when telemetry is disabled' );

	update_option( WP_SEO_MCP_OPTION_KEY, [ 'enabled' => true, 'enable_zero_result_search_telemetry' => true ] );
	$zrs->register();
	test_assert_true( ! empty( $GLOBALS['wp_test_actions']['template_redirect'] ), 'W2B.15: Registers template_redirect hook when opted in' );

	test_assert_same( false, $zrs->record_query( 'coffee', 'product', 'Mozilla/5.0 (compatible; Googlebot/2.1)' ), 'W2B.16: Filters out bot user agents' );
	test_assert_same( false, $zrs->record_query( 'user@example.com', 'any', 'Mozilla/5.0' ), 'W2B.17: Filters out email PII queries' );
	test_assert_same( false, $zrs->record_query( '09123456789', 'any', 'Mozilla/5.0' ), 'W2B.18: Filters out phone-number PII queries' );
	test_assert_same( true, $zrs->record_query( 'آسیاب قهوه ي', 'product', 'Mozilla/5.0' ), 'W2B.19: Records valid Persian query' );
	test_assert_same( true, $zrs->record_query( 'آسياب قهوه ی', 'product', 'Mozilla/5.0' ), 'W2B.20: Normalizes Persian ي/ی into same bucket' );
	test_assert_same( true, $zrs->record_query( 'old query', 'any', 'Mozilla/5.0', gmdate( 'Y-m-d', time() - 120 * 86400 ) ), 'W2B.21: Records old query for retention test' );

	$zrs_report = $zrs->get_report();
	test_assert_same( 2, (int) ( $zrs_report['queries'][0]['count'] ?? 0 ), 'W2B.22: Aggregates normalized Persian queries (count=2)' );

	$ret = \WP_SEO_MCP\run_daily_retention();
	test_assert_true( (int) ( $ret['pruned_zero_result_searches'] ?? 0 ) >= 1, 'W2B.23: run_daily_retention prunes >90d zero-result searches' );
	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_zero_result_searches' ), 'W2B.24: uninstall.php deletes wp_seo_mcp_zero_result_searches' );

	// =========================================================================
	// 5. WooCommerce Variation Traps, Brand Audit & Catalog-Aware Matching
	// =========================================================================
	$GLOBALS['wp_test_posts'][502] = new WP_Post( [ 'ID' => 502, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Variable Shirt', 'post_name' => 'variable-shirt' ] );
	$GLOBALS['wp_test_variation_counts'][502] = 55;
	$GLOBALS['wpdb']->tables['wp_wc_product_meta_lookup'] = [ [ 'product_id' => 501 ] ]; // 502 missing!

	$wc_tool = new Tool_WooCommerce_SEO( $guard, $adapter, $gsc );
	$var_res = $wc_tool->handle( [ 'action' => 'variation_and_catalog_health', 'limit' => 20 ] );
	$var_issues = array_column( $var_res['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'excessive_product_variations', $var_issues, true ), 'W2B.25: Flags >=50 variations as excessive_product_variations' );
	test_assert_true( in_array( 'wc_product_meta_lookup_missing_rows', $var_issues, true ), 'W2B.26: Detects product missing from wc_product_meta_lookup' );

	// Brand taxonomy audit
	$GLOBALS['wp_test_terms'][701] = new WP_Term( [ 'term_id' => 701, 'name' => 'Breville', 'slug' => 'breville', 'taxonomy' => 'product_brand', 'count' => 0, 'description' => '' ] );
	$brand_res = $wc_tool->handle( [ 'action' => 'audit_product_categories', 'taxonomy' => 'product_brand' ] );
	test_assert_same( 'product_brand', $brand_res['taxonomy'] ?? '', 'W2B.27: audit_product_categories supports product_brand taxonomy' );
	test_assert_true( (int) ( $brand_res['summary']['scanned_categories'] ?? 0 ) >= 1, 'W2B.28: Scans product_brand terms' );

	// Catalog-aware replacement matching
	$GLOBALS['wp_test_posts'][510] = new WP_Post( [ 'ID' => 510, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Espresso Grinder X1', 'post_name' => 'grinder-x1' ] );
	$GLOBALS['wp_test_posts'][511] = new WP_Post( [ 'ID' => 511, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Espresso Grinder X2', 'post_name' => 'grinder-x2' ] );
	$GLOBALS['wp_test_post_meta'][510]['_stock_status'] = 'outofstock';
	$GLOBALS['wp_test_post_meta'][510]['_price']        = '200';
	$GLOBALS['wp_test_post_meta'][511]['_stock_status'] = 'instock';
	$GLOBALS['wp_test_post_meta'][511]['_price']        = '220';
	$lifecycle = $rev_engine->analyze_inventory_demand_lifecycle( [ 'limit' => 20 ] );
	$rep_item  = null;
	foreach ( $lifecycle['products'] ?? [] as $it ) {
		if ( 510 === (int) ( $it['product_id'] ?? 0 ) ) {
			$rep_item = $it;
		}
	}
	test_assert_true( ! empty( $rep_item['replacement_candidates'][0]['match_breakdown'] ), 'W2B.29: Catalog-aware replacement matching includes match_breakdown' );
	test_assert_same( 1.0, (float) ( $rep_item['replacement_candidates'][0]['match_breakdown']['price_proximity'] ?? 0.0 ), 'W2B.30: Computes price_proximity=1.0 within 30%' );

	// =========================================================================
	// 6. Evidence-Driven 404/410 Prioritization in Tool_Redirects
	// =========================================================================
	$GLOBALS['wp_test_posts'][503] = new WP_Post( [ 'ID' => 503, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Espresso Grinder Pro Guide', 'post_name' => 'espresso-grinder-pro' ] );
	$GLOBALS['wpdb']->tables['wp_rank_math_404_logs'] = [
		[ 'uri' => '/random-junk-bot-scan/', 'times_accessed' => 2, 'last_accessed' => gmdate( 'Y-m-d H:i:s' ) ],
		[ 'uri' => '/espresso-grinder-pro-old/', 'times_accessed' => 15, 'last_accessed' => gmdate( 'Y-m-d H:i:s' ) ],
	];
	$GLOBALS['wpdb']->tables['wp_seo_mcp_gsc_metrics'] = [
		[
			'metric_date' => gmdate( 'Y-m-d', time() - 5 * 86400 ), 'dimension_type' => 'page', 'search_scope' => 'web',
			'post_id' => 0, 'page_url' => 'https://example.com/espresso-grinder-pro-old/', 'clicks' => 10, 'impressions' => 400,
			'ctr' => 0.025, 'position' => 8.0, 'url_hash' => 'u404', 'query_hash' => '',
		],
	];
	$redir_tool = new Tool_Redirects( $guard, $logger, new RankMath_Redirect_Adapter(), $adapter, $indexer );
	$res_404    = $redir_tool->handle( [ 'action' => 'inspect_404', 'limit' => 10 ] );
	$logs_404   = $res_404['logs'] ?? [];
	test_assert_same( '/espresso-grinder-pro-old/', $logs_404[0]['uri'] ?? '', 'W2B.31: inspect_404 sorts highest priority_score first' );
	test_assert_same( '301', $logs_404[0]['recommended_code'] ?? '', 'W2B.32: High-evidence 404 with matching target recommends 301' );
	test_assert_same( '410', $logs_404[1]['recommended_code'] ?? '', 'W2B.33: Zero-evidence unmatched 404 recommends 410' );

	// =========================================================================
	// 7. GSC Segmentation (post_type, editor, template)
	// =========================================================================
	$GLOBALS['wp_test_posts'][601] = new WP_Post( [ 'ID' => 601, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Elementor Landing', 'post_content' => '' ] );
	$GLOBALS['wp_test_post_meta'][601]['_elementor_edit_mode'] = 'builder';
	$GLOBALS['wp_test_post_meta'][601]['_wp_page_template']    = 'elementor_canvas';

	$GLOBALS['wp_test_posts'][602] = new WP_Post( [ 'ID' => 602, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Gutenberg Post', 'post_content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ] );

	$GLOBALS['wpdb']->tables['wp_seo_mcp_gsc_metrics'] = [
		[
			'metric_date' => gmdate( 'Y-m-d', time() - 3 * 86400 ), 'dimension_type' => 'page', 'search_scope' => 'web',
			'post_id' => 601, 'page_url' => 'https://example.com/landing/', 'clicks' => 50, 'impressions' => 1000,
			'ctr' => 0.05, 'position' => 4.0, 'url_hash' => 'u601', 'query_hash' => '',
		],
		[
			'metric_date' => gmdate( 'Y-m-d', time() - 3 * 86400 ), 'dimension_type' => 'page', 'search_scope' => 'web',
			'post_id' => 602, 'page_url' => 'https://example.com/gutenberg-post/', 'clicks' => 10, 'impressions' => 1000,
			'ctr' => 0.01, 'position' => 9.0, 'url_hash' => 'u602', 'query_hash' => '',
		],
	];

	$gsc_tool = new Tool_GSC( new GSC_Client(), $guard, $gsc );
	$seg_res  = $gsc_tool->handle( [ 'report_type' => 'segment_performance', 'days' => 28 ] );
	test_assert_same( 50, (int) ( $seg_res['by_editor']['elementor']['clicks'] ?? 0 ), 'W2B.34: segment_performance groups Elementor clicks accurately' );
	test_assert_same( 10, (int) ( $seg_res['by_editor']['gutenberg']['clicks'] ?? 0 ), 'W2B.35: segment_performance groups Gutenberg clicks accurately' );
	test_assert_same( 50, (int) ( $seg_res['by_template']['elementor_canvas']['clicks'] ?? 0 ), 'W2B.36: segment_performance groups by _wp_page_template' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v520_wave2b_commerce_and_search_tests();
	printf(
		"v5.2.0 Wave 2B Commerce & Search -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
