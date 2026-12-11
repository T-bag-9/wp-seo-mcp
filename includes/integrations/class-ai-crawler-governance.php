<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * حکمرانی سیاست‌های دسترسی خزنده‌های هوش مصنوعی (AI Crawler Governance):
 * تفکیک ۳ لایه (Training / AI Search / User-Fetch)، پروفایل‌های سیاست آماده،
 * تولید بلوک استاندارد robots.txt بدون دست‌کاری فایل فیزیکی و تشخیص تضاد.
 */
class AI_Crawler_Governance {

	public const OPTION_KEY    = 'wp_seo_mcp_crawler_policy';
	public const MARKER_BEGIN  = '# BEGIN WP SEO MCP AI CRAWLER POLICY';
	public const MARKER_END    = '# END WP SEO MCP AI CRAWLER POLICY';

	public const ALLOWED_CATEGORIES = [ 'training', 'ai_search', 'user_fetch' ];
	public const ALLOWED_ACTIONS    = [ 'allow', 'disallow', 'default' ];
	public const ALLOWED_PROFILES   = [
		'allow_search_block_training',
		'allow_all',
		'block_all',
		'block_training_only',
		'custom',
	];

	/**
	 * کاتالوگ رسمی خزنده‌های AI با تفکیک دقیق دسته (Training / AI Search / User-Fetch).
	 *
	 * @var array<string, array{category: string, vendor: string, purpose: string}>
	 */
	private const BOT_CATALOG = [
		// ۱. ربات‌های جمع‌آوری داده برای آموزش مدل (Training)
		'GPTBot'             => [
			'category' => 'training',
			'vendor'   => 'OpenAI',
			'purpose'  => 'Model training data collection for OpenAI models.',
		],
		'ClaudeBot'          => [
			'category' => 'training',
			'vendor'   => 'Anthropic',
			'purpose'  => 'Model training data collection for Anthropic Claude models.',
		],
		'Google-Extended'    => [
			'category' => 'training',
			'vendor'   => 'Google',
			'purpose'  => 'Controls grounding/training usage for Gemini and Vertex AI generative APIs.',
		],
		'Applebot-Extended'  => [
			'category' => 'training',
			'vendor'   => 'Apple',
			'purpose'  => 'Controls Apple Intelligence generative AI training usage.',
		],
		'CCBot'              => [
			'category' => 'training',
			'vendor'   => 'Common Crawl',
			'purpose'  => 'Open web corpus widely used for LLM pre-training datasets.',
		],
		'Bytespider'         => [
			'category' => 'training',
			'vendor'   => 'ByteDance',
			'purpose'  => 'Web crawling and LLM training data collection by ByteDance.',
		],
		'Meta-ExternalAgent' => [
			'category' => 'training',
			'vendor'   => 'Meta',
			'purpose'  => 'AI training and web indexing crawler for Meta AI.',
		],
		'Amazonbot'          => [
			'category' => 'training',
			'vendor'   => 'Amazon',
			'purpose'  => 'Web indexing and Alexa/AI model improvements.',
		],

		// ۲. ربات‌های جست‌وجو و استناد هوش مصنوعی (AI Search)
		'OAI-SearchBot'      => [
			'category' => 'ai_search',
			'vendor'   => 'OpenAI',
			'purpose'  => 'Indexes web pages for ChatGPT Search citations and links (not model training).',
		],
		'Claude-SearchBot'   => [
			'category' => 'ai_search',
			'vendor'   => 'Anthropic',
			'purpose'  => 'Indexes web content for Claude web search results.',
		],
		'PerplexityBot'      => [
			'category' => 'ai_search',
			'vendor'   => 'Perplexity',
			'purpose'  => 'Discovers and indexes web pages for Perplexity AI answer citations.',
		],
		'DeepSeekBot'        => [
			'category' => 'ai_search',
			'vendor'   => 'DeepSeek',
			'purpose'  => 'Web search indexing for DeepSeek AI search features.',
		],

		// ۳. واکشی لحظه‌ای به درخواست مستقیم کاربر (User-Fetch)
		'ChatGPT-User'       => [
			'category' => 'user_fetch',
			'vendor'   => 'OpenAI',
			'purpose'  => 'On-demand page fetch triggered directly by a user prompt in ChatGPT.',
		],
		'Claude-User'        => [
			'category' => 'user_fetch',
			'vendor'   => 'Anthropic',
			'purpose'  => 'On-demand page fetch triggered directly by a user prompt in Claude.',
		],
		'Perplexity-User'    => [
			'category' => 'user_fetch',
			'vendor'   => 'Perplexity',
			'purpose'  => 'On-demand page fetch triggered directly by a user query in Perplexity.',
		],
	];

