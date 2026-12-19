# WP SEO MCP - MCP Protocol, OAuth & Security Layer

> Auto-generated on 2026-12-19 14:37:28 UTC (13 files).

## `includes/mcp/class-abilities-bridge.php` [SKELETON]

```php
namespace WP_SEO_MCP\MCP;
class Abilities_Bridge {
    public const CATEGORY_SLUG = 'wp-seo-mcp';
    public function __construct(Tool_Registry $registry);
    public function register(): void;
    public static function register_category_definition(): void;
    public function register_category(): void;
    public function register_abilities(): void;
}
```

---

## `includes/mcp/class-finding-formatter.php` [SKELETON]

```php
namespace WP_SEO_MCP\MCP;
class Finding_Formatter {
    /** ساخت خروجی استاندارد برای یافته‌های سئو. */
    public static function make(string $finding_id, string $issue, string $severity = 'medium', float $confidence = 0.8, array $affected_urls = [], array $evidence = [], array $recommended_action = [], bool $requires_approval = true): array;
}
```

---

## `includes/mcp/class-jsonrpc-handler.php` [SKELETON]

```php
namespace WP_SEO_MCP\MCP;
class JsonRpc_Handler {
    public function __construct(Tool_Registry $registry, ?Auth $auth = null, ?MCP_Resources $resources = null);
    /** Configure session context for the current request (hybrid Stateful + Stateless support). */
    public function set_session_context(string $session_id, ?array $session_state): void;
    public function get_active_session(): ?array;
    public function get_negotiated_capabilities_snapshot(): array;
    public static function get_supported_protocol_versions(): array;
    /** JSON-RPC protocol-level batching was removed in MCP 2025-06-18. */
    public static function is_batch_allowed_for_version(?string $protocol_version): bool;
    public function handle($payload, ?string $protocol_version = null): ?array;
}
```

---

## `includes/mcp/class-mcp-resources.php` [SKELETON]

```php
namespace WP_SEO_MCP\MCP;
function WP_SEO_MCP\get_settings;
class MCP_Resources {
    public function __construct(Guard $guard, SEO_Adapter_Interface $adapter, Audit_Logger $logger, ?Redirect_Adapter_Interface $redirect_adapter = null, ?Report_Generator $report_generator = null, ?BYOK_Provider_Manager $byok_manager = null);
    public function list_resources(): array;
    public function read_resource(string $uri);
    public function list_prompts(): array;
    public function get_prompt(string $name, array $arguments = []);
}
```

---

## `includes/mcp/class-rest-controller.php` [SKELETON]

```php
namespace WP_SEO_MCP\MCP;
class Rest_Controller {
    public function __construct(Auth $auth, JsonRpc_Handler $handler);
    public function register_routes(): void;
    public function filter_allowed_cors_headers(array $allow_headers): array;
    public function filter_rest_post_dispatch($result, $server, $request);
    public function handle_options(): WP_REST_Response;
    public function handle_post(WP_REST_Request $request): WP_REST_Response;
    public function handle_get(): WP_REST_Response;
    public function handle_delete(WP_REST_Request $request): WP_REST_Response;
}
```

---

## `includes/security/class-atomic-lock.php` [SKELETON]

```php
namespace WP_SEO_MCP\Security;
/** Shared owner-verified atomic lock backed strictly by MySQL {$wpdb->options}. */
class Atomic_Lock {
    public const LOCK_TTL_SECONDS = 10;
    /** Execute a callback under a shared per-post atomic lock (prevents lost updates across single, batch, staged, and rollback mutations). */
    public static function with_post_lock(int $post_id, callable $callback);
    /** Acquire an owner-identified atomic lock in {$wpdb->options}. */
    public static function acquire(string $lock_key, int $ttl_sec = self::LOCK_TTL_SECONDS, int $max_wait_ms = 1500): ?string;
    /** Atomically release a lock ONLY if the stored option_value still matches the caller's exact lock_value. */
    public static function release(string $lock_key, string $lock_value): bool;
    /** Verify that the caller still owns an unexpired lock in {$wpdb->options}. */
    public static function assert_held(string $lock_key, string $lock_value): bool;
    /** Execute a write callback inside a database transaction fenced by owner-verified lock check. */
    public static function commit_under_lock(string $lock_key, string $lock_value, callable $writer): bool;
    public static function flush_option_cache(string $option_key): void;
    public static function flush_transient_cache(string $transient_key): void;
}
```

