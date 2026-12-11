# WP SEO MCP - Core Contracts, Interfaces & Bootstrap

> Auto-generated on 2026-12-11 16:50:29 UTC (7 files).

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

	public const ALLOWED_PROFILES = [ 'full', 'audit_only', 'seo_core', 'ecommerce', 'content_editor', 'aeo_intelligence' ];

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
			'audit_site_health',
			'audit_woocommerce_seo',
			'analyze_internal_links',
			'list_missing_media_alt',
			'get_search_console_data',
			'analyze_gsc_opportunities',
			'generate_seo_report',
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
			'audit_site_health',
			'get_search_console_data',
			'analyze_gsc_opportunities',
			'manage_bulk_operations',
			'generate_seo_report',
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
			'audit_site_health',
			'get_search_console_data',
			'analyze_gsc_opportunities',
			'manage_bulk_operations',
			'generate_seo_report',
			'audit_woocommerce_seo',
			'manage_woocommerce_seo',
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
			return (array) $handler->verify_written_state( $post_id, $field_key, $expected_new_value );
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

## `includes/security/class-audit-logger.php` [FULL CONTRACT]

```php
<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Error;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Mutations\Controls_Mutation_Handler;
use WP_SEO_MCP\Mutations\Elementor_Mutation_Handler;
use WP_SEO_MCP\Mutations\Gutenberg_Mutation_Handler;
use WP_SEO_MCP\Mutations\Link_Redirect_Mutation_Handler;
use WP_SEO_MCP\Mutations\Meta_Mutation_Handler;
use WP_SEO_MCP\Mutations\Mutation_Bus;
use WP_SEO_MCP\Mutations\Schema_Site_Mutation_Handler;
use WP_SEO_MCP\Mutations\WooCommerce_Mutation_Handler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Audit_Logger {

	public const STATUS_PENDING        = 'pending';
	public const STATUS_APPLYING       = 'applying';
	public const STATUS_APPLIED        = 'applied';
	public const STATUS_APPLY_MISMATCH = 'apply_mismatch';
	public const STATUS_REVERTING      = 'reverting';
	public const STATUS_REVERTED       = 'reverted';
	public const STATUS_REJECTED       = 'rejected';
	public const LOCK_TTL_SECONDS      = 120;

	private SEO_Adapter_Interface $adapter;
	private ?Auth $auth;
	private Redirect_Adapter_Interface $redirect_adapter;
	private Mutation_Bus $bus;
	private ?array $last_verification = null;

	public function __construct(
		SEO_Adapter_Interface $adapter,
		?Auth $auth = null,
		?Redirect_Adapter_Interface $redirect_adapter = null,
		?Mutation_Bus $bus = null
	) {
		$this->adapter          = $adapter;
		$this->auth             = $auth;
		$this->redirect_adapter = $redirect_adapter ?? Null_Redirect_Adapter::detect_active_redirect_adapter();
		$this->bus              = $bus ?? new Mutation_Bus(
			[
				new Meta_Mutation_Handler( $this->adapter ),
				new Controls_Mutation_Handler( $this->adapter ),
				new Elementor_Mutation_Handler(),
				new Gutenberg_Mutation_Handler(),
				new Schema_Site_Mutation_Handler(),
				new Link_Redirect_Mutation_Handler( $this->redirect_adapter, $this->adapter, $this->auth ),
				new WooCommerce_Mutation_Handler( $this->adapter ),
			]
		);
	}

	public function get_mutation_bus(): Mutation_Bus { return $this->bus; }
	public function get_last_verification(): ?array { return $this->last_verification; }
	public function verify_mutation( int $post_id, string $field_key, string $expected_new_value, ?string $pre_apply_hash = null ): array {
		return $this->last_verification = $this->bus->verify_applied( $post_id, $field_key, $expected_new_value, $pre_apply_hash );
	}

	/** @param array<string, mixed> $meta @return array{log_id: int, latest_old: string, verification: array<string, mixed>}|WP_Error */
	public function execute_live_mutation( string $tool_name, int $post_id, string $field_key, string $old_value, string $new_value, array $meta = [] ) {
		$this->last_verification = null;
		$pre_hash                = ( isset( $meta['snapshot_hash'] ) && is_string( $meta['snapshot_hash'] ) && '' !== $meta['snapshot_hash'] ) ? $meta['snapshot_hash'] : $this->compute_live_snapshot_hash( $post_id, $field_key, $new_value );
		$latest_old              = $this->bus->apply( $post_id, $field_key, $old_value, $new_value );
		if ( is_wp_error( $latest_old ) ) {
			return $latest_old;
		}
		$verification = $this->verify_mutation( $post_id, $field_key, $new_value, $pre_hash );
		$log_id       = $this->record( $tool_name, $post_id, $field_key, (string) $latest_old, $new_value, self::STATUS_APPLIED, array_merge( $meta, [ 'snapshot_hash' => $pre_hash ] ) );
		if ( 'mismatch' === ( $verification['status'] ?? '' ) ) {
			do_action( 'wp_seo_mcp_write_verification_mismatch', $post_id, $field_key, $log_id, $verification );
		}
		return [ 'log_id' => $log_id, 'latest_old' => (string) $latest_old, 'verification' => $verification ];
	}

	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'seo_mcp_logs';
	}

	public function record(
		string $tool_name,
		int $post_id,
		string $field_key,
		string $old_value,
		string $new_value,
		string $status = self::STATUS_APPLIED,
		array $meta = []
	): int {
		global $wpdb;

		$clean_status = sanitize_key( $status );
		$client_id    = isset( $meta['client_id'] ) && is_string( $meta['client_id'] )
			? sanitize_key( $meta['client_id'] )
			: ( $this->auth ? sanitize_key( $this->auth->get_current_client_id() ) : '' );
		$client_id    = substr( $client_id, 0, 64 );

		$risk_level = isset( $meta['risk_level'] ) && is_string( $meta['risk_level'] )
			? sanitize_key( $meta['risk_level'] )
			: 'medium';
		if ( ! in_array( $risk_level, [ 'low', 'medium', 'high' ], true ) ) {
			$risk_level = 'medium';
		}

		$snapshot_hash = isset( $meta['snapshot_hash'] ) && is_string( $meta['snapshot_hash'] )
			? sanitize_text_field( $meta['snapshot_hash'] )
			: '';

		if ( '' === $snapshot_hash ) {
			$snapshot_hash = self::STATUS_PENDING === $clean_status
				? $this->compute_live_snapshot_hash( $post_id, $field_key, $new_value )
				: hash( 'sha256', $old_value );
		}

		$batch_id        = isset( $meta['batch_id'] ) && is_string( $meta['batch_id'] )
			? substr( sanitize_key( $meta['batch_id'] ), 0, 64 )
			: '';
		$idempotency_key = isset( $meta['idempotency_key'] ) && is_string( $meta['idempotency_key'] )
			? substr( sanitize_text_field( trim( $meta['idempotency_key'] ) ), 0, 64 )
			: '';

		$data = [
			'created_at'      => current_time( 'mysql' ),
			'user_id'         => get_current_user_id(),
			'client_id'       => $client_id,
			'tool_name'       => sanitize_key( $tool_name ),
			'post_id'         => $post_id,
			'field_key'       => sanitize_text_field( $field_key ),
			'old_value'       => $old_value,
			'new_value'       => $new_value,
			'risk_level'      => $risk_level,
			'snapshot_hash'   => substr( $snapshot_hash, 0, 64 ),
			'status'          => $clean_status,
			'batch_id'        => $batch_id,
			'idempotency_key' => $idempotency_key,
			'approved_by'     => 0,
		];
		$formats = [ '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' ];

		if ( self::STATUS_PENDING === $clean_status ) {
			$ttl_days           = isset( $meta['ttl_days'] ) ? max( 1, (int) $meta['ttl_days'] ) : 7;
			$data['expires_at'] = $this->format_site_datetime( time() + ( $ttl_days * 86400 ) );
			$formats[]          = '%s';
		}

		$wpdb->insert( $this->get_table_name(), $data, $formats );
		$insert_id = (int) $wpdb->insert_id;

		if ( self::STATUS_APPLIED === $clean_status && $post_id > 0 && '' === $batch_id ) {
			do_action( 'wp_seo_mcp_mutation_applied', $post_id, $field_key, $insert_id );
		} elseif ( self::STATUS_PENDING === $clean_status ) {
			do_action( 'wp_seo_mcp_mutation_staged', $post_id, $field_key, $insert_id, $risk_level, $batch_id );
		}

		return $insert_id;
	}

	public function find_by_idempotency_key( string $key ): ?array {
		global $wpdb;

		$clean_key = substr( sanitize_text_field( trim( $key ) ), 0, 64 );
		if ( '' === $clean_key ) {
			return null;
		}

		$table = $this->get_table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE idempotency_key = %s AND status NOT IN ('rejected', 'reverted') ORDER BY id DESC LIMIT 1",
				$clean_key
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	public function get_log( int $log_id ): ?array {
		global $wpdb;

		$table = $this->get_table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $log_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	public function get_logs( int $limit = 50, string $status = '', int $offset = 0 ): array {
		global $wpdb;

		$table  = $this->get_table_name();
		$limit  = max( 1, min( 200, $limit ) );
		$offset = max( 0, $offset );
		$sql    = '' !== $status
			? $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d", sanitize_key( $status ), $limit, $offset )
			: $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset );
		$rows   = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	public function get_logs_for_post( int $post_id, int $limit = 20, string $status = self::STATUS_APPLIED ): array {
		global $wpdb;

		$table = $this->get_table_name();
		$limit = max( 1, min( 100, $limit ) );
		$sql   = '' !== $status
			? $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d AND status = %s ORDER BY id DESC LIMIT %d", $post_id, sanitize_key( $status ), $limit )
			: $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d ORDER BY id DESC LIMIT %d", $post_id, $limit );
		$rows  = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	public function get_logs_by_batch( string $batch_id, string $status = '' ): array {
		global $wpdb;
		$clean_batch = sanitize_key( $batch_id );
		if ( '' === $clean_batch ) {
			return [];
		}
		$table = $this->get_table_name();
		$sql   = '' !== $status
			? $wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id = %s AND status = %s ORDER BY id DESC LIMIT 500", $clean_batch, sanitize_key( $status ) )
			: $wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id = %s ORDER BY id DESC LIMIT 500", $clean_batch );
		$rows  = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	public function approve_batch( string $batch_id ): array {
		$ids             = array_map( static fn( array $r ): int => (int) ( $r['id'] ?? 0 ), array_reverse( $this->get_logs_by_batch( $batch_id, self::STATUS_PENDING ) ) );
		$res             = $this->bulk_apply_staged( $ids );
		$res['batch_id'] = sanitize_key( $batch_id );
		return $res;
	}

	public function reject_batch( string $batch_id ): array {
		$ids             = array_map( static fn( array $r ): int => (int) ( $r['id'] ?? 0 ), $this->get_logs_by_batch( $batch_id, self::STATUS_PENDING ) );
		$res             = $this->bulk_reject_staged( $ids );
		$res['batch_id'] = sanitize_key( $batch_id );
		return $res;
	}

	public function rollback_batch( string $batch_id, bool $force = false ): array {
		$clean_batch = sanitize_key( $batch_id );
		$rows        = $this->get_logs_by_batch( $clean_batch, self::STATUS_APPLIED );
		$reverted    = [];
		$conflicts   = 0;
		$failed      = 0;
		$errors      = [];
		foreach ( $rows as $row ) {
			$id = (int) ( $row['id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			$res = $this->rollback( $id, $force );
			if ( is_wp_error( $res ) ) {
				$code = $res->get_error_code();
				'mcp_rollback_conflict' === $code ? $conflicts++ : $failed++;
				$errors[ $id ] = [ 'code' => $code, 'message' => $res->get_error_message() ];
			} else {
				$reverted[] = $id;
			}
		}
		return [ 'batch_id' => $clean_batch, 'total' => count( $rows ), 'reverted_count' => count( $reverted ), 'conflict_count' => $conflicts, 'failed_count' => $failed, 'reverted_ids' => $reverted, 'errors' => $errors ];
	}

	/**
	 * @return bool|WP_Error
	 */
	public function apply_staged( int $log_id, bool $strict_verify = false ) {
		global $wpdb;

		$this->last_verification = null;
		$log                     = $this->get_log( $log_id );
		if ( ! $log ) {
			return new WP_Error( 'mcp_log_not_found', 'Log entry not found.' );
		}

		$is_stale_lock = ( self::STATUS_APPLYING === $log['status'] && $this->is_locked_at_stale( isset( $log['locked_at'] ) ? (string) $log['locked_at'] : null ) );
		if ( self::STATUS_APPLYING === $log['status'] && ! $is_stale_lock ) {
			return new WP_Error( 'mcp_concurrent_mutation', 'This change is already being processed by another request.' );
		}
		if ( self::STATUS_PENDING !== $log['status'] && ! $is_stale_lock ) {
			return new WP_Error( 'mcp_log_not_pending', 'Only pending changes can be applied.' );
		}

		$expires_at = isset( $log['expires_at'] ) ? trim( (string) $log['expires_at'] ) : '';
		if ( '' !== $expires_at && $this->is_datetime_expired( $expires_at ) ) {
			return new WP_Error( 'mcp_approval_expired', 'This pending change has expired. Re-run the tool to create a fresh proposal.' );
		}

		$post_id   = (int) $log['post_id'];
		$field_key = (string) $log['field_key'];

		if ( $this->is_log_stale( $log ) ) {
			return new WP_Error( 'mcp_stale_snapshot', 'Target state changed after this item was staged. Re-run the tool to generate a fresh proposal.' );
		}

		$handler = $this->bus->resolve( $field_key );
		if ( null === $handler ) {
			return new WP_Error( 'mcp_unsupported_field_key', sprintf( 'No mutation handler registered for field_key "%s".', $field_key ) );
		}

		$cap_check = $this->bus->assert_capability( $handler, $post_id, $field_key );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		$lock_res = $this->acquire_log_lock( $log_id, self::STATUS_PENDING, self::STATUS_APPLYING );
		if ( is_wp_error( $lock_res ) ) {
			return $lock_res;
		}
		$table     = $this->get_table_name();
		$committed = false;
		try {
			$pre_hash   = $this->compute_live_snapshot_hash( $post_id, $field_key, (string) $log['new_value'] );
			$latest_old = $this->bus->apply( $post_id, $field_key, (string) $log['old_value'], (string) $log['new_value'] );
			if ( is_wp_error( $latest_old ) ) {
				return $latest_old;
			}

			$verification            = $this->bus->verify_applied( $post_id, $field_key, (string) $log['new_value'], $pre_hash );
			$this->last_verification = $verification;

			if ( 'mismatch' === ( $verification['status'] ?? '' ) ) {
				do_action( 'wp_seo_mcp_write_verification_mismatch', $post_id, $field_key, $log_id, $verification );
				if ( $strict_verify ) {
					$comp_res    = $this->bus->rollback( $post_id, $field_key, (string) $latest_old, (string) $log['new_value'], false );
					$compensated = ( true === $comp_res && 'verified' === ( $this->bus->verify_applied( $post_id, $field_key, (string) $latest_old )['status'] ?? '' ) );
					if ( $compensated ) {
						return new WP_Error( 'mcp_write_verification_failed', sprintf( 'Read-after-write verification mismatch for "%s" on post #%d; original state restored.', $field_key, $post_id ), [ 'verification' => $verification, 'compensated' => true, 'log_status' => self::STATUS_PENDING ] );
					}
					$wpdb->update( $table, [ 'old_value' => (string) $latest_old, 'status' => self::STATUS_APPLY_MISMATCH, 'approved_by' => get_current_user_id(), 'approved_at' => current_time( 'mysql' ), 'locked_at' => null ], [ 'id' => $log_id ], [ '%s', '%s', '%d', '%s', '%s' ], [ '%d' ] );
					$committed = true;
					return new WP_Error( 'mcp_write_verification_failed', sprintf( 'Read-after-write verification mismatch for "%s" on post #%d. Marked as apply_mismatch for human review.', $field_key, $post_id ), [ 'verification' => $verification, 'compensated' => false, 'log_status' => self::STATUS_APPLY_MISMATCH, 'requires_human_review' => true ] );
				}
			}

			$wpdb->update( $table, [ 'old_value' => (string) $latest_old, 'status' => self::STATUS_APPLIED, 'approved_by' => get_current_user_id(), 'approved_at' => current_time( 'mysql' ), 'locked_at' => null ], [ 'id' => $log_id ], [ '%s', '%s', '%d', '%s', '%s' ], [ '%d' ] );
			$committed = true;
			if ( $post_id > 0 ) {
				do_action( 'wp_seo_mcp_mutation_applied', $post_id, $field_key, $log_id );
			}
			return true;
		} catch ( Throwable $e ) {
			return new WP_Error( 'mcp_apply_exception', $e->getMessage() );
		} finally {
			if ( ! $committed ) {
				$this->release_log_lock( $log_id, self::STATUS_PENDING, self::STATUS_APPLYING );
			}
		}
	}

	/** @param int[] $log_ids */
	public function bulk_apply_staged( array $log_ids ): array { return $this->bulk_transition( $log_ids, [ $this, 'apply_staged' ], true ); }

	/** @param int[] $log_ids */
	public function bulk_reject_staged( array $log_ids ): array { return $this->bulk_transition( $log_ids, [ $this, 'reject_staged' ], false ); }

	/** @param int[] $log_ids */
	private function bulk_transition( array $log_ids, callable $action, bool $collect_verifications = false ): array {
		$ids            = array_values( array_unique( array_filter( array_map( 'intval', $log_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$succeeded      = [];
		$errors         = [];
		$verifications  = [];
		$mismatch_count = 0;
		foreach ( $ids as $id ) {
			$res = $action( $id );
			if ( is_wp_error( $res ) ) {
				$errors[ $id ] = [ 'code' => $res->get_error_code(), 'message' => $res->get_error_message() ];
			} else {
				$succeeded[] = $id;
				if ( $collect_verifications && is_array( $this->last_verification ) ) {
					$verifications[ $id ] = $this->last_verification;
					if ( 'mismatch' === ( $this->last_verification['status'] ?? '' ) ) {
						$mismatch_count++;
					}
				}
			}
		}
		$out = [ 'total' => count( $ids ), 'success_count' => count( $succeeded ), 'failed_count' => count( $errors ), 'succeeded_ids' => $succeeded, 'errors' => $errors ];
		if ( $collect_verifications ) {
			$out['verifications']               = $verifications;
			$out['verification_warnings_count'] = $mismatch_count;
		}
		return $out;
	}

	public function prune_old_logs( int $retention_days = 90 ): int {
		global $wpdb;
		$cutoff = $this->format_site_datetime( time() - ( max( 1, $retention_days ) * 86400 ) );
		$table  = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status IN ('applied', 'rejected', 'reverted') AND created_at < %s", $cutoff ) );
		return false === $deleted ? 0 : (int) $deleted;
	}

	public function compute_live_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		return $this->bus->compute_snapshot_hash( $post_id, $field_key, $new_value_raw );
	}

	public function is_log_stale( array $log ): bool {
		$stored_hash = isset( $log['snapshot_hash'] ) ? trim( (string) $log['snapshot_hash'] ) : '';
		if ( '' === $stored_hash ) {
			return false;
		}
		$live_hash = $this->compute_live_snapshot_hash( (int) ( $log['post_id'] ?? 0 ), (string) ( $log['field_key'] ?? '' ), (string) ( $log['new_value'] ?? '' ) );
		return ! hash_equals( $stored_hash, $live_hash );
	}

	public function reject_stale_pending( int $limit = 100 ): array {
		$stale_ids = [];
		foreach ( $this->get_logs( max( 1, min( 200, $limit ) ), self::STATUS_PENDING ) as $row ) {
			if ( $this->is_log_stale( $row ) && (int) ( $row['id'] ?? 0 ) > 0 ) {
				$stale_ids[] = (int) $row['id'];
			}
		}
		$res = empty( $stale_ids ) ? [ 'total' => 0, 'success_count' => 0, 'failed_count' => 0, 'succeeded_ids' => [], 'errors' => [] ] : $this->bulk_reject_staged( $stale_ids );
		$res['stale_count'] = count( $stale_ids );
		return $res;
	}

	/** @return bool|WP_Error */
	public function reject_staged( int $log_id ) {
		$log = $this->get_log( $log_id );
		if ( ! $log || self::STATUS_PENDING !== $log['status'] ) {
			return new WP_Error( 'mcp_log_not_pending', 'Pending log entry not found.' );
		}
		global $wpdb;
		$wpdb->update( $this->get_table_name(), [ 'status' => self::STATUS_REJECTED ], [ 'id' => $log_id ], [ '%s' ], [ '%d' ] );
		return true;
	}

	/**
	 * @return bool|WP_Error
	 */
	public function rollback( int $log_id, bool $force = false ) {
		global $wpdb;

		$log = $this->get_log( $log_id );
		if ( ! $log ) {
			return new WP_Error( 'mcp_log_not_found', 'Log entry not found.' );
		}

		$is_stale_lock = ( self::STATUS_REVERTING === $log['status'] && $this->is_locked_at_stale( isset( $log['locked_at'] ) ? (string) $log['locked_at'] : null ) );
		if ( self::STATUS_REVERTING === $log['status'] && ! $is_stale_lock ) {
			return new WP_Error( 'mcp_concurrent_mutation', 'This change is already being processed by another request.' );
		}
		$is_reversible_status = in_array( (string) $log['status'], [ self::STATUS_APPLIED, self::STATUS_APPLY_MISMATCH ], true );
		if ( ! $is_reversible_status && ! $is_stale_lock ) {
			return new WP_Error( 'mcp_log_not_applied', 'Only applied or apply_mismatch changes can be rolled back.' );
		}

		$post_id   = (int) $log['post_id'];
		$field_key = (string) $log['field_key'];

		$handler = $this->bus->resolve( $field_key );
		if ( null === $handler ) {
			return new WP_Error( 'mcp_unsupported_field_key', sprintf( 'No mutation handler registered for field_key "%s".', $field_key ) );
		}

		$cap_check = $this->bus->assert_capability( $handler, $post_id, $field_key );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		$base_status = self::STATUS_APPLY_MISMATCH === $log['status'] ? self::STATUS_APPLY_MISMATCH : self::STATUS_APPLIED;
		$lock_res    = $this->acquire_log_lock( $log_id, $base_status, self::STATUS_REVERTING );
		if ( is_wp_error( $lock_res ) ) {
			return $lock_res;
		}
		$table     = $this->get_table_name();
		$committed = false;
		try {
			$ok = $this->bus->rollback( $post_id, $field_key, (string) $log['old_value'], (string) $log['new_value'], $force );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			if ( ! $ok ) {
				return new WP_Error( 'mcp_rollback_failed', 'Failed to restore previous value.' );
			}
			$wpdb->update( $table, [ 'status' => self::STATUS_REVERTED, 'locked_at' => null ], [ 'id' => $log_id ], [ '%s', '%s' ], [ '%d' ] );
			$committed = true;
			return true;
		} catch ( Throwable $e ) {
			return new WP_Error( 'mcp_rollback_exception', $e->getMessage() );
		} finally {
			if ( ! $committed ) {
				$this->release_log_lock( $log_id, $base_status, self::STATUS_REVERTING );
			}
		}
	}

	// =========================================================================
	// Backwards-Compatible Public Wrappers for Tools & Tests
	// =========================================================================
	public function insert_redirect( array $payload ) { return $this->redirect_adapter->insert_redirect( $payload ); }
	public function insert_rank_math_redirect( array $payload ) { return $this->insert_redirect( $payload ); }
	public function read_elementor_widget_state( int $post_id, string $widget_id, string $preferred_field = '' ): ?array { return Elementor_DOM_Helper::read_widget_state( $post_id, $widget_id, $preferred_field ); }
	public function update_elementor_widget_text( int $post_id, array $payload ): bool { return Elementor_DOM_Helper::update_widget_text( $post_id, $payload ); }
	public function update_elementor_widget_link( int $post_id, array $payload ): bool { return Elementor_DOM_Helper::update_widget_link( $post_id, $payload ); }
	public function read_robots_control( int $post_id ): array { return $this->adapter->get_robots( $post_id ); }
	public function write_robots_control( int $post_id, array $directives ): bool { return $this->adapter->update_robots( $post_id, $directives ); }
	public function read_social_control( int $post_id ): array { return $this->adapter->get_social( $post_id ); }
	public function write_social_control( int $post_id, array $payload ): bool { return $this->adapter->update_social( $post_id, $payload ); }
	public function read_featured_image_control( int $post_id ): string { return (string) (int) get_post_meta( $post_id, '_thumbnail_id', true ); }
	public function write_featured_image_control( int $post_id, string $attachment_id_str ): bool {
		$aid = (int) $attachment_id_str;
		if ( $aid <= 0 ) {
			delete_post_meta( $post_id, '_thumbnail_id' );
			clean_post_cache( $post_id );
			return true;
		}
		if ( (int) get_post_meta( $post_id, '_thumbnail_id', true ) === $aid ) {
			return true;
		}
		$saved = update_post_meta( $post_id, '_thumbnail_id', $aid );
		clean_post_cache( $post_id );
		return false !== $saved;
	}
	public function read_taxonomy_seo( int $term_id, string $taxonomy ): ?array { return $this->adapter->get_term_seo( $term_id, $taxonomy ); }
	public function write_taxonomy_seo( int $term_id, array $payload ): bool {
		$taxonomy = sanitize_key( (string) ( $payload['taxonomy'] ?? '' ) );
		return '' !== $taxonomy && $this->adapter->update_term_seo( $term_id, $taxonomy, $payload );
	}

	/**
	 * کسب قفل اتمیک روی ردیف لاگ با ستون locked_at در یک کوئری SQL.
	 *
	 * @return bool|WP_Error
	 */
	private function acquire_log_lock( int $log_id, string $base_status, string $lock_status ) {
		global $wpdb;
		$table        = $this->get_table_name();
		$now_utc      = gmdate( 'Y-m-d H:i:s' );
		$stale_cutoff = gmdate( 'Y-m-d H:i:s', time() - self::LOCK_TTL_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, locked_at = %s WHERE id = %d AND ( status = %s OR ( status = %s AND locked_at IS NOT NULL AND locked_at <= %s ) )", $lock_status, $now_utc, $log_id, $base_status, $lock_status, $stale_cutoff ) );
		if ( 1 !== $updated ) {
			return new WP_Error( 'mcp_concurrent_mutation', 'This change is already being processed by another request.' );
		}
		return true;
	}

	private function release_log_lock( int $log_id, string $base_status, string $lock_status ): void {
		global $wpdb;
		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, locked_at = NULL WHERE id = %d AND status = %s", $base_status, $log_id, $lock_status ) );
	}

	private function is_locked_at_stale( ?string $locked_at ): bool {
		$raw = is_string( $locked_at ) ? trim( $locked_at ) : '';
		if ( '' === $raw ) {
			return false;
		}
		try {
			$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $raw, new DateTimeZone( 'UTC' ) );
			return false === $dt || ( time() - $dt->getTimestamp() ) >= self::LOCK_TTL_SECONDS;
		} catch ( Throwable $e ) {
			return false;
		}
	}

	private function format_site_datetime( int $timestamp ): string {
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( 'Y-m-d H:i:s', $timestamp );
		}
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	private function is_datetime_expired( string $datetime ): bool {
		try {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $datetime, $tz );
			if ( false === $dt ) {
				$dt = new DateTimeImmutable( $datetime, $tz );
			}
			return $dt->getTimestamp() <= time();
		} catch ( Throwable $e ) {
			return true;
		}
	}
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
/** بررسی سازگاری نسخه PHP با حداقل نسخه رسمی افزونه (PHP 8.3+). */
function is_php_version_supported(?string $php_version = null): bool;
/** نمایش هشدار مدیریتی هنگام اجرای افزونه روی نسخه PHP پایین‌تر از 8.3. */
function render_php_version_notice(): void;
/** بررسی اینکه آیا افزونه در حالت Multisite به‌صورت Network-Wide فعال شده است یا خیر. */
function is_plugin_network_activated(): bool;
/** نمایش هشدار مدیریتی هنگام فعال‌سازی اشتباه Network-Wide در WordPress Multisite. */
function render_multisite_policy_notice(): void;
/** هوک فعال‌سازی: ایجاد جدول لاگ/Rollback و ذخیره تنظیمات اولیه. */
function activate_plugin(bool $network_wide = false): void;
/** زمان‌بندی کرون روزانه سبک برای هرس خودکار داده‌های قدیمی. */
function schedule_retention_cron(): void;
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
