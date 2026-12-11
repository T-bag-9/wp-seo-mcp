<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\WooCommerce_Revenue_Engine;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_WooCommerce_SEO;

function run_wave17a_woo_revenue_intelligence_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];
	$GLOBALS['wp_test_post_types']      = [ 'post', 'page', 'product' ];
	update_option( 'woocommerce_currency', 'IRT', true );
	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'             => true,
			'bound_user_id'       => 1,
			'execution_mode'      => 'live_safe',
			'allowed_post_types'  => [ 'post', 'page', 'product' ],
			'allow_private_posts' => false,
		],
		false
	);

	// Setup 4 WooCommerce products (1 high-rev low-CTR, 1 OOS high-demand, 1 high-impressions 0-sales, 1 private)
	$GLOBALS['wp_test_posts'][1701] = new WP_Post(
		[ 'ID' => 1701, 'post_type' => 'product', 'post_status' => 'publish', 'post_name' => 'espresso-pro', 'post_title' => 'اسپرسوساز حرفه‌ای' ]
	);
	$GLOBALS['wp_test_posts'][1702] = new WP_Post(
		[ 'ID' => 1702, 'post_type' => 'product', 'post_status' => 'publish', 'post_name' => 'coffee-grinder-oos', 'post_title' => 'آسیاب قهوه (ناموجود)' ]
	);
	$GLOBALS['wp_test_posts'][1703] = new WP_Post(
		[ 'ID' => 1703, 'post_type' => 'product', 'post_status' => 'publish', 'post_name' => 'mug-no-sales', 'post_title' => 'ماگ سرامیکی' ]
	);
	$GLOBALS['wp_test_posts'][1704] = new WP_Post(
		[ 'ID' => 1704, 'post_type' => 'product', 'post_status' => 'private', 'post_name' => 'secret-sku', 'post_title' => 'محصول خصوصی' ]
	);

	update_post_meta( 1701, '_price', '1500' );
	update_post_meta( 1701, '_stock_status', 'instock' );
	update_post_meta( 1702, '_price', '800' );
	update_post_meta( 1702, '_stock_status', 'outofstock' );
	update_post_meta( 1703, '_price', '120' );
	update_post_meta( 1703, '_stock_status', 'instock' );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_17a', Auth::ALLOWED_SCOPES );
	$guard   = new Guard( $auth );
	$store   = new GSC_Store();
	$tool    = new Tool_WooCommerce_SEO( $guard, $adapter, $store );

	// =========================================================================
	// 1. Tool Schema Exposes revenue_opportunities, days & min_impressions
	// =========================================================================
	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs   = $registry->get_definitions();
	$wc_def = $defs[0] ?? [];
	$enum   = $wc_def['inputSchema']['properties']['action']['enum'] ?? [];
	test_assert_true( in_array( 'revenue_opportunities', $enum, true ), '17A.1: audit_woocommerce_seo schema includes revenue_opportunities action' );
	test_assert_true( isset( $wc_def['inputSchema']['properties']['days'], $wc_def['inputSchema']['properties']['min_impressions'] ), '17A.1: Schema exposes days and min_impressions params' );

	// Private product blocked by Guard
	$priv_err = $tool->handle( [ 'action' => 'revenue_opportunities', 'product_id' => 1704 ] );
	test_assert_error_code( 'mcp_private_post_forbidden', $priv_err, '17A.2: revenue_opportunities blocks private product' );

	// =========================================================================
	// 2. Seed Local GSC_Store Metrics (Last 30 Days)
	// =========================================================================
	$recent_d  = gmdate( 'Y-m-d', strtotime( '-5 days' ) );
	$gsc_table = $store->get_table_name();
	$GLOBALS['wpdb']->insert(
		$gsc_table,
		[
			'metric_date' => $recent_d, 'dimension_type' => 'page', 'search_scope' => 'web',
			'url_hash' => md5( 'https://example.com/espresso-pro/' ), 'page_url' => 'https://example.com/espresso-pro/',
			'post_id' => 1701, 'query_hash' => '', 'query_text' => '',
			'clicks' => 20, 'impressions' => 1000, 'ctr' => 0.02, 'position' => 2.5, 'synced_at' => $recent_d . ' 00:00:00',
		]
	);
	$GLOBALS['wpdb']->insert(
		$gsc_table,
		[
			'metric_date' => $recent_d, 'dimension_type' => 'page', 'search_scope' => 'web',
			'url_hash' => md5( 'https://example.com/coffee-grinder-oos/' ), 'page_url' => 'https://example.com/coffee-grinder-oos/',
			'post_id' => 1702, 'query_hash' => '', 'query_text' => '',
			'clicks' => 15, 'impressions' => 400, 'ctr' => 0.0375, 'position' => 4.2, 'synced_at' => $recent_d . ' 00:00:00',
		]
	);
	$GLOBALS['wpdb']->insert(
		$gsc_table,
		[
			'metric_date' => $recent_d, 'dimension_type' => 'page', 'search_scope' => 'web',
			'url_hash' => md5( 'https://example.com/mug-no-sales/' ), 'page_url' => 'https://example.com/mug-no-sales/',
			'post_id' => 1703, 'query_hash' => '', 'query_text' => '',
			'clicks' => 40, 'impressions' => 1200, 'ctr' => 0.033, 'position' => 6.0, 'synced_at' => $recent_d . ' 00:00:00',
		]
	);

	// =========================================================================
	// 3. HPOS Storage Path (wc_order_product_lookup + wc_orders)
	// =========================================================================
	$recent_dt = gmdate( 'Y-m-d H:i:s', time() - ( 4 * 86400 ) );
	$old_dt    = gmdate( 'Y-m-d H:i:s', time() - ( 60 * 86400 ) );
	$GLOBALS['wpdb']->tables['wp_wc_orders'] = [
		[ 'id' => 5001, 'status' => 'wc-completed' ],
		[ 'id' => 5002, 'status' => 'wc-processing' ],
		[ 'id' => 5003, 'status' => 'wc-cancelled' ],
		[ 'id' => 5004, 'status' => 'wc-completed' ],
	];
	$GLOBALS['wpdb']->tables['wp_wc_order_product_lookup'] = [
		[ 'order_id' => 5001, 'product_id' => 1701, 'product_qty' => 4, 'product_net_revenue' => 6000.0, 'date_created' => $recent_dt ],
		[ 'order_id' => 5002, 'product_id' => 1701, 'product_qty' => 2, 'product_net_revenue' => 3000.0, 'date_created' => $recent_dt ],
		[ 'order_id' => 5003, 'product_id' => 1701, 'product_qty' => 9, 'product_net_revenue' => 9999.0, 'date_created' => $recent_dt ], // cancelled -> MUST be ignored
		[ 'order_id' => 5004, 'product_id' => 1701, 'product_qty' => 5, 'product_net_revenue' => 7500.0, 'date_created' => $old_dt ],    // outside 30d -> MUST be ignored
		[ 'order_id' => 5001, 'product_id' => 1702, 'product_qty' => 2, 'product_net_revenue' => 1600.0, 'date_created' => $recent_dt ],
	];

	$hpos_res = $tool->handle( [ 'action' => 'revenue_opportunities', 'days' => 30, 'limit' => 10 ] );
	test_assert_same( true, $hpos_res['available'] ?? false, '17A.3: HPOS revenue_opportunities returns available=true' );
	test_assert_same( 'wc_order_product_lookup_hpos', $hpos_res['sales_data_source'] ?? '', '17A.3: Detects HPOS lookup path' );
	test_assert_same( 'recorded_order_window', $hpos_res['revenue_basis'] ?? '', '17A.3: Marks revenue_basis=recorded_order_window' );
	test_assert_same( 'IRT', $hpos_res['currency'] ?? '', '17A.3: Preserves WooCommerce currency IRT' );
	test_assert_same( 10600.0, (float) ( $hpos_res['summary']['total_recorded_revenue'] ?? 0 ), '17A.3: Excludes cancelled & out-of-window orders (9000 + 1600 = 10600)' );
	test_assert_same( 1, (int) ( $hpos_res['summary']['out_of_stock_revenue_leaks'] ?? 0 ), '17A.3: Counts 1 out-of-stock revenue leak' );

	$opps_by_id = [];
	foreach ( (array) ( $hpos_res['opportunities'] ?? [] ) as $op ) {
		$opps_by_id[ (int) ( $op['product_id'] ?? 0 ) ] = $op;
	}

	// Product 1701: Highest commercial priority (9000 recorded rev, pos 2.5 benchmark 10% vs 2% CTR -> +80 est clicks -> +36000 est upside)
	$op1 = $opps_by_id[1701] ?? [];
	test_assert_same( 1701, (int) ( $hpos_res['opportunities'][0]['product_id'] ?? 0 ), '17A.4: High-revenue low-CTR product ranks #1 by commercial priority' );
	test_assert_same( 'high_revenue_ctr_optimization', $op1['opportunity_type'] ?? '', '17A.4: Classified as high_revenue_ctr_optimization' );
	test_assert_same( true, $op1['recorded_woocommerce']['is_recorded'] ?? false, '17A.4: Explicitly flags recorded_woocommerce.is_recorded=true' );
	test_assert_same( 9000.0, (float) ( $op1['recorded_woocommerce']['revenue'] ?? 0 ), '17A.4: Verified recorded revenue = 9000.0' );
	test_assert_same( 6, (int) ( $op1['recorded_woocommerce']['units_sold'] ?? 0 ), '17A.4: Verified units_sold = 6' );
	test_assert_same( 2, (int) ( $op1['recorded_woocommerce']['orders_count'] ?? 0 ), '17A.4: Verified orders_count = 2' );
	test_assert_same( true, $op1['estimated_seo_upside']['is_estimate'] ?? false, '17A.5: Explicitly flags estimated_seo_upside.is_estimate=true' );
	test_assert_same( 10.0, (float) ( $op1['estimated_seo_upside']['benchmark_ctr_percent'] ?? 0 ), '17A.5: Benchmark CTR for pos 2.5 is 10.0%' );
	test_assert_same( 80, (int) ( $op1['estimated_seo_upside']['potential_additional_clicks'] ?? 0 ), '17A.5: Estimated additional clicks = 80' );
	test_assert_same( 450.0, (float) ( $op1['estimated_seo_upside']['implied_revenue_per_click'] ?? 0 ), '17A.5: Implied RPC = 9000 / 20 = 450.0' );
	test_assert_same( 36000.0, (float) ( $op1['estimated_seo_upside']['estimated_revenue_upside'] ?? 0 ), '17A.5: Estimated revenue upside = 80 * 450 = 36000.0' );

	// Product 1702: Out of stock high demand leak
	$op2 = $opps_by_id[1702] ?? [];
	test_assert_same( 'out_of_stock_high_demand', $op2['opportunity_type'] ?? '', '17A.6: Product 1702 flagged as out_of_stock_high_demand' );
	test_assert_same( 'manage_woocommerce_seo', $op2['recommended_action']['tool'] ?? '', '17A.6: Recommends manage_woocommerce_seo(set_oos_strategy)' );

	// Product 1703: High search demand, zero sales -> merchant_audit
	$op3 = $opps_by_id[1703] ?? [];
	test_assert_same( 'high_search_demand_zero_sales', $op3['opportunity_type'] ?? '', '17A.7: Product 1703 flagged as high_search_demand_zero_sales' );
	test_assert_same( 'audit_woocommerce_seo', $op3['recommended_action']['tool'] ?? '', '17A.7: Recommends merchant_audit for high-demand zero-sales product' );
	test_assert_true( ! isset( $opps_by_id[1704] ), '17A.7: Private product 1704 excluded from list' );
	test_assert_true( false !== strpos( (string) ( $hpos_res['methodology_note'] ?? '' ), 'not guaranteed revenue attribution' ), '17A.7: Includes transparent methodology_note' );

	// =========================================================================
	// 4. Classic Orders Storage Path (wc_order_product_lookup + wp_posts)
	// =========================================================================
	unset( $GLOBALS['wpdb']->tables['wp_wc_orders'] );
	$GLOBALS['wpdb']->tables['wp_posts'] = [
		[ 'ID' => 5001, 'post_type' => 'shop_order', 'post_status' => 'wc-completed' ],
		[ 'ID' => 5002, 'post_type' => 'shop_order', 'post_status' => 'wc-processing' ],
		[ 'ID' => 5003, 'post_type' => 'shop_order', 'post_status' => 'wc-refunded' ],
	];

	$classic_res = $tool->handle( [ 'action' => 'revenue_opportunities', 'days' => 30, 'limit' => 10 ] );
	test_assert_same( 'wc_order_product_lookup_classic', $classic_res['sales_data_source'] ?? '', '17A.8: Falls back seamlessly to Classic shop_order path when HPOS table absent' );
	test_assert_same( 10600.0, (float) ( $classic_res['summary']['total_recorded_revenue'] ?? 0 ), '17A.8: Classic path computes identical 10600.0 recorded revenue' );

	// =========================================================================
	// 5. Fallback Path (total_sales postmeta when lookup table does not exist)
	// =========================================================================
	unset( $GLOBALS['wpdb']->tables['wp_wc_order_product_lookup'] );
	update_post_meta( 1701, 'total_sales', '10' );
	update_post_meta( 1702, 'total_sales', '0' );

	$meta_res = $tool->handle( [ 'action' => 'revenue_opportunities', 'product_id' => 1701, 'days' => 30 ] );
	test_assert_same( 'product_meta_total_sales', $meta_res['sales_data_source'] ?? '', '17A.9: Falls back to product_meta_total_sales when lookup table missing' );
	test_assert_same( 'lifetime_meta_estimate', $meta_res['revenue_basis'] ?? '', '17A.9: Explicitly tags revenue_basis=lifetime_meta_estimate' );
	test_assert_same( 15000.0, (float) ( $meta_res['opportunities'][0]['recorded_woocommerce']['revenue'] ?? 0 ), '17A.9: Estimates 10 * 1500 = 15000.0 from total_sales meta' );
}
