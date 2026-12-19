# WP SEO MCP - Admin Settings & Preview Renderer

> Auto-generated on 2026-12-19 14:37:28 UTC (2 files).

## `admin/class-settings-page.php` [SKELETON]

```php
namespace WP_SEO_MCP\Admin;
function WP_SEO_MCP\get_settings;
class Settings_Page {
    public function __construct(?Audit_Logger $logger = null, ?SEO_Adapter_Interface $adapter = null, ?Report_Generator $report_generator = null, ?callable $runtime_loader = null);
    public function register(): void;
    public function add_menu_page(): void;
    public function render_page(): void;
    public function handle_toggle_ui_mode(): void;
    public function handle_complete_wizard(): void;
    /** شناسایی پست‌تایپ‌های ساختاری شناخته‌شده قالب‌ها/گوتنبرگ (مانند cms_block وو�... */
    public static function get_structural_opt_in_post_types(array $public_types = []): array;
    /** فیلتر کردن لیست پست‌تایپ‌های انتخاب‌شده فقط به پست‌تایپ‌های عمومی ثبت‌... */
    public static function filter_valid_post_types(array $raw_types, array $fallback = [ 'post' ]): array;
    public function handle_skip_wizard(): void;
    public function handle_save_crawler_policy(): void;
    public function handle_register_webhook(): void;
    public function handle_delete_webhook(): void;
    public function handle_ping_webhook(): void;
    public function handle_save_settings(): void;
    public function handle_create_token(): void;
    public function handle_revoke_token(): void;
    public function handle_generate_token(): void;
    public function handle_log_action(): void;
    public function handle_bulk_log_action(): void;
    public function handle_batch_action(): void;
    public function handle_prune_logs(): void;
    public function handle_save_gsc(): void;
    public function handle_delete_gsc(): void;
    public function handle_prune_gsc(): void;
    public function handle_save_branding(): void;
    public function handle_export_report(): void;
    public static function format_diff_value(string $raw): string;
    public function handle_reject_stale(): void;
    public function handle_revoke_oauth_client(): void;
    public function handle_prune_oauth(): void;
    public function handle_activate_license(): void;
    public function handle_recheck_license(): void;
    public function handle_deactivate_license(): void;
    public function handle_save_serper(): void;
    public function handle_delete_serper(): void;
    public function handle_save_dataforseo(): void;
    public function handle_delete_dataforseo(): void;
    public function handle_toggle_perf_kill_switch(): void;
    public function handle_save_psi_key(): void;
    public function handle_delete_psi_key(): void;
    public function handle_save_cloudflare(): void;
    public function handle_delete_cloudflare(): void;
    public function handle_export_keywords(): void;
}
```

---

## `includes/admin/class-admin-preview-renderer.php` [SKELETON]

```php
namespace WP_SEO_MCP\Admin;
class Admin_Preview_Renderer {
    /** خروجی CSS سبک و ایزوله برای پیش‌نمایش SERP و Diff (فقط در صفحات پنل افزونه). */
    public static function get_inline_styles(): string;
    /** رندر کارت پیش‌نمایش SERP گوگل با شمارنده کاراکتر عنوان و توضیحات. */
    public static function render_serp_preview(string $title, string $description, string $url = '', ?string $dir = null): string;
    /** رندر پیش‌نمایش Diff قبل و بعد (امن در برابر XSS؛ پشتیبانی از رشته و آرایه/JSON). */
    public static function render_diff($before, $after, string $field_key = ''): string;
    /** رندر جدول Diff چندردیفه برای تغییرات گروهی ویجت‌های المنتور (elementor:widget_batch). */
    public static function render_widget_batch_diff($before, $after): string;
    /** رندر جدول Diff چندردیفه برای تغییرات گروهی Classic HTML (classic_html:batch). */
    public static function render_classic_html_batch_diff($before, $after): string;
}
```
