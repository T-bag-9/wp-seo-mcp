<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Audit_Posts;
use WP_SEO_MCP\Tools\Tool_Elementor_Audit;
use WP_SEO_MCP\Tools\Tool_Elementor_Text;
use WP_SEO_MCP\Tools\Tool_GSC;
use WP_SEO_MCP\Tools\Tool_Indexability;
use WP_SEO_MCP\Tools\Tool_Internal_Links;
use WP_SEO_MCP\Tools\Tool_Media_Alt;
use WP_SEO_MCP\Tools\Tool_Redirects;
use WP_SEO_MCP\Tools\Tool_Schema;
use WP_SEO_MCP\Tools\Tool_Taxonomies;
use WP_SEO_MCP\Tools\Tool_Update_Meta;

function run_security_auth_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];

	$legacy_pair = Auth::generate_token_pair();
	$ro_tok      = Auth::create_scoped_token_record( 'Reader Bot', [ 'read_only' ], 30 );
	$meta_tok    = Auth::create_scoped_token_record( 'Meta Bot', [ 'read_only', 'meta_write' ], 30 );
	$exp_tok     = Auth::create_scoped_token_record( 'Expired Bot', [ 'read_only' ], 1 );
	$exp_tok['record']['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 120 );
	$rev_tok     = Auth::create_scoped_token_record( 'Revoked Bot', [ 'read_only' ], 30 );
	$rev_tok['record']['revoked'] = true;

	$base_settings = [
		'enabled'             => true,
		'token_hash'          => $legacy_pair['hash'],
		'api_tokens'          => [ $ro_tok['record'], $meta_tok['record'], $exp_tok['record'], $rev_tok['record'] ],
		'bound_user_id'       => 1,
		'execution_mode'      => 'live_safe',
		'allowed_post_types'  => [ 'post', 'page' ],
		'allow_private_posts' => false,
		'trust_proxy_headers' => false,
		'rate_limit_per_min'  => 60,
	];
	update_option( 'wp_seo_mcp_settings', $base_settings );

	$auth = new Auth();

	// 1. Spoofed X-Forwarded-Proto blocked when trust_proxy_headers=false.
	$GLOBALS['wp_test_is_ssl']         = false;
	$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
	$req = new WP_REST_Request( [ 'X-SEO-MCP-Key' => $ro_tok['raw'] ] );
	test_assert_error_code( 'mcp_https_required', $auth->check_permission( $req ), 'Spoofed X-Forwarded-Proto blocked when trust_proxy_headers=false' );

	// 2. Spoofed CF-Visitor blocked when trust_proxy_headers=false.
	$_SERVER['HTTP_X_FORWARDED_PROTO'] = '';
	$_SERVER['HTTP_CF_VISITOR']        = '{"scheme":"https"}';
	test_assert_error_code( 'mcp_https_required', $auth->check_permission( $req ), 'CF-Visitor blocked when trust_proxy_headers=false' );

	// 3. Proxy headers allowed when trust_proxy_headers=true.
	$base_settings['trust_proxy_headers'] = true;
	update_option( 'wp_seo_mcp_settings', $base_settings );
	test_assert_true( true === $auth->check_permission( $req ), 'CF-Visitor allowed when trust_proxy_headers=true' );
	$_SERVER['HTTP_CF_VISITOR']        = '';
	$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https, http';
	test_assert_true( true === $auth->check_permission( $req ), 'X-Forwarded-Proto allowed when trust_proxy_headers=true' );

	// Restore SSL for remaining tests.
	$GLOBALS['wp_test_is_ssl']         = true;
	$_SERVER['HTTP_X_FORWARDED_PROTO'] = '';

	// 4. Multi-token client context & telemetry separation (last_used_at in wp_seo_mcp_token_telemetry).
	test_assert_true( true === $auth->check_permission( new WP_REST_Request( [ 'X-SEO-MCP-Key' => $ro_tok['raw'] ] ) ), 'Scoped read-only token authenticates' );
	test_assert_same( $ro_tok['record']['id'], $auth->get_current_client_id(), 'Auth returns current scoped client_id' );
	test_assert_true( $auth->current_token_has_scope( 'read_only' ), 'Token has read_only scope' );
	test_assert_true( ! $auth->current_token_has_scope( 'meta_write' ), 'Token lacks meta_write scope' );
	$saved_opts = get_option( 'wp_seo_mcp_settings' );
	test_assert_same( '', (string) ( $saved_opts['api_tokens'][0]['last_used_at'] ?? '' ), 'wp_seo_mcp_settings is NOT rewritten during auth' );
	test_assert_true( '' !== Auth::get_token_last_used( $ro_tok['record']['id'] ), 'Auth::get_token_last_used() returns timestamp from wp_seo_mcp_token_telemetry' );

	// Verify 300-second telemetry throttle.
	$throttled_ts = gmdate( 'Y-m-d H:i:s', time() - 120 );
	$telemetry    = get_option( Auth::TELEMETRY_OPTION_KEY, [] );
	$telemetry[ $ro_tok['record']['id'] ] = $throttled_ts;
	update_option( Auth::TELEMETRY_OPTION_KEY, $telemetry, false );
	test_assert_true( true === $auth->check_permission( new WP_REST_Request( [ 'X-SEO-MCP-Key' => $ro_tok['raw'] ] ) ), 'Re-auth inside 300s throttle succeeds' );
	test_assert_same( $throttled_ts, Auth::get_token_last_used( $ro_tok['record']['id'] ), 'Telemetry update is throttled within 300s' );

	// 5. Legacy token backward compatibility.
	$legacy_req = new WP_REST_Request( [ 'Authorization' => 'Bearer ' . $legacy_pair['raw'] ] );
	test_assert_true( true === $auth->check_permission( $legacy_req ), 'Legacy token authenticates via Bearer' );
	test_assert_same( 'legacy_default', $auth->get_current_client_id(), 'Legacy token maps to legacy_default' );
	test_assert_true( $auth->current_token_has_scope( 'technical_admin' ), 'Legacy token grants all scopes' );

	// 6. Expired and revoked tokens return 401.
	$exp_res = $auth->check_permission( new WP_REST_Request( [ 'X-SEO-MCP-Key' => $exp_tok['raw'] ] ) );
	test_assert_error_code( 'mcp_token_expired', $exp_res, 'Expired token rejected' );
	$rev_res = $auth->check_permission( new WP_REST_Request( [ 'X-SEO-MCP-Key' => $rev_tok['raw'] ] ) );
	test_assert_error_code( 'mcp_token_revoked', $rev_res, 'Revoked token rejected' );

	// 7. Kill Switch (503) & Rate limit (429).
	$opts_disabled = get_option( 'wp_seo_mcp_settings' );
	$opts_disabled['enabled'] = false;
	update_option( 'wp_seo_mcp_settings', $opts_disabled );
	test_assert_error_code( 'mcp_disabled', $auth->check_permission( $req ), 'Kill Switch blocks when enabled=false' );

	$opts_rl = get_option( 'wp_seo_mcp_settings' );
	$opts_rl['enabled']            = true;
	$opts_rl['rate_limit_per_min'] = 1;
	update_option( 'wp_seo_mcp_settings', $opts_rl );
	test_assert_true( true === $auth->check_permission( new WP_REST_Request( [ 'X-SEO-MCP-Key' => $meta_tok['raw'] ] ) ), 'First request inside rate limit allowed' );
	test_assert_error_code( 'mcp_rate_limited', $auth->check_permission( new WP_REST_Request( [ 'X-SEO-MCP-Key' => $meta_tok['raw'] ] ) ), 'Second request hits rate limit 429' );

	// 8. Per-tool scope + hybrid scope enforcement + annotations + content_trust.
	$opts_rl['rate_limit_per_min'] = 100;
	update_option( 'wp_seo_mcp_settings', $opts_rl );

	$GLOBALS['wp_test_posts'][10] = new WP_Post( [ 'ID' => 10, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Public', 'post_name' => 'public', 'post_content' => '<p>Hello world</p>' ] );
	$GLOBALS['wp_test_posts'][11] = new WP_Post( [ 'ID' => 11, 'post_type' => 'post', 'post_status' => 'private', 'post_title' => 'Secret', 'post_name' => 'secret' ] );
	$GLOBALS['wp_test_posts'][12] = new WP_Post( [ 'ID' => 12, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Locked', 'post_password' => 'abc', 'post_name' => 'locked' ] );
	$GLOBALS['wp_test_post_meta'][10]['_elementor_data'] = json_encode( [ [ 'id' => 'h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'Hi' ] ] ] );
	$GLOBALS['wp_test_post_meta'][10]['_elementor_edit_mode'] = 'builder';

	$guard    = new Guard( $auth );
	$adapter  = new Native_Adapter();
	$logger   = new Audit_Logger( $adapter, $auth );
	$registry = new Tool_Registry();

	( new Tool_Audit_Posts( $guard, $adapter ) )->register( $registry );
	( new Tool_Internal_Links( $guard ) )->register( $registry );
	( new Tool_Update_Meta( $guard, $adapter, $logger ) )->register( $registry );
	( new Tool_Media_Alt( $guard, $logger ) )->register( $registry );
	( new Tool_Indexability( $guard ) )->register( $registry );
	( new Tool_Redirects( $guard, $logger ) )->register( $registry );
	( new Tool_Schema( $guard ) )->register( $registry );
	( new Tool_Taxonomies( $guard ) )->register( $registry );
	( new Tool_Elementor_Audit( $guard ) )->register( $registry );
	( new Tool_Elementor_Text( $guard, $logger ) )->register( $registry );

	$gsc_client = new GSC_Client();
	$gsc_tool   = new Tool_GSC( $gsc_client, $guard );
	$gsc_tool->register( $registry );

	$defs = $registry->get_definitions();
	foreach ( $defs as $def ) {
		test_assert_true( ! empty( $def['annotations'] ), 'Tool has MCP annotations: ' . $def['name'] );
	}

	// Authenticate as read-only client.
	$auth->check_permission( new WP_REST_Request( [ 'X-SEO-MCP-Key' => $ro_tok['raw'] ] ) );
	$handler = new JsonRpc_Handler( $registry, $auth );

	// Audit call succeeds & contains content_trust.
	$audit_rpc = $handler->handle( [
		'jsonrpc' => '2.0',
		'id'      => 1,
		'method'  => 'tools/call',
		'params'  => [ 'name' => 'audit_posts_seo', 'arguments' => [ 'post_id' => 10 ] ],
	] );
	$audit_body = json_decode( (string) ( $audit_rpc['result']['content'][0]['text'] ?? '' ), true );
	test_assert_same( 'untrusted_external_data', $audit_body['content_trust'] ?? '', 'audit_posts_seo includes content_trust flag' );

	// Non-hybrid write tool blocked at JsonRpc_Handler level.
	$meta_rpc = $handler->handle( [
		'jsonrpc' => '2.0',
		'id'      => 2,
		'method'  => 'tools/call',
		'params'  => [ 'name' => 'update_seo_metadata', 'arguments' => [ 'post_id' => 10, 'title' => 'New Title' ] ],
	] );
	test_assert_true( false !== strpos( (string) ( $meta_rpc['error']['message'] ?? '' ), 'Token lacks required scope' ), 'read_only token blocked on update_seo_metadata with Token lacks required scope' );

	// Hybrid tool read action allowed, write action blocked.
	$el_read_rpc = $handler->handle( [
		'jsonrpc' => '2.0',
		'id'      => 3,
		'method'  => 'tools/call',
		'params'  => [ 'name' => 'edit_elementor_text', 'arguments' => [ 'action' => 'list_widgets', 'post_id' => 10 ] ],
	] );
	test_assert_true( empty( $el_read_rpc['result']['isError'] ) && empty( $el_read_rpc['error'] ), 'read_only token allowed on edit_elementor_text list_widgets' );

	$el_write_rpc = $handler->handle( [
		'jsonrpc' => '2.0',
		'id'      => 4,
		'method'  => 'tools/call',
		'params'  => [ 'name' => 'edit_elementor_text', 'arguments' => [ 'action' => 'update_widget', 'post_id' => 10, 'widget_id' => 'h1', 'text' => 'Hack' ] ],
	] );
	test_assert_true( false !== strpos( (string) ( $el_write_rpc['error']['message'] ?? '' ), 'Token lacks required scope' ), 'read_only token blocked on edit_elementor_text update_widget' );

	$redir_write_rpc = $handler->handle( [
		'jsonrpc' => '2.0',
		'id'      => 5,
		'method'  => 'tools/call',
		'params'  => [ 'name' => 'manage_404_and_redirects', 'arguments' => [ 'action' => 'propose_redirect', 'source_uri' => '/old', 'target_url' => '/new' ] ],
	] );
	test_assert_true( false !== strpos( (string) ( $redir_write_rpc['error']['message'] ?? '' ), 'Token lacks required scope' ), 'read_only token blocked on propose_redirect' );

	// 9. Tool_GSC validate_post_access prevents private / password-protected URL leak.
	$GLOBALS['wp_test_http_calls'] = [];
	test_assert_error_code( 'mcp_private_post_forbidden', $gsc_tool->handle( [ 'report_type' => 'page_queries', 'post_id' => 11 ] ), 'Tool_GSC blocks private post_id' );
	test_assert_error_code( 'mcp_post_protected', $gsc_tool->handle( [ 'report_type' => 'page_queries', 'post_id' => 12 ] ), 'Tool_GSC blocks password-protected post_id' );
	test_assert_same( 0, count( $GLOBALS['wp_test_http_calls'] ), 'Tool_GSC never calls HTTP API for blocked posts' );
}
