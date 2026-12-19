<?php
declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$wp_seo_mcp_cleanup_site = static function (): void {
	global $wpdb;

	// ۱. حذف تنظیمات و نسخه دیتابیس افزونه.
	delete_option( 'wp_seo_mcp_settings' );
	delete_option( 'wp_seo_mcp_token_telemetry' );
	delete_option( 'wp_seo_mcp_db_version' );
	delete_option( 'wp_seo_mcp_llms_txt' );
	delete_option( 'wp_seo_mcp_gsc_config' );
	delete_option( 'wp_seo_mcp_report_branding' );
	delete_option( 'wp_seo_mcp_log_locks' );
	delete_option( 'wp_seo_mcp_lock_timestamps' );
	delete_option( 'wp_seo_mcp_oauth_clients' );
	delete_option( 'wp_seo_mcp_oauth_tokens' );
	delete_option( 'wp_seo_mcp_oauth_refresh_tokens' );
	delete_option( 'wp_seo_mcp_indexnow_last_status' );
	delete_option( 'wp_seo_mcp_approval_tokens' );
	delete_option( 'wp_seo_mcp_cwv_history' );
	delete_option( 'wp_seo_mcp_crawler_policy' );
	delete_option( 'wp_seo_mcp_gsc_inspection_quota' );
	delete_option( 'wp_seo_mcp_webhooks' );
	delete_option( 'wp_seo_mcp_webhook_outbox' );
	delete_option( 'wp_seo_mcp_site_id' );
	delete_option( 'wp_seo_mcp_license_state' );
	delete_option( 'wp_seo_mcp_policies' );
	delete_option( 'wp_seo_mcp_byok_dataforseo' );
	delete_option( 'wp_seo_mcp_byok_dataforseo_usage' );
	delete_option( 'wp_seo_mcp_byok_serper' );
	delete_option( 'wp_seo_mcp_byok_serper_usage' );
	delete_option( 'wp_seo_mcp_byok_psi' );
	delete_option( 'wp_seo_mcp_zero_result_searches' );
	delete_option( 'wp_seo_mcp_perf_tweaks' );
	delete_option( 'wp_seo_mcp_byok_cloudflare' );
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( 'wp_seo_mcp_process_webhook_outbox' );
		wp_clear_scheduled_hook( 'wp_seo_mcp_daily_retention' );
		wp_clear_scheduled_hook( 'wp_seo_mcp_daily_watchdog' );
	}

	// ۲. حذف جدول لاگ، صف تایید، ایندکس محتوا و عملیات گروهی.
	$table_name     = $wpdb->prefix . 'seo_mcp_logs';
	$index_table    = $wpdb->prefix . 'seo_mcp_index';
	$jobs_table     = $wpdb->prefix . 'seo_mcp_jobs';
	$gsc_table      = $wpdb->prefix . 'seo_mcp_gsc_metrics';
	$bot_hits_table  = $wpdb->prefix . 'seo_mcp_bot_hits';
	$snapshots_table = $wpdb->prefix . 'seo_mcp_snapshots';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$index_table}" );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$jobs_table}" );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$gsc_table}" );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$bot_hits_table}" );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$snapshots_table}" );

	// ۳. پاکسازی Transientهای Rate Limit، کش GSC، قفل‌ها، اسنپ‌شات‌های قدیمی و نمایش یک‌باره توکن.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_wp_seo_mcp_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_wp_seo_mcp_' ) . '%',
			$wpdb->esc_like( '_wp_seo_mcp_dcr_rl_' ) . '%',
			$wpdb->esc_like( '_wp_seo_mcp_oa_lock_' ) . '%',
			$wpdb->esc_like( '_wp_seo_mcp_lock_' ) . '%',
			$wpdb->esc_like( 'wp_seo_mcp_regression_baseline_' ) . '%'
		)
	);
};

if (
	function_exists( 'is_multisite' ) && is_multisite()
	&& function_exists( 'get_sites' )
	&& function_exists( 'switch_to_blog' )
	&& function_exists( 'restore_current_blog' )
) {
	$site_ids = get_sites( [ 'fields' => 'ids', 'number' => 0 ] );
	if ( is_array( $site_ids ) && ! empty( $site_ids ) ) {
		foreach ( $site_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			try {
				$wp_seo_mcp_cleanup_site();
			} finally {
				restore_current_blog();
			}
		}
	} else {
		$wp_seo_mcp_cleanup_site();
	}
} else {
	$wp_seo_mcp_cleanup_site();
}
