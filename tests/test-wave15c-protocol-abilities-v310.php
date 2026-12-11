<?php
declare(strict_types=1);

use WP_SEO_MCP\MCP\Abilities_Bridge;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\Rest_Controller;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;

function run_wave15c_protocol_abilities_v310_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Official v3.1.0 Release Contract
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '3.1.0', '>=' ), '15C.1: WP_SEO_MCP_VERSION is >= 3.1.0' );
	$plugin_src = (string) file_get_contents( WP_SEO_MCP_FILE );
	test_assert_true( false !== strpos( $plugin_src, 'Version:     ' . WP_SEO_MCP_VERSION ), '15C.2: wp-seo-mcp.php header matches WP_SEO_MCP_VERSION' );

	// =========================================================================
	// 2. Protocol-Version Governance on JSON-RPC Batching
	// =========================================================================
	test_assert_true( JsonRpc_Handler::is_batch_allowed_for_version( null ), '15C.3: Batch allowed when header is omitted (legacy compat)' );
	test_assert_true( JsonRpc_Handler::is_batch_allowed_for_version( '' ), '15C.4: Batch allowed when header is empty string' );
	test_assert_true( JsonRpc_Handler::is_batch_allowed_for_version( '2024-11-05' ), '15C.5: Batch allowed on legacy MCP 2024-11-05' );
	test_assert_true( JsonRpc_Handler::is_batch_allowed_for_version( '2025-03-26' ), '15C.6: Batch allowed on legacy MCP 2025-03-26' );
	test_assert_true( ! JsonRpc_Handler::is_batch_allowed_for_version( '2025-06-18' ), '15C.7: Batch disallowed on MCP 2025-06-18' );
	test_assert_true( ! JsonRpc_Handler::is_batch_allowed_for_version( '2025-11-25' ), '15C.8: Batch disallowed on MCP 2025-11-25' );
	test_assert_true( ! JsonRpc_Handler::is_batch_allowed_for_version( '2026-07-28' ), '15C.9: Batch disallowed on future MCP 2026-07-28' );

	$registry = new Tool_Registry();
	$auth     = new Auth();
	$auth->set_client_context( 'tok_15c', Auth::ALLOWED_SCOPES );
	$handler = new JsonRpc_Handler( $registry, $auth );
	$rest    = new Rest_Controller( $auth, $handler );

	$batch_payload = [
		[ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ],
		[ 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping' ],
	];

	// Legacy header 2025-03-26 -> batch succeeds
	$legacy_req = new WP_REST_Request(
		[ 'MCP-Protocol-Version' => '2025-03-26' ],
		wp_json_encode( $batch_payload )
	);
	$legacy_res = $rest->handle_post( $legacy_req );
	test_assert_same( 200, $legacy_res->status, '15C.10: Legacy 2025-03-26 batch returns HTTP 200' );
	test_assert_same( 2, count( (array) $legacy_res->data ), '15C.10: Legacy 2025-03-26 batch returns 2 responses' );
	test_assert_same( '2025-03-26', $legacy_res->headers['MCP-Protocol-Version'] ?? '', '15C.10: Rest_Controller echoes MCP-Protocol-Version header' );

	// Modern header 2025-06-18 -> batch rejected with -32600
	$modern_req = new WP_REST_Request(
		[ 'MCP-Protocol-Version' => '2025-06-18' ],
		wp_json_encode( $batch_payload )
	);
	$modern_res = $rest->handle_post( $modern_req );
	test_assert_same( -32600, (int) ( $modern_res->data['error']['code'] ?? 0 ), '15C.11: MCP 2025-06-18 rejects JSON-RPC batch with -32600' );
	test_assert_true( false !== strpos( (string) ( $modern_res->data['error']['message'] ?? '' ), 'manage_bulk_operations' ), '15C.11: Rejection message points to manage_bulk_operations' );

	// Modern header 2025-11-25 -> batch rejected with -32600, single ping succeeds
	$v1125_batch_req = new WP_REST_Request(
		[ 'MCP-Protocol-Version' => '2025-11-25' ],
		wp_json_encode( $batch_payload )
	);
	$v1125_batch_res = $rest->handle_post( $v1125_batch_req );
	test_assert_same( -32600, (int) ( $v1125_batch_res->data['error']['code'] ?? 0 ), '15C.12: MCP 2025-11-25 rejects JSON-RPC batch with -32600' );

	$single_req = new WP_REST_Request(
		[ 'MCP-Protocol-Version' => '2025-11-25' ],
		wp_json_encode( [ 'jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping' ] )
	);
	$single_res = $rest->handle_post( $single_req );
	test_assert_same( 200, $single_res->status, '15C.13: Single JSON-RPC request works on MCP 2025-11-25' );
	test_assert_same( 7, $single_res->data['id'] ?? 0, '15C.13: Single request returns matching id=7' );
	test_assert_same( '2025-11-25', $single_res->headers['MCP-Protocol-Version'] ?? '', '15C.13: Single response echoes MCP-Protocol-Version' );

	// Initialize response echoes negotiated MCP-Protocol-Version & reports 3.1.0
	$init_req = new WP_REST_Request(
		[],
		wp_json_encode(
			[
				'jsonrpc' => '2.0',
				'id'      => 9,
				'method'  => 'initialize',
				'params'  => [ 'protocolVersion' => '2025-11-25' ],
			]
		)
	);
	$init_res = $rest->handle_post( $init_req );
	test_assert_same( '2025-11-25', $init_res->headers['MCP-Protocol-Version'] ?? '', '15C.14: Initialize response sets MCP-Protocol-Version header' );
	test_assert_same( WP_SEO_MCP_VERSION, $init_res->data['result']['serverInfo']['version'] ?? '', '15C.14: Initialize response reports active WP_SEO_MCP_VERSION' );

	// CORS exposes MCP-Protocol-Version
	$cors = Auth::build_cors_headers();
	test_assert_true( false !== strpos( $cors['Access-Control-Expose-Headers'] ?? '', 'MCP-Protocol-Version' ), '15C.15: CORS exposes MCP-Protocol-Version response header' );

	// =========================================================================
	// 3. WordPress Abilities API & WP MCP Adapter Full Compatibility
	// =========================================================================
	$GLOBALS['wp_test_abilities']          = [];
	$GLOBALS['wp_test_ability_categories'] = [];

	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		eval(
			'function wp_register_ability_category( string $slug, array $args ): void {
				$GLOBALS["wp_test_ability_categories"][ $slug ] = $args;
			}'
		);
	}
	if ( ! function_exists( 'wp_register_ability' ) ) {
		eval(
			'function wp_register_ability( string $name, array $args ): void {
				$GLOBALS["wp_test_abilities"][ $name ] = $args;
			}'
		);
	}

	$registry->register(
		'audit_posts_seo',
		'Read-only SEO audit tool',
		[ 'type' => 'object', 'properties' => [] ],
		static fn( array $args ): array => [ 'ok' => true ],
		[
			'readOnlyHint'    => true,
			'destructiveHint' => false,
			'idempotentHint'  => true,
		],
		'read_only'
	);
	$registry->register(
		'update_seo_metadata',
		'Safe SEO meta writer',
		[ 'type' => 'object', 'properties' => [] ],
		static fn( array $args ): array => [ 'updated' => true ],
		[
			'readOnlyHint'    => false,
			'destructiveHint' => true,
			'idempotentHint'  => true,
		],
		'meta_write'
	);

	$bridge = new Abilities_Bridge( $registry );
	$bridge->register();

	do_action( 'wp_abilities_api_categories_init' );
	do_action( 'wp_abilities_api_init' );

	test_assert_true( isset( $GLOBALS['wp_test_ability_categories'][ Abilities_Bridge::CATEGORY_SLUG ] ), '15C.16: Abilities_Bridge registers wp-seo-mcp ability category' );
	test_assert_same( 'WP SEO MCP', $GLOBALS['wp_test_ability_categories'][ Abilities_Bridge::CATEGORY_SLUG ]['label'] ?? '', '15C.16: Ability category label is WP SEO MCP' );

	$audit_ab  = $GLOBALS['wp_test_abilities']['wp-seo-mcp/audit-posts-seo'] ?? [];
	$update_ab = $GLOBALS['wp_test_abilities']['wp-seo-mcp/update-seo-metadata'] ?? [];

	test_assert_same( Abilities_Bridge::CATEGORY_SLUG, $audit_ab['category'] ?? '', '15C.17: Ability uses registered wp-seo-mcp category' );
	test_assert_same( 'object', $audit_ab['output_schema']['type'] ?? '', '15C.18: Ability declares output_schema type=object' );
	test_assert_same( true, $audit_ab['meta']['show_in_rest'] ?? false, '15C.19: Ability enables meta.show_in_rest=true' );
	test_assert_same( true, $audit_ab['meta']['mcp']['public'] ?? false, '15C.20: Ability exposes meta.mcp.public=true for WP MCP Adapter' );
	test_assert_same( 'tool', $audit_ab['meta']['mcp']['type'] ?? '', '15C.20: Ability sets meta.mcp.type=tool' );
	test_assert_same( true, $audit_ab['meta']['annotations']['readonly'] ?? false, '15C.21: Read-only tool maps meta.annotations.readonly=true' );
	test_assert_same( false, $audit_ab['meta']['annotations']['destructive'] ?? true, '15C.21: Read-only tool maps meta.annotations.destructive=false' );
	test_assert_same( true, $audit_ab['meta']['annotations']['idempotent'] ?? false, '15C.21: Read-only tool maps meta.annotations.idempotent=true' );
	test_assert_same( false, $update_ab['meta']['annotations']['readonly'] ?? true, '15C.22: Write tool maps meta.annotations.readonly=false' );
	test_assert_same( true, $update_ab['meta']['annotations']['destructive'] ?? false, '15C.22: Write tool maps meta.annotations.destructive=true' );
}
