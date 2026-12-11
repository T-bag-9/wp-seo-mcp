<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Indexability;
use WP_SEO_MCP\Tools\Tool_WooCommerce_SEO;

function run_wave13b_multilingual_merchant_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Version 2.6.0 Check
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '2.6.0', '>=' ), '13B.1: WP_SEO_MCP_VERSION >= 2.6.0' );

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];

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

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_13b', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard    = new Guard( $auth );
	$idx_tool = new Tool_Indexability( $guard, $adapter );

	// =========================================================================
	// 2. Multilingual SEO Intelligence: BCP-47 Validation & Single-Page Checks
	// =========================================================================
	test_assert_true( Tool_Indexability::is_valid_hreflang_code( 'fa' ), '13B.2: fa is valid BCP-47 hreflang' );
	test_assert_true( Tool_Indexability::is_valid_hreflang_code( 'fa-IR' ), '13B.3: fa-IR is valid BCP-47 hreflang' );
	test_assert_true( Tool_Indexability::is_valid_hreflang_code( 'zh-Hans-CN' ), '13B.4: zh-Hans-CN is valid BCP-47 hreflang' );
	test_assert_true( Tool_Indexability::is_valid_hreflang_code( 'x-default' ), '13B.5: x-default is valid hreflang' );
	test_assert_same( false, Tool_Indexability::is_valid_hreflang_code( 'fa_IR' ), '13B.6: Underscore fa_IR rejected as invalid hreflang' );
	test_assert_same( false, Tool_Indexability::is_valid_hreflang_code( 'english' ), '13B.7: Full word english rejected as invalid hreflang' );

	$bad_hl_findings = $idx_tool->evaluate_hreflang_links(
		13501,
		'https://example.com/fa/courses/',
		[
			[ 'hreflang' => 'fa_IR', 'href' => 'https://example.com/fa/courses/' ],
			[ 'hreflang' => 'en', 'href' => 'https://example.com/en/courses/' ],
			[ 'hreflang' => 'en', 'href' => 'https://example.com/en/classes-dup/' ],
			[ 'hreflang' => 'x-default', 'href' => 'https://example.com/en/courses/' ],
		],
		false
	);
	$bad_hl_issues = array_column( $bad_hl_findings, 'issue' );
	test_assert_true( in_array( 'hreflang_invalid_code', $bad_hl_issues, true ), '13B.8: Flags invalid hreflang code fa_IR' );
	test_assert_true( in_array( 'hreflang_duplicate_code', $bad_hl_issues, true ), '13B.9: Flags duplicate hreflang code pointing to different URLs' );

	// =========================================================================
	// 3. Multilingual Cluster Evaluation: Clean Reciprocal vs Broken / Untranslated
	// =========================================================================
	$clean_cluster = $idx_tool->evaluate_multilingual_cluster(
		[
			[
				'post_id'     => 13501,
				'url'         => 'https://example.com/fa/courses/',
				'lang'        => 'fa',
				'http_status' => 200,
				'is_noindex'  => false,
				'canonical'   => 'https://example.com/fa/courses/',
				'hreflang'    => [
					[ 'hreflang' => 'fa', 'href' => 'https://example.com/fa/courses/' ],
					[ 'hreflang' => 'en', 'href' => 'https://example.com/en/courses/' ],
					[ 'hreflang' => 'x-default', 'href' => 'https://example.com/en/courses/' ],
				],
				'seo_meta'    => [
					'title'       => 'دوره‌های زبان انگلیسی آموزشگاه کلام',
					'description' => 'بهترین کلاس‌های مکالمه زبان انگلیسی حضوری و آنلاین در کلام.',
				],
			],
			[
				'post_id'     => 13502,
				'url'         => 'https://example.com/en/courses/',
				'lang'        => 'en',
				'http_status' => 200,
				'is_noindex'  => false,
				'canonical'   => 'https://example.com/en/courses/',
				'hreflang'    => [
					[ 'hreflang' => 'en', 'href' => 'https://example.com/en/courses/' ],
					[ 'hreflang' => 'fa', 'href' => 'https://example.com/fa/courses/' ],
					[ 'hreflang' => 'x-default', 'href' => 'https://example.com/en/courses/' ],
				],
				'seo_meta'    => [
					'title'       => 'English Courses at Kalam Language Institute',
					'description' => 'Conversational British English classes onsite and online at Kalam.',
				],
			],
		]
	);
	test_assert_same( true, $clean_cluster['reciprocal_ok'], '13B.10: Clean bidirectional cluster passes reciprocal_ok=true' );
	test_assert_same( 0, $clean_cluster['untranslated_meta_count'], '13B.11: Localized titles/descriptions report 0 untranslated meta issues' );
	test_assert_same( 0, count( $clean_cluster['findings'] ), '13B.12: Clean multilingual cluster produces 0 findings' );

	// Broken cluster: missing return tag, canonical conflict, non-200 alternate, noindex alternate, untranslated title & missing description
	$broken_cluster = $idx_tool->evaluate_multilingual_cluster(
		[
			[
				'post_id'     => 13501,
				'url'         => 'https://example.com/fa/courses/',
				'lang'        => 'fa',
				'http_status' => 200,
				'is_noindex'  => false,
				'canonical'   => 'https://example.com/other-canonical/', // canonical conflict!
				'hreflang'    => [
					[ 'hreflang' => 'fa', 'href' => 'https://example.com/fa/courses/' ],
					[ 'hreflang' => 'en', 'href' => 'https://example.com/en/courses/' ],
					[ 'hreflang' => 'de', 'href' => 'https://example.com/de/courses/' ],
					[ 'hreflang' => 'x-default', 'href' => 'https://example.com/en/courses/' ],
				],
				'seo_meta'    => [
					'title'       => 'English Courses at Kalam Institute Official',
					'description' => 'توضیحات فارسی دوره زبان انگلیسی در آموزشگاه کلام.',
				],
			],
			[
				'post_id'     => 13502,
				'url'         => 'https://example.com/en/courses/',
				'lang'        => 'en',
				'http_status' => 200,
				'is_noindex'  => true, // noindex target!
				'canonical'   => 'https://example.com/en/courses/',
				'hreflang'    => [
					[ 'hreflang' => 'en', 'href' => 'https://example.com/en/courses/' ],
					// Missing return tag to /fa/courses/!
				],
				'seo_meta'    => [
					'title'       => 'English Courses at Kalam Institute Official', // Untranslated copy!
					'description' => '', // Missing meta description!
				],
			],
			[
				'post_id'     => 13503,
				'url'         => 'https://example.com/de/courses/',
				'lang'        => 'de',
				'http_status' => 404, // Non-200 alternate!
				'is_noindex'  => false,
				'canonical'   => '',
				'hreflang'    => [],
				'seo_meta'    => [],
			],
		]
	);
	$broken_ml_issues = array_column( $broken_cluster['findings'], 'issue' );
	test_assert_same( false, $broken_cluster['reciprocal_ok'], '13B.13: Broken cluster flags reciprocal_ok=false' );
	test_assert_true( in_array( 'hreflang_missing_return_tag', $broken_ml_issues, true ), '13B.14: Detects hreflang_missing_return_tag' );
	test_assert_true( in_array( 'hreflang_canonical_conflict', $broken_ml_issues, true ), '13B.15: Detects hreflang_canonical_conflict' );
	test_assert_true( in_array( 'hreflang_non_200_target', $broken_ml_issues, true ), '13B.16: Detects hreflang_non_200_target (HTTP 404)' );
	test_assert_true( in_array( 'hreflang_points_to_noindex', $broken_ml_issues, true ), '13B.17: Detects hreflang_points_to_noindex on alternate' );
	test_assert_true( in_array( 'multilingual_untranslated_meta', $broken_ml_issues, true ), '13B.18: Detects untranslated identical SEO title across fa & en' );
	test_assert_true( in_array( 'multilingual_missing_seo_meta', $broken_ml_issues, true ), '13B.19: Detects missing SEO description on translation' );

	// =========================================================================
	// 4. End-to-End audit_indexability_conflicts(action=multilingual_audit) with HTTP Mocks
	// =========================================================================
	$GLOBALS['wp_test_posts'][13510] = new WP_Post(
		[ 'ID' => 13510, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'fa-about', 'post_title' => 'درباره ما' ]
	);
	$GLOBALS['wp_test_posts'][13511] = new WP_Post(
		[ 'ID' => 13511, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'en-about', 'post_title' => 'About Us' ]
	);
	$GLOBALS['wp_test_posts'][13512] = new WP_Post(
		[ 'ID' => 13512, 'post_type' => 'page', 'post_status' => 'private', 'post_name' => 'priv-about', 'post_title' => 'Private' ]
	);
	$adapter->update_field( 13510, 'title', 'About Kalam Language Institute Official' );
	$adapter->update_field( 13511, 'title', 'About Kalam Language Institute Official' );

	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => '<html><head><link rel="canonical" href="https://example.com/fa-about/" /><link rel="alternate" hreflang="fa" href="https://example.com/fa-about/" /><link rel="alternate" hreflang="en" href="https://example.com/en-about/" /><link rel="alternate" hreflang="x-default" href="https://example.com/en-about/" /></head><body>FA</body></html>',
		],
		[
			'response' => [ 'code' => 200 ],
			'body'     => '<html><head><link rel="canonical" href="https://example.com/en-about/" /><link rel="alternate" hreflang="en" href="https://example.com/en-about/" /></head><body>EN</body></html>',
		],
	];

	$ml_e2e        = $idx_tool->handle( [ 'action' => 'multilingual_audit', 'post_id' => 13510 ] );
	$ml_e2e_issues = array_column( (array) ( $ml_e2e['findings'] ?? [] ), 'issue' );
	test_assert_same( 'multilingual_audit', $ml_e2e['action'] ?? '', '13B.20: End-to-end multilingual_audit succeeds' );
	test_assert_same( 2, (int) ( $ml_e2e['summary']['http_fetches'] ?? 0 ), '13B.21: Fetches source + same-site alternate exactly once each' );
	test_assert_true( in_array( 'hreflang_missing_return_tag', $ml_e2e_issues, true ), '13B.22: End-to-end audit detects missing return tag on live alternate HTML' );
	test_assert_true( in_array( 'multilingual_untranslated_meta', $ml_e2e_issues, true ), '13B.23: End-to-end audit resolves alternate post_id and catches untranslated SEO title' );
	test_assert_error_code( 'mcp_private_post_forbidden', $idx_tool->handle( [ 'action' => 'multilingual_audit', 'post_id' => 13512 ] ), '13B.24: multilingual_audit blocks private post_id' );

	// =========================================================================
	// 5. Merchant SEO Intelligence (Simple Product Parity & Drift Detection)
	// =========================================================================
	$GLOBALS['wp_test_post_types'] = [ 'post', 'page', 'product', 'product_variation' ];
	update_option( 'woocommerce_currency', 'USD', false );
	$wc_tool = new Tool_WooCommerce_SEO( $guard, $adapter );

	$GLOBALS['wp_test_posts'][13601] = new WP_Post(
		[
			'ID'                => 13601,
			'post_type'         => 'product',
			'post_status'       => 'publish',
			'post_name'         => 'wireless-mic',
			'post_title'        => 'Wireless Microphone Pro',
			'post_content'      => 'Studio wireless microphone.',
			'post_modified_gmt' => '2026-12-10 10:00:00',
		]
	);
	$GLOBALS['wp_test_post_meta'][13601] = [
		'_price'        => '149.99',
		'_stock_status' => 'instock',
		'_sku'          => 'MIC-PRO-100',
		'_thumbnail_id' => 13699,
	];

	// 5a. Perfectly in-sync live Product HTML
	$synced_prod_html = '<!DOCTYPE html><html><head>'
		. '<meta property="product:price:amount" content="149.99" />'
		. '<meta property="product:price:currency" content="USD" />'
		. '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Wireless Microphone Pro","sku":"MIC-PRO-100","offers":{"@type":"Offer","price":"149.99","priceCurrency":"USD","availability":"https://schema.org/InStock"}}</script>'
		. '</head><body><h1>Wireless Microphone Pro</h1></body></html>';

	$p_ok = $wc_tool->analyze_product_merchant_parity( $GLOBALS['wp_test_posts'][13601], $synced_prod_html );
	test_assert_same( true, $p_ok['in_sync'], '13B.25: In-sync simple product passes merchant parity with in_sync=true' );
	test_assert_same( 0, count( $p_ok['findings'] ), '13B.26: In-sync simple product emits 0 merchant findings' );

	// 5b. Missing Product JSON-LD completely
	$p_missing = $wc_tool->analyze_product_merchant_parity( $GLOBALS['wp_test_posts'][13601], '<html><head><title>Mic</title></head><body>No schema</body></html>' );
	test_assert_same( 'missing_rendered_product_schema', $p_missing['findings'][0]['issue'] ?? '', '13B.27: Detects critical missing_rendered_product_schema' );

	// 5c. Multi-drift: duplicate Product nodes, stale price (199 vs 149.99), wrong currency (EUR vs USD), OutOfStock vs instock, SKU mismatch, OG price mismatch
	$drifted_prod_html = '<!DOCTYPE html><html><head>'
		. '<meta property="product:price:amount" content="199.00" />'
		. '<script type="application/ld+json">{"@graph":[{"@type":"Product","name":"Mic","sku":"OLD-SKU","offers":{"@type":"Offer","price":"199.00","priceCurrency":"EUR","availability":"https://schema.org/OutOfStock"}},{"@type":"Product","name":"Duplicate Mic"}]}</script>'
		. '</head><body>Drifted</body></html>';

	$p_drift        = $wc_tool->analyze_product_merchant_parity( $GLOBALS['wp_test_posts'][13601], $drifted_prod_html );
	$p_drift_issues = array_column( $p_drift['findings'], 'issue' );
	test_assert_same( false, $p_drift['in_sync'], '13B.28: Drifted product reports in_sync=false' );
	test_assert_true( in_array( 'duplicate_rendered_product_schema', $p_drift_issues, true ), '13B.29: Detects duplicate_rendered_product_schema' );
	test_assert_true( in_array( 'merchant_price_mismatch', $p_drift_issues, true ), '13B.30: Detects critical merchant_price_mismatch' );
	test_assert_true( in_array( 'merchant_currency_mismatch', $p_drift_issues, true ), '13B.31: Detects merchant_currency_mismatch (EUR vs USD)' );
	test_assert_true( in_array( 'merchant_availability_mismatch', $p_drift_issues, true ), '13B.32: Detects critical merchant_availability_mismatch (OutOfStock vs instock)' );
	test_assert_true( in_array( 'merchant_sku_mismatch', $p_drift_issues, true ), '13B.33: Detects merchant_sku_mismatch' );
	test_assert_true( in_array( 'merchant_og_price_mismatch', $p_drift_issues, true ), '13B.34: Detects merchant_og_price_mismatch' );

	// =========================================================================
	// 6. Merchant SEO Intelligence: Variable Products (ProductGroup / AggregateOffer / Variations)
	// =========================================================================
	$GLOBALS['wp_test_posts'][13610] = new WP_Post(
		[
			'ID'                => 13610,
			'post_type'         => 'product',
			'post_status'       => 'publish',
			'post_name'         => 'english-bundle',
			'post_title'        => 'English Course Bundle',
			'post_modified_gmt' => '2026-12-10 10:00:00',
		]
	);
	$GLOBALS['wp_test_post_meta'][13610] = [
		'_price'        => '100',
		'_stock_status' => 'instock',
		'_sku'          => 'BND-BASE',
	];
	$GLOBALS['wp_test_posts'][13611] = new WP_Post(
		[ 'ID' => 13611, 'post_type' => 'product_variation', 'post_status' => 'publish', 'post_parent' => 13610, 'post_title' => 'Standard' ]
	);
	$GLOBALS['wp_test_post_meta'][13611] = [ '_price' => '100', '_stock_status' => 'instock', '_sku' => 'BND-STD' ];
	$GLOBALS['wp_test_posts'][13612] = new WP_Post(
		[ 'ID' => 13612, 'post_type' => 'product_variation', 'post_status' => 'publish', 'post_parent' => 13610, 'post_title' => 'VIP' ]
	);
	$GLOBALS['wp_test_post_meta'][13612] = [ '_price' => '250', '_stock_status' => 'instock', '_sku' => 'BND-VIP' ];

	// 6a. Healthy ProductGroup with hasVariant covering 100..250
	$pg_ok_html = '<html><head><script type="application/ld+json">{"@type":"ProductGroup","name":"English Course Bundle","sku":"BND-BASE","hasVariant":[{"@type":"Product","sku":"BND-STD","offers":{"@type":"Offer","price":"100","priceCurrency":"USD","availability":"https://schema.org/InStock"}},{"@type":"Product","sku":"BND-VIP","offers":{"@type":"Offer","price":"250","priceCurrency":"USD","availability":"https://schema.org/InStock"}}]}</script></head><body>Bundle</body></html>';
	$pg_ok      = $wc_tool->analyze_product_merchant_parity(
		$GLOBALS['wp_test_posts'][13610],
		$pg_ok_html,
		[ $GLOBALS['wp_test_posts'][13611], $GLOBALS['wp_test_posts'][13612] ]
	);
	test_assert_same( true, $pg_ok['in_sync'], '13B.35: Variable product with valid ProductGroup + hasVariant passes in_sync=true' );
	test_assert_same( true, $pg_ok['summary']['is_variable'], '13B.36: Marks summary.is_variable=true' );

	// 6b. Flat single Offer on variable product with price spread -> flags merchant_variant_schema_incomplete
	$flat_var_html = '<html><head><script type="application/ld+json">{"@type":"Product","name":"English Course Bundle","sku":"BND-BASE","offers":{"@type":"Offer","price":"100","priceCurrency":"USD","availability":"https://schema.org/InStock"}}</script></head><body>Bundle</body></html>';
	$flat_var      = $wc_tool->analyze_product_merchant_parity(
		$GLOBALS['wp_test_posts'][13610],
		$flat_var_html,
		[ $GLOBALS['wp_test_posts'][13611], $GLOBALS['wp_test_posts'][13612] ]
	);
	test_assert_true( in_array( 'merchant_variant_schema_incomplete', array_column( $flat_var['findings'], 'issue' ), true ), '13B.37: Detects merchant_variant_schema_incomplete when variable product lacks AggregateOffer/hasVariant' );

	// 6c. End-to-end handle(action=merchant_audit) with HTTP mock, 10-min transient cache & variation auto-loading
	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => $pg_ok_html ],
	];
	$m1 = $wc_tool->handle( [ 'action' => 'merchant_audit', 'product_id' => 13610 ] );
	test_assert_same( 'merchant_audit', $m1['action'] ?? '', '13B.38: End-to-end merchant_audit succeeds' );
	test_assert_same( 1, (int) ( $m1['summary']['in_sync_count'] ?? 0 ), '13B.39: Auto-loads published variations and confirms in_sync_count=1' );
	test_assert_same( 2, (int) ( $m1['products'][0]['variations_count'] ?? 0 ), '13B.40: Automatically loaded 2 product_variation children' );

	// Second call hits transient cache (0 additional HTTP requests)
	$calls_before = count( $GLOBALS['wp_test_http_calls'] );
	$m2           = $wc_tool->handle( [ 'action' => 'merchant_audit', 'product_id' => 13610 ] );
	test_assert_same( $calls_before, count( $GLOBALS['wp_test_http_calls'] ), '13B.41: Second merchant_audit reuses 10-min HTML transient cache' );

	// force_refresh with HTTP 500 -> emits merchant_product_fetch_failed
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 500 ], 'body' => 'Error' ],
	];
	$m_err = $wc_tool->handle( [ 'action' => 'merchant_audit', 'product_id' => 13610, 'force_refresh' => true ] );
	test_assert_same( 1, (int) ( $m_err['summary']['fetch_errors'] ?? 0 ), '13B.42: force_refresh records fetch_errors=1 on HTTP 500' );
	test_assert_same( 'merchant_product_fetch_failed', $m_err['findings'][0]['issue'] ?? '', '13B.43: Emits merchant_product_fetch_failed on non-200 product page' );

	// Private product blocked on merchant_audit
	$GLOBALS['wp_test_posts'][13620] = new WP_Post( [ 'ID' => 13620, 'post_type' => 'product', 'post_status' => 'private', 'post_title' => 'Private Product' ] );
	test_assert_error_code( 'mcp_private_post_forbidden', $wc_tool->handle( [ 'action' => 'merchant_audit', 'product_id' => 13620 ] ), '13B.44: merchant_audit blocks private product' );
}