---

## `includes/security/class-audit-logger.php` [SKELETON]

```php
namespace WP_SEO_MCP\Security;
class Audit_Logger {
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPLYING = 'applying';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_APPLY_MISMATCH = 'apply_mismatch';
    public const STATUS_REVERTING = 'reverting';
    public const STATUS_REVERTED = 'reverted';
    public const STATUS_REJECTED = 'rejected';
    public const LOCK_TTL_SECONDS = 120;
    public function __construct(SEO_Adapter_Interface $adapter, ?Auth $auth = null, ?Redirect_Adapter_Interface $redirect_adapter = null, ?Mutation_Bus $bus = null);
    public function get_mutation_bus(): Mutation_Bus;
    public function get_last_verification(): ?array;
    public function verify_mutation(int $post_id, string $field_key, string $expected_new_value, ?string $pre_apply_hash = null): array;
    public function execute_live_mutation(string $tool_name, int $post_id, string $field_key, string $old_value, string $new_value, array $meta = []);
    public function get_table_name(): string;
    public function record(string $tool_name, int $post_id, string $field_key, string $old_value, string $new_value, string $status = self::STATUS_APPLIED, array $meta = []): int;
    public function find_by_idempotency_key(string $key): ?array;
    public function get_log(int $log_id): ?array;
    public function get_logs(int $limit = 50, string $status = '', int $offset = 0): array;
    public function get_logs_for_post(int $post_id, int $limit = 20, string $status = self::STATUS_APPLIED): array;
    public function get_logs_by_batch(string $batch_id, string $status = ''): array;
    public function approve_batch(string $batch_id): array;
    public function reject_batch(string $batch_id): array;
    public function rollback_batch(string $batch_id, bool $force = false): array;
    public function apply_staged(int $log_id, bool $strict_verify = false);
    public function bulk_apply_staged(array $log_ids): array;
    public function bulk_reject_staged(array $log_ids): array;
    public function prune_old_logs(int $retention_days = 90): int;
    public function compute_live_snapshot_hash(int $post_id, string $field_key, string $new_value_raw = ''): string;
    public function is_log_stale(array $log): bool;
    public function reject_stale_pending(int $limit = 100): array;
    public function reject_staged(int $log_id);
    public function rollback(int $log_id, bool $force = false);
    public function insert_redirect(array $payload);
    public function insert_rank_math_redirect(array $payload);
    public function read_elementor_widget_state(int $post_id, string $widget_id, string $preferred_field = ''): ?array;
    public function update_elementor_widget_text(int $post_id, array $payload): bool;
    public function update_elementor_widget_link(int $post_id, array $payload): bool;
    public function read_robots_control(int $post_id): array;
    public function write_robots_control(int $post_id, array $directives): bool;
    public function read_social_control(int $post_id): array;
    public function write_social_control(int $post_id, array $payload): bool;
    public function read_featured_image_control(int $post_id): string;
    public function write_featured_image_control(int $post_id, string $attachment_id_str): bool;
    public function read_taxonomy_seo(int $term_id, string $taxonomy): ?array;
    public function write_taxonomy_seo(int $term_id, array $payload): bool;
}
```

---

## `includes/security/class-auth.php` [SKELETON]

