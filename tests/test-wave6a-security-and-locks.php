<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\RankMath_Adapter;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\Rest_Controller;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Mutations\Mutation_Bus;
use WP_SEO_MCP\Mutations\Mutation_Handler_Interface;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\OAuth_Server;

function run_wave6a_security_and_locks_tests(): void {
	wp_seo_mcp_test_reset();

	$settings = [
		'enabled'              => true,
		'bound_user_id'        => 1,
		'execution_mode'       => 'staging',
		'allowed_post_types'   => [ 'post', 'page' ],
		'rate_limit_per_min'   => 60,
		'allowed_cors_origins' => [],
	];
	update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'           => 1,
		'user_login'   => 'admin',
		'display_name' => 'Admin',
		'roles'        => [ 'administrator' ],
		'caps'         => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];
	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;

	// =========================================================================
	// 1. OAuth 2.1 Refresh Token Grace Period & Encrypted Grace Envelope
	// =========================================================================
	$oauth = new OAuth_Server();
	$cb    = 'https://claude.ai/api/mcp/auth_callback';
	$dcr   = $oauth->handle_register(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'client_name'                => 'Claude Web',
					'redirect_uris'              => [ $cb ],
					'token_endpoint_auth_method' => 'none',
				]
			)
		)
	);
	test_assert_same( 201, $dcr->status, '6A.1: DCR client registration succeeds' );
	$client_id = (string) ( $dcr->data['client_id'] ?? '' );

	$verifier  = 'wsmcp_pkce_verifier_1234567890_abcdefghijklmnopqrstuvwxyz';
	$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );

	$authz_get = $oauth->handle_authorize(
		new WP_REST_Request(
			[],
			'',
			'GET',
			'/seo-mcp/v1/oauth/authorize',
			[
				'client_id'             => $client_id,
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
	$code = (string) ( $q['code'] ?? '' );

	$tok = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'redirect_uri'  => $cb,
					'client_id'     => $client_id,
					'code_verifier' => $verifier,
				]
			)
		)
	);
	test_assert_same( 200, $tok->status, '6A.1: Initial PKCE exchange returns 200' );
	$rt1 = (string) ( $tok->data['refresh_token'] ?? '' );

	// First refresh rotates token.
	$ref1 = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'refresh_token',
					'refresh_token' => $rt1,
					'client_id'     => $client_id,
				]
			)
		)
	);
	test_assert_same( 200, $ref1->status, '6A.1: First refresh_token call returns 200' );
	$at2 = (string) ( $ref1->data['access_token'] ?? '' );
	$rt2 = (string) ( $ref1->data['refresh_token'] ?? '' );
	test_assert_true( '' !== $at2 && '' !== $rt2 && $rt2 !== $rt1, '6A.1: First refresh issues new access + refresh tokens' );

	// Stored grace entry must not contain plaintext tokens.
	$rt_store  = get_option( OAuth_Server::REFRESH_TOKENS_OPTION_KEY, [] );
	$rt1_hash  = hash( 'sha256', $rt1 );
	$rt1_entry = $rt_store[ $rt1_hash ] ?? null;
	test_assert_true( is_array( $rt1_entry ) && isset( $rt1_entry['grace_envelope'] ), '6A.1: Old refresh token retained temporarily with encrypted grace_envelope' );
	$serialized_entry = (string) wp_json_encode( $rt1_entry );
	test_assert_true( false === strpos( $serialized_entry, $at2 ) && false === strpos( $serialized_entry, $rt2 ), '6A.1: Grace entry does NOT store plaintext tokens' );

	// Concurrent/retry refresh with RT1 within 60s grace returns exact same AT2 + RT2.
	$ref_grace = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'refresh_token',
					'refresh_token' => $rt1,
					'client_id'     => $client_id,
				]
			)
		)
	);
	test_assert_same( 200, $ref_grace->status, '6A.1: Concurrent retry within grace period returns 200' );
	test_assert_same( $at2, (string) ( $ref_grace->data['access_token'] ?? '' ), '6A.1: Grace retry returns identical access_token' );
	test_assert_same( $rt2, (string) ( $ref_grace->data['refresh_token'] ?? '' ), '6A.1: Grace retry returns identical refresh_token' );

	// Mismatched client_id rejected cleanly.
	$ref_wrong_client = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'refresh_token',
					'refresh_token' => $rt1,
					'client_id'     => 'unknown_client_id',
				]
			)
		)
	);
	test_assert_same( 401, $ref_wrong_client->status, '6A.1: Unknown client rejected on refresh' );

	// Expire grace_until and verify RT1 is now rejected and purged.
	$rt_store[ $rt1_hash ]['grace_until'] = time() - 5;
	update_option( OAuth_Server::REFRESH_TOKENS_OPTION_KEY, $rt_store, false );
	$ref_expired_grace = $oauth->handle_token(
		new WP_REST_Request(
			[],
			wp_json_encode(
				[
					'grant_type'    => 'refresh_token',
					'refresh_token' => $rt1,
					'client_id'     => $client_id,
				]
			)
		)
	);
	test_assert_same( 400, $ref_expired_grace->status, '6A.1: Expired grace period returns 400' );
	test_assert_same( 'invalid_grant', $ref_expired_grace->data['error'] ?? '', '6A.1: Expired grace period returns invalid_grant' );
	$rt_store_after = get_option( OAuth_Server::REFRESH_TOKENS_OPTION_KEY, [] );
	test_assert_true( ! isset( $rt_store_after[ $rt1_hash ] ), '6A.1: Expired grace entry is deleted after rejection' );

	// =========================================================================
	// 2. Shared CORS Policy, allowed_cors_origins & DELETE Support
	// =========================================================================
	$auth    = new Auth();
	$handler = new JsonRpc_Handler( new Tool_Registry(), $auth );
	$rest    = new Rest_Controller( $auth, $handler );

	$default_cors = Auth::build_cors_headers();
	test_assert_same( '*', $default_cors['Access-Control-Allow-Origin'] ?? '', '6A.2: Empty allowed_cors_origins defaults to wildcard *' );
	test_assert_true( false !== strpos( $default_cors['Access-Control-Allow-Methods'] ?? '', 'DELETE' ), '6A.2: CORS Allow-Methods includes DELETE' );
	test_assert_true( false !== strpos( $default_cors['Access-Control-Allow-Headers'] ?? '', 'MCP-Protocol-Version' ), '6A.2: CORS Allow-Headers includes MCP-Protocol-Version' );

	$wp_cors_headers = $rest->filter_allowed_cors_headers( [ 'Content-Type' ] );
	test_assert_true( in_array( 'MCP-Protocol-Version', $wp_cors_headers, true ), '6A.2: WP filter_allowed_cors_headers includes MCP-Protocol-Version' );

	$settings['allowed_cors_origins'] = [ 'https://Claude.AI/', 'https://gemini.google.com/app' ];
	update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

	$_SERVER['HTTP_ORIGIN'] = 'https://claude.ai';
	$matched_cors           = Auth::build_cors_headers();
	test_assert_same( 'https://claude.ai', $matched_cors['Access-Control-Allow-Origin'] ?? '', '6A.2: Matching normalized origin is echoed' );
	test_assert_same( 'Origin', $matched_cors['Vary'] ?? '', '6A.2: Vary: Origin set when origin allowlist is active' );

	$_SERVER['HTTP_ORIGIN'] = 'https://evil.example.org';
	$blocked_cors           = Auth::build_cors_headers();
	test_assert_true( ! isset( $blocked_cors['Access-Control-Allow-Origin'] ), '6A.2: Disallowed origin receives no Access-Control-Allow-Origin header' );
	test_assert_same( 'Origin', $blocked_cors['Vary'] ?? '', '6A.2: Disallowed origin includes Vary: Origin' );

	// Filter override via wp_seo_mcp_allowed_cors_origins.
	add_filter(
		'wp_seo_mcp_allowed_cors_origins',
		static fn( array $origins ): array => array_merge( $origins, [ 'https://evil.example.org' ] )
	);
	$filtered_cors = Auth::build_cors_headers();
	test_assert_same( 'https://evil.example.org', $filtered_cors['Access-Control-Allow-Origin'] ?? '', '6A.2: wp_seo_mcp_allowed_cors_origins filter extends allowlist' );
	unset( $_SERVER['HTTP_ORIGIN'] );
	$GLOBALS['wp_test_filters'] = [];

	$del_resp = $rest->handle_delete( new WP_REST_Request( [ 'Mcp-Session-Id' => 'wsmcp_sess_abc' ], '', 'DELETE' ) );
	test_assert_same( 204, $del_resp->status, '6A.2: DELETE /mcp returns 204 No Content' );
	test_assert_same( 'wsmcp_sess_abc', $del_resp->headers['Mcp-Session-Id'] ?? '', '6A.2: DELETE /mcp echoes Mcp-Session-Id' );

	$get_resp = $rest->handle_get();
	test_assert_same( 405, $get_resp->status, '6A.2: GET /mcp returns 405 Method Not Allowed' );
	test_assert_same( 'POST, DELETE, OPTIONS', $get_resp->headers['Allow'] ?? '', '6A.2: GET 405 Allow header advertises POST, DELETE, OPTIONS' );

	// =========================================================================
	// 3. SQL locked_at Atomic Locking & Migration Cleanup
	// =========================================================================
	update_option( 'wp_seo_mcp_lock_timestamps', [ 1 => time() ], false );
	\WP_SEO_MCP\activate_plugin();
	test_assert_true( version_compare( WP_SEO_MCP_DB_VERSION, '1.9.0', '>=' ), '6A.3: WP_SEO_MCP_DB_VERSION >= 1.9.0' );
	test_assert_same( false, get_option( 'wp_seo_mcp_lock_timestamps', false ), '6A.3: activate_plugin cleans up legacy wp_seo_mcp_lock_timestamps option' );

	$logs_ddl = implode( "\n", $GLOBALS['wpdb']->last_ddl );
	test_assert_true( false !== strpos( $logs_ddl, 'locked_at datetime NULL DEFAULT NULL' ), '6A.3: seo_mcp_logs DDL contains locked_at column' );

	$GLOBALS['wp_test_posts'][6101] = new WP_Post( [ 'ID' => 6101, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Lock Post' ] );
	$adapter = new RankMath_Adapter();
	$adapter->update_field( 6101, 'title', 'Initial Lock Title' );
	$logger = new Audit_Logger( $adapter, $auth );

	$log_id = $logger->record( 'update_seo_metadata', 6101, 'seo:title', 'Initial Lock Title', 'Updated Lock Title', Audit_Logger::STATUS_PENDING );
	test_assert_true( true === $logger->apply_staged( $log_id ), '6A.3: apply_staged succeeds with SQL locked_at lock' );
	test_assert_same( false, get_option( 'wp_seo_mcp_lock_timestamps', false ), '6A.3: apply_staged does not touch wp_seo_mcp_lock_timestamps option' );
	$applied_row = $logger->get_log( $log_id );
	test_assert_true( null === ( $applied_row['locked_at'] ?? null ), '6A.3: locked_at is NULL after successful apply_staged' );

	// Verify exception in handler releases locked_at back to NULL and restores status.
	$crashing_bus = new Mutation_Bus(
		[
			new class implements Mutation_Handler_Interface {
				public function supports( string $field_key ): bool {
					return 'seo:title' === $field_key;
				}
				public function required_capability( int $post_id, string $field_key ): array {
					return [ 'cap' => 'edit_post', 'object_id' => $post_id ];
				}
				public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
					return hash( 'sha256', 'snap' );
				}
				public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
					throw new \RuntimeException( 'Crash inside apply' );
				}
				public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
					return true;
				}
			},
		]
	);
	$crash_logger = new Audit_Logger( $adapter, $auth, null, $crashing_bus );
	$crash_id     = $crash_logger->record( 'update_seo_metadata', 6101, 'seo:title', 'Updated Lock Title', 'Crash Title', Audit_Logger::STATUS_PENDING );
	$crash_res    = $crash_logger->apply_staged( $crash_id );
	test_assert_error_code( 'mcp_apply_exception', $crash_res, '6A.3: Exception returns mcp_apply_exception' );
	$crash_row = $crash_logger->get_log( $crash_id );
	test_assert_same( Audit_Logger::STATUS_PENDING, $crash_row['status'] ?? '', '6A.3: Crash restores status to pending' );
	test_assert_true( null === ( $crash_row['locked_at'] ?? null ), '6A.3: Crash clears locked_at to NULL' );
}
