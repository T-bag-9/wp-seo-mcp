<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Performance\Perf_Runtime_Tweaks;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Performance_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	require_once __DIR__ . '/bootstrap.php';
}

function run_v530_wave3a_perf_mutations_and_jobs_tests(): void {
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

	// =========================================================================
	// 1. Zero Frontend Boot When Disabled or Kill-Switch Active
	// =========================================================================
	update_option( WP_SEO_MCP_OPTION_KEY, [ 'enabled' => true, 'enable_performance_module' => false, 'execution_mode' => 'live_safe' ] );
	update_option( Perf_Runtime_Tweaks::OPTION_KEY, [ 'disable_emojis' => true, 'speculation_rules_enabled' => true, 'kill_switch' => false ] );
	$GLOBALS['wp_test_actions'] = [];
	$tweaks_rt = new Perf_Runtime_Tweaks();
	$tweaks_rt->register();
	test_assert_true( empty( $GLOBALS['wp_test_actions']['init'] ) && empty( $GLOBALS['wp_test_actions']['wp_footer'] ), 'W3A.1: Zero hooks registered when enable_performance_module=false' );

	update_option( WP_SEO_MCP_OPTION_KEY, [ 'enabled' => true, 'enable_performance_module' => true, 'execution_mode' => 'live_safe' ] );
	Perf_Runtime_Tweaks::activate_kill_switch();
	$GLOBALS['wp_test_actions'] = [];
	$tweaks_rt->register();
	test_assert_true( empty( $GLOBALS['wp_test_actions']['init'] ) && empty( $GLOBALS['wp_test_actions']['wp_footer'] ), 'W3A.2: Zero hooks registered when kill_switch=true' );

	Perf_Runtime_Tweaks::deactivate_kill_switch();
	$GLOBALS['wp_test_actions'] = [];
	$tweaks_rt->register();
	test_assert_true( ! empty( $GLOBALS['wp_test_actions']['init'] ) && ! empty( $GLOBALS['wp_test_actions']['wp_footer'] ), 'W3A.3: Registers enabled hooks when module=true and kill_switch=false' );

	// =========================================================================
	// 2. Speculation Rules Payload & Strict Exclusions
	// =========================================================================
	$spec_payload = Perf_Runtime_Tweaks::build_speculation_rules_payload(
		[
			'speculation_mode'           => 'prefetch',
			'speculation_eagerness'      => 'moderate',
			'speculation_extra_excludes' => [ '/custom-checkout/' ],
		]
	);
	$not_hrefs = $spec_payload['prefetch'][0]['where']['and'][1]['not']['href_matches'] ?? [];
	test_assert_true( in_array( '/cart*', $not_hrefs, true ), 'W3A.4: Speculation rules exclude /cart*' );
	test_assert_true( in_array( '/checkout*', $not_hrefs, true ), 'W3A.5: Speculation rules exclude /checkout*' );
	test_assert_true( in_array( '/my-account*', $not_hrefs, true ), 'W3A.6: Speculation rules exclude /my-account*' );
	test_assert_true( in_array( '/*?*add-to-cart=*', $not_hrefs, true ), 'W3A.7: Speculation rules exclude ?add-to-cart=' );
	test_assert_true( in_array( '/wp-admin/*', $not_hrefs, true ), 'W3A.8: Speculation rules exclude /wp-admin/*' );
	test_assert_true( in_array( '/custom-checkout/', $not_hrefs, true ), 'W3A.9: Speculation rules include custom excludes' );

	// =========================================================================
	// 3. Performance_Mutation_Handler via Audit_Logger (Apply, Verify, Rollback Conflict)
	// =========================================================================
	$old_state = wp_json_encode( Perf_Runtime_Tweaks::get_tweaks() );
	$new_state = wp_json_encode( array_merge( Perf_Runtime_Tweaks::get_tweaks(), [ 'disable_oembed_discovery' => true ] ) );
	$exec      = $logger->execute_live_mutation( 'manage_performance_optimizations', 0, 'perf:tweak', (string) $old_state, (string) $new_state );
	test_assert_true( ! is_wp_error( $exec ) && (int) ( $exec['log_id'] ?? 0 ) > 0, 'W3A.10: Performance_Mutation_Handler applies perf:tweak via Mutation_Bus' );
	test_assert_same( 'verified', $exec['verification']['status'] ?? '', 'W3A.11: Read-after-write verification returns verified' );
	test_assert_same( true, Perf_Runtime_Tweaks::get_tweaks()['disable_oembed_discovery'] ?? false, 'W3A.12: Live option updated' );

	// Simulate manual drift -> rollback conflict unless force=true.
	update_option( Perf_Runtime_Tweaks::OPTION_KEY, array_merge( Perf_Runtime_Tweaks::get_tweaks(), [ 'disable_oembed_discovery' => false ] ), false );
	$rb_conflict = $logger->rollback( (int) $exec['log_id'], false );
	test_assert_error_code( 'mcp_rollback_conflict', $rb_conflict, 'W3A.13: Rollback detects manual drift with mcp_rollback_conflict' );
	$rb_forced = $logger->rollback( (int) $exec['log_id'], true );
	test_assert_true( true === $rb_forced, 'W3A.14: Forced rollback restores logged old_value' );

	// =========================================================================
	// 4. Tool_Performance_Manager: Preflight, Staging vs Live, Smoke Probe & Kill-Switch
	// =========================================================================
	$perf_mgr = new Tool_Performance_Manager( $guard, $logger );
	if ( ! defined( 'WP_ROCKET_VERSION' ) ) {
		define( 'WP_ROCKET_VERSION', '3.16.0' );
	}
	update_option( 'wp_rocket_settings', [ 'emoji' => 1 ] );
	$preview = $perf_mgr->handle( [ 'action' => 'preview_tweaks', 'tweaks' => [ 'disable_emojis' => true ] ] );
	test_assert_same( false, $preview['preflight_conflicts']['safe_to_apply'] ?? true, 'W3A.15: preview_tweaks detects WP Rocket emoji conflict' );

	// RISK_HIGH tweak stages even in live_safe mode.
	$staged = $perf_mgr->handle( [ 'action' => 'apply_tweaks', 'tweaks' => [ 'wc_disable_cart_fragments_non_shop' => true ] ] );
	test_assert_same( 'staged_for_approval', $staged['status'] ?? '', 'W3A.16: RISK_HIGH wc_disable_cart_fragments_non_shop stages for approval' );
	test_assert_same( 'high', $staged['risk_level'] ?? '', 'W3A.17: Marks risk_level=high' );

	// RISK_LOW tweak in live_safe: 5xx smoke probe triggers auto-rollback!
	Webhook_Dispatcher::set_dns_resolver( static fn( string $host ): array => [ '93.184.216.34' ] );
	try {
		update_option( Perf_Runtime_Tweaks::OPTION_KEY, Perf_Runtime_Tweaks::get_default_tweaks(), false );
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 500 ],
			'headers'  => [],
			'body'     => 'Internal Server Error',
		];
		$res_500 = $perf_mgr->handle( [ 'action' => 'apply_tweaks', 'tweaks' => [ 'disable_emojis' => true ] ] );
		test_assert_same( true, $res_500['auto_rolled_back'] ?? false, 'W3A.18: HTTP 500 smoke probe triggers automatic rollback' );
		test_assert_same( 'http_5xx_rolled_back', $res_500['smoke_probe_state'] ?? '', 'W3A.19: Reports http_5xx_rolled_back state' );
		test_assert_same( false, Perf_Runtime_Tweaks::get_tweaks()['disable_emojis'] ?? true, 'W3A.20: disable_emojis reverted after 500 auto-rollback' );

		// Loopback blocked does NOT false-rollback!
		$GLOBALS['wp_test_http_queue'][] = new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out' );
		$res_loop = $perf_mgr->handle( [ 'action' => 'apply_tweaks', 'tweaks' => [ 'disable_emojis' => true ] ] );
		test_assert_same( false, $res_loop['auto_rolled_back'] ?? true, 'W3A.21: Loopback blocked does NOT false-rollback' );
		test_assert_same( 'unverified_loopback_blocked', $res_loop['smoke_probe_state'] ?? '', 'W3A.22: Reports unverified_loopback_blocked' );
		test_assert_same( true, Perf_Runtime_Tweaks::get_tweaks()['disable_emojis'] ?? false, 'W3A.23: disable_emojis remains active on loopback_blocked' );

		// WAF challenged does NOT false-rollback!
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 403 ],
			'headers'  => [ 'cf-mitigated' => 'challenge' ],
			'body'     => 'Just a moment...',
		];
		$res_waf = $perf_mgr->handle( [ 'action' => 'apply_tweaks', 'tweaks' => [ 'disable_dashicons_guests' => true ] ] );
		test_assert_same( false, $res_waf['auto_rolled_back'] ?? true, 'W3A.24: WAF challenge does NOT false-rollback' );
		test_assert_same( 'waf_challenged', $res_waf['smoke_probe_state'] ?? '', 'W3A.25: Reports waf_challenged' );
	} finally {
		Webhook_Dispatcher::set_dns_resolver( null );
	}

	// Kill-switch toggle
	$ks_on = $perf_mgr->handle( [ 'action' => 'activate_kill_switch' ] );
	test_assert_same( true, $ks_on['safe_mode_active'] ?? false, 'W3A.26: activate_kill_switch enables safe_mode_active' );
	$ks_off = $perf_mgr->handle( [ 'action' => 'deactivate_kill_switch' ] );
	test_assert_same( false, $ks_off['safe_mode_active'] ?? true, 'W3A.27: deactivate_kill_switch clears safe_mode_active' );

	// =========================================================================
	// 5. Bulk_Job_Runner: bulk_db_cleanup & bulk_broken_links
	// =========================================================================
	$job_runner = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth );

	$GLOBALS['wp_test_options']['_transient_timeout_old1'] = (string) ( time() - 3600 );
	$GLOBALS['wp_test_posts'][9701] = new WP_Post( [ 'ID' => 9701, 'post_type' => 'revision', 'post_status' => 'inherit' ] );
	$GLOBALS['wp_test_post_meta'][999701]['_orphan'] = '1';
	$GLOBALS['wpdb']->tables['wp_woocommerce_sessions'] = [ [ 'session_id' => 1, 'session_expiry' => time() - 3600 ] ];

	$db_dry = $job_runner->create_job(
		Bulk_Job_Runner::JOB_BULK_DB_CLEANUP,
		[
			[ 'target' => 'expired_transients', 'batch_limit' => 50 ],
			[ 'target' => 'post_revisions', 'batch_limit' => 50 ],
		],
		true
	);
	test_assert_same( 'dry_run', $db_dry['results'][0]['outcome'] ?? '', 'W3A.28: bulk_db_cleanup dry_run simulates without deleting' );
	test_assert_same( false, $db_dry['results'][0]['reversible'] ?? true, 'W3A.29: bulk_db_cleanup explicitly marks reversible=false' );
	test_assert_true( isset( $GLOBALS['wp_test_options']['_transient_timeout_old1'] ), 'W3A.30: dry_run preserves expired transient' );

	$db_live = $job_runner->create_job(
		Bulk_Job_Runner::JOB_BULK_DB_CLEANUP,
		[
			[ 'target' => 'expired_transients', 'batch_limit' => 50 ],
			[ 'target' => 'wc_expired_sessions', 'batch_limit' => 50 ],
			[ 'target' => 'post_revisions', 'batch_limit' => 50 ],
			[ 'target' => 'orphaned_postmeta', 'batch_limit' => 50 ],
		],
		false
	);
	$db_live_step = $job_runner->run_step( (string) ( $db_live['batch_id'] ?? '' ), 5 );
	test_assert_same( 'completed', $db_live_step['status'] ?? '', 'W3A.31: bulk_db_cleanup live completes' );
	test_assert_true( ! isset( $GLOBALS['wp_test_options']['_transient_timeout_old1'] ), 'W3A.32: Live cleanup deletes expired transients' );
	test_assert_true( ! isset( $GLOBALS['wp_test_posts'][9701] ), 'W3A.33: Live cleanup deletes post revisions' );

	// bulk_broken_links works even in read_only mode!
	update_option( WP_SEO_MCP_OPTION_KEY, [ 'enabled' => true, 'execution_mode' => 'read_only' ] );
	$GLOBALS['wp_test_posts'][9702] = new WP_Post(
		[
			'ID'           => 9702,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Link Scan Post',
			'post_content' => '<a href="https://example.com/ok">OK</a> <a href="https://example.com/gone">404</a> <a href="https://example.com/waf">WAF</a>',
		]
	);

	Webhook_Dispatcher::set_dns_resolver( static fn( string $host ): array => [ '93.184.216.34' ] );
	try {
		$GLOBALS['wp_test_http_queue'][] = [ 'response' => [ 'code' => 200 ], 'headers' => [], 'body' => 'OK' ];
		$GLOBALS['wp_test_http_queue'][] = [ 'response' => [ 'code' => 404 ], 'headers' => [], 'body' => 'Not Found' ];
		$GLOBALS['wp_test_http_queue'][] = [ 'response' => [ 'code' => 403 ], 'headers' => [ 'cf-mitigated' => 'challenge' ], 'body' => 'Just a moment' ];

		$bl_job  = $job_runner->create_job( Bulk_Job_Runner::JOB_BULK_BROKEN_LINKS, [ [ 'post_id' => 9702, 'max_urls' => 5 ] ], false );
		test_assert_true( ! is_wp_error( $bl_job ), 'W3A.34: bulk_broken_links create_job succeeds even in read_only mode' );
		$bl_step = $job_runner->run_step( (string) ( $bl_job['batch_id'] ?? '' ), 5 );
		test_assert_same( 'completed', $bl_step['status'] ?? '', 'W3A.35: bulk_broken_links run_step completes in read_only mode' );
		$bl_res = $bl_step['step_results'][0] ?? [];
		test_assert_same( 1, (int) ( $bl_res['ok_count'] ?? 0 ), 'W3A.36: Counts 1 OK link' );
		test_assert_same( 1, count( $bl_res['definite_broken'] ?? [] ), 'W3A.37: Detects 1 definite_broken (404) link' );
		test_assert_same( 1, count( $bl_res['waf_challenged'] ?? [] ), 'W3A.38: Classifies 1 waf_challenged link' );
	} finally {
		Webhook_Dispatcher::set_dns_resolver( null );
	}

	// =========================================================================
	// 6. Registry Profile & uninstall.php Cleanup
	// =========================================================================
	test_assert_true( Tool_Registry::is_tool_in_profile( 'manage_performance_optimizations', 'performance' ), 'W3A.39: performance profile includes manage_performance_optimizations' );
	test_assert_true( ! Tool_Registry::is_tool_in_profile( 'manage_performance_optimizations', 'seo_core' ), 'W3A.40: seo_core profile excludes manage_performance_optimizations' );
	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_perf_tweaks' ), 'W3A.41: uninstall.php deletes wp_seo_mcp_perf_tweaks' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v530_wave3a_perf_mutations_and_jobs_tests();
	printf(
		"v5.3.0 Wave 3A Perf Mutations & Jobs -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
