<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Incident_Triage_Engine;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;

function run_wave16a_incident_triage_tests(): void {
	wp_seo_mcp_test_reset();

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
			'enabled'             => true,
			'bound_user_id'       => 1,
			'execution_mode'      => 'live_safe',
			'allowed_post_types'  => [ 'post', 'page' ],
			'allow_private_posts' => false,
			'tool_profile'        => 'full',
		],
		false
	);
	update_option( 'blog_public', '1', true );

	$GLOBALS['wp_test_posts'][1601] = new WP_Post(
		[ 'ID' => 1601, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'core-landing', 'post_title' => 'صفحه اصلی لندینگ' ]
	);
	$GLOBALS['wp_test_posts'][1602] = new WP_Post(
		[ 'ID' => 1602, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'orphan-guide', 'post_title' => 'راهنمای یتیم' ]
	);
	$GLOBALS['wp_test_posts'][1603] = new WP_Post(
		[ 'ID' => 1603, 'post_type' => 'post', 'post_status' => 'private', 'post_name' => 'private-post', 'post_title' => 'پست خصوصی' ]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_16a', Auth::ALLOWED_SCOPES );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );
	$store   = new GSC_Store();
	$indexer = new Content_Indexer( $guard, $adapter );

	$mock_client = new class extends GSC_Client {
		public function is_configured(): bool {
			return true;
		}
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			return [];
		}
	};

	$tool = new Tool_GSC_Opportunities( $mock_client, $logger, $store, $guard, $adapter, $indexer );

	// =========================================================================
	// 1. Tool Schema Exposes incident_triage & include_rendered_check
	// =========================================================================
	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs     = $registry->get_definitions();
	$opp_def  = $defs[0] ?? [];
	$enum     = $opp_def['inputSchema']['properties']['action']['enum'] ?? [];
	test_assert_true( in_array( 'incident_triage', $enum, true ), '16A.1: analyze_gsc_opportunities schema includes incident_triage action' );
	test_assert_true( isset( $opp_def['inputSchema']['properties']['include_rendered_check'] ), '16A.1: analyze_gsc_opportunities schema includes include_rendered_check param' );

	// Guard blocks private post
	$priv_err = $tool->handle( [ 'action' => 'incident_triage', 'post_id' => 1603 ] );
	test_assert_true( is_wp_error( $priv_err ), '16A.2: incident_triage rejects private post via Guard' );

	// Helper to upsert GSC metric rows cleanly into mock wpdb table (mirrors GSC_Store schema).
	$seed_metrics = static function ( array $metric_rows ) use ( $store ): void {
		$table = $store->get_table_name();
		if ( ! isset( $GLOBALS['wpdb']->tables[ $table ] ) || ! is_array( $GLOBALS['wpdb']->tables[ $table ] ) ) {
			$GLOBALS['wpdb']->tables[ $table ] = [];
		}
		foreach ( $metric_rows as $r ) {
			$url   = (string) ( $r['url'] ?? '' );
			$scope = (string) ( $r['search_scope'] ?? 'web' );
			$dim   = (string) ( $r['dimension_type'] ?? 'page' );
			$date  = (string) ( $r['metric_date'] ?? '' );
			$uhash = md5( $url );
			$row   = [
				'metric_date'    => $date,
				'dimension_type' => $dim,
				'search_scope'   => $scope,
				'url_hash'       => $uhash,
				'page_url'       => $url,
				'post_id'        => (int) ( $r['post_id'] ?? 0 ),
				'query_hash'     => '',
				'query_text'     => '',
				'clicks'         => (int) ( $r['clicks'] ?? 0 ),
				'impressions'    => (int) ( $r['impressions'] ?? 0 ),
				'ctr'            => (float) ( $r['ctr'] ?? 0.0 ),
				'position'       => (float) ( $r['position'] ?? 0.0 ),
				'synced_at'      => '2026-12-08 00:00:00',
			];
			$replaced = false;
			foreach ( $GLOBALS['wpdb']->tables[ $table ] as $idx => $existing ) {
				if (
					( $existing['metric_date'] ?? '' ) === $date
					&& ( $existing['dimension_type'] ?? '' ) === $dim
					&& ( $existing['search_scope'] ?? '' ) === $scope
					&& ( $existing['url_hash'] ?? '' ) === $uhash
				) {
					$GLOBALS['wpdb']->tables[ $table ][ $idx ] = $row;
					$replaced = true;
					break;
				}
			}
			if ( ! $replaced ) {
				$GLOBALS['wpdb']->insert( $table, $row );
			}
		}
	};

	// =========================================================================
	// 2. Healthy Baseline -> incident_state = 'healthy'
	// =========================================================================
	$end_date = '2026-12-08';
	$end_ts   = strtotime( $end_date . ' UTC' );
	$rows     = [];
	for ( $i = 20; $i >= 0; $i-- ) {
		$d      = gmdate( 'Y-m-d', $end_ts - ( $i * 86400 ) );
		$rows[] = [
			'metric_date'    => $d,
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'url'            => 'https://example.com/core-landing/',
			'post_id'        => 1601,
			'clicks'         => 100 + ( $i % 3 ),
			'impressions'    => 1000 + ( $i % 10 ),
			'ctr'            => 0.1,
			'position'       => 3.2,
		];
	}
	$seed_metrics( $rows );

	$healthy = $tool->handle( [ 'action' => 'incident_triage', 'curr_end' => $end_date, 'days' => 18, 'recent_days' => 3 ] );
	test_assert_same( 'incident_triage', $healthy['action'] ?? '', '16A.3: action=incident_triage returns expected payload' );
	test_assert_same( Incident_Triage_Engine::STATE_HEALTHY, $healthy['incident_state'] ?? '', '16A.3: Healthy site classified as healthy' );
	test_assert_same( 0, (int) ( $healthy['probable_causes_count'] ?? -1 ), '16A.3: Healthy site has 0 probable causes' );
	test_assert_same( [ 'warning', 'critical', 'recovery' ], $healthy['triage_tiers'] ?? [], '16A.3: Exposes 3 triage tiers (warning/critical/recovery)' );

	// =========================================================================
	// 3. Critical Scenario A: blog_public = '0'
	// =========================================================================
	update_option( 'blog_public', '0', true );
	$crit_bp = $tool->handle( [ 'action' => 'incident_triage', 'curr_end' => $end_date, 'days' => 18, 'recent_days' => 3 ] );
	test_assert_same( Incident_Triage_Engine::STATE_CRITICAL, $crit_bp['incident_state'] ?? '', '16A.4: blog_public=0 escalates incident_state to critical' );
	test_assert_same( 'site_discouraging_search_engines', $crit_bp['probable_causes'][0]['cause_id'] ?? '', '16A.4: Top cause is site_discouraging_search_engines' );
	test_assert_true( ! empty( $crit_bp['remediation_plan'] ), '16A.4: Critical incident generates remediation_plan' );
	update_option( 'blog_public', '1', true );

	// =========================================================================
	// 4. Critical Scenario B: Severe Click Drop + Unintended noindex + Recent Mutation
	// =========================================================================
	$drop_rows = [];
	for ( $i = 2; $i >= 0; $i-- ) {
		$d           = gmdate( 'Y-m-d', $end_ts - ( $i * 86400 ) );
		$drop_rows[] = [
			'metric_date'    => $d,
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'url'            => 'https://example.com/core-landing/',
			'post_id'        => 1601,
			'clicks'         => 5,
			'impressions'    => 120,
			'ctr'            => 0.04,
			'position'       => 18.0,
		];
	}
	$seed_metrics( $drop_rows );
	$adapter->update_robots( 1601, [ 'noindex', 'follow' ] );
	$noindex_log_id = $logger->record( 'manage_seo_controls', 1601, 'control:robots', '["index","follow"]', '["noindex","follow"]', Audit_Logger::STATUS_APPLIED );

	$crit_drop = $tool->handle( [ 'action' => 'incident_triage', 'curr_end' => $end_date, 'days' => 18, 'recent_days' => 3 ] );
	test_assert_same( Incident_Triage_Engine::STATE_CRITICAL, $crit_drop['incident_state'] ?? '', '16A.5: Severe drop + noindex on traffic page classified as critical' );
	$cause_ids = array_column( (array) ( $crit_drop['probable_causes'] ?? [] ), 'cause_id' );
	test_assert_true( in_array( 'unintended_noindex_on_target_pages', $cause_ids, true ), '16A.5: Identifies unintended_noindex_on_target_pages' );
	test_assert_same( $noindex_log_id, (int) ( $crit_drop['rollback_options'][0]['log_id'] ?? 0 ), '16A.5: Correlates exact Audit_Logger log_id for rollback' );
	$plan_stages = array_column( (array) ( $crit_drop['remediation_plan'] ?? [] ), 'stage' );
	test_assert_true( in_array( 'rollback', $plan_stages, true ) && in_array( 'verify', $plan_stages, true ), '16A.5: Remediation plan includes rollback and verify stages' );

	// Restore robots & normal recent traffic before next scenario
	$adapter->update_robots( 1601, [ 'index', 'follow' ] );
	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] = [];

	// =========================================================================
	// 5. Recovery Scenario: Impact Watchdog Flags Reversible Bulk Batch Regression
	// =========================================================================
	$seed_metrics( $rows ); // restore flat baseline
	$change_ts   = time() - ( 22 * 86400 );
	$change_date = gmdate( 'Y-m-d', $change_ts );
	$w_rows      = [];
	for ( $d_off = 14; $d_off >= 1; $d_off-- ) {
		$w_rows[] = [
			'metric_date'    => gmdate( 'Y-m-d', $change_ts - ( $d_off * 86400 ) ),
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'url'            => 'https://example.com/orphan-guide/',
			'post_id'        => 1602,
			'clicks'         => 30,
			'impressions'    => 300,
			'ctr'            => 0.1,
			'position'       => 4.0,
		];
	}
	for ( $d_off = 0; $d_off < 14; $d_off++ ) {
		$w_rows[] = [
			'metric_date'    => gmdate( 'Y-m-d', $change_ts + ( $d_off * 86400 ) ),
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'url'            => 'https://example.com/orphan-guide/',
			'post_id'        => 1602,
			'clicks'         => 5,
			'impressions'    => 280,
			'ctr'            => 0.018,
			'position'       => 11.5,
		];
	}
	$seed_metrics( $w_rows );

	$batch_log_id = $logger->record( 'update_seo_metadata', 1602, 'seo:title', 'عنوان قبل', 'عنوان بعد ضعیف', Audit_Logger::STATUS_APPLIED, [ 'risk_level' => 'low', 'batch_id' => 'batch_16a' ] );
	// Backdate log timestamp to 22 days ago so impact_watchdog evaluates the full 14-day post window.
	foreach ( $GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] as &$lrow ) {
		if ( (int) ( $lrow['id'] ?? 0 ) === $batch_log_id ) {
			$lrow['created_at']  = $change_date . ' 10:00:00';
			$lrow['approved_at'] = $change_date . ' 10:00:00';
		}
	}
	unset( $lrow );

	$rec_res = $tool->handle( [ 'action' => 'incident_triage', 'post_id' => 1602, 'curr_end' => $end_date, 'days' => 18, 'recent_days' => 3 ] );
	test_assert_same( Incident_Triage_Engine::STATE_RECOVERY, $rec_res['incident_state'] ?? '', '16A.6: Reversible watchdog batch regression classified as recovery' );
	test_assert_same( 'recent_seo_mutation_regression', $rec_res['probable_causes'][0]['cause_id'] ?? '', '16A.6: Top cause is recent_seo_mutation_regression' );
	test_assert_same( 'batch_16a', $rec_res['rollback_options'][0]['batch_id'] ?? '', '16A.6: Surfaces batch_16a in rollback_options' );
	test_assert_same( 'manage_bulk_operations', $rec_res['remediation_plan'][0]['tool'] ?? '', '16A.6: First remediation step points to manage_bulk_operations(rollback_batch)' );
	test_assert_same( 'batch_16a', $rec_res['remediation_plan'][0]['params']['batch_id'] ?? '', '16A.6: First remediation step targets batch_16a' );

	// =========================================================================
	// 6. Warning Scenario: Non-Self Canonical + Unreachable Architecture Graph Node
	// =========================================================================
	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] = [];
	$adapter->update_field( 1602, 'canonical', 'https://example.com/other-canonical/' );
	$GLOBALS['wpdb']->tables['wp_seo_mcp_index'] = [
		[
			'post_id'        => 1602,
			'post_type'      => 'post',
			'url_path'       => '/orphan-guide/',
			'click_depth'    => -1,
			'inbound_count'  => 0,
			'outbound_count' => 1,
			'redirect_hops'  => 0,
			'is_noindex'     => 0,
		],
	];

	$warn_res = $tool->handle( [ 'action' => 'incident_triage', 'post_id' => 1602, 'curr_end' => $end_date ] );
	test_assert_same( Incident_Triage_Engine::STATE_WARNING, $warn_res['incident_state'] ?? '', '16A.7: Non-self canonical + unreachable orphan page classified as warning' );
	$warn_causes = array_column( (array) ( $warn_res['probable_causes'] ?? [] ), 'cause_id' );
	test_assert_true( in_array( 'non_self_canonical_misdirection', $warn_causes, true ), '16A.7: Detects non_self_canonical_misdirection' );
	test_assert_true( in_array( 'architecture_orphan_or_deep_page', $warn_causes, true ), '16A.7: Detects architecture_orphan_or_deep_page from Content_Indexer' );

	// =========================================================================
	// 7. Live Rendered HTML Drift Check (include_rendered_check = true)
	// =========================================================================
	$adapter->update_field( 1601, 'title', 'عنوان ذخیره شده سئو' );
	$adapter->update_field( 1601, 'canonical', '' );
	$adapter->update_robots( 1601, [ 'index', 'follow' ] );
	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => '<!DOCTYPE html><html><head><title>عنوان اشتباه کش شده</title><meta name="robots" content="noindex, nofollow"></head><body><main><h1>تست</h1><p>متن صفحه</p></main></body></html>',
		],
	];

	$drift_res = $tool->handle(
		[
			'action'                 => 'incident_triage',
			'post_id'                => 1601,
			'curr_end'               => $end_date,
			'include_rendered_check' => true,
		]
	);
	test_assert_same( 1, (int) ( $drift_res['signals_summary']['rendered_checks_run'] ?? 0 ), '16A.8: include_rendered_check executes live audit_stored_vs_rendered' );
	test_assert_true( (int) ( $drift_res['signals_summary']['rendered_drifts_count'] ?? 0 ) >= 1, '16A.8: Detects live HTML drift' );
	$drift_causes = array_column( (array) ( $drift_res['probable_causes'] ?? [] ), 'cause_id' );
	test_assert_true( in_array( 'live_rendered_html_drift', $drift_causes, true ), '16A.8: Reports live_rendered_html_drift cause' );
	test_assert_same( Incident_Triage_Engine::STATE_CRITICAL, $drift_res['incident_state'] ?? '', '16A.8: Rendered noindex drift escalates incident_state to critical' );

	// =========================================================================
	// 8. Playbook #8: incident_response_workflow in MCP_Resources
	// =========================================================================
	$resources    = new MCP_Resources( $guard, $adapter, $logger );
	$prompts      = $resources->list_prompts();
	$prompt_names = array_column( $prompts, 'name' );
	test_assert_true( count( $prompts ) >= 8, '16A.9: MCP_Resources exposes at least 8 prompts/playbooks' );
	test_assert_true( in_array( 'incident_response_workflow', $prompt_names, true ), '16A.9: incident_response_workflow registered in prompts/list' );

	$catalog_res  = $resources->read_resource( 'wp-seo://playbooks/catalog' );
	$catalog_json = json_decode( (string) ( $catalog_res['contents'][0]['text'] ?? '{}' ), true );
	$cat_names    = array_column( (array) ( $catalog_json['playbooks'] ?? [] ), 'name' );
	test_assert_true( count( $cat_names ) >= 8, '16A.10: wp-seo://playbooks/catalog lists at least 8 playbooks' );
	test_assert_true( in_array( 'incident_response_workflow', $cat_names, true ), '16A.10: incident_response_workflow present in playbooks catalog' );

	$p_site = $resources->get_prompt( 'incident_response_workflow', [ 'days' => 28, 'search_scope' => 'web' ] );
	$t_site = (string) ( $p_site['messages'][0]['content']['text'] ?? '' );
	test_assert_true( ! is_wp_error( $p_site ) && false !== strpos( $t_site, 'incident_triage' ), '16A.11: incident_response_workflow prompt instructs incident_triage' );
	test_assert_true( false !== strpos( $t_site, 'rollback_batch' ) && false !== strpos( $t_site, 'audit_stored_vs_rendered' ), '16A.11: incident_response_workflow covers rollback and live HTML verification' );

	$p_post = $resources->get_prompt( 'incident_response_workflow', [ 'post_id' => 1601, 'days' => 14, 'search_scope' => 'generativeAi' ] );
	$t_post = (string) ( $p_post['messages'][0]['content']['text'] ?? '' );
	test_assert_true( false !== strpos( $t_post, 'post_id=1601' ) && false !== strpos( $t_post, 'generativeAi' ), '16A.12: incident_response_workflow embeds post_id and search_scope' );

	// =========================================================================
	// 9. Attachment posts are skipped from candidate_ids and rendered_checks
	// =========================================================================
	$GLOBALS['wp_test_posts'][1604] = new WP_Post(
		[ 'ID' => 1604, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_name' => 'hero-banner', 'post_title' => 'Hero Banner Image' ]
	);
	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] = [];
	$logger->record( 'update_media_alt', 1604, 'media:alt_text', '', 'توضیح تصویر جدید', Audit_Logger::STATUS_APPLIED );
	$logger->record( 'update_seo_metadata', 1601, 'seo:title', 'قدیمی', 'عنوان ذخیره شده سئو', Audit_Logger::STATUS_APPLIED );

	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => '<!DOCTYPE html><html><head><title>عنوان ذخیره شده سئو</title><meta name="robots" content="index, follow"></head><body><main><h1>تست</h1><p>متن صفحه</p></main></body></html>',
		],
	];

	$att_site_res = $tool->handle(
		[
			'action'                 => 'incident_triage',
			'curr_end'               => $end_date,
			'include_rendered_check' => true,
		]
	);
	$att_checked_ids = array_column( (array) ( $att_site_res['rendered_checks'] ?? [] ), 'post_id' );
	test_assert_true( ! in_array( 1604, $att_checked_ids, true ), '16A.13: Site-wide rendered_checks skips attachment post_id from recent mutations' );
	test_assert_same( [ 1601 ], $att_checked_ids, '16A.13: Site-wide rendered_checks only inspects real content post_id (1601)' );
	test_assert_same( 1, (int) ( $att_site_res['signals_summary']['rendered_checks_run'] ?? -1 ), '16A.13: rendered_checks_run counts only non-attachment pages' );

	$att_direct_res = $tool->handle(
		[
			'action'                 => 'incident_triage',
			'post_id'                => 1604,
			'curr_end'               => $end_date,
			'include_rendered_check' => true,
		]
	);
	test_assert_same( 0, (int) ( $att_direct_res['signals_summary']['rendered_checks_run'] ?? -1 ), '16A.14: Direct attachment post_id skips rendered_checks cleanly' );
	test_assert_same( [], $att_direct_res['rendered_checks'] ?? null, '16A.14: Direct attachment post_id returns empty rendered_checks array' );
}