	public function register(): void {
		add_filter( 'robots_txt', [ $this, 'filter_robots_txt' ], 999, 2 );
	}

	/**
	 * @return array<string, array{category: string, vendor: string, purpose: string}>
	 */
	public static function get_bot_catalog(): array {
		return self::BOT_CATALOG;
	}

	/**
	 * تشخیص دسته یک ربات بر اساس نام آن (سازگار با AI_Bot_Telemetry).
	 */
	public static function get_bot_category( string $bot_name ): string {
		$needle = strtolower( trim( $bot_name ) );
		foreach ( self::BOT_CATALOG as $name => $meta ) {
			if ( strtolower( $name ) === $needle ) {
				return $meta['category'];
			}
		}
		if ( in_array( $needle, [ 'anthropic-ai', 'claude-web' ], true ) ) {
			return 'training';
		}
		return 'other';
	}

	/**
	 * دریافت سیاست ذخیره‌شده فعلی با ساختار استاندارد.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_policy(): array {
		$raw = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $raw ) || empty( $raw ) || empty( $raw['enabled'] ) ) {
			return self::empty_policy();
		}

		$sanitized = self::sanitize_policy( $raw );
		return is_wp_error( $sanitized ) ? self::empty_policy() : $sanitized;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function empty_policy(): array {
		return [
			'enabled'        => false,
			'profile'        => 'none',
			'categories'     => [
				'training'   => 'default',
				'ai_search'  => 'default',
				'user_fetch' => 'default',
			],
			'bot_overrides'  => [],
			'disallow_paths' => [],
		];
	}

	/**
	 * ذخیره یا پاکسازی سیاست در wp_options (غیر-autoload جهت بهینگی).
	 */
	public static function save_policy( array $policy ): bool {
		if ( empty( $policy ) || empty( $policy['enabled'] ) ) {
			delete_option( self::OPTION_KEY );
			return true;
		}

		$sanitized = self::sanitize_policy( $policy );
		if ( is_wp_error( $sanitized ) ) {
			return false;
		}

		$existing = get_option( self::OPTION_KEY, null );
		if ( is_array( $existing ) && wp_json_encode( $existing ) === wp_json_encode( $sanitized ) ) {
			return true;
		}

		return false !== update_option( self::OPTION_KEY, $sanitized, false );
	}

