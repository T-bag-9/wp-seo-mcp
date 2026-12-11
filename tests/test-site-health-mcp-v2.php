<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Llms_Runtime;
use WP_SEO_MCP\MCP\Abilities_Bridge;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\MCP\Rest_Controller;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_site_health_mcp_v2_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
		]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_v2', [ 'read_only', 'meta_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );
	$tool    = new Tool_Site_Health( $guard, $adapter, $logger );

	// 1. plugin_conflicts + blog_public=0.
	update_option( 'blog_public', '0' );
	$conflicts = $tool->handle( [ 'action' => 'plugin_conflicts' ] );
	$codes     = array_column( $conflicts['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'site_discourages_search_engines', $codes, true ), 'plugin_conflicts detects blog_public=0' );
	if ( count( Native_Adapter::get_detected_seo_plugins() ) > 1 ) {
		test_assert_true( in_array( 'multiple_seo_plugins_active', $codes, true ), 'plugin_conflicts detects multiple active SEO plugins' );
	}
	update_option( 'blog_public', '1' );

	// 2. duplicate_meta (case & whitespace insensitive).
	$GLOBALS['wp_test_posts'][301] = new WP_Post( [ 'ID' => 301, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'dup-one', 'post_title' => 'Dup One' ] );
	$GLOBALS['wp_test_posts'][302] = new WP_Post( [ 'ID' => 302, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'dup-two', 'post_title' => 'Dup Two' ] );
	$adapter->update_field( 301, 'title', 'Same SEO Title' );
	$adapter->update_field( 302, 'title', '  same   seo  title ' );
	$adapter->update_field( 301, 'description', 'Repeated Meta Description' );
	$adapter->update_field( 302, 'description', 'repeated meta description  ' );

	$dup_res   = $tool->handle( [ 'action' => 'duplicate_meta', 'limit' => 50 ] );
	$dup_codes = array_column( $dup_res['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'duplicate_seo_title', $dup_codes, true ), 'duplicate_meta detects duplicate SEO titles' );
	test_assert_true( in_array( 'duplicate_meta_description', $dup_codes, true ), 'duplicate_meta detects duplicate meta descriptions' );

	// 3. audit_sitemap (sitemapindex + urlset + noindex in sitemap + missing indexable + SSRF block).
	$ssrf_map = $tool->handle( [ 'action' => 'audit_sitemap', 'sitemap_url' => 'https://evil.com/sitemap.xml' ] );
	test_assert_error_code( 'mcp_ssrf_blocked', $ssrf_map, 'audit_sitemap blocks external sitemap_url' );

	$adapter->update_robots( 301, [ 'noindex' ] );
	$GLOBALS['wp_test_http_queue'] = [
		'https://example.com/sitemap_index.xml' => [
			'response' => [ 'code' => 200 ],
			'body'     => '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://example.com/post-sitemap.xml</loc></sitemap></sitemapindex>',
		],
		'https://example.com/post-sitemap.xml'  => [
			'response' => [ 'code' => 200 ],
			'body'     => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.com/dup-one/</loc></url></urlset>',
		],
	];
	$map_res   = $tool->handle( [ 'action' => 'audit_sitemap' ] );
	$map_codes = array_column( $map_res['findings'] ?? [], 'issue' );
	test_assert_same( 'index', $map_res['sitemap_type'] ?? '', 'audit_sitemap parses sitemapindex' );
	test_assert_true( in_array( 'noindex_url_present_in_xml_sitemap', $map_codes, true ), 'audit_sitemap detects noindex post inside sitemap' );
	test_assert_true( in_array( 'indexable_post_missing_from_sitemap', $map_codes, true ), 'audit_sitemap detects indexable post missing from sitemap' );

	// 4. check_broken_links (post_content + _elementor_data + 405->GET fallback + SSRF block).
	$GLOBALS['wp_test_posts'][303] = new WP_Post(
		[
			'ID'           => 303,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'links-post',
			'post_title'   => 'Links Post',
			'post_content' => '<p><a href="https://example.org/broken-404">Broken</a> <a href="https://example.org/head-405">405 OK</a> <a href="http://127.0.0.1/admin">Loopback</a> <a href="http://169.254.169.254/latest/meta-data/">IMDS</a></p>',
		]
	);
	update_post_meta(
		303,
		'_elementor_data',
		wp_json_encode(
			[
				[
					'id'       => 'el_btn_1',
					'elType'   => 'widget',
					'settings' => [ 'link' => [ 'url' => 'https://example.org/el-broken' ] ],
				],
			]
		)
	);
	$GLOBALS['wp_test_http_queue'] = [
		'https://example.org/broken-404' => [ 'response' => [ 'code' => 404 ], 'body' => '' ],
		'https://example.org/el-broken'  => [ 'response' => [ 'code' => 404 ], 'body' => '' ],
		'https://example.org/head-405'   => [
			[ 'response' => [ 'code' => 405 ], 'body' => '' ],
			[ 'response' => [ 'code' => 200 ], 'body' => 'OK' ],
		],
	];
	$bl_res = $tool->handle( [ 'action' => 'check_broken_links', 'post_id' => 303 ] );
	test_assert_same( 2, $bl_res['summary']['skipped_unsafe_count'] ?? -1, 'check_broken_links skips 127.0.0.1 and 169.254.169.254' );
	test_assert_same( 2, $bl_res['summary']['broken_count'] ?? -1, 'check_broken_links detects 404 in post_content and _elementor_data and passes 405->200 fallback' );

	// 5. audit_ai_crawlers (verify parse_robots_txt reset bug fix across separate User-agent blocks).
	$GLOBALS['wp_test_http_queue'] = [
		'https://example.com/robots.txt' => [
			'response' => [ 'code' => 200 ],
			'body'     => "User-agent: GPTBot\nDisallow: /\n\nUser-agent: ClaudeBot\nAllow: /\n\nSitemap: https://example.com/sitemap_index.xml\n",
		],
	];
	$ai_res = $tool->handle( [ 'action' => 'audit_ai_crawlers' ] );
	test_assert_same( 'disallowed', $ai_res['ai_bots']['GPTBot']['access'] ?? '', 'audit_ai_crawlers marks GPTBot disallowed' );
	test_assert_same( 'allowed', $ai_res['ai_bots']['ClaudeBot']['access'] ?? '', 'audit_ai_crawlers marks ClaudeBot allowed (no rule bleed from GPTBot)' );
	test_assert_same( [ 'https://example.com/sitemap_index.xml' ], $ai_res['sitemaps_declared'] ?? [], 'audit_ai_crawlers parses Sitemap directive' );

	// 6. manage_llms_txt (generate_draft excludes noindex + save staging + Llms_Runtime + rollback + conflict/force).
	$draft = $tool->handle( [ 'action' => 'manage_llms_txt', 'llms_mode' => 'generate_draft' ] );
	test_assert_true( false !== strpos( $draft['draft_content'] ?? '', 'Dup Two' ), 'generate_draft includes indexable post' );
	test_assert_true( false === strpos( $draft['draft_content'] ?? '', 'Dup One' ), 'generate_draft excludes noindex post' );

	$staged_llms = $tool->handle( [ 'action' => 'manage_llms_txt', 'llms_mode' => 'save', 'llms_content' => "# Site\n\n> Summary" ] );
	test_assert_same( 'staged_for_approval', $staged_llms['status'] ?? '', 'manage_llms_txt save stages as RISK_HIGH' );

	$applied_llms = $logger->apply_staged( (int) $staged_llms['log_id'] );
	test_assert_true( true === $applied_llms, 'apply_staged writes site:llms_txt' );

	$runtime = new Llms_Runtime();
	$v_res   = $runtime->get_virtual_response( '/llms.txt' );
	test_assert_true( is_array( $v_res ) && 200 === $v_res['status'], 'Llms_Runtime serves /llms.txt with 200' );
	test_assert_same( 'noindex', $v_res['headers']['X-Robots-Tag'] ?? '', 'Llms_Runtime sends X-Robots-Tag: noindex' );
	test_assert_true( false !== strpos( $v_res['body'] ?? '', '# Site' ), 'Llms_Runtime outputs saved llms.txt content' );

	update_option( Tool_Site_Health::LLMS_OPTION_KEY, '# Modified Externally', false );
	$rb_conflict = $logger->rollback( (int) $staged_llms['log_id'], false );
	test_assert_error_code( 'mcp_rollback_conflict', $rb_conflict, 'site:llms_txt rollback detects external edit' );

	$rb_force = $logger->rollback( (int) $staged_llms['log_id'], true );
	test_assert_true( true === $rb_force, 'site:llms_txt rollback with force=true succeeds' );
	test_assert_same( null, $runtime->get_virtual_response( '/llms.txt' ), 'Llms_Runtime returns null after rollback clears empty option' );

	// =========================================================================
	// 7. MCP V2 (Resources, Prompts, JSON-RPC Batch, Abilities_Bridge)
	// =========================================================================
	$registry = new Tool_Registry();
	$tool->register( $registry );
	$resources = new MCP_Resources( $guard, $adapter, $logger );
	$handler   = new JsonRpc_Handler( $registry, $auth, $resources );
	$rest      = new Rest_Controller( $auth, $handler );

	$init = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [] ] );
	test_assert_true( isset( $init['result']['capabilities']['resources'], $init['result']['capabilities']['prompts'] ), 'initialize advertises resources and prompts capabilities' );

	$res_list = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/list' ] );
	test_assert_true( count( $res_list['result']['resources'] ?? [] ) >= 3, 'resources/list returns core resources (>= 3)' );

	foreach ( [ 'wp-seo://site/profile', 'wp-seo://seo/config', 'wp-seo://queue/pending' ] as $uri ) {
		$r = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/read', 'params' => [ 'uri' => $uri ] ] );
		test_assert_same( $uri, $r['result']['contents'][0]['uri'] ?? '', "resources/read succeeds for {$uri}" );
	}
	$r_bad = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/read', 'params' => [ 'uri' => 'wp-seo://unknown' ] ] );
	test_assert_same( -32602, $r_bad['error']['code'] ?? 0, 'resources/read rejects unknown URI with -32602' );

	$p_list = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'prompts/list' ] );
	test_assert_true( count( $p_list['result']['prompts'] ?? [] ) >= 3, 'prompts/list returns core prompts (>= 3)' );

	$p1 = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 6, 'method' => 'prompts/get', 'params' => [ 'name' => 'seo_page_audit', 'arguments' => [ 'post_id' => 301 ] ] ] );
	$p2 = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 7, 'method' => 'prompts/get', 'params' => [ 'name' => 'content_refresh_brief', 'arguments' => [ 'post_id' => 301 ] ] ] );
	$p3 = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 8, 'method' => 'prompts/get', 'params' => [ 'name' => 'site_technical_health_check' ] ] );
	test_assert_true( ! empty( $p1['result']['messages'] ) && ! empty( $p2['result']['messages'] ) && ! empty( $p3['result']['messages'] ), 'prompts/get succeeds for all 3 prompts' );

	$p_bad = $handler->handle( [ 'jsonrpc' => '2.0', 'id' => 9, 'method' => 'prompts/get', 'params' => [ 'name' => 'seo_page_audit', 'arguments' => [] ] ] );
	test_assert_same( -32602, $p_bad['error']['code'] ?? 0, 'prompts/get rejects missing required post_id with -32602' );

	// JSON-RPC Batch tests.
	$batch_ok = $handler->handle(
		[
			[ 'jsonrpc' => '2.0', 'id' => 10, 'method' => 'ping' ],
			[ 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ],
			[ 'jsonrpc' => '2.0', 'id' => 11, 'method' => 'resources/list' ],
		]
	);
	test_assert_same( 2, count( $batch_ok ?? [] ), 'Batch omits notification and returns 2 responses' );
	test_assert_same( 10, $batch_ok[0]['id'] ?? 0, 'Batch first response id=10' );
	test_assert_same( 11, $batch_ok[1]['id'] ?? 0, 'Batch second response id=11' );

	$notif_req = new WP_REST_Request( [], wp_json_encode( [ [ 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ] ] ) );
	$notif_res = $rest->handle_post( $notif_req );
	test_assert_same( 202, $notif_res->status, 'All-notification batch returns HTTP 202' );

	$empty_batch = $handler->handle( [] );
	test_assert_same( -32600, $empty_batch['error']['code'] ?? 0, 'Empty batch [] returns -32600' );

	$eleven = array_fill( 0, 11, [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ] );
	$over_batch = $handler->handle( $eleven );
	test_assert_same( -32600, $over_batch['error']['code'] ?? 0, 'Batch > 10 requests returns -32600' );

	// Abilities_Bridge safe no-op when wp_register_ability is absent.
	$bridge = new Abilities_Bridge( $registry );
	$bridge->register();
	test_assert_true( ! function_exists( 'wp_register_ability' ), 'Abilities_Bridge skips safely when wp_register_ability is absent' );
}
