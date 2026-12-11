<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_SEO_MCP\Security\Secret_Vault;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * موتور وب‌هوک‌های امن و فدراسیون چندسایته (Agency Federation Webhook Dispatcher):
 * ارسال رویدادهای کلیدی سئو (تغییرات، ناسازگاری تایید پس‌ازنوشتن، عملیات گروهی و ناهنجاری‌ها)
 * با امضای HMAC-SHA256 مقاوم در برابر Replay، رمزنگاری کلید امضا در Secret_Vault و گارد کامل SSRF.
 */
class Webhook_Dispatcher {

	public const OPTION_KEY               = 'wp_seo_mcp_webhooks';
	public const SITE_ID_OPTION_KEY       = 'wp_seo_mcp_site_id';
	public const SECRET_VAULT_CONTEXT     = 'webhook-v1';
	public const MAX_WEBHOOKS             = 10;
	public const MAX_CONSECUTIVE_FAILURES = 10;
	public const DEFAULT_TOLERANCE_SEC    = 300;

	public const ALLOWED_EVENTS = [
		'mutation.applied',
		'mutation.staged',
		'mutation.verification_mismatch',
		'bulk.step_applied',
		'anomaly.detected',
		'health.snapshot',
		'webhook.test',
	];

	private static bool $hooks_registered = false;

	/**
	 * شناسه یکتا و پایدار سایت برای فدراسیون چندسایته آژانس (بدون افشای داده حساس).
	 */
	public static function get_site_id(): string {
		$stored = get_option( self::SITE_ID_OPTION_KEY, '' );
		if ( is_string( $stored ) && preg_match( '/^site_[a-f0-9]{16}$/', $stored ) ) {
			return $stored;
		}
		try {
			$id = 'site_' . bin2hex( random_bytes( 8 ) );
		} catch ( \Throwable $e ) {
			$id = 'site_' . substr( hash( 'sha256', home_url( '/' ) . '|' . uniqid( '', true ) ), 0, 16 );
		}
		update_option( self::SITE_ID_OPTION_KEY, $id, false );
		return $id;
	}

	/**
	 * اتصال سبک به هوک‌های داخلی افزونه (فقط داخل boot_mcp_runtime، صفر سربار روی فرانت‌اند).
	 */
	public function register_hooks(): void {
		if ( self::$hooks_registered ) {
			return;
		}
		self::$hooks_registered = true;

		add_action(
			'wp_seo_mcp_mutation_applied',
			function ( int $post_id, string $field_key, int $log_id ): void {
				$this->dispatch_event(
					'mutation.applied',
					[
						'post_id'   => $post_id,
						'field_key' => $field_key,
						'log_id'    => $log_id,
					]
				);
			},
			25,
			3
		);

		add_action(
			'wp_seo_mcp_mutation_staged',
			function ( int $post_id, string $field_key, int $log_id, string $risk_level = 'medium', string $batch_id = '' ): void {
				$this->dispatch_event(
					'mutation.staged',
					[
						'post_id'    => $post_id,
						'field_key'  => $field_key,
						'log_id'     => $log_id,
						'risk_level' => $risk_level,
						'batch_id'   => $batch_id,
					]
				);
			},
			25,
			5
		);

		add_action(
			'wp_seo_mcp_write_verification_mismatch',
			function ( int $post_id, string $field_key, int $log_id, array $verification ): void {
				$this->dispatch_event(
					'mutation.verification_mismatch',
					[
						'post_id'      => $post_id,
						'field_key'    => $field_key,
						'log_id'       => $log_id,
						'verification' => $verification,
					]
				);
			},
			25,
			4
		);

		add_action(
			'wp_seo_mcp_bulk_step_applied',
			function ( array $post_ids, string $batch_id ): void {
				$this->dispatch_event(
					'bulk.step_applied',
					[
						'batch_id'       => $batch_id,
						'post_ids_count' => count( $post_ids ),
						'post_ids'       => array_slice( array_values( array_map( 'intval', $post_ids ) ), 0, 25 ),
					]
				);
			},
			25,
			2
		);

		add_action(
			'wp_seo_mcp_anomaly_detected',
			function ( array $anomalies, string $search_scope = 'web' ): void {
				if ( empty( $anomalies ) ) {
					return;
				}
				$this->dispatch_event(
					'anomaly.detected',
					[
						'search_scope'    => $search_scope,
						'anomalies_count' => count( $anomalies ),
						'anomalies'       => array_slice( $anomalies, 0, 10 ),
					]
				);
			},
			25,
			2
		);
	}

