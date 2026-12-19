<?php
declare(strict_types=1);
/**
 * قالب اصلی صفحه مدیریت WP SEO MCP — ساختار ماژولار ۲ سطحی (ساده / توسعه‌دهنده).
 *
 * @var array       $settings
 * @var string      $active_tab
 * @var string      $activity_view
 * @var string      $ui_mode
 * @var bool        $is_dev
 * @var string      $log_status
 * @var string      $endpoint_url
 * @var string      $provider_name
 * @var array       $pending_logs
 * @var array       $recent_logs
 * @var int         $pending_count
 * @var int         $stale_count
 * @var array       $users
 * @var array       $public_types
 * @var string      $generated_token
 * @var array|null  $bulk_summary
 * @var string      $notice_code
 * @var string      $notice_err
 * @var int         $conflict_log_id
 * @var string      $conflict_batch_id
 * @var array       $gsc_sync_status
 * @var array       $report_branding
 * @var array       $health_snapshot
 * @var array       $recent_activity
 * @var string      $site_id
 * @var array       $health_checks
 * @var array       $client_configs
 * @var array       $oauth_clients
 * @var array       $oauth_stats
 */

use WP_SEO_MCP\Admin\Admin_Preview_Renderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$notices_map = [
	'settings_saved'       => 'تنظیمات با موفقیت ذخیره شد.',
	'ui_mode_updated'      => 'سطح نمایش پنل کاربری به‌روزرسانی شد.',
	'token_generated'      => 'توکن جدید ساخته شد. همین الان آن را کپی کنید؛ پس از بستن این صفحه دیگر قابل مشاهده نخواهد بود.',
	'token_revoked'        => 'توکن انتخاب‌شده با موفقیت باطل شد.',
	'oauth_client_revoked' => 'دسترسی کلاینت OAuth و تمام توکن‌های مرتبط با آن باطل شد.',
	'oauth_pruned'         => 'توکن‌های منقضی‌شده OAuth با موفقیت پاکسازی شدند.',
	'stale_rejected'       => 'موارد منسوخ (Stale) از صف تایید پاکسازی شدند.',
	'change_approved'      => 'تغییر پیشنهادی با موفقیت تایید و روی سایت اعمال شد.',
	'change_rejected'      => 'تغییر پیشنهادی رد شد.',
	'change_reverted'      => 'تغییر با موفقیت به مقدار قبلی بازگردانده (Rollback) شد.',
	'bulk_approved'        => 'عملیات تایید گروهی انجام شد.',
	'bulk_rejected'        => 'عملیات رد گروهی انجام شد.',
	'batch_approved'       => 'عملیات تایید دسته (Batch) انجام شد.',
	'batch_rejected'       => 'عملیات رد دسته (Batch) انجام شد.',
	'batch_reverted'       => 'عملیات Rollback دسته (Batch) انجام شد.',
	'logs_pruned'          => 'لاگ‌های قدیمی با موفقیت پاکسازی شدند.',
	'gsc_saved'            => 'اعتبارنامه Google Search Console به‌صورت رمزنگاری‌شده ذخیره شد.',
	'gsc_deleted'          => 'اتصال Google Search Console قطع و اعتبارنامه حذف شد.',
	'gsc_pruned'           => 'داده‌های قدیمی تاریخچه GSC پاکسازی شدند.',
	'branding_saved'       => 'تنظیمات برندینگ و White-Label گزارش‌ها ذخیره شد.',
	'wizard_completed'     => 'راه‌اندازی اولیه با موفقیت تکمیل شد! سایت شما آماده اتصال به هوش مصنوعی است.',
	'wizard_skipped'       => 'راه‌انداز اولیه رد شد. هر زمان خواستید می‌توانید از تب نمای کلی دوباره آن را اجرا کنید.',
	'crawler_policy_saved' => 'سیاست دسترسی خزنده‌های هوش مصنوعی با موفقیت ذخیره شد.',
	'webhook_registered'   => 'وب‌هوک جدید ثبت شد. کلید امضای HMAC فقط همین یک‌بار نمایش داده می‌شود.',
	'webhook_deleted'      => 'وب‌هوک انتخاب‌شده با موفقیت حذف شد.',
	'webhook_pinged'       => 'پینگ تست امضاشده (webhook.test) برای مقصد ارسال شد.',
	'serper_saved'         => 'کلید API سرویس Serper.dev به‌صورت رمزنگاری‌شده ذخیره شد.',
	'serper_deleted'       => 'کلید API سرویس Serper.dev حذف شد.',
	'dataforseo_saved'     => 'اعتبارنامه DataForSEO به‌صورت رمزنگاری‌شده ذخیره شد.',
	'dataforseo_deleted'   => 'اعتبارنامه DataForSEO حذف شد.',
	'perf_kill_switch_on'  => 'کلید اضطراری (Kill-Switch) عملکرد فعال شد؛ تمامی بهینه‌سازی‌های زمان اجرا متوقف شدند.',
	'perf_kill_switch_off' => 'کلید اضطراری (Kill-Switch) عملکرد غیرفعال شد.',
	'psi_key_saved'        => 'کلید API سرویس PageSpeed Insights / CrUX به‌صورت رمزنگاری‌شده ذخیره شد.',
	'psi_key_deleted'      => 'کلید API سرویس PageSpeed Insights / CrUX حذف شد.',
	'cloudflare_saved'     => 'اعتبارنامه Cloudflare Edge Cache BYOK به‌صورت رمزنگاری‌شده ذخیره شد.',
	'cloudflare_deleted'   => 'اعتبارنامه Cloudflare Edge Cache BYOK حذف شد.',
];

