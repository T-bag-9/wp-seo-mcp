<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Decay_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Incident_Triage_Engine;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Security\OAuth_Server;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission9_shared_hosting_budgets_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_post' => true ],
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

	// =========================================================================
	// 1. F-20: True Lazy Loading of OAuth_Server on Frontend (Cold-Boot Subprocess)
	// =========================================================================
	$probe_file  = sys_get_temp_dir() . '/wp_seo_mcp_m9_lazy_oauth_' . getmypid() . '.php';
	$plugin_main = str_replace( '\\', '/', WP_SEO_MCP_FILE );
	$probe_code  = <<<'PHP'
<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
define('WP_SEO_MCP_TEST_MODE', true);
$GLOBALS['actions'] = [];
$GLOBALS['filters'] = [];
$GLOBALS['rewrite_rules'] = [];
function plugin_dir_path(string $f): string { return dirname($f) . '/'; }
function register_activation_hook(string $f, $cb): void {}
function register_deactivation_hook(string $f, $cb): void {}
function add_action(string $h, $cb, int $p = 10, int $a = 1): void { $GLOBALS['actions'][$h][] = $cb; }
function add_filter(string $h, $cb, int $p = 10, int $a = 1): void { $GLOBALS['filters'][$h][] = $cb; }
function add_rewrite_rule(string $rx, string $q, string $after = 'bottom'): void { $GLOBALS['rewrite_rules'][] = $rx; }
function is_admin(): bool { return false; }
function get_option(string $k, $d = false) { return 'wp_seo_mcp_db_version' === $k ? WP_SEO_MCP_DB_VERSION : $d; }
function wp_parse_args($a, $d = []) { return array_merge((array)$d, (array)$a); }
function wp_parse_url(string $u, int $c = -1) { return -1 === $c ? parse_url($u) : parse_url($u, $c); }
function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; }
function sanitize_key(string $k): string { return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', $k)); }

require_once '__PLUGIN_MAIN__';
\WP_SEO_MCP\bootstrap();

// A. Normal frontend pageview must NOT load OAuth_Server (~68KB) or Auth.
$_SERVER['REQUEST_URI'] = '/blog/sample-post/';
foreach (($GLOBALS['actions']['init'] ?? []) as $cb) { $cb(); }
$qvars = [];
foreach (($GLOBALS['filters']['query_vars'] ?? []) as $cb) { $qvars = $cb($qvars); }
$wp = (object) ['query_vars' => []];
foreach (($GLOBALS['actions']['parse_request'] ?? []) as $cb) { $cb($wp); }

if (class_exists('WP_SEO_MCP\\Security\\OAuth_Server', false)) {
	fwrite(STDERR, "OAUTH_LOADED_ON_NORMAL_FRONTEND\n");
	exit(2);
}
if (!in_array('wp_seo_mcp_well_known', $qvars, true)) {
	fwrite(STDERR, "MISSING_QUERY_VAR\n");
	exit(3);
}
if (count($GLOBALS['rewrite_rules']) < 4) {
	fwrite(STDERR, "MISSING_REWRITE_RULES\n");
	exit(4);
}
echo "LAZY_OAUTH_OK";
PHP;
	$probe_code = str_replace( '__PLUGIN_MAIN__', $plugin_main, $probe_code );
	file_put_contents( $probe_file, $probe_code );

	try {
		$cmd     = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $probe_file ) . ' 2>&1';
		$output  = [];
		$code    = 0;
		exec( $cmd, $output, $code );
		$out_str = trim( implode( "\n", $output ) );
		test_assert_same( 0, $code, 'M9.1: Cold-boot frontend subprocess exits cleanly: ' . $out_str );
		test_assert_same( 'LAZY_OAUTH_OK', $out_str, 'M9.2: Normal frontend skips loading OAuth_Server while registering well-known rewrite rules & query_vars' );
	} finally {
		@unlink( $probe_file );
	}

	// =========================================================================
	// 2. F-21: Scope rest_pre_serve_request strictly to /seo-mcp/v1/
	// =========================================================================
	$oauth = new OAuth_Server();

	$other_req  = new WP_REST_Request( [], '', 'GET', '/wp/v2/posts' );
	$other_resp = new WP_REST_Response( '<html><body>Third-party REST HTML</body></html>', 200, [ 'Content-Type' => 'text/html; charset=utf-8' ] );
	ob_start();
	$other_served = $oauth->maybe_serve_html_response( false, $other_resp, $other_req, null );
	$other_out    = (string) ob_get_clean();
	test_assert_same( false, $other_served, 'M9.3: maybe_serve_html_response ignores third-party /wp/v2/posts route' );
	test_assert_same( '', $other_out, 'M9.4: maybe_serve_html_response produces zero output for non-/seo-mcp/v1/ route' );

	$oauth_req  = new WP_REST_Request( [], '', 'GET', '/seo-mcp/v1/oauth/authorize' );
	$oauth_resp = new WP_REST_Response( '<html><body>OAuth Consent</body></html>', 200, [ 'Content-Type' => 'text/html; charset=utf-8' ] );
	ob_start();
	$oauth_served = $oauth->maybe_serve_html_response( false, $oauth_resp, $oauth_req, null );
	$oauth_out    = (string) ob_get_clean();
	test_assert_same( true, $oauth_served, 'M9.5: maybe_serve_html_response serves HTML for /seo-mcp/v1/oauth/authorize' );
	test_assert_true( str_contains( $oauth_out, 'OAuth Consent' ), 'M9.6: OAuth authorize HTML body emitted cleanly' );

	$portal_req  = new WP_REST_Request( [], '', 'GET', '/seo-mcp/v1/approval-portal' );
	$portal_resp = new WP_REST_Response( '<html><body>Client Portal</body></html>', 200, [ 'Content-Type' => 'text/html; charset=utf-8' ] );
	ob_start();
	$portal_served = $oauth->maybe_serve_html_response( false, $portal_resp, $portal_req, null );
	$portal_out    = (string) ob_get_clean();
	test_assert_same( true, $portal_served, 'M9.7: maybe_serve_html_response serves HTML for /seo-mcp/v1/approval-portal' );
	test_assert_true( str_contains( $portal_out, 'Client Portal' ), 'M9.8: Client Approval Portal HTML body emitted cleanly' );

	// =========================================================================
	// 3. F-17: 8-Second Time Budget in Internal_Link_Engine
	// =========================================================================
	test_assert_same( 8.0, Internal_Link_Engine::DEFAULT_TIME_BUDGET_SEC, 'M9.9: Internal_Link_Engine default time budget is 8.0 seconds' );

	$GLOBALS['wp_test_posts'][9101] = new WP_Post(
		[
			'ID'           => 9101,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'technical-seo-guide',
			'post_title'   => 'Technical SEO Guide',
			'post_content' => '<p>Technical SEO guide covering crawl budget, internal links, and canonical tags.</p>',
		]
	);
	$GLOBALS['wp_test_posts'][9102] = new WP_Post(
		[
			'ID'           => 9102,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'wordpress-seo-checklist',
			'post_title'   => 'WordPress SEO Checklist',
			'post_content' => '<p>Read our technical SEO guide to optimize crawl budget and canonical tags across WordPress.</p>',
		]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth );
	$indexer = new Content_Indexer( $guard, $adapter );
	$indexer->index_batch( 1, 20, true );
	$link_engine = new Internal_Link_Engine( $indexer );

	$normal_sugg = $link_engine->suggest_opportunities( 9101, 'inbound', 10, 0.10 );
	test_assert_true( is_array( $normal_sugg ) && ! is_wp_error( $normal_sugg ), 'M9.10: suggest_opportunities succeeds under default 8s budget' );
	test_assert_same( false, $normal_sugg['partial'] ?? true, 'M9.11: Normal suggest_opportunities reports partial=false' );
	test_assert_same( false, $normal_sugg['budget_exceeded'] ?? true, 'M9.12: Normal suggest_opportunities reports budget_exceeded=false' );
	test_assert_same( 8.0, (float) ( $normal_sugg['time_budget_sec'] ?? 0 ), 'M9.13: Normal suggest_opportunities reports time_budget_sec=8.0' );

	$capped_sugg = $link_engine->suggest_opportunities( 9101, 'inbound', 10, 0.10, 0.0 );
	test_assert_true( is_array( $capped_sugg ) && ! is_wp_error( $capped_sugg ), 'M9.14: Budget-capped suggest_opportunities returns graceful partial array' );
	test_assert_same( true, $capped_sugg['partial'] ?? false, 'M9.15: Budget-capped suggest_opportunities reports partial=true' );
	test_assert_same( true, $capped_sugg['budget_exceeded'] ?? false, 'M9.16: Budget-capped suggest_opportunities reports budget_exceeded=true' );

	// =========================================================================
	// 4. F-19: 8-Second Time Budget in Incident_Triage_Engine
	// =========================================================================
	test_assert_same( 8.0, Incident_Triage_Engine::DEFAULT_TIME_BUDGET_SEC, 'M9.17: Incident_Triage_Engine default time budget is 8.0 seconds' );

	$logger    = new Audit_Logger( $adapter, $auth );
	$gsc_store = new GSC_Store();
	$gsc_cli   = new GSC_Client();
	$decay     = new Content_Decay_Engine( $gsc_cli, $logger, $gsc_store, $guard, $adapter );
	$rendered  = new Tool_Rendered_Content( $guard, $adapter );
	$triage    = new Incident_Triage_Engine( $decay, $logger, $guard, $adapter, $gsc_store, $indexer, $rendered );

	$triage_normal = $triage->triage( [ 'post_id' => 9101, 'include_rendered_check' => false ] );
	test_assert_true( is_array( $triage_normal ) && ! is_wp_error( $triage_normal ), 'M9.18: Incident_Triage_Engine::triage succeeds under default 8s budget' );
	test_assert_same( false, $triage_normal['partial'] ?? true, 'M9.19: Normal triage reports partial=false' );
	test_assert_same( false, $triage_normal['budget_exceeded'] ?? true, 'M9.20: Normal triage reports budget_exceeded=false' );
	test_assert_same( [], $triage_normal['skipped_stages'] ?? [ 'x' ], 'M9.21: Normal triage skips 0 stages' );
	test_assert_same( 8.0, (float) ( $triage_normal['time_budget_sec'] ?? 0 ), 'M9.22: Normal triage reports time_budget_sec=8.0' );

	$GLOBALS['wp_test_http_calls'] = [];
	$triage_capped = $triage->triage(
		[
			'post_id'                => 9101,
			'include_rendered_check' => true,
			'time_budget_sec'        => 0.0,
		]
	);
	test_assert_true( is_array( $triage_capped ) && ! is_wp_error( $triage_capped ), 'M9.23: Budget-capped triage returns graceful partial report' );
	test_assert_same( true, $triage_capped['partial'] ?? false, 'M9.24: Budget-capped triage reports partial=true' );
	test_assert_same( true, $triage_capped['budget_exceeded'] ?? false, 'M9.25: Budget-capped triage reports budget_exceeded=true' );
	test_assert_true( in_array( 'impact_watchdog', (array) ( $triage_capped['skipped_stages'] ?? [] ), true ), 'M9.26: Budget-capped triage skips impact_watchdog stage' );
	test_assert_true( in_array( 'rendered_html_drift', (array) ( $triage_capped['skipped_stages'] ?? [] ), true ), 'M9.27: Budget-capped triage skips rendered_html_drift stage' );
	test_assert_same( 0, count( $GLOBALS['wp_test_http_calls'] ), 'M9.28: Budget-capped triage makes 0 live HTTP calls when budget is exhausted' );
}
