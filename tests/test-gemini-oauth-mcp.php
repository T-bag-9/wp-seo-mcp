<?php
declare(strict_types=1);

use WP_SEO_MCP\MCP\Rest_Controller;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\OAuth_Server;
use function WP_SEO_MCP\boot_mcp_runtime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_gemini_oauth_mcp_tests(): void {
	// Reset test state.
	$GLOBALS['wp_test_options']         = [];
	$GLOBALS['wp_test_transients']      = [];
	$GLOBALS['wp_test_users']           = [];
	$GLOBALS['wp_test_current_user_id'] = 0;
	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://kalaminst.ir';

	// Create admin (user 1) and subscriber (user 2).
	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true ],
	];
	$GLOBALS['wp_test_users'][2] = (object) [
		'ID'    => 2,
		'roles' => [ 'subscriber' ],
		'caps'  => [],
	];

	// Configure plugin enabled + legacy X-SEO-MCP-Key for backward-compat test.
	$legacy_key = 'wsmcp_legacy_regression_key_12345';
	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'        => true,
			'token_hash'     => hash( 'sha256', $legacy_key ),
			'bound_user_id'  => 1,
			'execution_mode' => 'read_only',
		]
	);

	$runtime      = boot_mcp_runtime( true );
	$auth         = $runtime['auth'];
	$handler      = $runtime['handler'];
	$rest         = $runtime['controller'];
	$registry     = $runtime['registry'];
	$oauth_server = $runtime['oauth_server'];

	// =========================================================================
	// 1. JSON-RPC 2.0 & MCP Streamable HTTP Compliance
	// =========================================================================
	$init_req = new WP_REST_Request(
		[ 'Content-Type' => 'application/json' ],
		wp_json_encode(
			[
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'initialize',
				'params'  => [ 'protocolVersion' => '2025-06-18' ],
			]
		)
	);
	$init_res = $rest->handle_post( $init_req );
	test_assert_same( 200, $init_res->status, 'initialize returns HTTP 200' );
	test_assert_same( '2025-06-18', $init_res->data['result']['protocolVersion'] ?? '', 'initialize negotiates protocolVersion' );
	test_assert_true( ! empty( $init_res->headers['Mcp-Session-Id'] ), 'initialize sets Mcp-Session-Id header' );
	test_assert_same( '*', $init_res->headers['Access-Control-Allow-Origin'] ?? '', 'CORS Allow-Origin header present' );
	test_assert_true( false !== strpos( $init_res->headers['Access-Control-Allow-Headers'] ?? '', 'Mcp-Session-Id' ), 'CORS Allow-Headers includes Mcp-Session-Id' );
	test_assert_true( false !== strpos( $init_res->headers['Access-Control-Allow-Headers'] ?? '', 'Authorization' ), 'CORS Allow-Headers includes Authorization' );
	test_assert_true( false !== strpos( $init_res->headers['Content-Type'] ?? '', 'application/json' ), 'Content-Type is application/json' );

	// notifications/initialized -> 202 Accepted.
	$notif_req = new WP_REST_Request(
		[],
		wp_json_encode( [ 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ] )
	);
	$notif_res = $rest->handle_post( $notif_req );
	test_assert_same( 202, $notif_res->status, 'notifications/initialized returns HTTP 202' );
	test_assert_same( null, $notif_res->data, 'notifications/initialized has empty body' );

	// ping -> 200.
	$ping_req = new WP_REST_Request(
		[],
		wp_json_encode( [ 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping' ] )
	);
	$ping_res = $rest->handle_post( $ping_req );
	test_assert_same( 200, $ping_res->status, 'ping returns HTTP 200' );
	test_assert_same( 2, $ping_res->data['id'] ?? 0, 'ping preserves request id' );

	// OPTIONS preflight -> 204.
	$opt_res = $rest->handle_options();
	test_assert_same( 204, $opt_res->status, 'OPTIONS preflight returns HTTP 204' );
	test_assert_same( '*', $opt_res->headers['Access-Control-Allow-Origin'] ?? '', 'OPTIONS includes CORS headers' );

	// Malformed JSON -> 400 + -32700.
	$bad_json_req = new WP_REST_Request( [], '{bad json' );
	$bad_json_res = $rest->handle_post( $bad_json_req );
	test_assert_same( 400, $bad_json_res->status, 'Malformed JSON returns HTTP 400' );
	test_assert_same( -32700, $bad_json_res->data['error']['code'] ?? 0, 'Malformed JSON returns -32700' );

	// Invalid params type -> -32602.
	$bad_params = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => 'not-an-object' ] );
	test_assert_same( -32602, $bad_params['error']['code'] ?? 0, 'Non-object params returns -32602' );

	// Unknown method -> -32601.
	$unknown_m = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'nonexistent/method' ] );
	test_assert_same( -32601, $unknown_m['error']['code'] ?? 0, 'Unknown method returns -32601' );

	// =========================================================================
	// 2. Tools Discovery (tools/list) & Safety Annotations
	// =========================================================================
	$tools_res = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list' ] );
	$tools     = $tools_res['result']['tools'] ?? [];
	test_assert_true( count( $tools ) >= 21, 'tools/list returns all registered tools' );

	$by_name = [];
	foreach ( $tools as $tool ) {
		$by_name[ $tool['name'] ] = $tool;
		test_assert_true( ! empty( $tool['name'] ) && ! empty( $tool['description'] ), "Tool {$tool['name']} has name & description" );
		test_assert_same( 'object', $tool['inputSchema']['type'] ?? '', "Tool {$tool['name']} inputSchema.type is object" );
		test_assert_true( array_key_exists( 'properties', $tool['inputSchema'] ), "Tool {$tool['name']} has inputSchema.properties" );
		test_assert_true( isset( $tool['inputSchema']['required'] ) && is_array( $tool['inputSchema']['required'] ), "Tool {$tool['name']} has explicit inputSchema.required array" );
		test_assert_true( isset( $tool['annotations']['readOnlyHint'] ) && is_bool( $tool['annotations']['readOnlyHint'] ), "Tool {$tool['name']} has bool readOnlyHint" );
		test_assert_true( isset( $tool['annotations']['destructiveHint'] ) && is_bool( $tool['annotations']['destructiveHint'] ), "Tool {$tool['name']} has bool destructiveHint" );
		test_assert_true( isset( $tool['annotations']['openWorldHint'] ) && is_bool( $tool['annotations']['openWorldHint'] ), "Tool {$tool['name']} has bool openWorldHint" );
	}

	foreach ( [ 'update_seo_metadata', 'update_media_alt', 'manage_404_and_redirects', 'manage_schema_graph', 'manage_seo_controls', 'edit_elementor_text', 'edit_gutenberg_blocks', 'manage_internal_links', 'manage_bulk_operations' ] as $mut_tool ) {
		test_assert_same( false, $by_name[ $mut_tool ]['annotations']['readOnlyHint'] ?? null, "{$mut_tool} has readOnlyHint=false" );
		test_assert_same( true, $by_name[ $mut_tool ]['annotations']['destructiveHint'] ?? null, "{$mut_tool} has destructiveHint=true" );
	}

	foreach ( [ 'audit_posts_seo', 'diagnose_page', 'audit_schema_markup', 'audit_indexability_conflicts' ] as $ro_tool ) {
		test_assert_same( true, $by_name[ $ro_tool ]['annotations']['readOnlyHint'] ?? null, "{$ro_tool} has readOnlyHint=true" );
		test_assert_same( false, $by_name[ $ro_tool ]['annotations']['destructiveHint'] ?? null, "{$ro_tool} has destructiveHint=false" );
	}

	// =========================================================================
	// 3. OAuth 2.1 Discovery, DCR, PKCE S256 & WWW-Authenticate
	// =========================================================================
	$prm = $oauth_server->get_protected_resource_metadata();
	test_assert_same( 'https://kalaminst.ir/wp-json/seo-mcp/v1/mcp', $prm['resource'] ?? '', 'RFC 9728 resource matches MCP endpoint' );
	test_assert_same( [ 'https://kalaminst.ir/wp-json/seo-mcp/v1/oauth' ], $prm['authorization_servers'] ?? [], 'RFC 9728 authorization_servers matches issuer' );

	$asm = $oauth_server->get_authorization_server_metadata();
	test_assert_same( 'https://kalaminst.ir/wp-json/seo-mcp/v1/oauth', $asm['issuer'] ?? '', 'RFC 8414 issuer matches path-scoped OAuth base' );
	test_assert_same( 'https://kalaminst.ir/wp-json/seo-mcp/v1/oauth/register', $asm['registration_endpoint'] ?? '', 'RFC 8414 registration_endpoint matches' );
	test_assert_same( [ 'S256' ], $asm['code_challenge_methods_supported'] ?? [], 'RFC 8414 supports S256 PKCE' );

	// 401 WWW-Authenticate header check.
	$unauth_req = new WP_REST_Request( [], '', 'POST', '/seo-mcp/v1/mcp' );
	$perm       = $auth->check_permission( $unauth_req );
	test_assert_true( is_wp_error( $perm ) && 401 === ( $perm->get_error_data()['status'] ?? 0 ), 'Unauthenticated request returns 401 WP_Error' );
	$err_resp = $rest->filter_rest_post_dispatch( new WP_REST_Response( [ 'code' => 'mcp_missing_token' ], 401 ), null, $unauth_req );
	test_assert_same(
		'Bearer resource_metadata="https://kalaminst.ir/.well-known/oauth-protected-resource/wp-json/seo-mcp/v1/mcp"',
		$err_resp->headers['WWW-Authenticate'] ?? '',
		'401 response includes path-scoped WWW-Authenticate resource_metadata header'
	);

	// DCR validation: reject missing/insecure redirect_uris.
	$bad_dcr = $oauth_server->handle_register(
		new WP_REST_Request( [], wp_json_encode( [ 'redirect_uris' => [ 'http://evil.example.com/cb' ] ] ) )
	);
	test_assert_same( 400, $bad_dcr->status, 'DCR rejects non-HTTPS non-localhost redirect_uri' );

	// DCR success.
	$redirect_uri = 'https://gemini.google.com/oauth/callback';
	$dcr_res      = $oauth_server->handle_register(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'client_name'                => 'Gemini Apps Developer Mode',
					'redirect_uris'              => [ $redirect_uri ],
					'token_endpoint_auth_method' => 'none',
				]
			)
		)
	);
	test_assert_same( 201, $dcr_res->status, 'DCR returns 201 Created' );
	$client_id = (string) ( $dcr_res->data['client_id'] ?? '' );
	test_assert_true( '' !== $client_id, 'DCR returns generated client_id' );

	// PKCE pair.
	$code_verifier  = str_repeat( 'aB3dE5fG7hI9jK1lM3nO5pQ7rS9tU1vW3xY5zA7bC9d', 1 );
	$code_challenge = rtrim( strtr( base64_encode( hash( 'sha256', $code_verifier, true ) ), '+/', '-_' ), '=' );

	// Unauthenticated user on /oauth/authorize -> 302 to login.
	$GLOBALS['wp_test_current_user_id'] = 0;
	$unauth_authz = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
				'state'                 => 'st_123',
			]
		)
	);
	test_assert_same( 302, $unauth_authz->status, 'Unauthenticated authorize redirects to login' );

	// Non-admin user -> 403.
	$GLOBALS['wp_test_current_user_id'] = 2;
	$sub_authz = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
			]
		)
	);
	test_assert_same( 403, $sub_authz->status, 'Non-admin user receives 403 on authorize' );

	// Admin GET consent UI -> 200 HTML.
	$GLOBALS['wp_test_current_user_id'] = 1;
	$consent_res = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
				'state'                 => 'st_123',
			]
		)
	);
	test_assert_same( 200, $consent_res->status, 'Admin GET authorize returns 200 consent UI' );
	test_assert_true( false !== strpos( (string) $consent_res->data, 'Gemini Apps Developer Mode' ), 'Consent UI displays client name' );

	$auth_req_id_1 = wp_seo_mcp_test_oauth_get_auth_req_id( (string) $consent_res->data );
	test_assert_true( '' !== $auth_req_id_1, 'Consent UI embeds server-bound auth_req_id' );

	// Admin POST approve -> 302 with code & state.
	$approve_res = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $auth_req_id_1,
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 302, $approve_res->status, 'Admin POST approve redirects with 302' );
	$loc_query = [];
	parse_str( (string) wp_parse_url( $approve_res->headers['Location'] ?? '', PHP_URL_QUERY ), $loc_query );
	$auth_code = (string) ( $loc_query['code'] ?? '' );
	test_assert_true( '' !== $auth_code && 'st_123' === ( $loc_query['state'] ?? '' ), 'Redirect contains authorization code and state' );

	// Wrong PKCE verifier -> 400 invalid_grant (and consumes code).
	$bad_pkce_res = $oauth_server->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => $auth_code,
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $client_id,
					'code_verifier' => str_repeat( 'wrongverifier12345678901234567890123456789012', 1 ),
				]
			)
		)
	);
	test_assert_same( 400, $bad_pkce_res->status, 'Wrong PKCE code_verifier returns 400' );

	// Issue fresh code for valid token exchange (GET consent -> POST approve).
	$consent_res2  = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
			]
		)
	);
	$auth_req_id_2 = wp_seo_mcp_test_oauth_get_auth_req_id( (string) $consent_res2->data );
	$approve_res2  = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $auth_req_id_2,
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	$loc_q2 = [];
	parse_str( (string) wp_parse_url( $approve_res2->headers['Location'] ?? '', PHP_URL_QUERY ), $loc_q2 );
	$auth_code2 = (string) ( $loc_q2['code'] ?? '' );

	$tok_res = $oauth_server->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => $auth_code2,
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $client_id,
					'code_verifier' => $code_verifier,
				]
			)
		)
	);
	test_assert_same( 200, $tok_res->status, 'Valid PKCE exchange returns HTTP 200' );
	$access_token  = (string) ( $tok_res->data['access_token'] ?? '' );
	$refresh_token = (string) ( $tok_res->data['refresh_token'] ?? '' );
	test_assert_same( 'Bearer', $tok_res->data['token_type'] ?? '', 'Token type is Bearer' );
	test_assert_true( '' !== $access_token && '' !== $refresh_token, 'Access and refresh tokens issued' );

	// Replay check: same code cannot be reused.
	$replay_res = $oauth_server->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => $auth_code2,
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $client_id,
					'code_verifier' => $code_verifier,
				]
			)
		)
	);
	test_assert_same( 400, $replay_res->status, 'Authorization code cannot be replayed' );

	// Authenticate /mcp with OAuth Bearer token.
	$GLOBALS['wp_test_current_user_id'] = 0;
	$bearer_req = new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $access_token ] );
	test_assert_true( true === $auth->check_permission( $bearer_req ), 'OAuth Bearer token authenticates MCP request' );
	test_assert_same( $client_id, $auth->get_current_client_id(), 'Auth sets OAuth client_id context' );

	// Refresh token rotation.
	$ref_res = $oauth_server->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'refresh_token',
					'refresh_token' => $refresh_token,
					'client_id'     => $client_id,
				]
			)
		)
	);
	test_assert_same( 200, $ref_res->status, 'Refresh token grant returns HTTP 200' );
	$new_access = (string) ( $ref_res->data['access_token'] ?? '' );
	test_assert_true( '' !== $new_access && $new_access !== $access_token, 'Refresh token issues new access_token' );

	// Legacy X-SEO-MCP-Key still works.
	$legacy_req = new WP_REST_Request( [ 'X-SEO-MCP-Key' => $legacy_key ] );
	test_assert_true( true === $auth->check_permission( $legacy_req ), 'Legacy X-SEO-MCP-Key header still authenticates' );

	// =========================================================================
	// 4. OAuth 2.1 Edge Cases: Client Secret, Expiry, Client Mismatch & Scope
	// =========================================================================
	$sec_dcr = $oauth_server->handle_register(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'client_name'                => 'Confidential OAuth Client',
					'redirect_uris'              => [ $redirect_uri ],
					'token_endpoint_auth_method' => 'client_secret_post',
				]
			)
		)
	);
	test_assert_same( 201, $sec_dcr->status, 'Confidential client DCR returns 201' );
	$sec_client_id     = (string) ( $sec_dcr->data['client_id'] ?? '' );
	$sec_client_secret = (string) ( $sec_dcr->data['client_secret'] ?? '' );
	test_assert_true( '' !== $sec_client_id && '' !== $sec_client_secret, 'Confidential client receives client_secret' );

	$GLOBALS['wp_test_current_user_id'] = 1;
	$sec_get = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $sec_client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
				'scope'                 => 'read_only',
			]
		)
	);
	$sec_req_id = wp_seo_mcp_test_oauth_get_auth_req_id( (string) $sec_get->data );
	$sec_authz  = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $sec_req_id,
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	$sec_q = [];
	parse_str( (string) wp_parse_url( $sec_authz->headers['Location'] ?? '', PHP_URL_QUERY ), $sec_q );
	$sec_code = (string) ( $sec_q['code'] ?? '' );
	test_assert_true( '' !== $sec_code, 'Confidential client receives authorization code' );

	// Wrong client_secret -> 401 invalid_client.
	$wrong_sec_res = $oauth_server->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => $sec_code,
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $sec_client_id,
					'client_secret' => 'wrong_secret_value',
					'code_verifier' => $code_verifier,
				]
			)
		)
	);
	test_assert_same( 401, $wrong_sec_res->status, 'Wrong client_secret on token exchange returns 401' );
	test_assert_same( 'invalid_client', $wrong_sec_res->data['error'] ?? '', 'Wrong client_secret error code is invalid_client' );

	// Issue fresh code for confidential client with read_only scope.
	$sec_get2 = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $sec_client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
				'scope'                 => 'read_only',
			]
		)
	);
	$sec_req_id2 = wp_seo_mcp_test_oauth_get_auth_req_id( (string) $sec_get2->data );
	$sec_authz2  = $oauth_server->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $sec_req_id2,
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	$sec_q2 = [];
	parse_str( (string) wp_parse_url( $sec_authz2->headers['Location'] ?? '', PHP_URL_QUERY ), $sec_q2 );
	$sec_code2 = (string) ( $sec_q2['code'] ?? '' );

	$sec_tok_res = $oauth_server->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => $sec_code2,
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $sec_client_id,
					'client_secret' => $sec_client_secret,
					'code_verifier' => $code_verifier,
				]
			)
		)
	);
	test_assert_same( 200, $sec_tok_res->status, 'Valid confidential client token exchange returns 200' );
	$ro_access_token = (string) ( $sec_tok_res->data['access_token'] ?? '' );
	$ro_ref_token    = (string) ( $sec_tok_res->data['refresh_token'] ?? '' );
	test_assert_same( 'read_only', $sec_tok_res->data['scope'] ?? '', 'Token preserves requested read_only scope' );

	// read_only token allowed on read tool, blocked (-32003) on meta_write tool.
	$GLOBALS['wp_test_current_user_id'] = 0;
	$ro_bearer = new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $ro_access_token ] );
	test_assert_true( true === $auth->check_permission( $ro_bearer ), 'read_only OAuth token passes REST permission check' );

	$ro_read_call = $handler->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 10,
			'method'  => 'tools/call',
			'params'  => [
				'name'      => 'audit_posts_seo',
				'arguments' => [ 'per_page' => 1 ],
			],
		]
	);
	test_assert_true( ! isset( $ro_read_call['error'] ), 'read_only OAuth token can invoke read_only tool' );

	$ro_write_call = $handler->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 11,
			'method'  => 'tools/call',
			'params'  => [
				'name'      => 'update_seo_metadata',
				'arguments' => [ 'post_id' => 1, 'title' => 'Test Title' ],
			],
		]
	);
	test_assert_same( -32003, $ro_write_call['error']['code'] ?? 0, 'read_only OAuth token is rejected with -32003 on meta_write tool' );

	// Refresh token rejected when client_id does not match.
	$mismatch_ref = $oauth_server->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'refresh_token',
					'refresh_token' => $ro_ref_token,
					'client_id'     => $client_id,
				]
			)
		)
	);
	test_assert_same( 400, $mismatch_ref->status, 'refresh_token with mismatched client_id returns 400' );
	test_assert_same( 'invalid_grant', $mismatch_ref->data['error'] ?? '', 'refresh_token client mismatch returns invalid_grant' );

	// Expired refresh_token returns 400 invalid_grant.
	$expired_rt_raw  = 'wsmcp_oar_expired_test_token_123456';
	$expired_rt_hash = hash( 'sha256', $expired_rt_raw );
	$rt_store        = get_option( OAuth_Server::REFRESH_TOKENS_OPTION_KEY, [] );
	$rt_store[ $expired_rt_hash ] = [
		'client_id'  => $sec_client_id,
		'user_id'    => 1,
		'scopes'     => [ 'read_only' ],
		'expires_at' => time() - 60,
		'created_at' => time() - 3600,
	];
	update_option( OAuth_Server::REFRESH_TOKENS_OPTION_KEY, $rt_store, false );

	$expired_ref_res = $oauth_server->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'refresh_token',
					'refresh_token' => $expired_rt_raw,
					'client_id'     => $sec_client_id,
					'client_secret' => $sec_client_secret,
				]
			)
		)
	);
	test_assert_same( 400, $expired_ref_res->status, 'Expired refresh_token returns 400' );
	test_assert_same( 'invalid_grant', $expired_ref_res->data['error'] ?? '', 'Expired refresh_token error is invalid_grant' );

	// Expired access_token is rejected by Auth::check_permission.
	$expired_at_raw  = 'wsmcp_oa_expired_test_token_123456';
	$expired_at_hash = hash( 'sha256', $expired_at_raw );
	$at_store        = get_option( OAuth_Server::ACCESS_TOKENS_OPTION_KEY, [] );
	$at_store[ $expired_at_hash ] = [
		'client_id'  => $sec_client_id,
		'user_id'    => 1,
		'scopes'     => [ 'read_only' ],
		'expires_at' => time() - 10,
		'created_at' => time() - 3600,
	];
	update_option( OAuth_Server::ACCESS_TOKENS_OPTION_KEY, $at_store, false );

	$expired_bearer = new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $expired_at_raw ] );
	$expired_perm   = $auth->check_permission( $expired_bearer );
	test_assert_true( is_wp_error( $expired_perm ), 'Expired OAuth access_token is rejected with WP_Error' );

	// Disabled MCP server returns 503 server_disabled on OAuth endpoints.
	$cur_settings            = \WP_SEO_MCP\get_settings();
	$cur_settings['enabled'] = false;
	update_option( WP_SEO_MCP_OPTION_KEY, $cur_settings, false );
	$disabled_dcr = $oauth_server->handle_register(
		new WP_REST_Request( [], wp_json_encode( [ 'redirect_uris' => [ $redirect_uri ] ] ) )
	);
	test_assert_same( 503, $disabled_dcr->status, 'Disabled MCP server returns 503 on /oauth/register' );
	test_assert_same( 'server_disabled', $disabled_dcr->data['error'] ?? '', 'Disabled server error code is server_disabled' );
}
