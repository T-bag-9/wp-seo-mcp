# WP SEO MCP - Integrations, Engines & Helpers

> Auto-generated on 2026-12-11 16:50:29 UTC (23 files).

## `includes/helpers/class-elementor-dom-helper.php` [SKELETON]

```php
namespace WP_SEO_MCP\Helpers;
class Elementor_DOM_Helper {
    public const ALLOWED_TAGS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' ];
    public static function is_elementor_post(int $post_id): bool;
    /** بارگذاری درخت _elementor_data به‌صورت Lossless (stdClass برای حفظ آبجکت‌های خالی {}). */
    public static function load_lossless(int $post_id);
    /** ذخیره Lossless درخت _elementor_data همراه با پاکسازی کش صفحه المنتور. */
    public static function save_lossless(int $post_id, array $elements, string $raw_data = '');
    /** پاکسازی کش CSS و المنتور صفحه پس از ویرایش. */
    public static function clear_page_cache(int $post_id): void;
    /** خواندن وضعیت زنده یک ویجت کلاسیک در _elementor_data. */
    public static function read_widget_state(int $post_id, string $widget_id, string $preferred_field = ''): ?array;
    /** به‌روزرسانی ایمن متن و تگ عنوان یک ویجت کلاسیک المنتور همراه با پاکسازی کش ... */
    public static function update_widget_text(int $post_id, array $payload): bool;
    /** به‌روزرسانی ایمن لینک یک ویجت کلاسیک المنتور همراه با پاکسازی کش صفحه. */
    public static function update_widget_link(int $post_id, array $payload): bool;
    public static function has_dynamic_tag(object $settings, string $key): bool;
    public static function resolve_text_key(string $widget_type, string $requested_field): string;
}
```

---

## `includes/helpers/class-main-content-extractor.php` [SKELETON]

```php
namespace WP_SEO_MCP\Helpers;
class Main_Content_Extractor {
    /** استخراج ساختاریافته محتوای اصلی یا کل صفحه با حذف نویز هدر/منو/فوتر. */
    public static function extract(string $html, string $scope = 'main', int $max_links = 25, int $max_images = 15): array;
    public static function count_words(string $text): int;
    /** تبدیل HTML به Markdown تمیز (بدون نویز هدر/منو/فوتر) با سقف امن بایت و سازگار با UTF-8 ... */
    public static function to_markdown(string $html, string $scope = 'main', int $max_bytes = 65536): string;
    /** ممیزی مبتنی بر شواهد شفافیت محتوا و آمادگی استناد AI (Advisory Citation-Readiness Auditor): */
    public static function analyze_citation_readiness(string $html, array $json_ld_types = [], string $scope = 'main', array $context = []): array;
}
```

---

## `includes/helpers/class-path-normalizer.php` [SKELETON]

```php
namespace WP_SEO_MCP\Helpers;
class Path_Normalizer {
    /** یکسان‌سازی حروف عربی/فارسی (ي/ك/ة)، حذف اعراب و کوچک‌سازی حروف لاتین. */
    public static function normalize_persian_and_latin(string $text): string;
    /** برش ایمن UTF-8 با fallback بدون ext-mbstring (جلوگیری از برش وسط کاراکتر چندبایتی فارسی). */
    public static function utf8_substr(string $str, int $max): string;
    /** نرمال‌سازی یکتا برای مسیر URL (پشتیبانی از اسلاگ‌های فارسی کدشده و حذف اسلش ... */
    public static function normalize_path(string $url): string;
    /** نرمال‌سازی کامل host + path برای مقایسه دو URL (کنونیکال، سایت‌مپ، GSC). */
    public static function normalize_url(string $url): string;
    /** بررسی اینکه URL یا مسیر نسبی متعلق به همین سایت است (مسدودسازی لینک خارجی). */
    public static function is_same_site_internal_url(string $raw_url): bool;
    /** تخمین عرض پیکسلی واقعی متن در SERP گوگل با وزن‌دهی جداگانه حروف فارسی/عربی و �... */
    public static function estimate_serp_pixel_width(string $text, int $font_size = 18): int;
}
```

---

