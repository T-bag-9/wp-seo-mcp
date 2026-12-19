# WP SEO MCP - Additional Files

> Auto-generated on 2026-12-19 14:37:28 UTC (7 files).

## `includes/performance/class-cloudflare-byok-client.php` [SKELETON]

```php
namespace WP_SEO_MCP\Performance;
/** Optional Cloudflare BYOK client encrypted via Secret_Vault (autoload = false). */
class Cloudflare_BYOK_Client {
    public const OPTION_KEY = 'wp_seo_mcp_byok_cloudflare';
    public const VAULT_CONTEXT = 'byok-cloudflare-v1';
    public static function save_credentials(string $api_token, string $zone_id, bool $enabled = true);
    public static function delete_credentials(): void;
    public static function is_configured(): bool;
    public static function is_enabled(): bool;
    public static function get_status(): array;
    /** Read-only Cloudflare zone cache/performance settings. */
    public function get_zone_cache_status();
    /** Purge up to 30 specific URLs from Cloudflare edge cache. */
    public function purge_urls(array $urls);
    /** Purge the entire Cloudflare zone cache. */
    public function purge_everything();
}
```

---

## `includes/performance/class-perf-builder-auditor.php` [SKELETON]

```php
namespace WP_SEO_MCP\Performance;
/** Deep read-only auditor for Elementor (_elementor_data & _elementor_css), WoodMart theme */
class Perf_Builder_Auditor {
    public const CSS_BLOAT_WARNING_BYTES = 1048576;
    public const CSS_BLOAT_CRITICAL_BYTES = 3145728;
    public function __construct(Guard $guard, ?Snapshot_Store $snapshots = null);
    /** Deep Elementor audit: widget-to-bloat attribution, section vs flexbox container ratio, */
    public function audit_elementor_deep(int $post_id = 0, int $limit = 10);
    /** Audit _elementor_css postmeta bloat (total bytes/rows + top offending posts). */
    public function audit_elementor_css_bloat(int $top_limit = 15): array;
    /** Read-only WoodMart performance advisor inspecting xts-woodmart-options. */
    public function audit_woodmart_performance(): array;
    /** Diagnostics-only heavy embed auditor (Aparat, YouTube, Vimeo, Google Maps, chat widgets). */
    public function audit_heavy_embeds(int $post_id = 0, string $url = '', ?string $prefetched_html = null);
    /** Template performance matrix grouped by {builder}:{template} and correlated with */
    public function audit_template_performance(int $limit = 50): array;
}
```

---

## `includes/performance/class-perf-cache-bridge.php` [SKELETON]

```php
namespace WP_SEO_MCP\Performance;
/** Cache-plugin stack detector, read-only configuration advisor, TTFB/WooCommerce probe, */
class Perf_Cache_Bridge {
    public const BULK_PURGE_THRESHOLD = 20;
    /** Register debounced post-mutation cache purge hooks (only when performance module is opted in). */
    public static function register_debounced_hooks(): void;
    /** Hook callback for wp_seo_mcp_mutation_applied. */
    public static function on_mutation_applied($post_id_or_payload): void;
    public static function queue_post_purge(int $post_id): void;
    public static function get_queued_post_ids(): array;
    public static function reset_debounced_state(): void;
    /** Flush all queued post purges once (collapsing >20 unique posts into a single domain purge). */
    public static function flush_debounced_purges(): array;
    /** Detect active page-cache and optimization plugins plus WP_CACHE drop-in state. */
    public function detect_cache_stack(): array;
    /** Read-only advisor inspecting LiteSpeed Cache, WP Rocket, and FlyingPress options. */
    public function audit_cache_config_translator(): array;
    /** Probe a same-site URL for TTFB, cache hit status, compression, HTTP/3 hint, and Cache-Control. */
    public function probe_ttfb_and_cache(string $url): array;
    /** Verify that WooCommerce Cart, Checkout, and My Account pages are not served from page cache. */
    public function audit_woocommerce_cache_exclusions(): array;
    /** Public entry point for site-wide page cache purge (e.g. site-wide performance tweak changes). */
    public static function purge_site_cache(): void;
}
```

---

## `includes/performance/class-perf-lcp-media-engine.php` [SKELETON]

