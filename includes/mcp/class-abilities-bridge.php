<?php
declare(strict_types=1);

namespace WP_SEO_MCP\MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Abilities_Bridge {

	public const CATEGORY_SLUG = 'wp-seo-mcp';

	private Tool_Registry $registry;

	public function __construct( Tool_Registry $registry ) {
		$this->registry = $registry;
	}

	public function register(): void {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
		}

		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
	}

	public static function register_category_definition(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY_SLUG,
			[
				'label'       => 'WP SEO MCP',
				'description' => 'AI-assisted technical SEO auditing, safe metadata/page-builder mutations, Search Console analytics, and AEO governance.',
			]
		);
	}

	public function register_category(): void {
		self::register_category_definition();
	}

	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$admin_tools = [
			'manage_bulk_operations',
			'manage_404_and_redirects',
			'audit_site_health',
			'generate_seo_report',
		];

		$category = function_exists( 'wp_register_ability_category' ) ? self::CATEGORY_SLUG : 'seo';

		foreach ( $this->registry->get_definitions() as $def ) {
			$tool_name = (string) ( $def['name'] ?? '' );
			if ( '' === $tool_name ) {
				continue;
			}

			$ability_name   = 'wp-seo-mcp/' . str_replace( '_', '-', $tool_name );
			$registry       = $this->registry;
			$required_scope = $this->registry->get_required_scope( $tool_name );
			$annotations    = isset( $def['annotations'] ) && is_array( $def['annotations'] ) ? $def['annotations'] : [];
			$is_read_only   = ! empty( $annotations['readOnlyHint'] );
			$is_destructive = ! empty( $annotations['destructiveHint'] );
			$is_idempotent  = ! empty( $annotations['idempotentHint'] );
			$is_admin_tool  = 'technical_admin' === $required_scope || in_array( $tool_name, $admin_tools, true );

			wp_register_ability(
				$ability_name,
				[
					'label'               => ucwords( str_replace( '_', ' ', $tool_name ) ),
					'description'         => (string) ( $def['description'] ?? '' ),
					'category'            => $category,
					'input_schema'        => $def['inputSchema'] ?? [ 'type' => 'object' ],
					'output_schema'       => [ 'type' => 'object' ],
					'execute_callback'    => static function ( array $input = [] ) use ( $registry, $tool_name ) {
						return $registry->execute( $tool_name, $input );
					},
					'permission_callback' => static function () use ( $is_admin_tool, $is_read_only ): bool {
						if ( $is_admin_tool && ! $is_read_only ) {
							return current_user_can( 'manage_options' );
						}
						return current_user_can( 'edit_others_posts' ) || current_user_can( 'manage_options' );
					},
					'meta'                => [
						'show_in_rest' => true,
						'annotations'  => [
							'readonly'    => $is_read_only,
							'destructive' => $is_destructive,
							'idempotent'  => $is_idempotent,
						],
						'mcp'          => [
							'public' => true,
							'type'   => 'tool',
						],
					],
				]
			);
		}
	}
}
