<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Redirect_Adapter;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\IndexNow_Client;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Integrations\Llms_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;
use WP_SEO_MCP\Tools\Tool_Redirects;

function run_wave8b_indexnow_watchdog_redirects_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];

	// =========================================================================
	// 1. IndexNow Opt-in, Virtual Key Verification & Auto-Ping
	// =========================================================================
	$defaults = \WP_SEO_MCP\get_default_settings();
	test_assert_same( false, $defaults['enable_indexnow'], '8B.1: enable_indexnow defaults to false (opt-in)' );

	$adapter  = new Native_Adapter();
	$llms     = new Llms_Runtime( $adapter );
	$indexnow = new IndexNow_Client( $adapter );

	$idx_key = 'abcdef1234567890abcdef1234567890';
	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'staging',
			'allowed_post_types' => [ 'post', 'page' ],
			'enable_indexnow'    => false,
			'indexnow_key'       => $idx_key,
		],
		false
	);

	test_assert_same( null, $llms->get_virtual_response( '/' . $idx_key . '.txt' ), '8B.2: IndexNow virtual key returns null when opt-in is OFF' );
	$off_res = $indexnow->submit_urls( [ 'https://example.com/test-post/' ] );
	test_assert_same( false, $off_res['sent'], '8B.3: IndexNow submit_urls does not send when opt-in is OFF' );
	test_assert_same( 'disabled', $off_res['reason'] ?? '', '8B.4: IndexNow returns disabled reason when OFF' );

	// Enable IndexNow
	$settings                    = \WP_SEO_MCP\get_settings();
	$settings['enable_indexnow'] = true;
	update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

	$key_resp = $llms->get_virtual_response( '/' . $idx_key . '.txt' );
	test_assert_true( is_array( $key_resp ) && 200 === $key_resp['status'] && $idx_key === $key_resp['body'], '8B.5: IndexNow virtual key file served at /{key}.txt when ON' );

	$GLOBALS['wp_test_posts'][8201] = new WP_Post(
		[
			'ID'           => 8201,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'دوره آموزش سئو فنی',
			'post_name'    => 'technical-seo-course',
			'post_content' => '<p>محتوای تخصصی دوره آموزش سئو فنی و بهینه‌سازی سرعت.</p>',
		]
	);
	$GLOBALS['wp_test_posts'][8202] = new WP_Post(
		[
			'ID'           => 8202,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'صفحه نوایندکس',
			'post_name'    => 'noindex-secret',
			'post_content' => '<p>نباید پینگ شود.</p>',
		]
	);
	$adapter->update_robots( 8202, [ 'noindex', 'follow' ] );

	$GLOBALS['wp_test_http_calls']   = [];
	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 202 ],
		'body'     => '',
	];

	$ping_res = $indexnow->notify_post_ids( [ 8201, 8202 ], 'test_manual' );
	test_assert_true( ! empty( $ping_res['sent'] ) && 202 === (int) $ping_res['http_status'], '8B.6: IndexNow notify_post_ids succeeds with HTTP 202' );
	test_assert_same( 1, (int) ( $ping_res['url_count'] ?? 0 ), '8B.7: IndexNow skips noindex post and pings only eligible published URL' );
	test_assert_true( ! empty( $GLOBALS['wp_test_http_calls'] ), '8B.8: IndexNow executed wp_remote_post call' );
	$last_http = end( $GLOBALS['wp_test_http_calls'] );
	test_assert_same( IndexNow_Client::ENDPOINT_URL, $last_http['url'] ?? '', '8B.9: IndexNow posts to official api.indexnow.org endpoint' );

	// Auto-ping hook on Audit_Logger::apply_staged
	$indexnow->register();
	$auth   = new Auth();
	$guard  = new Guard( $auth );
	$logger = new Audit_Logger( $adapter, $auth );

	$log_id = $logger->record( 'update_seo_metadata', 8201, 'seo:title', '', 'عنوان جدید سئو فنی', Audit_Logger::STATUS_PENDING );
	$GLOBALS['wp_test_http_calls']   = [];
	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => '',
	];
	$applied = $logger->apply_staged( $log_id );
	test_assert_same( true, $applied, '8B.10: Audit_Logger::apply_staged applies pending meta change' );
	test_assert_same( 1, count( $GLOBALS['wp_test_http_calls'] ), '8B.11: apply_staged automatically triggers IndexNow ping when enabled' );

	// Disable IndexNow for remaining tests
	$settings['enable_indexnow'] = false;
	update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

	// =========================================================================
	// 2. Post-Change Impact Watchdog (14-day window + One-Click Rollback)
	// =========================================================================
	$gsc_store  = new GSC_Store();
	$gsc_client = new GSC_Client();

	// Backdate applied log #1 to 20 days ago so 14-day window + 3-day lag is ready.
	$change_ts   = time() - ( 20 * 86400 );
	$change_dt   = gmdate( 'Y-m-d H:i:s', $change_ts );
	$before_date = gmdate( 'Y-m-d', $change_ts - ( 5 * 86400 ) );
	$after_date  = gmdate( 'Y-m-d', $change_ts + ( 5 * 86400 ) );

	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'][ $log_id ]['created_at']  = $change_dt;
	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'][ $log_id ]['approved_at'] = $change_dt;

	// Also insert a recent applied log (3 days ago) to verify pending_window_changes count.
	$recent_log_id = $logger->record( 'update_seo_metadata', 8201, 'description', 'old', 'new', Audit_Logger::STATUS_APPLIED );
	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'][ $recent_log_id ]['created_at'] = gmdate( 'Y-m-d H:i:s', time() - ( 3 * 86400 ) );

	$page_url = (string) get_permalink( 8201 );
	$GLOBALS['wpdb']->insert(
		'wp_seo_mcp_gsc_metrics',
		[
			'metric_date'    => $before_date,
			'dimension_type' => 'page',
			'url_hash'       => md5( $page_url ),
			'page_url'       => $page_url,
			'post_id'        => 8201,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 100,
			'impressions'    => 1000,
			'ctr'            => 0.10,
			'position'       => 4.2,
			'synced_at'      => gmdate( 'Y-m-d H:i:s' ),
		]
	);
	$GLOBALS['wpdb']->insert(
		'wp_seo_mcp_gsc_metrics',
		[
			'metric_date'    => $after_date,
			'dimension_type' => 'page',
			'url_hash'       => md5( $page_url ),
			'page_url'       => $page_url,
			'post_id'        => 8201,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 40,
			'impressions'    => 1000,
			'ctr'            => 0.04,
			'position'       => 9.8,
			'synced_at'      => gmdate( 'Y-m-d H:i:s' ),
		]
	);

	$tool_gsc_opps = new Tool_GSC_Opportunities( $gsc_client, $logger, $gsc_store, $guard, $adapter );
	$watchdog      = $tool_gsc_opps->handle( [ 'action' => 'impact_watchdog', 'window_days' => 14 ] );

	test_assert_true( is_array( $watchdog ) && ! is_wp_error( $watchdog ), '8B.12: impact_watchdog action executes cleanly' );
	test_assert_same( 1, (int) ( $watchdog['alerts_count'] ?? 0 ), '8B.13: Watchdog detects 1 post-change drop alert' );
	test_assert_same( 1, (int) ( $watchdog['pending_window_changes'] ?? 0 ), '8B.14: Watchdog tracks 1 recent change still inside observation window' );
	$alert = $watchdog['alerts'][0] ?? [];
	test_assert_same( 'critical', $alert['severity'] ?? '', '8B.15: Severe 60% click + rank drop classified as critical' );
	test_assert_same( $log_id, (int) ( $alert['rollback_proposal']['log_id'] ?? 0 ), '8B.16: Alert includes One-Click Rollback proposal for exact log_id' );
	test_assert_true( ! empty( $alert['rollback_proposal']['one_click_ready'] ), '8B.17: Rollback proposal marked one_click_ready' );
	test_assert_true( count( (array) ( $alert['triggers'] ?? [] ) ) >= 3, '8B.18: Alert reports clicks, CTR, and position drop triggers' );

	// =========================================================================
	// 3. 404 to Bulk Redirect Proposals (Multi-Factor Persian + Content_Indexer)
	// =========================================================================
	$GLOBALS['wp_test_posts'][8203] = new WP_Post(
		[
			'ID'           => 8203,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'آموزش کامل سئو وردپرس',
			'post_name'    => 'آموزش-سئو-وردپرس',
			'post_content' => '<h2>بهینه‌سازی سئو وردپرس</h2><p>راهنمای جامع سئو و تولید محتوا در وردپرس.</p>',
		]
	);

	$indexer     = new Content_Indexer( $guard, $adapter );
	$link_engine = new Internal_Link_Engine( $indexer );
	$redir_adapt = new RankMath_Redirect_Adapter();
	$job_runner  = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth, $redir_adapt, $indexer, $link_engine );

	// Index posts so Content_Indexer token matching is active
	$indexer->index_batch( 1, 20, true );

	// Seed 404 logs (Arabic Yeh/Kaf variant + unrelated junk) and an existing redirect
	$GLOBALS['wpdb']->tables['wp_rank_math_404_logs'] = [
		1 => [ 'id' => 1, 'uri' => 'آموزش-سئو-وردپرس-جديد', 'times_accessed' => 42, 'accessed' => gmdate( 'Y-m-d H:i:s' ) ],
		2 => [ 'id' => 2, 'uri' => 'old-already-redirected', 'times_accessed' => 15, 'accessed' => gmdate( 'Y-m-d H:i:s' ) ],
		3 => [ 'id' => 3, 'uri' => 'zzzz-completely-unrelated-999', 'times_accessed' => 3, 'accessed' => gmdate( 'Y-m-d H:i:s' ) ],
	];
	$GLOBALS['wpdb']->tables['wp_rank_math_redirections'] = [
		1 => [
			'id'          => 1,
			'sources'     => serialize( [ [ 'pattern' => 'old-already-redirected', 'comparison' => 'exact' ] ] ),
			'url_to'      => 'https://example.com/technical-seo-course/',
			'header_code' => 301,
			'status'      => 'active',
		],
	];

	// Authenticate admin token with technical_admin scope
	$auth->set_client_context( 'tok_wave8b', [ 'read_only', 'technical_admin' ] );

	$tool_redirects = new Tool_Redirects( $guard, $logger, $redir_adapt, $adapter, $indexer, $gsc_store, $job_runner );
	$bulk_prop      = $tool_redirects->handle(
		[
			'action'         => 'propose_bulk_redirects',
			'min_confidence' => 50,
			'create_job'     => true,
			'dry_run'        => false,
		]
	);

	test_assert_true( is_array( $bulk_prop ) && ! is_wp_error( $bulk_prop ), '8B.19: propose_bulk_redirects executes cleanly' );
	test_assert_same( 1, (int) ( $bulk_prop['proposals_count'] ?? 0 ), '8B.20: Matches 1 high-confidence Persian 404 URI' );
	test_assert_same( 2, (int) ( $bulk_prop['skipped_count'] ?? 0 ), '8B.21: Skips already-redirected and low-confidence 404 URIs' );
	test_assert_same( 8203, (int) ( $bulk_prop['proposals'][0]['target_post_id'] ?? 0 ), '8B.22: Resolves Arabic Yeh variant to Persian post 8203' );
	test_assert_true( ! empty( $bulk_prop['job']['batch_id'] ), '8B.23: Creates ready bulk_redirects job in Bulk_Job_Runner' );
	test_assert_same( 'bulk_redirects', $bulk_prop['job']['job_type'] ?? '', '8B.24: Created job has job_type=bulk_redirects' );
}
