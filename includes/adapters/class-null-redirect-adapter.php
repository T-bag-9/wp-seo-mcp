<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Null_Redirect_Adapter implements Redirect_Adapter_Interface {

	public function get_provider_name(): string {
		return 'none';
	}

	public function supports_404_logs(): bool {
		return false;
	}

	public function get_404_logs( int $limit ): array {
		return [];
	}

	public function supports_redirects(): bool {
		return false;
	}

	public function get_active_redirects( int $limit = 200 ): array {
		return [];
	}

	public function redirect_exists( string $source_uri ): bool {
		return false;
	}

	public function insert_redirect( array $payload ) {
		return new WP_Error(
			'mcp_no_redirect_provider',
			'No supported redirect provider (Rank Math, Redirection, or Yoast SEO Premium) is active.'
		);
	}

	public function rollback_redirect( string $redirect_ref ): bool {
		return false;
	}

	public static function detect_active_redirect_adapter(): Redirect_Adapter_Interface {
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			return new RankMath_Redirect_Adapter();
		}

		if ( defined( 'REDIRECTION_DB_VERSION' ) || class_exists( 'Red_Item' ) ) {
			return new Redirection_Plugin_Adapter();
		}

		if ( defined( 'WPSEO_PREMIUM_VERSION' ) || class_exists( 'WPSEO_Redirect_Manager' ) ) {
			return new Yoast_Redirect_Adapter();
		}

		$rm = new RankMath_Redirect_Adapter();
		if ( $rm->supports_redirects() ) {
			return $rm;
		}

		$red = new Redirection_Plugin_Adapter();
		if ( $red->supports_redirects() ) {
			return $red;
		}

		$yoast = new Yoast_Redirect_Adapter();
		if ( $yoast->supports_redirects() ) {
			return $yoast;
		}

		return new self();
	}
}
