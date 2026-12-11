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
