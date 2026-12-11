<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;

function run_transactions_rollback_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'manage_categories' => true ],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'staging',
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	// 1. maybe_upgrade_db updates wp_seo_mcp_db_version.
	update_option( 'wp_seo_mcp_db_version', '1.3.0' );
	\WP_SEO_MCP\maybe_upgrade_db();
	test_assert_same( WP_SEO_MCP_DB_VERSION, get_option( 'wp_seo_mcp_db_version' ), 'maybe_upgrade_db upgrades version option to current DB version' );
	test_assert_true( ! empty( $GLOBALS['wpdb']->last_ddl ) && false !== strpos( $GLOBALS['wpdb']->last_ddl[0], 'snapshot_hash' ), 'dbDelta DDL includes v1.4.0 columns' );

	// 2. Non-UTC timezone conversion in Tool_GSC_Opportunities::before_after().
	$GLOBALS['wp_test_timezone'] = 'Asia/Tehran'; // +03:30
	$GLOBALS['wp_test_posts'][20] = new WP_Post( [ 'ID' => 20, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'tz-post', 'post_title' => 'TZ Post' ] );
	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_tz', [ 'read_only', 'meta_write' ] );
	$logger  = new Audit_Logger( $adapter, $auth );

	// Insert an applied log 20 days + 2 hours ago at 01:00:00 Asia/Tehran (= previous UTC day 21:30:00!).
	$utc_20d_2h_ago_ts   = strtotime( gmdate( 'Y-m-d', time() - 20 * 86400 ) . ' 21:30:00 UTC' );
	$local_str           = wp_date( 'Y-m-d H:i:s', $utc_20d_2h_ago_ts );
	$expected_local_date = wp_date( 'Y-m-d', $utc_20d_2h_ago_ts );

	$GLOBALS['wpdb']->insert(
		$logger->get_table_name(),
		[
			'created_at' => $local_str,
			'user_id'    => 1,
			'client_id'  => 'tok_tz',
			'tool_name'  => 'update_seo_metadata',
			'post_id'    => 20,
			'field_key'  => 'seo:title',
			'old_value'  => 'A',
			'new_value'  => 'B',
			'status'     => Audit_Logger::STATUS_APPLIED,
		]
	);
	$tz_log_id = (int) $GLOBALS['wpdb']->insert_id;

	if ( ! defined( 'WP_SEO_MCP_GSC_SITE_URL' ) ) {
		define( 'WP_SEO_MCP_GSC_SITE_URL', 'https://example.com/' );
	}
	// Stub GSC_Client subclass that returns deterministic analytics rows without needing real key file.
	$mock_gsc = new class extends GSC_Client {
		public function is_configured(): bool {
			return true;
		}
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			return [ [ 'clicks' => 20, 'impressions' => 200, 'ctr' => 0.1, 'position' => 4.2 ] ];
		}
	};
	$gsc_opp = new Tool_GSC_Opportunities( $mock_gsc, $logger );
	$ba_res  = $gsc_opp->handle( [ 'action' => 'before_after', 'log_id' => $tz_log_id, 'window_days' => 14 ] );
	test_assert_same( $expected_local_date, $ba_res['change_date'] ?? '', 'before_after preserves local Asia/Tehran log date without 1-day gmdate shift' );
	$GLOBALS['wp_test_timezone'] = 'UTC';

	// 3. Universal Stale Snapshot check & Approval Expiration.
	$GLOBALS['wp_test_post_meta'][20]['_wp_seo_mcp_title'] = 'Original Title';
	$id_valid = $logger->record( 'update_seo_metadata', 20, 'seo:title', 'Original Title', 'SEO Title v2', Audit_Logger::STATUS_PENDING, [ 'risk_level' => Guard::RISK_LOW ] );
	$row_valid = $logger->get_log( $id_valid );
	test_assert_true( ! empty( $row_valid['snapshot_hash'] ) && ! empty( $row_valid['expires_at'] ), 'Pending record auto-populates snapshot_hash and expires_at' );
	test_assert_same( 'tok_tz', $row_valid['client_id'] ?? '', 'Pending record stores authenticated client_id' );

	// Mutate live meta manually after staging -> triggers mcp_stale_snapshot.
	update_post_meta( 20, '_wp_seo_mcp_title', 'Manual Concurrent Edit' );
	test_assert_error_code( 'mcp_stale_snapshot', $logger->apply_staged( $id_valid ), 'apply_staged blocks stale snapshot when live SEO meta changed' );

	// Revert live meta so a fresh pending record can be approved.
	update_post_meta( 20, '_wp_seo_mcp_title', 'Original Title' );
	$id_ok1 = $logger->record( 'update_seo_metadata', 20, 'seo:title', 'Original Title', 'Approved Title 1', Audit_Logger::STATUS_PENDING );

	// Staged Elementor edit -> test wp_save_post_revision on apply_staged.
	$GLOBALS['wp_test_post_meta'][20]['_elementor_data'] = json_encode( [ [ 'id' => 'w1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'Old H' ] ] ] );
	$id_ok2 = $logger->record(
		'edit_elementor_text',
		20,
		'elementor:widget',
		json_encode( [ 'widget_id' => 'w1', 'widget_type' => 'heading', 'field' => 'title', 'text' => 'Old H' ] ),
		json_encode( [ 'widget_id' => 'w1', 'widget_type' => 'heading', 'field' => 'title', 'text' => 'New H' ] ),
		Audit_Logger::STATUS_PENDING
	);

	// Expired pending item -> triggers mcp_approval_expired.
	$id_exp = $logger->record( 'update_seo_metadata', 20, 'seo:description', '', 'Desc', Audit_Logger::STATUS_PENDING );
	$GLOBALS['wpdb']->update( $logger->get_table_name(), [ 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ], [ 'id' => $id_exp ] );
	test_assert_error_code( 'mcp_approval_expired', $logger->apply_staged( $id_exp ), 'Expired pending approval rejected with mcp_approval_expired' );

	// 4. bulk_apply_staged partial failure handling + revision creation.
	$bulk_res = $logger->bulk_apply_staged( [ $id_ok1, $id_ok2, $id_exp ] );
	test_assert_same( 2, $bulk_res['success_count'], 'bulk_apply_staged succeeds on 2 valid items' );
	test_assert_same( 1, $bulk_res['failed_count'], 'bulk_apply_staged isolates 1 expired failure' );
	test_assert_true( isset( $bulk_res['errors'][ $id_exp ] ), 'bulk_apply_staged reports error for expired ID' );
	test_assert_true( in_array( 20, $GLOBALS['wp_test_revisions'], true ), 'Elementor apply_staged triggers wp_save_post_revision' );

	$applied_row = $logger->get_log( $id_ok1 );
	test_assert_same( 1, (int) ( $applied_row['approved_by'] ?? 0 ), 'approved_by saved on apply_staged' );
	test_assert_true( ! empty( $applied_row['approved_at'] ), 'approved_at saved on apply_staged' );

	// 5. Rollback conflict + Force Rollback.
	// Manually change widget w1 text -> causes mcp_rollback_conflict on rollback($id_ok2, false).
	$GLOBALS['wp_test_post_meta'][20]['_elementor_data'] = json_encode( [ [ 'id' => 'w1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'Manual Override' ] ] ] );
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $id_ok2, false ), 'Rollback detects manual edit conflict' );
	test_assert_true( true === $logger->rollback( $id_ok2, true ), 'Force Rollback succeeds despite manual edit' );
	test_assert_same( Audit_Logger::STATUS_REVERTED, $logger->get_log( $id_ok2 )['status'] ?? '', 'Force Rollback marks status reverted' );

	// 6. bulk_reject_staged + prune_old_logs preserving pending rows.
	$id_pend_old = $logger->record( 'update_seo_metadata', 20, 'seo:focus_keyword', '', 'kw', Audit_Logger::STATUS_PENDING );
	$id_rej_old  = $logger->record( 'update_seo_metadata', 20, 'seo:focus_keyword', '', 'kw2', Audit_Logger::STATUS_PENDING );
	$rej_res     = $logger->bulk_reject_staged( [ $id_rej_old, 999999 ] );
	test_assert_same( 1, $rej_res['success_count'], 'bulk_reject_staged rejects valid pending row' );
	test_assert_same( 1, $rej_res['failed_count'], 'bulk_reject_staged reports invalid ID' );

	$old_date = gmdate( 'Y-m-d H:i:s', time() - ( 120 * 86400 ) );
	$GLOBALS['wpdb']->update( $logger->get_table_name(), [ 'created_at' => $old_date ], [ 'id' => $id_rej_old ] );
	$GLOBALS['wpdb']->update( $logger->get_table_name(), [ 'created_at' => $old_date ], [ 'id' => $id_pend_old ] );

	$pruned = $logger->prune_old_logs( 90 );
	test_assert_true( $pruned >= 1, 'prune_old_logs deletes old finalized rows' );
	test_assert_true( null === $logger->get_log( $id_rej_old ), 'Old rejected row deleted by prune_old_logs' );
	test_assert_true( null !== $logger->get_log( $id_pend_old ), 'Old PENDING row preserved by prune_old_logs' );
}
