<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Entity_Integrity_Engine;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_wave11b_entity_integrity_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Version 2.4.0 Check
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '2.4.0', '>=' ), '11B.1: WP_SEO_MCP_VERSION >= 2.4.0' );

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'           => 1,
		'user_login'   => 'admin',
		'display_name' => 'admin',
		'caps'         => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];
	$GLOBALS['wp_test_users'][2]        = (object) [
		'ID'           => 2,
		'user_login'   => 'dr_ghorbanzadeh',
		'display_name' => 'دکتر عیسی قربان‌زاده',
		'caps'         => [ 'edit_posts' => true, 'edit_post' => true ],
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
	update_option( 'blogname', 'آموزشگاه زبان انگلیسی کلام', false );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_11b', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );
	$tool    = new Tool_Site_Health( $guard, $adapter, $logger );
	$engine  = new Entity_Integrity_Engine( $guard, $adapter );

	// =========================================================================
	// 2. Consistent NAP (Persian & Latin digit normalization -> 0 conflicts)
	// =========================================================================
	$GLOBALS['wp_test_posts'][11201] = new WP_Post(
		[
			'ID'                => 11201,
			'post_type'         => 'page',
			'post_status'       => 'publish',
			'post_name'         => 'contact',
			'post_title'        => 'تماس با ما',
			'post_content'      => '<p>شماره مشاوره: ۰۹۱۴ ۱۵۱ ۳۷۲۹ — <a href="tel:+989141513729">تماس مستقیم</a></p>',
			'post_author'       => 2,
			'post_modified_gmt' => '2026-12-05 10:00:00',
		]
	);
	$GLOBALS['wp_test_posts'][11202] = new WP_Post(
		[
			'ID'                => 11202,
			'post_type'         => 'page',
			'post_status'       => 'publish',
			'post_name'         => 'about',
			'post_title'        => 'درباره کلام',
			'post_content'      => '<p>تلفن آموزشگاه: 0914-151-3729</p>',
			'post_author'       => 2,
			'post_modified_gmt' => '2026-12-08 10:00:00',
		]
	);
	Schema_Runtime::save_overrides(
		11201,
		[
			'disabled_types' => [],
			'disabled_ids'   => [],
			'entities'       => [
				'org_main' => [
					'@type'     => 'EducationalOrganization',
					'name'      => 'آموزشگاه زبان انگلیسی کلام',
					'telephone' => '09141513729',
					'address'   => 'مشگین‌شهر، خیابان ذوالفقاری، کوچه سوم',
				],
			],
		]
	);
	Schema_Runtime::save_overrides(
		11202,
		[
			'disabled_types' => [],
			'disabled_ids'   => [],
			'entities'       => [
				'org_about' => [
					'@type'     => 'EducationalOrganization',
					'name'      => 'آموزشگاه زبان انگليسي كلام', // Arabic ي/ك normalized to same Persian string
					'telephone' => '+98 914 151 3729',
					'address'   => 'مشگین شهر، خیابان ذوالفقاری، کوچه سوم',
				],
			],
		]
	);

	$clean_audit = $tool->handle( [ 'action' => 'audit_entity_integrity', 'limit' => 20 ] );
	test_assert_same( true, $clean_audit['advisory_only'] ?? false, '11B.2: audit_entity_integrity explicitly marks advisory_only=true' );
	test_assert_same( 1, (int) ( $clean_audit['summary']['distinct_phones_count'] ?? 0 ), '11B.3: Persian/Latin/+98 formatted phone numbers normalize to 1 canonical phone' );
	test_assert_same( 1, (int) ( $clean_audit['summary']['distinct_org_names_count'] ?? 0 ), '11B.4: Arabic/Persian Yeh/Kaf brand names normalize to 1 canonical brand' );
	test_assert_same( 1, (int) ( $clean_audit['summary']['distinct_addresses_count'] ?? 0 ), '11B.5: ZWNJ/space address variants normalize to 1 canonical address' );
	test_assert_same( 0, (int) ( $clean_audit['summary']['findings_count'] ?? -1 ), '11B.6: Consistent site yields 0 entity integrity findings' );

	// =========================================================================
	// 3. Entity Inconsistencies: Phone, Address, Brand, Person, Generic Author & Duplicate Schema
	// =========================================================================
	$GLOBALS['wp_test_posts'][11203] = new WP_Post(
		[
			'ID'                => 11203,
			'post_type'         => 'post',
			'post_status'       => 'publish',
			'post_name'         => 'old-branch',
			'post_title'        => 'شعبه قدیمی',
			'post_content'      => '<p>شماره جدید تماس: 0914-999-8888</p>',
			'post_author'       => 1, // generic 'admin' author on editorial post
			'post_modified_gmt' => '2026-12-09 10:00:00',
		]
	);
	Schema_Runtime::save_overrides(
		11203,
		[
			'disabled_types' => [],
			'disabled_ids'   => [],
			'entities'       => [
				'org_conflict' => [
					'@type'     => 'LocalBusiness',
					'name'      => 'مؤسسه زبان متفاوت',
					'telephone' => '09149998888',
					'address'   => 'تهران، میدان ولیعصر، پلاک ۱۰',
				],
				'person_1'     => [
					'@type'    => 'Person',
					'name'     => 'دکتر عیسی قربان‌زاده',
					'jobTitle' => 'مدرس آیلتس',
					'sameAs'   => [ 'https://linkedin.com/in/example' ],
				],
				'person_empty' => [
					'@type' => 'Person',
					'name'  => 'مدرس ناشناس',
				],
				'faq_1'        => [
					'@type'      => 'FAQPage',
					'mainEntity' => [ [ '@type' => 'Question', 'name' => 'Q1' ] ],
				],
				'faq_2'        => [
					'@type'      => 'FAQPage',
					'mainEntity' => [ [ '@type' => 'Question', 'name' => 'Q2' ] ],
				],
			],
		]
	);
	// Conflicting jobTitle for the same Person on post 11202
	$ov_11202                          = Schema_Runtime::get_overrides( 11202 );
	$ov_11202['entities']['person_2']  = [
		'@type'    => 'Person',
		'name'     => 'دکتر عیسی قربان‌زاده',
		'jobTitle' => 'مدیر آموزشگاه',
		'sameAs'   => [ 'https://linkedin.com/in/example' ],
	];
	Schema_Runtime::save_overrides( 11202, $ov_11202 );

	$dirty_audit  = $tool->handle( [ 'action' => 'audit_entity_integrity', 'limit' => 20 ] );
	$dirty_issues = array_column( (array) ( $dirty_audit['findings'] ?? [] ), 'issue' );
	test_assert_true( in_array( 'nap_phone_inconsistency', $dirty_issues, true ), '11B.7: Detects nap_phone_inconsistency across pages' );
	test_assert_true( in_array( 'nap_address_inconsistency', $dirty_issues, true ), '11B.8: Detects nap_address_inconsistency across schemas' );
	test_assert_true( in_array( 'brand_entity_inconsistency', $dirty_issues, true ), '11B.9: Detects brand_entity_inconsistency across schemas' );
	test_assert_true( in_array( 'person_entity_inconsistency', $dirty_issues, true ), '11B.10: Detects person_entity_inconsistency for conflicting jobTitle' );
	test_assert_true( in_array( 'incomplete_person_entity', $dirty_issues, true ), '11B.11: Detects incomplete_person_entity missing jobTitle & sameAs' );
	test_assert_true( in_array( 'generic_author_identity', $dirty_issues, true ), '11B.12: Detects generic_author_identity (admin) on blog post' );
	test_assert_true( in_array( 'duplicate_post_schema_type', $dirty_issues, true ), '11B.13: Detects duplicate_post_schema_type (2x FAQPage on same post)' );

	// =========================================================================
	// 4. Content Freshness Intelligence (Fresh/Aging/Stale + Outdated Years + Time-Sensitive Escalation)
	// =========================================================================
	$now_ts = strtotime( '2026-12-10 12:00:00 UTC' );

	$GLOBALS['wp_test_posts'][11210] = new WP_Post(
		[
			'ID'                => 11210,
			'post_type'         => 'post',
			'post_status'       => 'publish',
			'post_name'         => 'tuition-fees-1400',
			'post_title'        => 'شهریه و تعرفه کلاس‌های زبان انگلیسی ۱۴۰۱',
			'post_content'      => '<p>لیست قیمت و شهریه دوره‌های سال 2022 و ۱۴۰۱ با قوانین جدید آموزشی.</p>',
			'post_modified_gmt' => '2024-06-01 10:00:00', // > 900 days stale + time-sensitive + outdated years
		]
	);
	$GLOBALS['wp_test_posts'][11211] = new WP_Post(
		[
			'ID'                => 11211,
			'post_type'         => 'post',
			'post_status'       => 'publish',
			'post_name'         => 'aging-guide-2023',
			'post_title'        => 'راهنمای مطالعه زبان 2023',
			'post_content'      => '<p>بهترین روش‌های تمرین مکالمه انگلیسی در سال 2023.</p>',
			'post_modified_gmt' => '2026-04-01 10:00:00', // ~253 days -> aging + outdated year 2023
		]
	);

	$fresh_res = $engine->audit_content_freshness(
		[
			'limit'         => 20,
			'aging_days'    => 180,
			'stale_days'    => 365,
			'now_timestamp' => $now_ts,
		]
	);
	test_assert_same( 'audit_content_freshness', $fresh_res['action'] ?? '', '11B.14: audit_content_freshness returns valid action' );
	test_assert_true( (int) ( $fresh_res['summary']['fresh_count'] ?? 0 ) >= 3, '11B.15: Counts recent Dec 2026 pages as fresh' );
	test_assert_same( 1, (int) ( $fresh_res['summary']['aging_count'] ?? 0 ), '11B.16: Classifies 253-day page as aging' );
	test_assert_same( 1, (int) ( $fresh_res['summary']['stale_count'] ?? 0 ), '11B.17: Classifies >900-day page as stale' );

	// Top priority refresh queue item must be 11210 (stale + time-sensitive + outdated years = 100)
	$top_refresh = $fresh_res['refresh_queue'][0] ?? [];
	test_assert_same( 11210, (int) ( $top_refresh['post_id'] ?? 0 ), '11B.18: Stale time-sensitive post ranks #1 in refresh_queue' );
	test_assert_same( 100, (int) ( $top_refresh['priority_score'] ?? 0 ), '11B.19: Stale + time-sensitive + outdated years scores priority 100' );
	test_assert_true( in_array( '2022', (array) ( $top_refresh['outdated_years'] ?? [] ), true ), '11B.20: Detects outdated Gregorian year 2022' );
	test_assert_true( in_array( '1401', (array) ( $top_refresh['outdated_years'] ?? [] ), true ), '11B.21: Detects outdated Persian/Jalali year ۱۴۰۱ (normalized to 1401)' );

	$fresh_issues = array_column( (array) ( $fresh_res['findings'] ?? [] ), 'issue' );
	test_assert_true( in_array( 'stale_time_sensitive_content', $fresh_issues, true ), '11B.22: Emits high-severity stale_time_sensitive_content finding' );
	test_assert_true( in_array( 'outdated_year_reference', $fresh_issues, true ), '11B.23: Emits outdated_year_reference finding for aging 2023 post' );

	// Verify Tool_Site_Health dispatches action=audit_content_freshness
	$fresh_via_tool = $tool->handle( [ 'action' => 'audit_content_freshness', 'limit' => 20 ] );
	test_assert_same( 'audit_content_freshness', $fresh_via_tool['action'] ?? '', '11B.24: Tool_Site_Health dispatches audit_content_freshness' );

	// =========================================================================
	// 5. check_broken_links: Definite (404/410/DNS) vs Transient (429/503/Timeout) vs Access-Restricted (403)
	// =========================================================================
	$GLOBALS['wp_test_posts'][11220] = new WP_Post(
		[
			'ID'           => 11220,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'link-classification-test',
			'post_title'   => 'Link Classification Test',
			'post_content' => '<p>'
				. '<a href="https://example.org/dead-404">404</a> '
				. '<a href="https://example.org/gone-410">410</a> '
				. '<a href="https://example.org/dns-dead">DNS</a> '
				. '<a href="https://example.org/rate-429">429</a> '
				. '<a href="https://example.org/srv-503">503</a> '
				. '<a href="https://example.org/timeout-net">Timeout</a> '
				. '<a href="https://example.org/waf-head-403-get-200">WAF OK</a> '
				. '<a href="https://example.org/waf-403-hard">WAF Hard</a>'
				. '</p>',
		]
	);

	// Sequential FIFO queue matching exact probe order (including GET fallback on HTTP 403)
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 404 ], 'body' => '' ],
		[ 'response' => [ 'code' => 410 ], 'body' => '' ],
		new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: nonexistent.invalid' ),
		[ 'response' => [ 'code' => 429 ], 'body' => '' ],
		[ 'response' => [ 'code' => 503 ], 'body' => '' ],
		new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds' ),
		[ 'response' => [ 'code' => 403 ], 'body' => '' ],  // waf-head-403-get-200: 1st probe -> 403
		[ 'response' => [ 'code' => 200 ], 'body' => 'OK' ], // waf-head-403-get-200: GET fallback -> 200
		[ 'response' => [ 'code' => 403 ], 'body' => '' ],  // waf-403-hard: 1st probe -> 403
		[ 'response' => [ 'code' => 403 ], 'body' => 'Forbidden' ], // waf-403-hard: GET fallback -> 403
	];

	$bl = $tool->handle( [ 'action' => 'check_broken_links', 'post_id' => 11220, 'max_urls' => 15 ] );
	test_assert_same( 8, (int) ( $bl['summary']['links_checked'] ?? 0 ), '11B.25: Checked all 8 links' );
	test_assert_same( 3, (int) ( $bl['summary']['broken_count'] ?? -1 ), '11B.26: Definite broken_count = 3 (404, 410, DNS failure only)' );
	test_assert_same( 3, (int) ( $bl['summary']['definite_broken_count'] ?? -1 ), '11B.27: definite_broken_count mirrors 3 confirmed dead links' );
	test_assert_same( 3, (int) ( $bl['summary']['transient_count'] ?? -1 ), '11B.28: Separates 3 transient errors (429, 503, cURL timeout)' );
	test_assert_same( 1, (int) ( $bl['summary']['access_restricted_count'] ?? -1 ), '11B.29: Separates 1 persistent 403 WAF block (while HEAD-403->GET-200 passes cleanly)' );
	test_assert_same( 7, (int) ( $bl['summary']['total_issues_count'] ?? -1 ), '11B.30: total_issues_count = 3 definite + 3 transient + 1 restricted' );

	$broken_urls = array_column( (array) ( $bl['broken_links'] ?? [] ), 'url' );
	test_assert_true( ! in_array( 'https://example.org/waf-head-403-get-200', $broken_urls, true ), '11B.31: HEAD 403 -> GET 200 fallback passes as healthy link' );
	test_assert_true( ! in_array( 'https://example.org/rate-429', $broken_urls, true ), '11B.32: HTTP 429 is NOT misclassified as definite broken link' );

	$transient_urls = array_column( (array) ( $bl['transient_errors'] ?? [] ), 'url' );
	test_assert_true( in_array( 'https://example.org/rate-429', $transient_urls, true ) && in_array( 'https://example.org/srv-503', $transient_urls, true ) && in_array( 'https://example.org/timeout-net', $transient_urls, true ), '11B.33: All 3 retryable errors listed in transient_errors' );
	test_assert_same( true, $bl['transient_errors'][0]['retryable'] ?? false, '11B.34: Transient errors explicitly marked retryable=true' );

	$bl_issues = array_column( (array) ( $bl['findings'] ?? [] ), 'issue' );
	test_assert_true( in_array( 'broken_link_detected', $bl_issues, true ), '11B.35: Emits broken_link_detected for definite dead links' );
	test_assert_true( in_array( 'transient_link_error', $bl_issues, true ), '11B.36: Emits low-severity transient_link_error for 429/503/timeout' );
	test_assert_true( in_array( 'link_access_restricted', $bl_issues, true ), '11B.37: Emits low-severity link_access_restricted for persistent 403' );
}
