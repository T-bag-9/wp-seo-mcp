<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_CWV;
use WP_SEO_MCP\Tools\Tool_Elementor_Text;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;
use WP_SEO_MCP\Tools\Tool_SEO_Controls;

function run_v130_regression_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'manage_categories' => true ],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	// 1. Elementor JSON empty {} preservation + dynamic lock + _edit_lock.
	$GLOBALS['wp_test_posts'][30] = new WP_Post( [ 'ID' => 30, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'el-page', 'post_title' => 'Elementor Page', 'post_content' => '<p>Raw</p>' ] );
	$el_data_json = '[{"id":"sec1","elType":"section","settings":{"background_overlay":{}},"elements":[{"id":"h1","elType":"widget","widgetType":"heading","settings":{"title":"Old Heading","header_size":"h2","_empty_obj":{}}},{"id":"dyn1","elType":"widget","widgetType":"heading","settings":{"title":"Dynamic","__dynamic__":{"title":"[elementor-tag]"}}}]}]';
	update_post_meta( 30, '_elementor_data', $el_data_json );

	$guard   = new Guard();
	$adapter = new Native_Adapter();
	$logger  = new Audit_Logger( $adapter );
	$el_tool = new Tool_Elementor_Text( $guard, $logger );

	$upd = $el_tool->handle( [ 'action' => 'update_widget', 'post_id' => 30, 'widget_id' => 'h1', 'text' => 'New Heading', 'tag' => 'h1' ] );
	test_assert_same( 'applied', $upd['status'] ?? '', 'Classic Elementor heading updated in live_safe' );

	$updated_raw = (string) get_post_meta( 30, '_elementor_data', true );
	test_assert_true( false !== strpos( $updated_raw, '"background_overlay":{}' ), 'Empty JSON objects {} preserved in Elementor data' );
	test_assert_true( false !== strpos( $updated_raw, '"_empty_obj":{}' ), 'Nested empty JSON objects {} preserved' );

	// Dynamic tag protection.
	test_assert_error_code( 'mcp_dynamic_field_locked', $el_tool->handle( [ 'action' => 'update_widget', 'post_id' => 30, 'widget_id' => 'dyn1', 'text' => 'Hack' ] ), 'Dynamic widget text locked' );

	// _edit_lock protection (active lock by user 99).
	update_post_meta( 30, '_edit_lock', time() . ':99' );
	test_assert_error_code( 'mcp_post_locked', $el_tool->handle( [ 'action' => 'update_widget', 'post_id' => 30, 'widget_id' => 'h1', 'text' => 'Blocked' ] ), 'Active _edit_lock blocks Elementor write' );
	delete_post_meta( 30, '_edit_lock' );

	// 2. Schema_Runtime protects core types & injects entities.
	$GLOBALS['wp_test_queried_post_id'] = 30;
	Schema_Runtime::save_overrides( 30, [
		'disabled_types' => [ 'WebSite', 'Article' ],
		'disabled_ids'   => [],
		'entities'       => [ 'faq' => [ '@type' => 'FAQPage', 'mainEntity' => [] ] ],
	] );
	$runtime  = new Schema_Runtime();
	$filtered = $runtime->filter_json_ld( [
		'website' => [ '@type' => 'WebSite', '@id' => '#website' ],
		'article' => [ '@type' => 'Article', '@id' => '#article' ],
	] );
	test_assert_true( isset( $filtered['website'] ), 'Schema_Runtime protects WebSite from disable' );
	test_assert_true( ! isset( $filtered['article'] ), 'Schema_Runtime removes disabled Article' );
	test_assert_true( isset( $filtered['wp_seo_mcp_faq'] ), 'Schema_Runtime injects custom entity' );

	// 3. Tool_Rendered_Content SSRF & normalize_check.
	$GLOBALS['wp_test_posts'][31] = new WP_Post( [ 'ID' => 31, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'fa-post', 'post_title' => 'تست عربي ي و ك', 'post_content' => '<p>محتوا</p>' ] );
	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => '<html><head><title>Title</title><meta name="description" content="Desc"></head><body><h1>سلام</h1><p>محتوای فارسی</p></body></html>',
		],
	];
	$rnd_tool = new Tool_Rendered_Content( $guard, $adapter );
	$norm_res = $rnd_tool->handle( [ 'action' => 'normalize_check', 'post_id' => 31 ] );
	test_assert_true( ( $norm_res['issues_count'] ?? 0 ) >= 1, 'normalize_check detects Arabic Yeh/Kaf' );

	// 4. Tool_CWV SSRF block & 429 handling.
	$cwv_tool = new Tool_CWV( $guard );
	test_assert_error_code( 'mcp_ssrf_blocked', $cwv_tool->handle( [ 'action' => 'get_page_vitals', 'url' => 'http://169.254.169.254/latest/meta-data/' ] ), 'Tool_CWV blocks external/metadata SSRF URL' );

	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 429 ], 'body' => '{}' ],
	];
	test_assert_error_code( 'psi_rate_limited', $cwv_tool->handle( [ 'action' => 'get_page_vitals', 'post_id' => 31 ] ), 'Tool_CWV maps HTTP 429 to psi_rate_limited' );

	// 5. Tool_SEO_Controls robots conflict & RISK_HIGH always staged in live_safe.
	$ctrl_tool = new Tool_SEO_Controls( $guard, $logger );
	test_assert_error_code( 'mcp_conflicting_robots', $ctrl_tool->handle( [ 'action' => 'set_robots', 'post_id' => 31, 'directives' => [ 'index', 'noindex' ] ] ), 'Tool_SEO_Controls blocks index+noindex conflict' );

	$robots_res = $ctrl_tool->handle( [ 'action' => 'set_robots', 'post_id' => 31, 'directives' => [ 'noindex', 'follow' ] ] );
	test_assert_same( 'staged_for_approval', $robots_res['status'] ?? '', 'Tool_SEO_Controls stages RISK_HIGH robots even in live_safe' );
}