	/**
	 * اعتبارسنجی و نرمال‌سازی ساختار سیاست (ضد تزریق CRLF در robots.txt).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function sanitize_policy( array $raw ) {
		if ( array_key_exists( 'enabled', $raw ) && ! $raw['enabled'] ) {
			return self::empty_policy();
		}

		$profile = isset( $raw['profile'] ) && is_string( $raw['profile'] )
			? sanitize_key( $raw['profile'] )
			: 'allow_search_block_training';

		if ( 'none' === $profile ) {
			return self::empty_policy();
		}

		if ( ! in_array( $profile, self::ALLOWED_PROFILES, true ) ) {
			return new WP_Error(
				'mcp_invalid_crawler_profile',
				sprintf( 'Invalid policy_profile "%s". Allowed: %s.', $profile, implode( ', ', self::ALLOWED_PROFILES ) )
			);
		}

		$categories = self::resolve_profile_categories( $profile );
		if ( 'custom' === $profile || ( isset( $raw['categories'] ) && is_array( $raw['categories'] ) ) ) {
			if ( isset( $raw['categories'] ) && is_array( $raw['categories'] ) ) {
				foreach ( self::ALLOWED_CATEGORIES as $cat ) {
					if ( isset( $raw['categories'][ $cat ] ) && is_string( $raw['categories'][ $cat ] ) ) {
						$act = sanitize_key( $raw['categories'][ $cat ] );
						if ( ! in_array( $act, self::ALLOWED_ACTIONS, true ) ) {
							return new WP_Error(
								'mcp_invalid_crawler_action',
								sprintf( 'Invalid action "%s" for category "%s". Use allow, disallow, or default.', $act, $cat )
							);
						}
						$categories[ $cat ] = $act;
					}
				}
			}
		}

		$bot_overrides = [];
		if ( isset( $raw['bot_overrides'] ) && is_array( $raw['bot_overrides'] ) ) {
			foreach ( $raw['bot_overrides'] as $bot => $act ) {
				$bot_str = trim( (string) $bot );
				$act_str = is_string( $act ) ? sanitize_key( $act ) : '';
				if ( '' === $bot_str || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{1,47}$/', $bot_str ) ) {
					return new WP_Error(
						'mcp_invalid_bot_name',
						sprintf( 'Invalid bot name "%s" in bot_overrides.', $bot_str )
					);
				}
				if ( ! in_array( $act_str, self::ALLOWED_ACTIONS, true ) ) {
					return new WP_Error(
						'mcp_invalid_crawler_action',
						sprintf( 'Invalid action "%s" for bot "%s". Use allow, disallow, or default.', $act_str, $bot_str )
					);
				}
				// یکسان‌سازی حروف بزرگ/کوچک با کاتالوگ رسمی در صورت وجود.
				$canonical_bot = $bot_str;
				foreach ( array_keys( self::BOT_CATALOG ) as $known ) {
					if ( 0 === strcasecmp( $known, $bot_str ) ) {
						$canonical_bot = $known;
						break;
					}
				}
				if ( 'default' !== $act_str ) {
					$bot_overrides[ $canonical_bot ] = $act_str;
				}
			}
			ksort( $bot_overrides, SORT_STRING );
		}

		$disallow_paths = [];
		if ( isset( $raw['disallow_paths'] ) && is_array( $raw['disallow_paths'] ) ) {
			foreach ( $raw['disallow_paths'] as $path ) {
				if ( ! is_string( $path ) ) {
					continue;
				}
				$p = trim( $path );
				if ( '' === $p ) {
					continue;
				}
				if ( preg_match( '/[\r\n\x00-\x1F]/', $p ) || 0 !== strpos( $p, '/' ) ) {
					return new WP_Error(
						'mcp_invalid_disallow_path',
						sprintf( 'Invalid disallow_path "%s". Must start with "/" and contain no control characters.', $p )
					);
				}
				$disallow_paths[] = $p;
				if ( count( $disallow_paths ) >= 20 ) {
					break;
				}
			}
			$disallow_paths = array_values( array_unique( $disallow_paths ) );
		}

		return [
			'enabled'        => true,
			'profile'        => $profile,
			'categories'     => $categories,
			'bot_overrides'  => $bot_overrides,
			'disallow_paths' => $disallow_paths,
		];
	}

	/**
	 * نگاشت پروفایل‌های آماده به سیاست‌های ۳ لایه.
	 *
	 * @return array{training: string, ai_search: string, user_fetch: string}
	 */
	public static function resolve_profile_categories( string $profile ): array {
		switch ( $profile ) {
			case 'allow_all':
				return [ 'training' => 'allow', 'ai_search' => 'allow', 'user_fetch' => 'allow' ];

			case 'block_all':
				return [ 'training' => 'disallow', 'ai_search' => 'disallow', 'user_fetch' => 'disallow' ];

			case 'block_training_only':
				return [ 'training' => 'disallow', 'ai_search' => 'default', 'user_fetch' => 'default' ];

			case 'custom':
				return [ 'training' => 'default', 'ai_search' => 'default', 'user_fetch' => 'default' ];

			case 'allow_search_block_training':
			default:
				return [ 'training' => 'disallow', 'ai_search' => 'allow', 'user_fetch' => 'allow' ];
		}
	}

	/**
	 * محاسبه نگاشت نهایی دسترسی مورد انتظار برای هر ربات در سیاست.
	 *
	 * @return array<string, array{category: string, expected_access: string}>
	 */
	public static function resolve_expected_bot_rules( array $policy ): array {
		if ( empty( $policy['enabled'] ) ) {
			return [];
		}

		$cats      = is_array( $policy['categories'] ?? null ) ? $policy['categories'] : [];
		$overrides = is_array( $policy['bot_overrides'] ?? null ) ? $policy['bot_overrides'] : [];
		$resolved  = [];

		foreach ( self::BOT_CATALOG as $bot => $meta ) {
			$cat    = $meta['category'];
			$action = isset( $overrides[ $bot ] ) ? (string) $overrides[ $bot ] : (string) ( $cats[ $cat ] ?? 'default' );
			if ( 'allow' === $action || 'disallow' === $action ) {
				$resolved[ $bot ] = [
					'category'        => $cat,
					'expected_access' => 'allow' === $action ? 'allowed' : 'disallowed',
				];
			}
		}

		// ربات‌های سفارشی اضافه در bot_overrides
		foreach ( $overrides as $bot => $act ) {
			if ( ! isset( $resolved[ $bot ] ) && ( 'allow' === $act || 'disallow' === $act ) ) {
				$resolved[ $bot ] = [
					'category'        => 'custom',
					'expected_access' => 'allow' === $act ? 'allowed' : 'disallowed',
				];
			}
		}

		return $resolved;
	}

