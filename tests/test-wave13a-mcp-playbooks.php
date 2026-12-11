<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Diagnose_Page;

function run_wave13a_mcp_playbooks_tests(): void {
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
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
			'tool_profile'       => 'full',
			'allowed_tools'      => [],
			'disabled_tools'     => [],
		],
		false
	);

	$adapter   = new Native_Adapter();
	$auth      = new Auth();
	$auth->set_client_context( 'tok_13a', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard     = new Guard( $auth );
	$logger    = new Audit_Logger( $adapter, $auth );
	$resources = new MCP_Resources( $guard, $adapter, $logger );

	// =========================================================================
	// 1. MCP-Native SEO Playbooks (prompts/list, prompts/get, wp-seo://playbooks/catalog)
	// =========================================================================
	$prompts      = $resources->list_prompts();
	$prompt_names = array_column( $prompts, 'name' );
	test_assert_true( count( $prompts ) >= 7, '13A.1: MCP_Resources exposes at least 7 prompts (3 core + mission playbooks)' );
	foreach ( [ 'decay_recovery_workflow', 'orphan_rescue_workflow', 'post_migration_audit', 'ai_visibility_optimization' ] as $pb ) {
		test_assert_true( in_array( $pb, $prompt_names, true ), "13A.2: Playbook '{$pb}' registered in prompts/list" );
	}

	$res_list = $resources->list_resources();
	$res_uris = array_column( $res_list, 'uri' );
	test_assert_true( in_array( 'wp-seo://playbooks/catalog', $res_uris, true ), '13A.3: wp-seo://playbooks/catalog resource registered' );

	$catalog_res  = $resources->read_resource( 'wp-seo://playbooks/catalog' );
	$catalog_json = json_decode( (string) ( $catalog_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_true( count( $catalog_json['playbooks'] ?? [] ) >= 7, '13A.4: Playbooks catalog lists metadata for all registered playbooks (>= 7)' );
	test_assert_true( in_array( 'verify', (array) ( $catalog_json['lifecycle'] ?? [] ), true ), '13A.5: Playbooks catalog declares Detect -> Verify lifecycle' );

	$p_decay = $resources->get_prompt( 'decay_recovery_workflow', [ 'post_id' => 696, 'days' => 28 ] );
	test_assert_true( ! is_wp_error( $p_decay ) && false !== strpos( (string) ( $p_decay['messages'][0]['content']['text'] ?? '' ), 'mission_plan' ), '13A.6: decay_recovery_workflow embeds post_id=696 & mission_plan' );
	test_assert_true( false !== strpos( (string) ( $p_decay['messages'][0]['content']['text'] ?? '' ), 'audit_stored_vs_rendered' ), '13A.7: decay_recovery_workflow includes Verify stage with audit_stored_vs_rendered' );

	$p_orphan = $resources->get_prompt( 'orphan_rescue_workflow', [ 'deep_threshold' => 3, 'limit' => 8 ] );
	test_assert_true( ! is_wp_error( $p_orphan ) && false !== strpos( (string) ( $p_orphan['messages'][0]['content']['text'] ?? '' ), 'architecture_graph' ), '13A.8: orphan_rescue_workflow uses architecture_graph' );
	test_assert_true( false !== strpos( (string) ( $p_orphan['messages'][0]['content']['text'] ?? '' ), 'preview_insert' ), '13A.9: orphan_rescue_workflow requires lossless preview_insert before apply' );

	$p_mig = $resources->get_prompt( 'post_migration_audit', [ 'source_provider' => 'yoast' ] );
	test_assert_true( ! is_wp_error( $p_mig ) && false !== strpos( (string) ( $p_mig['messages'][0]['content']['text'] ?? '' ), 'source_provider="yoast"' ), '13A.10: post_migration_audit injects source_provider=yoast' );
	test_assert_true( false !== strpos( (string) ( $p_mig['messages'][0]['content']['text'] ?? '' ), 'audit_adapter_conflicts' ), '13A.11: post_migration_audit runs audit_adapter_conflicts' );

	$p_ai = $resources->get_prompt( 'ai_visibility_optimization', [ 'post_id' => 359, 'days' => 14 ] );
	test_assert_true( ! is_wp_error( $p_ai ) && false !== strpos( (string) ( $p_ai['messages'][0]['content']['text'] ?? '' ), 'compare_ai_vs_organic' ), '13A.12: ai_visibility_optimization runs compare_ai_vs_organic' );
	test_assert_true( false !== strpos( (string) ( $p_ai['messages'][0]['content']['text'] ?? '' ), 'audit_entity_integrity' ), '13A.13: ai_visibility_optimization includes entity integrity & crawler governance' );

	// =========================================================================
	// 2. Granular Tool Profiles (content_editor, aeo_intelligence) & Allowlist / Denylist
	// =========================================================================
	$settings_now = \WP_SEO_MCP\get_settings();

	// 2a. content_editor profile
	$settings_now['tool_profile']   = 'content_editor';
	$settings_now['allowed_tools']  = [];
	$settings_now['disabled_tools'] = [];
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_now, false );
	$rt_editor = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $rt_editor['registry']->has( 'edit_elementor_text' ) && $rt_editor['registry']->has( 'update_seo_metadata' ), '13A.14: content_editor enables on-page editing tools' );
	test_assert_true( ! $rt_editor['registry']->has( 'manage_404_and_redirects' ) && ! $rt_editor['registry']->has( 'manage_bulk_operations' ), '13A.15: content_editor hides high-risk redirect & bulk tools' );

	// 2b. aeo_intelligence profile
	$settings_now['tool_profile'] = 'aeo_intelligence';
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_now, false );
	$rt_aeo = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $rt_aeo['registry']->has( 'diagnose_page' ) && $rt_aeo['registry']->has( 'audit_site_health' ) && $rt_aeo['registry']->has( 'manage_schema_graph' ), '13A.16: aeo_intelligence enables AEO/schema/health tools' );
	test_assert_true( ! $rt_aeo['registry']->has( 'edit_gutenberg_blocks' ) && ! $rt_aeo['registry']->has( 'manage_404_and_redirects' ), '13A.17: aeo_intelligence hides unrelated page-builder & redirect tools' );

	// 2c. Explicit allowed_tools + disabled_tools (deny always beats allow!)
	$settings_now['tool_profile']   = 'full';
	$settings_now['allowed_tools']  = [ 'diagnose_page', 'update_seo_metadata', 'manage_404_and_redirects' ];
	$settings_now['disabled_tools'] = [ 'manage_404_and_redirects' ];
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_now, false );
	$rt_granular = \WP_SEO_MCP\boot_mcp_runtime( true );
	$policy      = $rt_granular['registry']->get_access_policy();

	test_assert_same( 2, (int) $policy['enabled_count'], '13A.18: Granular allowlist minus denylist yields exactly 2 enabled tools' );
	test_assert_true( $rt_granular['registry']->has( 'diagnose_page' ) && $rt_granular['registry']->has( 'update_seo_metadata' ), '13A.19: Allowed tools enabled' );
	test_assert_true( ! $rt_granular['registry']->has( 'manage_404_and_redirects' ), '13A.20: disabled_tools overrides allowed_tools (deny wins)' );
	test_assert_true( ! $rt_granular['registry']->has( 'audit_posts_seo' ), '13A.21: Tools outside allowed_tools are hidden' );

	// Verify wp-seo://seo/config exposes granular tool policy
	$cfg_res  = $resources->read_resource( 'wp-seo://seo/config' );
	$cfg_json = json_decode( (string) ( $cfg_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_same( [ 'manage_404_and_redirects' ], $cfg_json['disabled_tools'] ?? [], '13A.22: wp-seo://seo/config exposes disabled_tools policy' );

	// 2d. Token scope-filtered tools/list via filter_by_scope=true
	$scope_auth = new Auth();
	$scope_auth->set_client_context( 'tok_ro_only', [ 'read_only' ] );
	$scope_rpc = new JsonRpc_Handler( $rt_granular['registry'], $scope_auth, $resources );

	$all_list = $scope_rpc->handle( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ] );
	$ro_list  = $scope_rpc->handle( [ 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => [ 'filter_by_scope' => true ] ] );
	$ro_names = array_column( (array) ( $ro_list['result']['tools'] ?? [] ), 'name' );

	test_assert_same( 2, count( $all_list['result']['tools'] ?? [] ), '13A.23: Default tools/list preserves backward-compatible profile discovery' );
	test_assert_same( [ 'diagnose_page' ], $ro_names, '13A.24: tools/list(filter_by_scope=true) returns only read_only tools for read_only token' );

	// Reset settings back to clean full profile
	$settings_now['allowed_tools']  = [];
	$settings_now['disabled_tools'] = [];
	update_option( WP_SEO_MCP_OPTION_KEY, $settings_now, false );

	// =========================================================================
	// 3. Composite Mission Plan Action (diagnose_page action=mission_plan)
	// =========================================================================
	$GLOBALS['wp_test_posts'][13001] = new WP_Post(
		[
			'ID'           => 13001,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'orphan-landing',
			'post_title'   => 'صفحه یتیم بدون متا',
			'post_content' => '<p>متن کوتاه بدون هدینگ و لینک.</p><img src="https://example.com/a.webp" />',
		]
	);
	$GLOBALS['wp_test_posts'][13002] = new WP_Post(
		[
			'ID'           => 13002,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'home',
			'post_title'   => 'خانه',
			'post_content' => '<h1>خانه</h1><p>متن صفحه اصلی.</p>',
		]
	);
	update_option( 'page_on_front', 13002, false );

	$indexer = new Content_Indexer( $guard, $adapter );
	$indexer->index_batch( 1, 20, true );
	$indexer->rebuild_architecture_graph( [ 'persist' => true ] );

	$gsc_store = new GSC_Store();
	// Seed low CTR on 13001 (500 imp, 2 clicks -> 0.4% CTR)
	$GLOBALS['wpdb']->insert(
		$gsc_store->get_table_name(),
		[
			'metric_date'    => gmdate( 'Y-m-d', strtotime( '-5 days' ) ),
			'dimension_type' => 'page',
			'search_scope'   => 'web',
			'url_hash'       => md5( '/orphan-landing' ),
			'page_url'       => 'https://example.com/orphan-landing/',
			'post_id'        => 13001,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 2,
			'impressions'    => 500,
			'ctr'            => 0.004,
			'position'       => 8.0,
			'synced_at'      => gmdate( 'Y-m-d H:i:s' ),
		]
	);

	// Also mark 13001 noindex to test Simulate stage preflight_impact generation
	$adapter->update_robots( 13001, [ 'noindex', 'follow' ] );

	$diag_tool = new Tool_Diagnose_Page( $adapter, $guard, $indexer, $gsc_store );
	$plan_res  = $diag_tool->handle( [ 'action' => 'mission_plan', 'post_id' => 13001 ] );

	test_assert_true( is_array( $plan_res ) && ! is_wp_error( $plan_res ), '13A.25: diagnose_page(action=mission_plan) succeeds in single call' );
	test_assert_same( 'mission_plan', $plan_res['action'] ?? '', '13A.26: Returns action=mission_plan' );
	test_assert_same( 'decay_recovery_workflow', $plan_res['recommended_playbook'] ?? '', '13A.27: Auto-selects decay_recovery_workflow when gsc_low_ctr detected' );

	$plan_stages = array_column( (array) ( $plan_res['plan'] ?? [] ), 'stage' );
	$plan_tools  = array_column( (array) ( $plan_res['plan'] ?? [] ), 'tool' );
	test_assert_true( in_array( 'diagnose', $plan_stages, true ), '13A.28: Plan includes diagnose stage' );
	test_assert_true( in_array( 'simulate', $plan_stages, true ), '13A.29: Plan includes simulate stage (preflight_impact for noindex)' );
	test_assert_true( in_array( 'execute', $plan_stages, true ), '13A.30: Plan includes execute stage' );
	test_assert_same( 'verify', end( $plan_stages ), '13A.31: Plan always ends with verify stage (audit_stored_vs_rendered)' );
	test_assert_true( in_array( 'update_seo_metadata', $plan_tools, true ), '13A.32: Plan proposes update_seo_metadata for missing meta / low CTR' );
	test_assert_true( in_array( 'manage_internal_links', $plan_tools, true ), '13A.33: Plan proposes manage_internal_links for orphan / zero-outbound page' );
	test_assert_true( in_array( 'audit_rendered_content', $plan_tools, true ), '13A.34: Plan closes with audit_rendered_content verification' );

	// Explicit orphan_rescue mission
	$orphan_plan = $diag_tool->handle( [ 'action' => 'mission_plan', 'post_id' => 13002, 'mission' => 'orphan_rescue' ] );
	test_assert_same( 'orphan_rescue_workflow', $orphan_plan['recommended_playbook'] ?? '', '13A.35: Explicit mission=orphan_rescue selects orphan_rescue_workflow' );

	// Invalid post_id error check
	test_assert_error_code( 'mcp_invalid_post_id', $diag_tool->handle( [ 'action' => 'mission_plan' ] ), '13A.36: mission_plan rejects missing post_id' );
}
