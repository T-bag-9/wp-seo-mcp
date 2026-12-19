<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Integrations\Snapshot_Store;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\Performance\Cloudflare_BYOK_Client;
use WP_SEO_MCP\Performance\Perf_Cache_Bridge;
use WP_SEO_MCP\Performance\Perf_Watchdog_Correlator;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_CWV;
use WP_SEO_MCP\Tools\Tool_Performance_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	require_once __DIR__ . '/bootstrap.php';
}

function run_v540_wave4b_watchdog_crux_cf_tests(): void {
	wp_seo_mcp_test_reset();
	\WP_SEO_MCP\activate_plugin();

	// Ensure CLI test runner has sodium polyfill if host PHP lacks libsodium/OpenSSL.
	if ( ! function_exists( 'sodium_crypto_secretbox' ) && ! function_exists( 'openssl_encrypt' ) ) {
		if ( ! defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
			define( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES', 24 );
		}
		eval( '
			function sodium_crypto_secretbox( string $msg, string $nonce, string $key ): string {
				$pad = "";
				for ( $i = 0; strlen( $pad ) < strlen( $msg ); $i++ ) {
					$pad .= hash( "sha256", $key . $nonce . $i, true );
				}
				$ct  = $msg ^ substr( $pad, 0, strlen( $msg ) );
				$mac = hash_hmac( "sha256", $nonce . $ct, $key, true );
				return $mac . $ct;
			}
			function sodium_crypto_secretbox_open( string $box, string $nonce, string $key ) {
				if ( strlen( $box ) < 32 ) { return false; }
				$mac = substr( $box, 0, 32 );
				$ct  = substr( $box, 32 );
				if ( ! hash_equals( $mac, hash_hmac( "sha256", $nonce . $ct, $key, true ) ) ) { return false; }
				$pad = "";
				for ( $i = 0; strlen( $pad ) < strlen( $ct ); $i++ ) {
					$pad .= hash( "sha256", $key . $nonce . $i, true );
				}
				return $ct ^ substr( $pad, 0, strlen( $ct ) );
			}
		' );
	}

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );
	update_option( WP_SEO_MCP_OPTION_KEY, [ 'enabled' => true, 'enable_performance_module' => true, 'execution_mode' => 'live_safe' ] );

	$adapter  = new Native_Adapter();
	$auth     = new Auth();
	$guard    = new Guard( $auth, $adapter );
	$logger   = new Audit_Logger( $adapter, $auth );
	$snaps    = new Snapshot_Store();
	$gsc      = new GSC_Store();
	$webhooks = new Webhook_Dispatcher();

	// =========================================================================
	// 1. Version 5.4.0, readme.txt & uninstall.php Sync
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '5.4.0', '>=' ), 'W4B.1: WP_SEO_MCP_VERSION is >= 5.4.0' );
	$readme = (string) file_get_contents( WP_SEO_MCP_DIR . 'readme.txt' );
	test_assert_true( (bool) preg_match( '/Stable tag:\s*5\.\d+\.\d+/', $readme ), 'W4B.2: readme.txt Stable tag is 5.x' );
	$uninstall = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall, 'wp_seo_mcp_byok_cloudflare' ), 'W4B.3: uninstall.php deletes wp_seo_mcp_byok_cloudflare' );

	// =========================================================================
	// 2. Direct CrUX API in Tool_CWV
	// =========================================================================
	Tool_CWV::delete_api_key();
	$tool_cwv = new Tool_CWV( $guard, $snaps );
	$no_key   = $tool_cwv->handle( [ 'action' => 'get_crux_field_data', 'url' => 'https://example.com/' ] );
	test_assert_error_code( 'crux_api_key_required', $no_key, 'W4B.4: get_crux_field_data requires API key' );

	Tool_CWV::save_api_key( 'AIzaSyCrUXTestKey12345' );
	$GLOBALS['wp_test_http_calls']   = [];
	$GLOBALS['wp_test_http_queue'][] = [ 'response' => [ 'code' => 404 ], 'body' => '{}' ];
	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => (string) wp_json_encode(
			[
				'record' => [
					'metrics' => [
						'largest_contentful_paint'       => [ 'percentiles' => [ 'p75' => 2350 ] ],
						'interaction_to_next_paint'      => [ 'percentiles' => [ 'p75' => 180 ] ],
						'cumulative_layout_shift'        => [ 'percentiles' => [ 'p75' => '0.07' ] ],
						'experimental_time_to_first_byte' => [ 'percentiles' => [ 'p75' => 420 ] ],
						'first_contentful_paint'         => [ 'percentiles' => [ 'p75' => 1100 ] ],
					],
				],
			]
		),
	];
	$crux = $tool_cwv->handle( [ 'action' => 'get_crux_field_data', 'url' => 'https://example.com/', 'strategy' => 'mobile', 'force_refresh' => true ] );
	test_assert_true( ! is_wp_error( $crux ), 'W4B.5: get_crux_field_data succeeds with origin fallback on 404' );
	test_assert_same( 'origin', $crux['field_scope'] ?? '', 'W4B.6: Falls back to origin scope on URL 404' );
	test_assert_same( 'crux_field_28d_p75', $crux['data_source'] ?? '', 'W4B.7: Labels data_source=crux_field_28d_p75' );
	test_assert_same( 2350.0, (float) ( $crux['field_metrics']['lcp_ms'] ?? 0.0 ), 'W4B.8: Parses p75 LCP metric' );
	test_assert_same( 180.0, (float) ( $crux['field_metrics']['inp_ms'] ?? 0.0 ), 'W4B.9: Parses p75 INP metric' );
	$last_call = end( $GLOBALS['wp_test_http_calls'] );
	test_assert_true( is_array( $last_call ) && (int) ( $last_call['args']['timeout'] ?? 99 ) <= 5, 'W4B.10: Enforces <= 5s timeout on CrUX request' );
	Tool_CWV::delete_api_key();

	// =========================================================================
	// 3. Perf_Watchdog_Correlator ("What Changed?" Timeline & Dual Watchdog)
	// =========================================================================
	$mut_ts   = gmdate( 'Y-m-d H:i:s', time() - 7200 );
	$prev_ts  = gmdate( 'Y-m-d H:i:s', time() - 10800 );
	$curr_ts  = gmdate( 'Y-m-d H:i:s', time() - 1800 );
	$logger->record( 'manage_performance_optimizations', 0, 'perf:tweak', '{}', '{"disable_emojis":true}', Audit_Logger::STATUS_APPLIED );
	// Ensure mutation timestamp sits inside the 72h window before current snapshot.
	if ( ! empty( $GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] ) ) {
		foreach ( $GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] as &$lr ) {
			$lr['created_at'] = $mut_ts;
			$lr['applied_at'] = $mut_ts;
		}
		unset( $lr );
	}
	$snaps->save( Snapshot_Store::TYPE_PERF_HEALTH, 'site_perf_summary', [ 'ttfb_probe' => [ 'ttfb_ms' => 200 ], 'database_bloat' => [ 'autoload' => [ 'total_kb' => 300 ] ] ], 0, $prev_ts );
	$snaps->save( Snapshot_Store::TYPE_PERF_HEALTH, 'site_perf_summary', [ 'ttfb_probe' => [ 'ttfb_ms' => 650 ], 'database_bloat' => [ 'autoload' => [ 'total_kb' => 620 ] ] ], 0, $curr_ts );

	$correlator = new Perf_Watchdog_Correlator( $logger, $snaps, $gsc, $webhooks );
	$tl         = $correlator->correlate_changes( [ 'days' => 14, 'limit' => 20 ] );
	test_assert_true( ( $tl['timeline_count'] ?? 0 ) >= 2, 'W4B.11: correlate_changes fuses mutations and snapshots into timeline' );
	test_assert_true( ! empty( $tl['probable_change_triggers'] ), 'W4B.12: Flags probable_change_triggers when regression follows mutation' );

	// Regression: match real Tool_CWV canonical MD5 snapshot key format.
	$GLOBALS['wp_test_posts'][9955] = new WP_Post( [ 'ID' => 9955, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'CWV Key Post', 'post_name' => 'cwv-key-post' ] );
	$cwv_key = md5( Path_Normalizer::normalize_url( (string) get_permalink( 9955 ) ) . '|mobile' );
	$snaps->save( Snapshot_Store::TYPE_CWV_MOBILE, $cwv_key, [ 'lab_metrics' => [ 'lcp_ms' => 2400 ] ], 9955, gmdate( 'Y-m-d H:i:s', time() - 600 ) );
	$tl_cwv = $correlator->correlate_changes( [ 'days' => 14, 'post_id' => 9955 ] );
	$has_cwv_snap = false;
	foreach ( (array) ( $tl_cwv['timeline'] ?? [] ) as $ev ) {
		if ( 'snapshot' === ( $ev['type'] ?? '' ) && Snapshot_Store::TYPE_CWV_MOBILE === ( $ev['snapshot_type'] ?? '' ) ) {
			$has_cwv_snap = true;
			break;
		}
	}
	test_assert_true( $has_cwv_snap, 'W4B.12b: correlate_changes resolves canonical Tool_CWV MD5 snapshot key' );

	test_assert_true( in_array( 'perf.regression_detected', Webhook_Dispatcher::ALLOWED_EVENTS, true ), 'W4B.13: Webhook_Dispatcher allows perf.regression_detected' );
	$wd = $correlator->run_dual_watchdog( [ 'dispatch_webhook' => true ] );
	test_assert_same( true, $wd['perf_regressed'] ?? false, 'W4B.14: run_dual_watchdog detects perf regression' );
	test_assert_true( is_array( $wd['webhook_dispatch'] ?? null ), 'W4B.15: run_dual_watchdog invokes webhook dispatcher when dispatch_webhook=true' );

	// =========================================================================
	// 4. Cloudflare_BYOK_Client & Perf_Cache_Bridge Integration
	// =========================================================================
	$raw_cf_tok = 'cf_super_secret_token_987654321';
	$saved_cf   = Cloudflare_BYOK_Client::save_credentials( $raw_cf_tok, '1234567890abcdef12345678', true );
	test_assert_true( ! is_wp_error( $saved_cf ) && true === ( $saved_cf['configured'] ?? false ), 'W4B.16: Cloudflare_BYOK_Client saves encrypted credentials via Secret_Vault' );
	$status_json = (string) wp_json_encode( Cloudflare_BYOK_Client::get_status() );
	test_assert_true( false === strpos( $status_json, $raw_cf_tok ), 'W4B.17: Cloudflare status NEVER leaks raw API token' );

	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => (string) wp_json_encode( [ 'success' => true, 'result' => [ [ 'id' => 'brotli', 'value' => 'on' ], [ 'id' => 'http3', 'value' => 'on' ] ] ] ),
	];
	$cf_client = new Cloudflare_BYOK_Client();
	$z_status  = $cf_client->get_zone_cache_status();
	test_assert_true( ! is_wp_error( $z_status ) && 'on' === ( $z_status['settings']['brotli'] ?? '' ), 'W4B.18: Reads Cloudflare zone cache status' );

	$GLOBALS['wp_test_http_queue'][] = [ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( [ 'success' => true ] ) ];
	$perf_mgr = new Tool_Performance_Manager( $guard, $logger );
	$cf_purge = $perf_mgr->handle( [ 'action' => 'cloudflare_purge', 'urls' => [ 'https://example.com/' ] ] );
	test_assert_true( ! is_wp_error( $cf_purge ) && true === ( $cf_purge['ok'] ?? false ), 'W4B.19: manage_performance_optimizations(cloudflare_purge) purges URLs' );

	$GLOBALS['wp_test_http_calls']   = [];
	$GLOBALS['wp_test_http_queue'][] = [ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( [ 'success' => true ] ) ];
	Perf_Cache_Bridge::purge_site_cache();
	test_assert_true( ! empty( $GLOBALS['wp_test_http_calls'] ), 'W4B.20: Perf_Cache_Bridge::purge_site_cache() invokes Cloudflare purge_everything when enabled' );
	Cloudflare_BYOK_Client::delete_credentials();

	// =========================================================================
	// 5. Dual SEO + Performance Executive White-Label Report
	// =========================================================================
	$indexer = new Content_Indexer( $guard, $adapter );
	$rep_gen = new Report_Generator( $guard, $adapter, $logger, new Null_Redirect_Adapter(), $indexer, new Internal_Link_Engine( $indexer ), $gsc );

	$rep_json = $rep_gen->generate( 'seo_performance_executive', 'json', [ 'days' => 30 ] );
	$rep_html = $rep_gen->generate( 'seo_performance_executive', 'html', [ 'days' => 30 ] );
	$rep_csv  = $rep_gen->generate( 'seo_performance_executive', 'csv', [ 'days' => 30 ] );
	test_assert_true( ! is_wp_error( $rep_json ) && isset( $rep_json['data']['seo_executive'], $rep_json['data']['server_environment'], $rep_json['data']['changes_timeline'] ), 'W4B.21: seo_performance_executive JSON combines SEO + Perf data' );
	test_assert_true( ! is_wp_error( $rep_html ) && false !== strpos( (string) ( $rep_html['html'] ?? '' ), 'SEO + Performance Executive' ), 'W4B.22: seo_performance_executive HTML renders branded report' );
	test_assert_true( ! is_wp_error( $rep_csv ) && false !== strpos( (string) ( $rep_csv['csv'] ?? '' ), 'autoload_kb' ), 'W4B.23: seo_performance_executive CSV contains performance metrics' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v540_wave4b_watchdog_crux_cf_tests();
	printf(
		"v5.4.0 Wave 4B Watchdog, CrUX & CF -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
