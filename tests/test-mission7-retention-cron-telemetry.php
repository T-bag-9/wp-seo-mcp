<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\AI_Bot_Telemetry;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Security\OAuth_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission7_retention_cron_telemetry_tests(): void {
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
			'log_retention_days' => 90,
		],
		false
	);

	// =========================================================================
	// 1. F-13: AI_Bot_Telemetry::get_summary() SQL GROUP BY (No 500-Row Truncation)
	// =========================================================================
	$telemetry = new AI_Bot_Telemetry();
	$today     = gmdate( 'Y-m-d' );

	// Seed 650 distinct daily bot_hits rows (> legacy 500-row truncation ceiling).
	// Post 7001 gets 600 rows x 2 hits = 1200 hits (OAI-SearchBot crawler).
	// Post 7002 gets 50 rows x 3 hits = 150 hits (ChatGPT-Referral).
	$GLOBALS['wp_test_posts'][7001] = new WP_Post( [ 'ID' => 7001, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'top-ai-post-1', 'post_title' => 'Top AI Post 1' ] );
	$GLOBALS['wp_test_posts'][7002] = new WP_Post( [ 'ID' => 7002, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'top-ai-post-2', 'post_title' => 'Top AI Post 2' ] );

	$auto_id = 1;
	for ( $i = 0; $i < 600; $i++ ) {
		$GLOBALS['wpdb']->tables['wp_seo_mcp_bot_hits'][ $auto_id ] = [
			'id'         => $auto_id,
			'hit_date'   => $today,
			'post_id'    => 7001,
			'bot_family' => 'OAI-SearchBot',
			'hit_type'   => 'crawler',
			'hits'       => 2,
		];
		$auto_id++;
	}
	for ( $i = 0; $i < 50; $i++ ) {
		$GLOBALS['wpdb']->tables['wp_seo_mcp_bot_hits'][ $auto_id ] = [
			'id'         => $auto_id,
			'hit_date'   => $today,
			'post_id'    => 7002,
			'bot_family' => 'ChatGPT-Referral',
			'hit_type'   => 'referral',
			'hits'       => 3,
		];
		$auto_id++;
	}
	// Add an old row from 120 days ago (should be excluded from 30-day summary and pruned by retention).
	$GLOBALS['wpdb']->tables['wp_seo_mcp_bot_hits'][ $auto_id ] = [
		'id'         => $auto_id,
		'hit_date'   => gmdate( 'Y-m-d', time() - ( 120 * 86400 ) ),
		'post_id'    => 7001,
		'bot_family' => 'GPTBot',
		'hit_type'   => 'crawler',
		'hits'       => 99,
	];

	$summary = $telemetry->get_summary( 30, 5 );
	test_assert_same( 1350, (int) ( $summary['total_hits'] ?? 0 ), 'M7.1: SQL GROUP BY aggregates all 650 rows (1350 hits) with zero 500-row truncation' );
	test_assert_same( 1200, (int) ( $summary['crawler_hits'] ?? 0 ), 'M7.2: crawler_hits equals exact 1200' );
	test_assert_same( 150, (int) ( $summary['referral_hits'] ?? 0 ), 'M7.3: referral_hits equals exact 150' );
	test_assert_same( 1200, (int) ( $summary['by_category']['ai_search'] ?? 0 ), 'M7.4: by_category.ai_search equals 1200' );
	test_assert_same( 150, (int) ( $summary['by_category']['referral'] ?? 0 ), 'M7.5: by_category.referral equals 150' );
	test_assert_same( 2, count( $summary['by_bot_family'] ?? [] ), 'M7.6: by_bot_family groups into 2 distinct bot families' );
	test_assert_same( 'OAI-SearchBot', $summary['by_bot_family'][0]['bot_family'] ?? '', 'M7.7: Top bot family is OAI-SearchBot' );
	test_assert_same( 7001, (int) ( $summary['top_posts'][0]['post_id'] ?? 0 ), 'M7.8: Top post ranked #1 is 7001' );
	test_assert_same( 1200, (int) ( $summary['top_posts'][0]['total_hits'] ?? 0 ), 'M7.9: Top post 7001 has exact 1200 hits' );
	test_assert_same( 7002, (int) ( $summary['top_posts'][1]['post_id'] ?? 0 ), 'M7.10: Top post ranked #2 is 7002' );
	test_assert_same( 150, (int) ( $summary['top_posts'][1]['referral_hits'] ?? 0 ), 'M7.11: Post 7002 has exact 150 referral_hits' );

	// =========================================================================
	// 2. F-14: Bulk_Job_Runner::prune_old_jobs() Preserves Active Jobs
	// =========================================================================
	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );
	$runner  = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth );

	$old_ts = gmdate( 'Y-m-d H:i:s', time() - ( 45 * 86400 ) );
	$new_ts = gmdate( 'Y-m-d H:i:s', time() - ( 5 * 86400 ) );

	$GLOBALS['wpdb']->tables['wp_seo_mcp_jobs'] = [
		1 => [ 'id' => 1, 'batch_id' => 'b_old_done', 'status' => 'completed', 'updated_at' => $old_ts ],
		2 => [ 'id' => 2, 'batch_id' => 'b_old_canc', 'status' => 'cancelled', 'updated_at' => $old_ts ],
		3 => [ 'id' => 3, 'batch_id' => 'b_old_run', 'status' => 'running', 'updated_at' => $old_ts ],
		4 => [ 'id' => 4, 'batch_id' => 'b_old_pause', 'status' => 'paused', 'updated_at' => $old_ts ],
		5 => [ 'id' => 5, 'batch_id' => 'b_new_done', 'status' => 'completed', 'updated_at' => $new_ts ],
	];

	$pruned_jobs = $runner->prune_old_jobs( 30 );
	test_assert_same( 2, $pruned_jobs, 'M7.12: prune_old_jobs deletes 2 old completed/cancelled jobs' );
	test_assert_true( ! isset( $GLOBALS['wpdb']->tables['wp_seo_mcp_jobs'][1] ), 'M7.13: Old completed job deleted' );
	test_assert_true( ! isset( $GLOBALS['wpdb']->tables['wp_seo_mcp_jobs'][2] ), 'M7.14: Old cancelled job deleted' );
	test_assert_true( isset( $GLOBALS['wpdb']->tables['wp_seo_mcp_jobs'][3] ), 'M7.15: Active running job preserved' );
	test_assert_true( isset( $GLOBALS['wpdb']->tables['wp_seo_mcp_jobs'][4] ), 'M7.16: Paused job preserved' );
	test_assert_true( isset( $GLOBALS['wpdb']->tables['wp_seo_mcp_jobs'][5] ), 'M7.17: Recent completed job preserved' );

	// =========================================================================
	// 3. F-14: Daily Retention Cron (run_daily_retention + Atomic Lock + Uninstall)
	// =========================================================================
	// Seed old finalized log, old GSC row, expired OAuth access/refresh tokens, and old completed job.
	$old_log_id = $logger->record( 'update_seo_metadata', 7001, 'seo:title', 'a', 'b', Audit_Logger::STATUS_APPLIED );
	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'][ $old_log_id ]['created_at'] = '2020-01-01 00:00:00';

	$gsc_store = new GSC_Store();
	$GLOBALS['wpdb']->insert(
		$gsc_store->get_table_name(),
		[
			'metric_date'    => '2020-01-01',
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'url_hash'       => md5( '/old' ),
			'page_url'       => 'https://example.com/old/',
			'post_id'        => 7001,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 1,
			'impressions'    => 10,
			'ctr'            => 0.1,
			'position'       => 5.0,
			'synced_at'      => '2020-01-01 00:00:00',
		]
	);

	update_option(
		OAuth_Server::ACCESS_TOKENS_OPTION_KEY,
		[
			hash( 'sha256', 'wsmcp_oa_exp_m7' ) => [ 'client_id' => 'c1', 'user_id' => 1, 'expires_at' => time() - 60 ],
		],
		false
	);
	update_option(
		OAuth_Server::REFRESH_TOKENS_OPTION_KEY,
		[
			hash( 'sha256', 'wsmcp_oar_exp_m7' ) => [ 'client_id' => 'c1', 'user_id' => 1, 'expires_at' => time() - 60 ],
		],
		false
	);
	$GLOBALS['wpdb']->tables['wp_seo_mcp_jobs'][6] = [
		'id'         => 6,
		'batch_id'   => 'b_old_cron',
		'status'     => 'completed',
		'updated_at' => $old_ts,
	];

	// While retention lock is held, run_daily_retention() skips cleanly.
	$ret_lock = '_wp_seo_mcp_lock_daily_retention';
	$held     = Atomic_Lock::acquire( $ret_lock, 60, 0 );
	$skipped  = \WP_SEO_MCP\run_daily_retention();
	test_assert_same( true, $skipped['skipped_locked'] ?? false, 'M7.18: run_daily_retention skips when retention lock is held' );
	Atomic_Lock::release( $ret_lock, (string) $held );

	// Execute daily retention cleanly.
	$ret_res = \WP_SEO_MCP\run_daily_retention();
	test_assert_same( false, $ret_res['skipped_locked'] ?? true, 'M7.19: run_daily_retention executes when lock is free' );
	test_assert_same( 1, (int) ( $ret_res['pruned_logs'] ?? 0 ), 'M7.20: Daily retention pruned 1 old finalized log' );
	test_assert_same( 1, (int) ( $ret_res['pruned_gsc'] ?? 0 ), 'M7.21: Daily retention pruned 1 old GSC row' );
	test_assert_same( 1, (int) ( $ret_res['pruned_oauth_access'] ?? 0 ), 'M7.22: Daily retention pruned 1 expired OAuth access token' );
	test_assert_same( 1, (int) ( $ret_res['pruned_oauth_refresh'] ?? 0 ), 'M7.23: Daily retention pruned 1 expired OAuth refresh token' );
	test_assert_same( 1, (int) ( $ret_res['pruned_bot_hits'] ?? 0 ), 'M7.24: Daily retention pruned 1 old bot_hits row (> 90d)' );
	test_assert_same( 1, (int) ( $ret_res['pruned_jobs'] ?? 0 ), 'M7.25: Daily retention pruned 1 old completed job (> 30d)' );
	test_assert_true( ! array_key_exists( $ret_lock, $GLOBALS['wp_test_options'] ), 'M7.26: Daily retention releases lock cleanly' );

	// Verify bootstrap hooks cron action and uninstall.php clears cron hook.
	\WP_SEO_MCP\bootstrap();
	test_assert_true( false !== has_action( WP_SEO_MCP_RETENTION_CRON_HOOK ), 'M7.27: bootstrap() hooks WP_SEO_MCP_RETENTION_CRON_HOOK' );
	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( str_contains( $uninstall_src, 'wp_seo_mcp_daily_retention' ), 'M7.28: uninstall.php clears wp_seo_mcp_daily_retention cron hook' );
}
