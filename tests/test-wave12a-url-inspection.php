<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC;
use WP_SEO_MCP\Tools\Tool_Indexability;

function run_wave12a_url_inspection_tests(): void {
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
			'enabled'             => true,
			'bound_user_id'       => 1,
			'execution_mode'      => 'live_safe',
			'allowed_post_types'  => [ 'post', 'page' ],
			'allow_private_posts' => false,
		],
		false
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_12a', [ 'read_only', 'meta_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$store   = new GSC_Store();
	$client  = new GSC_Client();

	// =========================================================================
	// 1. Unconfigured GSC & Uninstall Cleanup Check
	// =========================================================================
	test_assert_error_code( 'gsc_not_configured', $client->inspect_url( 'https://example.com/test/' ), '12A.1: inspect_url returns gsc_not_configured when GSC credentials missing' );

	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_gsc_inspection_quota' ), '12A.2: uninstall.php removes wp_seo_mcp_gsc_inspection_quota option' );

	// Tool_Indexability degrades gracefully when include_url_inspection=true but GSC not configured
	$GLOBALS['wp_test_posts'][12001] = new WP_Post(
		[
			'ID'           => 12001,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'دوره-ها',
			'post_title'   => 'دوره‌های کلام',
			'post_content' => '<p>صفحه دوره‌ها</p>',
		]
	);
	$GLOBALS['wp_test_posts'][12002] = new WP_Post(
		[
			'ID'           => 12002,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'canonical-mismatch-page',
			'post_title'   => 'صفحه تضاد کنونیکال',
			'post_content' => '<p>محتوای نمونه</p>',
		]
	);
	$GLOBALS['wp_test_posts'][12003] = new WP_Post(
		[
			'ID'           => 12003,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'soft-404-blocked',
			'post_title'   => 'صفحه ایندکس‌نشده',
			'post_content' => '<p>محتوای کوتاه</p>',
		]
	);
	$GLOBALS['wp_test_posts'][12004] = new WP_Post(
		[
			'ID'           => 12004,
			'post_type'    => 'post',
			'post_status'  => 'private',
			'post_name'    => 'private-post',
			'post_title'   => 'پست خصوصی',
			'post_content' => '<p>خصوصی</p>',
		]
	);

	$idx_tool     = new Tool_Indexability( $guard, $adapter, null, null, $client );
	$unconf_audit = $idx_tool->handle( [ 'include_url_inspection' => true, 'inspection_limit' => 2 ] );
	test_assert_same( false, $unconf_audit['summary']['url_inspection']['available'] ?? true, '12A.3: Tool_Indexability reports url_inspection.available=false when GSC unconfigured' );

	// =========================================================================
	// 2. Configure GSC Service Account Credentials for Live Inspection Tests
	// =========================================================================
	$pem = '';
	if ( function_exists( 'openssl_pkey_new' ) && function_exists( 'openssl_pkey_export' ) ) {
		$res = @openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
		if ( false !== $res ) {
			@openssl_pkey_export( $res, $pem );
		} else {
			$tmp_cnf = sys_get_temp_dir() . '/wp_seo_mcp_12a_openssl.cnf';
			@file_put_contents( $tmp_cnf, "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n" );
			$res = @openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $tmp_cnf ] );
			if ( false !== $res ) {
				@openssl_pkey_export( $res, $pem, null, [ 'config' => $tmp_cnf ] );
			}
			@unlink( $tmp_cnf );
		}
	}
	if ( '' === $pem ) {
		$pem = "-----BEGIN PRIVATE KEY-----\nWAVE_12A_TEST_KEY\n-----END PRIVATE KEY-----\n";
	}
	$sa_json = (string) wp_json_encode(
		[
			'type'         => 'service_account',
			'client_email' => 'insp-agent@my-project.iam.gserviceaccount.com',
			'private_key'  => $pem,
			'token_uri'    => 'https://oauth2.googleapis.com/token',
		]
	);
	$saved = GSC_Store::save_credentials( 'https://example.com/', $sa_json );
	test_assert_true( is_array( $saved ) && ! empty( $saved['saved'] ), '12A.4: GSC credentials saved for URL Inspection tests' );

	// =========================================================================
	// 3. Single URL Inspection, Persian Canonical Match, 24h Cache & Quota Tracking
	// =========================================================================
	$pass_payload = [
		'inspectionResult' => [
			'inspectionResultLink' => 'https://search.google.com/search-console/inspect?resource_id=example',
			'indexStatusResult'    => [
				'verdict'         => 'PASS',
				'coverageState'   => 'Submitted and indexed',
				'indexingState'   => 'INDEXING_ALLOWED',
				'robotsTxtState'  => 'ALLOWED',
				'pageFetchState'  => 'SUCCESSFUL',
				'lastCrawlTime'   => '2026-12-09T14:20:00Z',
				'crawledAs'       => 'MOBILE',
				'googleCanonical' => 'https://example.com/%d8%af%d9%88%d8%b1%d9%87-%d9%87%d8%a7/',
				'userCanonical'   => 'https://example.com/دوره-ها/',
				'sitemap'         => [ 'https://example.com/sitemap_index.xml' ],
				'referringUrls'   => [ 'https://example.com/' ],
			],
			'richResultsResult'    => [
				'verdict'       => 'PASS',
				'detectedItems' => [
					[ 'richResultType' => 'Course', 'items' => [ [ 'name' => 'English Course', 'issues' => [] ] ] ],
				],
			],
		],
	];

	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( [ 'access_token' => 'tok_insp_abc' ] ) ],
		[ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( $pass_payload ) ],
	];

	$gsc_tool = new Tool_GSC( $client, $guard, $store );
	$r1       = $gsc_tool->handle( [ 'report_type' => 'inspect_url', 'post_id' => 12001 ] );
	test_assert_true( is_array( $r1 ) && ! is_wp_error( $r1 ), '12A.5: Tool_GSC inspect_url succeeds on post_id=12001' );
	test_assert_same( false, $r1['cached'] ?? true, '12A.6: First inspect_url is a live API call (cached=false)' );
	test_assert_same( true, $r1['index_status']['is_indexed'] ?? false, '12A.7: PASS verdict maps to is_indexed=true' );
	test_assert_same( true, $r1['index_status']['canonical_match'] ?? false, '12A.8: Encoded Persian googleCanonical matches decoded userCanonical via Path_Normalizer' );
	test_assert_same( [ 'Course' ], $r1['rich_results']['detected_types'] ?? [], '12A.9: Extracts detected rich result types' );
	test_assert_same( 0, (int) ( $r1['findings_count'] ?? -1 ), '12A.10: Healthy indexed URL emits 0 findings' );
	test_assert_same( 1, (int) ( $r1['quota']['used'] ?? 0 ), '12A.11: Daily quota increments to 1 after live API call' );

	// Second call -> served from 24h transient cache (0 HTTP calls, quota stays at 1!)
	$calls_before = count( $GLOBALS['wp_test_http_calls'] );
	$r1_cached    = $gsc_tool->handle( [ 'report_type' => 'inspect_url', 'post_id' => 12001 ] );
	test_assert_same( true, $r1_cached['cached'] ?? false, '12A.12: Second inspect_url hits 24h transient cache (cached=true)' );
	test_assert_same( $calls_before, count( $GLOBALS['wp_test_http_calls'] ), '12A.13: Cached inspect_url makes 0 HTTP requests' );
	test_assert_same( 1, (int) ( $r1_cached['quota']['used'] ?? 0 ), '12A.14: Cached inspect_url consumes 0 daily quota' );

	// force_refresh=true bypasses cache and consumes 1 quota (access_token already cached)
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( $pass_payload ) ],
	];
	$r1_fresh = $gsc_tool->handle( [ 'report_type' => 'inspect_url', 'post_id' => 12001, 'force_refresh' => true ] );
	test_assert_same( false, $r1_fresh['cached'] ?? true, '12A.15: force_refresh=true bypasses 24h cache' );
	test_assert_same( 2, (int) ( $r1_fresh['quota']['used'] ?? 0 ), '12A.16: force_refresh consumes 1 additional quota unit' );

	// Security guards: private post blocked + SSRF external URL blocked
	test_assert_error_code( 'mcp_private_post_forbidden', $gsc_tool->handle( [ 'report_type' => 'inspect_url', 'post_id' => 12004 ] ), '12A.17: inspect_url blocks private post when allow_private_posts=false' );
	test_assert_error_code( 'mcp_ssrf_blocked', $gsc_tool->handle( [ 'report_type' => 'inspect_url', 'page_url' => 'https://evil.example.org/steal' ] ), '12A.18: inspect_url blocks off-site page_url via SSRF guard' );

	// =========================================================================
	// 4. Canonical Mismatch + Not-Indexed / Soft 404 / Robots Blocked Findings
	// =========================================================================
	$mismatch_payload = [
		'inspectionResult' => [
			'indexStatusResult' => [
				'verdict'         => 'NEUTRAL',
				'coverageState'   => 'Duplicate, Google chose different canonical than user',
				'indexingState'   => 'INDEXING_ALLOWED',
				'robotsTxtState'  => 'ALLOWED',
				'pageFetchState'  => 'SUCCESSFUL',
				'googleCanonical' => 'https://example.com/other-preferred-page/',
				'userCanonical'   => 'https://example.com/canonical-mismatch-page/',
			],
		],
	];
	$blocked_payload = [
		'inspectionResult' => [
			'indexStatusResult' => [
				'verdict'         => 'FAIL',
				'coverageState'   => 'Blocked by robots.txt',
				'indexingState'   => 'BLOCKED_BY_ROBOTS_TXT',
				'robotsTxtState'  => 'DISALLOWED',
				'pageFetchState'  => 'SOFT_404',
				'googleCanonical' => '',
				'userCanonical'   => 'https://example.com/soft-404-blocked/',
			],
		],
	];

	// Batch inspect: 12001 (cache hit), 12002 (canonical mismatch), 12003 (FAIL + robots blocked + SOFT_404), 12004 (private skipped)
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( $mismatch_payload ) ],
		[ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( $blocked_payload ) ],
	];

	$batch_res    = $gsc_tool->handle( [ 'report_type' => 'inspect_urls_batch', 'post_ids' => [ 12001, 12002, 12003, 12004 ] ] );
	$batch_issues = array_column( (array) ( $batch_res['findings'] ?? [] ), 'issue' );

	test_assert_same( 3, (int) ( $batch_res['summary']['processed_count'] ?? 0 ), '12A.19: Batch inspects 3 allowed posts' );
	test_assert_same( 1, (int) ( $batch_res['summary']['cache_hits'] ?? 0 ), '12A.20: Batch reuses cached result for 12001 (1 cache hit)' );
	test_assert_same( 2, (int) ( $batch_res['summary']['api_calls'] ?? 0 ), '12A.21: Batch makes only 2 live API calls for uncached URLs' );
	test_assert_same( 1, (int) ( $batch_res['summary']['indexed_count'] ?? 0 ), '12A.22: Batch counts 1 indexed URL' );
	test_assert_same( 2, (int) ( $batch_res['summary']['not_indexed_count'] ?? 0 ), '12A.23: Batch counts 2 not-indexed URLs' );
	test_assert_same( 1, (int) ( $batch_res['summary']['canonical_mismatch_count'] ?? 0 ), '12A.24: Batch counts 1 canonical mismatch' );
	test_assert_true( isset( $batch_res['skipped_posts'][12004] ), '12A.25: Batch skips forbidden private post 12004 cleanly' );
	test_assert_true( in_array( 'google_canonical_mismatch', $batch_issues, true ), '12A.26: Emits google_canonical_mismatch finding' );
	test_assert_true( in_array( 'google_url_not_indexed', $batch_issues, true ), '12A.27: Emits google_url_not_indexed finding' );
	test_assert_true( in_array( 'google_robots_blocked', $batch_issues, true ), '12A.28: Emits google_robots_blocked finding' );
	test_assert_true( in_array( 'google_page_fetch_failed', $batch_issues, true ), '12A.29: Emits google_page_fetch_failed finding for SOFT_404' );

	// =========================================================================
	// 5. Quota Report, Daily Cap Exhaustion, UTC Midnight Reset & HTTP 429/403
	// =========================================================================
	$q_rep = $gsc_tool->handle( [ 'report_type' => 'inspection_quota' ] );
	test_assert_same( 4, (int) ( $q_rep['quota']['used'] ?? 0 ), '12A.30: inspection_quota reports 4 used calls today' );
	test_assert_same( GSC_Client::INSPECTION_SAFE_CAP - 4, (int) ( $q_rep['quota']['remaining'] ?? -1 ), '12A.31: Remaining daily quota calculated accurately' );

	// Simulate exhausted daily quota on 2026-12-10
	update_option(
		GSC_Client::INSPECTION_QUOTA_OPTION,
		[ 'date' => '2026-12-10', 'used' => GSC_Client::INSPECTION_SAFE_CAP, 'last_429_at' => '' ],
		false
	);
	$exhaust_err = $client->inspect_url( 'https://example.com/uncached-new-url/', false, '', '2026-12-10' );
	test_assert_error_code( 'gsc_inspection_quota_exceeded', $exhaust_err, '12A.32: Blocks live API call when daily safety cap is exhausted' );

	// Cached URL still works even when daily quota is exhausted!
	$cached_when_full = $client->inspect_url( 'https://example.com/دوره-ها/', false, '', '2026-12-10' );
	test_assert_same( true, $cached_when_full['cached'] ?? false, '12A.33: Cached URL remains readable even when daily quota is exhausted' );

	// Next UTC day (2026-12-11) automatically resets quota to 0
	$next_day_q = $client->get_inspection_quota_status( '2026-12-11' );
	test_assert_same( 0, (int) $next_day_q['used'], '12A.34: Quota automatically resets to 0 on next UTC date' );
	test_assert_same( false, $next_day_q['exhausted'], '12A.35: Quota exhausted=false on next UTC date' );

	// HTTP 429 & HTTP 403 error mapping
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 429 ], 'body' => '{}' ],
		[ 'response' => [ 'code' => 403 ], 'body' => (string) wp_json_encode( [ 'error' => [ 'message' => 'Caller does not have permission' ] ] ) ],
	];
	test_assert_error_code( 'gsc_inspection_rate_limited', $client->inspect_url( 'https://example.com/rate-limit-test/', true, '', '2026-12-11' ), '12A.36: Maps HTTP 429 to gsc_inspection_rate_limited' );
	test_assert_true( '' !== $client->get_inspection_quota_status( '2026-12-11' )['last_429_at'], '12A.37: Records last_429_at timestamp on HTTP 429' );
	test_assert_error_code( 'gsc_inspection_forbidden', $client->inspect_url( 'https://example.com/forbidden-test/', true, '', '2026-12-11' ), '12A.38: Maps HTTP 403 to gsc_inspection_forbidden' );

	// =========================================================================
	// 6. Tool_Indexability Opt-In URL Inspection Integration
	// =========================================================================
	// Reset quota option to fresh today so Tool_Indexability can read cached entries cleanly
	delete_option( GSC_Client::INSPECTION_QUOTA_OPTION );

	// Default (include_url_inspection omitted/false): no url_inspection block, 0 HTTP calls
	$calls_before_idx = count( $GLOBALS['wp_test_http_calls'] );
	$idx_default      = $idx_tool->handle( [ 'limit' => 10 ] );
	test_assert_true( ! isset( $idx_default['summary']['url_inspection'] ), '12A.39: Tool_Indexability skips URL Inspection by default to protect quota' );
	test_assert_same( $calls_before_idx, count( $GLOBALS['wp_test_http_calls'] ), '12A.40: Default Tool_Indexability makes 0 Inspection HTTP calls' );

	// Opt-in include_url_inspection=true uses the 24h cached inspection data for 12001/12002/12003
	$idx_live   = $idx_tool->handle( [ 'limit' => 10, 'include_url_inspection' => true, 'inspection_limit' => 3 ] );
	$idx_issues = array_column( (array) ( $idx_live['findings'] ?? [] ), 'issue' );
	test_assert_same( true, $idx_live['summary']['url_inspection']['available'] ?? false, '12A.41: Opt-in include_url_inspection attaches summary.url_inspection' );
	test_assert_same( 3, (int) ( $idx_live['summary']['url_inspection']['processed_count'] ?? 0 ), '12A.42: Inspects up to inspection_limit=3 posts' );
	test_assert_same( 3, (int) ( $idx_live['summary']['url_inspection']['cache_hits'] ?? 0 ), '12A.43: Reuses 24h cache hits cleanly in Tool_Indexability' );
	test_assert_true( in_array( 'google_canonical_mismatch', $idx_issues, true ), '12A.44: Tool_Indexability surfaces google_canonical_mismatch from URL Inspection' );
	test_assert_true( in_array( 'google_url_not_indexed', $idx_issues, true ), '12A.45: Tool_Indexability surfaces google_url_not_indexed from URL Inspection' );

	GSC_Store::delete_credentials();
}
