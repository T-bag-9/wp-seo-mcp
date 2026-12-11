<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Post;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class IndexNow_Client {

	public const ENDPOINT_URL      = 'https://api.indexnow.org/indexnow';
	public const LAST_STATUS_OPT   = 'wp_seo_mcp_indexnow_last_status';
	public const RATE_LIMIT_KEY    = 'wp_seo_mcp_indexnow_rl';
	public const MAX_PINGS_WINDOW  = 10;
	public const WINDOW_SECONDS    = 300;
	public const MAX_URLS_PER_PING = 100;

	private ?SEO_Adapter_Interface $adapter;

	public function __construct( ?SEO_Adapter_Interface $adapter = null ) {
		$this->adapter = $adapter;
	}

	/**
	 * ثبت هوک سبک برای پینگ خودکار IndexNow فقط در صورت فعال بودن Opt-in.
	 */
	public function register(): void {
		add_action( 'wp_seo_mcp_mutation_applied', [ $this, 'on_mutation_applied' ], 20, 3 );
		add_action( 'wp_seo_mcp_bulk_step_applied', [ $this, 'on_bulk_step_applied' ], 20, 2 );
	}

	/**
	 * تولید کلید استاندارد IndexNow (۳۲ کاراکتر هگزادسیمال).
	 */
	public static function generate_key(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			return md5( uniqid( 'wp_seo_mcp_idx_', true ) . microtime( true ) );
		}
	}

	/**
	 * اعتبارسنجی فرمت کلید IndexNow (۸ تا ۱۲۸ کاراکتر الفبای لاتین/عدد/خط تیره).
	 */
	public static function sanitize_key_value( string $raw ): string {
		$clean = preg_replace( '/[^a-zA-Z0-9\-]/', '', trim( $raw ) ) ?? '';
		if ( strlen( $clean ) < 8 || strlen( $clean ) > 128 ) {
			return '';
		}
		return $clean;
	}

	/**
	 * دریافت کلید فعال از تنظیمات (در صورت فعال بودن و خالی بودن، کلید جدید می‌سازد).
	 */
	public static function get_active_key( bool $auto_generate = false ): string {
		$settings = \WP_SEO_MCP\get_settings();
		$key      = self::sanitize_key_value( (string) ( $settings['indexnow_key'] ?? '' ) );
		if ( '' !== $key ) {
			return $key;
		}
		if ( ! $auto_generate ) {
			return '';
		}
		$key                      = self::generate_key();
		$settings['indexnow_key'] = $key;
		update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );
		return $key;
	}

	public function is_enabled(): bool {
		$settings = \WP_SEO_MCP\get_settings();
		return ! empty( $settings['enable_indexnow'] );
	}

	/**
	 * هوک پس از اعمال تک‌تغییر از طریق Audit_Logger / Mutation_Bus.
	 */
	public function on_mutation_applied( int $post_id, string $field_key, int $log_id ): void {
		if ( $post_id <= 0 || ! $this->is_enabled() ) {
			return;
		}
		$this->notify_post_ids( [ $post_id ], 'mutation:' . $field_key );
	}

	/**
	 * هوک پس از اعمال دسته‌ای یک گام در Bulk_Job_Runner.
	 *
	 * @param int[] $post_ids
	 */
	public function on_bulk_step_applied( array $post_ids, string $batch_id ): void {
		if ( empty( $post_ids ) || ! $this->is_enabled() ) {
			return;
		}
		$this->notify_post_ids( $post_ids, 'bulk:' . $batch_id );
	}

	/**
	 * ارسال URLهای منتشرشده و قابل‌ایندکس برای فهرستی از post_idها.
	 *
	 * @param int[] $post_ids
	 * @return array<string, mixed>
	 */
	public function notify_post_ids( array $post_ids, string $source = 'manual' ): array {
		if ( ! $this->is_enabled() ) {
			return [
				'sent'   => false,
				'reason' => 'disabled',
				'urls'   => [],
			];
		}

		$adapter = $this->adapter ?? Native_Adapter::detect_active_adapter();
		$urls    = [];

		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $pid ) {
			if ( $pid <= 0 ) {
				continue;
			}
			$post = get_post( $pid );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
				continue;
			}
			if ( in_array( 'noindex', $adapter->get_robots( $pid ), true ) ) {
				continue;
			}
			$permalink = (string) get_permalink( $pid );
			if ( '' !== $permalink ) {
				$urls[] = $permalink;
			}
		}

		if ( empty( $urls ) ) {
			return [
				'sent'   => false,
				'reason' => 'no_eligible_urls',
				'urls'   => [],
			];
		}

		return $this->submit_urls( $urls, $source );
	}

	/**
	 * ارسال کنترل‌شده فهرست URLها به API رسمی IndexNow با کنترل نرخ (Rate Limit).
	 *
	 * @param string[] $urls
	 * @return array<string, mixed>
	 */
	public function submit_urls( array $urls, string $source = 'manual' ): array {
		if ( ! $this->is_enabled() ) {
			return [
				'sent'   => false,
				'reason' => 'disabled',
				'urls'   => [],
			];
		}

		$key = self::get_active_key( true );
		if ( '' === $key ) {
			return [
				'sent'   => false,
				'reason' => 'missing_key',
				'urls'   => [],
			];
		}

		$site_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( '' === $site_host ) {
			return [
				'sent'   => false,
				'reason' => 'invalid_site_host',
				'urls'   => [],
			];
		}

		$clean_urls = [];
		foreach ( $urls as $raw_u ) {
			$u = trim( (string) $raw_u );
			if ( '' === $u || ! Path_Normalizer::is_same_site_internal_url( $u ) ) {
				continue;
			}
			$scheme = strtolower( (string) wp_parse_url( $u, PHP_URL_SCHEME ) );
			if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
				continue;
			}
			$clean_urls[] = $u;
		}
		$clean_urls = array_slice( array_values( array_unique( $clean_urls ) ), 0, self::MAX_URLS_PER_PING );

		if ( empty( $clean_urls ) ) {
			return [
				'sent'   => false,
				'reason' => 'no_valid_same_site_urls',
				'urls'   => [],
			];
		}

		// محافظت نرخ ارسال برای جلوگیری از فشار روی API یا هاست اشتراکی.
		$rl_count = (int) get_transient( self::RATE_LIMIT_KEY );
		if ( $rl_count >= self::MAX_PINGS_WINDOW ) {
			return [
				'sent'   => false,
				'reason' => 'rate_limited',
				'urls'   => $clean_urls,
			];
		}
		set_transient( self::RATE_LIMIT_KEY, $rl_count + 1, self::WINDOW_SECONDS );

		$payload = [
			'host'        => $site_host,
			'key'         => $key,
			'keyLocation' => home_url( '/' . $key . '.txt' ),
			'urlList'     => $clean_urls,
		];

		$response = wp_remote_post(
			self::ENDPOINT_URL,
			[
				'timeout' => 3,
				'headers' => [
					'Content-Type' => 'application/json; charset=utf-8',
					'User-Agent'   => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '2.1.0' ),
				],
				'body'    => (string) wp_json_encode( $payload ),
			]
		);

		$ok          = false;
		$status_code = 0;
		$error_msg   = '';

		if ( is_wp_error( $response ) ) {
			$error_msg = $response->get_error_message();
		} else {
			$status_code = (int) wp_remote_retrieve_response_code( $response );
			$ok          = in_array( $status_code, [ 200, 202 ], true );
			if ( ! $ok ) {
				$error_msg = 'Unexpected HTTP status ' . $status_code;
			}
		}

		$record = [
			'sent'        => $ok,
			'http_status' => $status_code,
			'url_count'   => count( $clean_urls ),
			'urls'        => $clean_urls,
			'keyLocation' => $payload['keyLocation'],
			'source'      => sanitize_text_field( $source ),
			'timestamp'   => gmdate( 'Y-m-d H:i:s' ),
			'error'       => $error_msg,
		];

		update_option( self::LAST_STATUS_OPT, $record, false );
		return $record;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function get_last_status(): array {
		$saved = get_option( self::LAST_STATUS_OPT, [] );
		return is_array( $saved ) ? $saved : [];
	}
}
