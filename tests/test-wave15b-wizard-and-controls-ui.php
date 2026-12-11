<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Admin\Settings_Page;
use WP_SEO_MCP\Integrations\AI_Crawler_Governance;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;

function run_wave15b_wizard_and_controls_ui_tests(): void {
	wp_seo_mcp_test_reset();

	if ( ! function_exists( 'check_admin_referer' ) ) {
		function check_admin_referer( string $action = '-1', string $query_arg = '_wpnonce' ): bool {
			return true;
		}
	}
	if ( ! function_exists( 'wp_safe_redirect' ) ) {
		function wp_safe_redirect( string $location, int $status = 302 ): bool {
			$GLOBALS['wp_test_last_redirect'] = $location;
			return true;
		}
	}
	if ( ! defined( 'WP_SEO_MCP_TEST_MODE' ) ) {
		define( 'WP_SEO_MCP_TEST_MODE', true );
	}

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'           => 1,
		'user_login'   => 'editor_seo',
		'display_name' => 'ویرایشگر سئو',
		'caps'         => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$logger  = new Audit_Logger( $adapter, $auth );
	$page    = new Settings_Page( $logger, $adapter );

	$prev_get  = $_GET;
	$prev_post = $_POST;

	// =========================================================================
	// 1. Fresh Install Auto-Triggers 4-Step Setup Wizard
	// =========================================================================
	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'          => false,
			'wizard_completed' => false,
			'execution_mode'   => 'read_only',
			'ui_mode'          => 'simple',
		],
		false
	);

	$_GET = [];
	ob_start();
	$page->render_page();
	$wizard_html = (string) ob_get_clean();

	test_assert_true( false !== strpos( $wizard_html, 'wsmcp-setup-wizard' ), '15B.1: Fresh install (enabled=false, wizard_completed=false) renders Setup Wizard automatically' );
	test_assert_true( false !== strpos( $wizard_html, 'مرحله ۱ از ۴' ) && false !== strpos( $wizard_html, 'مرحله ۴ از ۴' ), '15B.1: Setup Wizard renders all 4 steps' );
	test_assert_true( false !== strpos( $wizard_html, 'wp_seo_mcp_skip_wizard' ), '15B.1: Setup Wizard includes skip action' );
	test_assert_true( false !== strpos( $wizard_html, 'wp_seo_mcp_complete_wizard' ), '15B.1: Setup Wizard includes completion action' );

	// =========================================================================
	// 2. Skip Wizard Marks wizard_completed=true and Shows Overview
	// =========================================================================
	$page->handle_skip_wizard();
	$after_skip = \WP_SEO_MCP\get_settings();
	test_assert_same( true, $after_skip['wizard_completed'], '15B.2: handle_skip_wizard sets wizard_completed=true' );
	test_assert_same( false, $after_skip['enabled'], '15B.2: handle_skip_wizard keeps server disabled' );

	$_GET = [];
	ob_start();
	$page->render_page();
	$overview_after_skip = (string) ob_get_clean();
	test_assert_true( false === strpos( $overview_after_skip, 'id="wsmcp-setup-wizard"' ), '15B.2: Overview no longer auto-shows wizard after skip' );
	test_assert_true( false !== strpos( $overview_after_skip, 'wizard=1' ), '15B.2: Overview provides button to re-launch Setup Wizard' );

	// Explicit ?wizard=1 re-launches Setup Wizard anytime
	$_GET = [ 'tab' => 'overview', 'wizard' => '1' ];
	ob_start();
	$page->render_page();
	$relaunch_html = (string) ob_get_clean();
	test_assert_true( false !== strpos( $relaunch_html, 'id="wsmcp-setup-wizard"' ), '15B.2: ?wizard=1 explicitly opens Setup Wizard' );

	// =========================================================================
	// 3. Complete Wizard Applies Autonomy, Scope, Profile & Enables Server
	// =========================================================================
	$_POST = [
		'execution_mode'     => 'staging',
		'allowed_post_types' => [ 'post', 'page' ],
		'tool_profile'       => 'seo_core',
		'bound_user_id'      => '1',
		'enable_server'      => '1',
	];
	$page->handle_complete_wizard();
	$_POST = $prev_post;

	$after_wiz = \WP_SEO_MCP\get_settings();
	test_assert_same( true, $after_wiz['enabled'], '15B.3: Wizard completion enables server' );
	test_assert_same( true, $after_wiz['wizard_completed'], '15B.3: Wizard completion marks wizard_completed=true' );
	test_assert_same( 'staging', $after_wiz['execution_mode'], '15B.3: Wizard persists chosen execution_mode' );
	test_assert_same( 'seo_core', $after_wiz['tool_profile'], '15B.3: Wizard persists chosen tool_profile' );
	test_assert_same( 1, (int) $after_wiz['bound_user_id'], '15B.3: Wizard persists bound_user_id' );

	// =========================================================================
	// 4. Guided 3-Step GSC in Connect Tab + Human-Language Cards in Settings Tab
	// =========================================================================
	$_GET = [ 'tab' => 'connect', 'ui_mode' => 'simple' ];
	ob_start();
	$page->render_page();
	$connect_html = (string) ob_get_clean();
	test_assert_true( false !== strpos( $connect_html, 'راهنمای ۳ مرحله‌ای امن' ), '15B.4: Connect tab renders guided 3-step GSC card' );
	test_assert_true( false !== strpos( $connect_html, 'wsmcp-step-list' ), '15B.4: Connect tab renders step list UI' );

	$_GET = [ 'tab' => 'settings', 'ui_mode' => 'simple' ];
	ob_start();
	$page->render_page();
	$settings_simple = (string) ob_get_clean();
	test_assert_true( false !== strpos( $settings_simple, 'دوست دارید هوش مصنوعی چقدر مستقل عمل کند؟' ), '15B.5: Settings tab uses human-language autonomy prompt' );
	test_assert_true( false !== strpos( $settings_simple, 'کنترل دسترسی ربات‌های هوش مصنوعی' ), '15B.5: Simple settings tab includes AI Crawler Governance card' );
	test_assert_true( false === strpos( $settings_simple, 'name="allowed_tools"' ), '15B.5: Simple settings tab hides allowed_tools developer textarea' );
	test_assert_true( false === strpos( $settings_simple, 'wp_seo_mcp_register_webhook' ), '15B.5: Simple settings tab hides Federation Webhooks card' );

	// =========================================================================
	// 5. AI Crawler Governance UI Handler (Save & Clear)
	// =========================================================================
	$_POST = [
		'crawler_policy_profile' => 'allow_search_block_training',
		'crawler_disallow_paths' => "/members/\n/private/",
	];
	$page->handle_save_crawler_policy();
	$_POST = $prev_post;

	$pol = AI_Crawler_Governance::get_policy();
	test_assert_same( true, $pol['enabled'], '15B.6: handle_save_crawler_policy enables policy' );
	test_assert_same( 'allow_search_block_training', $pol['profile'], '15B.6: Policy profile persisted as allow_search_block_training' );
	test_assert_same( [ '/members/', '/private/' ], $pol['disallow_paths'], '15B.6: Policy disallow_paths persisted cleanly' );

	$_POST = [ 'crawler_policy_profile' => 'none' ];
	$page->handle_save_crawler_policy();
	$_POST = $prev_post;
	test_assert_same( false, AI_Crawler_Governance::get_policy()['enabled'], '15B.6: Selecting none clears crawler policy' );

	// =========================================================================
	// 6. Developer Mode: allowed_tools / disabled_tools + Webhooks UI & Handlers
	// =========================================================================
	$_POST = [
		'form_scope'         => 'developer',
		'enabled'            => '1',
		'execution_mode'     => 'staging',
		'bound_user_id'      => '1',
		'allowed_post_types' => [ 'post', 'page' ],
		'tool_profile'       => 'full',
		'allowed_tools'      => 'audit_posts_seo, diagnose_page',
		'disabled_tools'     => 'manage_404_and_redirects',
	];
	$page->handle_save_settings();
	$_POST = $prev_post;

	$dev_saved = \WP_SEO_MCP\get_settings();
	test_assert_same( [ 'audit_posts_seo', 'diagnose_page' ], $dev_saved['allowed_tools'], '15B.7: Developer save persists allowed_tools' );
	test_assert_same( [ 'manage_404_and_redirects' ], $dev_saved['disabled_tools'], '15B.7: Developer save persists disabled_tools' );

	// Register Webhook via admin handler (unsafe localhost rejected, public HTTPS succeeds)
	$_POST = [
		'webhook_label'  => 'Bad Local',
		'webhook_url'    => 'https://127.0.0.1/hook',
		'webhook_events' => [ 'mutation.applied' ],
	];
	$page->handle_register_webhook();
	$_POST = $prev_post;
	test_assert_same( 0, count( ( new Webhook_Dispatcher() )->list_webhooks() ), '15B.8: Unsafe SSRF webhook URL rejected by admin handler' );

	$_POST = [
		'webhook_label'     => 'Agency Hub Prod',
		'webhook_url'       => 'https://93.184.216.34/hooks/seo',
		'webhook_agency_id' => 'ag_main',
		'webhook_events'    => [ 'mutation.applied', 'anomaly.detected' ],
	];
	$page->handle_register_webhook();
	$_POST = $prev_post;

	$wh_list = ( new Webhook_Dispatcher() )->list_webhooks();
	test_assert_same( 1, count( $wh_list ), '15B.8: Valid HTTPS webhook registered via admin handler' );
	$wh_id = (string) ( $wh_list[0]['id'] ?? '' );

	// Render Developer Settings Tab and verify one-time signing secret, tools filter & webhook row
	$_GET = [ 'tab' => 'settings', 'ui_mode' => 'developer' ];
	ob_start();
	$page->render_page();
	$settings_dev = (string) ob_get_clean();

	test_assert_true( false !== strpos( $settings_dev, 'whsec_' ), '15B.9: Developer settings displays one-time webhook signing secret flash' );
	test_assert_true( false !== strpos( $settings_dev, 'Agency Hub Prod' ), '15B.9: Developer settings lists registered webhook' );
	test_assert_true( false !== strpos( $settings_dev, 'name="allowed_tools"' ) && false !== strpos( $settings_dev, 'name="disabled_tools"' ), '15B.9: Developer settings renders allowed_tools and disabled_tools textareas' );

	// Ping & Delete webhook via admin handlers
	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => '{"ok":true}',
		],
	];
	$_POST = [ 'webhook_id' => $wh_id ];
	$page->handle_ping_webhook();
	test_assert_true( false !== strpos( (string) ( $GLOBALS['wp_test_last_redirect'] ?? '' ), 'webhook_pinged' ), '15B.10: handle_ping_webhook sends signed test ping' );

	$_POST = [ 'webhook_id' => $wh_id ];
	$page->handle_delete_webhook();
	$_POST = $prev_post;
	$_GET  = $prev_get;
	test_assert_same( 0, count( ( new Webhook_Dispatcher() )->list_webhooks() ), '15B.10: handle_delete_webhook removes webhook cleanly' );
}
