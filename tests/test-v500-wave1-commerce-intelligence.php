<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_WooCommerce_SEO;

function run_v500_wave1_commerce_intelligence_tests(): void {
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

	if ( ! defined( 'WC_VERSION' ) ) {
		define( 'WC_VERSION', '9.0.0' );
	}

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$gsc     = new GSC_Store();
	$tool    = new Tool_WooCommerce_SEO( $guard, $adapter, $gsc );

	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs   = $registry->get_definitions();
	$wc_def = $defs[0] ?? [];
	$enum   = (array) ( $wc_def['inputSchema']['properties']['action']['enum'] ?? [] );
	test_assert_true( in_array( 'inventory_demand_lifecycle', $enum, true ) && in_array( 'customer_voice_faq', $enum, true ), 'V500W1.1: inventory_demand_lifecycle and customer_voice_faq registered in audit_woocommerce_seo schema' );

	// Seed WooCommerce products:
	// 9301: OOS + high GSC demand + replacement 9302 exists -> show_replacement_and_retain
	// 9302: In-stock replacement for 9301 & 9303
	// 9303: OOS + zero demand + replacement 9302 exists -> redirect_301_to_replacement
	// 9304: OOS + zero demand + NO replacement -> consider_410_or_archive
	// 9305: In-stock low stock (qty=2) + high demand -> low_stock_pause_promo
	$GLOBALS['wp_test_posts'][9301] = new WP_Post( [
		'ID'          => 9301,
		'post_title'  => 'تردمیل خانگی مدل X100',
		'post_status' => 'publish',
		'post_type'   => 'product',
		'post_name'   => 'treadmill-x100',
	] );
	update_post_meta( 9301, '_stock_status', 'outofstock' );
	update_post_meta( 9301, '_stock', '0' );

	$GLOBALS['wp_test_posts'][9302] = new WP_Post( [
		'ID'          => 9302,
		'post_title'  => 'تردمیل خانگی مدل X200 جدید',
		'post_status' => 'publish',
		'post_type'   => 'product',
		'post_name'   => 'treadmill-x200',
	] );
	update_post_meta( 9302, '_stock_status', 'instock' );
	update_post_meta( 9302, '_stock', '15' );

	$GLOBALS['wp_test_posts'][9303] = new WP_Post( [
		'ID'          => 9303,
		'post_title'  => 'تردمیل خانگی مدل X90 قدیمی',
		'post_status' => 'publish',
		'post_type'   => 'product',
		'post_name'   => 'treadmill-x90',
	] );
	update_post_meta( 9303, '_stock_status', 'outofstock' );
	update_post_meta( 9303, '_stock', '0' );

	$GLOBALS['wp_test_posts'][9304] = new WP_Post( [
		'ID'          => 9304,
		'post_title'  => 'ساعت مچی مکانیکی نایاب',
		'post_status' => 'publish',
		'post_type'   => 'product',
		'post_name'   => 'rare-mechanical-watch',
	] );
	update_post_meta( 9304, '_stock_status', 'outofstock' );
	update_post_meta( 9304, '_stock', '0' );

	$GLOBALS['wp_test_posts'][9305] = new WP_Post( [
		'ID'          => 9305,
		'post_title'  => 'دوچرخه ثابت اسپینینگ Pro',
		'post_status' => 'publish',
		'post_type'   => 'product',
		'post_name'   => 'spinning-bike-pro',
	] );
	update_post_meta( 9305, '_stock_status', 'instock' );
	update_post_meta( 9305, '_stock', '2' );

	global $wpdb;
	$yesterday = gmdate( 'Y-m-d', time() - 86400 );
	$wpdb->insert( $gsc->get_table_name(), [
		'metric_date'    => $yesterday,
		'dimension_type' => 'page',
		'search_scope'   => 'web',
		'post_id'        => 9301,
		'page_url'       => 'https://example.com/product/treadmill-x100/',
		'query_text'     => '',
		'clicks'         => 25,
		'impressions'    => 900,
		'ctr'            => 0.027,
		'position'       => 8.2,
	] );
	$wpdb->insert( $gsc->get_table_name(), [
		'metric_date'    => $yesterday,
		'dimension_type' => 'page',
		'search_scope'   => 'web',
		'post_id'        => 9305,
		'page_url'       => 'https://example.com/product/spinning-bike-pro/',
		'query_text'     => '',
		'clicks'         => 30,
		'impressions'    => 700,
		'ctr'            => 0.042,
		'position'       => 5.4,
	] );

	// -------------------------------------------------------------------------
	// 1. inventory_demand_lifecycle
	// -------------------------------------------------------------------------
	$life_res = $tool->handle( [ 'action' => 'inventory_demand_lifecycle', 'limit' => 20 ] );
	test_assert_true( ! is_wp_error( $life_res ) && 5 === (int) ( $life_res['total_products'] ?? 0 ), 'V500W1.2: inventory_demand_lifecycle inspects all 5 products' );

	$by_id = [];
	foreach ( (array) ( $life_res['products'] ?? [] ) as $p ) {
		$by_id[ (int) $p['product_id'] ] = $p;
	}

	test_assert_same( 'show_replacement_and_retain', $by_id[9301]['recommendation']['decision'] ?? '', 'V500W1.3: High-demand OOS product with replacement -> show_replacement_and_retain' );
	test_assert_same( 9302, $by_id[9301]['replacement_candidates'][0]['product_id'] ?? 0, 'V500W1.4: Suggests in-stock replacement product 9302' );
	test_assert_same( 'redirect_301_to_replacement', $by_id[9303]['recommendation']['decision'] ?? '', 'V500W1.5: Low-demand OOS product with replacement -> redirect_301_to_replacement' );
	test_assert_same( 'redirect_301', $by_id[9303]['recommendation']['oos_strategy'] ?? '', 'V500W1.6: Sets oos_strategy=redirect_301 for dead product with replacement' );
	test_assert_same( 'consider_410_or_archive', $by_id[9304]['recommendation']['decision'] ?? '', 'V500W1.7: Low-demand OOS product without replacement -> consider_410_or_archive' );
	test_assert_same( 'low_stock_pause_promo', $by_id[9305]['recommendation']['decision'] ?? '', 'V500W1.8: Low-stock (qty=2) high-demand product -> low_stock_pause_promo' );
	test_assert_true( count( (array) ( $life_res['findings'] ?? [] ) ) >= 4, 'V500W1.9: Emits Finding_Formatter findings for lifecycle actions' );

	// -------------------------------------------------------------------------
	// 2. customer_voice_faq
	// -------------------------------------------------------------------------
	$GLOBALS['wp_test_comments'] = [
		(object) [
			'comment_post_ID'  => 9302,
			'comment_approved' => '1',
			'comment_content'  => 'سلام کیفیتش عالیه. آیا برای آپارتمان مناسب است و صدای کمی دارد؟',
		],
		(object) [
			'comment_post_ID'  => 9302,
			'comment_approved' => '1',
			'comment_content'  => 'آیا برای آپارتمان مناسب است و صدای کمی دارد؟ ممنون.',
		],
		(object) [
			'comment_post_ID'  => 9302,
			'comment_approved' => '1',
			'comment_content'  => 'تحمل وزن تا چند کیلوگرم است؟',
		],
		(object) [
			'comment_post_ID'  => 9302,
			'comment_approved' => '0', // unapproved must be ignored
			'comment_content'  => 'اسپم تایید نشده؟',
		],
	];

	$faq_res = $tool->handle( [ 'action' => 'customer_voice_faq', 'product_id' => 9302 ] );
	$GLOBALS['wp_test_comments'] = [];

	test_assert_true( ! is_wp_error( $faq_res ) && 1 === (int) ( $faq_res['products_count'] ?? 0 ), 'V500W1.10: customer_voice_faq succeeds for product 9302' );
	$qs = (array) ( $faq_res['products'][0]['extracted_questions'] ?? [] );
	test_assert_true( count( $qs ) === 2, 'V500W1.11: Deduplicates recurring buyer questions and ignores unapproved comments' );
	test_assert_same( 2, $qs[0]['mentions'] ?? 0, 'V500W1.12: Counts mentions=2 for recurring apartment noise question' );
	test_assert_true( '' !== ( $faq_res['governance_note'] ?? '' ), 'V500W1.13: Includes editorial review governance_note' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v500_wave1_commerce_intelligence_tests();
	printf(
		"v5.0.0 Wave 1 Commerce Intelligence -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