```php
namespace WP_SEO_MCP\Security;
function WP_SEO_MCP\get_settings;
class Auth {
    public const TELEMETRY_OPTION_KEY = 'wp_seo_mcp_token_telemetry';
    public const ALLOWED_SCOPES = [ 'read_only', 'meta_write', 'content_write', 'technical_admin', ];
    public const ALLOWED_AGENCY_ROLES = [ 'owner', 'agency_operator', 'agency_auditor', 'hub_monitor', ];
    public function get_current_client_id(): string;
    public function get_current_scopes(): array;
    public function has_authenticated_client(): bool;
    public function current_token_has_scope(string $scope): bool;
    public function set_client_context(string $client_id, array $scopes, array $constraints = []): void;
    public function get_current_agency_id(): string;
    public function get_current_token_constraints(): array;
    /** بررسی اینکه آیا ابزار مشخص‌شده توسط محدودیت‌های توکن آژانس فعلی مجاز است �... */
    public function is_tool_permitted_for_current_token(string $tool_name): bool;
    public function reset_context(): void;
    /** بررسی کامل احراز هویت برای هر درخواست ورودی به Endpoint. */
    public function check_permission(WP_REST_Request $request);
    /** مصرف واحدهای اضافی Rate Limit برای درخواست‌های Batch. */
    public function consume_rate_limit_units(int $units);
    /** ساخت رکورد کامل توکن جدید همراه با اسکوپ، تاریخ انقضا و قیدهای اختیاری آژانس. */
    public static function create_scoped_token_record(string $label, array $scopes, int $ttl_days = 0, array $options = []): array;
    /** کارخانه صدور توکن محدود به آژانس (Agency Scoped Token) با قیدهای پیش‌فرض امن بر اساس ... */
    public static function create_agency_token_record(string $label, string $agency_id, string $site_role = 'agency_auditor', array $scopes = [], int $ttl_days = 90, array $tool_constraints = []): array;
    /** فهرست غیرحساس توکن‌های آژانس (بدون token_hash) برای نمایش وضعیت فدراسیون. */
    public static function list_agency_tokens_metadata(): array;
    /** تولید توکن خام جدید و بازگرداندن توکن + هش SHA-256 آن. */
    public static function generate_token_pair(): array;
    /** بررسی اتصال امن HTTPS (بدون اعتماد به هدر پروکسی مگر با فعال‌سازی صریح trust_proxy_h... */
    public function is_secure_transport(array $settings = []): bool;
    /** دریافت زمان آخرین استفاده توکن از آپشن تله‌متری مجزا (با fallback برای مقادیر ق... */
    public static function get_token_last_used(string $token_id, string $fallback = ''): string;
    /** نرمال‌سازی فهرست Originهای مجاز CORS از تنظیمات (آرایه یا متن چندخطی/کاما). */
    public static function parse_allowed_cors_origins($raw): array;
    /** ساخت هدرهای استاندارد CORS با پشتیبانی از فهرست Originهای مجاز و متد DELETE. */
    public static function build_cors_headers(array $extra = [], ?string $request_origin = null): array;
}
```

---

## `includes/security/class-guard.php` [SKELETON]

```php
namespace WP_SEO_MCP\Security;
function WP_SEO_MCP\get_settings;
class Guard {
    public const MODE_READ_ONLY = 'read_only';
    public const MODE_STAGING = 'staging';
    public const MODE_LIVE_SAFE = 'live_safe';
    public const RISK_LOW = 'low';
    public const RISK_MEDIUM = 'medium';
    public const RISK_HIGH = 'high';
    public function __construct(?Auth $auth = null, ?object $policy_or_legacy = null);
    public function set_policy_engine(?Policy_Engine $policy_engine): void;
    public function get_policy_engine(): Policy_Engine;
    public function evaluate_policy(string $operation, int $post_id = 0, array $context = []): array;
    public function set_auth(?Auth $auth): void;
    public function is_token_authenticated(): bool;
    /** بررسی داشتن اسکوپ مشخص در توکن احرازشده یا سطح دسترسی وردپرس در فراخوانی بد... */
    public function require_scope(string $scope);
    public function get_execution_mode(): string;
    public function is_write_allowed(): bool;
    public function should_stage_changes(string $risk = self::RISK_MEDIUM, int $post_id = 0): bool;
    public function is_same_site_url(string $url): bool;
    public function is_post_locked(int $post_id): bool;
    public function get_allowed_post_types(): array;
    /** بررسی مجوز دسترسی به یک پست خاص برای خواندن یا نوشتن. */
    public function validate_post_access(int $post_id, bool $for_write = false);
    public function is_page_builder_post(int $post_id): bool;
    public function assert_content_editable(int $post_id);
    public function sanitize_seo_text(string $value, int $max_length = 255): string;
}
```

