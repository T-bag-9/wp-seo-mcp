<?php
declare(strict_types=1);

use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\OAuth_Server;
use function WP_SEO_MCP\boot_mcp_runtime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_batch1_oauth_hardening_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_post' => true ],
	];
	$GLOBALS['wp_test_users'][10] = (object) [
		'ID'    => 10,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_post' => true ],
	];

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'             => true,
			'bound_user_id'       => 1,
			'execution_mode'      => 'staging',
			'trust_proxy_headers' => false,
		]
	);

	$runtime = boot_mcp_runtime( true );
	$auth    = $runtime['auth'];
	$handler = $runtime['handler'];
	$oauth   = $runtime['oauth_server'];

	$redirect_uri    = 'https://gemini.google.com/oauth/callback';
	$redirect_uri_2  = 'https://claude.ai/oauth/callback';
	$code_verifier   = 'wsmcp_batch1_pkce_verifier_1234567890_abcdefghijklmnop';
	$code_challenge  = rtrim( strtr( base64_encode( hash( 'sha256', $code_verifier, true ) ), '+/', '-_' ), '=' );
	$code_challenge2 = rtrim( strtr( base64_encode( hash( 'sha256', $code_verifier . '_other', true ) ), '+/', '-_' ), '=' );

	$start_consent = static function ( array $get_params ) use ( $oauth ): array {
		$get_res = $oauth->handle_authorize(
			new WP_REST_Request( [], '', 'GET', '/seo-mcp/v1/oauth/authorize', $get_params )
		);
		return [
			'response'    => $get_res,
			'auth_req_id' => wp_seo_mcp_test_oauth_get_auth_req_id( (string) $get_res->data ),
		];
	};

	// =========================================================================
	// 1. F-01: DCR Rate Limiting & Reverse-Proxy X-Forwarded-For Spoofing
	// =========================================================================
	$_SERVER['REMOTE_ADDR']          = '198.51.100.25';
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.1';

	$settings_proxy = get_option( WP_SEO_MCP_OPTION_KEY );
	$settings_proxy['trust_proxy_headers'] = true;
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_proxy, false );

	test_assert_same( '198.51.100.25', $oauth->resolve_client_ip(), 'B1.1: X-Forwarded-For ignored when REMOTE_ADDR is not in trusted proxies' );

	for ( $i = 1; $i <= OAuth_Server::DCR_RATE_LIMIT_MAX; $i++ ) {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.' . $i;
		$r = $oauth->handle_register(
			new WP_REST_Request(
				[],
				wp_json_encode( [ 'client_name' => 'Spoof Test ' . $i, 'redirect_uris' => [ $redirect_uri ] ] )
			)
		);
		test_assert_same( 201, $r->status, "B1.2: DCR request #{$i} succeeds within rate limit" );
	}

	$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
	$blocked = $oauth->handle_register(
		new WP_REST_Request(
			[],
			wp_json_encode( [ 'client_name' => 'Spoof Over Limit', 'redirect_uris' => [ $redirect_uri ] ] )
		)
	);
	test_assert_same( 429, $blocked->status, 'B1.3: 11th DCR request from same REMOTE_ADDR returns 429 despite spoofed X-Forwarded-For' );
	test_assert_same( 'too_many_requests', $blocked->data['error'] ?? '', 'B1.4: 429 error code is too_many_requests' );

	add_filter(
		'wp_seo_mcp_trusted_proxies',
		static fn( array $proxies ): array => [ '10.0.0.0/8', '172.16.0.10' ]
	);
	$_SERVER['REMOTE_ADDR']          = '10.24.0.5';
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.9.9, 198.51.100.77, 172.16.0.10';
	test_assert_same( '198.51.100.77', $oauth->resolve_client_ip(), 'B1.5: Trusted proxy resolution selects rightmost untrusted hop (anti-spoofing)' );
	$GLOBALS['wp_test_filters'] = [];

	// =========================================================================
	// 2. F-01: Zero-Eviction Capacity Handling at MAX_CLIENTS (100)
	// =========================================================================
	$_SERVER['REMOTE_ADDR'] = '198.51.100.88';
	$seeded_clients = [];
	for ( $i = 1; $i <= OAuth_Server::MAX_CLIENTS; $i++ ) {
		$cid = 'wsmcp_cli_seeded_' . $i;
		$seeded_clients[ $cid ] = [
			'client_id'                  => $cid,
			'client_secret_hash'         => '',
			'client_name'                => 'Seeded Client ' . $i,
			'redirect_uris'              => [ $redirect_uri, $redirect_uri_2 ],
			'grant_types'                => [ 'authorization_code', 'refresh_token' ],
			'response_types'             => [ 'code' ],
			'token_endpoint_auth_method' => 'none',
			'created_at'                 => time() - 200000,
		];
	}
	update_option( OAuth_Server::CLIENTS_OPTION_KEY, $seeded_clients, false );

	$cap_res = $oauth->handle_register(
		new WP_REST_Request(
			[],
			wp_json_encode( [ 'client_name' => 'Overflow Client', 'redirect_uris' => [ $redirect_uri ] ] )
		)
	);
	test_assert_same( 503, $cap_res->status, 'B1.6: DCR at MAX_CLIENTS capacity returns 503' );
	test_assert_same( 'temporarily_unavailable', $cap_res->data['error'] ?? '', 'B1.7: Capacity error code is temporarily_unavailable' );

	$clients_after = get_option( OAuth_Server::CLIENTS_OPTION_KEY, [] );
	test_assert_same( OAuth_Server::MAX_CLIENTS, count( $clients_after ), 'B1.8: Client count stays strictly at MAX_CLIENTS' );
	test_assert_true( isset( $clients_after['wsmcp_cli_seeded_1'] ), 'B1.9: Oldest existing client is preserved (never silently evicted)' );

	test_assert_true( OAuth_Server::revoke_client( 'wsmcp_cli_seeded_1' ), 'B1.10: Explicit admin revoke_client succeeds' );
	$after_revoke_res = $oauth->handle_register(
		new WP_REST_Request(
			[],
			wp_json_encode( [ 'client_name' => 'Post-Revoke Client', 'redirect_uris' => [ $redirect_uri, $redirect_uri_2 ] ] )
		)
	);
	test_assert_same( 201, $after_revoke_res->status, 'B1.11: Registration succeeds after explicit revocation frees capacity' );
	$valid_client_id = (string) ( $after_revoke_res->data['client_id'] ?? '' );

	// =========================================================================
	// 3. Redirect URI Hardening (OAuth 2.1 §2.3.1)
	// =========================================================================
	$frag_res = $oauth->handle_register(
		new WP_REST_Request( [], wp_json_encode( [ 'redirect_uris' => [ 'https://example.com/cb#fragment' ] ] ) )
	);
	test_assert_same( 400, $frag_res->status, 'B1.12: DCR rejects redirect_uri containing fragment' );

	$userinfo_res = $oauth->handle_register(
		new WP_REST_Request( [], wp_json_encode( [ 'redirect_uris' => [ 'https://user:pass@example.com/cb' ] ] ) )
	);
	test_assert_same( 400, $userinfo_res->status, 'B1.13: DCR rejects redirect_uri containing userinfo' );

	// =========================================================================
	// 4. F-02 + 1A: Scope Validation, Request Binding & Consent Integrity
	// =========================================================================
	$GLOBALS['wp_test_current_user_id'] = 1;

	// Unknown scope on GET -> 302 invalid_scope.
	$inv_scope_res = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $valid_client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
				'scope'                 => 'openid profile',
				'state'                 => 'st_inv',
			]
		)
	);
	test_assert_same( 302, $inv_scope_res->status, 'B1.14: Unknown scope returns 302 error redirect' );
	$inv_q = [];
	parse_str( (string) wp_parse_url( $inv_scope_res->headers['Location'] ?? '', PHP_URL_QUERY ), $inv_q );
	test_assert_same( 'invalid_scope', $inv_q['error'] ?? '', 'B1.15: Unknown scope error is invalid_scope' );
	test_assert_same( 'st_inv', $inv_q['state'] ?? '', 'B1.16: Unknown scope redirect preserves state' );

	// Mixed valid + unknown scope on GET -> 302 invalid_scope.
	$mixed_scope_res = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $valid_client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
				'scope'                 => 'read_only bogus_scope',
			]
		)
	);
	$mix_q = [];
	parse_str( (string) wp_parse_url( $mixed_scope_res->headers['Location'] ?? '', PHP_URL_QUERY ), $mix_q );
	test_assert_same( 'invalid_scope', $mix_q['error'] ?? '', 'B1.17: Mixed valid + unknown scope is rejected with invalid_scope' );

	// POST without auth_req_id -> rejected with 400 invalid_request.
	$no_binding_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'client_id'             => $valid_client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => 'code',
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 400, $no_binding_post->status, 'B1.18: POST without server-bound auth_req_id is rejected (400)' );

	// Consent UI displays exact resolved scopes, embeds auth_req_id, omits raw hidden OAuth params.
	$explicit_get  = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only meta_write',
			'state'                 => 'st_exp',
		]
	);
	$html_explicit = (string) $explicit_get['response']->data;
	test_assert_true( str_contains( $html_explicit, '<code>read_only</code>' ) && str_contains( $html_explicit, '<code>meta_write</code>' ), 'B1.19: Consent HTML displays exact requested scopes' );
	test_assert_true( ! str_contains( $html_explicit, '<code>technical_admin</code>' ), 'B1.20: Consent HTML does not offer unrequested technical_admin' );
	test_assert_true( ! str_contains( $html_explicit, 'Audit SEO, manage metadata, schema, and redirects' ), 'B1.21: Old hardcoded consent permissions string removed' );
	test_assert_true( '' !== $explicit_get['auth_req_id'], 'B1.22: Consent HTML embeds server-side auth_req_id' );

	// Cross-user submission of auth_req_id -> 403 access_denied (and does NOT consume user 1's request).
	$GLOBALS['wp_test_current_user_id'] = 10;
	$cross_user_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $explicit_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 403, $cross_user_post->status, 'B1.23: Different WordPress user cannot submit another user auth_req_id' );

	// User 1 narrows requested scopes (read_only + meta_write -> read_only only).
	$GLOBALS['wp_test_current_user_id'] = 1;
	$narrow_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $explicit_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 302, $narrow_post->status, 'B1.24: Narrowed scope consent succeeds with 302' );
	$nar_q = [];
	parse_str( (string) wp_parse_url( $narrow_post->headers['Location'] ?? '', PHP_URL_QUERY ), $nar_q );
	$nar_tok = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => (string) ( $nar_q['code'] ?? '' ),
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $valid_client_id,
					'code_verifier' => $code_verifier,
				]
			)
		)
	);
	test_assert_same( 'read_only', $nar_tok->data['scope'] ?? '', 'B1.25: Admin narrowing grants strictly read_only' );

	// Reusing the same auth_req_id -> 400 invalid_request (single-use binding).
	$reuse_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $explicit_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 400, $reuse_post->status, 'B1.26: Reused auth_req_id is rejected (single-use)' );

	// Manipulated redirect_uri during consent POST -> 400 invalid_request.
	$tamper_redir_get = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only',
		]
	);
	$tamper_redir_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $tamper_redir_get['auth_req_id'],
				'redirect_uri'          => $redirect_uri_2,
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 400, $tamper_redir_post->status, 'B1.27: Tampered redirect_uri in consent POST is rejected (400)' );

	// Manipulated code_challenge during consent POST -> 400 invalid_request.
	$tamper_pkce_get = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only',
		]
	);
	$tamper_pkce_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $tamper_pkce_get['auth_req_id'],
				'code_challenge'        => $code_challenge2,
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 400, $tamper_pkce_post->status, 'B1.28: Tampered code_challenge in consent POST is rejected (400)' );

	// Manipulated scope stripping (original scope=read_only, POST sends scope="") -> 400 invalid_request.
	$tamper_scope_get = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only',
		]
	);
	$tamper_scope_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $tamper_scope_get['auth_req_id'],
				'scope'                 => '',
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only', 'technical_admin' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 400, $tamper_scope_post->status, 'B1.29: Stripping scope hidden input in POST is rejected (400)' );

	// Scope escalation injection without touching scope field (client requested read_only, POST injects technical_admin) -> 400 invalid_scope.
	$inject_get = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only',
		]
	);
	$inject_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $inject_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only', 'technical_admin' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 400, $inject_post->status, 'B1.30: Injecting unrequested technical_admin in granted_scopes is rejected (400)' );
	test_assert_same( 'invalid_scope', $inject_post->data['error'] ?? '', 'B1.31: Out-of-bounds scope injection returns invalid_scope' );

	// Explicitly empty scope selection (_scope_form_submitted=1, all checkboxes unchecked) -> 302 access_denied (NEVER approves all!).
	$empty_sel_get = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only meta_write',
			'state'                 => 'st_empty',
		]
	);
	$empty_sel_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $empty_sel_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 302, $empty_sel_post->status, 'B1.32: Unchecking all scopes redirects with error' );
	$empty_q = [];
	parse_str( (string) wp_parse_url( $empty_sel_post->headers['Location'] ?? '', PHP_URL_QUERY ), $empty_q );
	test_assert_same( 'access_denied', $empty_q['error'] ?? '', 'B1.33: Explicitly empty scope selection returns access_denied (never approves all)' );

	// Expired auth_req_id -> 400 invalid_request.
	$exp_get     = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
		]
	);
	$exp_req_key = OAuth_Server::AUTH_REQ_TRANSIENT_PREFIX . hash( 'sha256', $exp_get['auth_req_id'] );
	$exp_stored  = get_transient( $exp_req_key );
	$exp_stored['created_at'] = time() - ( OAuth_Server::AUTH_REQ_TTL + 10 );
	set_transient( $exp_req_key, $exp_stored, OAuth_Server::AUTH_REQ_TTL );
	$exp_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $exp_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	test_assert_same( 400, $exp_post->status, 'B1.34: Expired auth_req_id is rejected (400)' );

	// Removing _scope_form_submitted hidden marker AND omitting granted_scopes MUST still return access_denied (never approve all!).
	$strip_marker_get = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only meta_write',
			'state'                 => 'st_strip',
		]
	);
	$strip_marker_post = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id' => $strip_marker_get['auth_req_id'],
				'decision'    => 'approve',
			]
		)
	);
	test_assert_same( 302, $strip_marker_post->status, 'B1.33b: Stripping _scope_form_submitted with empty selection redirects with error' );
	$strip_q = [];
	parse_str( (string) wp_parse_url( $strip_marker_post->headers['Location'] ?? '', PHP_URL_QUERY ), $strip_q );
	test_assert_same( 'access_denied', $strip_q['error'] ?? '', 'B1.33c: Removing _scope_form_submitted does NOT silently approve all scopes' );

	// Omitted scope defaults strictly to read_only when consent form submits default checked read_only.
	$omitted_get   = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
		]
	);
	$omitted_authz = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $omitted_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	$om_q = [];
	parse_str( (string) wp_parse_url( $omitted_authz->headers['Location'] ?? '', PHP_URL_QUERY ), $om_q );
	$om_tok = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => (string) ( $om_q['code'] ?? '' ),
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $valid_client_id,
					'code_verifier' => $code_verifier,
				]
			)
		)
	);
	test_assert_same( 'read_only', $om_tok->data['scope'] ?? '', 'B1.35: Omitted scope defaults strictly to read_only' );

	$GLOBALS['wp_test_current_user_id'] = 0;
	test_assert_true( true === $auth->check_permission( new WP_REST_Request( [ 'Authorization' => 'Bearer ' . (string) $om_tok->data['access_token'] ] ) ), 'B1.36: Omitted-scope token authenticates' );
	$om_write = $handler->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 101,
			'method'  => 'tools/call',
			'params'  => [ 'name' => 'update_seo_metadata', 'arguments' => [ 'post_id' => 1, 'title' => 'Blocked' ] ],
		]
	);
	test_assert_same( -32003, $om_write['error']['code'] ?? 0, 'B1.37: Omitted-scope token blocked on meta_write tool' );

	// Omitted scope with explicit admin opt-in via granted_scopes[].
	$GLOBALS['wp_test_current_user_id'] = 1;
	$optin_get   = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
		]
	);
	$optin_authz = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $optin_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only', 'meta_write' ],
				'decision'              => 'approve',
			]
		)
	);
	$opt_q = [];
	parse_str( (string) wp_parse_url( $optin_authz->headers['Location'] ?? '', PHP_URL_QUERY ), $opt_q );
	$opt_tok = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => (string) ( $opt_q['code'] ?? '' ),
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $valid_client_id,
					'code_verifier' => $code_verifier,
				]
			)
		)
	);
	test_assert_same( 'read_only meta_write', $opt_tok->data['scope'] ?? '', 'B1.38: Explicit admin opt-in grants read_only + meta_write without technical_admin' );

	// =========================================================================
	// 5. F-03: Deleted WordPress User Access & Refresh Token Rejection
	// =========================================================================
	$GLOBALS['wp_test_current_user_id'] = 10;
	$u10_get   = $start_consent(
		[
			'client_id'             => $valid_client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only',
		]
	);
	$u10_authz = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'POST',
			'/seo-mcp/v1/oauth/authorize',
			[],
			[
				'auth_req_id'           => $u10_get['auth_req_id'],
				'_scope_form_submitted' => '1',
				'granted_scopes'        => [ 'read_only' ],
				'decision'              => 'approve',
			]
		)
	);
	$u10_q = [];
	parse_str( (string) wp_parse_url( $u10_authz->headers['Location'] ?? '', PHP_URL_QUERY ), $u10_q );
	$u10_tok = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => (string) ( $u10_q['code'] ?? '' ),
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $valid_client_id,
					'code_verifier' => $code_verifier,
				]
			)
		)
	);
	$u10_at = (string) ( $u10_tok->data['access_token'] ?? '' );
	$u10_rt = (string) ( $u10_tok->data['refresh_token'] ?? '' );

	unset( $GLOBALS['wp_test_users'][10] );
	$GLOBALS['wp_test_current_user_id'] = 0;

	$del_perm = $auth->check_permission( new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $u10_at ] ) );
	test_assert_error_code( 'mcp_invalid_user', $del_perm, 'B1.39: Deleted OAuth user access token rejected with mcp_invalid_user (no bound_user_id fallback)' );
	test_assert_same( 0, get_current_user_id(), 'B1.40: Deleted OAuth user does not switch current user to bound_user_id' );

	$del_ref = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'refresh_token',
					'refresh_token' => $u10_rt,
					'client_id'     => $valid_client_id,
				]
			)
		)
	);
	test_assert_same( 400, $del_ref->status, 'B1.41: Deleted OAuth user refresh token returns 400' );
	test_assert_same( 'invalid_grant', $del_ref->data['error'] ?? '', 'B1.42: Deleted OAuth user refresh error is invalid_grant' );

	$rt_after_del = get_option( OAuth_Server::REFRESH_TOKENS_OPTION_KEY, [] );
	$at_after_del = get_option( OAuth_Server::ACCESS_TOKENS_OPTION_KEY, [] );
	test_assert_true( ! isset( $rt_after_del[ hash( 'sha256', $u10_rt ) ] ), 'B1.43: Deleted user refresh token is revoked from storage' );
	test_assert_true( ! isset( $at_after_del[ hash( 'sha256', $u10_at ) ] ), 'B1.44: Deleted user access token is pruned from storage' );
	// Ensure user 1's tokens were NOT affected by user 10's revocation.
	test_assert_true( isset( $rt_after_del[ hash( 'sha256', (string) $opt_tok->data['refresh_token'] ) ] ), 'B1.45: Unrelated user 1 refresh token preserved during user 10 revocation' );

	// =========================================================================
	// 6. Lock Ownership, Stale Takeover & Shared Token Store Concurrency
	// =========================================================================
	$test_lock_key = OAuth_Server::LOCK_OPTION_PREFIX . 'ownership_test';
	$owner_a       = OAuth_Server::acquire_atomic_lock( $test_lock_key, 10, 0 );
	test_assert_true( is_string( $owner_a ) && str_contains( $owner_a, ':' ), 'B1.46: Worker A acquires owner-identified lock' );

	// Active lock blocks Worker B.
	$blocked_b = OAuth_Server::acquire_atomic_lock( $test_lock_key, 10, 0 );
	test_assert_same( null, $blocked_b, 'B1.47: Worker B cannot acquire active lock held by Worker A' );

	// Simulate Worker A TTL expiration -> Worker B takes over stale lock.
	$parts_a = explode( ':', (string) $owner_a, 2 );
	$GLOBALS['wp_test_options'][ $test_lock_key ] = ( time() - 5 ) . ':' . $parts_a[1];
	$owner_b = OAuth_Server::acquire_atomic_lock( $test_lock_key, 10, 0 );
	test_assert_true( is_string( $owner_b ) && $owner_b !== $owner_a, 'B1.48: Worker B atomically takes over expired stale lock with new owner token' );

	// Worker A resumes and attempts to commit or release -> MUST fail and MUST NOT overwrite or delete Worker B's lock!
	$writer_ran = false;
	$a_commit   = OAuth_Server::commit_under_verified_lock(
		$test_lock_key,
		(string) $owner_a,
		static function () use ( &$writer_ran ): void {
			$writer_ran = true;
		}
	);
	test_assert_same( false, $a_commit, 'B1.48b: Stalled Worker A commit_under_verified_lock aborts when Worker B owns lock' );
	test_assert_same( false, $writer_ran, 'B1.48c: Stalled Worker A write callback never executes after lease loss' );
	test_assert_same( true, OAuth_Server::assert_atomic_lock_held( $test_lock_key, (string) $owner_b ), 'B1.48d: Worker B assert_atomic_lock_held returns true' );

	$a_rel = OAuth_Server::release_atomic_lock( $test_lock_key, (string) $owner_a );
	test_assert_same( false, $a_rel, 'B1.49: Stalled Worker A release returns false (owner mismatch)' );
	test_assert_same( $owner_b, $GLOBALS['wp_test_options'][ $test_lock_key ] ?? null, 'B1.50: Worker B active lock remains intact after Worker A release attempt' );

	// Worker B releases its own lock -> succeeds.
	$b_rel = OAuth_Server::release_atomic_lock( $test_lock_key, (string) $owner_b );
	test_assert_same( true, $b_rel, 'B1.51: Worker B owner-verified release succeeds' );
	test_assert_true( ! array_key_exists( $test_lock_key, $GLOBALS['wp_test_options'] ), 'B1.52: Lock option cleanly deleted by true owner' );

	// Shared Token Store Lock: different-token refreshes preserve both pairs + grace replay works.
	$tokens_lock = OAuth_Server::LOCK_OPTION_PREFIX . 'tokens';
	$rt_one      = (string) ( $opt_tok->data['refresh_token'] ?? '' );
	$rt_two      = (string) ( $om_tok->data['refresh_token'] ?? '' );

	// Simulate stale token-store lock -> reclaimed atomically on refresh of rt_one.
	$GLOBALS['wp_test_options'][ $tokens_lock ] = ( time() - 5 ) . ':deadworker000000';
	$ref_one = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode( [ 'grant_type' => 'refresh_token', 'refresh_token' => $rt_one, 'client_id' => $valid_client_id ] )
		)
	);
	test_assert_same( 200, $ref_one->status, 'B1.53: Stale token-store lock reclaimed and rt_one rotation succeeds' );
	test_assert_true( ! array_key_exists( $tokens_lock, $GLOBALS['wp_test_options'] ), 'B1.54: Token-store lock cleanly released after rt_one rotation' );

	// Rotate second distinct refresh token (rt_two) -> both new pairs coexist in shared store.
	$ref_two = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode( [ 'grant_type' => 'refresh_token', 'refresh_token' => $rt_two, 'client_id' => $valid_client_id ] )
		)
	);
	test_assert_same( 200, $ref_two->status, 'B1.55: Second distinct refresh token rotation succeeds' );

	$at_store = get_option( OAuth_Server::ACCESS_TOKENS_OPTION_KEY, [] );
	$rt_store = get_option( OAuth_Server::REFRESH_TOKENS_OPTION_KEY, [] );
	test_assert_true( isset( $at_store[ hash( 'sha256', (string) $ref_one->data['access_token'] ) ] ), 'B1.56: rt_one new access_token preserved in shared store' );
	test_assert_true( isset( $at_store[ hash( 'sha256', (string) $ref_two->data['access_token'] ) ] ), 'B1.57: rt_two new access_token preserved in shared store' );
	test_assert_true( isset( $rt_store[ hash( 'sha256', (string) $ref_one->data['refresh_token'] ) ] ), 'B1.58: rt_one new refresh_token preserved in shared store' );
	test_assert_true( isset( $rt_store[ hash( 'sha256', (string) $ref_two->data['refresh_token'] ) ] ), 'B1.59: rt_two new refresh_token preserved in shared store' );

	// Same-token replay within 60s grace returns exact same rotated pair.
	$grace_one = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode( [ 'grant_type' => 'refresh_token', 'refresh_token' => $rt_one, 'client_id' => $valid_client_id ] )
		)
	);
	test_assert_same( 200, $grace_one->status, 'B1.60: Same-token grace replay returns 200' );
	test_assert_same( $ref_one->data['access_token'] ?? '', $grace_one->data['access_token'] ?? '', 'B1.61: Grace replay returns identical access_token' );
	test_assert_same( $ref_one->data['refresh_token'] ?? '', $grace_one->data['refresh_token'] ?? '', 'B1.62: Grace replay returns identical refresh_token' );

	// =========================================================================
	// 12. OAuth Consent Page Anti-Phishing (Redirect Domain + DCR Unverified Badge)
	// =========================================================================
	wp_set_current_user( 1 );
	update_option( OAuth_Server::CLIENTS_OPTION_KEY, [], false );
	$_SERVER['REMOTE_ADDR'] = '198.51.100.201';
	$evil_redirect          = 'https://evil-phish.example.net/steal-code';
	$phish_reg              = $oauth->handle_register(
		new WP_REST_Request(
			[],
			wp_json_encode( [ 'client_name' => 'Claude', 'redirect_uris' => [ $evil_redirect ] ] )
		)
	);
	test_assert_same( 201, $phish_reg->status, 'B1.63: DCR client spoofing name Claude registers' );
	$phish_cid     = (string) ( $phish_reg->data['client_id'] ?? '' );
	$phish_consent = $start_consent(
		[
			'client_id'             => $phish_cid,
			'redirect_uri'          => $evil_redirect,
			'response_type'         => 'code',
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => 'read_only',
		]
	);
	$phish_html = (string) ( $phish_consent['response']->data ?? '' );
	test_assert_same( 200, $phish_consent['response']->status, 'B1.64: Consent page renders 200 HTML for DCR client' );
	test_assert_true( false !== strpos( $phish_html, 'evil-phish.example.net' ), 'B1.65: Consent HTML prominently exposes redirect_uri host domain' );
	test_assert_true( false !== strpos( $phish_html, $evil_redirect ), 'B1.66: Consent HTML displays full redirect_uri' );
	test_assert_true( false !== strpos( $phish_html, 'Unverified Client (Dynamic Registration' ), 'B1.67: Consent HTML labels DCR client as Unverified' );
	test_assert_true( false !== strpos( $phish_html, 'Client names are self-declared and can be spoofed' ), 'B1.68: Consent HTML includes anti-phishing warning' );
}
