<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission10_multisite_policy_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true, 'manage_network_plugins' => true ],
	];
	wp_set_current_user( 1 );

	// =========================================================================
	// 1. Policy Constant & Documentation Contract
	// =========================================================================
	test_assert_same( 'per_site_only', WP_SEO_MCP_MULTISITE_POLICY, 'M10.1: WP_SEO_MCP_MULTISITE_POLICY is per_site_only' );
	$readme_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'readme.txt' );
	test_assert_true( str_contains( $readme_src, 'per-site activation only' ), 'M10.2: readme.txt documents per-site-only Multisite policy' );

	// =========================================================================
	// 2. Network Activation Guard in activate_plugin(true)
	// =========================================================================
	$GLOBALS['wp_test_is_multisite'] = true;
	$ddl_before                      = count( $GLOBALS['wpdb']->last_ddl );
	\WP_SEO_MCP\activate_plugin( true );

	test_assert_same( $ddl_before, count( $GLOBALS['wpdb']->last_ddl ), 'M10.3: Network-wide activate_plugin(true) aborts before dbDelta' );
	test_assert_same( 1, count( $GLOBALS['wp_test_deactivated_plugins'] ), 'M10.4: Network-wide activate_plugin(true) invokes deactivate_plugins()' );
	test_assert_same( true, $GLOBALS['wp_test_deactivated_plugins'][0]['network_wide'] ?? false, 'M10.5: deactivate_plugins() called with network_wide=true' );

	// Per-site activation on Multisite (network_wide=false) succeeds normally.
	\WP_SEO_MCP\activate_plugin( false );
	test_assert_true( count( $GLOBALS['wpdb']->last_ddl ) > $ddl_before, 'M10.6: Per-site activate_plugin(false) on Multisite runs dbDelta normally' );
	test_assert_same( WP_SEO_MCP_DB_VERSION, get_option( 'wp_seo_mcp_db_version' ), 'M10.7: Per-site activation on Multisite sets wp_seo_mcp_db_version' );

	// =========================================================================
	// 3. Bootstrap Guard When Plugin Is Network-Activated
	// =========================================================================
	$GLOBALS['wp_test_network_active_plugins']['wp-seo-mcp/wp-seo-mcp.php'] = true;
	test_assert_same( true, \WP_SEO_MCP\is_plugin_network_activated(), 'M10.8: is_plugin_network_activated() detects network-wide activation' );

	$GLOBALS['wp_test_actions'] = [];
	\WP_SEO_MCP\bootstrap();
	test_assert_true( false !== has_action( 'network_admin_notices' ), 'M10.9: bootstrap() hooks network_admin_notices when network-activated' );
	test_assert_true( false !== has_action( 'admin_notices' ), 'M10.10: bootstrap() hooks admin_notices when network-activated' );
	test_assert_same( false, has_action( 'rest_api_init' ), 'M10.11: bootstrap() pauses REST/MCP initialization when network-activated' );

	ob_start();
	\WP_SEO_MCP\render_multisite_policy_notice();
	$notice_html = (string) ob_get_clean();
	test_assert_true( str_contains( $notice_html, 'does not support Network Activation' ), 'M10.12: Multisite policy notice clearly explains per-site activation' );

	// When activated per-site on Multisite (not network-activated), bootstrap() proceeds normally.
	$GLOBALS['wp_test_network_active_plugins'] = [];
	$GLOBALS['wp_test_actions']                = [];
	test_assert_same( false, \WP_SEO_MCP\is_plugin_network_activated(), 'M10.13: Per-site Multisite activation returns is_plugin_network_activated=false' );
	\WP_SEO_MCP\bootstrap();
	test_assert_true( false !== has_action( 'rest_api_init' ), 'M10.14: bootstrap() initializes REST/MCP normally for per-site Multisite activation' );

	// =========================================================================
	// 4. Multisite-Aware Deactivation & Uninstall Cleanup Across Subsites
	// =========================================================================
	$GLOBALS['wp_test_multisite_ids']      = [ 1, 2, 3 ];
	$GLOBALS['wp_test_switched_blogs']     = [];
	$GLOBALS['wp_test_cleared_cron_hooks'] = [];

	\WP_SEO_MCP\deactivate_plugin( true );
	test_assert_same( [ 1, 2, 3 ], $GLOBALS['wp_test_switched_blogs'], 'M10.15: deactivate_plugin(true) iterates all Multisite blogs [1, 2, 3]' );
	test_assert_same( 1, $GLOBALS['wp_test_current_blog_id'], 'M10.16: deactivate_plugin(true) restores current blog ID cleanly' );
	test_assert_same( 9, count( $GLOBALS['wp_test_cleared_cron_hooks'] ), 'M10.17: deactivate_plugin(true) clears all 3 cron hooks across all 3 blogs (9 calls)' );

	// Run uninstall.php in Multisite mode via isolated execution.
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'wp-seo-mcp/wp-seo-mcp.php' );
	}
	$GLOBALS['wp_test_switched_blogs']     = [];
	$GLOBALS['wp_test_cleared_cron_hooks'] = [];
	$GLOBALS['wpdb']->queries_log          = [];
	update_option( 'wp_seo_mcp_settings', [ 'enabled' => true ], false );
	require WP_SEO_MCP_DIR . 'uninstall.php';

	test_assert_same( [ 1, 2, 3 ], $GLOBALS['wp_test_switched_blogs'], 'M10.18: uninstall.php iterates all Multisite blogs [1, 2, 3]' );
	test_assert_same( 1, $GLOBALS['wp_test_current_blog_id'], 'M10.19: uninstall.php restores current blog ID cleanly' );
	test_assert_same( false, get_option( 'wp_seo_mcp_settings', false ), 'M10.20: uninstall.php removes plugin options' );
	$drop_queries = array_filter( $GLOBALS['wpdb']->queries_log, static fn( $q ): bool => str_starts_with( (string) $q, 'DROP TABLE IF EXISTS' ) );
	test_assert_same( 18, count( $drop_queries ), 'M10.21: uninstall.php drops all 6 tables across all 3 Multisite blogs (18 DROP statements)' );
}
