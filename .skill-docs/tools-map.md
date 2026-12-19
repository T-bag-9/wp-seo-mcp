# WP SEO MCP - MCP Tools Skeletons (23 Tools)

> Auto-generated on 2026-12-19 14:37:28 UTC (34 files).

## `includes/tools/class-tool-assets-lcp.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
/** Consolidated read-only MCP tool for LCP/CLS HTML audit, plugin/theme/3p asset attribution, */
class Tool_Assets_LCP {
    public function __construct(Guard $guard, ?Perf_LCP_Media_Engine $engine = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-audit-posts.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Audit_Posts {
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-bulk-operations.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Bulk_Operations {
    public function __construct(Guard $guard, Bulk_Job_Runner $runner, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-classic-html.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Classic_HTML {
    public function __construct(Guard $guard, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-competitor-intelligence.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Competitor_Intelligence {
    public function __construct(Guard $guard, Competitor_Intelligence_Engine $engine);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-cwv.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_CWV {
    public const PSI_TIMEOUT_SEC = 8;
    public const PSI_OPTION_KEY = 'wp_seo_mcp_byok_psi';
    public const PSI_VAULT_CONTEXT = 'byok-psi-v1';
    public const HISTORY_OPTION_KEY = 'wp_seo_mcp_cwv_history';
    public function __construct(Guard $guard, ?Snapshot_Store $snapshots = null);
    /** Encrypt and save a Google PageSpeed Insights API key in Secret_Vault. */
    public static function save_api_key(string $api_key);
    public static function delete_api_key(): void;
    public static function get_api_key_status(): array;
    /** Resolve PSI API key from Secret_Vault first, with backward-compatible fallback to WP_SEO_MCP_PSI_API_KEY. */
    public static function resolve_api_key(): string;
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
    /** Direct Chrome UX Report (CrUX) API query for fast real-user 28-day p75 field metrics. */
    public function get_crux_field_data(array $args, string $strategy = 'mobile');
    public function get_page_vitals(array $args, string $strategy = 'mobile');
    /** ثبت اسنپ‌شات تاریخ‌دار CWV با تفکیک دقیق داده‌های Field (CrUX) و Lab (Lighthouse). */
    public function record_history_snapshot(array $summary, int $post_id = 0, ?string $recorded_at = null): void;
    /** دریافت تاریخچه و روند مجزای داده‌های Field (CrUX) و Lab (Lighthouse) برای یک آدرس. */
    public function get_vitals_history(array $args, string $strategy = 'mobile');
    public function parse_psi_response(array $body, string $url, string $strategy): array;
}
```

---

## `includes/tools/class-tool-diagnose-page.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Diagnose_Page {
    public function __construct(SEO_Adapter_Interface $adapter, Guard $guard, ?Content_Indexer $indexer = null, ?GSC_Store $gsc_store = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-editable-surfaces.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Editable_Surfaces {
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-elementor-audit.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Elementor_Audit {
    public function __construct(Guard $guard);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-elementor-text.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Elementor_Text {
    public function __construct(Guard $guard, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-gsc-opportunities.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_GSC_Opportunities {
    public function __construct(GSC_Client $client, Audit_Logger $logger, ?GSC_Store $store = null, ?Guard $guard = null, ?SEO_Adapter_Interface $adapter = null, ?Content_Indexer $indexer = null, ?Tool_Rendered_Content $rendered_auditor = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-gsc.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_GSC {
    public function __construct(GSC_Client $client, ?Guard $guard = null, ?GSC_Store $store = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
    /** تبدیل خروجی URL Inspection به Findingهای استاندارد و قابل اقدام (قابل استفاده مشترک د�... */
    public static function build_inspection_findings(array $inspection, int $post_id = 0): array;
}
```

---

## `includes/tools/class-tool-gutenberg-blocks.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Gutenberg_Blocks {
    public function __construct(Guard $guard, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function execute(array $args);
}
```

---

## `includes/tools/class-tool-indexability.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Indexability {
    public function __construct(Guard $guard, ?SEO_Adapter_Interface $adapter = null, ?Content_Indexer $indexer = null, ?Redirect_Adapter_Interface $redirect_adapter = null, ?GSC_Client $gsc_client = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
    /** ممیزی تگ‌های hreflang در HTML رندرشده (پشتیبانی از WPML / Polylang). */
    public function evaluate_hreflang_links(int $post_id, string $permalink, array $links, bool $is_self_noindex = false): array;
    /** ممیزی کامل سئوی چندزبانه (Multilingual SEO Intelligence): */
    public function audit_multilingual_seo(array $args = []);
    /** ارزیابی قطعی و قابل تست یک خوشه چندزبانه (بررسی دوطرفه hreflang، canonical/noindex، و مت... */
    public function evaluate_multilingual_cluster(array $pages): array;
    /** اعتبارسنجی کد BCP 47 برای hreflang (مثل en، fa، fa-IR، zh-Hans، zh-Hant-TW، x-default). */
    public static function is_valid_hreflang_code(string $code): bool;
}
```

---

## `includes/tools/class-tool-internal-links-manager.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Internal_Links_Manager {
    public function __construct(Guard $guard, Internal_Link_Engine $engine, Audit_Logger $logger, ?Content_Indexer $indexer = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-keyword-research.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Keyword_Research {
    public function __construct(Guard $guard, Keyword_Intelligence_Engine $engine, ?BYOK_Provider_Manager $byok_manager = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-links.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Internal_Links {
    public function __construct(Guard $guard, ?Content_Indexer $indexer = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-media-alt.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Media_Alt {
    public function __construct(Guard $guard, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function handle_list(array $args): array;
    public function handle_update(array $args);
}
```

---

## `includes/tools/class-tool-optimization-bundle.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Optimization_Bundle {
    public function __construct(Guard $guard, Optimization_Bundle_Compiler $compiler);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-performance-health.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
/** Consolidated read-only MCP tool for server/PHP/OPcache, database autoload/bloat, */
class Tool_Performance_Health {
    public function __construct(Guard $guard, ?Perf_Server_Auditor $server_auditor = null, ?Perf_Cache_Bridge $cache_bridge = null, ?Snapshot_Store $snapshots = null, ?Audit_Logger $logger = null, ?GSC_Store $gsc_store = null, ?Webhook_Dispatcher $webhooks = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-performance-manager.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
/** Consolidated write MCP tool for opt-in frontend performance runtime tweaks, */
class Tool_Performance_Manager {
    public function __construct(Guard $guard, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-post-core-text.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Post_Core_Text {
    public function __construct(Guard $guard, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-redirects.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Redirects {
    public function __construct(Guard $guard, Audit_Logger $logger, ?Redirect_Adapter_Interface $redirect_adapter = null, ?SEO_Adapter_Interface $adapter = null, ?Content_Indexer $indexer = null, ?GSC_Store $gsc_store = null, ?Bulk_Job_Runner $job_runner = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-rendered-content.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Rendered_Content {
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
    /** Audit Persian orthography and propose lossless HTML-safe fixes for a post. */
    public function audit_persian_orthography(int $post_id);
    public function audit_page(int $post_id, bool $force_refresh = false, string $scope = 'main');
    /** ممیزی آمادگی استناد AI (Citation-Readiness) روی HTML رندرشده صفحه. */
    public function audit_citation_readiness(int $post_id, bool $force_refresh = false, string $scope = 'main');
    /** تشخیص تضاد بین متا، کنونیکال، روبوتز، کارت OG و اسکیمای ذخیره‌شده در آداپتو... */
    public function audit_stored_vs_rendered(int $post_id, bool $force_refresh = false, string $scope = 'main');
}
```

---

## `includes/tools/class-tool-reports.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Reports {
    public function __construct(Guard $guard, Report_Generator $generator, ?Client_Approval_Portal $approval_portal = null, ?Webhook_Dispatcher $webhooks = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-schema-graph.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Schema_Graph {
    public function __construct(Guard $guard, Audit_Logger $logger, ?SEO_Adapter_Interface $adapter = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-schema.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Schema {
    /** تفکیک دقیق «اعتبار ساختاری Schema.org» از «واجد شرایط بودن برای نمایش Rich Result در �... */
    public static function get_rich_result_policy(string $schema_type): array;
    public function __construct(Guard $guard, ?SEO_Adapter_Interface $adapter = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-seo-controls.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_SEO_Controls {
    public function __construct(Guard $guard, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-site-health.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Site_Health {
    public const LLMS_OPTION_KEY = Llms_Runtime::OPTION_KEY;
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter, Audit_Logger $logger, ?Redirect_Adapter_Interface $redirect_adapter = null, ?Content_Indexer $indexer = null, ?GSC_Store $gsc_store = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-site-meta-text.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Site_Meta_Text {
    public function __construct(Guard $guard, Audit_Logger $logger, ?SEO_Adapter_Interface $adapter = null);
    /** Sanitize and enforce security blocklist on custom meta key allowlist. */
    public static function sanitize_meta_key_allowlist($raw): array;
    public static function get_allowed_custom_meta_keys(): array;
    public static function is_meta_key_allowed(string $meta_key): bool;
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-taxonomies.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Taxonomies {
    public function __construct(Guard $guard, ?SEO_Adapter_Interface $adapter = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-update-meta.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_Update_Meta {
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter, Audit_Logger $logger);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-woocommerce-manager.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
class Tool_WooCommerce_Manager {
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter, Audit_Logger $logger, ?Redirect_Adapter_Interface $redirect_adapter = null);
    public function register(Tool_Registry $registry): void;
    public function handle(array $args);
}
```

---

## `includes/tools/class-tool-woocommerce-seo.php` [SKELETON]

```php
namespace WP_SEO_MCP\Tools;
function WP_SEO_MCP\get_settings;
class Tool_WooCommerce_SEO {
    public function __construct(Guard $guard, ?SEO_Adapter_Interface $adapter = null, ?GSC_Store $gsc_store = null);
    public function register(Tool_Registry $registry): void;
    public static function is_woocommerce_active(): bool;
    public function handle(array $args);
    /** تحلیل قطعی و قابل تست تطابق داده‌های تجاری محصول ووکامرس با HTML زنده و JSON-LD. */
    public function analyze_product_merchant_parity(WP_Post $product, string $rendered_html, array $variations = []): array;
}
```
