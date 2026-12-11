<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Integrations\AI_Bot_Telemetry;
use WP_SEO_MCP\Integrations\Llms_Runtime;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_wave8a_aeo_telemetry_citation_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Version, Defaults (Opt-in OFF) & DB Schema / Uninstall
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '2.1.0', '>=' ), '8A.1: WP_SEO_MCP_VERSION >= 2.1.0' );
	test_assert_true( version_compare( WP_SEO_MCP_DB_VERSION, '2.1.0', '>=' ), '8A.2: WP_SEO_MCP_DB_VERSION >= 2.1.0' );

	$defaults = \WP_SEO_MCP\get_default_settings();
	test_assert_same( false, $defaults['enable_ai_markdown_delivery'], '8A.3: enable_ai_markdown_delivery defaults to false (opt-in)' );
	test_assert_same( false, $defaults['enable_ai_bot_telemetry'], '8A.4: enable_ai_bot_telemetry defaults to false (opt-in)' );

	\WP_SEO_MCP\activate_plugin();
	$ddl_joined = implode( "\n", $GLOBALS['wpdb']->last_ddl );
	test_assert_true( false !== strpos( $ddl_joined, 'seo_mcp_bot_hits' ), '8A.5: activate_plugin creates seo_mcp_bot_hits table' );

	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'seo_mcp_bot_hits' ), '8A.6: uninstall.php drops seo_mcp_bot_hits table' );

	// =========================================================================
	// 2. Setup Test Posts (Published, Draft, Noindex)
	// =========================================================================
	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];

	$rich_html = '<header><nav><a href="/menu">منو</a></nav></header><main>'
		. '<h1>راهنمای جامع سئو هوشمند</h1>'
		. '<h2>سئو معنایی چیست؟</h2>'
		. '<p>سئو معنایی روشی برای بهینه‌سازی محتوا بر اساس هدف جستجوی کاربر و موجودیت‌های مرتبط در وب است که به موتورهای جستجو و مدل‌های هوش مصنوعی کمک می‌کند پاسخ دقیق، ساختاریافته و قابل استناد را مستقیماً از متن صفحه شما استخراج کنند و نرخ دیده‌شدن برند را در نتایج مدرن افزایش دهند.</p>'
		. '<h3>چگونه ساختار صفحه را برای هوش مصنوعی آماده کنیم؟</h3>'
		. '<ul><li>استفاده از هدینگ‌های سوالی شفاف</li><li>نوشتن پاسخ مستقیم ۴۰ تا ۶۰ کلمه‌ای</li><li>افزودن جدول مقایسه و اسکیما</li></ul>'
		. '<table><thead><tr><th>معیار</th><th>وضعیت</th></tr></thead><tbody><tr><td>جدول HTML</td><td>موجود</td></tr><tr><td>اسکیما FAQ</td><td>فعال</td></tr></tbody></table>'
		. '</main><footer>کپی‌رایت</footer><script>alert(1)</script>';

	$GLOBALS['wp_test_posts'][8101] = new WP_Post(
		[
			'ID'                => 8101,
			'post_type'         => 'post',
			'post_status'       => 'publish',
			'post_title'        => 'راهنمای سئو هوشمند',
			'post_name'         => 'smart-seo-guide',
			'post_content'      => $rich_html,
			'post_modified_gmt' => '2026-12-09 09:00:00',
		]
	);
	$GLOBALS['wp_test_posts'][8102] = new WP_Post(
		[
			'ID'                => 8102,
			'post_type'         => 'post',
			'post_status'       => 'draft',
			'post_title'        => 'پیش‌نویس محرمانه',
			'post_name'         => 'secret-draft',
			'post_content'      => '<p>محتوای محرمانه نباید نشت کند.</p>',
			'post_modified_gmt' => '2026-12-09 09:00:00',
		]
	);
	$GLOBALS['wp_test_posts'][8103] = new WP_Post(
		[
			'ID'                => 8103,
			'post_type'         => 'post',
			'post_status'       => 'publish',
			'post_title'        => 'صفحه نوایندکس',
			'post_name'         => 'private-noindex',
			'post_content'      => '<p>صفحه دارای noindex</p>',
			'post_modified_gmt' => '2026-12-09 09:00:00',
		]
	);

	$adapter = new Native_Adapter();
	$adapter->update_robots( 8103, [ 'noindex', 'follow' ] );
	$adapter->update_field( 8101, 'description', 'توضیحات متای راهنمای سئو هوشمند برای استناد AI.' );
	update_post_meta(
		8101,
		Schema_Runtime::META_KEY,
		(string) wp_json_encode(
			[
				'entities' => [
					'faq_main' => [
						'@type' => 'FAQPage',
						'@id'   => 'https://example.com/smart-seo-guide/#faq',
					],
				],
			]
		)
	);

	// =========================================================================
	// 3. AI-Optimized Content Delivery (Opt-in OFF vs ON, Caching, No Leak)
	// =========================================================================
	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'                     => true,
			'bound_user_id'               => 1,
			'execution_mode'              => 'staging',
			'allowed_post_types'          => [ 'post', 'page' ],
			'enable_ai_markdown_delivery' => false,
			'enable_ai_bot_telemetry'     => false,
		],
		false
	);

	$llms = new Llms_Runtime( $adapter );
	test_assert_same( null, $llms->get_virtual_response( '/llms-full.txt' ), '8A.7: /llms-full.txt returns null when opt-in is OFF' );
	test_assert_same( null, $llms->get_virtual_response( '/schemamap.xml' ), '8A.8: /schemamap.xml returns null when opt-in is OFF' );
	test_assert_same( null, $llms->get_markdown_post_response( $GLOBALS['wp_test_posts'][8101], 'text/markdown', '' ), '8A.9: Markdown post delivery returns null when opt-in is OFF' );

	// Enable Opt-in AI Delivery
	$settings                                = \WP_SEO_MCP\get_settings();
	$settings['enable_ai_markdown_delivery'] = true;
	$settings['enable_ai_bot_telemetry']     = true;
	update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

	// 3a. Single-post Markdown via Accept header & ?format=md
	$md_resp = $llms->get_markdown_post_response( $GLOBALS['wp_test_posts'][8101], 'text/markdown, text/html;q=0.8', '' );
	test_assert_true( is_array( $md_resp ) && 200 === $md_resp['status'], '8A.10: Accept: text/markdown serves 200 Markdown response' );
	test_assert_same( 'miss', $md_resp['headers']['X-WP-SEO-MCP-Cache'] ?? '', '8A.11: First Markdown delivery is cache miss' );
	test_assert_true( false !== strpos( $md_resp['body'], '## سئو معنایی چیست؟' ), '8A.12: Markdown preserves Persian headings' );
	test_assert_true( false !== strpos( $md_resp['body'], '| معیار | وضعیت |' ), '8A.13: Markdown converts HTML table to pipe table' );
	test_assert_true( false === strpos( $md_resp['body'], 'alert(1)' ), '8A.14: Markdown strips script tags' );
	test_assert_true( false === strpos( $md_resp['body'], 'کپی‌رایت' ), '8A.15: Markdown strips footer noise in main scope' );

	$md_cached = $llms->get_markdown_post_response( $GLOBALS['wp_test_posts'][8101], '', 'md' );
	test_assert_true( is_array( $md_cached ) && 'hit' === ( $md_cached['headers']['X-WP-SEO-MCP-Cache'] ?? '' ), '8A.16: ?format=md serves cached Markdown hit' );

	// Leak protection on draft & noindex
	test_assert_same( null, $llms->get_markdown_post_response( $GLOBALS['wp_test_posts'][8102], 'text/markdown', '' ), '8A.17: Draft post is blocked from Markdown delivery' );
	test_assert_same( null, $llms->get_markdown_post_response( $GLOBALS['wp_test_posts'][8103], 'text/markdown', '' ), '8A.18: Noindex post is blocked from Markdown delivery' );

	// 3b. /llms-full.txt
	$full_resp = $llms->get_virtual_response( '/llms-full.txt' );
	test_assert_true( is_array( $full_resp ) && 200 === $full_resp['status'], '8A.19: /llms-full.txt returns 200 when opt-in ON' );
	test_assert_true( false !== strpos( $full_resp['body'], 'راهنمای سئو هوشمند' ), '8A.20: /llms-full.txt includes published indexable post' );
	test_assert_true( false === strpos( $full_resp['body'], 'پیش‌نویس محرمانه' ), '8A.21: /llms-full.txt excludes draft post' );
	test_assert_true( false === strpos( $full_resp['body'], 'صفحه نوایندکس' ), '8A.22: /llms-full.txt excludes noindex post' );
	$full_cached = $llms->get_virtual_response( '/llms-full.txt' );
	test_assert_same( 'hit', $full_cached['headers']['X-WP-SEO-MCP-Cache'] ?? '', '8A.23: /llms-full.txt uses transient cache' );

	// 3c. /schemamap.xml
	$smap_resp = $llms->get_virtual_response( '/schemamap.xml' );
	test_assert_true( is_array( $smap_resp ) && 200 === $smap_resp['status'], '8A.24: /schemamap.xml returns 200 when opt-in ON' );
	test_assert_true( false !== strpos( $smap_resp['headers']['Content-Type'] ?? '', 'application/xml' ), '8A.25: /schemamap.xml serves application/xml' );
	test_assert_true( false !== strpos( $smap_resp['body'], '<schema_types>FAQPage</schema_types>' ), '8A.26: /schemamap.xml lists FAQPage schema for post 8101' );
	test_assert_true( false === strpos( $smap_resp['body'], 'private-noindex' ), '8A.27: /schemamap.xml excludes noindex post' );

	// =========================================================================
	// 4. Lightweight AI Bot & Referral Telemetry (0 DB queries on normal visit)
	// =========================================================================
	$telemetry = new AI_Bot_Telemetry();
	$GLOBALS['wpdb']->queries_log = [];

	$normal = $telemetry->record_hit( 8101, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/128.0.0.0', 'https://google.com/' );
	test_assert_same( false, $normal, '8A.28: Normal browser visit is ignored by in-memory pre-filter' );
	test_assert_same( 0, count( $GLOBALS['wpdb']->queries_log ), '8A.29: ZERO DB write queries on normal human visit' );

	$today = gmdate( 'Y-m-d' );
	test_assert_true( $telemetry->record_hit( 8101, 'Mozilla/5.0 AppleWebKit/537.36 (compatible; GPTBot/1.2)', '', $today ), '8A.30: GPTBot crawler hit recorded' );
	test_assert_true( $telemetry->record_hit( 8101, 'Mozilla/5.0 AppleWebKit/537.36 (compatible; GPTBot/1.2)', '', $today ), '8A.31: Second GPTBot hit aggregates into same daily row' );
	test_assert_true( $telemetry->record_hit( 8101, 'Mozilla/5.0 Chrome/128.0', 'https://chatgpt.com/c/abc', $today ), '8A.32: ChatGPT referral hit recorded' );
	test_assert_true( $telemetry->record_hit( 8101, 'PerplexityBot/1.0', '', '2025-01-01' ), '8A.33: Old PerplexityBot hit inserted for purge test' );

	$auth        = new Auth();
	$guard       = new Guard( $auth );
	$logger      = new Audit_Logger( $adapter, $auth );
	$site_health = new Tool_Site_Health( $guard, $adapter, $logger );

	$tel_report = $site_health->handle( [ 'action' => 'audit_ai_telemetry', 'days' => 30 ] );
	test_assert_true( is_array( $tel_report ) && ! is_wp_error( $tel_report ), '8A.34: audit_ai_telemetry tool action returns report' );
	test_assert_same( 3, (int) ( $tel_report['total_hits'] ?? 0 ), '8A.35: Telemetry counts 3 recent hits (2 GPTBot + 1 ChatGPT referral)' );
	test_assert_same( 2, (int) ( $tel_report['crawler_hits'] ?? 0 ), '8A.36: Crawler hits aggregated to 2' );
	test_assert_same( 1, (int) ( $tel_report['referral_hits'] ?? 0 ), '8A.37: Referral hits counted as 1' );

	$purged = $telemetry->purge_old_hits( 90 );
	test_assert_same( 1, $purged, '8A.38: purge_old_hits removes records older than retention window' );

	// =========================================================================
	// 5. Citation-Readiness Auditor (Main_Content_Extractor + Tools)
	// =========================================================================
	$high_cit = Main_Content_Extractor::analyze_citation_readiness( $rich_html, [ 'FAQPage', 'Article' ], 'main' );
	test_assert_true( (int) $high_cit['score'] >= 80 && 'A' === $high_cit['grade'], '8A.39: Well-structured Persian page scores Grade A (>=80) in Citation-Readiness' );
	test_assert_same( 2, (int) $high_cit['signals']['question_headings_count'], '8A.40: Detects 2 Persian question headings' );
	test_assert_same( 1, (int) $high_cit['signals']['direct_answers_count'], '8A.41: Detects 40-60 word direct answer paragraph after heading' );
	test_assert_same( 1, (int) $high_cit['signals']['tables_count'], '8A.42: Detects structured HTML table' );
	test_assert_same( 1, (int) $high_cit['signals']['lists_count'], '8A.43: Detects structured HTML list' );

	$low_cit = Main_Content_Extractor::analyze_citation_readiness( '<main><p>یک پاراگراف کوتاه بدون ساختار.</p></main>', [], 'main' );
	test_assert_true( (int) $low_cit['score'] < 25 && 'F' === $low_cit['grade'], '8A.44: Thin unstructured page scores Grade F (<25)' );
	test_assert_true( count( $low_cit['recommendations'] ) >= 4, '8A.45: Thin page receives actionable Citation-Readiness recommendations' );

	// Tool_Rendered_Content action=audit_citation_readiness (mocking live HTTP GET)
	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => '<!DOCTYPE html><html><head><title>سئو هوشمند</title><script type="application/ld+json">{"@type":"FAQPage"}</script></head><body>' . $rich_html . '</body></html>',
	];
	$tool_rendered = new Tool_Rendered_Content( $guard, $adapter );
	$rc_cit        = $tool_rendered->handle( [ 'action' => 'audit_citation_readiness', 'post_id' => 8101 ] );
	test_assert_true( is_array( $rc_cit ) && ! is_wp_error( $rc_cit ), '8A.46: Tool_Rendered_Content audit_citation_readiness succeeds' );
	test_assert_true( (int) ( $rc_cit['score'] ?? 0 ) >= 80, '8A.47: Tool_Rendered_Content extracts JSON-LD and scores >= 80' );

	// Tool_Site_Health action=audit_citation_readiness
	$sh_cit = $site_health->handle( [ 'action' => 'audit_citation_readiness', 'post_id' => 8101 ] );
	test_assert_true( is_array( $sh_cit ) && ! is_wp_error( $sh_cit ) && 1 === (int) ( $sh_cit['audited_count'] ?? 0 ), '8A.48: Tool_Site_Health audit_citation_readiness succeeds for post_id' );
	test_assert_true( (float) ( $sh_cit['average_score'] ?? 0 ) >= 80.0, '8A.49: Tool_Site_Health uses Schema_Runtime overrides in Citation-Readiness score' );
}