## `includes/integrations/class-ai-bot-telemetry.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class AI_Bot_Telemetry {
    public function register(): void;
    /** پیش‌فیلتر ۱۰۰٪ در حافظه روی User-Agent و Referer پیش از هر کوئری دیتابیس. */
    public static function classify_request(string $user_agent, string $referer = ''): ?array;
    public function maybe_record_current_request(): void;
    /** ثبت تجمیعی روزانه در جدول {prefix}seo_mcp_bot_hits (قابل تست مستقیم در CLI). */
    public function record_hit(int $post_id, string $user_agent, string $referer = '', ?string $date = null): bool;
    /** گزارش خلاصه تله‌متری ربات‌ها و ارجاعات AI در بازه زمانی مشخص (تجمیع مستقیم �... */
    public function get_summary(int $days = 30, int $limit = 20): array;
    /** پاکسازی رکوردهای قدیمی‌تر از بازه نگهداری. */
    public function purge_old_hits(int $retention_days = 90): int;
}
```

---

## `includes/integrations/class-ai-crawler-governance.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
/** حکمرانی سیاست‌های دسترسی خزنده‌های هوش مصنوعی (AI Crawler Governance): */
class AI_Crawler_Governance {
    public const OPTION_KEY = 'wp_seo_mcp_crawler_policy';
    public const MARKER_BEGIN = '# BEGIN WP SEO MCP AI CRAWLER POLICY';
    public const MARKER_END = '# END WP SEO MCP AI CRAWLER POLICY';
    public const ALLOWED_CATEGORIES = [ 'training', 'ai_search', 'user_fetch' ];
    public const ALLOWED_ACTIONS = [ 'allow', 'disallow', 'default' ];
    public const ALLOWED_PROFILES = [ 'allow_search_block_training', 'allow_all', 'block_all', 'block_training_only', 'custom', ];
    public function register(): void;
    public static function get_bot_catalog(): array;
    /** تشخیص دسته یک ربات بر اساس نام آن (سازگار با AI_Bot_Telemetry). */
    public static function get_bot_category(string $bot_name): string;
    /** دریافت سیاست ذخیره‌شده فعلی با ساختار استاندارد. */
    public static function get_policy(): array;
    public static function empty_policy(): array;
    /** ذخیره یا پاکسازی سیاست در wp_options (غیر-autoload جهت بهینگی). */
    public static function save_policy(array $policy): bool;
    /** اعتبارسنجی و نرمال‌سازی ساختار سیاست (ضد تزریق CRLF در robots.txt). */
    public static function sanitize_policy(array $raw);
    /** نگاشت پروفایل‌های آماده به سیاست‌های ۳ لایه. */
    public static function resolve_profile_categories(string $profile): array;
    /** محاسبه نگاشت نهایی دسترسی مورد انتظار برای هر ربات در سیاست. */
    public static function resolve_expected_bot_rules(array $policy): array;
    /** تولید بلوک استاندارد RFC 9309 برای تزریق در robots.txt مجازی وردپرس. */
    public static function render_robots_block(array $policy): string;
    /** فیلتر WordPress robots_txt (اولویت ۹۹۹): */
    public function filter_robots_txt(string $output, $public): string;
    public static function has_physical_robots_txt(): bool;
    /** مقایسه سیاست ذخیره‌شده با وضعیت ارزیابی‌شده خزنده‌ها در robots.txt زنده برای �... */
    public static function detect_policy_conflicts(array $evaluated_bots, ?array $policy = null): array;
}
```

---

## `includes/integrations/class-bulk-job-runner.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Bulk_Job_Runner {
    public const MAX_ITEMS_PER_JOB = 50;
    public const LOCK_TTL_SECONDS = 120;
    public const JOB_BULK_META = 'bulk_meta';
    public const JOB_BULK_MEDIA_ALT = 'bulk_media_alt';
    public const JOB_BULK_ALT_SYNC = 'bulk_alt_sync';
    public const JOB_BULK_REDIRECTS = 'bulk_redirects';
    public const JOB_BULK_INTERNAL_LINKS = 'bulk_internal_links';
    public const JOB_BULK_WOO_PRODUCTS = 'bulk_woo_products';
    public const ALLOWED_JOB_TYPES = [ self::JOB_BULK_META, self::JOB_BULK_MEDIA_ALT, self::JOB_BULK_ALT_SYNC, self::JOB_BULK_REDIRECTS, self::JOB_BULK_INTERNAL_...;
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_STEPPING = 'stepping';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter, Audit_Logger $logger, ?Auth $auth = null, ?Redirect_Adapter_Interface $redirect_adapter = null, ?Content_Indexer $indexer = null, ?Internal_Link_Engine $link_engine = null);
    public function get_table_name(): string;
    public static function get_required_scope_for_job(string $job_type): string;
    /** ایجاد یک Job گروهی جدید (با پشتیبانی از dry_run و idempotency_key). */
    public function create_job(string $job_type, array $items, bool $dry_run = false, string $idempotency_key = '');
    /** اجرای مرحله‌ای (Time-Budgeted Step) با ایزوله‌سازی خطاها برای هاست اشتراکی. */
    public function run_step(string $batch_id, int $step_size = 5, float $time_budget_sec = 8.0);
    public function get_status(string $batch_id, bool $include_results = true);
    public function list_jobs(int $limit = 20, string $status = ''): array;
    public function transition_job_status(string $batch_id, string $target_status);
    /** پاکسازی خودکار Jobهای نهایی‌شده (completed / cancelled) قدیمی‌تر از بازه نگهداری. */
    public function prune_old_jobs(int $retention_days = 30): int;
}
```

---

## `includes/integrations/class-client-approval-portal.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Client_Approval_Portal {
    public const REST_NAMESPACE = 'seo-mcp/v1';
    public const ROUTE = '/approval-portal';
    public const TOKENS_OPTION_KEY = 'wp_seo_mcp_approval_tokens';
    public const RATE_LIMIT_MAX = 15;
    public const RATE_LIMIT_WINDOW = 300;
    public const DEFAULT_TTL_HOURS = 72;
    public const MAX_TTL_HOURS = 168;
    public const STATUS_PENDING = 'pending';
    public const STATUS_CLAIMED = 'claimed';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const LOCK_KEY = '_wp_seo_mcp_lock_approval_tokens';
    public function __construct(Audit_Logger $logger);
    public function register_routes(): void;
    /** صدور لینک تایید بدون نیاز به ورود به wp-admin با امضای HMAC-SHA256 مقید به یک batch_id. */
    public function create_approval_link(string $batch_id, int $ttl_hours = self::DEFAULT_TTL_HOURS, string $client_label = '');
    /** اعتبارسنجی امضای HMAC، تاریخ انقضا، یک‌بارمصرفی و قید batch_id. */
    public function verify_token(string $token);
    /** نمایش پیش‌نمایش تغییرات صف برای کارفرما (HTML یا JSON). */
    public function handle_get(WP_REST_Request $request): WP_REST_Response;
    /** اعمال تصمیم کارفرما (approve یا reject) با ماشین حالت اتمیک pending -> claimed -> completed / failed. */
    public function handle_post(WP_REST_Request $request): WP_REST_Response;
}
```

---

## `includes/integrations/class-content-decay-engine.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Content_Decay_Engine {
    public const ATTRIBUTION_NOTE = 'Observed correlation relative to site-wide baseline over the same date window; does not prove sole causation due to external...;
    public function __construct(GSC_Client $client, Audit_Logger $logger, ?GSC_Store $store = null, ?Guard $guard = null, ?SEO_Adapter_Interface $adapter = null, ?Content_Indexer $indexer = null);
    /** تحلیل افت عملکرد در سطح کلمه کلیدی (یا جفت صفحه-کلیدواژه) با بازه تاریخی قاب�... */
    public function analyze_keyword_decay(array $args);
    /** تولید Content Refresh Brief ساختاریافته با تفکیک دقیق داده‌های تاییدشده GSC از فرضیه�... */
    public function generate_refresh_brief(int $post_id, array $args = []);
    public function resolve_comparison_ranges(array $args);
    /** خواندن متریک‌های بازه زمانی؛ ابتدا از جدول محلی GSC_Store و در صورت نبود داده ا�... */
    public function fetch_period_metrics(string $dimension_type, string $start_date, string $end_date, int $post_id = 0, string $page_url = '', int $limit = 500);
    /** نگهبان خودکار افت رتبه پس از تغییر (Post-Change Impact Watchdog): */
    public function run_impact_watchdog(array $args = []): array;
    /** مقایسه تغییر عملکرد صفحه با خط پایه کل سایت (Site Baseline) در همان بازه زمانی */
    public function compute_site_baseline_comparison(string $before_start, string $before_end, string $after_start, string $after_end, array $page_before, array $page_after, bool $use_request_cache = false): array;
    /** محاسبه خالص و بدون وابستگی شاخص‌های نسبی صفحه در برابر خط پایه کل سایت (مشت�... */
    public static function evaluate_site_baseline_metrics(array $page_before, array $page_after, array $site_before, array $site_after): array;
    public static function unavailable_site_baseline(): array;
    /** موتور کشف ناهنجاری سئو (SEO Anomaly Detection): */
    public function detect_seo_anomalies(array $args = []);
    /** تحلیل روند رشد و افت دیده‌شدن در جست‌وجوی مولد (AI Visibility Trends — scope=generativeAi). */
    public function analyze_ai_visibility_trends(array $args = []);
}
```

---

## `includes/integrations/class-content-indexer.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Content_Indexer {
    public const REDIRECT_LOOP_HOPS = 255;
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter, ?Redirect_Adapter_Interface $redirect_adapter = null);
    public function set_redirect_adapter(?Redirect_Adapter_Interface $redirect_adapter): void;
    public function get_guard(): Guard;
    public function get_adapter(): SEO_Adapter_Interface;
    public function get_table_name(): string;
    public function register_hooks(): void;
    /** به‌روزرسانی افزایشی و بدون ریسک هنگام ذخیره نوشته در وردپرس. */
    public function on_save_post(int $post_id, $post = null): void;
    public function on_delete_post(int $post_id): void;
    /** ایندکس کردن یک نوشته/برگه (پشتیبانی کامل از Classic، Gutenberg و Elementor Classic/Atomic). */
    public function index_post(WP_Post $post, bool $force = false): array;
    /** ایندکس دسته‌ای با Cursor و بودجه زمانی مناسب هاست اشتراکی. */
    public function index_batch(int $cursor = 1, int $batch_size = 20, bool $force = false, float $time_budget_sec = 8.0): array;
    public function get_index_status(): array;
    public function get_row(int $post_id): ?array;
    public function get_all_indexed_rows(int $limit = 300): array;
    public function count_inbound_links(int $target_post_id, string $target_path = ''): int;
    public function delete_post_index(int $post_id): void;
    /** خزنده هیبریدی دیتابیس و محاسبه گراف معماری سایت (BFS click_depth، زنجیره ریدایرکت�... */
    public function rebuild_architecture_graph(array $options = []): array;
    /** دریافت سریع متادیتای معماری یک صفحه از ایندکس (برای Preflight و Diagnose). */
    public function get_post_architecture(int $post_id): ?array;
    /** نرمال‌سازی فارسی/انگلیسی و محاسبه فراوانی توکن‌های کلیدی برای امتیازدهی B... */
    public static function tokenize_frequencies(string $text, int $max_tokens = self::MAX_TOKENS_PER_POST): array;
    public static function normalize_persian_and_latin(string $text): string;
    public static function normalize_path(string $url): string;
}
```

---

## `includes/integrations/class-elementor-v2-service.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Elementor_V2_Service {
    public const ATOMIC_TEXT_WIDGETS = [ 'e-heading', 'e-paragraph', 'e-button' ];
    public const ATOMIC_ALL_WIDGETS = [ 'e-heading', 'e-paragraph', 'e-button', 'e-image' ];
    public const ALLOWED_TAGS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' ];
    /** استخراج وضعیت یک ویجت اتمیک V4 برای خواندن، Snapshot Hash و چک تعارض Rollback. */
    public static function read_atomic_widget_state(int $post_id, string $widget_id): ?array;
    /** بررسی ساختار یک نود اتمیک V4 (برای list_widgets و اعتبارسنجی قبل از نوشتن). */
    public static function inspect_atomic_node(string $widget_id, string $type, object $settings): array;
    /** اعمال ایمن و Lossless تغییر متن، تگ یا لینک روی ویجت اتمیک V4. */
    public static function apply_atomic_widget_update(int $post_id, array $payload);
    /** بررسی اختلاف alt تصاویر داخل _elementor_data با کتابخانه رسانه (_wp_attachment_image_alt). */
    public static function inspect_image_alts(int $post_id): ?array;
    /** دریافت نقشه زنده widget_id => current_alt برای بررسی Stale Snapshot و Rollback Conflict. */
    public static function get_image_alt_map(int $post_id): ?array;
    /** اعمال همگام‌سازی alt روی _elementor_data (و پاکسازی _elementor_element_cache برای رندر فوری). */
    public static function apply_alt_sync(int $post_id, array $items): bool;
    /** ممیزی فقط‌خواندنی تمپلیت‌های elementor_library و محاسبه دامنه اثر (Blast Radius). */
    public static function audit_templates_blast_radius(array $allowed_post_types, int $template_id = 0, int $limit = 30): array;
    public static function clear_page_cache(int $post_id): void;
    public static function resolve_atomic_type(object $node): string;
    public static function sanitize_link_url(string $raw_url);
}
```

---

## `includes/integrations/class-entity-integrity-engine.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
/** موتور یکپارچگی موجودیت، NAP و تازگی محتوا (Entity Integrity & Content Freshness Engine): */
class Entity_Integrity_Engine {
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter);
    /** ممیزی یکپارچگی برند، اطلاعات تماس (NAP)، نویسندگان (Person/Author) و اسکیماهای تکرا�... */
    public function audit_entity_integrity(array $options = []): array;
    /** ممیزی تازگی محتوا (Content Freshness Intelligence): */
    public function audit_content_freshness(array $options = []): array;
    /** استخراج و نرمال‌سازی شماره‌های تلفن (فارسی/لاتین، موبایل و ثابت ایران، و ف... */
    public function extract_phones_from_text(string $text): array;
}
```

---

## `includes/integrations/class-gsc-client.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class GSC_Client {
    public const INSPECTION_CACHE_TTL = 86400;
    public const INSPECTION_DAILY_LIMIT = 2000;
    public const INSPECTION_SAFE_CAP = 1800;
    public const INSPECTION_QUOTA_OPTION = 'wp_seo_mcp_gsc_inspection_quota';
    public const SCOPE_WEB = 'web';
    public const SCOPE_GENERATIVE_AI = 'generativeAi';
    public const ALLOWED_SEARCH_SCOPES = [ self::SCOPE_WEB, self::SCOPE_GENERATIVE_AI ];
    public static function normalize_search_scope(string $scope): string;
    public function is_configured(): bool;
    public function query_search_analytics(array $body, bool $use_cache = true);
    /** دریافت داده‌های جست‌وجوی مولد (Generative AI: AI Overviews / AI Mode / Discover AI) از GSC API. */
    public function query_ai_search_analytics(array $body, bool $use_cache = true);
    /** دریافت وضعیت سهمیه روزانه Google URL Inspection API (بازنشانی خودکار بر اساس تاریخ UTC). */
    public function get_inspection_quota_status(?string $utc_date = null): array;
    /** بررسی وضعیت واقعی ایندکس و کنونیکال یک URL از طریق Google URL Inspection API v1 */
    public function inspect_url(string $inspection_url, bool $force_refresh = false, string $language_code = '', ?string $utc_date = null);
    /** بررسی دسته‌ای و زمان‌بندی‌شده مجموعه‌ای از URLها با حفظ سقف سهمیه و بودجه �... */
    public function inspect_urls_batch(array $urls, bool $force_refresh = false, int $max_batch = 10, float $time_budget_sec = 8.0, ?string $utc_date = null): array;
    /** پارس استاندارد و شفاف پاسخ Google URL Inspection API v1 همراه با مقایسه googleCanonical و userCanonical. */
    public static function parse_inspection_response(array $data, string $inspection_url, string $site_url = ''): array;
}
```

---

## `includes/integrations/class-gsc-store.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class GSC_Store {
    public const CONFIG_OPTION_KEY = 'wp_seo_mcp_gsc_config';
    public const ALLOWED_DIMENSIONS = [ 'page', 'query', 'page_query' ];
    public const ALLOWED_SEARCH_SCOPES = [ GSC_Client::SCOPE_WEB, GSC_Client::SCOPE_GENERATIVE_AI ];
    public const ALLOWED_TOKEN_URIS = [ 'https://oauth2.googleapis.com/token', 'https://www.googleapis.com/oauth2/v4/token', 'https://accounts.google.com/o/oauth...;
    public static function is_allowed_token_uri(string $uri): bool;
    public static function get_access_token_transient_key(string $client_email, string $token_uri = 'https://oauth2.googleapis.com/token'): string;
    public function get_table_name(): string;
    /** بررسی منبع فعال احراز هویت GSC (اولویت: wp-config.php سپس تنظیم رمزنگاری‌شده پیشخو�... */
    public static function get_connection_status(): array;
    /** اعتبارسنجی و ذخیره رمزنگاری‌شده Service Account JSON در wp_options (autoload=false). */
    public static function save_credentials(string $site_url, string $service_account_json);
    public static function delete_credentials(): void;
    /** بارگذاری و رمزگشایی اعتبارنامه‌های GSC (هرگز در خروجی MCP یا HTML بازگردانده نش�... */
    public static function load_credentials(): ?array;
    /** همگام‌سازی صفحه‌بندی‌شده داده‌های GSC به جدول محلی {prefix}seo_mcp_gsc_metrics. */
    public function sync_date_range(GSC_Client $client, string $start_date, string $end_date, string $dimension_type = 'page_query', int $row_limit = 500, int $start_row = 0, string $search_scope = GSC_Client::SCOPE_WEB);
    /** خواندن داده‌های تجمیع‌شده مستقیم در SQL با GROUP BY (بدون سقف 5000 ردیف خام). */
    public function query_metrics(array $filters = []): array;
    /** استخراج سری زمانی روزانه تجمیع‌شده (برای موتور کشف ناهنجاری SEO Anomaly Detection و �... */
    public function query_daily_totals(string $start_date, string $end_date, string $dimension_type = 'page', string $search_scope = GSC_Client::SCOPE_WEB, int $post_id = 0): array;
    /** آمار جدول تاریخچه محلی GSC با یک کوئری تجمیعی سبک SQL (بدون واکشی ردیف‌ها به حا... */
    public function get_sync_status(): array;
    public function prune_old_metrics(int $retention_days = 180): int;
    public static function sanitize_gsc_property(string $raw);
}
```

---

## `includes/integrations/class-gutenberg-service.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Gutenberg_Service {
    public const EDITABLE_BLOCKS = [ 'core/heading', 'core/paragraph', 'core/button', 'core/image', ];
    /** استخراج لیست ساختاریافته بلوک‌های متنی، دکمه، تصویر و بلوک‌های قفل‌شده ی... */
    public static function list_blocks(int $post_id);
    /** خواندن وضعیت زنده یک بلوک مشخص با مسیر ساختاری (مثلاً "0" یا "2.1"). */
    public static function read_block_state(int $post_id, string $block_path): ?array;
    /** اعمال ایمن و Lossless تغییر روی یک بلوک گوتنبرگ و ذخیره با serialize_blocks(). */
    public static function apply_block_update(int $post_id, array $payload);
    /** بررسی اختلاف alt تصاویر core/image با کتابخانه رسانه (_wp_attachment_image_alt). */
    public static function inspect_image_alts(int $post_id);
    /** نگاشت فعلی [block_path => alt] برای محاسبه Snapshot Hash و تشخیص تعارض Rollback. */
    public static function get_image_alt_map(int $post_id): array;
    /** اعمال گروهی همگام‌سازی alt روی بلوک‌های core/image. */
    public static function apply_alt_sync(int $post_id, array $items);
}
```

---

## `includes/integrations/class-incident-triage-engine.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
/** موتور ارکستراسیون واکنش به حادثه سئو (SEO Incident Response Triage): */
class Incident_Triage_Engine {
    public const STATE_HEALTHY = 'healthy';
    public const STATE_WARNING = 'warning';
    public const STATE_RECOVERY = 'recovery';
    public const STATE_CRITICAL = 'critical';
    public const DEFAULT_TIME_BUDGET_SEC = 8.0;
    public function __construct(Content_Decay_Engine $decay_engine, Audit_Logger $logger, ?Guard $guard = null, ?SEO_Adapter_Interface $adapter = null, ?GSC_Store $store = null, ?Content_Indexer $indexer = null, ?Tool_Rendered_Content $rendered_auditor = null);
    /** اجرای کامل تریاژ حادثه سئو برای کل سایت یا یک صفحه مشخص. */
    public function triage(array $args = []);
}
```

---

## `includes/integrations/class-indexnow-client.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class IndexNow_Client {
    public const ENDPOINT_URL = 'https://api.indexnow.org/indexnow';
    public const LAST_STATUS_OPT = 'wp_seo_mcp_indexnow_last_status';
    public const RATE_LIMIT_KEY = 'wp_seo_mcp_indexnow_rl';
    public const MAX_PINGS_WINDOW = 10;
    public const WINDOW_SECONDS = 300;
    public const MAX_URLS_PER_PING = 100;
    public function __construct(?SEO_Adapter_Interface $adapter = null);
    /** ثبت هوک سبک برای پینگ خودکار IndexNow فقط در صورت فعال بودن Opt-in. */
    public function register(): void;
    /** تولید کلید استاندارد IndexNow (۳۲ کاراکتر هگزادسیمال). */
    public static function generate_key(): string;
    /** اعتبارسنجی فرمت کلید IndexNow (۸ تا ۱۲۸ کاراکتر الفبای لاتین/عدد/خط تیره). */
    public static function sanitize_key_value(string $raw): string;
    /** دریافت کلید فعال از تنظیمات (در صورت فعال بودن و خالی بودن، کلید جدید می‌سا�... */
    public static function get_active_key(bool $auto_generate = false): string;
    public function is_enabled(): bool;
    /** هوک پس از اعمال تک‌تغییر از طریق Audit_Logger / Mutation_Bus. */
    public function on_mutation_applied(int $post_id, string $field_key, int $log_id): void;
    /** هوک پس از اعمال دسته‌ای یک گام در Bulk_Job_Runner. */
    public function on_bulk_step_applied(array $post_ids, string $batch_id): void;
    /** ارسال URLهای منتشرشده و قابل‌ایندکس برای فهرستی از post_idها. */
    public function notify_post_ids(array $post_ids, string $source = 'manual'): array;
    /** ارسال کنترل‌شده فهرست URLها به API رسمی IndexNow با کنترل نرخ (Rate Limit). */
    public function submit_urls(array $urls, string $source = 'manual'): array;
    public static function get_last_status(): array;
}
```

---

## `includes/integrations/class-internal-link-engine.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Internal_Link_Engine {
    public const MAX_NEW_LINKS_PER_POST = 3;
    public const DEFAULT_TIME_BUDGET_SEC = 8.0;
    public function __construct(Content_Indexer $indexer);
    /** پیشنهاد لینک‌های داخلی هوشمند با امتیازدهی ترکیبی BM25 + تاکسونومی + نیاز ورو... */
    public function suggest_opportunities(int $post_id = 0, string $direction = 'inbound', int $limit = 10, float $min_score = 0.15, float $time_budget_sec = self::DEFAULT_TIME_BUDGET_SEC);
    /** ممیزی سلامت انکرتکست‌ها (شناسایی انکرهای عمومی و انکرهای تکراری بیش‌ازحد ... */
    public function audit_anchors(int $limit = 30): array;
    /** پیش‌نمایش امن درج لینک در یک بافت متنی بدون تغییر هیچ کاراکتر اضافه. */
    public function preview_insertion(int $source_post_id, string $target_url, string $anchor_text, string $location_type = 'auto', string $location_id = '');
    public static function is_same_site_internal_url(string $url): bool;
    /** خواندن HTML فعلی یک ظرف متنی مشخص (برای Audit_Logger: Snapshot Hash و چک تعارض Rollback). */
    public static function read_container_html(int $post_id, string $location_type, string $location_id): ?string;
    /** نوشتن ایمن و Lossless HTML به‌روزرسانی‌شده در ظرف متنی هدف. */
    public static function write_container_html(int $post_id, string $location_type, string $location_id, string $html);
    /** اسکنر پشته‌ای Lossless برای درج لینک دقیقاً روی اولین رخداد عبارت در متن امن (خ�... */
    public static function insert_link_into_html(string $html, string $anchor_text, string $href): ?array;
}
```

---

## `includes/integrations/class-llms-runtime.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Llms_Runtime {
    public const OPTION_KEY = 'wp_seo_mcp_llms_txt';
    public const CACHE_TTL = 3600;
    public const MAX_LLMS_FULL_POSTS = 30;
    public const MAX_LLMS_FULL_BYTES = 262144;
    public const MAX_MARKDOWN_POST_BYTES = 65536;
    public const MAX_SCHEMAMAP_POSTS = 100;
    public function __construct(?SEO_Adapter_Interface $adapter = null);
    public function register(): void;
    /** تولید پاسخ مجازی برای /llms.txt، /llms-full.txt و /schemamap.xml (قابل تست مستقیم در CLI بدون exit). */
    public function get_virtual_response(string $request_path): ?array;
    /** تولید پاسخ Markdown تمیز برای یک نوشته/برگه منتشرشده با هدر Accept: text/markdown یا ?format=md. */
    public function get_markdown_post_response(WP_Post $post, string $accept_header = '', string $format_param = ''): ?array;
    public function maybe_serve_llms_txt(): void;
}
```

---

## `includes/integrations/class-preflight-analyzer.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Preflight_Analyzer {
    public function __construct(SEO_Adapter_Interface $adapter, Guard $guard, ?Content_Indexer $indexer = null, ?GSC_Store $gsc_store = null, ?Redirect_Adapter_Interface $redirect_adapter = null);
    /** یافتن نوشته/برگه منتشرشده متناظر با یک مسیر URL (سازگار با اسلاگ فارسی و محیط ... */
    public function resolve_published_post_by_path(string $raw_url): ?WP_Post;
    /** یافتن هر پست (حتی پیش‌نویس/خصوصی/زباله‌دان) متناظر با یک مسیر URL برای گارد ل... */
    public function resolve_any_post_by_path(string $raw_url): ?WP_Post;
    /** شبیه‌سازی تاثیر سئویی قبل از اعمال تغییر (Pre-Flight SEO Impact Dry-Run). */
    public function analyze_url_impact(int $post_id = 0, string $raw_url = '', string $proposed_change = 'generic'): array;
    /** بررسی هم‌نوع‌خواری (Cannibalization) پیش از انتشار محتوای جدید. */
    public function check_cannibalization_before_publish(string $title, string $focus_keyword = '', array $headings = [], int $exclude_post_id = 0, int $limit = 5): array;
}
```

---

## `includes/integrations/class-report-generator.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
function WP_SEO_MCP\get_settings;
class Report_Generator {
    public const BRANDING_OPTION_KEY = 'wp_seo_mcp_report_branding';
    public const ALLOWED_TYPES = [ 'executive_health', 'change_impact', 'internal_links', 'handover_pack' ];
    public const ALLOWED_FORMATS = [ 'json', 'html', 'csv' ];
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter, Audit_Logger $logger, ?Redirect_Adapter_Interface $redirect_adapter = null, ?Content_Indexer $indexer = null, ?Internal_Link_Engine $link_engine = null, ?GSC_Store $gsc_store = null);
    public static function get_default_branding(): array;
    public static function get_branding(): array;
    public static function save_branding(array $input): array;
    /** تولید گزارش ساختاریافته (json / html / csv). */
    public function generate(string $report_type, string $format = 'json', array $options = []);
    /** اسنپ‌شات فوق‌سبک سلامت سایت برای فدراسیون چندسایته آژانس (wp-seo://site/health-snapshot). */
    public function build_health_snapshot(int $days = 28): array;
    public static function neutralize_csv_formula(string $cell): string;
}
```

---

## `includes/integrations/class-schema-runtime.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
class Schema_Runtime {
    public const META_KEY = '_wp_seo_mcp_schema_overrides';
    public function __construct(string $provider = 'rankmath');
    public function register(): void;
    /** اعمال overrideهای اسکیما روی خروجی JSON-LD آرایه لیستی (Yoast و AIOSEO) در صفحات تکی. */
    public function filter_indexed_graph($graph, $context = null);
    /** Wrapper سازگار برای فراخوانی‌های قدیمی Yoast. */
    public function filter_yoast_graph($graph, $context = null);
    /** اعمال overrideهای اسکیما روی خروجی SEOPress (آرایه PHP، رشته‌های JSON خام یا تگ‌های <scr... */
    public function filter_seopress_jsons($data);
    /** خروجی JSON-LD در حالت بومی (فقط وقتی هیچ افزونه سئویی فعال نیست). */
    public function render_native_json_ld(): void;
    /** اعمال overrideهای اسکیما روی خروجی JSON-LD رنک مث در صفحات تکی. */
    public function filter_json_ld($data, $jsonld = null);
    public static function get_overrides(int $post_id): array;
    public static function save_overrides(int $post_id, array $overrides): bool;
}
```

---

## `includes/integrations/class-webhook-dispatcher.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
/** موتور وب‌هوک‌های امن و فدراسیون چندسایته (Agency Federation Webhook Dispatcher): */
class Webhook_Dispatcher {
    public const OPTION_KEY = 'wp_seo_mcp_webhooks';
    public const OUTBOX_OPTION_KEY = 'wp_seo_mcp_webhook_outbox';
    public const OUTBOX_LOCK_KEY = '_wp_seo_mcp_lock_webhook_outbox';
    public const CRON_HOOK = 'wp_seo_mcp_process_webhook_outbox';
    public const SITE_ID_OPTION_KEY = 'wp_seo_mcp_site_id';
    public const SECRET_VAULT_CONTEXT = 'webhook-v1';
    public const MAX_WEBHOOKS = 10;
    public const MAX_OUTBOX_ITEMS = 100;
    public const MAX_RETRY_ATTEMPTS = 3;
    public const MAX_CONSECUTIVE_FAILURES = 10;
    public const DEFAULT_TOLERANCE_SEC = 300;
    public const OUTBOX_STATUS_PENDING = 'pending';
    public const OUTBOX_STATUS_PROCESSING = 'processing';
    public const OUTBOX_STATUS_SENT = 'sent';
    public const OUTBOX_STATUS_FAILED = 'failed';
    public const ALLOWED_EVENTS = [ 'mutation.applied', 'mutation.staged', 'mutation.verification_mismatch', 'bulk.step_applied', 'anomaly.detected', 'health.sna...;
    /** شناسه یکتا و پایدار سایت برای فدراسیون چندسایته آژانس (بدون افشای داده حساس). */
    public static function get_site_id(): string;
    /** اتصال سبک به هوک‌های داخلی افزونه (فقط داخل boot_mcp_runtime، صفر سربار روی فرانت‌... */
    public function register_hooks(): void;
    /** بازنشانی وضعیت ثبت هوک‌ها و DNS Resolver سفارشی (فقط برای محیط تست CLI). */
    public static function reset_hooks_state(): void;
    /** تزریق DNS Resolver سفارشی برای تست قطعی IPv6/Fail-Closed بدون وابستگی به شبکه. */
    public static function set_dns_resolver(?callable $resolver): void;
    /** اعتبارسنجی امن URL مقصد وب‌هوک: اجبار HTTPS + بررسی A/AAAA (IPv6) + رفتار Fail-Closed. */
    public static function is_safe_webhook_url(string $url): bool;
    /** اعتبارسنجی عمومی ضد SSRF (قابل استفاده مشترک در Webhook_Dispatcher و Tool_Site_Health): */
    public static function is_safe_public_url(string $url, bool $https_only = true, ?string $same_site_host = null): bool;
    /** بررسی عمومی و غیرخصوصی بودن آدرس IP (پشتیبانی کامل از IPv4، IPv6 و IPv4-mapped IPv6). */
    public static function is_safe_public_ip(string $ip): bool;
    /** استخراج تمام IPهای A و AAAA برای یک دامنه (با پشتیبانی از Resolver تستی). */
    public static function resolve_host_ips(string $host): array;
    /** ثبت یک وب‌هوک جدید با تولید کلید امضای تصادفی و ذخیره رمزنگاری‌شده در Secret_V... */
    public function register_webhook(string $url, array $events = [], string $label = '', string $agency_id = '');
    /** فهرست وب‌هوک‌های ثبت‌شده بدون افشای کلید یا پاکت رمزنگاری‌شده. */
    public function list_webhooks(): array;
    public function delete_webhook(string $webhook_id): bool;
    /** خلاصه سبک وضعیت وب‌هوک‌ها برای wp-seo://site/health-snapshot. */
    public function get_summary(): array;
    /** آمار صف Outbox وب‌هوک‌ها. */
    public function get_outbox_stats(): array;
    /** ثبت ناهمگام رویداد در صف Outbox پایدار (wp_options) با کلید Idempotency و زمان‌بندی WP-Cron. */
    public function enqueue_event(string $event, array $data, string $idempotency_key = ''): array;
    /** پردازشگر صف Outbox (قابل اجرا توسط WP-Cron یا Cron خارجی با بودجه زمانی ۶ ثانیه‌ای و ... */
    public function process_outbox(int $batch_limit = 10, float $time_budget_sec = 6.0, ?int $now_override = null): array;
    /** ارسال تست امضاشده (webhook.test) برای بررسی اتصال و اعتبارسنجی HMAC در سمت Agency Hub. */
    public function send_test_ping(string $webhook_id);
    /** ارسال یک رویداد امضاشده با HMAC-SHA256 به تمام وب‌هوک‌های فعالِ مشترک (یا یک وب�... */
    public function dispatch_event(string $event, array $data, ?string $target_webhook_id = null, bool $bypass_subscription = false): array;
    /** تولید هدر امضای استاندارد HMAC-SHA256 روی "{timestamp}.{raw_body}". */
    public static function compute_signature(string $raw_body, string $timestamp, string $secret): string;
    /** اعتبارسنجی امضا و پنجره زمانی مقاوم در برابر Replay Attack (برای Agency Hub و تست‌های �... */
    public static function verify_signature(string $raw_body, string $timestamp, string $signature_header, string $secret, int $tolerance_sec = self::DEFAULT_TOLERANCE_SEC, ?int $now = null): bool;
}
```

---

## `includes/integrations/class-woocommerce-revenue-engine.php` [SKELETON]

```php
namespace WP_SEO_MCP\Integrations;
function WP_SEO_MCP\get_settings;
/** موتور اولویت‌بندی درآمدی بومی ووکامرس (Native WooCommerce Sales × GSC Intelligence): */
class WooCommerce_Revenue_Engine {
    public const METHODOLOGY_NOTE = 'Separates verified WooCommerce sales figures from estimated SEO opportunity upside. Estimated click/revenue upside uses posi...;
    public function __construct(Guard $guard, ?SEO_Adapter_Interface $adapter = null, ?GSC_Store $gsc_store = null);
    /** تحلیل و رتبه‌بندی فرصت‌های سئوی محصولات بر اساس ارزش تجاری واقعی ووکامرس �... */
    public function analyze_revenue_opportunities(array $args = []);
    /** معیار واقع‌بینانه CTR بر اساس بازه رتبه گوگل (صرفاً جهت برآورد اولویت تخمینی). */
    public static function benchmark_ctr_percent_for_position(float $position): float;
}
```
