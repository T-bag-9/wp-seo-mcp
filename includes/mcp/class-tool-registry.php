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
