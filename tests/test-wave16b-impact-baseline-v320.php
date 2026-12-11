<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Decay_Engine;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;

function run_wave16b_impact_baseline_v320_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Official v3.2.0 Version Contract
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '3.2.0', '>=' ), '16B.1: WP_SEO_MCP_VERSION is >= 3.2.0' );
	$plugin_src = (string) file_get_contents( WP_SEO_MCP_FILE );
	test_assert_true( false !== strpos( $plugin_src, 'Version:     ' . WP_SEO_MCP_VERSION ), '16B.2: wp-seo-mcp.php header matches WP_SEO_MCP_VERSION' );

	// =========================================================================
	// 2. Pure Site Baseline Evaluation Math (Outperform / Underperform / Site-Wide Shift)
	// =========================================================================
	$outperform = Content_Decay_Engine::evaluate_site_baseline_metrics(
		[ 'clicks' => 100, 'impressions' => 1000, 'ctr_percent' => 10.0 ],
		[ 'clicks' => 140, 'impressions' => 1000, 'ctr_percent' => 14.0 ],
		[ 'clicks' => 1000, 'impressions' => 10000, 'ctr_percent' => 10.0 ],
		[ 'clicks' => 1050, 'impressions' => 10000, 'ctr_percent' => 10.5 ]
	);
	test_assert_same( true, $outperform['available'], '16B.3: Baseline available=true' );
	test_assert_same( 40.0, $outperform['page_clicks_change_pct'], '16B.3: Page clicks +40.0%' );
	test_assert_same( 5.0, $outperform['site_clicks_change_pct'], '16B.3: Site clicks +5.0%' );
	test_assert_same( 35.0, $outperform['relative_clicks_lift_pct'], '16B.3: Relative clicks lift = +35.0%' );
	test_assert_same( 3.5, $outperform['relative_ctr_lift_pp'], '16B.3: Relative CTR lift = +3.5pp' );
	test_assert_same( 'outperforming_site', $outperform['assessment'], '16B.3: Classified as outperforming_site' );
	test_assert_same( false, $outperform['possible_site_wide_shift'], '16B.3: Not a site-wide drop' );

	$underperform = Content_Decay_Engine::evaluate_site_baseline_metrics(
		[ 'clicks' => 100, 'impressions' => 1000, 'ctr_percent' => 10.0 ],
		[ 'clicks' => 65, 'impressions' => 1000, 'ctr_percent' => 6.5 ],
		[ 'clicks' => 1000, 'impressions' => 10000, 'ctr_percent' => 10.0 ],
		[ 'clicks' => 1100, 'impressions' => 10000, 'ctr_percent' => 11.0 ]
	);
	test_assert_same( -45.0, $underperform['relative_clicks_lift_pct'], '16B.4: Relative clicks lift = -45.0%' );
	test_assert_same( 'underperforming_site', $underperform['assessment'], '16B.4: Classified as underperforming_site' );
	test_assert_same( false, $underperform['possible_site_wide_shift'], '16B.4: Site grew, so NOT a site-wide shift' );

	$seasonal_dip = Content_Decay_Engine::evaluate_site_baseline_metrics(
		[ 'clicks' => 100, 'impressions' => 1000, 'ctr_percent' => 10.0 ],
		[ 'clicks' => 70, 'impressions' => 700, 'ctr_percent' => 10.0 ],
		[ 'clicks' => 1000, 'impressions' => 10000, 'ctr_percent' => 10.0 ],
		[ 'clicks' => 720, 'impressions' => 7200, 'ctr_percent' => 10.0 ]
	);
	test_assert_same( -2.0, $seasonal_dip['relative_clicks_lift_pct'], '16B.5: Seasonal dip relative lift = -2.0%' );
	test_assert_same( 'aligned_with_site_trend', $seasonal_dip['assessment'], '16B.5: Seasonal dip classified as aligned_with_site_trend' );
	test_assert_same( true, $seasonal_dip['possible_site_wide_shift'], '16B.5: Flags possible_site_wide_shift=true' );
	test_assert_true( false !== strpos( (string) $seasonal_dip['attribution_note'], 'correlation' ), '16B.5: Attribution note distinguishes correlation from causation' );

	// =========================================================================
	// 3. Setup Environment for before_after, impact_watchdog & change_impact Report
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
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
		],
		false
	);

	$GLOBALS['wp_test_posts'][16201] = new WP_Post(
		[ 'ID' => 16201, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'winner-page', 'post_title' => 'صفحه برنده' ]
	);
	$GLOBALS['wp_test_posts'][16202] = new WP_Post(
		[ 'ID' => 16202, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'seasonal-page', 'post_title' => 'صفحه فصلی' ]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_16b', Auth::ALLOWED_SCOPES );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );
	$store   = new GSC_Store();

	$change_ts   = time() - ( 22 * 86400 );
	$change_date = gmdate( 'Y-m-d', $change_ts );

	$win_log_id = $logger->record( 'update_seo_metadata', 16201, 'seo:title', 'عنوان قدیم', 'عنوان جدید قوی', Audit_Logger::STATUS_APPLIED );
	$sea_log_id = $logger->record( 'update_seo_metadata', 16202, 'seo:title', 'عنوان فصلی قدیم', 'عنوان فصلی جدید', Audit_Logger::STATUS_APPLIED );
	foreach ( $GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] as &$lrow ) {
		$lrow['created_at']  = $change_date . ' 10:00:00';
		$lrow['approved_at'] = $change_date . ' 10:00:00';
	}
	unset( $lrow );

	$mock_client = new class extends GSC_Client {
		public int $call_idx = 0;
		public function is_configured(): bool {
			return true;
		}
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$this->call_idx++;
			// First call = before window (100 clicks), Second call = after window (150 clicks)
			if ( 1 === ( $this->call_idx % 2 ) ) {
				return [ [ 'clicks' => 100, 'impressions' => 1000, 'ctr' => 0.1, 'position' => 6.0 ] ];
			}
			return [ [ 'clicks' => 150, 'impressions' => 1000, 'ctr' => 0.15, 'position' => 4.5 ] ];
		}
	};

	$opp_tool = new Tool_GSC_Opportunities( $mock_client, $logger, $store, $guard, $adapter );

	// 3a. before_after with empty local GSC_Store -> baseline_unavailable gracefully
	$ba_no_store = $opp_tool->handle( [ 'action' => 'before_after', 'log_id' => $win_log_id, 'window_days' => 14 ] );
	test_assert_same( 'ready', $ba_no_store['status'] ?? '', '16B.6: before_after ready even when local store has no baseline rows' );
	test_assert_same( false, $ba_no_store['site_baseline']['available'] ?? true, '16B.6: site_baseline.available=false when store empty' );
	test_assert_same( 'baseline_unavailable', $ba_no_store['site_baseline']['assessment'] ?? '', '16B.6: assessment=baseline_unavailable' );
	test_assert_true( ! empty( $ba_no_store['attribution_note'] ), '16B.6: before_after includes attribution_note' );

	// 3b. Seed local GSC_Store with site-wide data:
	// Winner page (16201): 100 -> 150 clicks (+50%), while rest of site stayed flat (900 -> 900).
	// Total site: 1000 -> 1050 (+5%) -> relative lift = +45% (outperforming_site)!
	$table = $store->get_table_name();
	for ( $d_off = 14; $d_off >= 1; $d_off-- ) {
		$d = gmdate( 'Y-m-d', $change_ts - ( $d_off * 86400 ) );
		$GLOBALS['wpdb']->insert(
			$table,
			[
				'metric_date' => $d, 'dimension_type' => 'page', 'search_scope' => 'web',
				'url_hash' => md5( 'https://example.com/winner-page/' ), 'page_url' => 'https://example.com/winner-page/',
				'post_id' => 16201, 'query_hash' => '', 'query_text' => '',
				'clicks' => 10, 'impressions' => 100, 'ctr' => 0.1, 'position' => 6.0, 'synced_at' => '2026-12-08 00:00:00',
			]
		);
		$GLOBALS['wpdb']->insert(
			$table,
			[
				'metric_date' => $d, 'dimension_type' => 'page', 'search_scope' => 'web',
				'url_hash' => md5( 'https://example.com/other-site-pages/' ), 'page_url' => 'https://example.com/other-site-pages/',
				'post_id' => 0, 'query_hash' => '', 'query_text' => '',
				'clicks' => 90, 'impressions' => 900, 'ctr' => 0.1, 'position' => 5.0, 'synced_at' => '2026-12-08 00:00:00',
			]
		);
	}
	for ( $d_off = 0; $d_off < 14; $d_off++ ) {
		$d = gmdate( 'Y-m-d', $change_ts + ( $d_off * 86400 ) );
		$GLOBALS['wpdb']->insert(
			$table,
			[
				'metric_date' => $d, 'dimension_type' => 'page', 'search_scope' => 'web',
				'url_hash' => md5( 'https://example.com/winner-page/' ), 'page_url' => 'https://example.com/winner-page/',
				'post_id' => 16201, 'query_hash' => '', 'query_text' => '',
				'clicks' => 15, 'impressions' => 100, 'ctr' => 0.15, 'position' => 4.5, 'synced_at' => '2026-12-08 00:00:00',
			]
		);
		$GLOBALS['wpdb']->insert(
			$table,
			[
				'metric_date' => $d, 'dimension_type' => 'page', 'search_scope' => 'web',
				'url_hash' => md5( 'https://example.com/other-site-pages/' ), 'page_url' => 'https://example.com/other-site-pages/',
				'post_id' => 0, 'query_hash' => '', 'query_text' => '',
				'clicks' => 90, 'impressions' => 900, 'ctr' => 0.1, 'position' => 5.0, 'synced_at' => '2026-12-08 00:00:00',
			]
		);
	}

	$ba_with_base = $opp_tool->handle( [ 'action' => 'before_after', 'log_id' => $win_log_id, 'window_days' => 14 ] );
	test_assert_same( true, $ba_with_base['site_baseline']['available'] ?? false, '16B.7: before_after computes live site_baseline from local GSC_Store' );
	test_assert_same( 5.0, $ba_with_base['site_baseline']['site_clicks_change_pct'] ?? null, '16B.7: Site clicks change = +5.0%' );
	test_assert_same( 45.0, $ba_with_base['site_baseline']['relative_clicks_lift_pct'] ?? null, '16B.7: Relative clicks lift = +45.0%' );
	test_assert_same( 'outperforming_site', $ba_with_base['site_baseline']['assessment'] ?? '', '16B.7: Classified as outperforming_site' );

	// =========================================================================
	// 4. Report_Generator change_impact (JSON / CSV / HTML) with Site Baseline & Attribution
	// =========================================================================
	$report_gen = new Report_Generator( $guard, $adapter, $logger, null, null, null, $store );

	$ci_json = $report_gen->generate( 'change_impact', 'json', [ 'days' => 60, 'limit' => 20 ] );
	test_assert_true( ! empty( $ci_json['data']['attribution_note'] ), '16B.8: change_impact JSON includes attribution_note' );
	$winner_item = null;
	foreach ( (array) ( $ci_json['data']['items'] ?? [] ) as $it ) {
		if ( (int) ( $it['log_id'] ?? 0 ) === $win_log_id ) {
			$winner_item = $it;
			break;
		}
	}
	test_assert_true( is_array( $winner_item ) && is_array( $winner_item['gsc_delta'] ?? null ), '16B.8: Winner item has gsc_delta' );
	test_assert_same( 5.0, $winner_item['gsc_delta']['site_clicks_change_pct'] ?? null, '16B.8: change_impact gsc_delta includes site_clicks_change_pct=5.0' );
	test_assert_same( 45.0, $winner_item['gsc_delta']['relative_clicks_lift_pct'] ?? null, '16B.8: change_impact gsc_delta includes relative_clicks_lift_pct=45.0' );
	test_assert_same( 'outperforming_site', $winner_item['gsc_delta']['baseline_assessment'] ?? '', '16B.8: change_impact gsc_delta includes baseline_assessment' );

	$ci_csv = $report_gen->generate( 'change_impact', 'csv', [ 'days' => 60, 'limit' => 20 ] );
	test_assert_true( false !== strpos( (string) ( $ci_csv['csv'] ?? '' ), 'relative_clicks_lift_pct' ), '16B.9: change_impact CSV includes relative_clicks_lift_pct column' );
	test_assert_true( false !== strpos( (string) ( $ci_csv['csv'] ?? '' ), 'outperforming_site' ), '16B.9: change_impact CSV includes baseline_assessment value' );

	$ci_html = $report_gen->generate( 'change_impact', 'html', [ 'days' => 60, 'limit' => 20 ] );
	test_assert_true( false !== strpos( (string) ( $ci_html['html'] ?? '' ), 'vs site: +45.0%' ), '16B.10: change_impact HTML renders relative lift vs site' );
	test_assert_true( false !== strpos( (string) ( $ci_html['html'] ?? '' ), 'correlation' ), '16B.10: change_impact HTML renders attribution disclaimer' );

	// =========================================================================
	// 5. Impact Watchdog Flags possible_site_wide_shift Warning During Site-Wide Drop
	// =========================================================================
	$GLOBALS['wpdb']->tables[ $table ] = [];
	for ( $d_off = 14; $d_off >= 1; $d_off-- ) {
		$d = gmdate( 'Y-m-d', $change_ts - ( $d_off * 86400 ) );
		$GLOBALS['wpdb']->insert(
			$table,
			[
				'metric_date' => $d, 'dimension_type' => 'page', 'search_scope' => 'web',
				'url_hash' => md5( 'https://example.com/seasonal-page/' ), 'page_url' => 'https://example.com/seasonal-page/',
				'post_id' => 16202, 'query_hash' => '', 'query_text' => '',
				'clicks' => 20, 'impressions' => 200, 'ctr' => 0.1, 'position' => 5.0, 'synced_at' => '2026-12-08 00:00:00',
			]
		);
		$GLOBALS['wpdb']->insert(
			$table,
			[
				'metric_date' => $d, 'dimension_type' => 'page', 'search_scope' => 'web',
				'url_hash' => md5( 'https://example.com/other-site/' ), 'page_url' => 'https://example.com/other-site/',
				'post_id' => 0, 'query_hash' => '', 'query_text' => '',
				'clicks' => 180, 'impressions' => 1800, 'ctr' => 0.1, 'position' => 5.0, 'synced_at' => '2026-12-08 00:00:00',
			]
		);
	}
	for ( $d_off = 0; $d_off < 14; $d_off++ ) {
		$d = gmdate( 'Y-m-d', $change_ts + ( $d_off * 86400 ) );
		$GLOBALS['wpdb']->insert(
			$table,
			[
				'metric_date' => $d, 'dimension_type' => 'page', 'search_scope' => 'web',
				'url_hash' => md5( 'https://example.com/seasonal-page/' ), 'page_url' => 'https://example.com/seasonal-page/',
				'post_id' => 16202, 'query_hash' => '', 'query_text' => '',
				'clicks' => 12, 'impressions' => 120, 'ctr' => 0.1, 'position' => 5.2, 'synced_at' => '2026-12-08 00:00:00',
			]
		);
		$GLOBALS['wpdb']->insert(
			$table,
			[
				'metric_date' => $d, 'dimension_type' => 'page', 'search_scope' => 'web',
				'url_hash' => md5( 'https://example.com/other-site/' ), 'page_url' => 'https://example.com/other-site/',
				'post_id' => 0, 'query_hash' => '', 'query_text' => '',
				'clicks' => 108, 'impressions' => 1080, 'ctr' => 0.1, 'position' => 5.2, 'synced_at' => '2026-12-08 00:00:00',
			]
		);
	}

	$wd = $opp_tool->handle( [ 'action' => 'impact_watchdog', 'post_id' => 16202, 'window_days' => 14, 'days' => 60 ] );
	test_assert_same( 1, (int) ( $wd['alerts_count'] ?? 0 ), '16B.11: Watchdog flags 40% click drop alert' );
	test_assert_true( ! empty( $wd['attribution_note'] ), '16B.11: Watchdog includes top-level attribution_note' );
	test_assert_same( true, $wd['alerts'][0]['site_baseline']['possible_site_wide_shift'] ?? false, '16B.11: Watchdog detects possible_site_wide_shift=true' );
	test_assert_same( 'aligned_with_site_trend', $wd['alerts'][0]['site_baseline']['assessment'] ?? '', '16B.11: Watchdog marks drop as aligned_with_site_trend' );
	test_assert_true( ! empty( $wd['alerts'][0]['rollback_proposal']['site_wide_shift_note'] ), '16B.11: Rollback proposal warns about site-wide seasonal/algorithm shift' );
}
