# WP SEO MCP - Core Contracts, Interfaces & Bootstrap

> Auto-generated on 2026-12-18 20:16:03 UTC (7 files).

## `includes/adapters/interface-redirect-adapter.php` [FULL CONTRACT]

```php
<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Redirect_Adapter_Interface {

	public function get_provider_name(): string;

	public function supports_404_logs(): bool;

	/**
	 * @return array<int, array{uri: string, times_accessed: int, last_accessed: string}>
	 */
	public function get_404_logs( int $limit ): array;

	public function supports_redirects(): bool;

	/**
	 * @return array<int, array{id: int|string, patterns: string[], url_to: string, header_code: int}>
	 */
	public function get_active_redirects( int $limit = 200 ): array;

	public function redirect_exists( string $source_uri ): bool;

	/**
	 * @param array{source_uri: string, target_url: string, header_code: int} $payload
	 * @return int|string|WP_Error
	 */
	public function insert_redirect( array $payload );

	public function rollback_redirect( string $redirect_ref ): bool;
}
```

---

## `includes/adapters/interface-seo-adapter.php` [FULL CONTRACT]

```php
<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface SEO_Adapter_Interface {

	public function get_provider_name(): string;

	/**
	 * @return array{title: string, description: string, focus_keyword: string, canonical: string}
	 */
	public function get_meta( int $post_id ): array;

	public function get_field( int $post_id, string $field ): string;

	public function update_field( int $post_id, string $field, string $value ): bool;

	/**
	 * @return string[]
	 */
	public function get_supported_fields(): array;

	/**
	 * @return array{
	 *     robots: bool,
	 *     social: bool,
	 *     taxonomy: bool,
	 *     sitemap_exclusions: bool,
	 *     schema_audit: bool,
	 *     schema_hook: bool
	 * }
	 */
	public function get_capabilities(): array;

	/**
	 * @return string[]
	 */
	public function get_robots( int $post_id ): array;

	/**
	 * @param string[] $directives
	 */
	public function update_robots( int $post_id, array $directives ): bool;

	/**
	 * @return array{
	 *     og_title: string,
	 *     og_description: string,
	 *     og_image_id: string,
	 *     og_image: string,
	 *     twitter_title: string,
	 *     twitter_description: string,
	 *     twitter_use_facebook: string
	 * }
	 */
	public function get_social( int $post_id ): array;

	public function update_social( int $post_id, array $payload ): bool;

	/**
	 * @return array{
	 *     name: string,
	 *     slug: string,
	 *     term_description: string,
	 *     seo_title: string,
	 *     seo_description: string,
	 *     robots: string[]
	 * }|null
	 */
	public function get_term_seo( int $term_id, string $taxonomy ): ?array;

	public function update_term_seo( int $term_id, string $taxonomy, array $payload ): bool;

	/**
	 * @return int[]
	 */
	public function get_sitemap_excluded_post_ids(): array;

	/**
	 * @return array<string, array>
	 */
	public function get_post_schemas( int $post_id ): array;

	/**
	 * @return string[]
	 */
	public function get_post_schema_keys( int $post_id ): array;

	public function register_frontend_hooks(): void;
}
```

---

## `includes/integrations/interface-seo-data-provider.php` [FULL CONTRACT]

```php
<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface SEO_Data_Provider_Interface {

	public function get_provider_id(): string;

	public function get_display_name(): string;

	public function is_configured(): bool;

	/**
	 * Supported capabilities (e.g. search_volume, keyword_difficulty, serp, people_also_ask, related_searches, geo_targeting).
	 *
	 * @return string[]
	 */
	public function get_capabilities(): array;

	/**
	 * Fetch keyword metrics (search volume, KD, CPC) for a batch of keywords.
	 *
	 * @param string[] $keywords
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_keyword_metrics( array $keywords, string $lang = 'en', int $location_code = 2840 );

	/**
	 * Fetch SERP overview (top organic results) for a target keyword.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_serp_overview( string $keyword, string $lang = 'en', int $location_code = 2840 );
}
```

