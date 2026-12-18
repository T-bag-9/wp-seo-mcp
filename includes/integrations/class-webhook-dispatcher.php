<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Secret_Vault;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( Atomic_Lock::class ) && defined( 'WP_SEO_MCP_DIR' ) && file_exists( WP_SEO_MCP_DIR . 'includes/security/class-atomic-lock.php' ) ) {
	require_once WP_SEO_MCP_DIR . 'includes/security/class-atomic-lock.php';
}

/**
 * موتور وب‌هوک‌های امن و فدراسیون چندسایته (Agency Federation Webhook Dispatcher):
 * ارسال رویدادهای کلیدی سئو (تغییرات، ناسازگاری تایید پس‌ازنوشتن، عملیات گروهی و ناهنجاری‌ها)
 * با امضای HMAC-SHA256 مقاوم در برابر Replay، رمزنگاری کلید امضا در Secret_Vault و گارد کامل SSRF.
 */
class Webhook_Dispatcher {

	public const OPTION_KEY               = 'wp_seo_mcp_webhooks';
	public const OUTBOX_OPTION_KEY        = 'wp_seo_mcp_webhook_outbox';
	public const OUTBOX_LOCK_KEY          = '_wp_seo_mcp_lock_webhook_outbox';
	public const CRON_HOOK                = 'wp_seo_mcp_process_webhook_outbox';
	public const SITE_ID_OPTION_KEY       = 'wp_seo_mcp_site_id';
	public const SECRET_VAULT_CONTEXT     = 'webhook-v1';
	public const MAX_WEBHOOKS             = 10;
	public const MAX_OUTBOX_ITEMS         = 100;
	public const MAX_RETRY_ATTEMPTS       = 3;
	public const MAX_CONSECUTIVE_FAILURES = 10;
	public const DEFAULT_TOLERANCE_SEC    = 300;
	public const OUTBOX_STATUS_PENDING    = 'pending';
	public const OUTBOX_STATUS_PROCESSING = 'processing';
	public const OUTBOX_STATUS_SENT       = 'sent';
	public const OUTBOX_STATUS_FAILED     = 'failed';

	private const RETRY_BACKOFF_SECONDS = [ 30, 120, 600 ];

	/** @var callable|null */
	private static $dns_resolver = null;

	/** @var string[] Last CURLOPT_RESOLVE entries pinned via execute_with_pinned_dns (for diagnostics/tests). */
	private static array $last_pinned_resolve = [];

