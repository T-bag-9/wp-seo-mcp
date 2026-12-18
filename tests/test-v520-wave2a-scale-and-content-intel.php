<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Content_Quality_Analyzer;
use WP_SEO_MCP\Integrations\Content_Disposition_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Content_Similarity_Engine;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;
use WP_SEO_MCP\Tools\Tool_Site_Health;

if ( ! defined( 'ABSPATH' ) ) {
	require_once __DIR__ . '/bootstrap.php';
}

function run_v520_wave2a_scale_and_content_intel_tests(): void {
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
	// 1. Content_Indexer: stream_indexed_rows() + 1,200-Node Graph Scale
	// =========================================================================
	$rows_1200 = [];
	for ( $i = 1; $i <= 1200; $i++ ) {
		$rows_1200[] = [
			'post_id'             => $i,
			'post_type'           => 1 === $i ? 'page' : 'post',
			'editor_type'         => 'classic',
			'url_path'            => 1 === $i ? '/' : '/post-' . $i . '/',
			'title'               => 'Post ' . $i,
			'headings_text'       => 'Heavy headings ' . $i,
			'tokens_json'         => '{"seo":1}',
			'outbound_links_json' => 1 === $i ? '[{"path":"/post-2/"}]' : '[]',
			'word_count'          => 300,
			'is_noindex'          => 0,
			'click_depth'         => 1 === $i ? 0 : -1,
			'inbound_count'       => 0,
			'canonical_state'     => 'self',
			'canonical_target'    => '',
			'redirect_hops'       => 0,
			'in_sitemap'          => 1,
		];
	}
	$GLOBALS['wpdb']->tables['wp_seo_mcp_index'] = $rows_1200;

	$stream1 = $indexer->stream_indexed_rows( [ 'post_id', 'url_path', 'DROP TABLE; --' ], 0, 2 );
	test_assert_same( 2, count( $stream1 ), 'W2A.1: stream_indexed_rows respects batch_size=2' );
	test_assert_same( 1, (int) ( $stream1[0]['post_id'] ?? 0 ), 'W2A.2: stream_indexed_rows starts from lowest post_id ASC' );
	test_assert_true( ! array_key_exists( 'headings_text', $stream1[0] ), 'W2A.3: stream_indexed_rows projects only requested columns' );
	test_assert_true( ! array_key_exists( 'DROP TABLE; --', $stream1[0] ), 'W2A.4: stream_indexed_rows strictly allowlists columns' );

	$stream2 = $indexer->stream_indexed_rows( [ 'post_id' ], 1198, 500 );
	test_assert_same( [ 1199, 1200 ], array_column( $stream2, 'post_id' ), 'W2A.5: stream_indexed_rows paginates past 1,000 rows via cursor' );

	$graph = $indexer->rebuild_architecture_graph( [ 'max_nodes' => 1500, 'persist' => false ] );
	test_assert_same( 1200, (int) ( $graph['total_nodes'] ?? 0 ), 'W2A.6: rebuild_architecture_graph scans all 1,200 nodes (>1,000)' );
	test_assert_true( isset( $graph['nodes'][1] ) && 0 === (int) $graph['nodes'][1]['click_depth'], 'W2A.7: Preserves low-ID cornerstone node #1 (click_depth=0)' );
	test_assert_same( 1, $indexer->count_inbound_links( 2, '/post-2/' ), 'W2A.8: count_inbound_links streams without SELECT * truncation' );

	// =========================================================================
	// 2. Content_Similarity_Engine: Exact, Near-Duplicate & Distinct Posts
	// =========================================================================
	$tokens_exact_a = wp_json_encode( [ 'wordpress' => 4, 'seo' => 5, 'schema' => 3, 'elementor' => 2, 'audit' => 3 ] );
	$tokens_near_b  = wp_json_encode( [ 'wordpress' => 4, 'seo' => 5, 'schema' => 3, 'elementor' => 2, 'speed' => 1 ] );
	$tokens_dist_c  = wp_json_encode( [ 'espresso' => 5, 'roast' => 4, 'latte' => 3, 'grinder' => 3, 'beans' => 2 ] );

	$GLOBALS['wpdb']->tables['wp_seo_mcp_index'] = [
		[
			'post_id'      => 101,
			'post_type'    => 'post',
			'url_path'     => '/wp-seo-guide-1/',
			'title'        => 'WP SEO Guide 1',
			'tokens_json'  => $tokens_exact_a,
			'word_count'   => 250,
			'content_hash' => 'hash_exact_123',
			'inbound_count' => 4,
			'click_depth'  => 1,
		],
		[
			'post_id'      => 102,
			'post_type'    => 'post',
			'url_path'     => '/wp-seo-guide-2/',
			'title'        => 'WP SEO Guide 2',
			'tokens_json'  => $tokens_exact_a,
			'word_count'   => 250,
			'content_hash' => 'hash_exact_123',
			'inbound_count' => 0,
			'click_depth'  => 2,
		],
		[
			'post_id'      => 103,
			'post_type'    => 'product',
			'url_path'     => '/product/wp-seo-plugin/',
			'title'        => 'WP SEO Plugin',
			'tokens_json'  => $tokens_near_b,
			'word_count'   => 220,
			'content_hash' => 'hash_near_456',
			'inbound_count' => 1,
			'click_depth'  => 2,
		],
		[
			'post_id'      => 104,
			'post_type'    => 'post',
			'url_path'     => '/coffee-roasting/',
			'title'        => 'Coffee Roasting',
			'tokens_json'  => $tokens_dist_c,
			'word_count'   => 300,
			'content_hash' => 'hash_coffee_789',
			'inbound_count' => 2,
			'click_depth'  => 1,
		],
	];

	$sim_engine = new Content_Similarity_Engine( $indexer );
	$sim_res    = $sim_engine->detect_near_duplicates( [ 'min_similarity' => 0.70, 'min_words' => 40 ] );
	test_assert_true( ( $sim_res['pairs_count'] ?? 0 ) >= 2, 'W2A.9: detect_near_duplicates finds exact & near-duplicate pairs' );
	$first_pair = $sim_res['pairs'][0] ?? [];
	test_assert_same( 'exact_duplicate', $first_pair['classification'] ?? '', 'W2A.10: Classifies identical hash/tokens as exact_duplicate' );
	$all_pair_ids = [];
	foreach ( $sim_res['pairs'] as $p ) {
		$all_pair_ids[] = $p['post_a']['post_id'];
		$all_pair_ids[] = $p['post_b']['post_id'];
	}
	test_assert_true( ! in_array( 104, $all_pair_ids, true ), 'W2A.11: Distinct post #104 is NOT flagged as duplicate' );

	// =========================================================================
	// 3. Content_Disposition_Engine: All 6 Verdicts + bundle_ready_operations
	// =========================================================================
	$old_gmt = gmdate( 'Y-m-d H:i:s', time() - ( 500 * 86400 ) );
	$new_gmt = gmdate( 'Y-m-d H:i:s', time() - ( 10 * 86400 ) );

	$GLOBALS['wp_test_posts'] = [
		// 101: KEEP (active clicks)
		101 => new WP_Post( [ 'ID' => 101, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Keep Post', 'post_name' => 'wp-seo-guide-1', 'post_modified_gmt' => $new_gmt ] ),
		// 102: MERGE (exact duplicate of 101, weaker sibling)
		102 => new WP_Post( [ 'ID' => 102, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Merge Post', 'post_name' => 'wp-seo-guide-2', 'post_modified_gmt' => $new_gmt ] ),
		// 201: REFRESH (stale + high impressions/inbound)
		201 => new WP_Post( [ 'ID' => 201, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Refresh Post', 'post_name' => 'refresh-guide', 'post_content' => str_repeat( 'guide ', 300 ), 'post_modified_gmt' => $old_gmt ] ),
		// 202: REDIRECT_301 (out-of-stock product, 0 clicks, 0 sales)
		202 => new WP_Post( [ 'ID' => 202, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'OOS Product', 'post_name' => 'oos-item', 'post_content' => str_repeat( 'item ', 80 ), 'post_modified_gmt' => $old_gmt ] ),
		// 203: NOINDEX (utility page /cart/ with 0 clicks, 0 inbound)
		203 => new WP_Post( [ 'ID' => 203, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Cart', 'post_name' => 'cart', 'post_content' => '[woocommerce_cart]', 'post_modified_gmt' => $new_gmt ] ),
		// 204: PRUNE (stale, thin <150 words, 0 clicks, 0 sales, 0 inbound)
		204 => new WP_Post( [ 'ID' => 204, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Prune Post', 'post_name' => 'old-promo-2019', 'post_content' => 'Expired promo.', 'post_modified_gmt' => $old_gmt ] ),
	];
	$GLOBALS['wp_test_post_meta'][202]['_stock_status'] = 'outofstock';
	$GLOBALS['wp_test_post_meta'][202]['total_sales']   = 0;

	$GLOBALS['wpdb']->tables['wp_seo_mcp_index'][] = [
		'post_id' => 201, 'post_type' => 'post', 'url_path' => '/refresh-guide/', 'title' => 'Refresh Post',
		'tokens_json' => '{"guide":3}', 'word_count' => 450, 'inbound_count' => 5, 'click_depth' => 1, 'is_noindex' => 0,
	];

	$GLOBALS['wpdb']->tables['wp_seo_mcp_gsc_metrics'] = [
		[
			'metric_date'    => gmdate( 'Y-m-d', time() - 5 * 86400 ),
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'post_id'        => 101,
			'page_url'       => 'https://example.com/wp-seo-guide-1/',
			'clicks'         => 120,
			'impressions'    => 2000,
			'ctr'            => 0.06,
			'position'       => 3.5,
			'url_hash'       => 'u101',
			'query_hash'     => '',
		],
		[
			'metric_date'    => gmdate( 'Y-m-d', time() - 5 * 86400 ),
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'post_id'        => 201,
			'page_url'       => 'https://example.com/refresh-guide/',
			'clicks'         => 8,
			'impressions'    => 500,
			'ctr'            => 0.016,
			'position'       => 11.2,
			'url_hash'       => 'u201',
			'query_hash'     => '',
		],
	];

	$disp_engine = new Content_Disposition_Engine( $guard, $adapter, $indexer, $gsc, null, $sim_engine );
	$disp_res    = $disp_engine->analyze_site_disposition( [ 'days' => 90, 'stale_days' => 365 ] );

	$verdicts_by_id = [];
	foreach ( $disp_res['items'] as $it ) {
		$verdicts_by_id[ (int) $it['post_id'] ] = $it['verdict'];
	}
	test_assert_same( 'KEEP', $verdicts_by_id[101] ?? '', 'W2A.12: Active post #101 gets KEEP' );
	test_assert_same( 'MERGE', $verdicts_by_id[102] ?? '', 'W2A.13: Weaker duplicate #102 gets MERGE' );
	test_assert_same( 'REFRESH', $verdicts_by_id[201] ?? '', 'W2A.14: Stale post #201 with proven demand gets REFRESH' );
	test_assert_same( 'REDIRECT_301', $verdicts_by_id[202] ?? '', 'W2A.15: OOS zero-demand product #202 gets REDIRECT_301' );
	test_assert_same( 'NOINDEX', $verdicts_by_id[203] ?? '', 'W2A.16: Utility page #203 (/cart/) gets NOINDEX' );
	test_assert_same( 'PRUNE', $verdicts_by_id[204] ?? '', 'W2A.17: Stale thin zero-demand #204 gets PRUNE' );
	test_assert_true( ! empty( $disp_res['bundle_ready_operations'] ), 'W2A.18: Emits bundle_ready_operations for NOINDEX/REDIRECT_301' );

	// =========================================================================
	// 4. Advanced Persian Orthography & Lossless HTML Auto-Fix Proposals
	// =========================================================================
	$raw_html = '<p>این كتاب ها زیبا تر و عالی ترین دوره ها است که می شود استفاده کرد .</p>'
		. '<p>آموزش خوبــی نوشته شده است !</p>'
		. '<a href="https://example.com/می-شود-كتاب" title="مي شود">لینک</a>'
		. '<code>می شود كتاب</code>'
		. '[my_shortcode arg="مي شود"]'
		. '<p>قیمت ۱۲۰ و 300 تومان</p>';

	$plain_fa = trim( wp_strip_all_tags( $raw_html ) );
	$fa_audit = Content_Quality_Analyzer::audit_persian_orthography( $plain_fa );
	test_assert_true( ( $fa_audit['by_rule']['prefix_zwnj'] ?? 0 ) >= 1, 'W2A.19: Detects missing prefix ZWNJ (می شود)' );
	test_assert_true( ( $fa_audit['by_rule']['plural_zwnj'] ?? 0 ) >= 2, 'W2A.20: Detects missing plural ZWNJ (ها)' );
	test_assert_true( ( $fa_audit['by_rule']['comparative_zwnj'] ?? 0 ) >= 2, 'W2A.21: Detects missing comparative/superlative ZWNJ (تر/ترین)' );
	test_assert_true( ( $fa_audit['by_rule']['perfect_verb_zwnj'] ?? 0 ) >= 1, 'W2A.22: Detects missing perfect verb ZWNJ (شده است)' );
	test_assert_true( ( $fa_audit['by_rule']['arabic_chars'] ?? 0 ) >= 1, 'W2A.23: Detects Arabic ي/ك' );
	test_assert_true( ( $fa_audit['by_rule']['kashida'] ?? 0 ) >= 1, 'W2A.24: Detects Kashida (ـ)' );
	test_assert_true( ( $fa_audit['by_rule']['punctuation_spacing'] ?? 0 ) >= 2, 'W2A.25: Detects space before punctuation' );
	test_assert_true( ( $fa_audit['by_rule']['mixed_digits'] ?? 0 ) >= 1, 'W2A.26: Detects mixed Persian/Latin digits' );

	$fixes = Content_Quality_Analyzer::propose_persian_orthography_fixes( $raw_html );
	test_assert_same( true, $fixes['changed'] ?? false, 'W2A.27: propose_persian_orthography_fixes reports changed=true' );
	$fixed = (string) ( $fixes['fixed_html'] ?? '' );
	test_assert_true( false !== strpos( $fixed, "می\u{200C}شود" ), 'W2A.28: Inserts ZWNJ in می شود' );
	test_assert_true( false !== strpos( $fixed, "کتاب\u{200C}ها" ), 'W2A.29: Converts ي/ك and inserts ZWNJ in کتاب‌ها' );
	test_assert_true( false !== strpos( $fixed, "زیبا\u{200C}تر" ), 'W2A.30: Inserts ZWNJ in زیبا‌تر' );
	test_assert_true( false !== strpos( $fixed, "شده\u{200C}است" ), 'W2A.31: Inserts ZWNJ in شده‌است' );
	test_assert_true( false !== strpos( $fixed, 'خوبی' ), 'W2A.32: Strips kashida from خوبی' );
	test_assert_true( false !== strpos( $fixed, 'href="https://example.com/می-شود-كتاب" title="مي شود"' ), 'W2A.33: NEVER mutates HTML attributes or URLs' );
	test_assert_true( false !== strpos( $fixed, '<code>می شود كتاب</code>' ), 'W2A.34: NEVER mutates <code> blocks' );
	test_assert_true( false !== strpos( $fixed, '[my_shortcode arg="مي شود"]' ), 'W2A.35: NEVER mutates [shortcodes]' );

	// =========================================================================
	// 5. MCP Wiring: audit_site_health & audit_rendered_content
	// =========================================================================
	$sh_tool = new Tool_Site_Health( $guard, $adapter, $logger, null, $indexer, $gsc );
	$sh_dup  = $sh_tool->handle( [ 'action' => 'detect_near_duplicates', 'min_similarity' => 0.70 ] );
	test_assert_true( ! is_wp_error( $sh_dup ) && isset( $sh_dup['pairs'] ), 'W2A.36: audit_site_health(detect_near_duplicates) works' );

	$sh_disp = $sh_tool->handle( [ 'action' => 'content_disposition', 'days' => 90 ] );
	test_assert_true( ! is_wp_error( $sh_disp ) && isset( $sh_disp['summary'], $sh_disp['items'] ), 'W2A.37: audit_site_health(content_disposition) works' );

	$GLOBALS['wp_test_posts'][205] = new WP_Post(
		[
			'ID'           => 205,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'پست فارسی',
			'post_content' => '<p>این كتاب ها زیبا تر می شود .</p>',
		]
	);
	$rc_tool = new Tool_Rendered_Content( $guard, $adapter );
	$rc_fa   = $rc_tool->handle( [ 'action' => 'audit_persian_orthography', 'post_id' => 205 ] );
	test_assert_true( ! is_wp_error( $rc_fa ) && ( $rc_fa['fixes']['changed'] ?? false ) === true, 'W2A.38: audit_rendered_content(audit_persian_orthography) returns orthography + lossless fixes' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v520_wave2a_scale_and_content_intel_tests();
	printf(
		"v5.2.0 Wave 2A Scale & Content Intel -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
