<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\Rest_Controller;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_SEO_Controls;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission5_mcp_session_hybrid_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_post' => true ],
	];
	$GLOBALS['wp_test_posts'][5001] = new WP_Post(
		[
			'ID'          => 5001,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => 'Session Hybrid Post',
			'post_name'   => 'session-hybrid-post',
		]
	);

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'staging',
			'allowed_post_types' => [ 'post', 'page' ],
		],
		false
	);

	$adapter  = new Native_Adapter();
	$auth     = new Auth();
	$auth->set_client_context( 'cli_session_a', Auth::ALLOWED_SCOPES );
	wp_set_current_user( 1 );

	$guard    = new Guard( $auth );
	$logger   = new Audit_Logger( $adapter, $auth );
	$registry = new Tool_Registry();
	( new Tool_SEO_Controls( $guard, $logger ) )->register( $registry );
	$registry->register(
		'diagnose_page',
		'Mock diagnose_page tool for UI card session test',
		[ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ] ],
		static fn( array $a ): array => [
			'post_id' => (int) ( $a['post_id'] ?? 0 ),
			'url'     => 'https://example.com/session-hybrid-post/',
			'meta'    => [ 'seo_title' => 'Hybrid Session Title', 'meta_description' => 'Hybrid Session Desc' ],
		]
	);

	// Fresh handler per HTTP request (simulating stateless PHP HTTP workers).
	$make_rest = static function () use ( $registry, $auth ): Rest_Controller {
		return new Rest_Controller( $auth, new JsonRpc_Handler( $registry, $auth ) );
	};

	// =========================================================================
	// 1. Stateful Session Persistence Across Separate HTTP Requests
	// =========================================================================
	$rest_init = $make_rest();
	$init_res  = $rest_init->handle_post(
		new WP_REST_Request(
			[ 'Content-Type' => 'application/json' ],
			(string) wp_json_encode(
				[
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => 'initialize',
					'params'  => [
						'protocolVersion' => '2025-11-25',
						'capabilities'    => [
							'elicitation' => [ 'supported' => true ],
							'ui'          => [ 'supported' => true ],
						],
					],
				]
			)
		)
	);
	$sid = (string) ( $init_res->headers['Mcp-Session-Id'] ?? '' );
	test_assert_true( str_starts_with( $sid, 'wsmcp_sess_' ), 'M5.1: initialize issues Mcp-Session-Id header' );

	// New HTTP request with Mcp-Session-Id preserves client_supports_elicitation & client_supports_ui.
	$rest_call = $make_rest();
	$elicit_call = $rest_call->handle_post(
		new WP_REST_Request(
			[ 'Content-Type' => 'application/json', 'Mcp-Session-Id' => $sid ],
			(string) wp_json_encode(
				[
					'jsonrpc' => '2.0',
					'id'      => 2,
					'method'  => 'tools/call',
					'params'  => [
						'name'      => 'manage_seo_controls',
						'arguments' => [ 'action' => 'set_robots', 'post_id' => 5001, 'directives' => [ 'noindex' ] ],
					],
				]
			)
		)
	);
	test_assert_same( 'elicitation_required', $elicit_call->data['result']['_meta']['elicitation']['status'] ?? '', 'M5.2: Elicitation capability persists across separate HTTP request with Mcp-Session-Id' );

	$rest_ui = $make_rest();
	$ui_call = $rest_ui->handle_post(
		new WP_REST_Request(
			[ 'Content-Type' => 'application/json', 'Mcp-Session-Id' => $sid ],
			(string) wp_json_encode(
				[
					'jsonrpc' => '2.0',
					'id'      => 3,
					'method'  => 'tools/call',
					'params'  => [ 'name' => 'diagnose_page', 'arguments' => [ 'post_id' => 5001 ] ],
				]
			)
		)
	);
	test_assert_same( 'serp_preview', $ui_call->data['result']['_meta']['ui']['type'] ?? '', 'M5.3: UI card capability persists across separate HTTP request without _include_ui' );

	// =========================================================================
	// 2. Actor Isolation: Another Client Cannot Load Session State
	// =========================================================================
	$auth_other = new Auth();
	$auth_other->set_client_context( 'cli_session_b', Auth::ALLOWED_SCOPES );
	$rest_other = new Rest_Controller( $auth_other, new JsonRpc_Handler( $registry, $auth_other ) );
	$other_call = $rest_other->handle_post(
		new WP_REST_Request(
			[ 'Content-Type' => 'application/json', 'Mcp-Session-Id' => $sid ],
			(string) wp_json_encode(
				[
					'jsonrpc' => '2.0',
					'id'      => 4,
					'method'  => 'tools/call',
					'params'  => [ 'name' => 'diagnose_page', 'arguments' => [ 'post_id' => 5001 ] ],
				]
			)
		)
	);
	test_assert_true( empty( $other_call->data['result']['_meta']['ui'] ), 'M5.4: Session state is isolated to owning client/user actor' );

	// =========================================================================
	// 3. Stateless Mode Works Without Mcp-Session-Id
	// =========================================================================
	$rest_stateless = $make_rest();
	$stateless_call = $rest_stateless->handle_post(
		new WP_REST_Request(
			[ 'Content-Type' => 'application/json' ],
			(string) wp_json_encode(
				[
					'jsonrpc' => '2.0',
					'id'      => 5,
					'method'  => 'tools/call',
					'params'  => [ 'name' => 'diagnose_page', 'arguments' => [ 'post_id' => 5001 ] ],
				]
			)
		)
	);
	test_assert_same( 200, $stateless_call->status, 'M5.5: Stateless request without Mcp-Session-Id succeeds with 200' );
	test_assert_true( empty( $stateless_call->headers['Mcp-Session-Id'] ), 'M5.6: Non-initialize stateless request does not invent Mcp-Session-Id' );
	test_assert_true( empty( $stateless_call->data['result']['_meta']['ui'] ), 'M5.7: Stateless request defaults to no UI card unless _include_ui is passed' );

	// =========================================================================
	// 4. DELETE Terminates Stored Session
	// =========================================================================
	$rest_del = $make_rest();
	$del_res  = $rest_del->handle_delete( new WP_REST_Request( [ 'Mcp-Session-Id' => $sid ], '', 'DELETE' ) );
	test_assert_same( 204, $del_res->status, 'M5.8: DELETE returns 204 No Content' );
	test_assert_same( $sid, $del_res->headers['Mcp-Session-Id'] ?? '', 'M5.9: DELETE echoes Mcp-Session-Id' );

	$rest_after_del = $make_rest();
	$after_del_call = $rest_after_del->handle_post(
		new WP_REST_Request(
			[ 'Content-Type' => 'application/json', 'Mcp-Session-Id' => $sid ],
			(string) wp_json_encode(
				[
					'jsonrpc' => '2.0',
					'id'      => 6,
					'method'  => 'tools/call',
					'params'  => [ 'name' => 'diagnose_page', 'arguments' => [ 'post_id' => 5001 ] ],
				]
			)
		)
	);
	test_assert_true( empty( $after_del_call->data['result']['_meta']['ui'] ), 'M5.10: Terminated session no longer restores prior negotiated capabilities' );
}
