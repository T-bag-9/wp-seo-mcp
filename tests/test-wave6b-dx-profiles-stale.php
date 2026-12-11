<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\RankMath_Adapter;
use WP_SEO_MCP\Admin\Settings_Page;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Security\OAuth_Server;

function run_wave6b_dx_profiles_stale_tests(): void {
	wp_seo_mcp_test_reset();

	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '1.9.0', '>=' ), '6B.0: WP_SEO_MCP_VERSION >= 1.9.0' );

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'           => 1,
		'user_login'   => 'admin',
		'display_name' => 'Admin',
		'roles'        => [ 'administrator' ],
		'caps'         => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];
	$GLOBALS['wp_test_posts'][7001]     = new WP_Post(
		[
			'ID'          => 7001,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => 'Wave 6B Test Post',
			'post_name'   => 'wave-6b-post',
		]
	);

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'              => true,
			'bound_user_id'        => 1,
			'execution_mode'       => 'staging',
			'allowed_post_types'   => [ 'post', 'page' ],
			'tool_profile'         => 'full',
			'allowed_cors_origins' => [ 'https://claude.ai' ],
		],
		false
	);

	// =========================================================================
	// 1. Stale Queue Detection (Audit_Logger + MCP_Resources + Admin UI)
	// =========================================================================
	$auth      = new Auth();
	$guard     = new Guard( $auth );
	$adapter   = new RankMath_Adapter();
	$logger    = new Audit_Logger( $adapter, $auth );
	$resources = new MCP_Resources( $guard, $adapter, $logger );

	$adapter->update_field( 7001, 'title', 'Original Title 7001' );
	$adapter->update_field( 7001, 'description', 'Original Desc 7001' );

	$id_title = $logger->record( 'update_seo_metadata', 7001, 'seo:title', 'Original Title 7001', 'AI Title 7001', Audit_Logger::STATUS_PENDING );
	$id_desc  = $logger->record( 'update_seo_metadata', 7001, 'seo:description', 'Original Desc 7001', 'AI Desc 7001', Audit_Logger::STATUS_PENDING );

	// Mutate live title manually -> title proposal becomes stale, description remains fresh.
	$adapter->update_field( 7001, 'title', 'Manual Edit Title 7001' );

	$row_title = $logger->get_log( $id_title );
	$row_desc  = $logger->get_log( $id_desc );
	test_assert_true( is_array( $row_title ) && $logger->is_log_stale( $row_title ), '6B.1: Audit_Logger::is_log_stale() detects live drift on pending title' );
	test_assert_true( is_array( $row_desc ) && ! $logger->is_log_stale( $row_desc ), '6B.1: Audit_Logger::is_log_stale() returns false for unchanged description' );

	$queue_res = $resources->read_resource( 'wp-seo://queue/pending' );
	$queue_raw = json_decode( (string) ( $queue_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_same( 2, (int) ( $queue_raw['pending_count'] ?? 0 ), '6B.1: wp-seo://queue/pending reports pending_count=2' );
	test_assert_same( 1, (int) ( $queue_raw['stale_count'] ?? 0 ), '6B.1: wp-seo://queue/pending reports stale_count=1' );

	$stale_map = [];
	foreach ( (array) ( $queue_raw['items'] ?? [] ) as $q_item ) {
		$stale_map[ (int) ( $q_item['log_id'] ?? 0 ) ] = ! empty( $q_item['is_stale'] );
	}
	test_assert_true( true === ( $stale_map[ $id_title ] ?? false ), '6B.1: wp-seo://queue/pending marks drifted title item as is_stale=true' );
	test_assert_true( false === ( $stale_map[ $id_desc ] ?? true ), '6B.1: wp-seo://queue/pending marks fresh description item as is_stale=false' );

	// Admin Queue tab renders STALE badge and reject-stale button.
	$prev_get = $_GET;
	$_GET     = [ 'tab' => 'queue' ];
	$page     = new Settings_Page( $logger, $adapter );
	ob_start();
	$page->render_page();
	$queue_html = (string) ob_get_clean();
	$_GET       = $prev_get;
	test_assert_true( false !== strpos( $queue_html, 'منسوخ (STALE)' ), '6B.1: Admin queue tab displays STALE badge' );
	test_assert_true( false !== strpos( $queue_html, 'wp_seo_mcp_reject_stale' ), '6B.1: Admin queue tab includes reject-stale action' );

	// Prune stale pending items; only stale title is rejected.
	$prune_stale = $logger->reject_stale_pending();
	test_assert_same( 1, (int) ( $prune_stale['stale_count'] ?? 0 ), '6B.1: reject_stale_pending detects 1 stale item' );
	test_assert_same( 1, (int) ( $prune_stale['success_count'] ?? 0 ), '6B.1: reject_stale_pending rejects 1 stale item' );
	test_assert_same( Audit_Logger::STATUS_REJECTED, $logger->get_log( $id_title )['status'] ?? '', '6B.1: Stale row moved to rejected' );
	test_assert_same( Audit_Logger::STATUS_PENDING, $logger->get_log( $id_desc )['status'] ?? '', '6B.1: Fresh row remains pending' );

	// =========================================================================
	// 2. Dynamic Tool Profiles & Conditional WooCommerce Registration
	// =========================================================================
	$GLOBALS['wp_test_post_types'] = [ 'post', 'page', 'product' ];
	$settings_now                  = \WP_SEO_MCP\get_settings();

	$settings_now['tool_profile'] = 'audit_only';
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_now, false );
	$rt_audit = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $rt_audit['registry']->has( 'audit_posts_seo' ), '6B.2: audit_only enables audit_posts_seo' );
	test_assert_true( $rt_audit['registry']->has( 'audit_woocommerce_seo' ), '6B.2: audit_only enables audit_woocommerce_seo when WC is active' );
	test_assert_true( ! $rt_audit['registry']->has( 'update_seo_metadata' ), '6B.2: audit_only hides update_seo_metadata' );
	test_assert_true( ! $rt_audit['registry']->has( 'manage_woocommerce_seo' ), '6B.2: audit_only hides manage_woocommerce_seo' );

	$auth->set_client_context( 'profile_client', [ 'read_only', 'meta_write' ] );
	$blocked_call = ( new JsonRpc_Handler( $rt_audit['registry'], $auth ) )->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 99,
			'method'  => 'tools/call',
			'params'  => [ 'name' => 'update_seo_metadata', 'arguments' => [ 'post_id' => 7001, 'title' => 'X' ] ],
		]
	);
	test_assert_same( -32602, (int) ( $blocked_call['error']['code'] ?? 0 ), '6B.2: Calling tool outside active profile returns -32602' );

	$settings_now['tool_profile'] = 'seo_core';
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_now, false );
	$rt_core = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $rt_core['registry']->has( 'update_seo_metadata' ), '6B.2: seo_core enables update_seo_metadata' );
	test_assert_true( ! $rt_core['registry']->has( 'edit_elementor_text' ), '6B.2: seo_core hides edit_elementor_text' );
	test_assert_true( ! $rt_core['registry']->has( 'manage_woocommerce_seo' ), '6B.2: seo_core hides manage_woocommerce_seo' );

	$settings_now['tool_profile'] = 'ecommerce';
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_now, false );
	$rt_ecom = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $rt_ecom['registry']->has( 'manage_woocommerce_seo' ), '6B.2: ecommerce enables manage_woocommerce_seo' );
	test_assert_true( ! $rt_ecom['registry']->has( 'edit_elementor_text' ), '6B.2: ecommerce hides edit_elementor_text' );

	$settings_now['tool_profile'] = 'full';
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_now, false );
	$rt_full = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $rt_full['registry']->has( 'edit_elementor_text' ) && $rt_full['registry']->has( 'manage_woocommerce_seo' ), '6B.2: full enables all registered tools' );

	// =========================================================================
	// 3. OAuth Client Management, Config Generator & Endpoint Health UI
	// =========================================================================
	$oauth = new OAuth_Server();
	$cb    = 'https://claude.ai/api/mcp/auth_callback';
	$dcr   = $oauth->handle_register(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'client_name'                => 'Claude Desktop 6B',
					'redirect_uris'              => [ $cb ],
					'token_endpoint_auth_method' => 'none',
				]
			)
		)
	);
	$cid       = (string) ( $dcr->data['client_id'] ?? '' );
	$verifier  = 'wsmcp_6b_pkce_verifier_1234567890_abcdefghijklmnopqrstuvwxyz';
	$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );

	$authz_get = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $cid,
				'redirect_uri'          => $cb,
				'response_type'         => 'code',
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
			]
		)
	);
	$authz = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => wp_seo_mcp_test_oauth_get_auth_req_id( (string) $authz_get->data ),
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	$q = [];
	parse_str( (string) wp_parse_url( $authz->headers['Location'] ?? '', PHP_URL_QUERY ), $q );
	$tok = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => (string) ( $q['code'] ?? '' ),
					'redirect_uri'  => $cb,
					'client_id'     => $cid,
					'code_verifier' => $verifier,
				]
			)
		)
	);
	$access_tok = (string) ( $tok->data['access_token'] ?? '' );
	test_assert_true( '' !== $access_tok, '6B.3: OAuth token issued for DCR client' );

	$clients_list = OAuth_Server::list_clients();
	test_assert_same( 1, count( $clients_list ), '6B.3: list_clients returns 1 registered DCR client' );
	test_assert_same( 1, (int) ( $clients_list[0]['active_access_tokens'] ?? 0 ), '6B.3: list_clients counts 1 active access token' );

	// Add one expired access token and verify prune_expired_tokens removes only expired one.
	$at_store = get_option( OAuth_Server::ACCESS_TOKENS_OPTION_KEY, [] );
	$at_store[ hash( 'sha256', 'wsmcp_oa_expired_6b' ) ] = [
		'client_id'  => $cid,
		'user_id'    => 1,
		'scopes'     => [ 'read_only' ],
		'expires_at' => time() - 30,
	];
	update_option( OAuth_Server::ACCESS_TOKENS_OPTION_KEY, $at_store, false );
	$stats_before = OAuth_Server::get_token_stats();
	test_assert_same( 1, $stats_before['active_access'], '6B.3: get_token_stats reports 1 active access token' );
	test_assert_same( 1, $stats_before['expired_access'], '6B.3: get_token_stats reports 1 expired access token' );
	$pruned = OAuth_Server::prune_expired_tokens();
	test_assert_same( 1, $pruned['pruned_access'], '6B.3: prune_expired_tokens removes 1 expired access token' );

	// Render Overview, Connect, and Settings tabs (developer mode) and verify Health Check, JSON snippets, OAuth table, Tool Profile & CORS fields.
	$admin_page = new Settings_Page( null, null, null, static fn(): array => $rt_full );

	$_GET = [ 'tab' => 'overview', 'ui_mode' => 'developer' ];
	ob_start();
	$admin_page->render_page();
	$overview_html = (string) ob_get_clean();

	$_GET = [ 'tab' => 'connect', 'ui_mode' => 'developer' ];
	ob_start();
	$admin_page->render_page();
	$connect_html = (string) ob_get_clean();

	$_GET = [ 'tab' => 'settings', 'ui_mode' => 'developer' ];
	ob_start();
	$admin_page->render_page();
	$settings_html = (string) ob_get_clean();
	$_GET          = $prev_get;

	test_assert_true( false !== strpos( $overview_html, 'تست سلامت Endpoint و OAuth Discovery' ), '6B.3: Overview tab (developer mode) renders Endpoint Health Check card' );
	test_assert_true( false !== strpos( $connect_html, 'wsmcp-cfg-claude' ) && false !== strpos( $connect_html, 'wsmcp-cfg-cursor' ) && false !== strpos( $connect_html, 'wsmcp-cfg-gemini' ), '6B.3: Connect tab renders Claude, Cursor, and Gemini JSON config snippets' );
	test_assert_true( false !== strpos( $connect_html, 'Claude Desktop 6B' ), '6B.3: Connect tab (developer mode) displays registered OAuth client name' );
	test_assert_true( false !== strpos( $settings_html, 'name="tool_profile"' ) && false !== strpos( $settings_html, 'name="allowed_cors_origins"' ), '6B.3: Settings form (developer mode) exposes tool_profile and allowed_cors_origins controls' );

	// Revoke OAuth client and confirm Bearer token is immediately rejected.
	test_assert_true( OAuth_Server::revoke_client( $cid ), '6B.3: revoke_client removes client and tokens' );
	test_assert_same( 0, count( OAuth_Server::list_clients() ), '6B.3: list_clients is empty after revocation' );
	$GLOBALS['wp_test_current_user_id'] = 0;
	$revoked_perm = $auth->check_permission( new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $access_tok ] ) );
	test_assert_true( is_wp_error( $revoked_perm ), '6B.3: Bearer token of revoked client is rejected' );
}
