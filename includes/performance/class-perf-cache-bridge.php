<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Performance;

use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\MCP\Finding_Formatter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cache-plugin stack detector, read-only configuration advisor, TTFB/WooCommerce probe,
 * and debounced post-mutation cache purge bridge.
 */
class Perf_Cache_Bridge {

	public const BULK_PURGE_THRESHOLD = 20;

	/** @var array<int, true> */
	private static array $queued_post_ids = [];

	private static bool $hooks_registered = false;

	/**
	 * Register debounced post-mutation cache purge hooks (only when performance module is opted in).
	 */
	public static function register_debounced_hooks(): void {
		if ( self::$hooks_registered ) {
			return;
		}
		self::$hooks_registered = true;

		if ( function_exists( 'add_action' ) ) {
			add_action( 'wp_seo_mcp_mutation_applied', [ self::class, 'on_mutation_applied' ], 20, 1 );
			add_action( 'shutdown', [ self::class, 'flush_debounced_purges' ], 20 );
		}
	}

	/**
	 * Hook callback for wp_seo_mcp_mutation_applied.
	 *
	 * @param mixed $post_id_or_payload
	 */
	public static function on_mutation_applied( $post_id_or_payload ): void {
		$post_id = 0;
		if ( is_numeric( $post_id_or_payload ) ) {
			$post_id = (int) $post_id_or_payload;
		} elseif ( is_array( $post_id_or_payload ) && isset( $post_id_or_payload['post_id'] ) ) {
			$post_id = (int) $post_id_or_payload['post_id'];
		}
		if ( $post_id > 0 ) {
			self::queue_post_purge( $post_id );
		}
	}

	public static function queue_post_purge( int $post_id ): void {
		if ( $post_id > 0 ) {
			self::$queued_post_ids[ $post_id ] = true;
		}
	}

	/**
	 * @return int[]
	 */
	public static function get_queued_post_ids(): array {
		return array_keys( self::$queued_post_ids );
	}

	public static function reset_debounced_state(): void {
		self::$queued_post_ids  = [];
		self::$hooks_registered = false;
	}

	/**
	 * Flush all queued post purges once (collapsing >20 unique posts into a single domain purge).
	 *
	 * @return array<string, mixed>
	 */
	public static function flush_debounced_purges(): array {
		$post_ids              = array_keys( self::$queued_post_ids );
		self::$queued_post_ids = [];

		if ( empty( $post_ids ) ) {
			return [
				'flushed'                 => false,
				'mode'                    => 'none',
				'post_count'              => 0,
				'purged_targets'          => [],
				'cloudflare_batched_urls' => 0,
			];
		}

		if ( count( $post_ids ) > self::BULK_PURGE_THRESHOLD ) {
			self::purge_all_caches();
			return [
				'flushed'                 => true,
				'mode'                    => 'domain_purge',
				'post_count'              => count( $post_ids ),
				'purged_targets'          => [ 'all' ],
				'cloudflare_batched_urls' => 0,
			];
		}

		$cf_urls = [];
		foreach ( $post_ids as $pid ) {
			$pid = (int) $pid;
			self::purge_single_post( $pid, false );
			$permalink = function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : '';
			if ( '' !== $permalink ) {
				$cf_urls[] = $permalink;
			}
		}

		$cf_urls = array_values( array_unique( $cf_urls ) );
		if ( ! empty( $cf_urls ) && class_exists( Cloudflare_BYOK_Client::class ) && Cloudflare_BYOK_Client::is_enabled() ) {
			( new Cloudflare_BYOK_Client() )->purge_urls( $cf_urls );
		}

		return [
			'flushed'                 => true,
			'mode'                    => 'per_post',
			'post_count'              => count( $post_ids ),
			'purged_targets'          => $post_ids,
			'cloudflare_batched_urls' => count( $cf_urls ),
		];
	}

