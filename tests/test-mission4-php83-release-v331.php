<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission4_php83_release_v331_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Official v3.3.1 & PHP 8.3 Declaration Consistency
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '3.3.1', '>=' ), 'M4.1: WP_SEO_MCP_VERSION is >= 3.3.1' );
	test_assert_same( '8.3.0', WP_SEO_MCP_MIN_PHP, 'M4.2: WP_SEO_MCP_MIN_PHP is 8.3.0' );
	test_assert_same( '2.3.0', WP_SEO_MCP_DB_VERSION, 'M4.3: WP_SEO_MCP_DB_VERSION remains 2.3.0 (zero schema migration)' );

	$plugin_src = (string) file_get_contents( WP_SEO_MCP_FILE );
	test_assert_true( str_contains( $plugin_src, 'Version:     ' . WP_SEO_MCP_VERSION ), 'M4.4: wp-seo-mcp.php header matches WP_SEO_MCP_VERSION' );
	test_assert_true( str_contains( $plugin_src, 'Requires PHP: 8.3' ), 'M4.5: wp-seo-mcp.php header declares Requires PHP: 8.3' );

	$readme_path = WP_SEO_MCP_DIR . 'readme.txt';
	test_assert_true( file_exists( $readme_path ), 'M4.6: readme.txt exists in plugin root' );
	$readme_src = (string) file_get_contents( $readme_path );
	test_assert_true( str_contains( $readme_src, 'Requires PHP: 8.3' ), 'M4.7: readme.txt declares Requires PHP: 8.3' );
	test_assert_true( str_contains( $readme_src, 'Stable tag: ' . WP_SEO_MCP_VERSION ), 'M4.8: readme.txt Stable tag matches WP_SEO_MCP_VERSION' );

	// =========================================================================
	// 2. PHP Version Matrix Guard (is_php_version_supported)
	// =========================================================================
	foreach ( [ '7.4.33', '8.0.30', '8.1.29', '8.2.25' ] as $old_php ) {
		test_assert_same( false, \WP_SEO_MCP\is_php_version_supported( $old_php ), "M4.9: Rejects unsupported PHP {$old_php}" );
	}
	foreach ( [ '8.3.0', '8.3.15', '8.4.0', '8.5.0', '8.6.0' ] as $ok_php ) {
		test_assert_same( true, \WP_SEO_MCP\is_php_version_supported( $ok_php ), "M4.10: Accepts supported PHP {$ok_php}" );
	}

	// =========================================================================
	// 3. Runtime Guard Behavior on Unsupported PHP (< 8.3)
	// =========================================================================
	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true ],
	];
	wp_set_current_user( 1 );
	$GLOBALS['wp_test_php_version'] = '8.2.25';

	// activate_plugin() must abort before running dbDelta when PHP < 8.3.
	$ddl_before = count( $GLOBALS['wpdb']->last_ddl );
	\WP_SEO_MCP\activate_plugin();
	test_assert_same( $ddl_before, count( $GLOBALS['wpdb']->last_ddl ), 'M4.11: activate_plugin() aborts before dbDelta when PHP < 8.3' );

	// bootstrap() must register admin_notices and skip rest_api_init / plugins hooks.
	$GLOBALS['wp_test_actions'] = [];
	\WP_SEO_MCP\bootstrap();
	test_assert_true( has_action( 'admin_notices' ) !== false, 'M4.12: bootstrap() hooks admin_notices when PHP < 8.3' );
	test_assert_same( false, has_action( 'rest_api_init' ), 'M4.13: bootstrap() does NOT register rest_api_init when PHP < 8.3' );

	ob_start();
	\WP_SEO_MCP\render_php_version_notice();
	$notice_html = (string) ob_get_clean();
	test_assert_true( str_contains( $notice_html, '8.3.0' ) && str_contains( $notice_html, '8.2.25' ), 'M4.14: Admin PHP notice displays required 8.3.0 and detected 8.2.25' );

	// =========================================================================
	// 4. v3.3.1 Runtime Version Consistency (MCP initialize + Profile + Fleet)
	// =========================================================================
	$GLOBALS['wp_test_php_version'] = '8.3.12';
	$runtime                        = \WP_SEO_MCP\boot_mcp_runtime( true );
	$init                           = $runtime['handler']->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => [ 'protocolVersion' => '2025-11-25' ],
		]
	);
	test_assert_same( WP_SEO_MCP_VERSION, $init['result']['serverInfo']['version'] ?? '', 'M4.15: MCP initialize reports active WP_SEO_MCP_VERSION' );

	$fleet_snap = apply_filters( 'wp_seo_mcp_fleet_health_snapshot', [], 'mainwp' );
	test_assert_same( WP_SEO_MCP_VERSION, $fleet_snap['plugin_version'] ?? '', 'M4.16: Fleet health snapshot reports active WP_SEO_MCP_VERSION' );
}
