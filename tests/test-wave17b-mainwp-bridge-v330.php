<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;

function run_wave17b_mainwp_bridge_v330_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Official v3.3.0 Release Contract
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '3.3.0', '>=' ), '17B.1: WP_SEO_MCP_VERSION is >= 3.3.0' );
	$plugin_src = (string) file_get_contents( WP_SEO_MCP_FILE );
	test_assert_true( false !== strpos( $plugin_src, 'Version:     ' . WP_SEO_MCP_VERSION ), '17B.2: wp-seo-mcp.php header matches WP_SEO_MCP_VERSION' );

	// =========================================================================
	// 2. Fleet Bridge Metadata in Health Snapshot
	// =========================================================================
	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];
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

	$adapter    = new Native_Adapter();
	$auth       = new Auth();
	$guard      = new Guard( $auth );
	$logger     = new Audit_Logger( $adapter, $auth );
	$report_gen = new Report_Generator( $guard, $adapter, $logger );

	$snap = $report_gen->build_health_snapshot( 28 );
	test_assert_true( is_array( $snap['fleet_bridge'] ?? null ), '17B.3: Health snapshot includes fleet_bridge contract' );
	test_assert_true( in_array( 'mainwp', (array) ( $snap['fleet_bridge']['supported_connectors'] ?? [] ), true ), '17B.3: fleet_bridge declares mainwp connector' );
	test_assert_same( 'wp_seo_mcp_fleet_health_snapshot', $snap['fleet_bridge']['hooks']['snapshot_filter'] ?? '', '17B.3: Declares snapshot filter hook name' );
	test_assert_same( 'wp_seo_mcp_fleet_pending_queue', $snap['fleet_bridge']['hooks']['queue_filter'] ?? '', '17B.3: Declares queue filter hook name' );
	test_assert_same( 'wp_seo_mcp_fleet_report_payload', $snap['fleet_bridge']['hooks']['report_filter'] ?? '', '17B.3: Declares report filter hook name' );

	// =========================================================================
	// 3. Runtime Read-Only Fleet Bridge Filters (MainWP / Agency Connectors)
	// =========================================================================
	$GLOBALS['wp_test_posts'][17201] = new WP_Post(
		[ 'ID' => 17201, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'mainwp-target', 'post_title' => 'صفحه هدف MainWP' ]
	);
	$logger->record( 'update_seo_metadata', 17201, 'seo:title', 'عنوان قدیم', 'عنوان جدید MainWP', Audit_Logger::STATUS_PENDING, [ 'risk_level' => 'medium', 'batch_id' => 'batch_17b' ] );

	$rt = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( is_array( $rt ), '17B.4: boot_mcp_runtime() succeeds for v3.3.0' );

	// 3a. Snapshot filter
	$fleet_snap = apply_filters( 'wp_seo_mcp_fleet_health_snapshot', [], 'mainwp' );
	test_assert_same( WP_SEO_MCP_VERSION, $fleet_snap['plugin_version'] ?? '', '17B.5: wp_seo_mcp_fleet_health_snapshot returns active WP_SEO_MCP_VERSION snapshot' );
	test_assert_same( 'mainwp', $fleet_snap['connector'] ?? '', '17B.5: Tags connector=mainwp when provided' );
	test_assert_same( 1, (int) ( $fleet_snap['queue']['pending_count'] ?? 0 ), '17B.5: Snapshot reflects 1 pending item' );

	// 3b. Pending queue filter
	$fleet_queue = apply_filters( 'wp_seo_mcp_fleet_pending_queue', [], 20, 'mainwp' );
	test_assert_same( 1, (int) ( $fleet_queue['pending_count'] ?? 0 ), '17B.6: wp_seo_mcp_fleet_pending_queue returns 1 pending item' );
	test_assert_same( 17201, (int) ( $fleet_queue['items'][0]['post_id'] ?? 0 ), '17B.6: Pending queue item includes post_id=17201' );
	test_assert_same( 'batch_17b', $fleet_queue['items'][0]['batch_id'] ?? '', '17B.6: Pending queue item includes batch_id=batch_17b' );
	test_assert_same( 'mainwp', $fleet_queue['connector'] ?? '', '17B.6: Queue payload tags connector=mainwp' );

	// 3c. Report payload filter (white-label JSON)
	Report_Generator::save_branding( [ 'agency_name' => 'MainWP SEO Fleet', 'hide_plugin_branding' => true ] );
	$fleet_rep = apply_filters( 'wp_seo_mcp_fleet_report_payload', [], 'executive_health', 30, 'mainwp' );
	test_assert_same( 'executive_health', $fleet_rep['report_type'] ?? '', '17B.7: wp_seo_mcp_fleet_report_payload builds executive_health report' );
	test_assert_same( 'MainWP SEO Fleet', $fleet_rep['branding']['agency_name'] ?? '', '17B.7: Preserves white-label branding in fleet report' );
	test_assert_same( 'mainwp', $fleet_rep['connector'] ?? '', '17B.7: Report payload tags connector=mainwp' );
}