	/**
	 * تولید بلوک استاندارد RFC 9309 برای تزریق در robots.txt مجازی وردپرس.
	 */
	public static function render_robots_block( array $policy ): string {
		if ( empty( $policy['enabled'] ) ) {
			return '';
		}

		$rules          = self::resolve_expected_bot_rules( $policy );
		$disallow_paths = is_array( $policy['disallow_paths'] ?? null ) ? $policy['disallow_paths'] : [];
		if ( empty( $rules ) ) {
			return '';
		}

		$disallowed_bots = [];
		$allowed_bots    = [];
		foreach ( $rules as $bot => $info ) {
			if ( 'disallowed' === $info['expected_access'] ) {
				$disallowed_bots[] = $bot;
			} else {
				$allowed_bots[] = $bot;
			}
		}

		$lines   = [];
		$lines[] = self::MARKER_BEGIN;
		$lines[] = '# Profile: ' . (string) ( $policy['profile'] ?? 'custom' );

		if ( ! empty( $disallowed_bots ) ) {
			foreach ( $disallowed_bots as $bot ) {
				$lines[] = 'User-agent: ' . $bot;
			}
			$lines[] = 'Disallow: /';
			$lines[] = '';
		}

		if ( ! empty( $allowed_bots ) ) {
			foreach ( $allowed_bots as $bot ) {
				$lines[] = 'User-agent: ' . $bot;
			}
			foreach ( $disallow_paths as $path ) {
				$lines[] = 'Disallow: ' . $path;
			}
			$lines[] = 'Allow: /';
		}

		$lines[] = self::MARKER_END;

		return trim( implode( "\n", $lines ) ) . "\n";
	}

	/**
	 * فیلتر WordPress robots_txt (اولویت ۹۹۹):
	 * در صورت غیرعمومی بودن سایت (blog_public=0) از باز کردن ناخواسته سایت جلوگیری می‌کند.
	 *
	 * @param string $output
	 * @param bool|string $public
	 */
	public function filter_robots_txt( string $output, $public ): string {
		$is_public = (bool) $public && '0' !== (string) $public;
		if ( ! $is_public ) {
			return $output;
		}

		$policy = self::get_policy();
		if ( empty( $policy['enabled'] ) ) {
			return $output;
		}

		$block = self::render_robots_block( $policy );
		if ( '' === $block ) {
			return $output;
		}

		// حذف بلوک قبلی برای حفظ Idempotency در صورت فراخوانی چندباره فیلتر.
		$pattern = '/\r?\n?' . preg_quote( self::MARKER_BEGIN, '/' ) . '.*?' . preg_quote( self::MARKER_END, '/' ) . '\r?\n?/s';
		$cleaned = trim( (string) preg_replace( $pattern, '', $output ) );

		return ( '' !== $cleaned ? $cleaned . "\n\n" : '' ) . $block;
	}

	public static function has_physical_robots_txt(): bool {
		return defined( 'ABSPATH' ) && file_exists( ABSPATH . 'robots.txt' );
	}

	/**
	 * مقایسه سیاست ذخیره‌شده با وضعیت ارزیابی‌شده خزنده‌ها در robots.txt زنده برای کشف تضاد.
	 *
	 * @param array<string, array{access: string, matched_agent: string}> $evaluated_bots
	 * @param array<string, mixed>|null                                   $policy
	 * @return array<int, array<string, mixed>>
	 */
	public static function detect_policy_conflicts( array $evaluated_bots, ?array $policy = null ): array {
		$active = $policy ?? self::get_policy();
		if ( empty( $active['enabled'] ) ) {
			return [];
		}

		$expected  = self::resolve_expected_bot_rules( $active );
		$conflicts = [];

		foreach ( $expected as $bot => $rule ) {
			$actual = (string) ( $evaluated_bots[ $bot ]['access'] ?? 'allowed' );
			if ( $actual !== $rule['expected_access'] ) {
				$conflicts[] = [
					'bot'             => $bot,
					'category'        => $rule['category'],
					'expected_access' => $rule['expected_access'],
					'actual_access'   => $actual,
					'matched_agent'   => (string) ( $evaluated_bots[ $bot ]['matched_agent'] ?? 'default' ),
					'reason'          => self::has_physical_robots_txt()
						? 'Physical robots.txt file on disk overrides WordPress virtual robots_txt rules.'
						: 'Another plugin, CDN rule, or cached robots.txt conflicts with WP SEO MCP AI Crawler Governance policy.',
				];
			}
		}

		return $conflicts;
	}
}