---

## `includes/mcp/class-tool-registry.php` [FULL CONTRACT]

```php
<?php
declare(strict_types=1);

namespace WP_SEO_MCP\MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Registry {

	/**
	 * @var array<string, array{
	 *     name: string,
	 *     description: string,
	 *     inputSchema: array,
	 *     callback: callable,
	 *     annotations: array,
	 *     required_scope: string
	 * }>
	 */
	private array $tools = [];

	private const ALLOWED_SCOPES = [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ];

	public const ALLOWED_PROFILES = [ 'full', 'audit_only', 'seo_core', 'ecommerce', 'content_editor', 'aeo_intelligence', 'performance' ];

	private const PROFILE_TOOLS = [
		'audit_only'       => [
			'audit_posts_seo',
			'diagnose_page',
			'audit_rendered_content',
			'audit_indexability_conflicts',
			'audit_schema_markup',
			'audit_taxonomy_archive_health',
			'audit_elementor_page_weight',
			'audit_core_web_vitals',
			'audit_performance_health',
			'audit_assets_and_lcp',
			'audit_site_health',
			'audit_woocommerce_seo',
			'analyze_internal_links',
			'list_missing_media_alt',
			'get_search_console_data',
			'analyze_gsc_opportunities',
			'generate_seo_report',
			'inspect_editable_surfaces',
			'research_keywords',
		],
		'seo_core'         => [
			'audit_posts_seo',
			'diagnose_page',
			'audit_rendered_content',
			'update_seo_metadata',
			'manage_seo_controls',
			'audit_indexability_conflicts',
			'audit_taxonomy_archive_health',
			'audit_schema_markup',
			'manage_schema_graph',
			'list_missing_media_alt',
			'update_media_alt',
			'analyze_internal_links',
			'manage_internal_links',
			'manage_404_and_redirects',
			'audit_core_web_vitals',
			'audit_performance_health',
			'audit_site_health',
			'get_search_console_data',
			'analyze_gsc_opportunities',
			'manage_bulk_operations',
			'generate_seo_report',
			'edit_post_core_text',
			'inspect_editable_surfaces',
			'edit_site_and_meta_text',
			'research_keywords',
			'compile_optimization_bundle',
		],
		'ecommerce'        => [
			'audit_posts_seo',
			'diagnose_page',
			'audit_rendered_content',
			'update_seo_metadata',
			'manage_seo_controls',
			'audit_indexability_conflicts',
			'audit_taxonomy_archive_health',
			'audit_schema_markup',
			'manage_schema_graph',
			'list_missing_media_alt',
			'update_media_alt',
			'analyze_internal_links',
			'manage_internal_links',
			'manage_404_and_redirects',
			'audit_core_web_vitals',
			'audit_performance_health',
			'audit_site_health',
			'get_search_console_data',
			'analyze_gsc_opportunities',
			'manage_bulk_operations',
			'generate_seo_report',
			'audit_woocommerce_seo',
			'manage_woocommerce_seo',
			'edit_post_core_text',
			'inspect_editable_surfaces',
			'edit_site_and_meta_text',
			'research_keywords',
			'compile_optimization_bundle',
		],
		'content_editor'   => [
			'audit_posts_seo',
			'diagnose_page',
			'audit_rendered_content',
			'update_seo_metadata',
			'list_missing_media_alt',
			'update_media_alt',
			'analyze_internal_links',
			'manage_internal_links',
			'edit_gutenberg_blocks',
			'edit_elementor_text',
			'edit_classic_html_text',
			'edit_post_core_text',
			'inspect_editable_surfaces',
			'edit_site_and_meta_text',
			'research_keywords',
			'compile_optimization_bundle',
		],
		'aeo_intelligence' => [
			'diagnose_page',
			'audit_rendered_content',
			'audit_site_health',
			'audit_schema_markup',
			'manage_schema_graph',
			'audit_indexability_conflicts',
			'get_search_console_data',
			'analyze_gsc_opportunities',
			'generate_seo_report',
			'inspect_editable_surfaces',
			'research_keywords',
		],
		'performance'      => [
			'audit_performance_health',
			'audit_assets_and_lcp',
			'manage_performance_optimizations',
			'audit_core_web_vitals',
			'audit_elementor_page_weight',
			'audit_site_health',
			'generate_seo_report',
		],
	];

	private string $active_profile = 'full';

	/** @var string[] */
	private array $allowed_tools = [];

	/** @var string[] */
	private array $disabled_tools = [];

	public function set_profile( string $profile ): void {
		$clean                = sanitize_key( $profile );
		$this->active_profile = in_array( $clean, self::ALLOWED_PROFILES, true ) ? $clean : 'full';
	}

	public function get_profile(): string {
		return $this->active_profile;
	}

	/**
	 * تنظیم فیلترهای ریزدانه در سطح ابزار/Ability (Allowlist و Denylist).
	 * اولویت: disabled_tools همیشه برنده است، سپس allowed_tools (در صورت غیرخالی بودن)، سپس پروفایل فعال.
	 *
	 * @param string[] $allowed_tools
	 * @param string[] $disabled_tools
	 */
	public function set_tool_filters( array $allowed_tools = [], array $disabled_tools = [] ): void {
		$this->allowed_tools  = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $allowed_tools ) ) ) ) );
		$this->disabled_tools = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $disabled_tools ) ) ) ) );
	}

	/** @return string[] */
	public function get_allowed_tools(): array {
		return $this->allowed_tools;
	}

	/** @return string[] */
	public function get_disabled_tools(): array {
		return $this->disabled_tools;
	}

	/**
	 * گزارش خلاصه سیاست دسترسی فعال در Tool_Registry.
	 *
	 * @return array<string, mixed>
	 */
	public function get_access_policy(): array {
		$enabled = [];
		foreach ( array_keys( $this->tools ) as $name ) {
			if ( $this->is_tool_enabled( $name ) ) {
				$enabled[] = $name;
			}
		}

		return [
			'profile'          => $this->active_profile,
			'allowed_tools'    => $this->allowed_tools,
			'disabled_tools'   => $this->disabled_tools,
			'registered_count' => count( $this->tools ),
			'enabled_count'    => count( $enabled ),
			'enabled_tools'    => $enabled,
		];
	}

	public static function is_tool_in_profile( string $tool_name, string $profile ): bool {
		$clean_prof = sanitize_key( $profile );
		$clean_tool = sanitize_key( $tool_name );
		if ( '' === $clean_prof || 'full' === $clean_prof ) {
			return true;
		}
		return in_array( $clean_tool, self::PROFILE_TOOLS[ $clean_prof ] ?? [], true );
	}

	public function is_tool_enabled( string $name ): bool {
		$name = sanitize_key( $name );
		if ( ! isset( $this->tools[ $name ] ) ) {
			return false;
		}
		if ( ! empty( $this->disabled_tools ) && in_array( $name, $this->disabled_tools, true ) ) {
			return false;
		}
		if ( ! empty( $this->allowed_tools ) ) {
			return in_array( $name, $this->allowed_tools, true );
		}
		if ( 'full' === $this->active_profile ) {
			return true;
		}
		return in_array( $name, self::PROFILE_TOOLS[ $this->active_profile ] ?? [], true );
	}

	public function register(
		string $name,
		string $description,
		array $input_schema,
		callable $callback,
		array $annotations = [],
		string $required_scope = 'read_only'
	): void {
		$name  = sanitize_key( $name );
		$scope = in_array( $required_scope, self::ALLOWED_SCOPES, true ) ? $required_scope : 'read_only';

		if ( ! isset( $input_schema['type'] ) ) {
			$input_schema['type'] = 'object';
		}
		if ( ! isset( $input_schema['properties'] ) || empty( $input_schema['properties'] ) ) {
			$input_schema['properties'] = (object) [];
		}
		if ( ! isset( $input_schema['required'] ) || ! is_array( $input_schema['required'] ) ) {
			$input_schema['required'] = [];
		}
		if ( ! empty( $annotations ) && ! array_key_exists( 'openWorldHint', $annotations ) ) {
			$annotations['openWorldHint'] = false;
		}

		$this->tools[ $name ] = [
			'name'           => $name,
			'description'    => $description,
			'inputSchema'    => $input_schema,
			'callback'       => $callback,
			'annotations'    => $annotations,
			'required_scope' => $scope,
		];
	}

	public function has( string $name ): bool {
		return $this->is_tool_enabled( $name );
	}

	public function get_all_registered_count(): int {
		return count( $this->tools );
	}

	public function get_required_scope( string $name ): string {
		return $this->tools[ $name ]['required_scope'] ?? 'read_only';
	}

	public function get_definitions(): array {
		$definitions = [];

		foreach ( $this->tools as $tool ) {
			if ( ! $this->is_tool_enabled( $tool['name'] ) ) {
				continue;
			}
			$def = [
				'name'        => $tool['name'],
				'description' => $tool['description'],
				'inputSchema' => $tool['inputSchema'],
			];
			if ( ! empty( $tool['annotations'] ) ) {
				$def['annotations'] = $tool['annotations'];
			}
			$definitions[] = $def;
		}

		return $definitions;
	}

	/**
	 * دریافت تعریف ابزارهای فعالِ مجاز برای یک مجموعه اسکوپ خاص (کاهش Context Window برای توکن‌های محدود).
	 *
	 * @param string[] $granted_scopes
	 * @return array<int, array<string, mixed>>
	 */
	public function get_definitions_for_scopes( array $granted_scopes ): array {
		$clean_scopes   = array_values( array_intersect( array_map( 'strval', $granted_scopes ), self::ALLOWED_SCOPES ) );
		$has_any_higher = ! empty( array_intersect( [ 'meta_write', 'content_write', 'technical_admin' ], $clean_scopes ) );
		$definitions    = [];

		foreach ( $this->tools as $tool ) {
			if ( ! $this->is_tool_enabled( $tool['name'] ) ) {
				continue;
			}
			$req = (string) ( $tool['required_scope'] ?? 'read_only' );
			$ok  = in_array( $req, $clean_scopes, true ) || ( 'read_only' === $req && $has_any_higher );
			if ( ! $ok ) {
				continue;
			}
			$def = [
				'name'        => $tool['name'],
				'description' => $tool['description'],
				'inputSchema' => $tool['inputSchema'],
			];
			if ( ! empty( $tool['annotations'] ) ) {
				$def['annotations'] = $tool['annotations'];
			}
			$definitions[] = $def;
		}

		return $definitions;
	}

	/**
	 * @return mixed
	 */
	public function execute( string $name, array $arguments ) {
		if (
			class_exists( \WP_SEO_MCP\Security\License_Manager::class )
			&& \WP_SEO_MCP\Security\License_Manager::is_enforcement_enabled()
			&& ! \WP_SEO_MCP\Security\License_Manager::is_active()
			&& empty( $this->tools[ $name ]['annotations']['readOnlyHint'] )
		) {
			return new \WP_Error(
				'mcp_license_required',
				'An active WP SEO MCP license is required for write operations. Activate your license in WP SEO MCP → Settings.',
				[ 'status' => 402 ]
			);
		}

		$callback = $this->tools[ $name ]['callback'];
		return call_user_func( $callback, $arguments );
	}
}
```

