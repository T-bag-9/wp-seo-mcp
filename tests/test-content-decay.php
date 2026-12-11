<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Integrations\Content_Decay_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;

function run_content_decay_tests(): void {
	global $wpdb;

	$adapter = new Native_Adapter();

	$reset_env = static function () use ( $wpdb, $adapter ): array {
		wp_seo_mcp_test_reset();
		$GLOBALS['wp_test_users'][1] = (object) [
			'ID'   => 1,
			'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
		];
		$GLOBALS['wp_test_current_user_id'] = 1;
		$GLOBALS['wp_test_options']['home']                           = 'https://example.com';
		$GLOBALS['wp_test_options']['siteurl']                        = 'https://example.com';
		$GLOBALS['wp_test_options']['wp_seo_mcp_allow_private_posts'] = false;

		$GLOBALS['wp_test_posts'][101] = new WP_Post( [
			'ID'            => 101,
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => 'Complete SEO Audit Guide',
			'post_name'     => 'seo-audit-guide',
			'post_content'  => '<p>This is a detailed guide on technical SEO audits and rankings.</p>',
			'post_password' => '',
			'post_author'   => 1,
			'post_modified' => '2025-10-01 00:00:00',
		] );
		$GLOBALS['wp_test_posts'][102] = new WP_Post( [
			'ID'            => 102,
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => 'SEO Checklist 2026',
			'post_name'     => 'seo-checklist-2026',
			'post_content'  => '<p>Checklist page.</p>',
			'post_password' => '',
			'post_author'   => 1,
			'post_modified' => '2026-01-01 00:00:00',
		] );
		$GLOBALS['wp_test_posts'][201] = new WP_Post( [
			'ID'            => 201,
			'post_type'     => 'post',
			'post_status'   => 'private',
			'post_title'    => 'Secret Draft Post',
			'post_name'     => 'secret-draft',
			'post_content'  => '<p>Private content.</p>',
			'post_password' => '',
			'post_author'   => 1,
		] );
		$GLOBALS['wp_test_posts'][202] = new WP_Post( [
			'ID'            => 202,
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => 'Protected Post',
			'post_name'     => 'protected-post',
			'post_content'  => '<p>Password protected.</p>',
			'post_password' => 'secret123',
			'post_author'   => 1,
		] );

		$guard = new Guard();
		return [
			'logger'  => new Audit_Logger( $adapter ),
			'store'   => new GSC_Store(),
			'guard'   => $guard,
			'indexer' => new Content_Indexer( $guard, $adapter ),
		];
	};

	// ------------------------------------------------------------------
	// 1. Live GSC Client fallback when GSC_Store is empty + signal classification
	// ------------------------------------------------------------------
	$env = $reset_env();
	$live_calls = 0;
	$live_client = new class( $live_calls ) extends GSC_Client {
		private int $calls_ref;
		public function __construct( int &$calls ) {
			$this->calls_ref = &$calls;
		}
		public function is_configured(): bool { return true; }
		public function get_site_url(): string { return 'https://example.com/'; }
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$this->calls_ref++;
			$start = $body['startDate'] ?? '';
			$dims  = $body['dimensions'] ?? [];

			// Previous period (2026-01-01 .. 2026-01-28)
			if ( $start === '2026-01-01' && $dims === [ 'page', 'query' ] ) {
				return [
					// traffic_and_rank_drop: clicks 100 -> 30 (-70%), pos 3.0 -> 9.5 (+6.5)
					[
						'keys'        => [ 'https://example.com/seo-audit-guide/', 'seo audit guide' ],
						'clicks'      => 100,
						'impressions' => 1000,
						'ctr'         => 0.10,
						'position'    => 3.0,
					],
					// ctr_drop_stable_impressions: impr 1000 -> 1000, ctr 0.12 -> 0.04, pos 2.5 -> 2.8
					[
						'keys'        => [ 'https://example.com/seo-audit-guide/', 'technical seo checklist' ],
						'clicks'      => 120,
						'impressions' => 1000,
						'ctr'         => 0.12,
						'position'    => 2.5,
					],
					// ranking_slip: clicks 80 -> 72 (-10%, below 20% drop threshold), pos 4.0 -> 8.0 (+4.0)
					[
						'keys'        => [ 'https://example.com/seo-checklist-2026/', 'seo checklist' ],
						'clicks'      => 80,
						'impressions' => 800,
						'ctr'         => 0.10,
						'position'    => 4.0,
					],
				];
			}

			// Current period (2026-02-01 .. 2026-02-28)
			if ( $start === '2026-02-01' && $dims === [ 'page', 'query' ] ) {
				return [
					[
						'keys'        => [ 'https://example.com/seo-audit-guide/', 'seo audit guide' ],
						'clicks'      => 30,
						'impressions' => 600,
						'ctr'         => 0.05,
						'position'    => 9.5,
					],
					[
						'keys'        => [ 'https://example.com/seo-audit-guide/', 'technical seo checklist' ],
						'clicks'      => 40,
						'impressions' => 1000,
						'ctr'         => 0.04,
						'position'    => 2.8,
					],
					[
						'keys'        => [ 'https://example.com/seo-checklist-2026/', 'seo checklist' ],
						'clicks'      => 72,
						'impressions' => 780,
						'ctr'         => 0.092,
						'position'    => 8.0,
					],
				];
			}

			return [];
		}
	};

	$tool = new Tool_GSC_Opportunities( $live_client, $env['logger'], $env['store'], $env['guard'], $adapter, $env['indexer'] );

	$kd_live = $tool->handle( [
		'action'              => 'keyword_decay',
		'curr_start'          => '2026-02-01',
		'curr_end'            => '2026-02-28',
		'prev_start'          => '2026-01-01',
		'prev_end'            => '2026-01-28',
		'min_prev_clicks'     => 10,
		'min_prev_impressions'=> 100,
		'min_drop_percent'    => 20,
	] );
	test_assert_true( ! is_wp_error( $kd_live ), 'keyword_decay live fallback succeeds' );
	test_assert_same( 'live_gsc_api', $kd_live['data_source'], 'empty store falls back to live_gsc_api' );
	test_assert_same( 'verified_gsc_metrics', $kd_live['evidence_type'], 'keyword_decay marks evidence_type' );
	test_assert_true( $live_calls >= 2, 'live GSC client was called when store was empty' );
	test_assert_same( 3, $kd_live['count'], 'all 3 declining keywords detected' );

	$signals_by_query = [];
	foreach ( $kd_live['declining_rows'] as $row ) {
		$signals_by_query[ $row['query'] ] = $row['decay_signal'];
	}
	test_assert_same( 'traffic_and_rank_drop', $signals_by_query['seo audit guide'] ?? '', 'classifies traffic_and_rank_drop' );
	test_assert_same( 'ctr_drop_stable_impressions', $signals_by_query['technical seo checklist'] ?? '', 'classifies ctr_drop_stable_impressions' );
	test_assert_same( 'ranking_slip', $signals_by_query['seo checklist'] ?? '', 'classifies ranking_slip' );

	// ------------------------------------------------------------------
	// 2. Date validation & overlap warning
	// ------------------------------------------------------------------
	$bad_date = $tool->handle( [
		'action'     => 'keyword_decay',
		'curr_start' => '2026-02-30',
		'curr_end'   => '2026-03-10',
	] );
	test_assert_error_code( 'mcp_invalid_comparison_ranges', $bad_date, 'invalid calendar date 2026-02-30 rejected' );

	$inverted_range = $tool->handle( [
		'action'     => 'keyword_decay',
		'curr_start' => '2026-02-20',
		'curr_end'   => '2026-02-10',
		'prev_start' => '2026-01-01',
		'prev_end'   => '2026-01-28',
	] );
	test_assert_error_code( 'mcp_invalid_comparison_ranges', $inverted_range, 'curr_start > curr_end rejected' );

	$overlap_res = $tool->handle( [
		'action'     => 'keyword_decay',
		'curr_start' => '2026-02-01',
		'curr_end'   => '2026-02-28',
		'prev_start' => '2026-01-15',
		'prev_end'   => '2026-02-05',
	] );
	test_assert_true( ! is_wp_error( $overlap_res ), 'overlapping custom ranges still run with warning' );
	test_assert_true( ! empty( $overlap_res['range_overlap_warning'] ), 'range_overlap_warning present when prev_end >= curr_start' );

	// ------------------------------------------------------------------
	// 3. Local GSC_Store priority (0 live API calls) + page_query fallback in refresh_brief
	//    + Elementor recommendations + recent_applied_edits filtering + empty indexer guard
	// ------------------------------------------------------------------
	$env = $reset_env();
	// Mark post 101 as Elementor page
	$GLOBALS['wp_test_post_meta'][101]['_elementor_edit_mode'] = 'builder';
	$GLOBALS['wp_test_post_meta'][101]['_elementor_data']      = json_encode( [
		[
			'id'       => 'sec1',
			'elType'   => 'section',
			'elements' => [],
		],
	] );

	// Seed Audit_Logger: seo:title (should appear) + term:seo & redirect:create (should be excluded)
	$env['logger']->record( 'update_seo_metadata', 101, 'seo:title', 'Old', 'New', Audit_Logger::STATUS_APPLIED );
	$env['logger']->record( 'update_seo_metadata', 101, 'term:seo', 'OldT', 'NewT', Audit_Logger::STATUS_APPLIED );
	$env['logger']->record( 'manage_404_and_redirects', 101, 'redirect:create', '/a', '/b', Audit_Logger::STATUS_APPLIED );

	// Seed GSC_Store ONLY with page_query rows (NO 'page' dimension rows) to verify Checklist #1 aggregation
	$seed_client = new class extends GSC_Client {
		public function is_configured(): bool { return true; }
		public function get_site_url(): string { return 'https://example.com/'; }
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$start = $body['startDate'] ?? '';
			$dims  = $body['dimensions'] ?? [];
			if ( $dims !== [ 'date', 'page', 'query' ] ) {
				return [];
			}
			if ( $start === '2026-01-01' ) {
				return [
					// Declining query on post 101
					[
						'keys'        => [ '2026-01-10', 'https://example.com/seo-audit-guide/', 'seo audit guide' ],
						'clicks'      => 120,
						'impressions' => 1500,
						'ctr'         => 0.08,
						'position'    => 3.2,
					],
					// Quick win query on post 101 (pos 7.5, high impressions)
					[
						'keys'        => [ '2026-01-10', 'https://example.com/seo-audit-guide/', 'wordpress seo audit' ],
						'clicks'      => 15,
						'impressions' => 900,
						'ctr'         => 0.016,
						'position'    => 7.5,
					],
					// Competing page 102 on same query 'seo audit guide'
					[
						'keys'        => [ '2026-01-10', 'https://example.com/seo-checklist-2026/', 'seo audit guide' ],
						'clicks'      => 20,
						'impressions' => 400,
						'ctr'         => 0.05,
						'position'    => 6.0,
					],
				];
			}
			if ( $start === '2026-02-01' ) {
				return [
					[
						'keys'        => [ '2026-02-10', 'https://example.com/seo-audit-guide/', 'seo audit guide' ],
						'clicks'      => 40,
						'impressions' => 1100,
						'ctr'         => 0.036,
						'position'    => 9.0,
					],
					[
						'keys'        => [ '2026-02-10', 'https://example.com/seo-audit-guide/', 'wordpress seo audit' ],
						'clicks'      => 18,
						'impressions' => 950,
						'ctr'         => 0.019,
						'position'    => 7.2,
					],
					[
						'keys'        => [ '2026-02-10', 'https://example.com/seo-checklist-2026/', 'seo audit guide' ],
						'clicks'      => 25,
						'impressions' => 500,
						'ctr'         => 0.05,
						'position'    => 5.5,
					],
				];
			}
			return [];
		}
	};

	$sync_prev = $env['store']->sync_date_range( $seed_client, '2026-01-01', '2026-01-28', 'page_query' );
	$sync_curr = $env['store']->sync_date_range( $seed_client, '2026-02-01', '2026-02-28', 'page_query' );
	test_assert_true( ! is_wp_error( $sync_prev ) && ! is_wp_error( $sync_curr ), 'GSC_Store seeded with page_query rows' );

	$spy_calls = 0;
	$spy_client = new class( $spy_calls ) extends GSC_Client {
		private int $calls_ref;
		public function __construct( int &$calls ) {
			$this->calls_ref = &$calls;
		}
		public function is_configured(): bool { return true; }
		public function get_site_url(): string { return 'https://example.com/'; }
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$this->calls_ref++;
			return [];
		}
	};

	$local_tool = new Tool_GSC_Opportunities( $spy_client, $env['logger'], $env['store'], $env['guard'], $adapter, $env['indexer'] );

	$kd_local = $local_tool->handle( [
		'action'     => 'keyword_decay',
		'curr_start' => '2026-02-01',
		'curr_end'   => '2026-02-28',
		'prev_start' => '2026-01-01',
		'prev_end'   => '2026-01-28',
	] );
	test_assert_true( ! is_wp_error( $kd_local ), 'keyword_decay uses local store' );
	test_assert_same( 'local_gsc_store', $kd_local['data_source'], 'keyword_decay reports local_gsc_store' );
	test_assert_same( 0, $spy_calls, '0 live API calls made when local GSC_Store has data' );

	// Now test refresh_brief (note: no 'page' dimension rows in store, must aggregate from 'page_query'!)
	$brief = $local_tool->handle( [
		'action'     => 'refresh_brief',
		'post_id'    => 101,
		'curr_start' => '2026-02-01',
		'curr_end'   => '2026-02-28',
		'prev_start' => '2026-01-01',
		'prev_end'   => '2026-01-28',
	] );
	test_assert_true( ! is_wp_error( $brief ), 'refresh_brief succeeds' );
	test_assert_same( 0, $spy_calls, 'refresh_brief aggregates page_query from local store with 0 live API calls' );
	test_assert_same( 'local_gsc_store', $brief['data_source'], 'refresh_brief data_source is local_gsc_store' );
	test_assert_true( $brief['decay_detected'], 'refresh_brief detects decay on post 101' );

	// Separation of verified data vs hypotheses
	test_assert_same( 'verified_gsc_data', $brief['verified_gsc_metrics']['evidence_type'] ?? '', 'verified_gsc_metrics has explicit evidence_type' );
	test_assert_same( 'analytical_hypotheses_not_proven_causation', $brief['diagnostic_hypotheses']['evidence_type'] ?? '', 'diagnostic_hypotheses has explicit evidence_type' );
	test_assert_true( ! empty( $brief['verified_gsc_metrics']['declining_queries'] ), 'declining_queries populated' );
	test_assert_true( ! empty( $brief['verified_gsc_metrics']['quick_win_queries'] ), 'quick_win_queries (pos 4-20) populated' );
	test_assert_true( ! empty( $brief['verified_gsc_metrics']['competing_site_pages'] ), 'competing_site_pages (cannibalization) populated' );

	// Verify aggregated page totals from page_query (prev clicks: 120+15=135, curr clicks: 40+18=58)
	test_assert_same( 135, (int) ( $brief['verified_gsc_metrics']['page_previous']['clicks'] ?? -1 ), 'page_previous clicks aggregated from page_query' );
	test_assert_same( 58, (int) ( $brief['verified_gsc_metrics']['page_current']['clicks'] ?? -1 ), 'page_current clicks aggregated from page_query' );

	// recent_applied_edits must include seo:title and exclude term:seo / redirect:create
	$edit_actions = array_column( $brief['recent_applied_edits'], 'field_key' );
	test_assert_true( in_array( 'seo:title', $edit_actions, true ), 'seo:title included in recent_applied_edits' );
	test_assert_true( ! in_array( 'term:seo', $edit_actions, true ), 'term:seo excluded from recent_applied_edits' );
	test_assert_true( ! in_array( 'redirect:create', $edit_actions, true ), 'redirect:create excluded from recent_applied_edits' );

	// Empty Content_Indexer must NOT emit false weak_internal_link_support
	$hyp_codes = array_column( $brief['diagnostic_hypotheses']['items'], 'code' );
	test_assert_true( ! in_array( 'weak_internal_link_support', $hyp_codes, true ), 'no false weak_internal_link_support when Content_Indexer is empty' );
	test_assert_true( in_array( 'possible_keyword_cannibalization', $hyp_codes, true ), 'emits possible_keyword_cannibalization hypothesis' );

	// Elementor editor recommendation + unpopulated index recommendation
	test_assert_same( 'elementor', $brief['content_snapshot']['editor_type'] ?? '', 'detects elementor editor' );
	$rec_tools = array_column( $brief['recommended_actions'], 'tool' );
	test_assert_true( in_array( 'edit_elementor_text', $rec_tools, true ), 'recommends edit_elementor_text for Elementor post' );
	test_assert_true( in_array( 'analyze_internal_links', $rec_tools, true ), 'recommends analyze_internal_links when index is empty' );

	// ------------------------------------------------------------------
	// 4. Security: private & password-protected posts blocked before any GSC call
	// ------------------------------------------------------------------
	$sec_calls = 0;
	$sec_client = new class( $sec_calls ) extends GSC_Client {
		private int $calls_ref;
		public function __construct( int &$calls ) {
			$this->calls_ref = &$calls;
		}
		public function is_configured(): bool { return true; }
		public function get_site_url(): string { return 'https://example.com/'; }
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$this->calls_ref++;
			return [];
		}
	};
	$sec_tool = new Tool_GSC_Opportunities( $sec_client, $env['logger'], $env['store'], $env['guard'], $adapter, $env['indexer'] );

	$priv_kd = $sec_tool->handle( [ 'action' => 'keyword_decay', 'post_id' => 201 ] );
	test_assert_error_code( 'mcp_private_post_forbidden', $priv_kd, 'keyword_decay blocks private post' );

	$priv_rb = $sec_tool->handle( [ 'action' => 'refresh_brief', 'post_id' => 201 ] );
	test_assert_error_code( 'mcp_private_post_forbidden', $priv_rb, 'refresh_brief blocks private post' );

	$pass_kd = $sec_tool->handle( [ 'action' => 'keyword_decay', 'post_id' => 202 ] );
	test_assert_true( is_wp_error( $pass_kd ), 'keyword_decay blocks password-protected post' );

	$pass_rb = $sec_tool->handle( [ 'action' => 'refresh_brief', 'post_id' => 202 ] );
	test_assert_true( is_wp_error( $pass_rb ), 'refresh_brief blocks password-protected post' );

	test_assert_same( 0, $sec_calls, 'zero GSC API calls made when post access is denied' );
}
