<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\RankMath_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Yoast_Adapter;
use WP_SEO_MCP\Admin\Admin_Preview_Renderer;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Audit_Posts;
use WP_SEO_MCP\Tools\Tool_Diagnose_Page;
use WP_SEO_MCP\Tools\Tool_Indexability;
use WP_SEO_MCP\Tools\Tool_Internal_Links_Manager;
use WP_SEO_MCP\Tools\Tool_Redirects;
use WP_SEO_MCP\Tools\Tool_Schema_Graph;
use WP_SEO_MCP\Tools\Tool_Site_Health;
use WP_SEO_MCP\Tools\Tool_WooCommerce_Manager;
use WP_SEO_MCP\Tools\Tool_WooCommerce_SEO;

function run_wave7_guards_preflight_tests(): void {
	wp_seo_mcp_test_reset();

	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '2.0.0', '>=' ), '7.0: WP_SEO_MCP_VERSION >= 2.0.0' );

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_post_types']      = [ 'post', 'page', 'product' ];
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'manage_categories' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page', 'product' ],
		],
		false
	);

	$auth    = new Auth();
	$auth->set_client_context( 'wave7_client', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$adapter = new RankMath_Adapter();
	$redir   = new RankMath_Redirect_Adapter();
	$logger  = new Audit_Logger( $adapter, $auth, $redir );
	$indexer = new Content_Indexer( $guard, $adapter );
	$gsc     = new GSC_Store();

	// Posts fixture: live, draft, noindex, inbound referrer.
	$GLOBALS['wp_test_posts'][8001] = new WP_Post(
		[
			'ID'           => 8001,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'راهنمای کامل سئو وردپرس',
			'post_name'    => 'live-seo-guide',
			'post_content' => '<p>آموزش جامع سئو وردپرس و بهینه‌سازی فنی سایت.</p>',
		]
	);
	$adapter->update_field( 8001, 'focus_keyword', 'سئو وردپرس' );

	$GLOBALS['wp_test_posts'][8002] = new WP_Post(
		[
			'ID'           => 8002,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'مقاله مرجع لینک‌دهنده',
			'post_name'    => 'referring-article',
			'post_content' => '<p>برای اطلاعات بیشتر <a href="/live-seo-guide/">راهنمای سئو وردپرس</a> را بخوانید و درباره تکنیک‌های سئو بیشتر بدانید.</p>',
		]
	);
	$GLOBALS['wp_test_posts'][8003] = new WP_Post(
		[
			'ID'           => 8003,
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => 'کمپین محرمانه پیش‌نویس',
			'post_name'    => 'secret-draft-campaign',
			'post_content' => '<p>محتوای منتشرنشده</p>',
		]
	);
	$GLOBALS['wp_test_posts'][8004] = new WP_Post(
		[
			'ID'           => 8004,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'صفحه تشکر بدون ایندکس',
			'post_name'    => 'thank-you-noindex',
			'post_content' => '<p>صفحه تشکر</p>',
		]
	);
	$adapter->update_robots( 8004, [ 'noindex' ] );

	$indexer->index_post( $GLOBALS['wp_test_posts'][8001], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][8002], true );

	// Seed local GSC metrics for 8001.
	$GLOBALS['wpdb']->insert(
		$gsc->get_table_name(),
		[
			'metric_date'    => gmdate( 'Y-m-d', time() - 2 * 86400 ),
			'dimension_type' => 'page_query',
			'url_hash'       => md5( 'https://example.com/live-seo-guide/' ),
			'page_url'       => 'https://example.com/live-seo-guide/',
			'post_id'        => 8001,
			'query_hash'     => md5( 'سئو وردپرس' ),
			'query_text'     => 'سئو وردپرس',
			'clicks'         => 140,
			'impressions'    => 2500,
			'ctr'            => 0.056,
			'position'       => 3.2,
		]
	);

	// =========================================================================
	// 1. Redirect 200 OK Guard & Forced High-Risk Staging
	// =========================================================================
	$redir_tool = new Tool_Redirects( $guard, $logger, $redir, $adapter, $indexer, $gsc );
	$live_block = $redir_tool->handle(
		[
			'action'     => 'propose_redirect',
			'source_uri' => '/live-seo-guide/',
			'target_url' => '/referring-article/',
		]
	);
	test_assert_error_code( 'mcp_live_source_uri', $live_block, '7.1: propose_redirect blocks live 200 OK post by default' );

	$live_allowed = $redir_tool->handle(
		[
			'action'            => 'propose_redirect',
			'source_uri'        => '/live-seo-guide/',
			'target_url'        => '/referring-article/',
			'allow_live_source' => true,
		]
	);
	test_assert_same( 'staged_for_approval', $live_allowed['status'] ?? '', '7.1: allow_live_source=true forces staging even in live_safe mode' );
	test_assert_same( 'high', $live_allowed['risk'] ?? '', '7.1: allow_live_source=true forces high risk' );
	test_assert_same( 140, (int) ( $live_allowed['preflight_impact']['gsc_28d']['clicks'] ?? 0 ), '7.1: live redirect includes GSC preflight impact clicks' );
	test_assert_same( 1, (int) ( $live_allowed['preflight_impact']['inbound_links_count'] ?? 0 ), '7.1: live redirect includes inbound internal links count' );

	// =========================================================================
	// 2. Internal Link Target Status & Noindex Guard
	// =========================================================================
	$link_engine = new Internal_Link_Engine( $indexer );
	$link_tool   = new Tool_Internal_Links_Manager( $guard, $link_engine, $logger, $indexer );

	$draft_link = $link_tool->handle(
		[
			'action'         => 'preview_insert',
			'source_post_id' => 8002,
			'target_url'     => '/secret-draft-campaign/',
			'anchor_text'    => 'تکنیک‌های سئو',
		]
	);
	test_assert_error_code( 'mcp_target_not_published', $draft_link, '7.2: Internal link preview blocks draft target URL' );

	$noindex_link = $link_tool->handle(
		[
			'action'         => 'preview_insert',
			'source_post_id' => 8002,
			'target_url'     => '/thank-you-noindex/',
			'anchor_text'    => 'تکنیک‌های سئو',
		]
	);
	test_assert_error_code( 'mcp_target_noindex', $noindex_link, '7.2: Internal link preview blocks noindex target URL' );

	// =========================================================================
	// 3. Schema Conflict Pre-Guard & Runtime Deduplication
	// =========================================================================
	update_post_meta( 8001, 'rank_math_schema_FAQPage', [ '@type' => 'FAQPage' ] );
	$schema_tool = new Tool_Schema_Graph( $guard, $logger, $adapter );
	$conflict_sc = $schema_tool->handle(
		[
			'action'      => 'upsert_entity',
			'post_id'     => 8001,
			'entity_key'  => 'faq_extra',
			'schema_type' => 'FAQPage',
			'fields'      => [
				'questions' => [ [ 'question' => 'Q?', 'answer' => 'A.' ] ],
			],
		]
	);
	test_assert_error_code( 'mcp_schema_conflict', $conflict_sc, '7.3: Tool_Schema_Graph blocks conflicting active SEO plugin schema type by default' );

	$GLOBALS['wp_test_queried_post_id'] = 8001;
	update_post_meta(
		8001,
		Schema_Runtime::META_KEY,
		wp_json_encode(
			[
				'disabled_types' => [],
				'entities'       => [
					'dup_prod' => [ '@type' => 'Product', 'name' => 'Duplicate Product' ],
				],
			]
		)
	);
	$rt = new Schema_Runtime( 'rankmath' );
	$out_graph = $rt->filter_json_ld( [ 'wc_product' => [ '@type' => 'Product', 'name' => 'WC Product' ] ] );
	test_assert_true( ! isset( $out_graph['wp_seo_mcp_dup_prod'] ), '7.3: Schema_Runtime skips duplicate Product when Product already exists in live graph' );

	// =========================================================================
	// 4. llms.txt Draft / Noindex Leak Guard
	// =========================================================================
	$health_tool = new Tool_Site_Health( $guard, $adapter, $logger, $redir );
	$leak_draft  = $health_tool->handle(
		[
			'action'       => 'manage_llms_txt',
			'llms_mode'    => 'save',
			'llms_content' => "# Site\n- [Secret](https://example.com/secret-draft-campaign/)",
		]
	);
	test_assert_error_code( 'mcp_llms_private_leak', $leak_draft, '7.4: manage_llms_txt blocks draft URL leak' );

	$leak_noindex = $health_tool->handle(
		[
			'action'       => 'manage_llms_txt',
			'llms_mode'    => 'save',
			'llms_content' => "# Site\n- [TY](https://example.com/thank-you-noindex/)",
		]
	);
	test_assert_error_code( 'mcp_llms_private_leak', $leak_noindex, '7.4: manage_llms_txt blocks noindex URL leak' );

	// =========================================================================
	// 5. Pre-Flight Impact Dry-Run & Pre-Publish Cannibalization Gate
	// =========================================================================
	$diag_tool = new Tool_Diagnose_Page( $adapter, $guard, $indexer, $gsc );
	$impact    = $diag_tool->handle(
		[
			'action'          => 'preflight_impact',
			'post_id'         => 8001,
			'proposed_change' => 'noindex',
		]
	);
	test_assert_same( 'critical', $impact['impact_risk'] ?? '', '7.5: preflight_impact flags critical risk on high-click page' );
	test_assert_same( 140, (int) ( $impact['gsc_28d']['clicks'] ?? 0 ), '7.5: preflight_impact aggregates GSC 28d clicks' );
	test_assert_same( 1, (int) ( $impact['inbound_links_count'] ?? 0 ), '7.5: preflight_impact counts inbound internal links' );

	$canni_hit = $diag_tool->handle(
		[
			'action'        => 'pre_publish_check',
			'title'         => 'آموزش کامل سئو وردپرس برای سایت‌ها',
			'focus_keyword' => 'سئو وردپرس',
		]
	);
	test_assert_same( 'update_existing_recommended', $canni_hit['verdict'] ?? '', '7.5: pre_publish_check recommends updating existing page on exact keyword overlap' );
	test_assert_same( 8001, (int) ( $canni_hit['competing_posts'][0]['post_id'] ?? 0 ), '7.5: pre_publish_check identifies post #8001 as top competitor' );

	$canni_safe = $diag_tool->handle(
		[
			'action'        => 'pre_publish_check',
			'title'         => 'طرز تهیه قهوه اسپرسو خانگی',
			'focus_keyword' => 'قهوه اسپرسو',
		]
	);
	test_assert_same( 'safe_to_publish', $canni_safe['verdict'] ?? '', '7.5: pre_publish_check returns safe_to_publish for unrelated topic' );

	// =========================================================================
	// 6. Persian/RTL SERP Pixel-Width Estimator
	// =========================================================================
	$narrow_px = Path_Normalizer::estimate_serp_pixel_width( str_repeat( 'ا', 55 ), 18 );
	$wide_px   = Path_Normalizer::estimate_serp_pixel_width( str_repeat( 'ش', 55 ), 18 );
	test_assert_true( $wide_px > 580 && $narrow_px < 580, '7.6: estimate_serp_pixel_width distinguishes wide Persian ش (>580px) from narrow ا (<580px)' );

	$serp_html = Admin_Preview_Renderer::render_serp_preview( str_repeat( 'ش', 55 ), 'توضیحات تستی سئو' );
	test_assert_true( false !== strpos( $serp_html, '/580px)' ) && false !== strpos( $serp_html, 'wp-seo-mcp-meter-over' ), '7.6: Admin_Preview_Renderer displays pixel width and marks >580px overflow' );

	$adapter->update_field( 8001, 'title', str_repeat( 'ش', 55 ) ); // 55 chars (<=65) yet >580px.
	$audit_posts = ( new Tool_Audit_Posts( $guard, $adapter ) )->handle( [ 'per_page' => 10 ] );
	$found_8001  = null;
	foreach ( (array) ( $audit_posts['posts'] ?? [] ) as $ap ) {
		if ( 8001 === (int) ( $ap['id'] ?? 0 ) ) {
			$found_8001 = $ap;
			break;
		}
	}
	test_assert_true( is_array( $found_8001 ) && in_array( 'seo_title_pixel_overflow', (array) ( $found_8001['issues'] ?? [] ), true ), '7.6: Tool_Audit_Posts detects seo_title_pixel_overflow under 65 chars' );

	// =========================================================================
	// 7. WooCommerce Agentic Readiness & Category SEO Mutation
	// =========================================================================
	$GLOBALS['wp_test_posts'][8010] = new WP_Post(
		[
			'ID'           => 8010,
			'post_type'    => 'product',
			'post_status'  => 'publish',
			'post_title'   => 'کفش ورزشی',
			'post_name'    => 'running-shoe',
			'post_content' => 'توضیح کامل محصول',
		]
	);
	update_post_meta( 8010, '_price', '1200000' );
	update_post_meta( 8010, '_stock_status', 'instock' );
	update_post_meta( 8010, '_thumbnail_id', 99 );
	update_post_meta( 8010, '_weight', '0.6' );

	$wc_seo = ( new Tool_WooCommerce_SEO( $guard, $adapter ) )->handle( [ 'action' => 'schema_readiness' ] );
	test_assert_true( true === ( $wc_seo['agentic_commerce']['merchant_shipping_ready'] ?? false ), '7.7: WooCommerce schema_readiness reports merchant_shipping_ready when _weight exists' );

	$GLOBALS['wp_test_terms'][81] = (object) [ 'term_id' => 81, 'taxonomy' => 'product_cat', 'name' => 'کفش', 'slug' => 'shoes', 'description' => '' ];
	$wc_mgr = new Tool_WooCommerce_Manager( $guard, $adapter, $logger, $redir );
	$cat_res = $wc_mgr->handle(
		[
			'action'          => 'update_category_seo',
			'term_id'         => 81,
			'seo_title'       => 'خرید کفش ورزشی',
			'seo_description' => 'بهترین کفش‌های ورزشی با ارسال سریع',
		]
	);
	test_assert_same( 'applied', $cat_res['status'] ?? '', '7.7: manage_woocommerce_seo updates product_cat SEO cleanly' );
	test_assert_same( 'خرید کفش ورزشی', $adapter->get_term_seo( 81, 'product_cat' )['seo_title'] ?? '', '7.7: product_cat seo_title persisted' );

	// =========================================================================
	// 8. Cross-Plugin Migration Auditor & hreflang Audit
	// =========================================================================
	$GLOBALS['wp_test_posts'][8015] = new WP_Post(
		[
			'ID'          => 8015,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => 'پست مهاجرت یواست',
			'post_name'   => 'yoast-migration-post',
		]
	);
	$yoast = new Yoast_Adapter();
	$yoast->update_field( 8015, 'title', 'عنوان قدیمی یواست' );
	$yoast->update_field( 8015, 'description', 'توضیحات قدیمی یواست برای انتقال' );

	$mig_res = $health_tool->handle( [ 'action' => 'audit_seo_migration', 'source_provider' => 'yoast' ] );
	test_assert_true( ! empty( $mig_res['available'] ) && (int) ( $mig_res['migratable_posts'] ?? 0 ) >= 1, '7.8: audit_seo_migration finds migratable posts from Yoast to RankMath' );
	$mig_ids = array_column( (array) ( $mig_res['bulk_meta_items'] ?? [] ), 'post_id' );
	test_assert_true( in_array( 8015, $mig_ids, true ), '7.8: audit_seo_migration includes post #8015 in bulk_meta_items' );

	$idx_tool = new Tool_Indexability( $guard, $adapter );
	$hl_errs  = $idx_tool->evaluate_hreflang_links(
		8004,
		'https://example.com/thank-you-noindex/',
		[
			[ 'hreflang' => 'fa', 'href' => 'https://example.com/thank-you-noindex/' ],
			[ 'hreflang' => 'en', 'href' => 'https://example.com/en/thank-you/' ],
		],
		true
	);
	$hl_issues = array_column( $hl_errs, 'issue' );
	test_assert_true( in_array( 'hreflang_points_to_noindex', $hl_issues, true ), '7.9: hreflang audit catches hreflang pointing to noindex URL' );
	test_assert_true( in_array( 'hreflang_missing_x_default', $hl_issues, true ), '7.9: hreflang audit catches missing x-default' );
}
