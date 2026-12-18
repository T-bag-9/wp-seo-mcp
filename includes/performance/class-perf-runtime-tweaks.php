<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Performance;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opt-in, kill-switch-guarded frontend performance runtime tweaks & Speculation Rules.
 * Zero hooks registered when enable_performance_module=false, WP_SEO_MCP_SAFE_MODE=true,
 * kill_switch=true, or is_admin().
 */
class Perf_Runtime_Tweaks {

	public const OPTION_KEY = 'wp_seo_mcp_perf_tweaks';

	public const PROTECTED_ASSET_HANDLES = [
		'jquery',
		'jquery-core',
		'jquery-migrate',
		'wp-embed',
		'elementor-frontend',
		'elementor-common',
		'elementor-pro-frontend',
		'woocommerce',
		'wc-checkout',
		'wc-add-to-cart',
		'wc-cart',
		'woodmart-theme',
	];

	private const ALLOWED_DEQUEUE_CONTEXTS = [
		'front_page',
		'single_post',
		'page',
		'archive',
		'non_woocommerce',
	];

	private int $lcp_image_counter = 0;

	private const CORE_SPECULATION_EXCLUDES = [
		'/wp-admin/*',
		'/wp-login.php',
		'/wp-json/*',
		'/cart*',
		'/checkout*',
		'/my-account*',
		'/*?*add-to-cart=*',
		'/*?*remove_item=*',
		'/*?*wc-ajax=*',
	];

	public static function get_default_tweaks(): array {
		return [
			'kill_switch'                       => false,
			'disable_emojis'                    => false,
			'disable_oembed_discovery'          => false,
			'disable_dashicons_guests'          => false,
			'wc_disable_cart_fragments_non_shop' => false,
			'speculation_rules_enabled'         => false,
			'speculation_eagerness'             => 'moderate',
			'speculation_mode'                   => 'prefetch',
			'speculation_extra_excludes'         => [],
			'lcp_fix_above_fold'                 => false,
			'lcp_image_preload_url'              => '',
			'disable_elementor_google_fonts'     => false,
			'force_font_display_swap'            => false,
			'conditional_dequeue_rules'          => [],
		];
	}

