<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\AI_Bot_Telemetry;
use WP_SEO_MCP\Integrations\AI_Crawler_Governance;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_wave10c_crawler_governance_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Version 2.3.0, Uninstall Cleanup & Mutation_Bus Registration
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '2.3.0', '>=' ), '10C.1: WP_SEO_MCP_VERSION >= 2.3.0' );

	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_crawler_policy' ), '10C.2: uninstall.php removes wp_seo_mcp_crawler_policy option' );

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

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_10c', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );
	$tool    = new Tool_Site_Health( $guard, $adapter, $logger );

	test_assert_true( null !== $logger->get_mutation_bus()->resolve( 'site:crawler_policy' ), '10C.3: Mutation_Bus resolves site:crawler_policy' );

	// =========================================================================
	// 2. 3-Tier Bot Taxonomy & AI_Bot_Telemetry Category Aggregation
	// =========================================================================
	$catalog = AI_Crawler_Governance::get_bot_catalog();
	test_assert_same( 'training', $catalog['GPTBot']['category'] ?? '', '10C.4: GPTBot categorized as training' );
	test_assert_same( 'ai_search', $catalog['OAI-SearchBot']['category'] ?? '', '10C.5: OAI-SearchBot categorized as ai_search' );
	test_assert_same( 'ai_search', $catalog['Claude-SearchBot']['category'] ?? '', '10C.6: Claude-SearchBot categorized as ai_search' );
	test_assert_same( 'user_fetch', $catalog['ChatGPT-User']['category'] ?? '', '10C.7: ChatGPT-User categorized as user_fetch' );
	test_assert_same( 'user_fetch', $catalog['Claude-User']['category'] ?? '', '10C.8: Claude-User categorized as user_fetch' );

	$cls_search = AI_Bot_Telemetry::classify_request( 'Mozilla/5.0 (compatible; Claude-SearchBot/1.0)' );
	test_assert_same( 'Claude-SearchBot', $cls_search['bot_family'] ?? '', '10C.9: Telemetry detects Claude-SearchBot' );
	test_assert_same( 'ai_search', $cls_search['crawler_category'] ?? '', '10C.10: Telemetry classifies Claude-SearchBot as ai_search' );

	$cls_user = AI_Bot_Telemetry::classify_request( 'Perplexity-User/1.0' );
	test_assert_same( 'Perplexity-User', $cls_user['bot_family'] ?? '', '10C.11: Telemetry detects Perplexity-User' );
	test_assert_same( 'user_fetch', $cls_user['crawler_category'] ?? '', '10C.12: Telemetry classifies Perplexity-User as user_fetch' );

	$telemetry = new AI_Bot_Telemetry();
	$today     = gmdate( 'Y-m-d' );
	$telemetry->record_hit( 0, 'GPTBot/1.2', '', $today );
	$telemetry->record_hit( 0, 'OAI-SearchBot/1.0', '', $today );
	$telemetry->record_hit( 0, 'Claude-User/1.0', '', $today );
	$telemetry->record_hit( 0, 'Mozilla/5.0 Chrome/129', 'https://chatgpt.com/c/123', $today );
	$tel_summary = $telemetry->get_summary( 30, 20 );
	test_assert_same( 1, (int) ( $tel_summary['by_category']['training'] ?? 0 ), '10C.13: Telemetry aggregates training hits' );
	test_assert_same( 1, (int) ( $tel_summary['by_category']['ai_search'] ?? 0 ), '10C.14: Telemetry aggregates ai_search hits' );
	test_assert_same( 1, (int) ( $tel_summary['by_category']['user_fetch'] ?? 0 ), '10C.15: Telemetry aggregates user_fetch hits' );
	test_assert_same( 1, (int) ( $tel_summary['by_category']['referral'] ?? 0 ), '10C.16: Telemetry aggregates referral hits' );

	// =========================================================================
	// 3. Policy Sanitization, Validation & Injection Protection
	// =========================================================================
	$bad_prof = AI_Crawler_Governance::sanitize_policy( [ 'profile' => 'hack_everything' ] );
	test_assert_error_code( 'mcp_invalid_crawler_profile', $bad_prof, '10C.17: Rejects unknown policy_profile' );

	$bad_bot = AI_Crawler_Governance::sanitize_policy( [ 'profile' => 'custom', 'bot_overrides' => [ "Bad Bot\nDisallow: /" => 'disallow' ] ] );
	test_assert_error_code( 'mcp_invalid_bot_name', $bad_bot, '10C.18: Rejects CRLF/space injection in bot_overrides' );

	$bad_path = AI_Crawler_Governance::sanitize_policy( [ 'profile' => 'allow_search_block_training', 'disallow_paths' => [ "/private/\nUser-agent: *" ] ] );
	test_assert_error_code( 'mcp_invalid_disallow_path', $bad_path, '10C.19: Rejects CRLF injection in disallow_paths' );

	$no_slash_path = AI_Crawler_Governance::sanitize_policy( [ 'profile' => 'allow_search_block_training', 'disallow_paths' => [ 'members/' ] ] );
	test_assert_error_code( 'mcp_invalid_disallow_path', $no_slash_path, '10C.20: Rejects disallow_paths not starting with "/"' );

	$valid_custom = AI_Crawler_Governance::sanitize_policy(
		[
			'profile'        => 'custom',
			'categories'     => [ 'training' => 'disallow', 'ai_search' => 'allow', 'user_fetch' => 'allow' ],
			'bot_overrides'  => [ 'google-extended' => 'allow' ],
			'disallow_paths' => [ '/members/', '/checkout/' ],
		]
	);
	test_assert_true( is_array( $valid_custom ) && ! is_wp_error( $valid_custom ), '10C.21: Accepts valid custom policy with bot_overrides & disallow_paths' );
	test_assert_same( 'allow', $valid_custom['bot_overrides']['Google-Extended'] ?? '', '10C.22: Normalizes bot_overrides case to official catalog name' );

	$expected_rules = AI_Crawler_Governance::resolve_expected_bot_rules( $valid_custom );
	test_assert_same( 'disallowed', $expected_rules['GPTBot']['expected_access'] ?? '', '10C.23: Training bot GPTBot resolves to disallowed' );
	test_assert_same( 'allowed', $expected_rules['Google-Extended']['expected_access'] ?? '', '10C.24: Per-bot override allows Google-Extended despite training=disallow' );
	test_assert_same( 'allowed', $expected_rules['OAI-SearchBot']['expected_access'] ?? '', '10C.25: AI Search bot OAI-SearchBot resolves to allowed' );

	// =========================================================================
	// 4. WordPress robots_txt Filter (Dormant Default, Idempotency, blog_public=0 Guard)
	// =========================================================================
	$gov      = new AI_Crawler_Governance();
	$base_txt = "User-agent: *\nDisallow: /wp-admin/\n";
	test_assert_same( $base_txt, $gov->filter_robots_txt( $base_txt, true ), '10C.26: filter_robots_txt leaves output untouched when no policy is enabled' );

	// Preview mode (read-only) does not persist
	$preview = $tool->handle(
		[
			'action'         => 'manage_ai_crawlers',
			'crawler_mode'   => 'preview_policy',
			'policy_profile' => 'allow_search_block_training',
			'disallow_paths' => [ '/internal/' ],
		]
	);
	test_assert_true( is_array( $preview ) && ! is_wp_error( $preview ), '10C.27: preview_policy succeeds without writing' );
	test_assert_same( false, AI_Crawler_Governance::get_policy()['enabled'] ?? true, '10C.28: preview_policy does not persist policy to DB' );
	test_assert_true( false !== strpos( (string) ( $preview['robots_preview'] ?? '' ), 'Disallow: /internal/' ), '10C.29: robots_preview includes custom disallow_paths' );

	// =========================================================================
	// 5. Access Guards + RISK_HIGH Staging + Apply + Verification + Rollback
	// =========================================================================
	// Insufficient scope
	$auth->set_client_context( 'tok_meta_only', [ 'read_only', 'meta_write' ] );
	$scope_err = $tool->handle( [ 'action' => 'manage_ai_crawlers', 'crawler_mode' => 'apply_policy', 'policy_profile' => 'allow_search_block_training' ] );
	test_assert_error_code( 'mcp_insufficient_scope', $scope_err, '10C.30: apply_policy requires technical_admin scope' );
	$auth->set_client_context( 'tok_10c', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );

	// read_only mode blocked
	$ro_settings                   = \WP_SEO_MCP\get_settings();
	$ro_settings['execution_mode'] = 'read_only';
	update_option( WP_SEO_MCP_OPTION_KEY, $ro_settings, false );
	$ro_err = $tool->handle( [ 'action' => 'manage_ai_crawlers', 'crawler_mode' => 'apply_policy', 'policy_profile' => 'allow_search_block_training' ] );
	test_assert_error_code( 'mcp_read_only_mode', $ro_err, '10C.31: apply_policy blocked in read_only mode' );

	// Restore live_safe -> still stages as RISK_HIGH
	$ro_settings['execution_mode'] = 'live_safe';
	update_option( WP_SEO_MCP_OPTION_KEY, $ro_settings, false );

	$staged = $tool->handle(
		[
			'action'         => 'manage_ai_crawlers',
			'crawler_mode'   => 'apply_policy',
			'policy_profile' => 'allow_search_block_training',
			'disallow_paths' => [ '/members/' ],
		]
	);
	test_assert_same( 'staged_for_approval', $staged['status'] ?? '', '10C.32: apply_policy always stages for approval even in live_safe mode' );
	test_assert_same( Guard::RISK_HIGH, $staged['risk'] ?? '', '10C.33: apply_policy stages with RISK_HIGH' );
	$log_id = (int) ( $staged['log_id'] ?? 0 );
	test_assert_true( $log_id > 0, '10C.34: Staged policy receives valid Audit_Logger log_id' );

	// Apply staged & confirm Read-After-Write verification
	test_assert_true( true === $logger->apply_staged( $log_id, true ), '10C.35: apply_staged(strict_verify=true) applies site:crawler_policy cleanly' );
	test_assert_same( 'verified', $logger->get_last_verification()['status'] ?? '', '10C.36: Read-After-Write verification confirms persisted crawler policy' );

	// Test filter_robots_txt active output, idempotency, and blog_public=0 protection
	$filtered_1 = $gov->filter_robots_txt( $base_txt, true );
	$filtered_2 = $gov->filter_robots_txt( $filtered_1, true );
	test_assert_same( $filtered_1, $filtered_2, '10C.37: filter_robots_txt is idempotent across repeated invocations' );
	test_assert_true( false !== strpos( $filtered_1, 'User-agent: GPTBot' ) && false !== strpos( $filtered_1, 'User-agent: OAI-SearchBot' ), '10C.38: Filtered robots.txt includes training & AI search rules' );

	$private_site_robots = "User-agent: *\nDisallow: /\n";
	test_assert_same( $private_site_robots, $gov->filter_robots_txt( $private_site_robots, false ), '10C.39: blog_public=0 prevents AI policy from injecting Allow: /' );

	// =========================================================================
	// 6. audit_ai_crawlers: In-Sync Governance vs Conflict Detection
	// =========================================================================
	$GLOBALS['wp_test_http_queue'] = [
		'https://example.com/robots.txt' => [
			'response' => [ 'code' => 200 ],
			'body'     => $filtered_1 . "\nSitemap: https://example.com/sitemap_index.xml\n",
		],
	];
	$audit_ok = $tool->handle( [ 'action' => 'audit_ai_crawlers' ] );
	test_assert_same( 0, (int) ( $audit_ok['governance']['policy_conflicts_count'] ?? -1 ), '10C.40: audit_ai_crawlers reports 0 conflicts when live robots.txt matches active policy' );
	test_assert_same( 'disallowed', $audit_ok['ai_bots']['GPTBot']['access'] ?? '', '10C.41: GPTBot evaluated as disallowed' );
	test_assert_same( 'allowed', $audit_ok['ai_bots']['OAI-SearchBot']['access'] ?? '', '10C.42: OAI-SearchBot evaluated as allowed' );
	test_assert_true( in_array( 'GPTBot', $audit_ok['categories_summary']['training']['disallowed'] ?? [], true ), '10C.43: categories_summary groups GPTBot under training.disallowed' );
	test_assert_true( in_array( 'OAI-SearchBot', $audit_ok['categories_summary']['ai_search']['allowed'] ?? [], true ), '10C.44: categories_summary groups OAI-SearchBot under ai_search.allowed' );

	// Contradictory live robots.txt (another plugin blocks OAI-SearchBot and allows GPTBot)
	$GLOBALS['wp_test_http_queue'] = [
		'https://example.com/robots.txt' => [
			'response' => [ 'code' => 200 ],
			'body'     => "User-agent: GPTBot\nAllow: /\n\nUser-agent: OAI-SearchBot\nDisallow: /\n\nSitemap: https://example.com/sitemap_index.xml\n",
		],
	];
	$audit_conflict  = $tool->handle( [ 'action' => 'audit_ai_crawlers' ] );
	$conflict_issues = array_column( (array) ( $audit_conflict['findings'] ?? [] ), 'issue' );
	test_assert_true( (int) ( $audit_conflict['governance']['policy_conflicts_count'] ?? 0 ) >= 2, '10C.45: Detects policy conflicts when live robots.txt contradicts active governance policy' );
	test_assert_true( in_array( 'crawler_policy_conflict', $conflict_issues, true ), '10C.46: Emits high-severity crawler_policy_conflict finding' );

	// Rollback conflict detection & forced rollback
	AI_Crawler_Governance::save_policy( [ 'enabled' => true, 'profile' => 'block_all' ] );
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $log_id, false ), '10C.47: site:crawler_policy rollback detects manual edit when force=false' );
	test_assert_true( true === $logger->rollback( $log_id, true ), '10C.48: site:crawler_policy rollback succeeds with force=true' );
	test_assert_same( false, AI_Crawler_Governance::get_policy()['enabled'] ?? true, '10C.49: Rollback restores original disabled/empty policy' );

	// No active policy + OAI-SearchBot blocked on public site -> ai_search_bots_blocked advisory finding
	$GLOBALS['wp_test_http_queue'] = [
		'https://example.com/robots.txt' => [
			'response' => [ 'code' => 200 ],
			'body'     => "User-agent: OAI-SearchBot\nDisallow: /\n\nSitemap: https://example.com/sitemap_index.xml\n",
		],
	];
	$audit_search_blk = $tool->handle( [ 'action' => 'audit_ai_crawlers' ] );
	$blk_issues       = array_column( (array) ( $audit_search_blk['findings'] ?? [] ), 'issue' );
	test_assert_true( in_array( 'ai_search_bots_blocked', $blk_issues, true ), '10C.50: Flags ai_search_bots_blocked when AI search crawler is blocked on public site' );

	// clear_policy stages and clears active policy cleanly
	AI_Crawler_Governance::save_policy( [ 'enabled' => true, 'profile' => 'block_training_only' ] );
	$clear_staged = $tool->handle( [ 'action' => 'manage_ai_crawlers', 'crawler_mode' => 'clear_policy' ] );
	test_assert_same( 'staged_for_approval', $clear_staged['status'] ?? '', '10C.51: clear_policy stages as RISK_HIGH' );
	test_assert_true( true === $logger->apply_staged( (int) $clear_staged['log_id'], true ), '10C.52: Applying staged clear_policy disables governance policy and verifies cleanly' );
	test_assert_same( false, AI_Crawler_Governance::get_policy()['enabled'] ?? true, '10C.53: Active policy is cleared after clear_policy approval' );
}