	/**
	 * Detect active page-cache and optimization plugins plus WP_CACHE drop-in state.
	 *
	 * @return array<string, mixed>
	 */
	public function detect_cache_stack(): array {
		$page_caches = [];
		$cdn_proxies = [];

		if ( defined( 'LSCWP_V' ) ) {
			$page_caches[] = 'litespeed_cache';
		}
		if ( defined( 'WP_ROCKET_VERSION' ) ) {
			$page_caches[] = 'wp_rocket';
		}
		if ( defined( 'FLYING_PRESS_VERSION' ) ) {
			$page_caches[] = 'flyingpress';
		}
		if ( defined( 'W3TC' ) ) {
			$page_caches[] = 'w3_total_cache';
		}
		if ( defined( 'WPCACHEHOME' ) ) {
			$page_caches[] = 'wp_super_cache';
		}
		if ( defined( 'BREEZE_VERSION' ) ) {
			$page_caches[] = 'breeze';
		}
		if ( defined( 'SG_CachePress' ) || class_exists( 'SiteGround_Optimizer\\Supercacher\\Supercacher', false ) ) {
			$page_caches[] = 'sg_optimizer';
		}
		if ( defined( 'NITROPACK_VERSION' ) ) {
			$page_caches[] = 'nitropack';
		}
		if ( defined( 'CLOUDFLARE_PLUGIN_DIR' ) || class_exists( 'CF\\WordPress\\Hooks', false ) ) {
			$cdn_proxies[] = 'cloudflare';
		}

		$wp_cache_const = defined( 'WP_CACHE' ) && (bool) WP_CACHE;
		$advanced_cache = defined( 'WP_CONTENT_DIR' ) && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' );

		$findings = [];
		if ( count( $page_caches ) > 1 ) {
			$findings[] = Finding_Formatter::make(
				'perf-cache-multi-conflict',
				'multiple_page_cache_plugins_conflict',
				'high',
				0.95,
				[],
				[ 'active_page_caches' => $page_caches ],
				[ 'summary' => 'Multiple full-page cache plugins are active simultaneously (' . implode( ', ', $page_caches ) . '). Keep only one page cache active to prevent stale HTML and double-optimization.' ],
				false
			);
		}

		return [
			'active_page_caches'     => $page_caches,
			'active_cdn_proxies'     => $cdn_proxies,
			'wp_cache_enabled'       => $wp_cache_const,
			'advanced_cache_present' => $advanced_cache,
			'conflict_detected'      => count( $page_caches ) > 1,
			'findings'               => $findings,
		];
	}

