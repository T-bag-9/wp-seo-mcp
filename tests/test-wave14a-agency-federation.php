<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Reports;

function run_wave14a_agency_federation_tests(): void {
	wp_seo_mcp_test_reset();
	Webhook_Dispatcher::reset_hooks_state();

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
			'tool_profile'       => 'full',
		],
		false
	);
	update_option( 'blog_public', '1', false );
	update_option( 'blogname', 'Agency Client Site', false );

	// =========================================================================
	// 1. Uninstall Cleanup & Stable Site ID
	// =========================================================================
	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_webhooks' ), '14A.1: uninstall.php deletes wp_seo_mcp_webhooks option' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_site_id' ), '14A.2: uninstall.php deletes wp_seo_mcp_site_id option' );

	$site_id_1 = Webhook_Dispatcher::get_site_id();
	$site_id_2 = Webhook_Dispatcher::get_site_id();
	test_assert_true( (bool) preg_match( '/^site_[a-f0-9]{16}$/', $site_id_1 ), '14A.3: get_site_id generates site_<16hex> identifier' );
	test_assert_same( $site_id_1, $site_id_2, '14A.4: get_site_id returns stable persistent site_id' );

	// =========================================================================
	// 2. Lightweight Multi-Site Health Snapshot (wp-seo://site/health-snapshot + ETag + Zero HTTP)
	// =========================================================================
	$GLOBALS['wp_test_posts'][14001] = new WP_Post(
		[ 'ID' => 14001, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'home', 'post_title' => 'Home', 'post_content' => '<h1>Home</h1>' ]
	);

	$adapter   = new Native_Adapter();
	$auth      = new Auth();
	$auth->set_client_context( 'tok_14a', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard     = new Guard( $auth );
	$logger    = new Audit_Logger( $adapter, $auth );
	$indexer   = new Content_Indexer( $guard, $adapter );
	$gsc_store = new GSC_Store();
	$webhooks  = new Webhook_Dispatcher();

	$indexer->index_batch( 1, 20, true );

	// Seed local GSC web + generativeAi rows (0 live API calls!)
	$recent_date = gmdate( 'Y-m-d', strtotime( '-5 days' ) );
	$GLOBALS['wpdb']->insert(
		$gsc_store->get_table_name(),
		[
			'metric_date'    => $recent_date,
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'url_hash'       => md5( '/home' ),
			'page_url'       => 'https://example.com/home/',
			'post_id'        => 14001,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 120,
			'impressions'    => 1500,
			'ctr'            => 0.08,
			'position'       => 3.2,
			'synced_at'      => gmdate( 'Y-m-d H:i:s' ),
		]
	);
	$GLOBALS['wpdb']->insert(
		$gsc_store->get_table_name(),
		[
			'metric_date'    => $recent_date,
			'dimension_type' => 'page',
			'search_scope'   => 'generativeAi',
			'url_hash'       => md5( '/home' ),
			'page_url'       => 'https://example.com/home/',
			'post_id'        => 14001,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 18,
			'impressions'    => 300,
			'ctr'            => 0.06,
			'position'       => 0.0,
			'synced_at'      => gmdate( 'Y-m-d H:i:s' ),
		]
	);

	$report_gen = new Report_Generator( $guard, $adapter, $logger, null, $indexer, null, $gsc_store );
	$resources  = new MCP_Resources( $guard, $adapter, $logger, null, $report_gen );

	$res_uris = array_column( $resources->list_resources(), 'uri' );
	test_assert_true( in_array( 'wp-seo://site/health-snapshot', $res_uris, true ), '14A.5: wp-seo://site/health-snapshot registered in resources/list' );

	$prof_res  = $resources->read_resource( 'wp-seo://site/profile' );
	$prof_json = json_decode( (string) ( $prof_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_same( $site_id_1, $prof_json['site_id'] ?? '', '14A.6: wp-seo://site/profile exposes stable site_id' );

	$GLOBALS['wp_test_http_calls'] = [];
	$snap_res_1 = $resources->read_resource( 'wp-seo://site/health-snapshot' );
	$snap_1     = json_decode( (string) ( $snap_res_1['contents'][0]['text'] ?? '{}' ), true );
	$snap_res_2 = $resources->read_resource( 'wp-seo://site/health-snapshot' );
	$snap_2     = json_decode( (string) ( $snap_res_2['contents'][0]['text'] ?? '{}' ), true );

	$has_multi_plugins   = count( Native_Adapter::get_detected_seo_plugins() ) > 1;
	$expected_base_score = $has_multi_plugins ? 75 : 100;
	$expected_base_stat  = $has_multi_plugins ? 'critical' : 'healthy';

	test_assert_same( 0, count( $GLOBALS['wp_test_http_calls'] ), '14A.7: health-snapshot makes 0 HTTP requests (SQL-only)' );
	test_assert_same( '1.0', $snap_1['schema_version'] ?? '', '14A.8: health-snapshot declares schema_version 1.0' );
	test_assert_same( $site_id_1, $snap_1['site_id'] ?? '', '14A.9: health-snapshot includes site_id' );
	test_assert_same( $expected_base_stat, $snap_1['status'] ?? '', '14A.10: Snapshot status matches detected plugin environment cleanly' );
	test_assert_same( $expected_base_score, (int) ( $snap_1['health_score'] ?? 0 ), '14A.11: Snapshot health_score matches exact deterministic score' );
	test_assert_same( 120, (int) ( $snap_1['gsc']['clicks_period'] ?? 0 ), '14A.12: health-snapshot aggregates local organic GSC clicks (120)' );
	test_assert_same( 18, (int) ( $snap_1['gsc']['ai_clicks_period'] ?? 0 ), '14A.13: health-snapshot aggregates local generativeAi GSC clicks (18)' );
	test_assert_true( '' !== (string) ( $snap_1['etag'] ?? '' ) && ( $snap_1['etag'] ?? '' ) === ( $snap_2['etag'] ?? '' ), '14A.14: health-snapshot ETag is deterministic when state is unchanged' );

	// Mutating blog_public=0 flips status to critical, drops score by 40, and changes ETag
	update_option( 'blog_public', '0', false );
	$snap_crit_res = $resources->read_resource( 'wp-seo://site/health-snapshot' );
	$snap_crit     = json_decode( (string) ( $snap_crit_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_same( 'critical', $snap_crit['status'] ?? '', '14A.15: blog_public=0 escalates health-snapshot status to critical' );
	test_assert_same( max( 0, $expected_base_score - 40 ), (int) ( $snap_crit['health_score'] ?? 100 ), '14A.16: blog_public=0 lowers health_score by exactly 40 points' );
	test_assert_true( ( $snap_crit['etag'] ?? '' ) !== ( $snap_1['etag'] ?? '' ), '14A.17: ETag changes when site state mutates' );
	update_option( 'blog_public', '1', false );

	// =========================================================================
	// 3. Agency Scoped Tokens (Role Defaults, Per-Token Filtering & Enforcement)
	// =========================================================================
	$hub_tok = Auth::create_agency_token_record( 'Acme Hub Monitor', 'agency_acme', 'hub_monitor', [], 90 );
	$op_tok  = Auth::create_agency_token_record(
		'Acme SEO Operator',
		'agency_acme',
		'agency_operator',
		[],
		60,
		[ 'disabled_tools' => [ 'manage_404_and_redirects' ] ]
	);

	test_assert_same( 'agency_acme', $hub_tok['record']['agency_id'] ?? '', '14A.18: hub_monitor token stores sanitized agency_id' );
	test_assert_same( 'hub_monitor', $hub_tok['record']['site_role'] ?? '', '14A.19: hub_monitor token stores site_role=hub_monitor' );
	test_assert_same( [ 'read_only' ], $hub_tok['record']['scopes'] ?? [], '14A.20: hub_monitor defaults to read_only scope' );
	test_assert_true( in_array( 'generate_seo_report', $hub_tok['record']['allowed_tools'] ?? [], true ), '14A.21: hub_monitor allows generate_seo_report' );

	$cur_settings               = \WP_SEO_MCP\get_settings();
	$cur_settings['api_tokens'] = [ $hub_tok['record'], $op_tok['record'] ];
	update_option( WP_SEO_MCP_OPTION_KEY, $cur_settings, false );

	$meta_list = Auth::list_agency_tokens_metadata();
	test_assert_same( 2, count( $meta_list ), '14A.22: list_agency_tokens_metadata returns both agency tokens' );
	test_assert_true( ! isset( $meta_list[0]['token_hash'] ), '14A.23: list_agency_tokens_metadata never exposes token_hash' );

	// Authenticate with hub_monitor Bearer token and verify JsonRpc_Handler discovery + enforcement
	$rt       = \WP_SEO_MCP\boot_mcp_runtime( true );
	$rt_auth  = $rt['auth'];
	$rt_rpc   = $rt['handler'];
	$perm_hub = $rt_auth->check_permission( new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $hub_tok['raw'] ] ) );
	test_assert_true( true === $perm_hub, '14A.24: hub_monitor Bearer token authenticates cleanly' );
	test_assert_same( 'agency_acme', $rt_auth->get_current_agency_id(), '14A.25: Auth exposes active agency_id' );

	$hub_list  = $rt_rpc->handle( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ] );
	$hub_names = array_column( (array) ( $hub_list['result']['tools'] ?? [] ), 'name' );
	test_assert_true( in_array( 'generate_seo_report', $hub_names, true ) && in_array( 'diagnose_page', $hub_names, true ), '14A.26: hub_monitor tools/list includes allowed monitoring tools' );
	test_assert_true( ! in_array( 'update_seo_metadata', $hub_names, true ) && ! in_array( 'edit_elementor_text', $hub_names, true ), '14A.27: hub_monitor tools/list hides write/editing tools' );

	$hub_blocked = $rt_rpc->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 2,
			'method'  => 'tools/call',
			'params'  => [ 'name' => 'update_seo_metadata', 'arguments' => [ 'post_id' => 14001, 'title' => 'Nope' ] ],
		]
	);
	test_assert_same( -32003, (int) ( $hub_blocked['error']['code'] ?? 0 ), '14A.28: hub_monitor calling update_seo_metadata rejected with -32003' );

	// Authenticate with agency_operator token (disabled_tools=['manage_404_and_redirects'])
	$perm_op = $rt_auth->check_permission( new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $op_tok['raw'] ] ) );
	test_assert_true( true === $perm_op, '14A.29: agency_operator Bearer token authenticates cleanly' );
	test_assert_true( $rt_auth->is_tool_permitted_for_current_token( 'update_seo_metadata' ), '14A.30: agency_operator permits update_seo_metadata (in seo_core)' );
	test_assert_same( false, $rt_auth->is_tool_permitted_for_current_token( 'manage_404_and_redirects' ), '14A.31: agency_operator disabled_tools blocks manage_404_and_redirects' );
	test_assert_same( false, $rt_auth->is_tool_permitted_for_current_token( 'edit_elementor_text' ), '14A.32: agency_operator tool_profile=seo_core hides edit_elementor_text' );

	// =========================================================================
	// 4. Secure HMAC-Signed Outbound Webhooks (SSRF, Secret_Vault, Replay Protection, Hooks, Circuit Breaker)
	// =========================================================================
	// 4a. SSRF & HTTPS enforcement
	test_assert_error_code( 'mcp_unsafe_webhook_url', $webhooks->register_webhook( 'http://example.org/hook' ), '14A.33: Rejects non-HTTPS http:// webhook URL' );
	test_assert_error_code( 'mcp_unsafe_webhook_url', $webhooks->register_webhook( 'https://127.0.0.1/hook' ), '14A.34: Rejects loopback IP webhook URL (SSRF)' );
	test_assert_error_code( 'mcp_unsafe_webhook_url', $webhooks->register_webhook( 'https://169.254.169.254/latest/meta-data/' ), '14A.35: Rejects cloud metadata IP webhook URL (SSRF)' );
	test_assert_error_code( 'mcp_unsafe_webhook_url', $webhooks->register_webhook( 'https://localhost/hook' ), '14A.36: Rejects localhost webhook URL (SSRF)' );

	// 4b. Register webhook via Tool_Reports (with scope/mode checks first)
	$tool_rep = new Tool_Reports( $guard, $report_gen, null, $webhooks );

	$auth->set_client_context( 'tok_ro_wh', [ 'read_only' ] );
	test_assert_error_code(
		'mcp_insufficient_scope',
		$tool_rep->handle( [ 'action' => 'manage_webhooks', 'webhook_mode' => 'register', 'webhook_url' => 'https://example.org/events' ] ),
		'14A.37: manage_webhooks(register) requires technical_admin scope'
	);
	$ro_list_wh = $tool_rep->handle( [ 'action' => 'manage_webhooks', 'webhook_mode' => 'list' ] );
	test_assert_same( 'list', $ro_list_wh['mode'] ?? '', '14A.38: manage_webhooks(list) allowed for read_only scope' );

	$auth->set_client_context( 'tok_14a', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$reg = $tool_rep->handle(
		[
			'action'         => 'manage_webhooks',
			'webhook_mode'   => 'register',
			'webhook_url'    => 'https://example.org/wp-seo-events',
			'webhook_events' => [ 'mutation.applied', 'mutation.staged', 'anomaly.detected' ],
			'webhook_label'  => 'Acme Agency Hub',
			'agency_id'      => 'agency_acme',
		]
	);
	test_assert_true( is_array( $reg ) && ! is_wp_error( $reg ), '14A.39: manage_webhooks(register) succeeds with technical_admin' );
	$wh_id     = (string) ( $reg['webhook']['id'] ?? '' );
	$wh_secret = (string) ( $reg['signing_secret'] ?? '' );
	test_assert_true( 0 === strpos( $wh_id, 'wh_' ) && 0 === strpos( $wh_secret, 'whsec_' ), '14A.40: Returns webhook id and one-time whsec_ signing_secret' );

	// Raw secret must NEVER be persisted in plaintext in wp_options or returned in list_webhooks
	$raw_wh_opt = (string) wp_json_encode( get_option( Webhook_Dispatcher::OPTION_KEY, [] ) );
	test_assert_true( false === strpos( $raw_wh_opt, $wh_secret ), '14A.41: Plaintext signing_secret is encrypted via Secret_Vault, never stored raw in wp_options' );
	$listed_wh = $webhooks->list_webhooks();
	test_assert_true( ! isset( $listed_wh[0]['secret_envelope'] ) && ! isset( $listed_wh[0]['signing_secret'] ), '14A.42: list_webhooks never exposes secret_envelope or signing_secret' );

	// 4c. Test ping + HMAC-SHA256 verification + Replay attack protection
	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => '{"ok":true}' ],
	];
	$ping = $tool_rep->handle( [ 'action' => 'manage_webhooks', 'webhook_mode' => 'test_ping', 'webhook_id' => $wh_id ] );
	test_assert_same( 1, (int) ( $ping['succeeded'] ?? 0 ), '14A.43: test_ping delivers HTTP 200 webhook successfully' );

	$last_call = end( $GLOBALS['wp_test_http_calls'] );
	$req_hdrs  = (array) ( $last_call['args']['headers'] ?? [] );
	$req_body  = (string) ( $last_call['args']['body'] ?? '' );
	$req_ts    = (string) ( $req_hdrs['X-WP-SEO-MCP-Timestamp'] ?? '' );
	$req_sig   = (string) ( $req_hdrs['X-WP-SEO-MCP-Signature'] ?? '' );

	test_assert_same( 'webhook.test', $req_hdrs['X-WP-SEO-MCP-Event'] ?? '', '14A.44: Webhook header X-WP-SEO-MCP-Event=webhook.test' );
	test_assert_same( $site_id_1, $req_hdrs['X-WP-SEO-MCP-Site-Id'] ?? '', '14A.45: Webhook header X-WP-SEO-MCP-Site-Id matches site_id' );
	test_assert_true( Webhook_Dispatcher::verify_signature( $req_body, $req_ts, $req_sig, $wh_secret ), '14A.46: verify_signature validates genuine HMAC-SHA256 signature' );
	test_assert_same( false, Webhook_Dispatcher::verify_signature( $req_body . ' ', $req_ts, $req_sig, $wh_secret ), '14A.47: verify_signature rejects tampered JSON payload' );
	test_assert_same( false, Webhook_Dispatcher::verify_signature( $req_body, $req_ts, $req_sig, 'whsec_wrong' ), '14A.48: verify_signature rejects wrong secret' );
	test_assert_same( false, Webhook_Dispatcher::verify_signature( $req_body, (string) ( time() - 600 ), Webhook_Dispatcher::compute_signature( $req_body, (string) ( time() - 600 ), $wh_secret ), $wh_secret, 300 ), '14A.49: verify_signature rejects replayed payload older than tolerance window' );

	// 4d. Hook-driven automatic delivery on Audit_Logger::record() (staged + applied)
	$webhooks->register_hooks();
	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => 'ok' ],
		[ 'response' => [ 'code' => 200 ], 'body' => 'ok' ],
	];
	$logger->record( 'update_seo_metadata', 14001, 'seo:title', 'Old', 'Staged Title', Audit_Logger::STATUS_PENDING, [ 'risk_level' => Guard::RISK_HIGH ] );
	$logger->record( 'update_seo_metadata', 14001, 'seo:title', 'Old', 'Applied Title', Audit_Logger::STATUS_APPLIED );

	$fired_events = array_map( static fn( array $c ): string => (string) ( $c['args']['headers']['X-WP-SEO-MCP-Event'] ?? '' ), $GLOBALS['wp_test_http_calls'] );
	test_assert_true( in_array( 'mutation.staged', $fired_events, true ), '14A.50: Audit_Logger pending record triggers mutation.staged webhook' );
	test_assert_true( in_array( 'mutation.applied', $fired_events, true ), '14A.51: Audit_Logger applied record triggers mutation.applied webhook' );

	// 4e. Federation status & health_snapshot via Tool_Reports
	$fed_status = $tool_rep->handle( [ 'action' => 'federation_status' ] );
	test_assert_same( '1.0', $fed_status['protocol_version'] ?? '', '14A.52: federation_status reports protocol_version=1.0' );
	test_assert_same( 2, count( $fed_status['agency_tokens'] ?? [] ), '14A.53: federation_status lists 2 agency tokens safely' );
	test_assert_same( 1, (int) ( $fed_status['webhooks']['summary']['active_count'] ?? 0 ), '14A.54: federation_status reports 1 active webhook' );

	// 4f. Auto-circuit-breaker after 10 consecutive failures
	$GLOBALS['wp_test_http_queue'] = array_fill( 0, 10, [ 'response' => [ 'code' => 500 ], 'body' => 'Down' ] );
	for ( $i = 0; $i < 10; $i++ ) {
		$webhooks->dispatch_event( 'anomaly.detected', [ 'anomalies_count' => 1 ] );
	}
	$paused_list = $webhooks->list_webhooks();
	test_assert_same( true, $paused_list[0]['auto_paused'] ?? false, '14A.55: Webhook auto-pauses after 10 consecutive HTTP 500 failures' );

	// Auto-paused webhook is skipped on subsequent automatic dispatches (0 HTTP calls)
	$calls_before_skip = count( $GLOBALS['wp_test_http_calls'] );
	$skip_res          = $webhooks->dispatch_event( 'anomaly.detected', [ 'anomalies_count' => 1 ] );
	test_assert_same( 0, (int) ( $skip_res['dispatched'] ?? -1 ), '14A.56: Auto-paused webhook is skipped automatically' );
	test_assert_same( $calls_before_skip, count( $GLOBALS['wp_test_http_calls'] ), '14A.57: Skipped auto-paused webhook makes 0 HTTP requests' );

	// Delete webhook cleanly
	$del = $tool_rep->handle( [ 'action' => 'manage_webhooks', 'webhook_mode' => 'delete', 'webhook_id' => $wh_id ] );
	test_assert_same( 'deleted', $del['status'] ?? '', '14A.58: manage_webhooks(delete) removes webhook' );
	test_assert_same( 0, count( $webhooks->list_webhooks() ), '14A.59: Webhook list is empty after deletion' );
}
