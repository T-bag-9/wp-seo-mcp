# WP SEO MCP - SEO/Redirect Adapters & Mutation Handlers

> Auto-generated on 2026-12-18 20:16:03 UTC (21 files).

## `includes/adapters/class-aioseo-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class AIOSEO_Adapter implements SEO_Adapter_Interface {
    public function get_provider_name(): string;
    public function get_supported_fields(): array;
    public function get_capabilities(): array;
    public function get_meta(int $post_id): array;
    public function get_field(int $post_id, string $field): string;
    public function update_field(int $post_id, string $field, string $value): bool;
    public function get_robots(int $post_id): array;
    public function update_robots(int $post_id, array $directives): bool;
    public function get_social(int $post_id): array;
    public function update_social(int $post_id, array $payload): bool;
    public function get_term_seo(int $term_id, string $taxonomy): ?array;
    public function update_term_seo(int $term_id, string $taxonomy, array $payload): bool;
    public function get_sitemap_excluded_post_ids(): array;
    public function get_post_schemas(int $post_id): array;
    public function get_post_schema_keys(int $post_id): array;
    public function register_frontend_hooks(): void;
}
```

---

## `includes/adapters/class-native-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class Native_Adapter implements SEO_Adapter_Interface {
    public function get_provider_name(): string;
    public function get_supported_fields(): array;
    public function get_capabilities(): array;
    public function get_meta(int $post_id): array;
    public function get_field(int $post_id, string $field): string;
    public function update_field(int $post_id, string $field, string $value): bool;
    public function get_robots(int $post_id): array;
    public function update_robots(int $post_id, array $directives): bool;
    public function get_social(int $post_id): array;
    public function update_social(int $post_id, array $payload): bool;
    public function get_term_seo(int $term_id, string $taxonomy): ?array;
    public function update_term_seo(int $term_id, string $taxonomy, array $payload): bool;
    public function get_sitemap_excluded_post_ids(): array;
    public function get_post_schemas(int $post_id): array;
    public function get_post_schema_keys(int $post_id): array;
    public function register_frontend_hooks(): void;
    public function filter_canonical_url(string $canonical_url, $post = null): string;
    public function filter_document_title(string $title): string;
    public function filter_wp_robots(array $robots): array;
    public function render_head_tags(): void;
    /** تشخیص تمام افزونه‌های سئوی فعال به‌صورت هم‌زمان (بدون کوئری دیتابیس). */
    public static function get_detected_seo_plugins(): array;
    public static function detect_active_adapter(): SEO_Adapter_Interface;
}
```

---

## `includes/adapters/class-null-redirect-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class Null_Redirect_Adapter implements Redirect_Adapter_Interface {
    public function get_provider_name(): string;
    public function supports_404_logs(): bool;
    public function get_404_logs(int $limit): array;
    public function supports_redirects(): bool;
    public function get_active_redirects(int $limit = 200): array;
    public function redirect_exists(string $source_uri): bool;
    public function insert_redirect(array $payload);
    public function rollback_redirect(string $redirect_ref): bool;
    public static function detect_active_redirect_adapter(): Redirect_Adapter_Interface;
}
```

---

## `includes/adapters/class-rankmath-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class RankMath_Adapter implements SEO_Adapter_Interface {
    public function get_provider_name(): string;
    public function get_supported_fields(): array;
    public function get_capabilities(): array;
    public function get_meta(int $post_id): array;
    public function get_field(int $post_id, string $field): string;
    public function update_field(int $post_id, string $field, string $value): bool;
    public function get_robots(int $post_id): array;
    public function update_robots(int $post_id, array $directives): bool;
    public function get_social(int $post_id): array;
    public function update_social(int $post_id, array $payload): bool;
    public function get_term_seo(int $term_id, string $taxonomy): ?array;
    public function update_term_seo(int $term_id, string $taxonomy, array $payload): bool;
    public function get_sitemap_excluded_post_ids(): array;
    public function get_post_schemas(int $post_id): array;
    public function get_post_schema_keys(int $post_id): array;
    public function register_frontend_hooks(): void;
}
```

---

## `includes/adapters/class-rankmath-redirect-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class RankMath_Redirect_Adapter implements Redirect_Adapter_Interface {
    public function get_provider_name(): string;
    public function supports_404_logs(): bool;
    public function get_404_logs(int $limit): array;
    public function supports_redirects(): bool;
    public function get_active_redirects(int $limit = 200): array;
    /** پیش‌فیلتر SQL روی ستون sources سپس تطابق دقیق روی آرایه unserializeشده (بدون سقف ۲۰۰ ت... */
    public function redirect_exists(string $source_uri): bool;
    public function insert_redirect(array $payload);
    public function rollback_redirect(string $redirect_ref): bool;
}
```

---

## `includes/adapters/class-redirection-plugin-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class Redirection_Plugin_Adapter implements Redirect_Adapter_Interface {
    public function get_provider_name(): string;
    public function supports_404_logs(): bool;
    public function get_404_logs(int $limit): array;
    public function supports_redirects(): bool;
    public function get_active_redirects(int $limit = 200): array;
    /** بررسی مستقیم در دیتابیس بدون محدودیت ۲۰۰ ردیف اخیر. */
    public function redirect_exists(string $source_uri): bool;
    public function insert_redirect(array $payload);
    public function rollback_redirect(string $redirect_ref): bool;
}
```

---

## `includes/adapters/class-seopress-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class SEOPress_Adapter implements SEO_Adapter_Interface {
    public function get_provider_name(): string;
    public function get_supported_fields(): array;
    public function get_capabilities(): array;
    public function get_meta(int $post_id): array;
    public function get_field(int $post_id, string $field): string;
    public function update_field(int $post_id, string $field, string $value): bool;
    public function get_robots(int $post_id): array;
    public function update_robots(int $post_id, array $directives): bool;
    public function get_social(int $post_id): array;
    public function update_social(int $post_id, array $payload): bool;
    public function get_term_seo(int $term_id, string $taxonomy): ?array;
    public function update_term_seo(int $term_id, string $taxonomy, array $payload): bool;
    public function get_sitemap_excluded_post_ids(): array;
    public function get_post_schemas(int $post_id): array;
    public function get_post_schema_keys(int $post_id): array;
    public function register_frontend_hooks(): void;
}
```

---

## `includes/adapters/class-yoast-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class Yoast_Adapter implements SEO_Adapter_Interface {
    public function get_provider_name(): string;
    public function get_supported_fields(): array;
    public function get_capabilities(): array;
    public function get_meta(int $post_id): array;
    public function get_field(int $post_id, string $field): string;
    public function update_field(int $post_id, string $field, string $value): bool;
    public function get_robots(int $post_id): array;
    public function update_robots(int $post_id, array $directives): bool;
    public function get_social(int $post_id): array;
    public function update_social(int $post_id, array $payload): bool;
    public function get_term_seo(int $term_id, string $taxonomy): ?array;
    public function update_term_seo(int $term_id, string $taxonomy, array $payload): bool;
    public function get_sitemap_excluded_post_ids(): array;
    public function get_post_schemas(int $post_id): array;
    public function get_post_schema_keys(int $post_id): array;
    public function register_frontend_hooks(): void;
    /** همگام‌سازی Indexable پست در Yoast SEO v14+ از طریق سرویس‌های رسمی YoastSEO() (بدون نوشتن م�... */
    public function sync_post_indexable(int $post_id): bool;
    /** همگام‌سازی Indexable ترم تاکسونومی در Yoast SEO v14+ از طریق سرویس‌های رسمی YoastSEO(). */
    public function sync_term_indexable(int $term_id, string $taxonomy = ''): bool;
}
```

---

## `includes/adapters/class-yoast-redirect-adapter.php` [SKELETON]

```php
namespace WP_SEO_MCP\Adapters;
class Yoast_Redirect_Adapter implements Redirect_Adapter_Interface {
    public function get_provider_name(): string;
    public function supports_404_logs(): bool;
    public function get_404_logs(int $limit): array;
    public function supports_redirects(): bool;
    public function get_active_redirects(int $limit = 200): array;
    public function redirect_exists(string $source_uri): bool;
    public function insert_redirect(array $payload);
    public function rollback_redirect(string $redirect_ref): bool;
}
```

---

## `includes/mutations/class-classic-html-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Classic_HTML_Mutation_Handler implements Mutation_Handler_Interface {
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    /** راستی‌آزمایی پس‌ازنوشتن (Read-After-Write) روی گره‌های Classic HTML. */
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-controls-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Controls_Mutation_Handler implements Mutation_Handler_Interface {
    public function __construct(SEO_Adapter_Interface $adapter);
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    /** راستی‌آزمایی پس‌ازنوشتن (Read-After-Write) برای robots، social، featured_image و term:seo. */
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-custom-text-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Custom_Text_Mutation_Handler implements Mutation_Handler_Interface {
    public function __construct(?SEO_Adapter_Interface $adapter = null);
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-elementor-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Elementor_Mutation_Handler implements Mutation_Handler_Interface {
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    /** راستی‌آزمایی پس‌ازنوشتن (Read-After-Write): خوانش مجدد از _elementor_data و تطبیق دقیق با ... */
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-gutenberg-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Gutenberg_Mutation_Handler implements Mutation_Handler_Interface {
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
}
```

---

## `includes/mutations/class-link-redirect-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Link_Redirect_Mutation_Handler implements Mutation_Handler_Interface {
    public function __construct(Redirect_Adapter_Interface $redirect_adapter, SEO_Adapter_Interface $adapter, ?Auth $auth = null);
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    /** Read-after-write verification for internal_link:rewrite mutations. */
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-media-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
/** Mutation_Bus handler for media:resize rollback and read-after-write verification. */
class Media_Mutation_Handler implements Mutation_Handler_Interface {
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-meta-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Meta_Mutation_Handler implements Mutation_Handler_Interface {
    public function __construct(SEO_Adapter_Interface $adapter);
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    /** راستی‌آزمایی پس‌ازنوشتن (Read-After-Write): خوانش مجدد از دیتابیس/آداپتور و تطبیق ... */
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-performance-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
/** Mutation_Bus handler for reversible runtime performance tweaks (perf:tweak) */
class Performance_Mutation_Handler implements Mutation_Handler_Interface {
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    /** Read-after-write verification for perf:tweak and perf:kill_switch. */
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-post-core-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Post_Core_Mutation_Handler implements Mutation_Handler_Interface {
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-schema-site-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class Schema_Site_Mutation_Handler implements Mutation_Handler_Interface {
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    /** راستی‌آزمایی پس‌ازنوشتن برای site:llms_txt و schema:override. */
    public function verify_written_state(int $post_id, string $field_key, string $expected_new_value): array;
}
```

---

## `includes/mutations/class-woocommerce-mutation-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\Mutations;
class WooCommerce_Mutation_Handler implements Mutation_Handler_Interface {
    public const FIELD_IDENTIFIERS = 'woo:identifiers';
    public const FIELD_SHORT_DESCRIPTION = 'woo:short_description';
    public const FIELD_DESCRIPTION = 'woo:description';
    public const FIELD_GALLERY_ALTS = 'woo:gallery_alts';
    public const FIELD_ROBOTS = 'woo:robots';
    public function __construct(SEO_Adapter_Interface $adapter);
    public function supports(string $field_key): bool;
    public function required_capability(int $post_id, string $field_key): array;
    public function compute_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function apply(int $post_id, string $field_key, string $old_value, string $new_value);
    public function rollback(int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false);
    /** Return unique attachment IDs belonging to a product's featured image and gallery. */
    public static function get_product_image_ids(int $post_id): array;
    /** Check whether another non-trashed product already owns the given SKU. */
    public static function find_duplicate_sku_post_id(string $sku, int $exclude_post_id): int;
}
```
