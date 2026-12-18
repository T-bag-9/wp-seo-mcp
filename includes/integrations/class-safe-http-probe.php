<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared SSRF-hardened, DNS-pinned HTTP probe with bounded shared-hosting deadlines
 * and explicit outcome classification (ok, cached_hit, waf_challenged, loopback_blocked,
 * ssrf_blocked, http_error, network_error).
 */
class Safe_HTTP_Probe {

	public const STATE_OK               = 'ok';
	public const STATE_CACHED_HIT       = 'cached_hit';
	public const STATE_WAF_CHALLENGED   = 'waf_challenged';
	public const STATE_LOOPBACK_BLOCKED = 'loopback_blocked';
	public const STATE_SSRF_BLOCKED     = 'ssrf_blocked';
	public const STATE_HTTP_ERROR       = 'http_error';
	public const STATE_NETWORK_ERROR    = 'network_error';

	public const DEFAULT_TIMEOUT_SEC = 5;
	public const MAX_TIMEOUT_SEC     = 8;
	public const DEFAULT_MAX_BYTES   = 524288;  // 512 KB
	public const MAX_RESPONSE_BYTES  = 2097152; // 2 MB

	/**
	 * Execute a safe, DNS-pinned HTTP probe against a target URL.
	 *
	 * @param array<string, mixed> $options {
	 *     @type string $method              GET or HEAD (default: GET).
	 *     @type int    $timeout             Timeout in seconds (1..8, default: 5).
	 *     @type int    $limit_response_size Max response bytes (1024..2097152, default: 524288).
	 *     @type bool   $same_site_only      Restrict target strictly to site host (default: false).
	 *     @type bool   $https_only          Restrict target to HTTPS scheme (default: false).
	 *     @type int    $follow_redirects    Max SSRF-checked redirect hops (0..3, default: 0).
	 *     @type bool   $include_body        Include response body in returned array (default: false).
	 *     @type array  $headers             Additional HTTP request headers.
	 * }
	 * @return array<string, mixed>
	 */
	public static function probe( string $url, array $options = [] ): array {
		$clean_url        = trim( $url );
		$method           = strtoupper( (string) ( $options['method'] ?? 'GET' ) );
		$method           = 'HEAD' === $method ? 'HEAD' : 'GET';
		$timeout          = max( 1, min( self::MAX_TIMEOUT_SEC, (int) ( $options['timeout'] ?? self::DEFAULT_TIMEOUT_SEC ) ) );
		$max_bytes        = max( 1024, min( self::MAX_RESPONSE_BYTES, (int) ( $options['limit_response_size'] ?? self::DEFAULT_MAX_BYTES ) ) );
		$same_site_only   = ! empty( $options['same_site_only'] );
		$https_only       = ! empty( $options['https_only'] );
		$follow_redirects = max( 0, min( 3, (int) ( $options['follow_redirects'] ?? 0 ) ) );
		$include_body     = ! empty( $options['include_body'] );
		$extra_headers    = isset( $options['headers'] ) && is_array( $options['headers'] ) ? $options['headers'] : [];

		$site_host    = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$current_url  = $clean_url;
		$is_same_site = self::host_matches_site( $clean_url, $site_host );
		$started_at   = microtime( true );

		if ( '' === $clean_url ) {
			return self::build_result( self::STATE_SSRF_BLOCKED, $clean_url, 0, 0, [], '', 0, 'Empty target URL.' );
		}

		if ( $same_site_only && ! $is_same_site ) {
			return self::build_result( self::STATE_SSRF_BLOCKED, $clean_url, 0, 0, [], '', 0, 'Target URL does not match site host.' );
		}

		$hops_taken = 0;
		for ( $hop = 0; $hop <= $follow_redirects; $hop++ ) {
			$resolved = null;
			if ( class_exists( Webhook_Dispatcher::class ) ) {
				$resolved = Webhook_Dispatcher::resolve_safe_public_url( $current_url, $https_only, $site_host );
				if ( null === $resolved ) {
					$elapsed = (int) round( ( microtime( true ) - $started_at ) * 1000 );
					return self::build_result( self::STATE_SSRF_BLOCKED, $current_url, 0, $elapsed, [], '', 0, 'Target URL blocked by SSRF protection.', $hops_taken );
				}
			} elseif ( ! self::basic_url_is_safe( $current_url, $https_only, $site_host ) ) {
				$elapsed = (int) round( ( microtime( true ) - $started_at ) * 1000 );
				return self::build_result( self::STATE_SSRF_BLOCKED, $current_url, 0, $elapsed, [], '', 0, 'Target URL blocked by SSRF protection.', $hops_taken );
			}

			$req_args = [
				'timeout'             => $timeout,
				'redirection'         => 0,
				'limit_response_size' => $max_bytes,
				'reject_unsafe_urls'  => true,
				'user-agent'          => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '5.0.0' ),
				'headers'             => $extra_headers,
			];

			$caller = static function () use ( $method, $current_url, $req_args ) {
				if ( 'HEAD' === $method && function_exists( 'wp_safe_remote_head' ) ) {
					return wp_safe_remote_head( $current_url, $req_args );
				}
				return wp_safe_remote_get( $current_url, $req_args );
			};

			$res = ( null !== $resolved && class_exists( Webhook_Dispatcher::class ) )
				? Webhook_Dispatcher::execute_with_pinned_dns( $resolved, $caller )
				: $caller();

			$elapsed = (int) round( ( microtime( true ) - $started_at ) * 1000 );

			if ( is_wp_error( $res ) ) {
				$err_msg = (string) $res->get_error_message();
				$state   = ( $same_site_only || $is_same_site ) ? self::STATE_LOOPBACK_BLOCKED : self::STATE_NETWORK_ERROR;
				return self::build_result( $state, $current_url, 0, $elapsed, [], '', 0, $err_msg, $hops_taken );
			}

			$code    = (int) wp_remote_retrieve_response_code( $res );
			$headers = self::normalize_headers( $res );
			$body    = (string) wp_remote_retrieve_body( $res );
			$bytes   = strlen( $body );

			if ( in_array( $code, [ 301, 302, 303, 307, 308 ], true ) && $hop < $follow_redirects ) {
				$loc = trim( (string) ( $headers['location'] ?? '' ) );
				if ( '' !== $loc ) {
					if ( str_starts_with( $loc, '/' ) && ! str_starts_with( $loc, '//' ) ) {
						$p   = wp_parse_url( $current_url );
						$loc = (string) ( $p['scheme'] ?? 'https' ) . '://' . (string) ( $p['host'] ?? '' ) . $loc;
					}
					if ( $same_site_only && ! self::host_matches_site( $loc, $site_host ) ) {
						return self::build_result( self::STATE_SSRF_BLOCKED, $loc, $code, $elapsed, $headers, '', $bytes, 'Redirect leaves site host.', $hops_taken );
					}
					$current_url = $loc;
					$hops_taken++;
					continue;
				}
			}

			$waf_sig = self::detect_waf_challenge( $code, $headers, $body );
			if ( '' !== $waf_sig ) {
				return self::build_result(
					self::STATE_WAF_CHALLENGED,
					$current_url,
					$code,
					$elapsed,
					$headers,
					$include_body ? $body : '',
					$bytes,
					sprintf( 'WAF or bot challenge detected (%s).', $waf_sig ),
					$hops_taken,
					false,
					'',
					$waf_sig
				);
			}

			$cache_info = self::detect_cache_hit( $headers );

			if ( $code >= 200 && $code < 300 ) {
				$state = $cache_info['hit'] ? self::STATE_CACHED_HIT : self::STATE_OK;
				return self::build_result(
					$state,
					$current_url,
					$code,
					$elapsed,
					$headers,
					$include_body ? $body : '',
					$bytes,
					'',
					$hops_taken,
					$cache_info['hit'],
					$cache_info['header']
				);
			}

			if ( $code >= 300 && $code < 400 ) {
				return self::build_result(
					self::STATE_OK,
					$current_url,
					$code,
					$elapsed,
					$headers,
					$include_body ? $body : '',
					$bytes,
					'',
					$hops_taken,
					$cache_info['hit'],
					$cache_info['header']
				);
			}

			return self::build_result(
				self::STATE_HTTP_ERROR,
				$current_url,
				$code,
				$elapsed,
				$headers,
				$include_body ? $body : '',
				$bytes,
				sprintf( 'HTTP error %d.', $code ),
				$hops_taken,
				$cache_info['hit'],
				$cache_info['header']
			);
		}

