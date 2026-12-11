<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Bot_Telemetry {

	/**
	 * الگوهای شناخته‌شده ربات‌های خزنده AI در User-Agent (پیش‌فیلتر ۱۰۰٪ در حافظه).
	 *
	 * @var array<string, string>
	 */
	private const CRAWLER_SIGNATURES = [
		'oai-searchbot'      => 'OAI-SearchBot',
		'chatgpt-user'       => 'ChatGPT-User',
		'gptbot'             => 'GPTBot',
		'claude-searchbot'   => 'Claude-SearchBot',
		'claude-user'        => 'Claude-User',
		'claudebot'          => 'ClaudeBot',
		'claude-web'         => 'Claude-Web',
		'anthropic-ai'       => 'Anthropic-AI',
		'perplexity-user'    => 'Perplexity-User',
		'perplexitybot'      => 'PerplexityBot',
		'google-extended'    => 'Google-Extended',
		'applebot-extended'  => 'Applebot-Extended',
		'ccbot'              => 'CCBot',
		'bytespider'         => 'Bytespider',
		'meta-externalagent' => 'Meta-ExternalAgent',
		'amazonbot'          => 'Amazonbot',
		'deepseekbot'        => 'DeepSeekBot',
	];

	/**
	 * دامنه‌های شناخته‌شده ارجاع‌دهنده (Referral) از موتورهای AI در Referer.
	 *
	 * @var array<string, string>
	 */
	private const REFERRAL_DOMAINS = [
		'chatgpt.com'           => 'ChatGPT-Referral',
		'chat.openai.com'       => 'ChatGPT-Referral',
		'perplexity.ai'         => 'Perplexity-Referral',
		'claude.ai'             => 'Claude-Referral',
		'gemini.google.com'     => 'Gemini-Referral',
		'copilot.microsoft.com' => 'Copilot-Referral',
		'you.com'               => 'You-Referral',
		'phind.com'             => 'Phind-Referral',
		'deepseek.com'          => 'DeepSeek-Referral',
	];

	public function register(): void {
		$settings = \WP_SEO_MCP\get_settings();
		if ( empty( $settings['enable_ai_bot_telemetry'] ) ) {
			return;
		}

		add_action( 'template_redirect', [ $this, 'maybe_record_current_request' ], 20 );
	}

	/**
	 * پیش‌فیلتر ۱۰۰٪ در حافظه روی User-Agent و Referer پیش از هر کوئری دیتابیس.
	 * روی بازدیدهای عادی همیشه null برمی‌گرداند (صفر کوئری نوشتنی).
	 *
	 * @return array{bot_family: string, hit_type: string, crawler_category: string}|null
	 */
	public static function classify_request( string $user_agent, string $referer = '' ): ?array {
		$ua_lower = strtolower( trim( $user_agent ) );
		if ( '' !== $ua_lower ) {
			foreach ( self::CRAWLER_SIGNATURES as $needle => $family ) {
				if ( false !== strpos( $ua_lower, $needle ) ) {
					$cat = class_exists( AI_Crawler_Governance::class )
						? AI_Crawler_Governance::get_bot_category( $family )
						: 'other';
					return [
						'bot_family'       => $family,
						'hit_type'         => 'crawler',
						'crawler_category' => $cat,
					];
				}
			}
		}

		$ref = trim( $referer );
		if ( '' !== $ref ) {
			$host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) );
			if ( '' !== $host ) {
				$host = preg_replace( '/^www\./', '', $host ) ?? $host;
				foreach ( self::REFERRAL_DOMAINS as $domain => $family ) {
					if ( $host === $domain || ( strlen( $host ) > strlen( $domain ) && substr( $host, - ( strlen( $domain ) + 1 ) ) === '.' . $domain ) ) {
						return [
							'bot_family'       => $family,
							'hit_type'         => 'referral',
							'crawler_category' => 'referral',
						];
					}
				}
			}
		}

		return null;
	}

	public function maybe_record_current_request(): void {
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$settings = \WP_SEO_MCP\get_settings();
		if ( empty( $settings['enable_ai_bot_telemetry'] ) ) {
			return;
		}

		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		$ref = isset( $_SERVER['HTTP_REFERER'] ) ? (string) $_SERVER['HTTP_REFERER'] : '';

		// پیش‌فیلتر سریع در حافظه قبل از هر عملیات وردپرسی یا دیتابیسی.
		if ( null === self::classify_request( $ua, $ref ) ) {
			return;
		}

		$post_id = ( function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_queried_object_id' ) )
			? (int) get_queried_object_id()
			: 0;

		$this->record_hit( $post_id, $ua, $ref );
	}

	/**
	 * ثبت تجمیعی روزانه در جدول {prefix}seo_mcp_bot_hits (قابل تست مستقیم در CLI).
	 */
	public function record_hit( int $post_id, string $user_agent, string $referer = '', ?string $date = null ): bool {
		$classified = self::classify_request( $user_agent, $referer );
		if ( null === $classified ) {
			return false;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}

		$table    = $wpdb->prefix . 'seo_mcp_bot_hits';
		$hit_date = ( null !== $date && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) )
			? $date
			: gmdate( 'Y-m-d' );
		$post_id  = max( 0, $post_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"INSERT INTO {$table} (hit_date, post_id, bot_family, hit_type, hits) VALUES (%s, %d, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1",
			$hit_date,
			$post_id,
			$classified['bot_family'],
			$classified['hit_type']
		);

		$res = $wpdb->query( $sql );
		return false !== $res;
	}

	/**
	 * گزارش خلاصه تله‌متری ربات‌ها و ارجاعات AI در بازه زمانی مشخص (تجمیع مستقیم در SQL بدون سقف ۵۰۰ ردیف).
	 *
	 * @return array<string, mixed>
	 */
	public function get_summary( int $days = 30, int $limit = 20 ): array {
		$days     = max( 1, min( 180, $days ) );
		$limit    = max( 1, min( 50, $limit ) );
		$settings = \WP_SEO_MCP\get_settings();
		$since    = gmdate( 'Y-m-d', time() - ( $days * 86400 ) );

		global $wpdb;
		$table = $wpdb->prefix . 'seo_mcp_bot_hits';

		// ۱. تجمیع دقیق کل بازدیدها بر اساس خانواده ربات و نوع بازدید در SQL (بدون برش ۵۰۰ ردیفی).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$family_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT bot_family, hit_type, SUM(hits) AS total_hits FROM {$table} WHERE hit_date >= %s GROUP BY bot_family, hit_type ORDER BY total_hits DESC",
				$since
			),
			ARRAY_A
		);

		$total_hits    = 0;
		$crawler_hits  = 0;
		$referral_hits = 0;
		$families_list = [];
		$by_category   = [
			'training'   => 0,
			'ai_search'  => 0,
			'user_fetch' => 0,
			'referral'   => 0,
			'other'      => 0,
		];

		if ( is_array( $family_rows ) ) {
			foreach ( $family_rows as $row ) {
				$hits   = (int) ( $row['total_hits'] ?? $row['hits'] ?? 0 );
				$family = (string) ( $row['bot_family'] ?? 'unknown' );
				$type   = (string) ( $row['hit_type'] ?? 'crawler' );

				$total_hits += $hits;
				if ( 'referral' === $type ) {
					$referral_hits           += $hits;
					$by_category['referral'] += $hits;
					$cat                      = 'referral';
				} else {
					$crawler_hits += $hits;
					$cat           = class_exists( AI_Crawler_Governance::class )
						? AI_Crawler_Governance::get_bot_category( $family )
						: 'other';
					if ( ! isset( $by_category[ $cat ] ) ) {
						$by_category[ $cat ] = 0;
					}
					$by_category[ $cat ] += $hits;
				}

				$families_list[] = [
					'bot_family'       => $family,
					'hit_type'         => $type,
					'crawler_category' => $cat,
					'hits'             => $hits,
				];
			}
		}

		// ۲. رتبه‌بندی مستقیم برترین صفحات در SQL بر اساس مجموع بازدید.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$post_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, SUM(hits) AS total_hits, SUM(CASE WHEN hit_type = 'referral' THEN hits ELSE 0 END) AS referral_hits, SUM(CASE WHEN hit_type != 'referral' THEN hits ELSE 0 END) AS crawler_hits FROM {$table} WHERE hit_date >= %s AND post_id > 0 GROUP BY post_id ORDER BY total_hits DESC LIMIT %d",
				$since,
				$limit
			),
			ARRAY_A
		);

		$posts_list = [];
		if ( is_array( $post_rows ) ) {
			foreach ( $post_rows as $prow ) {
				$pid = (int) ( $prow['post_id'] ?? 0 );
				if ( $pid <= 0 ) {
					continue;
				}
				$posts_list[] = [
					'post_id'       => $pid,
					'url'           => (string) get_permalink( $pid ),
					'total_hits'    => (int) ( $prow['total_hits'] ?? 0 ),
					'crawler_hits'  => (int) ( $prow['crawler_hits'] ?? 0 ),
					'referral_hits' => (int) ( $prow['referral_hits'] ?? 0 ),
				];
			}
		}

		return [
			'telemetry_enabled'         => ! empty( $settings['enable_ai_bot_telemetry'] ),
			'markdown_delivery_enabled' => ! empty( $settings['enable_ai_markdown_delivery'] ),
			'days'                      => $days,
			'since_date'                => $since,
			'total_hits'                => $total_hits,
			'crawler_hits'              => $crawler_hits,
			'referral_hits'             => $referral_hits,
			'by_category'               => $by_category,
			'by_bot_family'             => array_slice( $families_list, 0, $limit ),
			'top_posts'                 => $posts_list,
		];
	}

	/**
	 * پاکسازی رکوردهای قدیمی‌تر از بازه نگهداری.
	 */
	public function purge_old_hits( int $retention_days = 90 ): int {
		$retention_days = max( 7, min( 365, $retention_days ) );
		$cutoff         = gmdate( 'Y-m-d', time() - ( $retention_days * 86400 ) );

		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return 0;
		}
		$table = $wpdb->prefix . 'seo_mcp_bot_hits';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE hit_date < %s", $cutoff )
		);

		return is_int( $deleted ) ? $deleted : 0;
	}
}