	public const ALLOWED_EVENTS = [
		'mutation.applied',
		'mutation.staged',
		'mutation.verification_mismatch',
		'bulk.step_applied',
		'anomaly.detected',
		'perf.regression_detected',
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
				$this->enqueue_event(
					'mutation.applied',
					[
						'post_id'   => $post_id,
						'field_key' => $field_key,
						'log_id'    => $log_id,
					],
					'mutation.applied:' . $post_id . ':' . $log_id
				);
			},
			25,
			3
		);

		add_action(
			'wp_seo_mcp_mutation_staged',
			function ( int $post_id, string $field_key, int $log_id, string $risk_level = 'medium', string $batch_id = '' ): void {
				$this->enqueue_event(
					'mutation.staged',
					[
						'post_id'    => $post_id,
						'field_key'  => $field_key,
						'log_id'     => $log_id,
						'risk_level' => $risk_level,
						'batch_id'   => $batch_id,
					],
					'mutation.staged:' . $post_id . ':' . $log_id
				);
			},
			25,
			5
		);

		add_action(
			'wp_seo_mcp_write_verification_mismatch',
			function ( int $post_id, string $field_key, int $log_id, array $verification ): void {
				$this->enqueue_event(
					'mutation.verification_mismatch',
					[
						'post_id'      => $post_id,
						'field_key'    => $field_key,
						'log_id'       => $log_id,
						'verification' => $verification,
					],
					'mutation.verification_mismatch:' . $post_id . ':' . $log_id
				);
			},
			25,
			4
		);

		add_action(
			'wp_seo_mcp_bulk_step_applied',
			function ( array $post_ids, string $batch_id ): void {
				$this->enqueue_event(
					'bulk.step_applied',
					[
						'batch_id'       => $batch_id,
						'post_ids_count' => count( $post_ids ),
						'post_ids'       => array_slice( array_values( array_map( 'intval', $post_ids ) ), 0, 25 ),
					],
					'bulk.step_applied:' . $batch_id . ':' . count( $post_ids )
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
				$this->enqueue_event(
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
	 * بازنشانی وضعیت ثبت هوک‌ها و DNS Resolver سفارشی (فقط برای محیط تست CLI).
	 */
	public static function reset_hooks_state(): void {
		self::$hooks_registered    = false;
		self::$dns_resolver        = null;
		self::$last_pinned_resolve = [];
	}

	/**
	 * @return string[]
	 */
	public static function get_last_pinned_resolve(): array {
		return self::$last_pinned_resolve;
	}

	/**
	 * تزریق DNS Resolver سفارشی برای تست قطعی IPv6/Fail-Closed بدون وابستگی به شبکه.
	 */
	public static function set_dns_resolver( ?callable $resolver ): void {
		self::$dns_resolver = $resolver;
	}

	/**
	 * اعتبارسنجی امن URL مقصد وب‌هوک: اجبار HTTPS + بررسی A/AAAA (IPv6) + رفتار Fail-Closed.
	 */
	public static function is_safe_webhook_url( string $url ): bool {
		return self::is_safe_public_url( $url, true, null );
	}

	/**
	 * اعتبارسنجی عمومی ضد SSRF (قابل استفاده مشترک در Webhook_Dispatcher و Tool_Site_Health):
	 * بررسی IPv4/IPv6 خصوصی/رزروشده، IPv4-mapped IPv6، رکوردهای DNS A و AAAA و Fail-Closed در خطای DNS.
	 */
	public static function is_safe_public_url( string $url, bool $https_only = true, ?string $same_site_host = null ): bool {
		return null !== self::resolve_safe_public_url( $url, $https_only, $same_site_host );
	}

	/**
	 * اعتبارسنجی ضد SSRF و بازگرداندن جزئیات DNS اعتبارسنجی‌شده برای Pinning از طریق CURLOPT_RESOLVE
	 * (جلوگیری از حمله DNS Rebinding میان مرحله اعتبارسنجی و درخواست واقعی HTTP).
	 *
	 * @return array{url: string, scheme: string, host: string, port: int, ips: string[], is_ip: bool, resolve_entries: string[]}|null
	 */
	public static function resolve_safe_public_url( string $url, bool $https_only = true, ?string $same_site_host = null ): ?array {
		$trimmed = trim( $url );
		if ( '' === $trimmed || strlen( $trimmed ) > 2048 || ( $https_only && strlen( $trimmed ) > 500 ) ) {
			return null;
		}
		$parsed = wp_parse_url( $trimmed );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return null;
		}
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( $https_only ) {
			if ( 'https' !== $scheme ) {
				return null;
			}
		} elseif ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return null;
		}

		$port = isset( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( $port < 1 || $port > 65535 ) {
			return null;
		}

		$host = strtolower( trim( (string) $parsed['host'], '[]' ) );
		if (
			'' === $host
			|| 'localhost' === $host
			|| str_starts_with( $host, 'localhost.' )
			|| str_ends_with( $host, '.local' )
			|| str_ends_with( $host, '.internal' )
			|| str_ends_with( $host, '.localhost' )
		) {
			return null;
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( ! self::is_safe_public_ip( $host ) ) {
				return null;
			}
			return [
				'url'             => $trimmed,
				'scheme'          => $scheme,
				'host'            => $host,
				'port'            => $port,
				'ips'             => [ $host ],
				'is_ip'           => true,
				'resolve_entries' => [],
			];
		}

		// Same-site host in broken-link probe skips external DNS resolution check.
		if ( null !== $same_site_host && '' !== $same_site_host && strtolower( $same_site_host ) === $host ) {
			return [
				'url'             => $trimmed,
				'scheme'          => $scheme,
				'host'            => $host,
				'port'            => $port,
				'ips'             => [],
				'is_ip'           => false,
				'resolve_entries' => [],
			];
		}

		$ips = self::resolve_host_ips( $host );
		if ( empty( $ips ) ) {
			// Fail-Closed: unresolvable hostname is never treated as safe.
			return null;
		}

		$validated_ips = [];
		foreach ( $ips as $ip ) {
			if ( ! self::is_safe_public_ip( $ip ) ) {
				return null;
			}
			$validated_ips[] = trim( $ip, " \t\n\r\0\x0B[]" );
		}

		$formatted_ips = array_map(
			static fn( string $ip ): string => ( false !== strpos( $ip, ':' ) ) ? '[' . $ip . ']' : $ip,
			$validated_ips
		);

		return [
			'url'             => $trimmed,
			'scheme'          => $scheme,
			'host'            => $host,
			'port'            => $port,
			'ips'             => $validated_ips,
			'is_ip'           => false,
			'resolve_entries' => [ $host . ':' . $port . ':' . implode( ',', $formatted_ips ) ],
		];
	}

	/**
	 * اجرای درخواست HTTP با Pin کردن DNS معتبر در libcurl (CURLOPT_RESOLVE) از طریق هوک http_api_curl
	 * تا از DNS Rebinding جلوگیری شود و پس از پایان درخواست هوک به‌صورت تضمینی حذف گردد.
	 *
	 * @param array{url: string, scheme: string, host: string, port: int, ips: string[], is_ip: bool, resolve_entries: string[]} $resolved
	 * @param callable $request_fn
	 * @return mixed
	 */
	public static function execute_with_pinned_dns( array $resolved, callable $request_fn ) {
		$resolve_entries           = is_array( $resolved['resolve_entries'] ?? null ) ? $resolved['resolve_entries'] : [];
		self::$last_pinned_resolve = $resolve_entries;

		if ( empty( $resolve_entries ) || ! function_exists( 'add_action' ) ) {
			return $request_fn();
		}

		$target_host = strtolower( (string) ( $resolved['host'] ?? '' ) );
		$target_port = (int) ( $resolved['port'] ?? 443 );

		$pin_callback = static function ( $handle, $parsed_args = null, $req_url = '' ) use ( $target_host, $target_port, $resolve_entries ): void {
			if ( is_string( $req_url ) && '' !== $req_url ) {
				$req_parts = wp_parse_url( $req_url );
				$req_host  = is_array( $req_parts ) ? strtolower( trim( (string) ( $req_parts['host'] ?? '' ), '[]' ) ) : '';
				$req_sch   = is_array( $req_parts ) ? strtolower( (string) ( $req_parts['scheme'] ?? 'https' ) ) : 'https';
				$req_port  = ( is_array( $req_parts ) && isset( $req_parts['port'] ) )
					? (int) $req_parts['port']
					: ( 'https' === $req_sch ? 443 : 80 );
				if ( '' !== $req_host && ( $req_host !== $target_host || $req_port !== $target_port ) ) {
					return;
				}
			}

			if ( function_exists( 'curl_setopt' ) && ( is_resource( $handle ) || $handle instanceof \CurlHandle ) ) {
				if ( defined( 'CURLOPT_RESOLVE' ) ) {
					@curl_setopt( $handle, CURLOPT_RESOLVE, $resolve_entries );
				}
				if ( defined( 'CURLOPT_FOLLOWLOCATION' ) && is_array( $parsed_args ) && 0 === (int) ( $parsed_args['redirection'] ?? 0 ) ) {
					@curl_setopt( $handle, CURLOPT_FOLLOWLOCATION, false );
				}
			}
		};

		add_action( 'http_api_curl', $pin_callback, 99, 3 );
		try {
			return $request_fn();
		} finally {
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'http_api_curl', $pin_callback, 99 );
			}
		}
	}

	/**
	 * بررسی عمومی و غیرخصوصی بودن آدرس IP (پشتیبانی کامل از IPv4، IPv6 و IPv4-mapped IPv6).
	 */
	public static function is_safe_public_ip( string $ip ): bool {
		$clean = trim( $ip, " \t\n\r\0\x0B[]" );
		if ( false === filter_var( $clean, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		if ( false === filter_var( $clean, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		// Explicitly check IPv4-mapped IPv6 (::ffff:a.b.c.d) and IPv6 ULA/link-local/loopback/unspecified.
		$packed = @inet_pton( $clean );
		if ( false === $packed ) {
			return false;
		}
		if ( 16 === strlen( $packed ) ) {
			if ( 0 === strncmp( $packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff", 12 ) ) {
				$v4 = @inet_ntop( substr( $packed, 12, 4 ) );
				if ( false === $v4 || false === filter_var( $v4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					return false;
				}
			}
			$first = ord( $packed[0] );
			$sec   = ord( $packed[1] );
			// fc00::/7 (ULA), fe80::/10 (Link-Local), ff00::/8 (Multicast)
			if ( ( $first & 0xFE ) === 0xFC || ( 0xFE === $first && ( $sec & 0xC0 ) === 0x80 ) || 0xFF === $first ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * استخراج تمام IPهای A و AAAA برای یک دامنه (با پشتیبانی از Resolver تستی).
	 *
	 * @return string[]
	 */
	public static function resolve_host_ips( string $host ): array {
		if ( null !== self::$dns_resolver ) {
			$res = ( self::$dns_resolver )( $host );
			return is_array( $res ) ? array_values( array_filter( array_map( 'strval', $res ) ) ) : [];
		}

		$ips = [];
		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
			if ( is_array( $records ) ) {
				foreach ( $records as $rec ) {
					if ( ! is_array( $rec ) ) {
						continue;
					}
					if ( ! empty( $rec['ip'] ) && is_string( $rec['ip'] ) ) {
						$ips[] = $rec['ip'];
					} elseif ( ! empty( $rec['ipv6'] ) && is_string( $rec['ipv6'] ) ) {
						$ips[] = $rec['ipv6'];
					}
				}
			}
		}

		if ( empty( $ips ) && function_exists( 'gethostbynamel' ) ) {
			$v4_list = @gethostbynamel( $host );
			if ( is_array( $v4_list ) ) {
				foreach ( $v4_list as $ip ) {
					if ( is_string( $ip ) && '' !== $ip ) {
						$ips[] = $ip;
					}
				}
			}
		}

		return array_values( array_unique( $ips ) );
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

		$outbox_stats = $this->get_outbox_stats();

		return [
			'total_count'          => count( $store ),
			'active_count'         => $active,
			'paused_count'         => $paused,
			'failing_count'        => $failing,
			'last_delivery_status' => $last_state,
			'last_delivery_at'     => $last_at,
			'outbox_pending'       => $outbox_stats['pending'],
			'outbox_failed'        => $outbox_stats['failed'],
		];
	}

	/**
	 * آمار صف Outbox وب‌هوک‌ها.
	 *
	 * @return array{total: int, pending: int, processing: int, sent: int, failed: int}
	 */
	public function get_outbox_stats(): array {
		$stats  = [
			'total'      => 0,
			'pending'    => 0,
			'processing' => 0,
			'sent'       => 0,
			'failed'     => 0,
		];
		$outbox = $this->load_outbox();
		foreach ( $outbox as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$stats['total']++;
			$st = (string) ( $item['status'] ?? self::OUTBOX_STATUS_PENDING );
			if ( isset( $stats[ $st ] ) ) {
				$stats[ $st ]++;
			}
		}
		return $stats;
	}

	/**
	 * ثبت ناهمگام رویداد در صف Outbox پایدار (wp_options) با کلید Idempotency و زمان‌بندی WP-Cron.
	 * روی سایت‌های واقعی < 5ms زمان می‌برد و عملیات Mutation را مسدود نمی‌کند.
	 *
	 * @return array{queued: int, deduplicated: int, async: bool}
	 */
	public function enqueue_event( string $event, array $data, string $idempotency_key = '' ): array {
		$clean_event = strtolower( trim( $event ) );
		if ( ! in_array( $clean_event, self::ALLOWED_EVENTS, true ) ) {
			return [ 'queued' => 0, 'deduplicated' => 0, 'async' => true ];
		}

		$store = $this->load_store();
		if ( empty( $store ) ) {
			return [ 'queued' => 0, 'deduplicated' => 0, 'async' => true ];
		}

		$targets = [];
		foreach ( $store as $id => $row ) {
			if ( ! is_array( $row ) || empty( $row['enabled'] ) || ! empty( $row['auto_paused'] ) ) {
				continue;
			}
			$subscribed = is_array( $row['events'] ?? null ) ? $row['events'] : [];
			if ( in_array( $clean_event, $subscribed, true ) ) {
				$targets[] = (string) $id;
			}
		}
		if ( empty( $targets ) ) {
			return [ 'queued' => 0, 'deduplicated' => 0, 'async' => true ];
		}

		$lock_val = Atomic_Lock::acquire( self::OUTBOX_LOCK_KEY, Atomic_Lock::LOCK_TTL_SECONDS );
		if ( null === $lock_val ) {
			return [ 'queued' => 0, 'deduplicated' => 0, 'async' => true ];
		}

		$queued       = 0;
		$deduplicated = 0;
		$now          = time();

		try {
			Atomic_Lock::flush_option_cache( self::OUTBOX_OPTION_KEY );
			$outbox = $this->load_outbox();

			$existing_idem = [];
			foreach ( $outbox as $item ) {
				if ( is_array( $item ) && ! empty( $item['idempotency_key'] ) ) {
					$existing_idem[ (string) $item['idempotency_key'] ] = true;
				}
			}

			foreach ( $targets as $wh_id ) {
				$idem = '' !== trim( $idempotency_key )
					? substr( hash( 'sha256', $wh_id . '|' . trim( $idempotency_key ) ), 0, 32 )
					: 'dlv_' . bin2hex( random_bytes( 8 ) );

				if ( isset( $existing_idem[ $idem ] ) ) {
					$deduplicated++;
					continue;
				}

				$delivery_id = 'dlv_' . bin2hex( random_bytes( 8 ) );
				$outbox[ $delivery_id ] = [
					'delivery_id'     => $delivery_id,
					'webhook_id'      => $wh_id,
					'event'           => $clean_event,
					'data'            => $data,
					'idempotency_key' => $idem,
					'status'          => self::OUTBOX_STATUS_PENDING,
					'attempts'        => 0,
					'next_attempt_at' => $now,
					'created_at'      => $now,
					'updated_at'      => $now,
					'last_http_code'  => 0,
					'last_error'      => '',
				];
				$existing_idem[ $idem ] = true;
				$queued++;
			}

			if ( $queued > 0 ) {
				$outbox = $this->trim_outbox_capacity( $outbox );
				Atomic_Lock::commit_under_lock(
					self::OUTBOX_LOCK_KEY,
					$lock_val,
					static function () use ( $outbox ): void {
						update_option( self::OUTBOX_OPTION_KEY, $outbox, false );
					}
				);
			}
		} finally {
			Atomic_Lock::release( self::OUTBOX_LOCK_KEY, $lock_val );
		}

		$is_async = function_exists( 'wp_schedule_single_event' );
		if ( function_exists( 'apply_filters' ) ) {
			$is_async = (bool) apply_filters( 'wp_seo_mcp_webhook_async', $is_async );
		}

		if ( $queued > 0 ) {
			if ( $is_async ) {
				$this->schedule_outbox_cron( $now + 1 );
			} else {
				$this->process_outbox( max( 10, $queued ), 6.0, $now );
			}
		}

		return [
			'queued'       => $queued,
			'deduplicated' => $deduplicated,
			'async'        => $is_async,
		];
	}

	/**
	 * پردازشگر صف Outbox (قابل اجرا توسط WP-Cron یا Cron خارجی با بودجه زمانی ۶ ثانیه‌ای و Exponential Backoff).
	 *
	 * @return array{processed: int, sent: int, retried: int, failed: int, remaining_pending: int}
	 */
	public function process_outbox( int $batch_limit = 10, float $time_budget_sec = 6.0, ?int $now_override = null ): array {
		$started_at  = microtime( true );
		$batch_limit = max( 1, min( 25, $batch_limit ) );
		$now         = $now_override ?? time();

		$claimed  = [];
		$lock_val = Atomic_Lock::acquire( self::OUTBOX_LOCK_KEY, Atomic_Lock::LOCK_TTL_SECONDS );
		if ( null === $lock_val ) {
			return [ 'processed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'remaining_pending' => 0 ];
		}

		try {
			Atomic_Lock::flush_option_cache( self::OUTBOX_OPTION_KEY );
			$outbox   = $this->load_outbox();
			$modified = false;

			foreach ( $outbox as $dlv_id => &$item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$st = (string) ( $item['status'] ?? self::OUTBOX_STATUS_PENDING );
				// Recover stale processing items (> 120s) back to pending.
				if ( self::OUTBOX_STATUS_PROCESSING === $st && ( $now - (int) ( $item['updated_at'] ?? 0 ) ) >= 120 ) {
					$item['status']     = self::OUTBOX_STATUS_PENDING;
					$st                 = self::OUTBOX_STATUS_PENDING;
					$item['updated_at'] = $now;
					$modified           = true;
				}
				if ( self::OUTBOX_STATUS_PENDING !== $st ) {
					continue;
				}
				if ( (int) ( $item['next_attempt_at'] ?? 0 ) > $now ) {
					continue;
				}
				if ( count( $claimed ) >= $batch_limit ) {
					break;
				}

				$item['status']     = self::OUTBOX_STATUS_PROCESSING;
				$item['attempts']   = (int) ( $item['attempts'] ?? 0 ) + 1;
				$item['updated_at'] = $now;
				$claimed[ $dlv_id ] = $item;
				$modified           = true;
			}
			unset( $item );

			if ( $modified ) {
				Atomic_Lock::commit_under_lock(
					self::OUTBOX_LOCK_KEY,
					$lock_val,
					static function () use ( $outbox ): void {
						update_option( self::OUTBOX_OPTION_KEY, $outbox, false );
					}
				);
			}
		} finally {
			Atomic_Lock::release( self::OUTBOX_LOCK_KEY, $lock_val );
		}

		if ( empty( $claimed ) ) {
			return [ 'processed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'remaining_pending' => $this->get_outbox_stats()['pending'] ];
		}

		$outcomes = [];
		foreach ( $claimed as $dlv_id => $item ) {
			if ( ! empty( $outcomes ) && ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				// Return unclaimed remainder back to pending for next tick.
				$outcomes[ $dlv_id ] = [ 'requeue' => true ];
				continue;
			}

			$res = $this->dispatch_event(
				(string) $item['event'],
				is_array( $item['data'] ?? null ) ? $item['data'] : [],
				(string) $item['webhook_id'],
				false
			);
			$dlv = $res['deliveries'][0] ?? null;
			if ( is_array( $dlv ) && 'ok' === ( $dlv['status'] ?? '' ) ) {
				$outcomes[ $dlv_id ] = [ 'status' => self::OUTBOX_STATUS_SENT, 'http_code' => (int) ( $dlv['http_code'] ?? 200 ), 'error' => '' ];
			} elseif ( null === $dlv ) {
				// Webhook deleted, disabled, or auto-paused -> mark failed (no further retries).
				$outcomes[ $dlv_id ] = [ 'status' => self::OUTBOX_STATUS_FAILED, 'http_code' => 0, 'error' => 'Webhook disabled, auto-paused, or deleted.' ];
			} else {
				$attempts  = (int) ( $item['attempts'] ?? 1 );
				$is_ssrf   = 'blocked_ssrf' === ( $dlv['status'] ?? '' );
				$can_retry = ! $is_ssrf && $attempts < self::MAX_RETRY_ATTEMPTS;
				if ( $can_retry ) {
					$backoff = self::RETRY_BACKOFF_SECONDS[ min( $attempts - 1, count( self::RETRY_BACKOFF_SECONDS ) - 1 ) ];
					$outcomes[ $dlv_id ] = [
						'status'          => self::OUTBOX_STATUS_PENDING,
						'next_attempt_at' => $now + $backoff,
						'http_code'       => (int) ( $dlv['http_code'] ?? 0 ),
						'error'           => (string) ( $dlv['error'] ?? 'Delivery error' ),
					];
				} else {
					$outcomes[ $dlv_id ] = [
						'status'    => self::OUTBOX_STATUS_FAILED,
						'http_code' => (int) ( $dlv['http_code'] ?? 0 ),
						'error'     => (string) ( $dlv['error'] ?? 'Delivery failed after max retries' ),
					];
				}
			}
		}

		$sent              = 0;
		$retried           = 0;
		$failed            = 0;
		$remaining_pending = 0;
		$next_due          = null;

		$lock_fin = Atomic_Lock::acquire( self::OUTBOX_LOCK_KEY, Atomic_Lock::LOCK_TTL_SECONDS );
		if ( null !== $lock_fin ) {
			try {
				Atomic_Lock::flush_option_cache( self::OUTBOX_OPTION_KEY );
				$outbox = $this->load_outbox();

				foreach ( $outcomes as $dlv_id => $out ) {
					if ( ! isset( $outbox[ $dlv_id ] ) || ! is_array( $outbox[ $dlv_id ] ) ) {
						continue;
					}
					if ( ! empty( $out['requeue'] ) ) {
						$outbox[ $dlv_id ]['status']     = self::OUTBOX_STATUS_PENDING;
						$outbox[ $dlv_id ]['attempts']   = max( 0, (int) ( $outbox[ $dlv_id ]['attempts'] ?? 1 ) - 1 );
						$outbox[ $dlv_id ]['updated_at'] = $now;
						continue;
					}
					$outbox[ $dlv_id ]['status']         = (string) $out['status'];
					$outbox[ $dlv_id ]['last_http_code'] = (int) ( $out['http_code'] ?? 0 );
					$outbox[ $dlv_id ]['last_error']     = (string) ( $out['error'] ?? '' );
					$outbox[ $dlv_id ]['updated_at']     = $now;
					if ( isset( $out['next_attempt_at'] ) ) {
						$outbox[ $dlv_id ]['next_attempt_at'] = (int) $out['next_attempt_at'];
					}

					if ( self::OUTBOX_STATUS_SENT === $out['status'] ) {
						$sent++;
					} elseif ( self::OUTBOX_STATUS_PENDING === $out['status'] ) {
						$retried++;
					} else {
						$failed++;
					}
				}

				foreach ( $outbox as $row ) {
					if ( is_array( $row ) && self::OUTBOX_STATUS_PENDING === ( $row['status'] ?? '' ) ) {
						$remaining_pending++;
						$due = (int) ( $row['next_attempt_at'] ?? $now );
						if ( null === $next_due || $due < $next_due ) {
							$next_due = $due;
						}
					}
				}

				$outbox = $this->trim_outbox_capacity( $outbox );
				Atomic_Lock::commit_under_lock(
					self::OUTBOX_LOCK_KEY,
					$lock_fin,
					static function () use ( $outbox ): void {
						update_option( self::OUTBOX_OPTION_KEY, $outbox, false );
					}
				);
			} finally {
				Atomic_Lock::release( self::OUTBOX_LOCK_KEY, $lock_fin );
			}
		}

		if ( $remaining_pending > 0 && null !== $next_due ) {
			$this->schedule_outbox_cron( max( $now + 5, $next_due ) );
		}

		return [
			'processed'         => $sent + $retried + $failed,
			'sent'              => $sent,
			'retried'           => $retried,
			'failed'            => $failed,
			'remaining_pending' => $remaining_pending,
		];
	}

	private function schedule_outbox_cron( int $timestamp ): void {
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
			$existing = wp_next_scheduled( self::CRON_HOOK );
			if ( false === $existing || (int) $existing > $timestamp ) {
				wp_schedule_single_event( $timestamp, self::CRON_HOOK );
			}
		}
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function load_outbox(): array {
		$raw = get_option( self::OUTBOX_OPTION_KEY, [] );
		return is_array( $raw ) ? $raw : [];
	}

	/**
	 * Keep Outbox strictly bounded (MAX_OUTBOX_ITEMS), evicting oldest finalized (sent/failed) items first.
	 *
	 * @param array<string, array<string, mixed>> $outbox
	 * @return array<string, array<string, mixed>>
	 */
	private function trim_outbox_capacity( array $outbox ): array {
		if ( count( $outbox ) <= self::MAX_OUTBOX_ITEMS ) {
			return $outbox;
		}
		foreach ( $outbox as $k => $row ) {
			if ( count( $outbox ) <= self::MAX_OUTBOX_ITEMS ) {
				break;
			}
			$st = is_array( $row ) ? (string) ( $row['status'] ?? '' ) : '';
			if ( in_array( $st, [ self::OUTBOX_STATUS_SENT, self::OUTBOX_STATUS_FAILED ], true ) ) {
				unset( $outbox[ $k ] );
			}
		}
		if ( count( $outbox ) > self::MAX_OUTBOX_ITEMS ) {
			$outbox = array_slice( $outbox, -self::MAX_OUTBOX_ITEMS, null, true );
		}
		return $outbox;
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

			$url      = (string) ( $row['url'] ?? '' );
			$resolved = self::resolve_safe_public_url( $url, true, null );
			if ( null === $resolved ) {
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

			$res = self::execute_with_pinned_dns(
				$resolved,
				static fn() => wp_safe_remote_post(
					$url,
					[
						'timeout'            => 5,
						'redirection'        => 0,
						'reject_unsafe_urls' => true,
						'headers'            => [
							'Content-Type'              => 'application/json; charset=utf-8',
							'User-Agent'                => 'WP-SEO-MCP-Webhook/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '4.1.0' ),
							'X-WP-SEO-MCP-Event'        => $clean_event,
							'X-WP-SEO-MCP-Delivery'     => $delivery_id,
							'X-WP-SEO-MCP-Timestamp'    => $timestamp,
							'X-WP-SEO-MCP-Signature'    => $signature,
							'X-WP-SEO-MCP-Site-Id'      => $site_id,
						],
						'body'               => $raw_body,
					]
				)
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
