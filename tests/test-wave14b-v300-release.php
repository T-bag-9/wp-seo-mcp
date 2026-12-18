<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;

function run_wave14b_v300_release_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Official v3.0.0 Version & DB Schema Contract
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '3.0.0', '>=' ), '14B.1: WP_SEO_MCP_VERSION is >= 3.0.0' );
	test_assert_true( version_compare( WP_SEO_MCP_DB_VERSION, '2.3.0', '>=' ), '14B.2: WP_SEO_MCP_DB_VERSION is >= 2.3.0' );

	$plugin_header = (string) file_get_contents( WP_SEO_MCP_FILE );
	test_assert_true( false !== strpos( $plugin_header, 'Version:     ' . WP_SEO_MCP_VERSION ), '14B.3: wp-seo-mcp.php plugin header matches WP_SEO_MCP_VERSION' );

	// =========================================================================
	// 2. Agency Hub Architecture Blueprint Presence & Completeness
	// =========================================================================
	$arch_doc_path = WP_SEO_MCP_DIR . 'docs/AGENCY-HUB-ARCHITECTURE.md';
	test_assert_true( file_exists( $arch_doc_path ), '14B.4: docs/AGENCY-HUB-ARCHITECTURE.md exists' );
	$arch_doc = (string) file_get_contents( $arch_doc_path );
	test_assert_true( false !== strpos( $arch_doc, 'wp-seo://site/health-snapshot' ), '14B.5: Architecture doc specifies wp-seo://site/health-snapshot contract' );
	test_assert_true( false !== strpos( $arch_doc, 'Browser AXO' ), '14B.6: Architecture doc covers Browser AXO runner pipeline' );
	test_assert_true( false !== strpos( $arch_doc, 'Ed25519' ), '14B.7: Architecture doc specifies Ed25519 anti-cracking license entitlement model' );
	test_assert_true( false !== strpos( $arch_doc, 'Row-Level Security' ), '14B.8: Architecture doc specifies multi-tenant RLS isolation' );
	test_assert_true( false !== strpos( $arch_doc, 'X-WP-SEO-MCP-Signature' ), '14B.9: Architecture doc specifies HMAC webhook signature verification' );

	// =========================================================================
	// 3. Live v3.0.0 Protocol & Federation Surface Verification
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
			'tool_profile'       => 'full',
		],
		false
	);

	$adapter    = new Native_Adapter();
	$auth       = new Auth();
	$auth->set_client_context( 'tok_v300', Auth::ALLOWED_SCOPES );
	$guard      = new Guard( $auth );
	$logger     = new Audit_Logger( $adapter, $auth );
	$report_gen = new Report_Generator( $guard, $adapter, $logger );
	$resources  = new MCP_Resources( $guard, $adapter, $logger, null, $report_gen );
	$registry   = new Tool_Registry();
	$rpc        = new JsonRpc_Handler( $registry, $auth, $resources );

	$init = $rpc->handle( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [] ] );
	test_assert_same( WP_SEO_MCP_VERSION, $init['result']['serverInfo']['version'] ?? '', '14B.10: MCP initialize reports active WP_SEO_MCP_VERSION' );

	$prof_res = $resources->read_resource( 'wp-seo://site/profile' );
	$prof     = json_decode( (string) ( $prof_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_same( WP_SEO_MCP_VERSION, $prof['plugin_version'] ?? '', '14B.11: wp-seo://site/profile reports active WP_SEO_MCP_VERSION' );

	$snap_res = $resources->read_resource( 'wp-seo://site/health-snapshot' );
	$snap     = json_decode( (string) ( $snap_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_same( WP_SEO_MCP_VERSION, $snap['plugin_version'] ?? '', '14B.12: wp-seo://site/health-snapshot reports active WP_SEO_MCP_VERSION' );
	test_assert_same( WP_SEO_MCP_DB_VERSION, $snap['db_version'] ?? '', '14B.13: wp-seo://site/health-snapshot reports active WP_SEO_MCP_DB_VERSION' );

	// Core v3.0.0 contract enums intact
	test_assert_true( count( Tool_Registry::ALLOWED_PROFILES ) >= 6, '14B.14: All 6+ tool profiles available' );
	test_assert_same( 4, count( Auth::ALLOWED_AGENCY_ROLES ), '14B.15: All 4 agency roles available in v3.0.0' );
	test_assert_true( count( Webhook_Dispatcher::ALLOWED_EVENTS ) >= 7, '14B.16: All 7+ webhook event types available' );
	test_assert_same( 5, count( $resources->list_resources() ), '14B.17: All 5 MCP resources registered in v3.0.0' );
	test_assert_true( count( $resources->list_prompts() ) >= 7, '14B.18: All core MCP prompts/playbooks registered (>= 7)' );

	// =========================================================================
	// 4. Production Upgrade Safety Regressions (metric_unique drop + deferred flush + build-zip)
	// =========================================================================
	// 4a. Upgrading from DB 2.2.0 with legacy 4-col metric_unique drops old index before dbDelta
	update_option( 'wp_seo_mcp_db_version', '2.2.0', true );
	$GLOBALS['wp_test_gsc_index_cols']       = [ 'metric_date', 'dimension_type', 'url_hash', 'query_hash' ];
	$GLOBALS['wpdb']->queries_log            = [];
	$GLOBALS['wp_test_did_actions']          = [];
	$GLOBALS['wp_test_actions']              = [];
	$GLOBALS['wp_test_flush_rewrites_count'] = 0;

	\WP_SEO_MCP\maybe_upgrade_db();

	$queries_joined = implode( "\n", $GLOBALS['wpdb']->queries_log );
	test_assert_true( false !== strpos( $queries_joined, 'ALTER TABLE wp_seo_mcp_gsc_metrics DROP INDEX metric_unique' ), '14B.19: Upgrade from DB 2.2.0 drops legacy 4-column metric_unique index before dbDelta' );
	test_assert_same( 0, (int) $GLOBALS['wp_test_flush_rewrites_count'], '14B.20: maybe_upgrade_db() before init does NOT flush_rewrite_rules immediately during plugins_loaded' );
	test_assert_true( has_action( 'init' ), '14B.21: maybe_upgrade_db() defers rewrite flush to init hook' );

	do_action( 'init' );
	test_assert_same( 1, (int) $GLOBALS['wp_test_flush_rewrites_count'], '14B.22: Deferred rewrite flush executes once on init' );

	// 4b. When metric_unique already includes search_scope, DROP INDEX is NOT executed
	update_option( 'wp_seo_mcp_db_version', '2.2.0', true );
	$GLOBALS['wp_test_gsc_index_cols'] = [ 'metric_date', 'dimension_type', 'search_scope', 'url_hash', 'query_hash' ];
	$GLOBALS['wpdb']->queries_log      = [];
	\WP_SEO_MCP\activate_plugin();
	$queries_after = implode( "\n", $GLOBALS['wpdb']->queries_log );
	test_assert_true( false === strpos( $queries_after, 'DROP INDEX metric_unique' ), '14B.23: Skips DROP INDEX when metric_unique already contains search_scope' );
	test_assert_same( 2, (int) $GLOBALS['wp_test_flush_rewrites_count'], '14B.24: activate_plugin() flushes immediately when init has already run' );

	// 4c. Release packager excludes dev/internal docs directories
	$build_zip_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'bin/build-zip.php' );
	test_assert_true(
		false !== strpos( $build_zip_src, "'docs'" )
		&& false !== strpos( $build_zip_src, "'tests'" )
		&& false !== strpos( $build_zip_src, "'bin'" )
		&& false !== strpos( $build_zip_src, "'.skill-docs'" ),
		'14B.25: bin/build-zip.php excludes tests, bin, docs, and .skill-docs from release ZIP'
	);
}