	/**
	 * Read-only advisor inspecting LiteSpeed Cache, WP Rocket, and FlyingPress options.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_cache_config_translator(): array {
		$stack       = $this->detect_cache_stack();
		$findings    = $stack['findings'];
		$diffs       = [];
		$woo_active  = self::is_woocommerce_active();

		// 1. LiteSpeed Cache
		if ( in_array( 'litespeed_cache', $stack['active_page_caches'], true ) || false !== get_option( 'litespeed.conf.optm-js_comb', false ) ) {
			$js_comb  = (bool) get_option( 'litespeed.conf.optm-js_comb', false );
			$css_comb = (bool) get_option( 'litespeed.conf.optm-css_comb', false );
			$js_delay = (int) get_option( 'litespeed.conf.optm-js_delay', 0 );
			$js_exc   = $this->normalize_lines( get_option( 'litespeed.conf.optm-js_exc', [] ) );
			$uri_exc  = $this->normalize_lines( get_option( 'litespeed.conf.cache-exc', [] ) );

			if ( $js_comb || $css_comb ) {
				$diffs[] = [
					'plugin'         => 'litespeed_cache',
					'setting'        => $js_comb ? 'optm-js_comb / optm-css_comb' : 'optm-css_comb',
					'current'        => 'enabled',
					'recommended'    => 'disabled',
					'reason'         => 'JS/CSS combination hurts HTTP/2+ multiplexing and frequently breaks Elementor/WoodMart.',
				];
				$findings[] = Finding_Formatter::make(
					'perf-lscwp-combine',
					'cache_asset_combine_enabled',
					'medium',
					0.9,
					[],
					[ 'plugin' => 'litespeed_cache', 'js_comb' => $js_comb, 'css_comb' => $css_comb ],
					[ 'summary' => 'Disable JS/CSS Combine in LiteSpeed Cache -> Page Optimization on HTTP/2+ hosts.' ],
					true
				);
			}

			if ( $js_delay > 0 && ! $this->has_safe_delay_exclusions( $js_exc, $woo_active ) ) {
				$diffs[] = [
					'plugin'      => 'litespeed_cache',
					'setting'     => 'optm-js_exc',
					'current'     => $js_exc,
					'recommended' => array_values( array_unique( array_merge( $js_exc, [ 'elementor-frontend', 'wc-add-to-cart', 'wc-checkout' ] ) ) ),
					'reason'      => 'Delay JS is active without Elementor/WooCommerce core script exclusions.',
				];
				$findings[] = Finding_Formatter::make(
					'perf-lscwp-delay-js',
					'cache_delay_js_missing_exclusions',
					'high',
					0.85,
					[],
					[ 'plugin' => 'litespeed_cache', 'optm-js_exc' => $js_exc ],
					[ 'summary' => 'Add Elementor and WooCommerce core scripts to LiteSpeed Cache JS Excludes when Delay JS is enabled.' ],
					true
				);
			}

			if ( $woo_active && ! $this->has_woo_uri_exclusions( $uri_exc ) ) {
				$diffs[] = [
					'plugin'      => 'litespeed_cache',
					'setting'     => 'cache-exc',
					'current'     => $uri_exc,
					'recommended' => array_values( array_unique( array_merge( $uri_exc, [ '/cart', '/checkout', '/my-account' ] ) ) ),
					'reason'      => 'WooCommerce transactional URIs should be explicitly excluded from page cache.',
				];
				$findings[] = Finding_Formatter::make(
					'perf-lscwp-woo-exc',
					'cache_missing_woocommerce_exclusions',
					'high',
					0.9,
					[],
					[ 'plugin' => 'litespeed_cache', 'cache-exc' => $uri_exc ],
					[ 'summary' => 'Ensure /cart, /checkout, and /my-account are excluded in LiteSpeed Cache -> Cache -> Excludes.' ],
					true
				);
			}
		}

		// 2. WP Rocket
		$rocket = get_option( 'wp_rocket_settings', [] );
		if ( in_array( 'wp_rocket', $stack['active_page_caches'], true ) || ( is_array( $rocket ) && ! empty( $rocket ) ) ) {
			$rocket   = is_array( $rocket ) ? $rocket : [];
			$js_comb  = ! empty( $rocket['minify_concatenate_js'] );
			$css_comb = ! empty( $rocket['minify_concatenate_css'] );
			$delay_js = ! empty( $rocket['delay_js'] );
			$js_exc   = $this->normalize_lines( $rocket['delay_js_exclusions'] ?? [] );
			$uri_exc  = $this->normalize_lines( $rocket['cache_reject_uri'] ?? [] );

			if ( $js_comb || $css_comb ) {
				$diffs[] = [
					'plugin'      => 'wp_rocket',
					'setting'     => 'minify_concatenate_js / minify_concatenate_css',
					'current'     => 'enabled',
					'recommended' => 'disabled',
					'reason'      => 'Concatenation is counterproductive on HTTP/2+ and risks Elementor/WoodMart script order breakage.',
				];
				$findings[] = Finding_Formatter::make(
					'perf-rocket-combine',
					'cache_asset_combine_enabled',
					'medium',
					0.9,
					[],
					[ 'plugin' => 'wp_rocket', 'minify_concatenate_js' => $js_comb, 'minify_concatenate_css' => $css_comb ],
					[ 'summary' => 'Disable Combine CSS/JS in WP Rocket -> File Optimization.' ],
					true
				);
			}

			if ( $delay_js && ! $this->has_safe_delay_exclusions( $js_exc, $woo_active ) ) {
				$diffs[] = [
					'plugin'      => 'wp_rocket',
					'setting'     => 'delay_js_exclusions',
					'current'     => $js_exc,
					'recommended' => array_values( array_unique( array_merge( $js_exc, [ 'elementor-frontend', 'wc-add-to-cart', 'wc-checkout' ] ) ) ),
					'reason'      => 'Delay JS enabled without Elementor/WooCommerce safe exclusions.',
				];
				$findings[] = Finding_Formatter::make(
					'perf-rocket-delay-js',
					'cache_delay_js_missing_exclusions',
					'high',
					0.85,
					[],
					[ 'plugin' => 'wp_rocket', 'delay_js_exclusions' => $js_exc ],
					[ 'summary' => 'Add Elementor and WooCommerce scripts to WP Rocket Delay JS exclusions.' ],
					true
				);
			}

			if ( $woo_active && ! $this->has_woo_uri_exclusions( $uri_exc ) ) {
				$diffs[] = [
					'plugin'      => 'wp_rocket',
					'setting'     => 'cache_reject_uri',
					'current'     => $uri_exc,
					'recommended' => array_values( array_unique( array_merge( $uri_exc, [ '/cart/(.*)', '/checkout/(.*)', '/my-account/(.*)' ] ) ) ),
					'reason'      => 'Explicit WooCommerce transactional URI exclusions are missing from cache_reject_uri.',
				];
				$findings[] = Finding_Formatter::make(
					'perf-rocket-woo-exc',
					'cache_missing_woocommerce_exclusions',
					'high',
					0.9,
					[],
					[ 'plugin' => 'wp_rocket', 'cache_reject_uri' => $uri_exc ],
					[ 'summary' => 'Exclude /cart/, /checkout/, and /my-account/ in WP Rocket -> Advanced Rules -> Never Cache URL(s).' ],
					true
				);
			}
		}

		// 3. FlyingPress
		$fp = get_option( 'flying_press_settings', [] );
		if ( in_array( 'flyingpress', $stack['active_page_caches'], true ) || ( is_array( $fp ) && ! empty( $fp ) ) ) {
			$fp       = is_array( $fp ) ? $fp : [];
			$js_delay = ! empty( $fp['js_delay'] );
			$js_exc   = $this->normalize_lines( $fp['js_delay_excludes'] ?? [] );
			$uri_exc  = $this->normalize_lines( $fp['cache_ignore_urls'] ?? [] );

			if ( $js_delay && ! $this->has_safe_delay_exclusions( $js_exc, $woo_active ) ) {
				$diffs[] = [
					'plugin'      => 'flyingpress',
					'setting'     => 'js_delay_excludes',
					'current'     => $js_exc,
					'recommended' => array_values( array_unique( array_merge( $js_exc, [ 'elementor-frontend', 'wc-add-to-cart', 'wc-checkout' ] ) ) ),
					'reason'      => 'FlyingPress Delay JS enabled without Elementor/WooCommerce exclusions.',
				];
				$findings[] = Finding_Formatter::make(
					'perf-fp-delay-js',
					'cache_delay_js_missing_exclusions',
					'high',
					0.85,
					[],
					[ 'plugin' => 'flyingpress', 'js_delay_excludes' => $js_exc ],
					[ 'summary' => 'Add Elementor and WooCommerce exclusions to FlyingPress JS Delay settings.' ],
					true
				);
			}
			if ( $woo_active && ! $this->has_woo_uri_exclusions( $uri_exc ) ) {
				$diffs[] = [
					'plugin'      => 'flyingpress',
					'setting'     => 'cache_ignore_urls',
					'current'     => $uri_exc,
					'recommended' => array_values( array_unique( array_merge( $uri_exc, [ '/cart', '/checkout', '/my-account' ] ) ) ),
					'reason'      => 'Explicit WooCommerce transactional URI exclusions are missing.',
				];
				$findings[] = Finding_Formatter::make(
					'perf-fp-woo-exc',
					'cache_missing_woocommerce_exclusions',
					'high',
					0.9,
					[],
					[ 'plugin' => 'flyingpress', 'cache_ignore_urls' => $uri_exc ],
					[ 'summary' => 'Exclude /cart, /checkout, and /my-account in FlyingPress -> Cache -> Exclude URLs.' ],
					true
				);
			}
		}

		return [
			'cache_stack'              => $stack,
			'recommended_config_diffs' => $diffs,
			'findings'                 => $findings,
		];
	}

	/**
	 * Probe a same-site URL for TTFB, cache hit status, compression, HTTP/3 hint, and Cache-Control.
	 *
	 * @return array<string, mixed>
	 */
	public function probe_ttfb_and_cache( string $url ): array {
		$probe         = Safe_HTTP_Probe::probe( $url, [ 'same_site_only' => true, 'timeout' => 5 ] );
		$headers       = is_array( $probe['headers'] ?? null ) ? $probe['headers'] : [];
		$encoding      = strtolower( (string) ( $headers['content-encoding'] ?? '' ) );
		$alt_svc       = strtolower( (string) ( $headers['alt-svc'] ?? '' ) );
		$cache_control = (string) ( $headers['cache-control'] ?? '' );

		$compression = 'none';
		if ( str_contains( $encoding, 'br' ) ) {
			$compression = 'br';
		} elseif ( str_contains( $encoding, 'gzip' ) ) {
			$compression = 'gzip';
		} elseif ( '' !== $encoding ) {
			$compression = $encoding;
		}

		$http3_hint = '' !== $alt_svc && ( str_contains( $alt_svc, 'h3=' ) || str_contains( $alt_svc, 'h3-' ) );
		$findings   = [];

		if ( $probe['ok'] && (int) $probe['elapsed_ms'] > 800 && empty( $probe['cache_hit'] ) ) {
			$findings[] = Finding_Formatter::make(
				'perf-ttfb-slow-uncached',
				'high_ttfb_uncached_response',
				'high',
				0.9,
				[ $url ],
				[
					'ttfb_ms'      => $probe['elapsed_ms'],
					'cache_hit'    => $probe['cache_hit'],
					'cache_header' => $probe['cache_header'],
				],
				[ 'summary' => 'Uncached TTFB exceeded 800ms. Verify page caching is active and warm for public pages.' ],
				false
			);
		}
		if ( $probe['ok'] && 'none' === $compression && (int) $probe['body_bytes'] > 1024 ) {
			$findings[] = Finding_Formatter::make(
				'perf-ttfb-no-compression',
				'missing_http_compression',
				'medium',
				0.85,
				[ $url ],
				[ 'content_encoding' => $encoding ],
				[ 'summary' => 'Enable Brotli (br) or Gzip compression on the web server/CDN.' ],
				false
			);
		}

		return [
			'url'           => $url,
			'state'         => $probe['state'],
			'ok'            => $probe['ok'],
			'http_status'   => $probe['http_status'],
			'ttfb_ms'       => $probe['elapsed_ms'],
			'cache_hit'     => $probe['cache_hit'],
			'cache_header'  => $probe['cache_header'],
			'compression'   => $compression,
			'http3_hint'    => $http3_hint,
			'cache_control' => $cache_control,
			'body_bytes'    => $probe['body_bytes'],
			'waf_signature' => $probe['waf_signature'],
			'error'         => $probe['error'],
			'findings'      => $findings,
		];
	}