	public static function get_tweaks(): array {
		$saved = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $saved ) ) {
			$saved = [];
		}
		return array_merge( self::get_default_tweaks(), $saved );
	}

	public static function is_safe_mode_active(): bool {
		if ( defined( 'WP_SEO_MCP_SAFE_MODE' ) && WP_SEO_MCP_SAFE_MODE ) {
			return true;
		}
		$saved = get_option( self::OPTION_KEY, [] );
		return is_array( $saved ) && ! empty( $saved['kill_switch'] );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function activate_kill_switch(): array {
		$tweaks                = self::get_tweaks();
		$tweaks['kill_switch'] = true;
		update_option( self::OPTION_KEY, $tweaks, false );
		return $tweaks;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function deactivate_kill_switch(): array {
		$tweaks                = self::get_tweaks();
		$tweaks['kill_switch'] = false;
		update_option( self::OPTION_KEY, $tweaks, false );
		return $tweaks;
	}

	/**
	 * Sanitize partial or full tweaks payload merged onto $base.
	 *
	 * @param array<string, mixed>      $raw
	 * @param array<string, mixed>|null $base
	 * @return array<string, mixed>
	 */
	public static function sanitize_tweaks( array $raw, ?array $base = null ): array {
		$merged = $base ?? self::get_tweaks();
		$bool_keys = [
			'kill_switch',
			'disable_emojis',
			'disable_oembed_discovery',
			'disable_dashicons_guests',
			'wc_disable_cart_fragments_non_shop',
			'speculation_rules_enabled',
			'lcp_fix_above_fold',
			'disable_elementor_google_fonts',
			'force_font_display_swap',
		];
		foreach ( $bool_keys as $bk ) {
			if ( array_key_exists( $bk, $raw ) ) {
				$merged[ $bk ] = (bool) $raw[ $bk ];
			}
		}

		if ( isset( $raw['speculation_eagerness'] ) && is_string( $raw['speculation_eagerness'] ) ) {
			$eag = strtolower( trim( $raw['speculation_eagerness'] ) );
			if ( in_array( $eag, [ 'conservative', 'moderate', 'eager' ], true ) ) {
				$merged['speculation_eagerness'] = $eag;
			}
		}

		if ( isset( $raw['speculation_mode'] ) && is_string( $raw['speculation_mode'] ) ) {
			$mode = strtolower( trim( $raw['speculation_mode'] ) );
			if ( in_array( $mode, [ 'prefetch', 'prerender' ], true ) ) {
				$merged['speculation_mode'] = $mode;
			}
		}

		if ( array_key_exists( 'speculation_extra_excludes', $raw ) ) {
			$extras = [];
			foreach ( (array) $raw['speculation_extra_excludes'] as $pat ) {
				$p = trim( (string) $pat );
				if ( '' === $p ) {
					continue;
				}
				$p = '/' . ltrim( $p, '/' );
				$extras[] = substr( $p, 0, 120 );
			}
			$merged['speculation_extra_excludes'] = array_values( array_unique( $extras ) );
		}

		if ( array_key_exists( 'lcp_image_preload_url', $raw ) ) {
			$preload = trim( (string) $raw['lcp_image_preload_url'] );
			if ( '' === $preload ) {
				$merged['lcp_image_preload_url'] = '';
			} else {
				$scheme    = strtolower( (string) wp_parse_url( $preload, PHP_URL_SCHEME ) );
				$host      = strtolower( (string) wp_parse_url( $preload, PHP_URL_HOST ) );
				$site_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
				if ( in_array( $scheme, [ 'http', 'https' ], true ) && '' !== $host && ( '' === $site_host || $host === $site_host ) ) {
					$merged['lcp_image_preload_url'] = $preload;
				} else {
					$merged['lcp_image_preload_url'] = '';
				}
			}
		}

		if ( array_key_exists( 'conditional_dequeue_rules', $raw ) ) {
			$clean_rules = [];
			foreach ( (array) $raw['conditional_dequeue_rules'] as $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}
				$handle = sanitize_key( (string) ( $rule['handle'] ?? '' ) );
				if ( '' === $handle || in_array( $handle, self::PROTECTED_ASSET_HANDLES, true ) ) {
					continue;
				}
				$type = ( isset( $rule['type'] ) && 'style' === $rule['type'] ) ? 'style' : 'script';
				$ctxs = [];
				foreach ( (array) ( $rule['contexts'] ?? [] ) as $c ) {
					$ck = sanitize_key( (string) $c );
					if ( in_array( $ck, self::ALLOWED_DEQUEUE_CONTEXTS, true ) ) {
						$ctxs[] = $ck;
					}
				}
				$ctxs = array_values( array_unique( $ctxs ) );
				if ( empty( $ctxs ) ) {
					continue;
				}
				$clean_rules[] = [
					'handle'   => $handle,
					'type'     => $type,
					'contexts' => $ctxs,
				];
				if ( count( $clean_rules ) >= 20 ) {
					break;
				}
			}
			$merged['conditional_dequeue_rules'] = $clean_rules;
		}

		return $merged;
	}

	public function register(): void {
		$settings = function_exists( '\\WP_SEO_MCP\\get_settings' ) ? \WP_SEO_MCP\get_settings() : [];
		if ( empty( $settings['enable_performance_module'] ) ) {
			return;
		}
		if ( self::is_safe_mode_active() ) {
			return;
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return;
		}

		$tweaks = self::get_tweaks();

		if ( ! empty( $tweaks['disable_emojis'] ) && function_exists( 'add_action' ) ) {
			add_action( 'init', [ $this, 'apply_disable_emojis' ], 20 );
		}
		if ( ! empty( $tweaks['disable_oembed_discovery'] ) && function_exists( 'add_action' ) ) {
			add_action( 'init', [ $this, 'apply_disable_oembed_discovery' ], 20 );
		}
		if ( ! empty( $tweaks['disable_dashicons_guests'] ) && function_exists( 'add_action' ) ) {
			add_action( 'wp_enqueue_scripts', [ $this, 'apply_disable_dashicons_guests' ], 100 );
		}
		if ( ! empty( $tweaks['wc_disable_cart_fragments_non_shop'] ) && function_exists( 'add_action' ) ) {
			add_action( 'wp_enqueue_scripts', [ $this, 'apply_wc_disable_cart_fragments' ], 100 );
		}
		if ( ! empty( $tweaks['speculation_rules_enabled'] ) && function_exists( 'add_action' ) ) {
			add_action( 'wp_footer', [ $this, 'render_speculation_rules' ], 20 );
		}
		if ( ! empty( $tweaks['lcp_fix_above_fold'] ) && function_exists( 'add_filter' ) ) {
			$this->lcp_image_counter = 0;
			add_filter( 'wp_get_attachment_image_attributes', [ $this, 'filter_lcp_image_attributes' ], 20, 3 );
		}
		if ( ! empty( $tweaks['lcp_image_preload_url'] ) && function_exists( 'add_action' ) ) {
			add_action( 'wp_head', [ $this, 'render_lcp_image_preload' ], 2 );
		}
		if ( ! empty( $tweaks['disable_elementor_google_fonts'] ) && function_exists( 'add_filter' ) ) {
			add_filter( 'elementor/frontend/print_google_fonts', '__return_false', 20 );
		}
		if ( ! empty( $tweaks['force_font_display_swap'] ) && function_exists( 'add_filter' ) ) {
			add_filter( 'elementor/frontend/font_display', [ $this, 'filter_font_display_swap' ], 20 );
		}
		if ( ! empty( $tweaks['conditional_dequeue_rules'] ) && function_exists( 'add_action' ) ) {
			add_action( 'wp_enqueue_scripts', [ $this, 'apply_conditional_dequeues' ], 110 );
		}
	}

	/**
	 * Prioritize the first large non-thumbnail attachment image on singular frontend pages.
	 *
	 * @param array<string, mixed> $attr
	 * @param mixed                $attachment
	 * @param mixed                $size
	 * @return array<string, mixed>
	 */
	public function filter_lcp_image_attributes( array $attr, $attachment = null, $size = '' ): array {
		if ( $this->lcp_image_counter > 0 ) {
			return $attr;
		}
		if ( is_string( $size ) && 'thumbnail' === strtolower( $size ) ) {
			return $attr;
		}
		if ( isset( $attr['width'] ) && is_numeric( $attr['width'] ) && (int) $attr['width'] > 0 && (int) $attr['width'] < 200 ) {
			return $attr;
		}
		$this->lcp_image_counter++;
		$attr['fetchpriority'] = 'high';
		if ( isset( $attr['loading'] ) && 'lazy' === strtolower( (string) $attr['loading'] ) ) {
			unset( $attr['loading'] );
		}
		return $attr;
	}

	public function render_lcp_image_preload(): void {
		if ( function_exists( 'is_front_page' ) && function_exists( 'is_singular' ) && ! is_front_page() && ! is_singular() ) {
			return;
		}
		$tweaks = self::get_tweaks();
		$url    = trim( (string) ( $tweaks['lcp_image_preload_url'] ?? '' ) );
		if ( '' === $url ) {
			return;
		}
		$escaped = function_exists( 'esc_url' ) ? esc_url( $url ) : htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
		echo "\n<link rel=\"preload\" as=\"image\" href=\"{$escaped}\" fetchpriority=\"high\" />\n";
	}

	public function filter_font_display_swap(): string {
		return 'swap';
	}

	public function apply_conditional_dequeues(): void {
		if ( ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( function_exists( 'is_account_page' ) && is_account_page() )
			|| ( function_exists( 'is_admin' ) && is_admin() )
		) {
			return;
		}

		$tweaks = self::get_tweaks();
		$rules  = is_array( $tweaks['conditional_dequeue_rules'] ?? null ) ? $tweaks['conditional_dequeue_rules'] : [];
		if ( empty( $rules ) ) {
			return;
		}

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$handle = sanitize_key( (string) ( $rule['handle'] ?? '' ) );
			if ( '' === $handle || in_array( $handle, self::PROTECTED_ASSET_HANDLES, true ) ) {
				continue;
			}
			$type = ( isset( $rule['type'] ) && 'style' === $rule['type'] ) ? 'style' : 'script';
			$ctxs = is_array( $rule['contexts'] ?? null ) ? $rule['contexts'] : [];

			if ( ! $this->matches_dequeue_context( $ctxs ) ) {
				continue;
			}

			if ( 'script' === $type ) {
				if ( $this->script_has_active_dependents( $handle ) ) {
					continue;
				}
				if ( function_exists( 'wp_dequeue_script' ) ) {
					wp_dequeue_script( $handle );
				}
			} elseif ( function_exists( 'wp_dequeue_style' ) ) {
				wp_dequeue_style( $handle );
			}
		}
	}

	/**
	 * @param string[] $contexts
	 */
	private function matches_dequeue_context( array $contexts ): bool {
		foreach ( $contexts as $ctx ) {
			switch ( $ctx ) {
				case 'front_page':
					if ( function_exists( 'is_front_page' ) && is_front_page() ) {
						return true;
					}
					break;
				case 'single_post':
					if ( function_exists( 'is_single' ) && is_single() ) {
						return true;
					}
					break;
				case 'page':
					if ( function_exists( 'is_page' ) && is_page() ) {
						return true;
					}
					break;
				case 'archive':
					if ( function_exists( 'is_archive' ) && is_archive() ) {
						return true;
					}
					break;
				case 'non_woocommerce':
					if ( ! function_exists( 'is_woocommerce' ) || ! is_woocommerce() ) {
						return true;
					}
					break;
			}
		}
		return false;
	}

	private function script_has_active_dependents( string $handle ): bool {
		global $wp_scripts;
		if ( ! is_object( $wp_scripts ) || empty( $wp_scripts->registered ) || empty( $wp_scripts->queue ) ) {
			return false;
		}
		$queued = array_flip( (array) $wp_scripts->queue );
		foreach ( (array) $wp_scripts->registered as $reg_handle => $dep_obj ) {
			if ( $reg_handle === $handle || ! isset( $queued[ $reg_handle ] ) ) {
				continue;
			}
			$deps = is_object( $dep_obj ) && isset( $dep_obj->deps ) ? (array) $dep_obj->deps : [];
			if ( in_array( $handle, $deps, true ) ) {
				return true;
			}
		}
		return false;
	}

	public function apply_disable_emojis(): void {
		if ( function_exists( 'remove_action' ) ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
		}
	}

	public function apply_disable_oembed_discovery(): void {
		if ( function_exists( 'remove_action' ) ) {
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
		}
	}

	public function apply_disable_dashicons_guests(): void {
		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
			return;
		}
		if ( function_exists( 'wp_dequeue_style' ) ) {
			wp_dequeue_style( 'dashicons' );
		}
	}

	public function apply_wc_disable_cart_fragments(): void {
		if ( ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( function_exists( 'is_account_page' ) && is_account_page() )
		) {
			return;
		}
		if ( ! empty( $_COOKIE['woocommerce_items_in_cart'] ) || ! empty( $_COOKIE['woocommerce_cart_hash'] ) ) {
			return;
		}
		if ( function_exists( 'is_woocommerce' ) && is_woocommerce() && function_exists( 'is_active_widget' ) && is_active_widget( false, false, 'woocommerce_widget_cart', true ) ) {
			return;
		}
		if ( function_exists( 'wp_dequeue_script' ) ) {
			wp_dequeue_script( 'wc-cart-fragments' );
		}
	}

	public function render_speculation_rules(): void {
		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
			return;
		}
		if ( ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( function_exists( 'is_account_page' ) && is_account_page() )
		) {
			return;
		}

		$payload = self::build_speculation_rules_payload( self::get_tweaks() );
		$json    = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( is_string( $json ) && '' !== $json ) {
			echo "\n<script type=\"speculationrules\">{$json}</script>\n";
		}
	}

	/**
	 * Build Speculation Rules API JSON payload with strict WooCommerce/admin/AJAX exclusions.
	 *
	 * @param array<string, mixed> $tweaks
	 * @return array<string, mixed>
	 */
	public static function build_speculation_rules_payload( array $tweaks ): array {
		$mode      = ( isset( $tweaks['speculation_mode'] ) && 'prerender' === $tweaks['speculation_mode'] ) ? 'prerender' : 'prefetch';
		$eagerness = isset( $tweaks['speculation_eagerness'] ) && in_array( $tweaks['speculation_eagerness'], [ 'conservative', 'moderate', 'eager' ], true )
			? (string) $tweaks['speculation_eagerness']
			: 'moderate';

		$extras = [];
		foreach ( (array) ( $tweaks['speculation_extra_excludes'] ?? [] ) as $pat ) {
			$p = trim( (string) $pat );
			if ( '' !== $p ) {
				$extras[] = '/' . ltrim( $p, '/' );
			}
		}

		$all_excludes = array_values( array_unique( array_merge( self::CORE_SPECULATION_EXCLUDES, $extras ) ) );

		return [
			$mode => [
				[
					'source'    => 'document',
					'eagerness' => $eagerness,
					'where'     => [
						'and' => [
							[ 'href_matches' => '/*' ],
							[ 'not' => [ 'href_matches' => $all_excludes ] ],
							[ 'not' => [ 'selector_matches' => '.no-prefetch, .add_to_cart_button, .ajax_add_to_cart' ] ],
						],
					],
				],
			],
		];
	}

	/**
	 * Check for overlapping cache-plugin features before applying runtime tweaks.
	 *
	 * @param array<string, mixed> $proposed_tweaks
	 * @return array<string, mixed>
	 */
	public static function check_preflight_conflicts( array $proposed_tweaks ): array {
		$warnings = [];
		$stack    = ( new Perf_Cache_Bridge() )->detect_cache_stack();
		$caches   = $stack['active_page_caches'] ?? [];

		if ( ! empty( $proposed_tweaks['disable_emojis'] ) ) {
			if ( in_array( 'wp_rocket', $caches, true ) ) {
				$rocket = get_option( 'wp_rocket_settings', [] );
				if ( is_array( $rocket ) && ! empty( $rocket['emoji'] ) ) {
					$warnings[] = 'WP Rocket already has Disable Emoji enabled.';
				}
			}
			if ( in_array( 'litespeed_cache', $caches, true ) && get_option( 'litespeed.conf.optm-emoji_rm', false ) ) {
				$warnings[] = 'LiteSpeed Cache already has Remove WordPress Emoji enabled.';
			}
		}

		if ( ! empty( $proposed_tweaks['speculation_rules_enabled'] ) ) {
			if ( in_array( 'flyingpress', $caches, true ) ) {
				$warnings[] = 'FlyingPress has built-in link preloading; avoid running duplicate speculation/preload rules.';
			}
			if ( in_array( 'wp_rocket', $caches, true ) ) {
				$rocket = get_option( 'wp_rocket_settings', [] );
				if ( is_array( $rocket ) && ! empty( $rocket['manual_preload'] ) ) {
					$warnings[] = 'WP Rocket link preloading is active; verify no duplicate preload behavior.';
				}
			}
		}

		if ( ! empty( $proposed_tweaks['wc_disable_cart_fragments_non_shop'] ) ) {
			$warnings[] = 'Dequeueing wc-cart-fragments on non-shop pages may affect custom header mini-cart counters if your theme relies on AJAX fragments.';
		}

		return [
			'safe_to_apply'      => empty( $warnings ),
			'warnings'           => $warnings,
			'active_page_caches' => $caches,
		];
	}
}