	/**
	 * بازنشانی وضعیت ثبت هوک‌ها (فقط برای محیط تست CLI).
	 */
	public static function reset_hooks_state(): void {
		self::$hooks_registered = false;
	}

	/**
	 * اعتبارسنجی امن URL مقصد وب‌هوک: اجبار HTTPS + مسدودسازی کامل SSRF و رنج‌های خصوصی/رزروشده.
	 */
	public static function is_safe_webhook_url( string $url ): bool {
		$trimmed = trim( $url );
		if ( '' === $trimmed || strlen( $trimmed ) > 500 ) {
			return false;
		}
		$parsed = wp_parse_url( $trimmed );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}
		if ( 'https' !== strtolower( (string) $parsed['scheme'] ) ) {
			return false;
		}

		$host = strtolower( trim( (string) $parsed['host'], '[]' ) );
		if (
			'' === $host
			|| 'localhost' === $host
			|| 0 === strpos( $host, 'localhost.' )
			|| '.local' === substr( $host, -6 )
			|| '.internal' === substr( $host, -9 )
			|| '.localhost' === substr( $host, -10 )
		) {
			return false;
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		static $dns_safety_cache = [];
		if ( array_key_exists( $host, $dns_safety_cache ) ) {
			return $dns_safety_cache[ $host ];
		}

		if ( function_exists( 'gethostbynamel' ) ) {
			$ips = @gethostbynamel( $host );
			if ( is_array( $ips ) && ! empty( $ips ) ) {
				foreach ( $ips as $ip ) {
					if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
						$dns_safety_cache[ $host ] = false;
						return false;
					}
				}
			}
		}

