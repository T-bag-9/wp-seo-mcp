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
