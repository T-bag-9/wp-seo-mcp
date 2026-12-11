<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;

function run_wave12b_ai_search_anomalies_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Version 2.5.0 & DB 2.3.0 DDL Check (search_scope column + unique key)
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '2.5.0', '>=' ), '12B.1: WP_SEO_MCP_VERSION >= 2.5.0' );
	test_assert_true( version_compare( WP_SEO_MCP_DB_VERSION, '2.3.0', '>=' ), '12B.2: WP_SEO_MCP_DB_VERSION >= 2.3.0' );

	$GLOBALS['wpdb']->last_ddl = [];
	\WP_SEO_MCP\activate_plugin();
	$ddl = implode( "\n", $GLOBALS['wpdb']->last_ddl );
	test_assert_true( false !== strpos( $ddl, 'search_scope varchar(16)' ), '12B.3: seo_mcp_gsc_metrics DDL adds search_scope column' );
	test_assert_true( false !== strpos( $ddl, 'metric_unique (metric_date,dimension_type,search_scope,url_hash,query_hash)' ), '12B.4: metric_unique key includes search_scope' );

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

	// Setup test posts
	$GLOBALS['wp_test_posts'][12201] = new WP_Post(
		[ 'ID' => 12201, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'classes', 'post_title' => 'دوره‌های کلام' ]
	);
	$GLOBALS['wp_test_posts'][12202] = new WP_Post(
		[ 'ID' => 12202, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'ielts-guide', 'post_title' => 'راهنمای آیلتس' ]
	);
	$GLOBALS['wp_test_posts'][12203] = new WP_Post(
		[ 'ID' => 12203, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'new-ai-page', 'post_title' => 'مقاله جدید AI' ]
	);
	$GLOBALS['wp_test_posts'][12204] = new WP_Post(
		[ 'ID' => 12204, 'post_type' => 'post', 'post_status' => 'private', 'post_name' => 'secret', 'post_title' => 'خصوصی' ]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_12b', [ 'read_only', 'meta_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );
	$store   = new GSC_Store();

	// =========================================================================
	// 2. GSC_Client Scope Normalization, Dimension Stripping & 400 Error Mapping
	// =========================================================================
	test_assert_same( 'generativeAi', GSC_Client::normalize_search_scope( 'generative_ai' ), '12B.5: Normalizes generative_ai to generativeAi' );
	test_assert_same( 'generativeAi', GSC_Client::normalize_search_scope( 'ai_search' ), '12B.6: Normalizes ai_search to generativeAi' );
	test_assert_same( 'web', GSC_Client::normalize_search_scope( 'unknown' ), '12B.7: Unknown scope defaults safely to web' );

	// Mock client capturing exact request payloads
	$mock_client = new class extends GSC_Client {
		public array $last_body  = [];
		public array $scope_rows = [];

		public function is_configured(): bool {
			return true;
		}

		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$this->last_body = $body;
			$scope           = (string) ( $body['scope'] ?? 'web' );
			return $this->scope_rows[ $scope ] ?? [];
		}
	};

	$mock_client->query_ai_search_analytics(
		[
			'startDate'  => '2026-11-10',
			'endDate'    => '2026-12-07',
			'dimensions' => [ 'page', 'query' ],
		],
		false
	);
	test_assert_same( 'generativeAi', $mock_client->last_body['scope'] ?? '', '12B.8: query_ai_search_analytics sets scope=generativeAi' );
	test_assert_same( [ 'page' ], $mock_client->last_body['dimensions'] ?? [], '12B.9: query_ai_search_analytics strips unsupported query dimension' );

	// Verify real GSC_Client maps HTTP 400 scope error to gsc_scope_unsupported
	$pem = '';
	if ( function_exists( 'openssl_pkey_new' ) && function_exists( 'openssl_pkey_export' ) ) {
		$res = @openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
		if ( false !== $res ) {
			@openssl_pkey_export( $res, $pem );
		} else {
			$tmp_cnf = sys_get_temp_dir() . '/wp_seo_mcp_12b_openssl.cnf';
			@file_put_contents( $tmp_cnf, "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n" );
			$res = @openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $tmp_cnf ] );
			if ( false !== $res ) {
				@openssl_pkey_export( $res, $pem, null, [ 'config' => $tmp_cnf ] );
			}
			@unlink( $tmp_cnf );
		}
	}
	if ( '' === $pem ) {
		$pem = "-----BEGIN PRIVATE KEY-----\nWAVE_12B_TEST_KEY\n-----END PRIVATE KEY-----\n";
	}
	GSC_Store::save_credentials(
		'https://example.com/',
		(string) wp_json_encode(
			[
				'type'         => 'service_account',
				'client_email' => 'ai-agent@my-project.iam.gserviceaccount.com',
				'private_key'  => $pem,
				'token_uri'    => 'https://oauth2.googleapis.com/token',
			]
		)
	);
	$real_client                   = new GSC_Client();
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( [ 'access_token' => 'tok_12b_real' ] ) ],
		[ 'response' => [ 'code' => 400 ], 'body' => (string) wp_json_encode( [ 'error' => [ 'message' => 'Invalid JSON payload received. Unknown name "scope"' ] ] ) ],
	];
	$unsupported_err = $real_client->query_ai_search_analytics( [ 'startDate' => '2026-11-10', 'endDate' => '2026-12-07' ], false );
	test_assert_error_code( 'gsc_scope_unsupported', $unsupported_err, '12B.10: Maps HTTP 400 unknown scope response cleanly to gsc_scope_unsupported' );
	GSC_Store::delete_credentials();

	// =========================================================================
	// 3. GSC_Store Multi-Scope Sync Isolation (web vs generativeAi on same date/URL)
	// =========================================================================
	$bad_dim = $store->sync_date_range( $mock_client, '2026-11-15', '2026-12-07', 'page_query', 500, 0, 'generativeAi' );
	test_assert_error_code( 'mcp_generative_ai_dimension_unsupported', $bad_dim, '12B.11: Rejects page_query sync under generativeAi scope' );

	$mock_client->scope_rows['web'] = [
		[ 'keys' => [ '2026-12-01', 'https://example.com/classes/' ], 'clicks' => 80, 'impressions' => 1000, 'ctr' => 0.08, 'position' => 3.5 ],
		[ 'keys' => [ '2026-12-01', 'https://example.com/ielts-guide/' ], 'clicks' => 40, 'impressions' => 500, 'ctr' => 0.08, 'position' => 5.0 ],
	];
	$mock_client->scope_rows['generativeAi'] = [
		[ 'keys' => [ '2026-12-01', 'https://example.com/classes/' ], 'clicks' => 15, 'impressions' => 250, 'ctr' => 0.06 ],
	];

	$sync_web = $store->sync_date_range( $mock_client, '2026-12-01', '2026-12-07', 'page', 500, 0, 'web' );
	$sync_ai  = $store->sync_date_range( $mock_client, '2026-12-01', '2026-12-07', 'page', 500, 0, 'generativeAi' );

	test_assert_same( 2, (int) ( $sync_web['rows_inserted'] ?? 0 ), '12B.12: Synced 2 web page rows' );
	test_assert_same( 'web', $sync_web['search_scope'] ?? '', '12B.13: Web sync returns search_scope=web' );
	test_assert_same( 1, (int) ( $sync_ai['rows_inserted'] ?? 0 ), '12B.14: Synced 1 generativeAi row without colliding with web row on same date/URL' );
	test_assert_same( 'generativeAi', $sync_ai['search_scope'] ?? '', '12B.15: AI sync returns search_scope=generativeAi' );

	$stored_web = $store->query_metrics( [ 'dimension_type' => 'page', 'search_scope' => 'web', 'start_date' => '2026-12-01', 'end_date' => '2026-12-07' ] );
	$stored_ai  = $store->query_metrics( [ 'dimension_type' => 'page', 'search_scope' => 'generativeAi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-07' ] );
	test_assert_same( 2, count( $stored_web ), '12B.16: query_metrics(web) returns only web rows' );
	test_assert_same( 1, count( $stored_ai ), '12B.17: query_metrics(generativeAi) returns only generativeAi rows' );
	test_assert_same( null, $stored_ai[0]['position'], '12B.18: query_metrics(generativeAi) returns position=null (never fabricates average position)' );

	// =========================================================================
	// 4. Tool_GSC: ai_search_performance & compare_ai_vs_organic
	// =========================================================================
	$gsc_tool = new Tool_GSC( $mock_client, $guard, $store );

	$ai_perf = $gsc_tool->handle(
		[
			'report_type' => 'ai_search_performance',
			'start_date'  => '2026-12-01',
			'end_date'    => '2026-12-07',
		]
	);
	test_assert_same( 'local_gsc_store', $ai_perf['data_source'] ?? '', '12B.19: ai_search_performance reads synced local_gsc_store rows' );
	test_assert_same( 15, (int) ( $ai_perf['totals']['clicks'] ?? 0 ), '12B.20: ai_search_performance totals.clicks = 15' );
	test_assert_same( 250, (int) ( $ai_perf['totals']['impressions'] ?? 0 ), '12B.21: ai_search_performance totals.impressions = 250' );
	test_assert_true( ! array_key_exists( 'position', $ai_perf['rows'][0] ?? [] ), '12B.22: ai_search_performance rows intentionally omit position' );
	test_assert_true( ! empty( $ai_perf['api_limitations_note'] ), '12B.23: Includes transparent api_limitations_note' );
	test_assert_error_code( 'mcp_private_post_forbidden', $gsc_tool->handle( [ 'report_type' => 'ai_search_performance', 'post_id' => 12204 ] ), '12B.24: ai_search_performance blocks private post_id' );

	$cmp = $gsc_tool->handle(
		[
			'report_type' => 'compare_ai_vs_organic',
			'start_date'  => '2026-12-01',
			'end_date'    => '2026-12-07',
		]
	);
	test_assert_same( 120, (int) ( $cmp['totals']['organic']['clicks'] ?? 0 ), '12B.25: Organic total clicks = 120 (80 + 40)' );
	test_assert_same( 15, (int) ( $cmp['totals']['generative_ai']['clicks'] ?? 0 ), '12B.26: Generative AI total clicks = 15' );
	test_assert_same( 14.3, (float) ( $cmp['totals']['ai_impressions_share'] ?? 0.0 ), '12B.27: AI impressions share = 250 / (1500+250) = 14.3%' );
	test_assert_same( 1, (int) ( $cmp['ai_visibility_gaps_count'] ?? 0 ), '12B.28: Identifies 1 AI visibility gap (/ielts-guide/ has 500 organic imp, 0 AI imp)' );
	test_assert_same( 'https://example.com/ielts-guide/', $cmp['ai_visibility_gaps'][0]['url'] ?? '', '12B.29: Flags /ielts-guide/ as top AI visibility gap' );

	// =========================================================================
	// 5. AI Visibility Trends (Rising, Declining, Newly Visible in generativeAi)
	// =========================================================================
	// Seed previous period (Nov 10 - Nov 23) vs current period (Nov 24 - Dec 07) for generativeAi
	$seed_row = static function ( string $date, string $url, int $pid, int $clicks, int $imp, string $scope ) use ( $store ): void {
		$GLOBALS['wpdb']->insert(
			$store->get_table_name(),
			[
				'metric_date'    => $date,
				'dimension_type' => 'page',
				'search_scope'   => $scope,
				'url_hash'       => md5( $url ),
				'page_url'       => $url,
				'post_id'        => $pid,
				'query_hash'     => '',
				'query_text'     => '',
				'clicks'         => $clicks,
				'impressions'    => $imp,
				'ctr'            => $imp > 0 ? round( $clicks / $imp, 6 ) : 0.0,
				'position'       => 'web' === $scope ? 4.0 : 0.0,
				'synced_at'      => '2026-12-08 00:00:00',
			]
		);
	};

	// /classes/: prev 100 imp -> curr 250 imp (already seeded Dec 01) => RISING (+150%)
	$seed_row( '2026-11-15', 'https://example.com/classes/', 12201, 5, 100, 'generativeAi' );
	// /ielts-guide/: prev 200 imp -> curr 80 imp => DECLINING (-60%)
	$seed_row( '2026-11-15', 'https://example.com/ielts-guide/', 12202, 10, 200, 'generativeAi' );
	$seed_row( '2026-11-28', 'https://example.com/ielts-guide/', 12202, 3, 80, 'generativeAi' );
	// /new-ai-page/: prev 0 -> curr 120 imp => NEWLY VISIBLE
	$seed_row( '2026-12-02', 'https://example.com/new-ai-page/', 12203, 8, 120, 'generativeAi' );

	$opp_tool = new Tool_GSC_Opportunities( $mock_client, $logger, $store, $guard, $adapter, null );
	$trends   = $opp_tool->handle(
		[
			'action'     => 'ai_visibility_trends',
			'prev_start' => '2026-11-10',
			'prev_end'   => '2026-11-23',
			'curr_start' => '2026-11-24',
			'curr_end'   => '2026-12-07',
		]
	);
	test_assert_same( 'ai_visibility_trends', $trends['action'] ?? '', '12B.30: ai_visibility_trends succeeds' );
	test_assert_same( 1, count( $trends['rising_pages'] ?? [] ), '12B.31: Detects 1 rising page in AI Search (/classes/)' );
	test_assert_same( 1, count( $trends['declining_pages'] ?? [] ), '12B.32: Detects 1 declining page in AI Search (/ielts-guide/)' );
	test_assert_same( 1, count( $trends['newly_visible_pages'] ?? [] ), '12B.33: Detects 1 newly visible page in AI Search (/new-ai-page/)' );

	// =========================================================================
	// 6. SEO Anomaly Detection (Statistical Drop, Spike, Volume Guard, Noindex & Mutation Correlation)
	// =========================================================================
	// Reset GSC metrics table for clean daily time-series tests
	$GLOBALS['wpdb']->reset();

	// 6a. Baseline 14 days (Nov 21 - Dec 04): ~100 clicks & ~1000 imp/day with realistic small jitter
	$base_clicks = [ 98, 102, 95, 105, 100, 97, 103, 99, 101, 96, 104, 100, 98, 102 ];
	$base_imps   = [ 980, 1020, 960, 1040, 1000, 970, 1030, 990, 1010, 960, 1040, 1000, 980, 1020 ];
	$start_ts    = strtotime( '2026-11-21 UTC' );
	for ( $i = 0; $i < 14; $i++ ) {
		$d = gmdate( 'Y-m-d', $start_ts + ( $i * 86400 ) );
		$seed_row( $d, 'https://example.com/classes/', 12201, $base_clicks[ $i ], $base_imps[ $i ], 'web' );
	}
	// Recent 3 days (Dec 05 - Dec 07): sudden crash to ~20 clicks & ~200 imp/day (-80%)
	foreach ( [ '2026-12-05', '2026-12-06', '2026-12-07' ] as $rd ) {
		$seed_row( $rd, 'https://example.com/classes/', 12201, 20, 200, 'web' );
	}

	// Mark traffic-bearing page 12201 as noindex + record a recent applied SEO mutation
	$adapter->update_robots( 12201, [ 'noindex', 'follow' ] );
	$logger->record( 'update_seo_metadata', 12201, 'seo:title', 'Old Title', 'New Broken Title', Audit_Logger::STATUS_APPLIED );

	$drop_res    = $opp_tool->handle(
		[
			'action'      => 'anomaly_detection',
			'days'        => 14,
			'recent_days' => 3,
			'curr_end'    => '2026-12-07',
		]
	);
	$drop_types  = array_column( (array) ( $drop_res['anomalies'] ?? [] ), 'type' );
	$drop_issues = array_column( (array) ( $drop_res['findings'] ?? [] ), 'issue' );

	test_assert_same( true, $drop_res['available'] ?? false, '12B.34: anomaly_detection runs cleanly on daily GSC store' );
	test_assert_true( in_array( 'traffic_drop_anomaly', $drop_types, true ), '12B.35: Detects statistical traffic_drop_anomaly' );
	test_assert_true( in_array( 'impression_drop_anomaly', $drop_types, true ), '12B.36: Detects statistical impression_drop_anomaly' );
	test_assert_true( (float) ( $drop_res['time_series_stats']['clicks']['z_score'] ?? 0.0 ) <= -2.0, '12B.37: Clicks z-score clearly below -2.0 threshold' );
	test_assert_true( in_array( 'traffic_page_set_noindex', $drop_issues, true ), '12B.38: Detects critical traffic_page_set_noindex on high-traffic page' );
	test_assert_true( count( $drop_res['recent_seo_mutations'] ?? [] ) >= 1, '12B.39: Correlates recent applied SEO mutations from Audit_Logger' );

	// 6b. Sudden traffic SPIKE detection (+150%) on clean indexable page
	$adapter->update_robots( 12201, [ 'index', 'follow' ] );
	$GLOBALS['wpdb']->reset();
	for ( $i = 0; $i < 14; $i++ ) {
		$d = gmdate( 'Y-m-d', $start_ts + ( $i * 86400 ) );
		$seed_row( $d, 'https://example.com/classes/', 12201, $base_clicks[ $i ], $base_imps[ $i ], 'web' );
	}
	foreach ( [ '2026-12-05', '2026-12-06', '2026-12-07' ] as $rd ) {
		$seed_row( $rd, 'https://example.com/classes/', 12201, 250, 2600, 'web' );
	}
	$spike_res   = $opp_tool->handle(
		[
			'action'      => 'anomaly_detection',
			'days'        => 14,
			'recent_days' => 3,
			'curr_end'    => '2026-12-07',
		]
	);
	$spike_types = array_column( (array) ( $spike_res['anomalies'] ?? [] ), 'type' );
	test_assert_true( in_array( 'traffic_spike_anomaly', $spike_types, true ), '12B.40: Detects statistical traffic_spike_anomaly' );
	test_assert_true( in_array( 'impression_spike_anomaly', $spike_types, true ), '12B.41: Detects statistical impression_spike_anomaly' );

	// 6c. Minimum volume guard prevents false alarms on low-traffic sites
	$GLOBALS['wpdb']->reset();
	for ( $i = 0; $i < 14; $i++ ) {
		$d = gmdate( 'Y-m-d', $start_ts + ( $i * 86400 ) );
		$seed_row( $d, 'https://example.com/classes/', 12201, 2, 15, 'web' );
	}
	foreach ( [ '2026-12-05', '2026-12-06', '2026-12-07' ] as $rd ) {
		$seed_row( $rd, 'https://example.com/classes/', 12201, 0, 2, 'web' );
	}
	$tiny_res = $opp_tool->handle(
		[
			'action'          => 'anomaly_detection',
			'days'            => 14,
			'recent_days'     => 3,
			'curr_end'        => '2026-12-07',
			'min_prev_clicks' => 5,
			'min_impressions' => 50,
		]
	);
	test_assert_same( 0, (int) ( $tiny_res['anomalies_count'] ?? -1 ), '12B.42: Minimum volume floor suppresses noisy false anomalies on low-traffic sites' );
}