---

## `includes/security/class-license-manager.php` [SKELETON]

```php
namespace WP_SEO_MCP\Security;
/** 100% Offline Asymmetric Signed License Manager (zero external HTTP calls, sanction-resistant). */
class License_Manager {
    public const OPTION_KEY = 'wp_seo_mcp_license_state';
    public const LOCK_KEY = '_wp_seo_mcp_lock_license_state';
    public const VAULT_CONTEXT = 'license-v1';
    public const TOKEN_PREFIX_ED25519 = 'WSM1';
    public const TOKEN_PREFIX_OPENSSL = 'WSM2';
    public const DEFAULT_PUBLIC_KEY = '2hYU3WgUZ02PuRTcL9ebLuZDC-k0DSYLd08gdg35Cc8';
    /** Read persisted license state without making any network calls. */
    public static function get_state(): array;
    /** Resolve configured public key string (Ed25519 base64url or OpenSSL PEM). */
    public static function get_public_key_raw(): string;
    /** Compute effective display status including local_dev, domain_mismatch, expired, and invalid_signature. */
    public static function get_effective_status(): string;
    public static function get_current_host(): string;
    public static function normalize_host(string $host): string;
    public static function is_local_environment(?string $host = null): bool;
    public static function is_enforcement_enabled(): bool;
    /** Fast, 100% offline cryptographic license check used by Tool_Registry::execute(). */
    public static function is_active(): bool;
    /** Verify an offline signed license token (Ed25519 WSM1 or OpenSSL ECDSA WSM2). */
    public static function verify_token(string $token, ?string $host = null);
    /** Activate an offline signed license key for the current site. */
    public static function activate(string $license_key);
    /** Re-verify the stored encrypted license locally (zero HTTP calls). */
    public static function validate(bool $force = false);
    /** Remove stored license state from this site. */
    public static function deactivate(): array;
    /** Check whether a normalized host matches any authorized domain entry (exact, *.wildcard, or *). */
    public static function host_matches_domains(string $host, array $domains): bool;
    public static function base64url_encode(string $data): string;
    public static function base64url_decode(string $data);
}
```

---

## `includes/security/class-oauth-server.php` [SKELETON]

