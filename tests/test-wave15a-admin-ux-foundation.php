<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Admin\Settings_Page;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;

function run_wave15a_admin_ux_foundation_tests(): void {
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
		'user_login'   => 'admin',
		'display_name' => 'مدیر سایت',
		'caps'         => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];

	// =========================================================================
	// 1. Modular View Partials Presence
	// =========================================================================
	$partials = [
		'admin/views/settings-view.php',
		'admin/views/partials/header.php',
		'admin/views/partials/tab-overview.php',
		'admin/views/partials/tab-connect.php',
		'admin/views/partials/tab-activity.php',
		'admin/views/partials/tab-reports.php',
		'admin/views/partials/tab-settings.php',
	];
	foreach ( $partials as $rel ) {
		test_assert_true( file_exists( WP_SEO_MCP_DIR . $rel ), '15A.1: Partial exists: ' . $rel );
	}

	// =========================================================================
	// 2. Default Settings & 2-Level UI Mode (Simple vs Developer)
	// =========================================================================
	$defaults = \WP_SEO_MCP\get_default_settings();
	test_assert_same( 'simple', $defaults['ui_mode'] ?? '', '15A.2: Default ui_mode is simple' );
	test_assert_same( false, $defaults['wizard_completed'] ?? true, '15A.2: Default wizard_completed is false' );

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'                     => true,
			'bound_user_id'               => 1,
			'execution_mode'              => 'staging',
			'allowed_post_types'          => [ 'post', 'page' ],
			'protect_page_builders'       => true,
			'allow_private_posts'         => true,
			'trust_proxy_headers'         => true,
			'rate_limit_per_min'          => 120,
			'log_retention_days'          => 45,
			'allowed_cors_origins'        => [ 'https://claude.ai' ],
			'tool_profile'                => 'seo_core',
			'enable_ai_markdown_delivery' => true,
			'enable_ai_bot_telemetry'     => true,
			'enable_indexnow'             => true,
			'indexnow_key'                => 'abcdef1234567890abcdef1234567890',
			'ui_mode'                     => 'simple',
		],
		false
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_15a', Auth::ALLOWED_SCOPES );
	$logger = new Audit_Logger( $adapter, $auth );

	$GLOBALS['wp_test_posts'][1501] = new WP_Post(
		[
			'ID'          => 1501,
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_name'   => 'wave15a-page',
			'post_title'  => 'صفحه تست ۱۵A',
		]
	);
	$logger->record( 'update_seo_metadata', 1501, 'seo:title', 'عنوان قدیم', 'عنوان جدید ۱۵A', Audit_Logger::STATUS_PENDING );
	$logger->record( 'update_seo_metadata', 1501, 'seo:description', 'توضیح قدیم', 'توضیح جدید ۱۵A', Audit_Logger::STATUS_APPLIED );

	$page     = new Settings_Page( $logger, $adapter );
	$prev_get = $_GET;

	// =========================================================================
	// 3. Default Tab is Overview (Simple vs Developer)
	// =========================================================================
	$_GET = [];
	ob_start();
	$page->render_page();
	$overview_simple = (string) ob_get_clean();

	test_assert_true( false !== strpos( $overview_simple, 'wsmcp-mode-simple' ), '15A.3: Default render uses simple mode wrapper class' );
	test_assert_true( false !== strpos( $overview_simple, 'پرامپت‌های آماده برای شروع' ), '15A.3: Overview tab renders quick AI prompts' );
	test_assert_true( false !== strpos( $overview_simple, 'آخرین فعالیت‌های ثبت‌شده' ), '15A.3: Overview tab renders recent activity table' );
	test_assert_true( false === strpos( $overview_simple, 'تست سلامت Endpoint و OAuth Discovery' ), '15A.3: Overview simple mode hides Endpoint Health Check table' );

	$_GET = [ 'tab' => 'overview', 'ui_mode' => 'developer' ];
	ob_start();
	$page->render_page();
	$overview_dev = (string) ob_get_clean();

	test_assert_true( false !== strpos( $overview_dev, 'wsmcp-mode-developer' ), '15A.4: Developer mode applies wsmcp-mode-developer class' );
	test_assert_true( false !== strpos( $overview_dev, 'تست سلامت Endpoint و OAuth Discovery' ), '15A.4: Overview developer mode shows Endpoint Health Check table' );
	test_assert_true( false !== strpos( $overview_dev, 'site_' ), '15A.4: Overview developer mode displays federation site_id' );

	// =========================================================================
	// 4. Reports Tab Bug Fix: ZERO Duplicate OAuth / Health / Snippets Cards
	// =========================================================================
	$_GET = [ 'tab' => 'reports', 'ui_mode' => 'developer' ];
	ob_start();
	$page->render_page();
	$reports_html = (string) ob_get_clean();

	test_assert_true( false !== strpos( $reports_html, 'تنظیمات برندینگ و White-Label' ), '15A.5: Reports tab renders branding form' );
	test_assert_true( false !== strpos( $reports_html, 'خروجی سریع گزارش‌های آماده تحویل' ), '15A.5: Reports tab renders export table' );
	test_assert_true( false === strpos( $reports_html, 'مدیریت کلاینت‌ها و توکن‌های OAuth 2.1' ), '15A.5: Reports tab has NO duplicate OAuth 2.1 card' );
	test_assert_true( false === strpos( $reports_html, 'تست سلامت Endpoint و OAuth Discovery' ), '15A.5: Reports tab has NO duplicate Health Check card' );
	test_assert_true( false === strpos( $reports_html, 'wsmcp-cfg-claude' ), '15A.5: Reports tab has NO duplicate JSON Config Snippets card' );

	// =========================================================================
	// 5. Connect Tab: Simple vs Developer Isolation
	// =========================================================================
	$_GET = [ 'tab' => 'connect', 'ui_mode' => 'simple' ];
	ob_start();
	$page->render_page();
	$connect_simple = (string) ob_get_clean();

	test_assert_true( false !== strpos( $connect_simple, 'wsmcp-endpoint-copy' ), '15A.6: Connect tab renders quick-copy endpoint URL' );
	test_assert_true( false !== strpos( $connect_simple, 'اتصال Google Search Console' ), '15A.6: Connect tab includes GSC card' );
	test_assert_true( false === strpos( $connect_simple, 'wp_seo_mcp_create_token' ), '15A.6: Connect simple mode hides Scoped API Token creation form' );
	test_assert_true( false === strpos( $connect_simple, 'مدیریت کلاینت‌ها و توکن‌های OAuth 2.1' ), '15A.6: Connect simple mode hides OAuth DCR table' );

	$_GET = [ 'tab' => 'connect', 'ui_mode' => 'developer' ];
	ob_start();
	$page->render_page();
	$connect_dev = (string) ob_get_clean();

	test_assert_true( false !== strpos( $connect_dev, 'wp_seo_mcp_create_token' ), '15A.7: Connect developer mode exposes Scoped API Token form' );
	test_assert_true( false !== strpos( $connect_dev, 'مدیریت کلاینت‌ها و توکن‌های OAuth 2.1' ), '15A.7: Connect developer mode exposes OAuth DCR table' );
	test_assert_true( false !== strpos( $connect_dev, 'توکن قدیمی (Legacy' ), '15A.7: Connect developer mode exposes Legacy Token card' );

	// =========================================================================
	// 6. Activity Center Unified Tab + Legacy ?tab=queue & ?tab=logs Aliases
	// =========================================================================
	$_GET = [ 'tab' => 'queue' ];
	ob_start();
	$page->render_page();
	$alias_queue = (string) ob_get_clean();
	test_assert_true( false !== strpos( $alias_queue, 'تغییرات در انتظار تایید (Staging Queue)' ), '15A.8: Legacy ?tab=queue renders Activity pending view' );
	test_assert_true( false !== strpos( $alias_queue, 'عنوان جدید ۱۵A' ), '15A.8: Legacy ?tab=queue lists pending item' );

	$_GET = [ 'tab' => 'logs' ];
	ob_start();
	$page->render_page();
	$alias_logs = (string) ob_get_clean();
	test_assert_true( false !== strpos( $alias_logs, 'تاریخچه ۵۰ تغییر اخیر' ), '15A.9: Legacy ?tab=logs renders Activity history view' );
	test_assert_true( false !== strpos( $alias_logs, 'توضیح جدید ۱۵A' ), '15A.9: Legacy ?tab=logs lists applied item' );

	// =========================================================================
	// 7. Settings Tab Simple Save MUST NOT Wipe Developer Settings!
	// =========================================================================
	$_GET = [ 'tab' => 'settings', 'ui_mode' => 'simple' ];
	ob_start();
	$page->render_page();
	$settings_simple = (string) ob_get_clean();
	test_assert_true( false !== strpos( $settings_simple, 'name="form_scope" value="simple"' ), '15A.10: Simple settings form sets form_scope=simple' );
	test_assert_true( false === strpos( $settings_simple, 'name="allowed_cors_origins"' ), '15A.10: Simple settings form hides CORS textarea' );
	test_assert_true( false === strpos( $settings_simple, 'name="trust_proxy_headers"' ), '15A.10: Simple settings form hides proxy headers checkbox' );

	$prev_post = $_POST;
	$_POST     = [
		'form_scope'         => 'simple',
		'enabled'            => '1',
		'execution_mode'     => 'live_safe',
		'bound_user_id'      => '1',
		'allowed_post_types' => [ 'post', 'page' ],
		'tool_profile'       => 'full',
	];
	$page->handle_save_settings();
	$_POST = $prev_post;

	$saved = \WP_SEO_MCP\get_settings();
	test_assert_same( 'live_safe', $saved['execution_mode'], '15A.11: Simple save updates execution_mode' );
	test_assert_same( 'full', $saved['tool_profile'], '15A.11: Simple save updates tool_profile' );
	test_assert_same( true, $saved['protect_page_builders'], '15A.11: Simple save preserves protect_page_builders=true' );
	test_assert_same( true, $saved['allow_private_posts'], '15A.11: Simple save preserves allow_private_posts=true' );
	test_assert_same( true, $saved['trust_proxy_headers'], '15A.11: Simple save preserves trust_proxy_headers=true' );
	test_assert_same( 120, $saved['rate_limit_per_min'], '15A.11: Simple save preserves rate_limit_per_min=120' );
	test_assert_same( 45, $saved['log_retention_days'], '15A.11: Simple save preserves log_retention_days=45' );
	test_assert_same( [ 'https://claude.ai' ], $saved['allowed_cors_origins'], '15A.11: Simple save preserves allowed_cors_origins' );
	test_assert_same( true, $saved['enable_indexnow'], '15A.11: Simple save preserves enable_indexnow=true' );
	test_assert_same( 'abcdef1234567890abcdef1234567890', $saved['indexnow_key'], '15A.11: Simple save preserves indexnow_key' );

	// =========================================================================
	// 8. UI Mode Toggle Handler Persists simple <-> developer
	// =========================================================================
	$_POST = [
		'ui_mode'     => 'developer',
		'return_tab'  => 'overview',
		'return_view' => 'pending',
	];
	$page->handle_toggle_ui_mode();
	$_POST = $prev_post;
	$_GET  = $prev_get;

	test_assert_same( 'developer', \WP_SEO_MCP\get_settings()['ui_mode'] ?? '', '15A.12: handle_toggle_ui_mode persists developer mode' );
}
