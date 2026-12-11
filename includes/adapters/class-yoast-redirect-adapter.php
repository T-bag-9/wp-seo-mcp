<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Yoast_Redirect_Adapter implements Redirect_Adapter_Interface {

	private const OPTION_KEY = 'wpseo-premium-redirects-base';

	public function get_provider_name(): string {
		return 'yoast_premium';
	}

	public function supports_404_logs(): bool {
		return false;
	}

	public function get_404_logs( int $limit ): array {
		return [];
	}

	public function supports_redirects(): bool {
		return defined( 'WPSEO_PREMIUM_VERSION' )
			|| class_exists( 'WPSEO_Redirect_Manager' )
			|| false !== get_option( self::OPTION_KEY, false );
	}

	public function get_active_redirects( int $limit = 200 ): array {
		$rules = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $rules ) ) {
			return [];
		}

		$out   = [];
		$count = 0;
		foreach ( $rules as $idx => $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['origin'] ) ) {
				continue;
			}
			$out[] = [
				'id'          => (string) ( $rule['origin'] ?? $idx ),
				'patterns'    => [ '/' . ltrim( (string) $rule['origin'], '/' ) ],
				'url_to'      => trim( (string) ( $rule['url'] ?? '' ) ),
				'header_code' => (int) ( $rule['type'] ?? 301 ),
			];
			$count++;
			if ( $count >= $limit ) {
				break;
			}
		}

		return $out;
	}

	public function redirect_exists( string $source_uri ): bool {
		$needle = trim( $source_uri, '/' );
		if ( '' === $needle ) {
			return false;
		}

		foreach ( $this->get_active_redirects( 500 ) as $rule ) {
			foreach ( $rule['patterns'] as $pattern ) {
				if ( trim( $pattern, '/' ) === $needle ) {
					return true;
				}
			}
		}

		return false;
	}

	public function insert_redirect( array $payload ) {
		if ( ! $this->supports_redirects() ) {
			return new WP_Error( 'mcp_yoast_premium_missing', 'Yoast SEO Premium redirects storage is not active.' );
		}

		$origin      = ltrim( (string) ( $payload['source_uri'] ?? '' ), '/' );
		$target_url  = esc_url_raw( (string) ( $payload['target_url'] ?? '' ) );
		$header_code = (int) ( $payload['header_code'] ?? 301 );

		if ( '' === $origin ) {
			return new WP_Error( 'mcp_invalid_redirect', 'Empty source_uri for Yoast redirect.' );
		}

		$rules = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $rules ) ) {
			$rules = [];
		}

		$rules[] = [
			'origin' => $origin,
			'url'    => $target_url,
			'type'   => $header_code,
			'format' => 'plain',
		];

		update_option( self::OPTION_KEY, array_values( $rules ) );

		return $origin;
	}

	public function rollback_redirect( string $redirect_ref ): bool {
		$needle = ltrim( trim( $redirect_ref ), '/' );
		if ( '' === $needle ) {
			return false;
		}

		$rules = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $rules ) ) {
			return false;
		}

		$filtered = [];
		$removed  = false;
		foreach ( $rules as $rule ) {
			if ( is_array( $rule ) && ltrim( (string) ( $rule['origin'] ?? '' ), '/' ) === $needle && ! $removed ) {
				$removed = true;
				continue;
			}
			$filtered[] = $rule;
		}

		if ( ! $removed ) {
			return false;
		}

		update_option( self::OPTION_KEY, array_values( $filtered ) );
		return true;
	}
}
