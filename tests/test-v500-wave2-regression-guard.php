<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_v500_wave2_regression_guard_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page', 'product' ],
	] );
	update_option( 'blog_public', '1' );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$logger  = new Audit_Logger( $adapter, $auth );
	$tool    = new Tool_Site_Health( $guard, $adapter, $logger );

	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs   = $registry->get_definitions();
	$sh_def = $defs[0] ?? [];
	$enum   = (array) ( $sh_def['inputSchema']['properties']['action']['enum'] ?? [] );
	test_assert_true( in_array( 'regression_guard', $enum, true ), 'V500W2.1: regression_guard registered in audit_site_health schema' );

	// Missing snapshot returns WP_Error
	$missing = $tool->handle( [ 'action' => 'regression_guard', 'guard_mode' => 'verify', 'snapshot_id' => 'nonexistent' ] );
	test_assert_true( is_wp_error( $missing ) && 'mcp_snapshot_not_found' === $missing->get_error_code(), 'V500W2.2: Missing baseline snapshot returns mcp_snapshot_not_found' );

	// Seed 2 healthy published posts
	$GLOBALS['wp_test_posts'][9401] = new WP_Post( [
		'ID'          => 9401,
		'post_title'  => 'محصول اصلی فروشگاه',
		'post_status' => 'publish',
		'post_type'   => 'product',
		'post_name'   => 'main-store-product',
	] );
	$GLOBALS['wp_test_posts'][9402] = new WP_Post( [
		'ID'          => 9402,
		'post_title'  => 'مقاله راهنمای سئو',
		'post_status' => 'publish',
		'post_type'   => 'post',
		'post_name'   => 'seo-guide-post',
	] );

	// 1. Capture baseline snapshot
	$snap = $tool->handle( [ 'action' => 'regression_guard', 'guard_mode' => 'snapshot', 'snapshot_id' => 'pre_import' ] );
	test_assert_true( ! is_wp_error( $snap ) && 2 === (int) ( $snap['posts_captured'] ?? 0 ), 'V500W2.3: Captures baseline snapshot of 2 published posts' );

	// 2. Verify immediately with zero changes -> passed=true
	$clean_verify = $tool->handle( [ 'action' => 'regression_guard', 'guard_mode' => 'verify', 'snapshot_id' => 'pre_import' ] );
	test_assert_true( ! is_wp_error( $clean_verify ) && true === ( $clean_verify['passed'] ?? false ) && 0 === (int) ( $clean_verify['regressions_count'] ?? -1 ), 'V500W2.4: Clean verify passes with 0 regressions' );

	// 3. Simulate post-import / bulk-edit regressions:
	// - blog_public flipped to '0'
	// - post 9401 flipped to noindex and slug changed
	// - post 9402 unpublished (draft)
	update_option( 'blog_public', '0' );
	$adapter->update_robots( 9401, [ 'noindex' ] );
	$GLOBALS['wp_test_posts'][9401]->post_name = 'main-store-product-v2';
	$GLOBALS['wp_test_posts'][9402]->post_status = 'draft';

	$reg_verify = $tool->handle( [ 'action' => 'regression_guard', 'guard_mode' => 'verify', 'snapshot_id' => 'pre_import' ] );
	test_assert_true( ! is_wp_error( $reg_verify ) && false === ( $reg_verify['passed'] ?? true ), 'V500W2.5: Detects critical SEO regressions and sets passed=false' );
	test_assert_same( true, $reg_verify['blog_public_changed'] ?? false, 'V500W2.6: Detects blog_public_changed=true' );
	test_assert_true( count( (array) ( $reg_verify['indexability_regressions'] ?? [] ) ) === 1, 'V500W2.7: Detects indexability regression on post 9401' );
	test_assert_true( count( (array) ( $reg_verify['missing_posts'] ?? [] ) ) === 1, 'V500W2.8: Detects unpublished post 9402 in missing_posts' );
	test_assert_true( count( (array) ( $reg_verify['slug_changes'] ?? [] ) ) === 1, 'V500W2.9: Detects slug change on post 9401' );
	test_assert_true( count( (array) ( $reg_verify['findings'] ?? [] ) ) >= 4, 'V500W2.10: Emits structured Finding_Formatter findings for all regressions' );
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '5.0.0', '>=' ), 'V500W2.11: WP_SEO_MCP_VERSION is >= 5.0.0' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v500_wave2_regression_guard_tests();
	printf(
		"v5.0.0 Wave 2 Regression Guard -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
