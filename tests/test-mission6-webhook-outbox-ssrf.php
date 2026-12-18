<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Site_Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission6_webhook_outbox_ssrf_tests(): void {
	wp_seo_mcp_test_reset();
	Webhook_Dispatcher::reset_hooks_state();

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_post' => true ],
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

	try {
		// =====================================================================
		// 1. F-08: IPv6, IPv4-Mapped IPv6, Dual-Stack & Fail-Closed DNS SSRF
		// =====================================================================
		test_assert_same( false, Webhook_Dispatcher::is_safe_public_ip( '::1' ), 'M6.1: Rejects IPv6 loopback ::1' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_public_ip( 'fc00::1' ), 'M6.2: Rejects IPv6 ULA fc00::1' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_public_ip( 'fd12:3456::1' ), 'M6.3: Rejects IPv6 ULA fd12::' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_public_ip( 'fe80::1' ), 'M6.4: Rejects IPv6 link-local fe80::1' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_public_ip( '::ffff:127.0.0.1' ), 'M6.5: Rejects IPv4-mapped IPv6 loopback ::ffff:127.0.0.1' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_public_ip( '::ffff:169.254.169.254' ), 'M6.6: Rejects IPv4-mapped IPv6 IMDS ::ffff:169.254.169.254' );
		test_assert_same( true, Webhook_Dispatcher::is_safe_public_ip( '2606:2800:220:1:248:1893:25c8:1946' ), 'M6.7: Accepts public global IPv6 address' );
		test_assert_same( true, Webhook_Dispatcher::is_safe_public_ip( '93.184.216.34' ), 'M6.8: Accepts public IPv4 address' );

		Webhook_Dispatcher::set_dns_resolver(
			static function ( string $host ): array {
				$map = [
					'public.hub.test'     => [ '93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946' ],
					'dualstack.bad.test'  => [ '93.184.216.34', 'fc00::10' ],
					'ipv6loop.bad.test'   => [ '::1' ],
					'mapped.bad.test'     => [ '::ffff:10.0.0.5' ],
					'nxdomain.fail.test'  => [],
				];
				return $map[ $host ] ?? [ '93.184.216.34' ];
			}
		);

		test_assert_same( true, Webhook_Dispatcher::is_safe_webhook_url( 'https://public.hub.test/events' ), 'M6.9: Accepts dual-stack public HTTPS webhook' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_webhook_url( 'https://dualstack.bad.test/events' ), 'M6.10: Rejects dual-stack host with private AAAA record' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_webhook_url( 'https://ipv6loop.bad.test/events' ), 'M6.11: Rejects host resolving to IPv6 loopback ::1' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_webhook_url( 'https://mapped.bad.test/events' ), 'M6.12: Rejects host resolving to IPv4-mapped private IPv6' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_webhook_url( 'https://nxdomain.fail.test/events' ), 'M6.13: Fails closed when DNS returns empty IP list' );
		test_assert_same( false, Webhook_Dispatcher::is_safe_webhook_url( 'https://[::1]/events' ), 'M6.14: Rejects bracketed IPv6 loopback literal' );

		// =====================================================================
		// 2. F-08: Tool_Site_Health Redirect Hop SSRF Blocking
		// =====================================================================
		$GLOBALS['wp_test_posts'][6001] = new WP_Post(
			[
				'ID'           => 6001,
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_name'    => 'ssrf-redirect-post',
				'post_title'   => 'SSRF Redirect Test',
				'post_content' => '<p><a href="https://public.hub.test/bounce-to-internal">Bounce</a></p>',
			]
		);

		$adapter = new Native_Adapter();
		$auth    = new Auth();
		$guard   = new Guard( $auth );
		$logger  = new Audit_Logger( $adapter, $auth );
		$sh_tool = new Tool_Site_Health( $guard, $adapter, $logger );

		$GLOBALS['wp_test_http_calls'] = [];
		$GLOBALS['wp_test_http_queue'] = [
			[
				'response' => [ 'code' => 302 ],
				'headers'  => [ 'location' => 'https://dualstack.bad.test/secret' ],
				'body'     => '',
			],
		];

		$bl_res = $sh_tool->handle( [ 'action' => 'check_broken_links', 'post_id' => 6001 ] );
		test_assert_same( 1, count( $GLOBALS['wp_test_http_calls'] ), 'M6.15: Redirect hop to private IPv6 host is NOT followed (1 HTTP call only)' );
		test_assert_same( 0, (int) ( $GLOBALS['wp_test_http_calls'][0]['args']['redirection'] ?? -1 ), 'M6.16: probe_url_status disables automatic WP redirection (redirection=0)' );
		test_assert_same( 1, (int) ( $GLOBALS['wp_test_http_calls'][0]['http_api_curl_hooks'] ?? 0 ), 'M6.16b: probe_url_status pins DNS via http_api_curl during probe' );
		test_assert_same( 'ssrf_blocked', $bl_res['broken_links'][0]['error_class'] ?? '', 'M6.17: Unsafe redirect hop classified as ssrf_blocked' );

		// =====================================================================
		// 3. F-07: Asynchronous Webhook Outbox (Zero Blocking, Deduplication, Backoff Retry & Failed)
		// =====================================================================
		$webhooks = new Webhook_Dispatcher();
		$reg      = $webhooks->register_webhook( 'https://public.hub.test/hook', [ 'mutation.applied', 'mutation.staged' ], 'Async Hub', 'ag_m6' );
		test_assert_true( is_array( $reg ) && ! is_wp_error( $reg ), 'M6.18: Webhook registered cleanly with public dual-stack host' );

		// Force async mode (simulating WP-Cron active on real WordPress site).
		add_filter( 'wp_seo_mcp_webhook_async', static fn(): bool => true );
		$webhooks->register_hooks();

		$GLOBALS['wp_test_http_calls'] = [];
		$enq_1 = $webhooks->enqueue_event( 'mutation.applied', [ 'post_id' => 6001, 'log_id' => 77 ], 'mutation.applied:6001:77' );
		test_assert_same( 1, $enq_1['queued'], 'M6.19: enqueue_event queues 1 delivery in Outbox' );
		test_assert_same( 0, count( $GLOBALS['wp_test_http_calls'] ), 'M6.20: Async enqueue makes 0 synchronous HTTP calls during mutation' );

		// Idempotency deduplication: same idempotency_key is ignored.
		$enq_dup = $webhooks->enqueue_event( 'mutation.applied', [ 'post_id' => 6001, 'log_id' => 77 ], 'mutation.applied:6001:77' );
		test_assert_same( 0, $enq_dup['queued'], 'M6.21: Duplicate idempotency_key queues 0 items' );
		test_assert_same( 1, $enq_dup['deduplicated'], 'M6.22: Duplicate idempotency_key reports deduplicated=1' );

		$stats_before = $webhooks->get_outbox_stats();
		test_assert_same( 1, $stats_before['pending'], 'M6.23: Outbox stats reports 1 pending item' );

		// Process outbox -> HTTP 200 -> transitions pending -> processing -> sent.
		$GLOBALS['wp_test_http_queue'] = [
			[ 'response' => [ 'code' => 200 ], 'body' => '{"ok":true}' ],
		];
		$proc_ok = $webhooks->process_outbox( 10, 6.0 );
		test_assert_same( 1, $proc_ok['sent'], 'M6.24: process_outbox delivers queued webhook (sent=1)' );
		test_assert_same( 0, $proc_ok['remaining_pending'], 'M6.25: Outbox has 0 remaining pending items after delivery' );
		test_assert_same( 1, count( $GLOBALS['wp_test_http_calls'] ), 'M6.26: Outbox worker executed exactly 1 HTTP POST' );

		// Exponential backoff retry -> terminal failed after MAX_RETRY_ATTEMPTS (3).
		$t0 = time();
		$webhooks->enqueue_event( 'mutation.staged', [ 'post_id' => 6001, 'log_id' => 88 ], 'mutation.staged:6001:88' );

		// Attempt 1 (t0): HTTP 500 -> retried (backoff +30s).
		$GLOBALS['wp_test_http_queue'] = [ [ 'response' => [ 'code' => 500 ], 'body' => 'Err1' ] ];
		$r1 = $webhooks->process_outbox( 10, 6.0, $t0 );
		test_assert_same( 1, $r1['retried'], 'M6.27: Attempt 1 HTTP 500 schedules retry (retried=1)' );
		test_assert_same( 0, $r1['failed'], 'M6.28: Attempt 1 does not mark terminal failed yet' );

		// Before backoff elapses (t0 + 10s): not due yet -> processed=0.
		$r_early = $webhooks->process_outbox( 10, 6.0, $t0 + 10 );
		test_assert_same( 0, $r_early['processed'], 'M6.29: Outbox respects exponential backoff window before retry' );

		// Attempt 2 (t0 + 35s): HTTP 500 -> retried (backoff +120s).
		$GLOBALS['wp_test_http_queue'] = [ [ 'response' => [ 'code' => 500 ], 'body' => 'Err2' ] ];
		$r2 = $webhooks->process_outbox( 10, 6.0, $t0 + 35 );
		test_assert_same( 1, $r2['retried'], 'M6.30: Attempt 2 HTTP 500 schedules retry (retried=1)' );

		// Attempt 3 (t0 + 160s): HTTP 500 -> terminal failed (MAX_RETRY_ATTEMPTS=3 reached).
		$GLOBALS['wp_test_http_queue'] = [ [ 'response' => [ 'code' => 500 ], 'body' => 'Err3' ] ];
		$r3 = $webhooks->process_outbox( 10, 6.0, $t0 + 160 );
		test_assert_same( 1, $r3['failed'], 'M6.31: Attempt 3 HTTP 500 transitions item to terminal failed' );
		test_assert_same( 0, $r3['remaining_pending'], 'M6.32: Terminal failed item leaves 0 pending items' );

		$summary = $webhooks->get_summary();
		test_assert_same( 0, $summary['outbox_pending'] ?? -1, 'M6.33: get_summary exposes outbox_pending=0' );
		test_assert_same( 1, $summary['outbox_failed'] ?? -1, 'M6.34: get_summary exposes outbox_failed=1' );

		// Uninstall cleanup includes outbox option & cron hook.
		$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
		test_assert_true( str_contains( $uninstall_src, 'wp_seo_mcp_webhook_outbox' ), 'M6.35: uninstall.php deletes wp_seo_mcp_webhook_outbox' );
		test_assert_true( str_contains( $uninstall_src, 'wp_seo_mcp_process_webhook_outbox' ), 'M6.36: uninstall.php clears webhook outbox cron hook' );

		// =====================================================================
		// 4. DNS Pinning (CURLOPT_RESOLVE) Anti-DNS-Rebinding Protection
		// =====================================================================
		$resolved_dual = Webhook_Dispatcher::resolve_safe_public_url( 'https://public.hub.test:8443/events', true );
		test_assert_true( is_array( $resolved_dual ), 'M6.37: resolve_safe_public_url resolves public dual-stack host with custom port' );
		test_assert_same(
			[ 'public.hub.test:8443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]' ],
			$resolved_dual['resolve_entries'] ?? [],
			'M6.38: resolve_entries formats IPv4 and bracketed IPv6 for CURLOPT_RESOLVE'
		);

		// Simulate DNS rebinding: 1st lookup returns public IP, 2nd lookup returns 127.0.0.1.
		$rebind_calls = 0;
		Webhook_Dispatcher::set_dns_resolver(
			static function ( string $host ) use ( &$rebind_calls ): array {
				if ( 'rebind.attacker.test' === $host ) {
					$rebind_calls++;
					return 1 === $rebind_calls ? [ '93.184.216.34' ] : [ '127.0.0.1' ];
				}
				return [ '93.184.216.34' ];
			}
		);
		$wh_rebind = $webhooks->register_webhook( 'https://rebind.attacker.test/hook', [ 'webhook.test' ], 'Rebind Test', 'ag_rb' );
		test_assert_true( is_array( $wh_rebind ) && ! is_wp_error( $wh_rebind ), 'M6.39: Initial registration passes while DNS returns public IP' );
		$wh_rebind_id = (string) ( $wh_rebind['webhook']['id'] ?? '' );

		// Reset counter to test dispatch_event: 1st resolve (during dispatch) gets public IP, pins it, and cleans up http_api_curl.
		$rebind_calls                  = 0;
		$GLOBALS['wp_test_http_calls'] = [];
		$GLOBALS['wp_test_http_queue'] = [ [ 'response' => [ 'code' => 200 ], 'body' => '{"ok":true}' ] ];
		$hooks_before                  = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
		$ping_res                      = $webhooks->send_test_ping( $wh_rebind_id );
		$hooks_after                   = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );

		test_assert_same( 1, $ping_res['succeeded'] ?? 0, 'M6.40: Webhook delivery succeeds with pinned public IP' );
		test_assert_same( 1, $rebind_calls, 'M6.41: DNS resolved only once during dispatch (no second lookup before HTTP)' );
		test_assert_same( [ 'rebind.attacker.test:443:93.184.216.34' ], Webhook_Dispatcher::get_last_pinned_resolve(), 'M6.42: CURLOPT_RESOLVE pinned validated public IP 93.184.216.34' );
		test_assert_same( 1, (int) ( $GLOBALS['wp_test_http_calls'][0]['http_api_curl_hooks'] ?? 0 ) - $hooks_before, 'M6.43: http_api_curl pinning hook was active during wp_safe_remote_post' );
		test_assert_same( $hooks_before, $hooks_after, 'M6.44: http_api_curl hook cleanly removed in finally after delivery' );

		// Second dispatch hits rebound 127.0.0.1 and is blocked before any HTTP call.
		$GLOBALS['wp_test_http_calls'] = [];
		$ping_rebound                  = $webhooks->send_test_ping( $wh_rebind_id );
		test_assert_same( 'blocked_ssrf', $ping_rebound['deliveries'][0]['status'] ?? '', 'M6.45: Rebound DNS to 127.0.0.1 is blocked as blocked_ssrf' );
		test_assert_same( 0, count( $GLOBALS['wp_test_http_calls'] ), 'M6.46: Zero HTTP calls executed when DNS resolves to 127.0.0.1' );
	} finally {
		Webhook_Dispatcher::set_dns_resolver( null );
		$GLOBALS['wp_test_filters'] = [];
	}
}