$scope_labels = [
	'read_only'       => 'فقط خواندن (read_only)',
	'meta_write'      => 'ویرایش متا و اسکیما (meta_write)',
	'content_write'   => 'ویرایش متن صفحه‌سازها (content_write)',
	'technical_admin' => 'مدیریت فنی ریدایرکت و Robots (technical_admin)',
];

$risk_colors = [
	'low'    => '#1d4ed8',
	'medium' => '#b45309',
	'high'   => '#b91c1c',
];

$mode_labels_human = [
	'read_only' => 'فقط بررسی و گزارش',
	'staging'   => 'پیشنهاد با تایید شما',
	'live_safe' => 'اجرای خودکار کارهای کم‌ریسک',
];

$base_url        = admin_url( 'options-general.php?page=wp-seo-mcp' );
$api_tokens      = isset( $settings['api_tokens'] ) && is_array( $settings['api_tokens'] ) ? $settings['api_tokens'] : [];
$pruned_count    = isset( $_GET['mcp_pruned'] ) ? absint( $_GET['mcp_pruned'] ) : null;
$retention_days  = max( 1, (int) ( $settings['log_retention_days'] ?? 90 ) );
$stale_count     = isset( $stale_count ) ? (int) $stale_count : 0;
$oauth_clients   = isset( $oauth_clients ) && is_array( $oauth_clients ) ? $oauth_clients : [];
$oauth_stats     = isset( $oauth_stats ) && is_array( $oauth_stats ) ? $oauth_stats : [];
$health_checks   = isset( $health_checks ) && is_array( $health_checks ) ? $health_checks : [];
$client_configs  = isset( $client_configs ) && is_array( $client_configs ) ? $client_configs : [];
$health_snapshot = isset( $health_snapshot ) && is_array( $health_snapshot ) ? $health_snapshot : [];
$recent_activity = isset( $recent_activity ) && is_array( $recent_activity ) ? $recent_activity : [];
$site_id         = isset( $site_id ) ? (string) $site_id : '';
$cors_origins    = isset( $settings['allowed_cors_origins'] ) && is_array( $settings['allowed_cors_origins'] ) ? $settings['allowed_cors_origins'] : [];
$tool_profile    = isset( $settings['tool_profile'] ) && is_string( $settings['tool_profile'] ) ? $settings['tool_profile'] : 'full';
$ui_mode                  = isset( $ui_mode ) && 'developer' === $ui_mode ? 'developer' : 'simple';
$is_dev                   = ( 'developer' === $ui_mode );
$activity_view            = isset( $activity_view ) && 'history' === $activity_view ? 'history' : 'pending';
$show_wizard              = ! empty( $show_wizard );
$crawler_policy           = isset( $crawler_policy ) && is_array( $crawler_policy ) ? $crawler_policy : [];
$webhooks_list            = isset( $webhooks_list ) && is_array( $webhooks_list ) ? $webhooks_list : [];
$registered_tool_names    = isset( $registered_tool_names ) && is_array( $registered_tool_names ) ? $registered_tool_names : [];
$generated_webhook_secret = isset( $generated_webhook_secret ) ? (string) $generated_webhook_secret : '';
$partials_dir             = __DIR__ . '/partials/';
?>
<div class="wrap wsmcp-admin-wrap wsmcp-mode-<?php echo esc_attr( $ui_mode ); ?>">
	<style>
		.wsmcp-admin-wrap {
			--wsmcp-forest: #1e3b2f;
			--wsmcp-forest-deep: #152b22;
			--wsmcp-forest-soft: #eef3f0;
			--wsmcp-gold: #c8b48a;
			--wsmcp-gold-bright: #dfcda7;
			--wsmcp-cream: #f3e9d2;
			--wsmcp-surface: #ffffff;
			--wsmcp-surface-alt: #faf7f0;
			--wsmcp-border: #d8d2c5;
			--wsmcp-border-gold: rgba(200, 180, 138, 0.55);
			--wsmcp-ink: #1a241f;
			--wsmcp-muted: #55625b;
		}
		.wsmcp-hero {
			display: flex;
			justify-content: space-between;
			align-items: center;
			flex-wrap: wrap;
			gap: 16px;
			margin: 14px 0 18px;
			padding: 18px 22px;
			border-radius: 10px;
			background: linear-gradient(135deg, var(--wsmcp-forest-deep) 0%, var(--wsmcp-forest) 100%);
			border: 1px solid var(--wsmcp-border-gold);
			box-shadow: 0 6px 18px rgba(21, 43, 34, 0.14);
			color: var(--wsmcp-cream);
		}
		.wsmcp-hero-eyebrow {
			font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
			font-size: 11px;
			letter-spacing: 0.08em;
			color: var(--wsmcp-gold-bright);
			margin-bottom: 4px;
		}
		.wsmcp-hero h1 {
			margin: 0 0 6px;
			padding: 0;
			font-size: 18px;
			font-weight: 700;
			line-height: 1.45;
			color: var(--wsmcp-cream);
		}
		.wsmcp-hero-sub {
			margin: 0;
			font-size: 13px;
			color: var(--wsmcp-gold-bright);
		}
		.wsmcp-hero-sub strong { color: #ffffff; }
		.wsmcp-hero-meta {
			display: flex;
			align-items: center;
			gap: 8px;
			flex-wrap: wrap;
		}
		.wsmcp-status-pill,
		.wsmcp-mode-pill {
			display: inline-block;
			padding: 4px 11px;
			border-radius: 999px;
			font-size: 12px;
			font-weight: 600;
			border: 1px solid transparent;
		}
		.wsmcp-status-pill.is-active {
			background: rgba(200, 180, 138, 0.18);
			border-color: var(--wsmcp-gold);
			color: var(--wsmcp-cream);
		}
		.wsmcp-status-pill.is-off {
			background: rgba(255, 255, 255, 0.08);
			border-color: rgba(223, 205, 167, 0.35);
			color: #d6d3cb;
		}
		.wsmcp-mode-pill {
			background: var(--wsmcp-cream);
			color: var(--wsmcp-forest-deep);
			border-color: var(--wsmcp-gold-bright);
			font-size: 11px;
		}
		.wsmcp-ui-switch {
			display: inline-flex;
			align-items: center;
			background: rgba(0, 0, 0, 0.25);
			border: 1px solid rgba(200, 180, 138, 0.45);
			border-radius: 999px;
			padding: 2px;
			gap: 2px;
		}
		.wsmcp-ui-switch button {
			background: transparent;
			border: 0;
			color: var(--wsmcp-gold-bright);
			padding: 4px 10px;
			border-radius: 999px;
			font-size: 11px;
			font-weight: 600;
			cursor: pointer;
			line-height: 1.4;
		}
		.wsmcp-ui-switch button.is-selected {
			background: var(--wsmcp-gold);
			color: var(--wsmcp-forest-deep);
		}
		.wsmcp-admin-wrap .nav-tab-wrapper {
			border-bottom: 1px solid var(--wsmcp-border);
			margin-bottom: 4px;
		}
		.wsmcp-admin-wrap .nav-tab {
			border-radius: 7px 7px 0 0;
			border-color: transparent;
			background: transparent;
			color: var(--wsmcp-muted);
			font-weight: 600;
			transition: color 0.15s ease, background-color 0.15s ease;
		}
		.wsmcp-admin-wrap .nav-tab:hover {
			color: var(--wsmcp-forest);
			background: var(--wsmcp-surface-alt);
		}
		.wsmcp-admin-wrap .nav-tab-active,
		.wsmcp-admin-wrap .nav-tab-active:hover {
			background: var(--wsmcp-surface);
			color: var(--wsmcp-forest-deep);
			border-color: var(--wsmcp-border) var(--wsmcp-border) var(--wsmcp-surface);
			box-shadow: inset 0 2px 0 var(--wsmcp-gold);
		}
		.wsmcp-admin-wrap .card {
			border-radius: 8px;
			border: 1px solid var(--wsmcp-border);
			background: var(--wsmcp-surface);
			box-shadow: 0 2px 8px rgba(26, 36, 31, 0.04);
			max-width: 1020px;
		}
		.wsmcp-admin-wrap .card h2 {
			margin-top: 0;
			padding-bottom: 10px;
			border-bottom: 1px solid #ece7dc;
			color: var(--wsmcp-forest-deep);
			font-size: 15px;
			font-weight: 700;
		}
		.wsmcp-grid-4 {
			display: grid;
			grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
			gap: 14px;
			margin-top: 16px;
			max-width: 1020px;
		}
		.wsmcp-grid-3 {
			display: grid;
			grid-template-columns: repeat(auto-fit, minmax(270px, 1fr));
			gap: 14px;
		}
		.wsmcp-kpi-card {
			background: var(--wsmcp-surface);
			border: 1px solid var(--wsmcp-border);
			border-top: 3px solid var(--wsmcp-gold);
			border-radius: 8px;
			padding: 14px 16px;
			box-shadow: 0 2px 6px rgba(26, 36, 31, 0.04);
		}
		.wsmcp-kpi-label { font-size: 12px; color: var(--wsmcp-muted); margin-bottom: 6px; }
		.wsmcp-kpi-value { font-size: 20px; font-weight: 700; color: var(--wsmcp-forest-deep); line-height: 1.3; }
		.wsmcp-kpi-sub { font-size: 12px; color: var(--wsmcp-muted); margin-top: 4px; }
		.wsmcp-action-card {
			display: block;
			text-decoration: none;
			background: var(--wsmcp-surface-alt);
			border: 1px solid var(--wsmcp-border);
			border-radius: 8px;
			padding: 14px 16px;
			color: var(--wsmcp-ink);
			transition: border-color 0.15s ease, transform 0.15s ease;
		}
		.wsmcp-action-card:hover {
			border-color: var(--wsmcp-gold);
			color: var(--wsmcp-forest-deep);
		}
		.wsmcp-action-card strong { display: block; font-size: 14px; margin-bottom: 4px; color: var(--wsmcp-forest-deep); }
		.wsmcp-action-card span { font-size: 12px; color: var(--wsmcp-muted); }
		.wsmcp-subbox {
			margin-bottom: 18px;
			padding: 14px 16px;
			background: var(--wsmcp-surface-alt);
			border: 1px solid var(--wsmcp-border);
			border-right: 3px solid var(--wsmcp-gold);
			border-radius: 6px;
		}
		.wsmcp-subtabs {
			display: flex;
			gap: 8px;
			align-items: center;
			margin: 16px 0 12px;
			flex-wrap: wrap;
		}
		.wsmcp-batch-bar {
			margin-bottom: 10px;
			padding: 9px 13px;
			background: var(--wsmcp-surface-alt);
			border: 1px solid var(--wsmcp-border);
			border-right: 3px solid var(--wsmcp-forest);
			border-radius: 6px;
			display: flex;
			flex-wrap: wrap;
			gap: 8px;
			align-items: center;
		}
		.wsmcp-batch-chip {
			display: inline-flex;
			gap: 6px;
			align-items: center;
			background: var(--wsmcp-surface);
			padding: 3px 9px;
			border: 1px solid var(--wsmcp-border);
			border-radius: 5px;
		}
		.wsmcp-dev-badge {
			display: inline-block;
			font-size: 10px;
			font-weight: 700;
			padding: 2px 7px;
			border-radius: 4px;
			background: var(--wsmcp-forest-soft);
			border: 1px solid #b7cfc3;
			color: var(--wsmcp-forest-deep);
			margin-right: 6px;
			vertical-align: middle;
		}
		.wsmcp-admin-wrap .button-primary {
			background: var(--wsmcp-forest);
			border-color: var(--wsmcp-forest-deep);
			color: var(--wsmcp-cream);
			box-shadow: 0 1px 2px rgba(21, 43, 34, 0.16);
		}
		.wsmcp-admin-wrap .button-primary:hover,
		.wsmcp-admin-wrap .button-primary:focus {
			background: var(--wsmcp-forest-deep);
			border-color: var(--wsmcp-gold);
			color: var(--wsmcp-gold-bright);
		}
		.wsmcp-admin-wrap .button-secondary:hover,
		.wsmcp-admin-wrap .button-secondary:focus {
			border-color: var(--wsmcp-gold);
			color: var(--wsmcp-forest-deep);
		}
		.mcp-diff-box { font-family: monospace; font-size: 12px; line-height: 1.5; padding: 8px 10px; border-radius: 6px; white-space: pre-wrap; word-break: break-word; max-height: 180px; overflow: auto; margin: 4px 0; direction: auto; }
		.mcp-diff-old { background: #fdf3f2; border: 1px solid #f2c6c2; color: #7f1d1d; }
		.mcp-diff-new { background: var(--wsmcp-forest-soft); border: 1px solid #b7cfc3; color: var(--wsmcp-forest-deep); }
		.mcp-badge { display: inline-block; padding: 2px 7px; border-radius: 4px; font-size: 11px; font-weight: 600; color: #fff; }
		.mcp-scope-pill { display: inline-block; padding: 2px 7px; margin: 2px; border-radius: 4px; background: var(--wsmcp-cream); border: 1px solid var(--wsmcp-border-gold); color: var(--wsmcp-forest-deep); font-size: 11px; font-family: monospace; }
		.wsmcp-choice-grid {
			display: grid;
			grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
			gap: 10px;
			margin-top: 4px;
		}
		.wsmcp-choice-card {
			display: block;
			position: relative;
			cursor: pointer;
			padding: 12px 14px;
			border-radius: 8px;
			border: 1px solid var(--wsmcp-border);
			background: var(--wsmcp-surface-alt);
			transition: border-color 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease;
		}
		.wsmcp-choice-card:hover {
			border-color: var(--wsmcp-gold);
			background: var(--wsmcp-surface);
		}
		.wsmcp-choice-card input[type="radio"] {
			margin-left: 6px;
			vertical-align: middle;
		}
		.wsmcp-choice-card:has(input:checked),
		.wsmcp-choice-card.is-checked {
			border-color: var(--wsmcp-forest);
			background: var(--wsmcp-forest-soft);
			box-shadow: inset 0 0 0 1px var(--wsmcp-forest);
		}
		.wsmcp-choice-title {
			font-weight: 700;
			color: var(--wsmcp-forest-deep);
			font-size: 13px;
		}
		.wsmcp-choice-desc {
			display: block;
			margin-top: 4px;
			font-size: 12px;
			color: var(--wsmcp-muted);
			line-height: 1.5;
		}
		.wsmcp-rec-tag {
			display: inline-block;
			font-size: 10px;
			font-weight: 700;
			padding: 1px 6px;
			border-radius: 4px;
			background: var(--wsmcp-gold);
			color: var(--wsmcp-forest-deep);
			margin-right: 4px;
		}
		.wsmcp-tip {
			display: inline-flex;
			align-items: center;
			justify-content: center;
			width: 17px;
			height: 17px;
			border-radius: 999px;
			background: var(--wsmcp-cream);
			border: 1px solid var(--wsmcp-border-gold);
			color: var(--wsmcp-forest-deep);
			font-size: 11px;
			font-weight: 700;
			cursor: help;
			margin-right: 4px;
			vertical-align: middle;
		}
		.wsmcp-wizard-wrap {
			max-width: 960px;
			margin-top: 16px;
		}
		.wsmcp-wizard-steps {
			display: flex;
			gap: 8px;
			flex-wrap: wrap;
			margin-bottom: 14px;
		}
		.wsmcp-wizard-step-pill {
			padding: 6px 12px;
			border-radius: 999px;
			font-size: 12px;
			font-weight: 600;
			background: var(--wsmcp-surface-alt);
			border: 1px solid var(--wsmcp-border);
			color: var(--wsmcp-muted);
			cursor: pointer;
		}
		.wsmcp-wizard-step-pill.is-active {
			background: var(--wsmcp-forest);
			border-color: var(--wsmcp-gold);
			color: var(--wsmcp-cream);
		}
		.wsmcp-step-list {
			margin: 0 0 14px;
			padding: 0;
			list-style: none;
			display: grid;
			grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
			gap: 10px;
		}
		.wsmcp-step-list li {
			background: var(--wsmcp-surface-alt);
			border: 1px solid var(--wsmcp-border);
			border-right: 3px solid var(--wsmcp-gold);
			border-radius: 6px;
			padding: 10px 12px;
			font-size: 12px;
			line-height: 1.55;
		}
		.wsmcp-step-list strong {
			display: block;
			color: var(--wsmcp-forest-deep);
			margin-bottom: 4px;
		}
		<?php echo Admin_Preview_Renderer::get_inline_styles(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	</style>

	<?php
	require $partials_dir . 'header.php';

	if ( $show_wizard ) {
		require $partials_dir . 'wizard.php';
	} else {
		$tab_partials = [
			'overview' => 'tab-overview.php',
			'keywords' => 'tab-keywords.php',
			'connect'  => 'tab-connect.php',
			'activity' => 'tab-activity.php',
			'reports'  => 'tab-reports.php',
			'settings' => 'tab-settings.php',
		];
		$partial_file = $partials_dir . ( $tab_partials[ $active_tab ] ?? 'tab-overview.php' );
		require $partial_file;
	}
	?>
</div>