		$dns_safety_cache[ $host ] = true;
		return true;
	}

	/**
	 * ثبت یک وب‌هوک جدید با تولید کلید امضای تصادفی و ذخیره رمزنگاری‌شده در Secret_Vault.
	 * کلید امضای خام (signing_secret) فقط یک بار در همین پاسخ بازگردانده می‌شود.
	 *
	 * @param string[] $events
	 * @return array<string, mixed>|WP_Error
	 */
	public function register_webhook(
		string $url,
		array $events = [],
		string $label = '',
		string $agency_id = ''
	) {
		$clean_url = esc_url_raw( trim( $url ) );
		if ( ! self::is_safe_webhook_url( $clean_url ) ) {
			return new WP_Error(
				'mcp_unsafe_webhook_url',
				'Webhook URL must use HTTPS and point to a public non-private host (SSRF protection).'
			);
		}

		$clean_events = [];
		foreach ( $events as $ev ) {
			if ( is_string( $ev ) ) {
				$ev_trim = strtolower( trim( $ev ) );
				if ( in_array( $ev_trim, self::ALLOWED_EVENTS, true ) ) {
					$clean_events[] = $ev_trim;
				}
			}
		}
		$clean_events = array_values( array_unique( $clean_events ) );
		if ( empty( $clean_events ) ) {
			$clean_events = [ 'mutation.applied', 'mutation.verification_mismatch', 'anomaly.detected' ];
		}

		$store = $this->load_store();
		if ( count( $store ) >= self::MAX_WEBHOOKS ) {
			return new WP_Error(
				'mcp_webhook_limit_reached',
				sprintf( 'Maximum of %d webhooks can be registered per site.', self::MAX_WEBHOOKS )
			);
		}

		$raw_secret = 'whsec_' . bin2hex( random_bytes( 24 ) );
		$envelope   = Secret_Vault::encrypt( $raw_secret, self::SECRET_VAULT_CONTEXT );
		if ( is_wp_error( $envelope ) ) {
			return $envelope;
		}

		$id         = 'wh_' . bin2hex( random_bytes( 8 ) );
		$clean_ag   = substr( sanitize_key( $agency_id ), 0, 48 );
		$clean_lbl  = sanitize_text_field( '' !== trim( $label ) ? $label : 'Agency Webhook' );
		$created_at = gmdate( 'Y-m-d H:i:s' );

		$store[ $id ] = [
			'id'                   => $id,
			'label'                => $clean_lbl,
			'agency_id'            => $clean_ag,
			'url'                  => $clean_url,
			'events'               => $clean_events,
			'secret_envelope'      => $envelope,
			'secret_prefix'        => substr( $raw_secret, 0, 10 ) . '***',
			'enabled'              => true,
			'auto_paused'          => false,
			'created_at'           => $created_at,
			'deliveries_count'     => 0,
			'consecutive_failures' => 0,
			'last_status'          => '',
			'last_http_code'       => 0,
			'last_error'           => '',
			'last_delivered_at'    => '',
		];

		update_option( self::OPTION_KEY, $store, false );

		return [
			'webhook'        => $this->sanitize_webhook_for_output( $store[ $id ] ),
			'signing_secret' => $raw_secret,
			'signature_spec' => [
				'header'    => 'X-WP-SEO-MCP-Signature',
				'timestamp' => 'X-WP-SEO-MCP-Timestamp',
				'format'    => 'sha256=HMAC_SHA256(timestamp + "." + raw_json_body, signing_secret)',
			],
		];
	}

	/**
	 * فهرست وب‌هوک‌های ثبت‌شده بدون افشای کلید یا پاکت رمزنگاری‌شده.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_webhooks(): array {
		$out = [];
		foreach ( $this->load_store() as $row ) {
			if ( is_array( $row ) ) {
				$out[] = $this->sanitize_webhook_for_output( $row );
			}
		}
		return $out;
	}

	public function delete_webhook( string $webhook_id ): bool {
		$clean_id = sanitize_key( trim( $webhook_id ) );
		if ( '' === $clean_id ) {
			return false;
		}
		$store = $this->load_store();
		if ( ! isset( $store[ $clean_id ] ) ) {
			return false;
		}
		unset( $store[ $clean_id ] );
		update_option( self::OPTION_KEY, $store, false );
		return true;
	}

	/**
	 * خلاصه سبک وضعیت وب‌هوک‌ها برای wp-seo://site/health-snapshot.
	 *
	 * @return array<string, mixed>
	 */
	public function get_summary(): array {
		$store      = $this->load_store();
		$active     = 0;
		$paused     = 0;
		$failing    = 0;
		$last_at    = '';
		$last_state = '';

		foreach ( $store as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$is_paused = ! empty( $row['auto_paused'] );
			if ( $is_paused ) {
				$paused++;
			} elseif ( ! empty( $row['enabled'] ) ) {
				$active++;
			}
			if ( (int) ( $row['consecutive_failures'] ?? 0 ) >= 3 ) {
				$failing++;
			}
			$at = (string) ( $row['last_delivered_at'] ?? '' );
			if ( '' !== $at && $at > $last_at ) {
				$last_at    = $at;
				$last_state = (string) ( $row['last_status'] ?? '' );
			}
		}

		return [
			'total_count'          => count( $store ),
			'active_count'         => $active,
			'paused_count'         => $paused,
			'failing_count'        => $failing,
			'last_delivery_status' => $last_state,
			'last_delivery_at'     => $last_at,
		];
	}

	/**
	 * ارسال تست امضاشده (webhook.test) برای بررسی اتصال و اعتبارسنجی HMAC در سمت Agency Hub.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function send_test_ping( string $webhook_id ) {
		$clean_id = sanitize_key( trim( $webhook_id ) );
		$store    = $this->load_store();
		if ( '' === $clean_id || ! isset( $store[ $clean_id ] ) ) {
			return new WP_Error( 'mcp_webhook_not_found', 'Webhook ID not found.' );
		}

		return $this->dispatch_event(
			'webhook.test',
			[
				'message'        => 'WP SEO MCP Agency Federation webhook verification ping.',
				'plugin_version' => defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '2.6.0',
			],
			$clean_id,
			true
		);
	}

	/**
	 * ارسال یک رویداد امضاشده با HMAC-SHA256 به تمام وب‌هوک‌های فعالِ مشترک (یا یک وب‌هوک مشخص).
	 *
	 * @return array<string, mixed>
	 */
	public function dispatch_event(
		string $event,
		array $data,
		?string $target_webhook_id = null,
		bool $bypass_subscription = false
	): array {
		$clean_event = strtolower( trim( $event ) );
		if ( ! in_array( $clean_event, self::ALLOWED_EVENTS, true ) ) {
			return [
				'event'      => $clean_event,
				'dispatched' => 0,
				'succeeded'  => 0,
				'failed'     => 0,
				'deliveries' => [],
			];
		}

		$store = $this->load_store();
		if ( empty( $store ) ) {
			return [
				'event'      => $clean_event,
				'dispatched' => 0,
				'succeeded'  => 0,
				'failed'     => 0,
				'deliveries' => [],
			];
		}

		$site_id    = self::get_site_id();
		$site_url   = home_url( '/' );
		$deliveries = [];
		$succeeded  = 0;
		$failed     = 0;
		$modified   = false;

		foreach ( $store as $id => &$row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( null !== $target_webhook_id && $id !== $target_webhook_id ) {
				continue;
			}
			if ( empty( $row['enabled'] ) || ( ! empty( $row['auto_paused'] ) && ! $bypass_subscription ) ) {
				continue;
			}
			$subscribed = is_array( $row['events'] ?? null ) ? $row['events'] : [];
			if ( ! $bypass_subscription && ! in_array( $clean_event, $subscribed, true ) ) {
				continue;
			}

			$url = (string) ( $row['url'] ?? '' );
			if ( ! self::is_safe_webhook_url( $url ) ) {
				$failed++;
				$deliveries[] = [
					'webhook_id' => $id,
					'status'     => 'blocked_ssrf',
					'http_code'  => 0,
					'error'      => 'Webhook URL failed SSRF validation.',
				];
				continue;
			}

			$envelope = isset( $row['secret_envelope'] ) && is_array( $row['secret_envelope'] ) ? $row['secret_envelope'] : [];
			$secret   = Secret_Vault::decrypt( $envelope, self::SECRET_VAULT_CONTEXT );
			if ( is_wp_error( $secret ) || '' === $secret ) {
				$failed++;
				$row['consecutive_failures'] = (int) ( $row['consecutive_failures'] ?? 0 ) + 1;
				$row['last_status']          = 'decrypt_error';
				$row['last_error']           = is_wp_error( $secret ) ? $secret->get_error_message() : 'Empty secret.';
				$row['last_delivered_at']    = gmdate( 'Y-m-d H:i:s' );
				$modified                    = true;
				$deliveries[]                = [
					'webhook_id' => $id,
					'status'     => 'decrypt_error',
					'http_code'  => 0,
					'error'      => $row['last_error'],
				];
				continue;
			}

			$delivery_id = 'dlv_' . bin2hex( random_bytes( 8 ) );
			$timestamp   = (string) time();
			$payload_arr = [
				'event'       => $clean_event,
				'delivery_id' => $delivery_id,
				'timestamp'   => (int) $timestamp,
				'site_id'     => $site_id,
				'site_url'    => $site_url,
				'agency_id'   => (string) ( $row['agency_id'] ?? '' ),
				'data'        => $data,
			];
			$raw_body    = (string) wp_json_encode( $payload_arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$signature   = self::compute_signature( $raw_body, $timestamp, $secret );

			$res = wp_safe_remote_post(
				$url,
				[
					'timeout'            => 5,
					'redirection'        => 0,
					'reject_unsafe_urls' => true,
					'headers'            => [
						'Content-Type'              => 'application/json; charset=utf-8',
						'User-Agent'                => 'WP-SEO-MCP-Webhook/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '2.6.0' ),
						'X-WP-SEO-MCP-Event'        => $clean_event,
						'X-WP-SEO-MCP-Delivery'     => $delivery_id,
						'X-WP-SEO-MCP-Timestamp'    => $timestamp,
						'X-WP-SEO-MCP-Signature'    => $signature,
						'X-WP-SEO-MCP-Site-Id'      => $site_id,
					],
					'body'               => $raw_body,
				]
			);

			$modified                 = true;
			$row['deliveries_count']  = (int) ( $row['deliveries_count'] ?? 0 ) + 1;
			$row['last_delivered_at'] = gmdate( 'Y-m-d H:i:s' );

			if ( is_wp_error( $res ) ) {
				$failed++;
				$row['consecutive_failures'] = (int) ( $row['consecutive_failures'] ?? 0 ) + 1;
				$row['last_status']          = 'network_error';
				$row['last_http_code']       = 0;
				$row['last_error']           = $res->get_error_message();
				if ( $row['consecutive_failures'] >= self::MAX_CONSECUTIVE_FAILURES ) {
					$row['auto_paused'] = true;
				}
				$deliveries[] = [
					'webhook_id'  => $id,
					'delivery_id' => $delivery_id,
					'status'      => 'network_error',
					'http_code'   => 0,
					'error'       => $row['last_error'],
					'auto_paused' => ! empty( $row['auto_paused'] ),
				];
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $res );
			$row['last_http_code'] = $code;

			if ( $code >= 200 && $code < 300 ) {
				$succeeded++;
				$row['consecutive_failures'] = 0;
				$row['auto_paused']          = false;
				$row['last_status']          = 'ok';
				$row['last_error']           = '';
				$deliveries[]                = [
					'webhook_id'  => $id,
					'delivery_id' => $delivery_id,
					'status'      => 'ok',
					'http_code'   => $code,
				];
			} else {
				$failed++;
				$row['consecutive_failures'] = (int) ( $row['consecutive_failures'] ?? 0 ) + 1;
				$row['last_status']          = 'http_error';
				$row['last_error']           = sprintf( 'Remote endpoint returned HTTP %d.', $code );
				if ( $row['consecutive_failures'] >= self::MAX_CONSECUTIVE_FAILURES ) {
					$row['auto_paused'] = true;
				}
				$deliveries[] = [
					'webhook_id'  => $id,
					'delivery_id' => $delivery_id,
					'status'      => 'http_error',
					'http_code'   => $code,
					'error'       => $row['last_error'],
					'auto_paused' => ! empty( $row['auto_paused'] ),
				];
			}
		}
		unset( $row );

		if ( $modified ) {
			update_option( self::OPTION_KEY, $store, false );
		}

		return [
			'event'      => $clean_event,
			'dispatched' => count( $deliveries ),
			'succeeded'  => $succeeded,
			'failed'     => $failed,
			'deliveries' => $deliveries,
		];
	}

	/**
	 * تولید هدر امضای استاندارد HMAC-SHA256 روی "{timestamp}.{raw_body}".
	 */
	public static function compute_signature( string $raw_body, string $timestamp, string $secret ): string {
		return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
	}

	/**
	 * اعتبارسنجی امضا و پنجره زمانی مقاوم در برابر Replay Attack (برای Agency Hub و تست‌های خودکار).
	 */
	public static function verify_signature(
		string $raw_body,
		string $timestamp,
		string $signature_header,
		string $secret,
		int $tolerance_sec = self::DEFAULT_TOLERANCE_SEC,
		?int $now = null
	): bool {
		if ( '' === $secret || '' === $signature_header || ! ctype_digit( trim( $timestamp ) ) ) {
			return false;
		}
		$ts     = (int) trim( $timestamp );
		$now_ts = null !== $now ? $now : time();
		if ( abs( $now_ts - $ts ) > max( 1, $tolerance_sec ) ) {
			return false;
		}
		$expected = self::compute_signature( $raw_body, trim( $timestamp ), $secret );
		return hash_equals( $expected, trim( $signature_header ) );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function load_store(): array {
		$raw = get_option( self::OPTION_KEY, [] );
		return is_array( $raw ) ? $raw : [];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function sanitize_webhook_for_output( array $row ): array {
		return [
			'id'                   => (string) ( $row['id'] ?? '' ),
			'label'                => (string) ( $row['label'] ?? '' ),
			'agency_id'            => (string) ( $row['agency_id'] ?? '' ),
			'url'                  => (string) ( $row['url'] ?? '' ),
			'events'               => is_array( $row['events'] ?? null ) ? array_values( $row['events'] ) : [],
			'secret_prefix'        => (string) ( $row['secret_prefix'] ?? 'whsec_***' ),
			'enabled'              => ! empty( $row['enabled'] ),
			'auto_paused'          => ! empty( $row['auto_paused'] ),
			'created_at'           => (string) ( $row['created_at'] ?? '' ),
			'deliveries_count'     => (int) ( $row['deliveries_count'] ?? 0 ),
			'consecutive_failures' => (int) ( $row['consecutive_failures'] ?? 0 ),
			'last_status'          => (string) ( $row['last_status'] ?? '' ),
			'last_http_code'       => (int) ( $row['last_http_code'] ?? 0 ),
			'last_error'           => (string) ( $row['last_error'] ?? '' ),
			'last_delivered_at'    => (string) ( $row['last_delivered_at'] ?? '' ),
		];
	}
}
