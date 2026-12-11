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
