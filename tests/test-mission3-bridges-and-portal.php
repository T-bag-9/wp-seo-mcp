<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Client_Approval_Portal;
use WP_SEO_MCP\MCP\Abilities_Bridge;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission3_bridges_and_portal_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_post' => true ],
	];
	wp_set_current_user( 1 );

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

	// =========================================================================
	// 1. F-25: Shared Atomic_Lock & maybe_upgrade_db() Concurrency Guard
	// =========================================================================
	$lock_key = '_wp_seo_mcp_lock_m3_unit';
	$owner_1  = Atomic_Lock::acquire( $lock_key, 10, 0 );
	test_assert_true( is_string( $owner_1 ) && str_contains( $owner_1, ':' ), 'M3.1: Atomic_Lock::acquire returns owner-bound lock token' );
	test_assert_same( null, Atomic_Lock::acquire( $lock_key, 10, 0 ), 'M3.2: Second concurrent Atomic_Lock::acquire fails while active' );
	test_assert_same( true, Atomic_Lock::assert_held( $lock_key, (string) $owner_1 ), 'M3.3: Atomic_Lock::assert_held confirms active ownership' );
	test_assert_same( true, Atomic_Lock::release( $lock_key, (string) $owner_1 ), 'M3.4: Atomic_Lock::release succeeds for true owner' );

	// Simulate active DB upgrade lock -> maybe_upgrade_db() skips concurrent dbDelta cleanly.
	update_option( 'wp_seo_mcp_db_version', '2.2.0', true );
	$upgrade_lock_key = '_wp_seo_mcp_lock_db_upgrade';
	$held_upgrade     = Atomic_Lock::acquire( $upgrade_lock_key, 30, 0 );
	$ddl_before       = count( $GLOBALS['wpdb']->last_ddl );
	\WP_SEO_MCP\maybe_upgrade_db();
	test_assert_same( $ddl_before, count( $GLOBALS['wpdb']->last_ddl ), 'M3.5: maybe_upgrade_db() skips dbDelta when upgrade lock is already held' );
	test_assert_same( '2.2.0', get_option( 'wp_seo_mcp_db_version' ), 'M3.6: db_version untouched while concurrent upgrade lock is held' );

	// Release upgrade lock -> maybe_upgrade_db() runs activate_plugin(), upgrades DB, and releases lock.
	Atomic_Lock::release( $upgrade_lock_key, (string) $held_upgrade );
	\WP_SEO_MCP\maybe_upgrade_db();
	test_assert_same( WP_SEO_MCP_DB_VERSION, get_option( 'wp_seo_mcp_db_version' ), 'M3.7: maybe_upgrade_db() completes upgrade once lock is free' );
	test_assert_true( ! array_key_exists( $upgrade_lock_key, $GLOBALS['wp_test_options'] ), 'M3.8: maybe_upgrade_db() cleanly releases upgrade lock' );

	// =========================================================================
	// 2. F-10: Fleet Bridge Health Snapshot Filter (lookback_days fix)
	// =========================================================================
	\WP_SEO_MCP\boot_mcp_runtime( true );

	// Passing only ['lookback_days' => 14] MUST build a fresh 14-day snapshot (no dead-code short-circuit).
	$snap_14 = apply_filters( 'wp_seo_mcp_fleet_health_snapshot', [ 'lookback_days' => 14 ], 'mainwp' );
	test_assert_same( WP_SEO_MCP_VERSION, $snap_14['plugin_version'] ?? '', 'M3.9: Fleet snapshot filter builds snapshot when lookback_days option is passed' );
	test_assert_same( 14, (int) ( $snap_14['lookback_days'] ?? 0 ), 'M3.10: Fleet snapshot honors custom lookback_days=14' );
	test_assert_same( 'mainwp', $snap_14['connector'] ?? '', 'M3.11: Fleet snapshot attaches connector=mainwp' );

	// Pre-populated snapshot (with site_id) still short-circuits cleanly.
	$prebuilt = [ 'site_id' => 'site_custom_123', 'custom' => true ];
	$snap_pre = apply_filters( 'wp_seo_mcp_fleet_health_snapshot', $prebuilt, 'mainwp' );
	test_assert_same( true, $snap_pre['custom'] ?? false, 'M3.12: Pre-populated snapshot with site_id still short-circuits' );

	// =========================================================================
	// 3. F-11: Abilities_Bridge Category Hook Registered in bootstrap()
	// =========================================================================
	$GLOBALS['wp_test_ability_categories'] = [];
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		eval(
			'function wp_register_ability_category( string $slug, array $args ): void {
				$GLOBALS["wp_test_ability_categories"][ $slug ] = $args;
			}'
		);
	}
	\WP_SEO_MCP\bootstrap();
	do_action( 'wp_abilities_api_categories_init' );
	test_assert_true( isset( $GLOBALS['wp_test_ability_categories'][ Abilities_Bridge::CATEGORY_SLUG ] ), 'M3.13: bootstrap() hooks wp_abilities_api_categories_init and registers wp-seo-mcp category' );

	// =========================================================================
	// 4. F-16: Client_Approval_Portal State Machine, >200 Batch Lookup & Headers
	// =========================================================================
	$GLOBALS['wp_test_posts'][3001] = new WP_Post(
		[
			'ID'          => 3001,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => 'Portal Test Post',
			'post_name'   => 'portal-test-post',
		]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$logger  = new Audit_Logger( $adapter, $auth );
	$portal  = new Client_Approval_Portal( $logger );

	// Seed an older target batch, then add 210 newer pending logs in a different batch (>200 legacy limit).
	$old_batch = 'batch_older_than_200';
	$target_id = $logger->record( 'update_seo_metadata', 3001, 'seo:title', '', 'Approved Beyond 200', Audit_Logger::STATUS_PENDING, [ 'batch_id' => $old_batch ] );
	for ( $i = 1; $i <= 210; $i++ ) {
		$logger->record( 'update_seo_metadata', 3001, 'seo:description', '', 'Filler #' . $i, Audit_Logger::STATUS_PENDING, [ 'batch_id' => 'batch_filler_noise' ] );
	}

	$link = $portal->create_approval_link( $old_batch, 24, 'Client Alpha' );
	test_assert_true( is_array( $link ) && ! is_wp_error( $link ), 'M3.14: create_approval_link finds batch older than 200 pending logs via indexed query' );
	test_assert_same( 1, (int) ( $link['pending_count'] ?? 0 ), 'M3.15: create_approval_link reports exact pending_count=1 for old batch' );

	$tok = (string) ( $link['token'] ?? '' );
	$jti = (string) ( $link['jti'] ?? '' );

	// Verify initial state is pending.
	$store_init = get_option( Client_Approval_Portal::TOKENS_OPTION_KEY, [] );
	test_assert_same( Client_Approval_Portal::STATUS_PENDING, $store_init[ $jti ]['status'] ?? '', 'M3.16: New approval token starts in status=pending' );

	// Verify GET security headers (Cache-Control: no-store + Referrer-Policy: no-referrer).
	$get_res = $portal->handle_get( new WP_REST_Request( [], '', 'GET', '/seo-mcp/v1/approval-portal', [ 'token' => $tok, 'format' => 'json' ] ) );
	test_assert_same( 200, $get_res->get_status(), 'M3.17: GET approval portal returns 200' );
	test_assert_same( 'no-store', $get_res->headers['Cache-Control'] ?? '', 'M3.18: GET approval portal sets Cache-Control: no-store' );
	test_assert_same( 'no-referrer', $get_res->headers['Referrer-Policy'] ?? '', 'M3.19: GET approval portal sets Referrer-Policy: no-referrer' );

	// Simulate interrupted/in-flight claimed state -> verify_token and POST reject with 409 mcp_approval_token_claimed.
	$store_claimed                  = get_option( Client_Approval_Portal::TOKENS_OPTION_KEY, [] );
	$store_claimed[ $jti ]['status'] = Client_Approval_Portal::STATUS_CLAIMED;
	update_option( Client_Approval_Portal::TOKENS_OPTION_KEY, $store_claimed, false );

	$claimed_ver = $portal->verify_token( $tok );
	test_assert_error_code( 'mcp_approval_token_claimed', $claimed_ver, 'M3.20: Claimed/interrupted token returns mcp_approval_token_claimed' );
	$claimed_post = $portal->handle_post( new WP_REST_Request( [], (string) wp_json_encode( [ 'token' => $tok, 'decision' => 'approve' ] ), 'POST', '/seo-mcp/v1/approval-portal' ) );
	test_assert_same( 409, $claimed_post->get_status(), 'M3.21: Concurrent POST on claimed token returns 409 Conflict' );

	// Restore to pending and execute real POST -> transitions pending -> claimed -> completed with execution_id & headers.
	$store_claimed[ $jti ]['status'] = Client_Approval_Portal::STATUS_PENDING;
	update_option( Client_Approval_Portal::TOKENS_OPTION_KEY, $store_claimed, false );

	$post_res = $portal->handle_post( new WP_REST_Request( [], (string) wp_json_encode( [ 'token' => $tok, 'decision' => 'approve' ] ), 'POST', '/seo-mcp/v1/approval-portal' ) );
	test_assert_same( 200, $post_res->get_status(), 'M3.22: POST approval succeeds with 200' );
	test_assert_same( 'no-store', $post_res->headers['Cache-Control'] ?? '', 'M3.23: POST approval sets Cache-Control: no-store' );
	test_assert_same( 'no-referrer', $post_res->headers['Referrer-Policy'] ?? '', 'M3.24: POST approval sets Referrer-Policy: no-referrer' );
	$post_data = $post_res->get_data();
	test_assert_same( Client_Approval_Portal::STATUS_COMPLETED, $post_data['status'] ?? '', 'M3.25: POST response reports status=completed' );
	test_assert_true( str_starts_with( (string) ( $post_data['execution_id'] ?? '' ), 'exec_' ), 'M3.26: POST response includes unique execution_id' );
	test_assert_same( [ $target_id ], $post_data['succeeded_ids'] ?? [], 'M3.27: Target batch item applied cleanly' );
	test_assert_same( 'Approved Beyond 200', $adapter->get_field( 3001, 'title' ), 'M3.28: Live SEO title updated from batch > 200 logs deep' );

	$store_final = get_option( Client_Approval_Portal::TOKENS_OPTION_KEY, [] );
	test_assert_same( Client_Approval_Portal::STATUS_COMPLETED, $store_final[ $jti ]['status'] ?? '', 'M3.29: Stored token transitioned to status=completed' );
	test_assert_same( 1, (int) ( $store_final[ $jti ]['result_summary']['success_count'] ?? 0 ), 'M3.30: Stored token records result_summary.success_count=1' );
}