```php
namespace WP_SEO_MCP\Security;
function WP_SEO_MCP\get_settings;
class OAuth_Server {
    public const REST_NAMESPACE = 'seo-mcp/v1';
    public const CLIENTS_OPTION_KEY = 'wp_seo_mcp_oauth_clients';
    public const ACCESS_TOKENS_OPTION_KEY = 'wp_seo_mcp_oauth_tokens';
    public const REFRESH_TOKENS_OPTION_KEY = 'wp_seo_mcp_oauth_refresh_tokens';
    public const CODE_TRANSIENT_PREFIX = 'wp_seo_mcp_oauth_code_';
    public const AUTH_REQ_TRANSIENT_PREFIX = 'wp_seo_mcp_oauth_req_';
    public const ACCESS_TOKEN_TTL = 3600;
    public const REFRESH_TOKEN_TTL = 2592000;
    public const REFRESH_GRACE_SECONDS = 60;
    public const AUTH_CODE_TTL = 300;
    public const AUTH_REQ_TTL = 600;
    public const MAX_CLIENTS = 100;
    public const DCR_RATE_LIMIT_MAX = 10;
    public const DCR_RATE_LIMIT_WINDOW = 900;
    public const DCR_RATE_OPTION_PREFIX = '_wp_seo_mcp_dcr_rl_';
    public const LOCK_OPTION_PREFIX = '_wp_seo_mcp_oa_lock_';
    public const LOCK_TTL_SECONDS = 10;
    public function register_well_known_hooks(): void;
    public function register_rewrite_rules(): void;
    public function register_query_vars(array $vars): array;
    public function maybe_serve_well_known($wp): void;
    public function register_routes(): void;
    public function maybe_serve_html_response($served, $result, $request, $server): bool;
    public function get_protected_resource_metadata(): array;
    public function get_authorization_server_metadata(): array;
    public function handle_options(): WP_REST_Response;
    public function handle_register(WP_REST_Request $request): WP_REST_Response;
    public function handle_authorize(WP_REST_Request $request): WP_REST_Response;
    public function handle_token(WP_REST_Request $request): WP_REST_Response;
    public static function validate_access_token(string $token): ?array;
    /** Resolve client IP without trusting X-Forwarded-For unless REMOTE_ADDR belongs to explicitly */
    public function resolve_client_ip(): string;
    public static function acquire_atomic_lock(string $lock_key, int $ttl_sec = self::LOCK_TTL_SECONDS, int $max_wait_ms = 1500): ?string;
    public static function release_atomic_lock(string $lock_key, string $lock_value): bool;
    public static function assert_atomic_lock_held(string $lock_key, string $lock_value): bool;
    public static function commit_under_verified_lock(string $lock_key, string $lock_value, callable $writer): bool;
    /** Revoke all stored OAuth access and refresh tokens bound to a specific WordPress user */
    public static function revoke_tokens_for_user(int $user_id, string $client_id = ''): int;
    /** دریافت فهرست کلاینت‌های ثبت‌شده (DCR) به‌همراه شمارنده توکن‌های فعال (بدون... */
    public static function list_clients(): array;
    /** لغو دسترسی کامل یک کلاینت OAuth و حذف تمام Access/Refresh Tokenهای مرتبط با آن. */
    public static function revoke_client(string $client_id): bool;
    /** آمار توکن‌های فعال و منقضی‌شده OAuth 2.1. */
    public static function get_token_stats(): array;
    /** پاکسازی تمام Access/Refresh Tokenهای منقضی یا دارای Grace منقضی‌شده. */
    public static function prune_expired_tokens(): array;
}
```

---

## `includes/security/class-policy-engine.php` [SKELETON]

```php
namespace WP_SEO_MCP\Security;
class Policy_Engine {
    public const OPTION_KEY = 'wp_seo_mcp_policies';
    public static function get_default_policies(): array;
    public function get_policies(): array;
    public function save_policies(array $input): array;
    public function is_post_protected(int $post_id): bool;
    /** Deterministic PHP-enforced policy evaluation for AI write operations. */
    public function evaluate(string $operation, int $post_id = 0, array $context = []): array;
    /** Human- and machine-readable policy summary for wp-seo://seo/config. */
    public function get_summary(): array;
}
```

---

## `includes/security/class-secret-vault.php` [SKELETON]

```php
namespace WP_SEO_MCP\Security;
class Secret_Vault {
    /** رمزنگاری یک رشته حساس با libsodium (اولویت اول) یا AES-256-GCM همراه با اثرانگشت کلید �... */
    public static function encrypt(string $plaintext, string $context = 'gsc-v1');
    /** رمزگشایی امن پاکت ذخیره‌شده همراه با تشخیص صریح چرخش Salt وردپرس و محافظت طو�... */
    public static function decrypt(array $envelope, string $context = 'gsc-v1');
    /** بررسی سریع بدون رمزگشایی کامل برای تشخیص ناهماهنگی Salt در پیشخوان. */
    public static function has_salt_mismatch(array $envelope, string $context = 'gsc-v1'): bool;
}
```