	/**
	 * Verify that WooCommerce Cart, Checkout, and My Account pages are not served from page cache.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_woocommerce_cache_exclusions(): array {
		if ( ! self::is_woocommerce_active() ) {
			return [
				'woocommerce_active' => false,
				'pages'              => [],
				'findings'           => [],
			];
		}

		$targets = [
			'cart'       => $this->resolve_wc_page_url( 'cart', '/cart/' ),
			'checkout'   => $this->resolve_wc_page_url( 'checkout', '/checkout/' ),
			'my_account' => $this->resolve_wc_page_url( 'myaccount', '/my-account/' ),
		];

		$pages    = [];
		$findings = [];

		foreach ( $targets as $key => $url ) {
			$probe         = Safe_HTTP_Probe::probe( $url, [ 'same_site_only' => true, 'timeout' => 5 ] );
			$headers       = is_array( $probe['headers'] ?? null ) ? $probe['headers'] : [];
			$cache_control = strtolower( (string) ( $headers['cache-control'] ?? '' ) );
			$has_no_cache  = str_contains( $cache_control, 'no-cache' ) || str_contains( $cache_control, 'no-store' ) || str_contains( $cache_control, 'private' );

			$status = 'ok';
			if ( Safe_HTTP_Probe::STATE_LOOPBACK_BLOCKED === $probe['state'] ) {
				$status = 'unverified_loopback_blocked';
			} elseif ( Safe_HTTP_Probe::STATE_WAF_CHALLENGED === $probe['state'] ) {
				$status = 'waf_challenged';
			} elseif ( Safe_HTTP_Probe::STATE_CACHED_HIT === $probe['state'] || ( ! empty( $probe['cache_hit'] ) && ! $has_no_cache ) ) {
				$status     = 'cached_danger';
				$findings[] = Finding_Formatter::make(
					'perf-woo-cached-' . $key,
					'woocommerce_transactional_page_cached',
					'critical',
					0.95,
					[ $url ],
					[
						'page_type'     => $key,
						'state'         => $probe['state'],
						'cache_hit'     => $probe['cache_hit'],
						'cache_header'  => $probe['cache_header'],
						'cache_control' => $cache_control,
					],
					[ 'summary' => sprintf( 'WooCommerce %s page (%s) returned a cached HIT. Exclude it immediately from page/CDN cache.', $key, $url ) ],
					false
				);
			}

			$pages[ $key ] = [
				'url'           => $url,
				'status'        => $status,
				'probe_state'   => $probe['state'],
				'cache_hit'     => $probe['cache_hit'],
				'cache_header'  => $probe['cache_header'],
				'cache_control' => $cache_control,
			];
		}

		return [
			'woocommerce_active' => true,
			'pages'              => $pages,
			'findings'           => $findings,
		];
	}

	private static function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce', false ) || function_exists( 'wc_get_page_id' );
	}

	private function resolve_wc_page_url( string $slug, string $fallback_path ): string {
		if ( function_exists( 'wc_get_page_id' ) ) {
			$pid = (int) wc_get_page_id( $slug );
			if ( $pid > 0 ) {
				$link = get_permalink( $pid );
				if ( is_string( $link ) && '' !== $link ) {
					return $link;
				}
			}
		}
		return home_url( $fallback_path );
	}

	/**
	 * @param mixed $raw
	 * @return string[]
	 */
	private function normalize_lines( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/\r\n|\r|\n/', $raw ) ?: [];
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$out = [];
		foreach ( $raw as $item ) {
			$s = trim( (string) $item );
			if ( '' !== $s ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/**
	 * @param string[] $exclusions
	 */
	private function has_safe_delay_exclusions( array $exclusions, bool $woo_active ): bool {
		$joined = strtolower( implode( "\n", $exclusions ) );
		if ( $woo_active && ! str_contains( $joined, 'wc-' ) && ! str_contains( $joined, 'woocommerce' ) ) {
			return false;
		}
		if ( defined( 'ELEMENTOR_VERSION' ) && ! str_contains( $joined, 'elementor' ) ) {
			return false;
		}
		return ! empty( $exclusions );
	}

	/**
	 * @param string[] $uri_exclusions
	 */
	private function has_woo_uri_exclusions( array $uri_exclusions ): bool {
		$joined = strtolower( implode( "\n", $uri_exclusions ) );
		return str_contains( $joined, 'cart' ) && str_contains( $joined, 'checkout' );
	}

	private static function purge_single_post( int $post_id, bool $include_cloudflare = true ): void {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'litespeed_purge_post', $post_id );
		}
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
		}
		if ( function_exists( 'wp_cache_post_change' ) ) {
			wp_cache_post_change( $post_id );
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $post_id );
		}
		$permalink = function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';
		if ( '' !== $permalink ) {
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
				sg_cachepress_purge_cache( $permalink );
			}
			if ( class_exists( 'FlyingPress\\Purge', false ) && method_exists( 'FlyingPress\\Purge', 'purge_url' ) ) {
				\FlyingPress\Purge::purge_url( $permalink );
			}
			if ( $include_cloudflare && class_exists( Cloudflare_BYOK_Client::class ) && Cloudflare_BYOK_Client::is_enabled() ) {
				( new Cloudflare_BYOK_Client() )->purge_urls( [ $permalink ] );
			}
		}
	}

	/**
	 * Public entry point for site-wide page cache purge (e.g. site-wide performance tweak changes).
	 */
	public static function purge_site_cache(): void {
		self::purge_all_caches();
	}

	private static function purge_all_caches(): void {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'litespeed_purge_all' );
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
		if ( class_exists( 'FlyingPress\\Purge', false ) && method_exists( 'FlyingPress\\Purge', 'purge_everything' ) ) {
			\FlyingPress\Purge::purge_everything();
		}
		if ( class_exists( Cloudflare_BYOK_Client::class ) && Cloudflare_BYOK_Client::is_enabled() ) {
			( new Cloudflare_BYOK_Client() )->purge_everything();
		}
	}
}