		$elapsed = (int) round( ( microtime( true ) - $started_at ) * 1000 );
		return self::build_result( self::STATE_HTTP_ERROR, $current_url, 0, $elapsed, [], '', 0, 'Maximum redirect hops exceeded.', $hops_taken );
	}

	/**
	 * Detect Cloudflare, ArvanCloud, Imunify360, ModSecurity, or Sucuri challenge responses.
	 *
	 * @param array<string, string> $headers
	 */
	public static function detect_waf_challenge( int $code, array $headers, string $body ): string {
		$cf_mitigated = strtolower( (string) ( $headers['cf-mitigated'] ?? '' ) );
		if ( '' !== $cf_mitigated && false !== strpos( $cf_mitigated, 'challenge' ) ) {
			return 'cloudflare_challenge';
		}

		if ( isset( $headers['x-imunify360-captcha'] ) || isset( $headers['x-i360-challenge'] ) ) {
			return 'imunify360_challenge';
		}

		if ( isset( $headers['ar-challenge'] ) || ( isset( $headers['ar-poweredby'] ) && in_array( $code, [ 403, 429, 503 ], true ) ) ) {
			return 'arvancloud_waf';
		}

		if ( in_array( $code, [ 403, 429, 503 ], true ) ) {
			$snippet = substr( $body, 0, 8192 );
			if ( preg_match( '/Just a moment\.\.\.|cf-browser-verification|challenge-platform|Attention Required!\s*\|\s*Cloudflare/i', $snippet ) ) {
				return 'cloudflare_challenge';
			}
			if ( preg_match( '/arvancloud|ar-captcha|تایید امنیتی آروان/iu', $snippet ) ) {
				return 'arvancloud_waf';
			}
			if ( preg_match( '/Mod_Security|ModSecurity|Imunify360|Access Denied - Sucuri|Sucuri WebSite Firewall/i', $snippet ) ) {
				return 'waf_block';
			}
		}

		return '';
	}

	/**
	 * Inspect standard CDN and WordPress page-cache headers to detect a cache hit.
	 *
	 * @param array<string, string> $headers
	 * @return array{hit: bool, header: string}
	 */
	public static function detect_cache_hit( array $headers ): array {
		$hit_headers = [
			'x-litespeed-cache',
			'cf-cache-status',
			'x-cache',
			'x-cache-status',
			'x-fastcgi-cache',
			'x-proxy-cache',
			'x-sg-cache',
			'x-breeze-cache',
			'x-flying-press-cache',
			'x-rocket-nginx-serving-static',
			'x-kinsta-cache',
			'ar-cache-status',
		];

		foreach ( $hit_headers as $hk ) {
			if ( ! isset( $headers[ $hk ] ) ) {
				continue;
			}
			$val = strtolower( trim( $headers[ $hk ] ) );
			if ( 'hit' === $val || 'yes' === $val || str_starts_with( $val, 'hit' ) || false !== strpos( $val, 'hit from' ) ) {
				return [
					'hit'    => true,
					'header' => $hk . ': ' . $headers[ $hk ],
				];
			}
		}

		if ( isset( $headers['age'] ) && is_numeric( $headers['age'] ) && (int) $headers['age'] > 0 ) {
			return [
				'hit'    => true,
				'header' => 'age: ' . $headers['age'],
			];
		}

		return [
			'hit'    => false,
			'header' => '',
		];
	}

	/**
	 * Normalize WP HTTP response headers into a lowercase associative array.
	 *
	 * @param mixed $response
	 * @return array<string, string>
	 */
	public static function normalize_headers( $response ): array {
		$raw = [];
		if ( function_exists( 'wp_remote_retrieve_headers' ) ) {
			$retrieved = wp_remote_retrieve_headers( $response );
			if ( is_array( $retrieved ) ) {
				$raw = $retrieved;
			} elseif ( is_object( $retrieved ) && method_exists( $retrieved, 'getAll' ) ) {
				$raw = (array) $retrieved->getAll();
			} elseif ( $retrieved instanceof \Traversable ) {
				foreach ( $retrieved as $k => $v ) {
					$raw[ $k ] = $v;
				}
			}
		} elseif ( is_array( $response ) && isset( $response['headers'] ) && is_array( $response['headers'] ) ) {
			$raw = $response['headers'];
		}

		$out = [];
		foreach ( $raw as $k => $v ) {
			$lk = strtolower( trim( (string) $k ) );
			if ( '' === $lk ) {
				continue;
			}
			$out[ $lk ] = is_array( $v ) ? implode( ', ', array_map( 'strval', $v ) ) : trim( (string) $v );
		}

		return $out;
	}

	private static function host_matches_site( string $url, string $site_host ): bool {
		if ( '' === $site_host ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return '' !== $host && $host === $site_host;
	}

	private static function basic_url_is_safe( string $url, bool $https_only, string $site_host ): bool {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( $https_only && 'https' !== $scheme ) {
			return false;
		}
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return false;
		}
		$host = strtolower( trim( (string) $parsed['host'], '[]' ) );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) ) {
			return false;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return '' === $site_host || $host === $site_host || ! str_starts_with( $host, '127.' );
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	private static function build_result(
		string $state,
		string $final_url,
		int $http_status,
		int $elapsed_ms,
		array $headers,
		string $body,
		int $body_bytes,
		string $error,
		int $hops = 0,
		bool $cache_hit = false,
		string $cache_header = '',
		string $waf_signature = ''
	): array {
		return [
			'state'         => $state,
			'ok'            => in_array( $state, [ self::STATE_OK, self::STATE_CACHED_HIT ], true ),
			'http_status'   => $http_status,
			'elapsed_ms'    => $elapsed_ms,
			'final_url'     => $final_url,
			'hops'          => $hops,
			'headers'       => $headers,
			'cache_hit'     => $cache_hit,
			'cache_header'  => $cache_header,
			'waf_signature' => $waf_signature,
			'body_bytes'    => $body_bytes,
			'body'          => $body,
			'error'         => $error,
		];
	}
}
