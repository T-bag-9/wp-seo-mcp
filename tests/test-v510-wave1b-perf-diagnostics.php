<?php
declare(strict_types=1);

use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\Integrations\Snapshot_Store;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Performance\Perf_Cache_Bridge;
use WP_SEO_MCP\Performance\Perf_Server_Auditor;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Performance_Health;

if ( ! defined( 'ABSPATH' ) ) {
	require_once __DIR__ . '/bootstrap.php';
}

function run_v510_wave1b_perf_diagnostics_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Version, Opt-In Setting & Zero Frontend Boot Contract
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '5.1.0', '>=' ), 'W1B.1: WP_SEO_MCP_VERSION is >= 5.1.0' );
	$defaults = \WP_SEO_MCP\get_default_settings();
	test_assert_same( false, $defaults['enable_performance_module'] ?? true, 'W1B.2: enable_performance_module defaults to false' );

	$has_perf_hook = static fn(): bool => false !== has_action( 'wp_seo_mcp_mutation_applied', [ Perf_Cache_Bridge::class, 'on_mutation_applied' ] );

	Perf_Cache_Bridge::reset_debounced_state();
	$rt_off = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true(
		! $has_perf_hook(),
		'W1B.3: Debounced cache purge hooks are NOT registered when enable_performance_module=false'
	);
	test_assert_true(
		$rt_off['registry']->has( 'audit_performance_health' ),
		'W1B.4: audit_performance_health tool is registered in Tool_Registry'
	);

	// Opt-in enabled registers debounced hooks.
	update_option( WP_SEO_MCP_OPTION_KEY, [ 'enabled' => true, 'enable_performance_module' => true ] );
	Perf_Cache_Bridge::reset_debounced_state();
	$rt_on = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true(
		$has_perf_hook(),
		'W1B.5: Debounced cache purge hooks ARE registered when enable_performance_module=true'
	);

	// =========================================================================
	// 2. Tool_Registry 'performance' Profile
	// =========================================================================
	test_assert_true(
		in_array( 'performance', Tool_Registry::ALLOWED_PROFILES, true ),
		'W1B.6: Tool_Registry::ALLOWED_PROFILES includes performance'
	);
	test_assert_true( Tool_Registry::is_tool_in_profile( 'audit_performance_health', 'performance' ), 'W1B.7: performance profile permits audit_performance_health' );
	test_assert_true( Tool_Registry::is_tool_in_profile( 'audit_core_web_vitals', 'performance' ), 'W1B.8: performance profile permits audit_core_web_vitals' );
	test_assert_true( Tool_Registry::is_tool_in_profile( 'audit_elementor_page_weight', 'performance' ), 'W1B.9: performance profile permits audit_elementor_page_weight' );
	test_assert_true( ! Tool_Registry::is_tool_in_profile( 'update_seo_metadata', 'performance' ), 'W1B.10: performance profile is read-only (excludes update_seo_metadata)' );
	test_assert_true( Tool_Registry::is_tool_in_profile( 'audit_performance_health', 'audit_only' ), 'W1B.11: audit_only profile includes audit_performance_health' );
	test_assert_true( Tool_Registry::is_tool_in_profile( 'audit_performance_health', 'ecommerce' ), 'W1B.12: ecommerce profile includes audit_performance_health' );

	// =========================================================================
	// 3. Perf_Server_Auditor: Environment, Autoload Thresholds, Bloat & Queues
	// =========================================================================
	$auditor = new Perf_Server_Auditor();
	$env     = $auditor->audit_environment();
	test_assert_same( PHP_VERSION, $env['php']['version'] ?? '', 'W1B.13: audit_environment reports PHP_VERSION' );
	test_assert_true( isset( $env['opcache']['enabled'], $env['object_cache']['active'] ), 'W1B.14: audit_environment includes opcache and object_cache keys' );

	// Autoload threshold: warning (600KB) -> critical (1.2MB) + owner attribution.
	$GLOBALS['wp_test_options']['woocommerce_big_cache'] = str_repeat( 'a', 600000 );
	$GLOBALS['wp_test_options']['_transient_timeout_old1'] = (string) ( time() - 3600 );
	$GLOBALS['wp_test_options']['_transient_timeout_old2'] = (string) ( time() - 7200 );
	$GLOBALS['wp_test_posts'][9601] = new WP_Post( [ 'ID' => 9601, 'post_type' => 'revision', 'post_status' => 'inherit' ] );
	$GLOBALS['wp_test_posts'][9602] = new WP_Post( [ 'ID' => 9602, 'post_type' => 'post', 'post_status' => 'trash' ] );
	$GLOBALS['wp_test_post_meta'][99999]['_orphan_key'] = 'orphan'; // post 99999 does not exist.

	$db_warn = $auditor->audit_database_health( 10 );
	test_assert_same( 'warning', $db_warn['autoload']['status'] ?? '', 'W1B.15: Autoload 600KB triggers warning status' );
	test_assert_same( 'woocommerce', $db_warn['autoload']['top_options'][0]['owner'] ?? '', 'W1B.16: Attributes woocommerce_ option to woocommerce' );
	test_assert_true( (int) ( $db_warn['bloat_counters']['expired_transients'] ?? 0 ) >= 2, 'W1B.17: Counts expired transients' );
	test_assert_same( 1, (int) ( $db_warn['bloat_counters']['post_revisions'] ?? 0 ), 'W1B.18: Counts post revisions' );
	test_assert_same( 1, (int) ( $db_warn['bloat_counters']['trashed_posts'] ?? 0 ), 'W1B.19: Counts trashed posts' );
	test_assert_same( 1, (int) ( $db_warn['bloat_counters']['orphaned_postmeta'] ?? 0 ), 'W1B.20: Counts orphaned postmeta' );
	test_assert_same( false, $db_warn['tables']['available'] ?? true, 'W1B.21: Gracefully marks tables.available=false when information_schema is unavailable' );

	$GLOBALS['wp_test_options']['elementor_heavy_data'] = str_repeat( 'b', 600000 );
	$GLOBALS['wpdb']->tables['__information_schema_tables'] = [
		[ 'table_name' => 'wp_options', 'data_length' => 1500000, 'index_length' => 100000, 'total_bytes' => 1600000, 'table_rows' => 500 ],
	];
	$db_crit = $auditor->audit_database_health( 5 );
	test_assert_same( 'critical', $db_crit['autoload']['status'] ?? '', 'W1B.22: Autoload >1MB triggers critical status' );
	test_assert_same( true, $db_crit['tables']['available'] ?? false, 'W1B.23: Returns largest tables when information_schema is available' );

	// WP-Cron overdue & Action Scheduler backlog/failed/stuck.
	$GLOBALS['wp_test_options']['cron'] = [
		time() - 900 => [ 'wp_scheduled_delete' => [ 'abc' => [ 'schedule' => 'daily', 'args' => [] ] ] ],
		time() + 900 => [ 'future_hook' => [ 'def' => [ 'schedule' => 'hourly', 'args' => [] ] ] ],
	];
	$GLOBALS['wpdb']->tables['wp_actionscheduler_actions'] = array_merge(
		array_fill( 0, 25, [ 'status' => 'failed', 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s' ) ] ),
		[ [ 'status' => 'in-progress', 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - 7200 ) ] ]
	);
	$GLOBALS['wpdb']->tables['wp_actionscheduler_logs'] = [ [ 'log_id' => 1 ], [ 'log_id' => 2 ] ];

	$cron_res = $auditor->audit_cron_and_queues();
	test_assert_same( 2, (int) ( $cron_res['wp_cron']['total_events'] ?? 0 ), 'W1B.24: Counts total WP-Cron events' );
	test_assert_same( 1, (int) ( $cron_res['wp_cron']['overdue_events'] ?? 0 ), 'W1B.25: Detects overdue WP-Cron events' );
	test_assert_same( true, $cron_res['action_scheduler']['installed'] ?? false, 'W1B.26: Detects Action Scheduler table' );
	test_assert_same( 25, (int) ( $cron_res['action_scheduler']['failed'] ?? 0 ), 'W1B.27: Reports Action Scheduler failed count' );
	test_assert_same( 1, (int) ( $cron_res['action_scheduler']['stuck_in_progress'] ?? 0 ), 'W1B.28: Detects stuck in-progress Action Scheduler job (>1h)' );

	// =========================================================================
	// 4. Perf_Cache_Bridge: Conflict, Config Advisor, TTFB, WooCommerce & Debounce
	// =========================================================================
	if ( ! defined( 'LSCWP_V' ) ) {
		define( 'LSCWP_V', '6.5.0' );
	}
	if ( ! defined( 'WP_ROCKET_VERSION' ) ) {
		define( 'WP_ROCKET_VERSION', '3.16.0' );
	}
	if ( ! class_exists( 'WooCommerce', false ) ) {
		eval( 'class WooCommerce {}' );
	}

	update_option( 'litespeed.conf.optm-js_comb', 1 );
	update_option( 'litespeed.conf.optm-js_delay', 1 );
	update_option( 'litespeed.conf.optm-js_exc', [] );
	update_option( 'litespeed.conf.cache-exc', [] );
	update_option(
		'wp_rocket_settings',
		[
			'minify_concatenate_js' => 1,
			'delay_js'              => 1,
			'delay_js_exclusions'   => [],
			'cache_reject_uri'      => [],
		]
	);

	$bridge  = new Perf_Cache_Bridge();
	$advisor = $bridge->audit_cache_config_translator();
	test_assert_same( true, $advisor['cache_stack']['conflict_detected'] ?? false, 'W1B.29: Detects multiple active page-cache plugins conflict' );
	$issues = array_column( $advisor['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'multiple_page_cache_plugins_conflict', $issues, true ), 'W1B.30: Emits multiple_page_cache_plugins_conflict finding' );
	test_assert_true( in_array( 'cache_asset_combine_enabled', $issues, true ), 'W1B.31: Flags JS/CSS combine enabled' );
	test_assert_true( in_array( 'cache_delay_js_missing_exclusions', $issues, true ), 'W1B.32: Flags Delay JS missing Elementor/WooCommerce exclusions' );
	test_assert_true( in_array( 'cache_missing_woocommerce_exclusions', $issues, true ), 'W1B.33: Flags missing WooCommerce transactional URI exclusions' );
	test_assert_true( count( $advisor['recommended_config_diffs'] ?? [] ) >= 4, 'W1B.34: Produces actionable recommended_config_diffs without mutating options' );

	// TTFB + Compression + HTTP/3 + WAF + WooCommerce Transactional Cache Check
	Webhook_Dispatcher::set_dns_resolver( static fn( string $host ): array => [ '93.184.216.34' ] );
	try {
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 200 ],
			'headers'  => [
				'x-litespeed-cache' => 'hit',
				'content-encoding'  => 'br',
				'alt-svc'           => 'h3=":443"; ma=86400',
				'cache-control'     => 'public, max-age=3600',
			],
			'body'     => '<html><body>Cached OK</body></html>',
		];
		$ttfb = $bridge->probe_ttfb_and_cache( 'https://example.com/' );
		test_assert_same( Safe_HTTP_Probe::STATE_CACHED_HIT, $ttfb['state'] ?? '', 'W1B.35: probe_ttfb_and_cache detects cached_hit' );
		test_assert_same( 'br', $ttfb['compression'] ?? '', 'W1B.36: probe_ttfb_and_cache detects Brotli compression' );
		test_assert_same( true, $ttfb['http3_hint'] ?? false, 'W1B.37: probe_ttfb_and_cache detects HTTP/3 Alt-Svc hint' );

		// WooCommerce transactional check: cart OK, checkout CACHED (critical!), my_account loopback_blocked.
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'cache-control' => 'no-cache, must-revalidate' ],
			'body'     => 'Cart',
		];
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'x-litespeed-cache' => 'hit', 'cache-control' => 'public, max-age=600' ],
			'body'     => 'Checkout',
		];
		$GLOBALS['wp_test_http_queue'][] = new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out' );

		$woo_chk = $bridge->audit_woocommerce_cache_exclusions();
		test_assert_same( 'ok', $woo_chk['pages']['cart']['status'] ?? '', 'W1B.38: WooCommerce cart uncached is ok' );
		test_assert_same( 'cached_danger', $woo_chk['pages']['checkout']['status'] ?? '', 'W1B.39: WooCommerce checkout cached HIT is flagged as cached_danger' );
		test_assert_same( 'unverified_loopback_blocked', $woo_chk['pages']['my_account']['status'] ?? '', 'W1B.40: Loopback timeout classified as unverified_loopback_blocked' );
		$woo_issues = array_column( $woo_chk['findings'] ?? [], 'issue' );
		test_assert_true( in_array( 'woocommerce_transactional_page_cached', $woo_issues, true ), 'W1B.41: Emits critical woocommerce_transactional_page_cached finding' );
	} finally {
		Webhook_Dispatcher::set_dns_resolver( null );
	}

	// Debounced purge batching: deduplicate & >20 collapse to domain_purge.
	Perf_Cache_Bridge::reset_debounced_state();
	Perf_Cache_Bridge::queue_post_purge( 101 );
	Perf_Cache_Bridge::queue_post_purge( 101 );
	Perf_Cache_Bridge::queue_post_purge( 102 );
	$flush_small = Perf_Cache_Bridge::flush_debounced_purges();
	test_assert_same( 'per_post', $flush_small['mode'] ?? '', 'W1B.42: <=20 unique posts flushes in per_post mode' );
	test_assert_same( 2, (int) ( $flush_small['post_count'] ?? 0 ), 'W1B.43: Deduplicates repeated post IDs before purging' );

	for ( $i = 1; $i <= 25; $i++ ) {
		Perf_Cache_Bridge::queue_post_purge( 2000 + $i );
	}
	$flush_bulk = Perf_Cache_Bridge::flush_debounced_purges();
	test_assert_same( 'domain_purge', $flush_bulk['mode'] ?? '', 'W1B.44: >20 unique posts collapses into single domain_purge' );
	test_assert_same( 25, (int) ( $flush_bulk['post_count'] ?? 0 ), 'W1B.45: Reports 25 unique posts collapsed into domain_purge' );

	// =========================================================================
	// 5. Tool_Performance_Health: full_summary + Snapshot_Store Persistence
	// =========================================================================
	\WP_SEO_MCP\activate_plugin();
	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );
	$guard     = new Guard( new Auth() );
	$perf_tool = new Tool_Performance_Health( $guard, $auditor, $bridge, new Snapshot_Store() );

	Webhook_Dispatcher::set_dns_resolver( static fn( string $host ): array => [ '93.184.216.34' ] );
	try {
		for ( $q = 0; $q < 4; $q++ ) {
			$GLOBALS['wp_test_http_queue'][] = [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'cache-control' => 'no-cache' ],
				'body'     => 'OK',
			];
		}
		$full = $perf_tool->handle(
			[
				'action'          => 'full_summary',
				'record_snapshot' => true,
			]
		);
		test_assert_true( ! is_wp_error( $full ), 'W1B.46: audit_performance_health(full_summary) succeeds' );
		test_assert_same( true, $full['performance_module_enabled'] ?? false, 'W1B.47: Exposes performance_module_enabled flag' );
		test_assert_true( (int) ( $full['snapshot_id'] ?? 0 ) > 0, 'W1B.48: Persists perf_health snapshot to Snapshot_Store when record_snapshot=true' );

		// Hotfix regression: ttfb_probe with valid post_id and invalid post_id.
		$GLOBALS['wp_test_posts'][9650] = new WP_Post(
			[
				'ID'          => 9650,
				'post_title'  => 'TTFB Probe Target',
				'post_status' => 'publish',
				'post_type'   => 'post',
				'post_name'   => 'ttfb-probe-target',
			]
		);
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'cache-control' => 'public, max-age=600' ],
			'body'     => 'OK',
		];
		$ttfb_post = $perf_tool->handle(
			[
				'action'  => 'ttfb_probe',
				'post_id' => 9650,
			]
		);
		test_assert_true( ! is_wp_error( $ttfb_post ) && false !== strpos( (string) ( $ttfb_post['url'] ?? '' ), 'ttfb-probe-target' ), 'W1B.49: ttfb_probe resolves valid post_id via validate_post_access' );
		$ttfb_bad = $perf_tool->handle(
			[
				'action'  => 'ttfb_probe',
				'post_id' => 999998,
			]
		);
		test_assert_true( is_wp_error( $ttfb_bad ), 'W1B.50: ttfb_probe returns WP_Error for invalid post_id' );
	} finally {
		Webhook_Dispatcher::set_dns_resolver( null );
	}
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v510_wave1b_perf_diagnostics_tests();
	printf(
		"v5.1.0 Wave 1B Perf Diagnostics -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