---

## `includes/mutations/class-mutation-bus.php` [FULL CONTRACT]

```php
<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mutation_Bus {

	/**
	 * @var Mutation_Handler_Interface[]
	 */
	private array $handlers = [];

	/**
	 * @param Mutation_Handler_Interface[] $handlers
	 */
	public function __construct( array $handlers = [] ) {
		foreach ( $handlers as $handler ) {
			$this->register_handler( $handler );
		}
	}

	public function register_handler( Mutation_Handler_Interface $handler ): void {
		$this->handlers[] = $handler;
	}

	public function resolve( string $field_key ): ?Mutation_Handler_Interface {
		foreach ( $this->handlers as $handler ) {
			if ( $handler->supports( $field_key ) ) {
				return $handler;
			}
		}
		return null;
	}

	/**
	 * @return true|WP_Error
	 */
	public function assert_capability( Mutation_Handler_Interface $handler, int $post_id, string $field_key ) {
		$req = $handler->required_capability( $post_id, $field_key );
		$cap = (string) ( $req['cap'] ?? 'manage_options' );
		$oid = $req['object_id'] ?? null;

		$allowed = null !== $oid
			? current_user_can( $cap, (int) $oid )
			: current_user_can( $cap );

		if ( ! $allowed ) {
			return new WP_Error(
				'mcp_cap_denied',
				sprintf( 'Permission denied (%s required for %s).', $cap, $field_key )
			);
		}

		return true;
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		$handler = $this->resolve( $field_key );
		if ( null === $handler ) {
			return hash( 'sha256', 'unknown:' . $field_key . ':' . $post_id );
		}
		return $handler->compute_snapshot_hash( $post_id, $field_key, $new_value_raw );
	}

	/**
	 * @return string|WP_Error
	 */
	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$handler = $this->resolve( $field_key );
		if ( null === $handler ) {
			return new WP_Error(
				'mcp_unsupported_field_key',
				sprintf( 'No mutation handler registered for field_key "%s".', $field_key )
			);
		}

		$cap_check = $this->assert_capability( $handler, $post_id, $field_key );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		return $handler->apply( $post_id, $field_key, $old_value, $new_value );
	}

	/**
	 * @return bool|WP_Error
	 */
	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		$handler = $this->resolve( $field_key );
		if ( null === $handler ) {
			return new WP_Error(
				'mcp_unsupported_field_key',
				sprintf( 'No mutation handler registered for field_key "%s".', $field_key )
			);
		}

		$cap_check = $this->assert_capability( $handler, $post_id, $field_key );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		return $handler->rollback( $post_id, $field_key, $old_value, $new_value, $force );
	}

	/**
	 * راستی‌آزمایی پس‌ازنوشتن (Read-After-Write Verification) از طریق هندلر اختصاصی یا تغییر هش اسنپ‌شات.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_applied( int $post_id, string $field_key, string $expected_new_value, ?string $pre_apply_hash = null ): array {
		$handler = $this->resolve( $field_key );
		if ( null === $handler ) {
			return [
				'verified'  => false,
				'status'    => 'unverifiable',
				'field_key' => $field_key,
			];
		}

		if ( method_exists( $handler, 'verify_written_state' ) ) {
			$ver = (array) $handler->verify_written_state( $post_id, $field_key, $expected_new_value );
			if ( 'unverifiable' !== ( $ver['status'] ?? '' ) || null === $pre_apply_hash || '' === $pre_apply_hash ) {
				return $ver;
			}
		}

		if ( null !== $pre_apply_hash && '' !== $pre_apply_hash ) {
			$post_hash = $handler->compute_snapshot_hash( $post_id, $field_key, $expected_new_value );
			$changed   = ! hash_equals( $pre_apply_hash, $post_hash );
			return [
				'verified'  => $changed,
				'status'    => $changed ? 'verified_by_hash' : 'hash_unchanged',
				'field_key' => $field_key,
			];
		}

		return [
			'verified'  => true,
			'status'    => 'unverifiable',
			'field_key' => $field_key,
		];
	}
}
```

