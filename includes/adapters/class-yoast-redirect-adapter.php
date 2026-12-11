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
		$manager = $this->get_redirect_manager();
		if ( null !== $manager && method_exists( $manager, 'get_redirects' ) ) {
			try {
				$redirects = $manager->get_redirects();
				if ( is_array( $redirects ) ) {
					$out   = [];
					$count = 0;
					foreach ( $redirects as $idx => $redirect ) {
						if ( ! is_object( $redirect ) || ! method_exists( $redirect, 'get_origin' ) ) {
							continue;
						}
						$origin = ltrim( (string) $redirect->get_origin(), '/' );
						if ( '' === $origin ) {
							continue;
						}
						$target = method_exists( $redirect, 'get_target' ) ? trim( (string) $redirect->get_target() ) : '';
						$type   = method_exists( $redirect, 'get_type' ) ? (int) $redirect->get_type() : 301;
						$out[]  = [
							'id'          => $origin,
							'patterns'    => [ '/' . $origin ],
							'url_to'      => $target,
							'header_code' => $type,
						];
						$count++;
						if ( $count >= $limit ) {
							break;
						}
					}
					return $out;
				}
			} catch ( \Throwable $e ) {
				// Fallback to option storage below if Yoast manager throws unexpectedly.
			}
		}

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
		$header_code = (int) ( $payload['header_code'] ?? 301 );
		$target_url  = 410 === $header_code ? '' : esc_url_raw( (string) ( $payload['target_url'] ?? '' ) );

		if ( '' === $origin ) {
			return new WP_Error( 'mcp_invalid_redirect', 'Empty source_uri for Yoast redirect.' );
		}

		$manager = $this->get_redirect_manager();
		if ( null !== $manager && method_exists( $manager, 'create_redirect' ) && class_exists( '\\WPSEO_Redirect' ) ) {
			try {
				$redirect = new \WPSEO_Redirect( $origin, $target_url, $header_code, 'plain' );
				$created  = (bool) $manager->create_redirect( $redirect );
				if ( ! $created ) {
					return new WP_Error(
						'mcp_yoast_redirect_failed',
						'WPSEO_Redirect_Manager rejected the redirect (duplicate or invalid rule).'
					);
				}
				return $origin;
			} catch ( \Throwable $e ) {
				return new WP_Error( 'mcp_yoast_redirect_failed', $e->getMessage() );
			}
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

		$manager = $this->get_redirect_manager();
		if ( null !== $manager && method_exists( $manager, 'get_redirects' ) && method_exists( $manager, 'delete_redirects' ) ) {
			try {
				$redirects = $manager->get_redirects();
				if ( is_array( $redirects ) ) {
					foreach ( $redirects as $redirect ) {
						if ( is_object( $redirect ) && method_exists( $redirect, 'get_origin' ) && ltrim( (string) $redirect->get_origin(), '/' ) === $needle ) {
							return (bool) $manager->delete_redirects( [ $redirect ] );
						}
					}
					return false;
				}
			} catch ( \Throwable $e ) {
				return false;
			}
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

	/**
	 * دریافت نمونه رسمی WPSEO_Redirect_Manager در صورت نصب و فعال بودن Yoast SEO Premium.
	 */
	private function get_redirect_manager(): ?object {
		if ( ! class_exists( '\\WPSEO_Redirect_Manager' ) || ! class_exists( '\\WPSEO_Redirect' ) ) {
			return null;
		}

		try {
			return new \WPSEO_Redirect_Manager( 'plain' );
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