```php
namespace WP_SEO_MCP\Performance;
/** Read-only, shared-hosting-safe auditor for LCP/CLS HTML signals, */
class Perf_LCP_Media_Engine {
    /** Audit candidate LCP hero images, CLS missing dimensions, and inline CSS background-image risks. */
    public function audit_page_lcp_cls(string $url, int $post_id = 0, ?string $prefetched_html = null): array;
    /** Attribute <script> and <link rel="stylesheet"> assets to plugins, themes, WP core, or third parties. */
    public function audit_page_assets(string $url, int $post_id = 0, ?string $prefetched_html = null): array;
    /** Audit Persian/RTL font loading risks: Google Fonts, legacy formats, missing font-display: swap, competing families. */
    public function audit_persian_fonts(string $url, int $post_id = 0, ?string $prefetched_html = null): array;
    /** Audit oversized image attachments (>= $min_kb or width > 2560px). */
    public function audit_oversized_media(int $min_kb = 300, int $limit = 30): array;
    /** Read-only audit of potentially unused image attachments across WordPress, */
    public function audit_unused_media(int $limit = 20, int $page = 1, float $time_budget_sec = 8.0): array;
}
```

---

## `includes/performance/class-perf-runtime-tweaks.php` [SKELETON]

```php
namespace WP_SEO_MCP\Performance;
/** Opt-in, kill-switch-guarded frontend performance runtime tweaks & Speculation Rules. */
class Perf_Runtime_Tweaks {
    public const OPTION_KEY = 'wp_seo_mcp_perf_tweaks';
    public const PROTECTED_ASSET_HANDLES = [ 'jquery', 'jquery-core', 'jquery-migrate', 'wp-embed', 'elementor-frontend', 'elementor-common', 'elementor-pro-fron...;
    public static function get_default_tweaks(): array;
    public static function get_tweaks(): array;
    public static function is_safe_mode_active(): bool;
    public static function activate_kill_switch(): array;
    public static function deactivate_kill_switch(): array;
    /** Sanitize partial or full tweaks payload merged onto $base. */
    public static function sanitize_tweaks(array $raw, ?array $base = null): array;
    public function register(): void;
    /** Prioritize the first large non-thumbnail attachment image on singular frontend pages. */
    public function filter_lcp_image_attributes(array $attr, $attachment = null, $size = ''): array;
    public function render_lcp_image_preload(): void;
    public function filter_font_display_swap(): string;
    public function apply_conditional_dequeues(): void;
    public function apply_disable_emojis(): void;
    public function apply_disable_oembed_discovery(): void;
    public function apply_disable_dashicons_guests(): void;
    public function apply_wc_disable_cart_fragments(): void;
    public function render_speculation_rules(): void;
    /** Build Speculation Rules API JSON payload with strict WooCommerce/admin/AJAX exclusions. */
    public static function build_speculation_rules_payload(array $tweaks): array;
    /** Check for overlapping cache-plugin features before applying runtime tweaks. */
    public static function check_preflight_conflicts(array $proposed_tweaks): array;
}
```

---

## `includes/performance/class-perf-server-auditor.php` [SKELETON]

```php
namespace WP_SEO_MCP\Performance;
/** Read-only, shared-hosting-safe auditor for PHP/OPcache/Object-Cache environment, */
class Perf_Server_Auditor {
    public const AUTOLOAD_WARNING_BYTES = 512000;
    public const AUTOLOAD_CRITICAL_BYTES = 1048576;
    /** Audit PHP runtime, memory limits, extensions, OPcache, and persistent object cache. */
    public function audit_environment(): array;
    /** Audit wp_options autoloaded payload, database bloat counters, and largest tables. */
    public function audit_database_health(int $top_limit = 20): array;
    /** Audit WP-Cron schedule/lock health and Action Scheduler queues (when installed). */
    public function audit_cron_and_queues(): array;
    /** Heuristic owner attribution for wp_options autoloaded keys. */
    public static function attribute_option_owner(string $option_name): string;
}
```

---

## `includes/performance/class-perf-watchdog-correlator.php` [SKELETON]

```php
namespace WP_SEO_MCP\Performance;
/** Post-Incident "What Changed?" Timeline Correlator and Dual SEO + Performance Watchdog. */
class Perf_Watchdog_Correlator {
    public function __construct(Audit_Logger $logger, ?Snapshot_Store $snapshots = null, ?GSC_Store $gsc_store = null, ?Webhook_Dispatcher $webhooks = null);
    /** Build a chronological "What Changed?" timeline fusing mutations, snapshots, and env drift. */
    public function correlate_changes(array $args = []): array;
    /** Run dual SEO + Performance watchdog comparing latest vs previous snapshots. */
    public function run_dual_watchdog(array $args = []): array;
}
```
