<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_CWV;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;
use WP_SEO_MCP\Tools\Tool_Schema;
use WP_SEO_MCP\Tools\Tool_Schema_Graph;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_wave10a_citation_cwv_schema_tests(): void {
	wp_seo_mcp_test_reset();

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
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
		],
		false
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );

	// =========================================================================
	// 1. Advisory Evidence-Based Citation Readiness (No artificial <table> cap)
	// =========================================================================
	$modern_elementor_html = '<main>'
		. '<h1>دوره‌های زبان انگلیسی آموزشگاه کلام</h1>'
		. '<h2>تفاوت دوره‌های زبان انگلیسی آموزشگاه کلام چیست؟</h2>'
		. '<p>دوره‌های آموزشگاه زبان انگلیسی کلام بر اساس گروه سنی، سطح فعلی و هدف زبان‌آموز در سه مسیر اصلی کودکان ۵ تا ۱۲ سال، نوجوانان و بزرگسالان تا آمادگی آیلتس طراحی شده‌اند. تمامی کلاس‌ها با رویکرد مکالمه‌محور، لهجه بریتانیایی، تعیین سطح دقیق و جلسه آزمایشی ۱۰۰٪ رایگان به‌صورت حضوری و آنلاین برگزار می‌شوند.</p>'
		. '<ul><li><strong>رده سنی:</strong> ۵ تا ۱۲ سال</li><li><strong>منابع:</strong> Tiny Talk و Super Safari</li></ul>'
		. '<ul><li><strong>رده سنی:</strong> ۱۶ سال به بالا</li><li><strong>منابع:</strong> English File و Mindset for IELTS</li></ul>'
		. '<h2>چگونه کلاس مناسب خود را انتخاب کنیم؟</h2>'
		. '<p>پیش از ثبت‌نام، گفت‌وگوی کوتاه و تعیین سطح رایگان انجام می‌شود تا سابقه یادگیری، هدف آموزشی و مهارت مکالمه شما دقیقاً سنجیده شود. سپس در یک جلسه آزمایشی رایگان شرکت می‌کنید و پس از اطمینان از تناسب سطح هم‌کلاسی‌ها، دوره منظم حضوری یا آنلاین خود را آغاز می‌کنید.</p>'
		. '<details><summary>آیا جلسه آزمایشی رایگان است؟</summary><p>بله، پیش از شروع رسمی دوره امکان حضور در جلسه آزمایشی وجود دارد.</p></details>'
		. '<details><summary>آیا کلاس آنلاین برگزار می‌شود؟</summary><p>بله، کلاس‌های آنلاین زنده برای سراسر ایران و جهان برگزار می‌شوند.</p></details>'
		. '<p>برای اطلاعات بیشتر صفحه <a href="/about/">درباره کلام</a> و <a href="/contact/">تماس با ما</a> را ببینید.</p>'
		. '<img src="https://example.com/class.webp" alt="کلاس مکالمه زبان انگلیسی کلام" />'
		. '</main>';

	$now_ts  = strtotime( '2026-12-10 12:00:00 UTC' );
	$ev_cit  = Main_Content_Extractor::analyze_citation_readiness(
		$modern_elementor_html,
		[ 'EducationalOrganization', 'FAQPage' ],
		'main',
		[
			'post_modified_gmt' => '2026-12-01 10:00:00',
			'now_timestamp'     => $now_ts,
		]
	);

	test_assert_same( true, $ev_cit['advisory_only'] ?? false, '10A.1: Citation readiness explicitly marks advisory_only=true' );
	test_assert_true( ! empty( $ev_cit['methodology_note'] ), '10A.2: Citation readiness includes transparent methodology_note' );
	test_assert_same( 0, (int) ( $ev_cit['signals']['tables_count'] ?? -1 ), '10A.3: Page has zero raw HTML tables' );
	test_assert_same( 2, (int) ( $ev_cit['signals']['details_count'] ?? 0 ), '10A.4: Detects 2 native <details> accordion elements' );
	test_assert_true( (int) ( $ev_cit['score'] ?? 0 ) >= 95 && 'A' === ( $ev_cit['grade'] ?? '' ), '10A.5: Modern page with lists + <details> + evidence + freshness scores >= 95 without unfair <table> penalty' );
	test_assert_same( 25, (int) ( $ev_cit['subscores']['semantic_structure']['score'] ?? 0 ), '10A.6: semantic_structure subscore awards full 25/25' );
	test_assert_same( 'fresh', (string) ( $ev_cit['signals']['freshness_status'] ?? '' ), '10A.7: Freshness status classified as fresh' );
	test_assert_true( ! empty( $ev_cit['subscores']['evidence_and_freshness']['evidence'] ), '10A.8: Subscores include observable evidence arrays' );

	// Stale & noindex edge cases
	$stale_noindex = Main_Content_Extractor::analyze_citation_readiness(
		$modern_elementor_html,
		[ 'EducationalOrganization', 'FAQPage' ],
		'main',
		[
			'post_modified_gmt' => '2024-01-01 10:00:00',
			'now_timestamp'     => $now_ts,
			'is_noindex'        => true,
		]
	);
	test_assert_same( 0, (int) ( $stale_noindex['subscores']['technical_accessibility']['score'] ?? -1 ), '10A.9: Noindex page receives 0 technical_accessibility score' );
	test_assert_same( 'stale', (string) ( $stale_noindex['signals']['freshness_status'] ?? '' ), '10A.10: Old page (>365d) classified as stale' );
	test_assert_true( false !== stripos( implode( ' ', $stale_noindex['recommendations'] ), 'noindex' ), '10A.11: Noindex triggers explicit recommendation' );
	test_assert_true( false !== stripos( implode( ' ', $stale_noindex['recommendations'] ), 'refresh' ), '10A.12: Stale page triggers freshness refresh recommendation' );

	// Elementor-aware recommended tool on low-scoring rendered page
	$GLOBALS['wp_test_posts'][10101] = new WP_Post(
		[
			'ID'                => 10101,
			'post_type'         => 'page',
			'post_status'       => 'publish',
			'post_title'        => 'Thin Elementor Page',
			'post_name'         => 'thin-elementor-page',
			'post_content'      => '',
			'post_modified_gmt' => '2026-12-09 10:00:00',
		]
	);
	update_post_meta( 10101, '_elementor_data', '[{"id":"el1","elType":"container","elements":[]}]' );
	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => '<!DOCTYPE html><html><head><title>Thin</title></head><body><main><p>کوتاه</p></main></body></html>',
	];
	$tool_rendered = new Tool_Rendered_Content( $guard, $adapter );
	$thin_rc       = $tool_rendered->handle( [ 'action' => 'audit_citation_readiness', 'post_id' => 10101, 'force_refresh' => true ] );
	test_assert_same( true, $thin_rc['advisory_only'] ?? false, '10A.13: Tool_Rendered_Content exposes advisory_only flag' );
	test_assert_same( 'edit_elementor_text', $thin_rc['findings'][0]['recommended_action']['tool'] ?? '', '10A.14: Elementor page finding recommends edit_elementor_text instead of Gutenberg' );

	// =========================================================================
	// 2. CWV Historical Snapshots + Strict Field (CrUX) vs Lab (Lighthouse) Split
	// =========================================================================
	$GLOBALS['wp_test_posts'][10102] = new WP_Post(
		[
			'ID'                => 10102,
			'post_type'         => 'page',
			'post_status'       => 'publish',
			'post_title'        => 'CWV Tracked Page',
			'post_name'         => 'cwv-tracked-page',
			'post_content'      => '<p>Content</p>',
			'post_modified_gmt' => '2026-12-09 10:00:00',
		]
	);

	$psi_run_1 = [
		'loadingExperience' => [
			'metrics' => [
				'LARGEST_CONTENTFUL_PAINT_MS'   => [ 'percentile' => 2200, 'category' => 'FAST' ],
				'INTERACTION_TO_NEXT_PAINT'     => [ 'percentile' => 150, 'category' => 'FAST' ],
				'CUMULATIVE_LAYOUT_SHIFT_SCORE' => [ 'percentile' => 5, 'category' => 'FAST' ],
			],
		],
		'lighthouseResult'  => [
			'categories' => [
				'performance'    => [ 'score' => 0.62 ],
				'seo'            => [ 'score' => 0.95 ],
				'accessibility'  => [ 'score' => 0.90 ],
				'best-practices' => [ 'score' => 0.92 ],
			],
			'audits'     => [
				'largest-contentful-paint' => [ 'numericValue' => 3600 ],
				'total-blocking-time'      => [ 'numericValue' => 420 ],
				'cumulative-layout-shift'  => [ 'numericValue' => 0.08 ],
				'first-contentful-paint'   => [ 'numericValue' => 1800 ],
			],
		],
	];

	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => (string) wp_json_encode( $psi_run_1 ),
	];

	$tool_cwv = new Tool_CWV( $guard );
	$v1       = $tool_cwv->handle( [ 'action' => 'get_page_vitals', 'post_id' => 10102, 'strategy' => 'mobile' ] );
	test_assert_true( is_array( $v1 ) && ! is_wp_error( $v1 ), '10A.15: get_page_vitals succeeds and parses PSI v5 payload' );
	test_assert_same( '28d_rolling_p75', $v1['data_sources']['field_crux']['window'] ?? '', '10A.16: parse_psi_response labels CrUX field source explicitly' );
	test_assert_same( 'synthetic_single_run', $v1['data_sources']['lab_lighthouse']['run_type'] ?? '', '10A.17: parse_psi_response labels Lighthouse lab source explicitly' );

	// Deduplication on same day with identical values
	$tool_cwv->record_history_snapshot( $v1, 10102, gmdate( 'c' ) );
	$hist_dedup = $tool_cwv->handle( [ 'action' => 'get_vitals_history', 'post_id' => 10102, 'strategy' => 'mobile' ] );
	test_assert_same( 1, (int) ( $hist_dedup['snapshots_count'] ?? 0 ), '10A.18: Identical same-day CWV snapshot is deduplicated' );

	// Second snapshot on next day: Lab IMPROVED (+20 perf, -1100ms LCP) while Field REGRESSED (+450ms LCP)
	$next_day_ts              = gmdate( 'c', time() + 86400 );
	$v2                       = $v1;
	$v2['captured_at']        = $next_day_ts;
	$v2['field_metrics']['lcp']['p75'] = 2650;
	$v2['field_metrics']['lcp']['category'] = 'AVERAGE';
	$v2['lab_scores']['performance'] = 82;
	$v2['lab_metrics']['lcp_ms']     = 2500;
	$tool_cwv->record_history_snapshot( $v2, 10102, $next_day_ts );

	$hist = $tool_cwv->handle( [ 'action' => 'get_vitals_history', 'post_id' => 10102, 'strategy' => 'mobile' ] );
	test_assert_same( 2, (int) ( $hist['snapshots_count'] ?? 0 ), '10A.19: get_vitals_history stores and returns 2 dated snapshots' );
	test_assert_same( 'regressed', $hist['trend']['field_crux']['status'] ?? '', '10A.20: CrUX Field trend independently detects regression (+450ms LCP)' );
	test_assert_same( 450, (int) ( $hist['trend']['field_crux']['lcp_delta_ms'] ?? 0 ), '10A.21: CrUX Field LCP delta accurately computed (+450ms)' );
	test_assert_same( 'improved', $hist['trend']['lab_lighthouse']['status'] ?? '', '10A.22: Lighthouse Lab trend independently detects improvement (+20 performance)' );
	test_assert_same( 20, (int) ( $hist['trend']['lab_lighthouse']['performance_delta'] ?? 0 ), '10A.23: Lighthouse Lab performance delta accurately computed (+20)' );
	test_assert_error_code( 'mcp_ssrf_blocked', $tool_cwv->handle( [ 'action' => 'get_vitals_history', 'url' => 'http://169.254.169.254/' ] ), '10A.24: get_vitals_history enforces same-site SSRF guard' );

	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_cwv_history' ), '10A.25: uninstall.php cleans up wp_seo_mcp_cwv_history option' );

	// =========================================================================
	// 3. Schema Realism (Structural Validity vs Rich Result Eligibility) & llms.txt Advisory
	// =========================================================================
	$faq_policy    = Tool_Schema::get_rich_result_policy( 'FAQPage' );
	$howto_policy  = Tool_Schema::get_rich_result_policy( 'HowTo' );
	$course_policy = Tool_Schema::get_rich_result_policy( 'Course' );
	$person_policy = Tool_Schema::get_rich_result_policy( 'Person' );

	test_assert_same( 'restricted', $faq_policy['rich_result_status'], '10A.26: FAQPage policy marks rich_result_status=restricted' );
	test_assert_same( false, $faq_policy['eligible_broadly'], '10A.27: FAQPage is not broadly eligible for Google FAQ rich results' );
	test_assert_same( 'deprecated_rich_result', $howto_policy['rich_result_status'], '10A.28: HowTo policy marks deprecated_rich_result' );
	test_assert_same( true, $course_policy['eligible_broadly'], '10A.29: Course policy marks eligible_broadly=true' );
	test_assert_same( 'entity_graph_only', $person_policy['rich_result_status'], '10A.30: Person policy marks entity_graph_only' );

	// Tool_Schema_Graph returns rich_result_policy on upsert & inspect_overrides
	$schema_graph = new Tool_Schema_Graph( $guard, $logger, $adapter );
	$upsert_faq   = $schema_graph->handle(
		[
			'action'      => 'upsert_entity',
			'post_id'     => 10102,
			'entity_key'  => 'faq_main',
			'schema_type' => 'FAQPage',
			'fields'      => [
				'questions' => [
					[ 'question' => 'سوال اول؟', 'answer' => 'پاسخ کامل سوال اول.' ],
				],
			],
		]
	);
	test_assert_same( 'restricted', $upsert_faq['rich_result_policy']['rich_result_status'] ?? '', '10A.31: Tool_Schema_Graph upsert_entity returns FAQPage rich_result_policy=restricted' );

	$inspected = $schema_graph->handle( [ 'action' => 'inspect_overrides', 'post_id' => 10102 ] );
	test_assert_same( 'restricted', $inspected['rich_result_policies']['faq_main']['rich_result_status'] ?? '', '10A.32: inspect_overrides returns rich_result_policies map' );

	// Tool_Schema evaluates Schema_Runtime overrides and distinguishes validity vs eligibility
	$tool_schema = new Tool_Schema( $guard, $adapter );
	$sch_audit   = $tool_schema->handle( [ 'post_id' => 10102 ] );
	test_assert_same( 1, (int) ( $sch_audit['summary']['posts_with_schema'] ?? 0 ), '10A.33: Tool_Schema recognizes MCP Schema_Runtime overrides on post' );
	test_assert_same( 'valid', $sch_audit['schema_evaluations'][0]['entities'][0]['structural_validity'] ?? '', '10A.34: FAQPage override is structurally valid' );
	test_assert_same( 'restricted', $sch_audit['schema_evaluations'][0]['entities'][0]['rich_result_eligibility']['rich_result_status'] ?? '', '10A.35: Tool_Schema separately flags FAQPage rich_result_eligibility as restricted' );

	// llms.txt advisory positioning
	$site_health  = new Tool_Site_Health( $guard, $adapter, $logger );
	$llms_inspect = $site_health->handle( [ 'action' => 'manage_llms_txt', 'llms_mode' => 'inspect' ] );
	test_assert_true( false !== stripos( (string) ( $llms_inspect['advisory_note'] ?? '' ), 'optional' ), '10A.36: manage_llms_txt inspect includes realistic optional-convention advisory_note' );
}