---

## `includes/mutations/interface-mutation-handler.php` [FULL CONTRACT]

```php
<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Mutation_Handler_Interface {

	/**
	 * آیا این هندلر مسئول مدیریت این field_key است؟
	 */
	public function supports( string $field_key ): bool;

	/**
	 * مجوز وردپرس لازم برای اعمال یا بازگردانی این تغییر.
	 *
	 * @return array{cap: string, object_id: int|null}
	 */
	public function required_capability( int $post_id, string $field_key ): array;

	/**
	 * محاسبه هش وضعیت زنده فعلی برای چک همگانی mcp_stale_snapshot.
	 */
	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string;

	/**
	 * اعمال تغییر و بازگرداندن مقدار قدیمی زنده ($latest_old) جهت ذخیره در لاگ.
	 *
	 * @return string|WP_Error
	 */
	public function apply( int $post_id, string $field_key, string $old_value, string $new_value );

	/**
	 * بازگردانی تغییر همراه با چک اجباری تعارض (mcp_rollback_conflict) در حالت $force === false.
	 *
	 * @return bool|WP_Error
	 */
	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false );
}
```

---

## `wp-seo-mcp.php` [SKELETON]

```php
namespace WP_SEO_MCP;
/** تنظیمات پیش‌فرض افزونه (حالت امن Read-Only و غیرفعال در شروع). */
function get_default_settings(): array;
/** دریافت تنظیمات فعلی ترکیب‌شده با مقادیر پیش‌فرض. */
function get_settings(): array;
/** بررسی سازگاری نسخه PHP با حداقل نسخه رسمی افزونه (PHP 8.1+). */
function is_php_version_supported(?string $php_version = null): bool;
/** نمایش هشدار مدیریتی هنگام اجرای افزونه روی نسخه PHP پایین‌تر از 8.1. */
function render_php_version_notice(): void;
/** بررسی اینکه آیا افزونه در حالت Multisite به‌صورت Network-Wide فعال شده است یا خیر. */
function is_plugin_network_activated(): bool;
/** نمایش هشدار مدیریتی هنگام فعال‌سازی اشتباه Network-Wide در WordPress Multisite. */
function render_multisite_policy_notice(): void;
/** هوک فعال‌سازی: ایجاد جدول لاگ/Rollback و ذخیره تنظیمات اولیه. */
function activate_plugin(bool $network_wide = false): void;
/** زمان‌بندی کرون روزانه سبک برای هرس خودکار داده‌های قدیمی. */
function schedule_retention_cron(): void;
/** زمان‌بندی یا لغو کرون روزانه پایش دوگانه (Watchdog). */
function schedule_watchdog_cron(?bool $enabled = null): void;
/** اجرای روزانه پایش دوگانه (SEO + Performance) تحت Atomic_Lock و بدون بارگذاری غیرضروری در �... */
function run_scheduled_dual_watchdog(): array;
/** هوک غیرفعال‌سازی: پاکسازی تمام کرون‌های زمان‌بندی‌شده افزونه (تک‌سایته ... */
function deactivate_plugin(bool $network_wide = false): void;
/** اجرای روزانه هرس خودکار لاگ‌ها، GSC، توکن‌های منقضی OAuth، بازدید ربات‌های AI ... */
function run_daily_retention(): array;
/** ارتقای خودکار ساختار دیتابیس هنگام به‌روزرسانی افزونه با قفل اتمیک مالک‌�... */
function maybe_upgrade_db(): void;
/** بارگذاری تنبل کلاس‌های امنیت، پروتکل MCP، آداپتورهای ریدایرکت، سرویس‌ها و ... */
function load_mcp_dependencies(): void;
/** راه‌اندازی تنبل Runtime کامل MCP (فقط در درخواست‌های REST/Abilities/Admin). */
function boot_mcp_runtime(bool $force_fresh = false): array;
/** ثبت سبک هوک‌های Discovery استاندارد OAuth 2.1 (/.well-known/oauth-*). */
function register_lazy_oauth_well_known_hooks(): void;
/** راه‌اندازی سبک افزونه روی plugins_loaded با اولویت 20 برای به حداقل رساندن سربار ف�... */
function bootstrap(): void;
```
