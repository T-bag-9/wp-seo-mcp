<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;
use WP_REST_Request;
use function WP_SEO_MCP\get_settings;
use const WP_SEO_MCP_OPTION_KEY;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auth {

	public const TELEMETRY_OPTION_KEY = 'wp_seo_mcp_token_telemetry';

	public const ALLOWED_SCOPES = [
		'read_only',
		'meta_write',
		'content_write',
		'technical_admin',
	];

	public const ALLOWED_AGENCY_ROLES = [
		'owner',
		'agency_operator',
		'agency_auditor',
		'hub_monitor',
	];

	private string $current_client_id = '';

	/**
	 * @var string[]
	 */
	private array $current_scopes = [];

	private bool $authenticated = false;
	private string $current_rate_hash = '';
	private string $current_agency_id = '';
	private string $current_site_role = 'owner';
	private string $current_token_profile = '';
	/** @var string[] */
	private array $current_allowed_tools = [];
	/** @var string[] */
	private array $current_disabled_tools = [];

	public function get_current_client_id(): string {
		return $this->current_client_id;
	}

	/**
	 * @return string[]
	 */
	public function get_current_scopes(): array {
		return $this->current_scopes;
	}

	public function has_authenticated_client(): bool {
		return $this->authenticated;
	}

	public function current_token_has_scope( string $scope ): bool {
		if ( ! $this->authenticated ) {
			return false;
		}

		if ( in_array( $scope, $this->current_scopes, true ) ) {
			return true;
		}

		if ( 'read_only' === $scope ) {
			return ! empty(
				array_intersect(
					[ 'meta_write', 'content_write', 'technical_admin' ],
					$this->current_scopes
				)
			);
		}

		return false;
	}

	/**
	 * @param string[]             $scopes
	 * @param array<string, mixed> $constraints Optional agency/tool constraints: agency_id, site_role, tool_profile, allowed_tools, disabled_tools.
	 */
	public function set_client_context( string $client_id, array $scopes, array $constraints = [] ): void {
		$this->current_client_id = $client_id;
		$this->current_scopes    = array_values( array_unique( array_intersect( array_map( 'strval', $scopes ), self::ALLOWED_SCOPES ) ) );
		$this->authenticated     = '' !== $client_id;

		$this->current_agency_id = isset( $constraints['agency_id'] ) && is_string( $constraints['agency_id'] )
			? substr( sanitize_key( $constraints['agency_id'] ), 0, 48 )
			: '';
		$role = isset( $constraints['site_role'] ) && is_string( $constraints['site_role'] )
			? sanitize_key( $constraints['site_role'] )
			: 'owner';
		$this->current_site_role = in_array( $role, self::ALLOWED_AGENCY_ROLES, true ) ? $role : 'owner';

		$prof = isset( $constraints['tool_profile'] ) && is_string( $constraints['tool_profile'] )
			? sanitize_key( $constraints['tool_profile'] )
			: '';
		$this->current_token_profile = ( '' !== $prof && in_array( $prof, \WP_SEO_MCP\MCP\Tool_Registry::ALLOWED_PROFILES, true ) ) ? $prof : '';

		$this->current_allowed_tools = isset( $constraints['allowed_tools'] ) && is_array( $constraints['allowed_tools'] )
			? array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $constraints['allowed_tools'] ) ) ) ) )
			: [];
		$this->current_disabled_tools = isset( $constraints['disabled_tools'] ) && is_array( $constraints['disabled_tools'] )
			? array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $constraints['disabled_tools'] ) ) ) ) )
			: [];
	}

	public function get_current_agency_id(): string {
		return $this->current_agency_id;
	}

	/**
	 * @return array{agency_id: string, site_role: string, tool_profile: string, allowed_tools: string[], disabled_tools: string[]}
	 */
	public function get_current_token_constraints(): array {
		return [
			'agency_id'      => $this->current_agency_id,
			'site_role'      => $this->current_site_role,
			'tool_profile'   => $this->current_token_profile,
			'allowed_tools'  => $this->current_allowed_tools,
			'disabled_tools' => $this->current_disabled_tools,
		];
	}

	/**
	 * بررسی اینکه آیا ابزار مشخص‌شده توسط محدودیت‌های توکن آژانس فعلی مجاز است یا خیر.
	 * اولویت: disabled_tools همیشه مسدود می‌کند، سپس allowed_tools، سپس tool_profile توکن.
	 */
	public function is_tool_permitted_for_current_token( string $tool_name ): bool {
		if ( ! $this->authenticated ) {
			return true;
		}
		$clean = sanitize_key( $tool_name );
		if ( ! empty( $this->current_disabled_tools ) && in_array( $clean, $this->current_disabled_tools, true ) ) {
			return false;
		}
		if ( ! empty( $this->current_allowed_tools ) ) {
			return in_array( $clean, $this->current_allowed_tools, true );
		}
		if ( '' !== $this->current_token_profile && class_exists( \WP_SEO_MCP\MCP\Tool_Registry::class ) ) {
			return \WP_SEO_MCP\MCP\Tool_Registry::is_tool_in_profile( $clean, $this->current_token_profile );
		}
		return true;
	}

	public function reset_context(): void {
		$this->current_client_id      = '';
		$this->current_scopes         = [];
		$this->authenticated          = false;
		$this->current_rate_hash      = '';
		$this->current_agency_id      = '';
		$this->current_site_role      = 'owner';
		$this->current_token_profile  = '';
		$this->current_allowed_tools  = [];
		$this->current_disabled_tools = [];
	}

	/**
	 * بررسی کامل احراز هویت برای هر درخواست ورودی به Endpoint.
	 *
	 * @param WP_REST_Request $request درخواست ورودی REST.
	 * @return bool|WP_Error
	 */
	public function check_permission( WP_REST_Request $request ) {
		$this->reset_context();
		$settings = get_settings();

		// ۱. بررسی کلید قطع اضطراری (Kill Switch).
		if ( empty( $settings['enabled'] ) ) {
			return new WP_Error(
				'mcp_disabled',
				'SEO MCP server is currently disabled in WordPress settings.',
				[ 'status' => 503 ]
			);
		}

		// ۲. الزام به HTTPS در محیط غیرمحلی (بدون اعتماد پیش‌فرض به هدر پروکسی).
		if ( ! $this->is_secure_transport( $settings ) ) {
			return new WP_Error(
				'mcp_https_required',
				'HTTPS is required for MCP connections.',
				[ 'status' => 403 ]
			);
		}

		// ۳. استخراج توکن از X-SEO-MCP-Key یا Authorization: Bearer.
		$custom_key     = trim( (string) $request->get_header( 'x-seo-mcp-key' ) );
		$provided_token = $this->extract_token( $request );
		if ( '' === $provided_token ) {
			return new WP_Error(
				'mcp_missing_token',
				'Missing authentication token. Provide X-SEO-MCP-Key or Authorization: Bearer header.',
				[ 'status' => 401 ]
			);
		}

		// ۴. پشتیبانی بومی از توکن‌های OAuth 2.1 Bearer (در صورت ارسال از طریق Authorization: Bearer).
		if ( '' === $custom_key && 0 === strpos( $provided_token, 'wsmcp_oa_' ) && class_exists( OAuth_Server::class ) ) {
			$oauth = OAuth_Server::validate_access_token( $provided_token );
			if ( null === $oauth ) {
				return new WP_Error(
					'mcp_invalid_token',
					'Invalid or expired OAuth access token.',
					[ 'status' => 401 ]
				);
			}

			$rate_hash  = hash( 'sha256', $provided_token );
			$rate_limit = max( 1, (int) ( $settings['rate_limit_per_min'] ?? 60 ) );
			$rate_check = $this->check_rate_limit( $rate_hash, $rate_limit );
			if ( is_wp_error( $rate_check ) ) {
				return $rate_check;
			}

			$oauth_user_id = (int) ( $oauth['user_id'] ?? 0 );
			$user          = $oauth_user_id > 0 ? get_userdata( $oauth_user_id ) : false;
			if ( ! $user ) {
				$bound_id = (int) ( $settings['bound_user_id'] ?? 0 );
				$user     = $bound_id > 0 ? get_userdata( $bound_id ) : false;
			}

			if ( ! $user ) {
				return new WP_Error(
					'mcp_invalid_user',
					'No valid WordPress user is bound to the OAuth token.',
					[ 'status' => 403 ]
				);
			}

			wp_set_current_user( $user->ID );
			$this->set_client_context( (string) $oauth['client_id'], (array) $oauth['scopes'] );
			$this->current_rate_hash = $rate_hash;

			return true;
		}

		// ۵. بررسی پیکربندی حداقل یک توکن ایستا (چندتوکنی یا legacy).
		$stored_legacy_hash = (string) ( $settings['token_hash'] ?? '' );
		$api_tokens         = isset( $settings['api_tokens'] ) && is_array( $settings['api_tokens'] )
			? $settings['api_tokens']
			: [];

		if ( '' === $stored_legacy_hash && empty( $api_tokens ) ) {
			return new WP_Error(
				'mcp_invalid_token',
				'Invalid MCP access token.',
				[ 'status' => 401 ]
			);
		}

		$provided_hash   = hash( 'sha256', $provided_token );
		$matched_index   = null;
		$matched_token   = null;
		$matched_legacy  = false;

		foreach ( $api_tokens as $idx => $token_entry ) {
			if ( ! is_array( $token_entry ) || empty( $token_entry['token_hash'] ) ) {
				continue;
			}
			if ( hash_equals( (string) $token_entry['token_hash'], $provided_hash ) ) {
				$matched_index = $idx;
				$matched_token = $token_entry;
			}
		}

		if ( null === $matched_token && '' !== $stored_legacy_hash && hash_equals( $stored_legacy_hash, $provided_hash ) ) {
			$matched_legacy = true;
		}

		if ( null === $matched_token && ! $matched_legacy ) {
			return new WP_Error(
				'mcp_invalid_token',
				'Invalid MCP access token.',
				[ 'status' => 401 ]
			);
		}

		$client_id  = 'legacy_default';
		$scopes     = self::ALLOWED_SCOPES;
		$rate_hash  = $stored_legacy_hash;

		if ( null !== $matched_token ) {
			if ( ! empty( $matched_token['revoked'] ) ) {
				return new WP_Error(
					'mcp_token_revoked',
					'This MCP access token has been revoked.',
					[ 'status' => 401 ]
				);
			}

			$expires_at = isset( $matched_token['expires_at'] ) ? trim( (string) $matched_token['expires_at'] ) : '';
			if ( '' !== $expires_at && $this->is_token_expired( $expires_at ) ) {
				return new WP_Error(
					'mcp_token_expired',
					'This MCP access token has expired.',
					[ 'status' => 401 ]
				);
			}

			$client_id = sanitize_key( (string) ( $matched_token['id'] ?? '' ) );
			if ( '' === $client_id ) {
				$client_id = 'token_' . substr( (string) $matched_token['token_hash'], 0, 8 );
			}

			$raw_scopes = isset( $matched_token['scopes'] ) && is_array( $matched_token['scopes'] )
				? $matched_token['scopes']
				: [];
			$scopes     = array_values( array_intersect( array_map( 'strval', $raw_scopes ), self::ALLOWED_SCOPES ) );
			$rate_hash  = (string) $matched_token['token_hash'];
		}

		// ۵. بررسی Rate Limit در بازه یک‌دقیقه‌ای.
		$rate_limit = max( 1, (int) ( $settings['rate_limit_per_min'] ?? 60 ) );
		$rate_check = $this->check_rate_limit( $rate_hash, $rate_limit );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		// ۶. تنظیم کاربر متصل‌شده (Bound User) برای اعمال سطح دسترسی بومی وردپرس.
		$user_id = (int) ( $settings['bound_user_id'] ?? 0 );
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;

		if ( ! $user ) {
			return new WP_Error(
				'mcp_invalid_user',
				'No valid WordPress user is bound to the MCP server.',
				[ 'status' => 403 ]
			);
		}

		$token_constraints = is_array( $matched_token )
			? [
				'agency_id'      => (string) ( $matched_token['agency_id'] ?? '' ),
				'site_role'      => (string) ( $matched_token['site_role'] ?? 'owner' ),
				'tool_profile'   => (string) ( $matched_token['tool_profile'] ?? '' ),
				'allowed_tools'  => is_array( $matched_token['allowed_tools'] ?? null ) ? $matched_token['allowed_tools'] : [],
				'disabled_tools' => is_array( $matched_token['disabled_tools'] ?? null ) ? $matched_token['disabled_tools'] : [],
			]
			: [];

		wp_set_current_user( $user->ID );
		$this->set_client_context( $client_id, $scopes, $token_constraints );
		$this->current_rate_hash = $rate_hash;

		if ( null !== $matched_token ) {
			$this->touch_token_last_used( $client_id );
		}

		return true;
	}

	/**
	 * مصرف واحدهای اضافی Rate Limit برای درخواست‌های Batch.
	 *
	 * @return bool|WP_Error
	 */
	public function consume_rate_limit_units( int $units ) {
		if ( $units <= 0 || ! $this->authenticated || '' === $this->current_rate_hash ) {
			return true;
		}
		$settings   = get_settings();
		$rate_limit = max( 1, (int) ( $settings['rate_limit_per_min'] ?? 60 ) );
		for ( $i = 0; $i < $units; $i++ ) {
			$check = $this->check_rate_limit( $this->current_rate_hash, $rate_limit );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}
		return true;
	}

	/**
	 * ساخت رکورد کامل توکن جدید همراه با اسکوپ، تاریخ انقضا و قیدهای اختیاری آژانس.
	 *
	 * @param string[]             $scopes
	 * @param array<string, mixed> $options Optional: agency_id, site_role, tool_profile, allowed_tools, disabled_tools.
	 */
	public static function create_scoped_token_record( string $label, array $scopes, int $ttl_days = 0, array $options = [] ): array {
		$pair         = self::generate_token_pair();
		$clean_scopes = array_values( array_unique( array_intersect( array_map( 'sanitize_key', $scopes ), self::ALLOWED_SCOPES ) ) );
		if ( empty( $clean_scopes ) ) {
			$clean_scopes = [ 'read_only' ];
		}

		$now_utc    = gmdate( 'Y-m-d H:i:s' );
		$expires_at = $ttl_days > 0 ? gmdate( 'Y-m-d H:i:s', time() + ( $ttl_days * 86400 ) ) : '';

		$record = [
			'id'           => 'tok_' . bin2hex( random_bytes( 8 ) ),
			'label'        => sanitize_text_field( '' !== trim( $label ) ? $label : 'MCP Client' ),
			'token_hash'   => $pair['hash'],
			'scopes'       => $clean_scopes,
			'created_at'   => $now_utc,
			'expires_at'   => $expires_at,
			'last_used_at' => '',
			'revoked'      => false,
		];

		if ( ! empty( $options['agency_id'] ) && is_string( $options['agency_id'] ) ) {
			$record['agency_id'] = substr( sanitize_key( $options['agency_id'] ), 0, 48 );
		}
		if ( ! empty( $options['site_role'] ) && is_string( $options['site_role'] ) ) {
			$r = sanitize_key( $options['site_role'] );
			if ( in_array( $r, self::ALLOWED_AGENCY_ROLES, true ) ) {
				$record['site_role'] = $r;
			}
		}
		if ( ! empty( $options['tool_profile'] ) && is_string( $options['tool_profile'] ) ) {
			$p = sanitize_key( $options['tool_profile'] );
			if ( class_exists( \WP_SEO_MCP\MCP\Tool_Registry::class ) && in_array( $p, \WP_SEO_MCP\MCP\Tool_Registry::ALLOWED_PROFILES, true ) ) {
				$record['tool_profile'] = $p;
			}
		}
		if ( ! empty( $options['allowed_tools'] ) && is_array( $options['allowed_tools'] ) ) {
			$record['allowed_tools'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $options['allowed_tools'] ) ) ) ) );
		}
		if ( ! empty( $options['disabled_tools'] ) && is_array( $options['disabled_tools'] ) ) {
			$record['disabled_tools'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $options['disabled_tools'] ) ) ) ) );
		}

		return [
			'raw'    => $pair['raw'],
			'record' => $record,
		];
	}

	/**
	 * کارخانه صدور توکن محدود به آژانس (Agency Scoped Token) با قیدهای پیش‌فرض امن بر اساس نقش.
	 *
	 * @param string[]             $scopes
	 * @param array<string, mixed> $tool_constraints Optional: tool_profile, allowed_tools, disabled_tools.
	 */
	public static function create_agency_token_record(
		string $label,
		string $agency_id,
		string $site_role = 'agency_auditor',
		array $scopes = [],
		int $ttl_days = 90,
		array $tool_constraints = []
	): array {
		$clean_role = in_array( sanitize_key( $site_role ), self::ALLOWED_AGENCY_ROLES, true )
			? sanitize_key( $site_role )
			: 'agency_auditor';
		$clean_ag   = substr( sanitize_key( $agency_id ), 0, 48 );
		if ( '' === $clean_ag ) {
			$clean_ag = 'agency_default';
		}

		$defaults_by_role = [
			'hub_monitor'     => [
				'scopes'        => [ 'read_only' ],
				'tool_profile'  => 'audit_only',
				'allowed_tools' => [
					'generate_seo_report',
					'audit_site_health',
					'audit_indexability_conflicts',
					'get_search_console_data',
					'analyze_gsc_opportunities',
					'diagnose_page',
				],
			],
			'agency_auditor'  => [
				'scopes'       => [ 'read_only' ],
				'tool_profile' => 'audit_only',
			],
			'agency_operator' => [
				'scopes'       => [ 'read_only', 'meta_write', 'content_write' ],
				'tool_profile' => 'seo_core',
			],
			'owner'           => [
				'scopes'       => self::ALLOWED_SCOPES,
				'tool_profile' => 'full',
			],
		];

		$role_def    = $defaults_by_role[ $clean_role ];
		$eff_scopes  = ! empty( $scopes ) ? $scopes : $role_def['scopes'];
		$options     = [
			'agency_id'      => $clean_ag,
			'site_role'      => $clean_role,
			'tool_profile'   => (string) ( $tool_constraints['tool_profile'] ?? $role_def['tool_profile'] ),
			'allowed_tools'  => isset( $tool_constraints['allowed_tools'] ) && is_array( $tool_constraints['allowed_tools'] )
				? $tool_constraints['allowed_tools']
				: ( $role_def['allowed_tools'] ?? [] ),
			'disabled_tools' => isset( $tool_constraints['disabled_tools'] ) && is_array( $tool_constraints['disabled_tools'] )
				? $tool_constraints['disabled_tools']
				: [],
		];

		return self::create_scoped_token_record( $label, $eff_scopes, $ttl_days, $options );
	}

	/**
	 * فهرست غیرحساس توکن‌های آژانس (بدون token_hash) برای نمایش وضعیت فدراسیون.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_agency_tokens_metadata(): array {
		$settings = get_settings();
		$tokens   = isset( $settings['api_tokens'] ) && is_array( $settings['api_tokens'] ) ? $settings['api_tokens'] : [];
		$out      = [];

		foreach ( $tokens as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['agency_id'] ) ) {
				continue;
			}
			$id    = (string) ( $entry['id'] ?? '' );
			$out[] = [
				'id'             => $id,
				'label'          => (string) ( $entry['label'] ?? '' ),
				'agency_id'      => (string) ( $entry['agency_id'] ?? '' ),
				'site_role'      => (string) ( $entry['site_role'] ?? 'agency_auditor' ),
				'scopes'         => is_array( $entry['scopes'] ?? null ) ? array_values( $entry['scopes'] ) : [],
				'tool_profile'   => (string) ( $entry['tool_profile'] ?? '' ),
				'allowed_tools'  => is_array( $entry['allowed_tools'] ?? null ) ? array_values( $entry['allowed_tools'] ) : [],
				'disabled_tools' => is_array( $entry['disabled_tools'] ?? null ) ? array_values( $entry['disabled_tools'] ) : [],
				'expires_at'     => (string) ( $entry['expires_at'] ?? '' ),
				'revoked'        => ! empty( $entry['revoked'] ),
				'last_used_at'   => self::get_token_last_used( $id, (string) ( $entry['last_used_at'] ?? '' ) ),
			];
		}

		return $out;
	}

	/**
	 * تولید توکن خام جدید و بازگرداندن توکن + هش SHA-256 آن.
	 */
	public static function generate_token_pair(): array {
		$raw_token = 'wsmcp_' . bin2hex( random_bytes( 32 ) );

		return [
			'raw'  => $raw_token,
			'hash' => hash( 'sha256', $raw_token ),
		];
	}

	/**
	 * استخراج توکن از هدر اختصاصی یا Authorization Bearer.
	 */
	private function extract_token( WP_REST_Request $request ): string {
		$custom_key = trim( (string) $request->get_header( 'x-seo-mcp-key' ) );
		if ( '' !== $custom_key ) {
			return $custom_key;
		}

		$auth_header = (string) $request->get_header( 'authorization' );

		if ( '' === $auth_header && ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$auth_header = (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] );
		} elseif ( '' === $auth_header && ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$auth_header = (string) wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		}

		if ( preg_match( '/^\s*Bearer\s+(.+)$/i', $auth_header, $matches ) ) {
			return trim( $matches[1] );
		}

		return '';
	}

	/**
	 * بررسی اتصال امن HTTPS (بدون اعتماد به هدر پروکسی مگر با فعال‌سازی صریح trust_proxy_headers).
	 */
	public function is_secure_transport( array $settings = [] ): bool {
		if ( is_ssl() ) {
			return true;
		}

		if ( ! empty( $settings['trust_proxy_headers'] ) ) {
			$forwarded_proto_raw = isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] )
				? strtolower( (string) wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) )
				: '';
			if ( '' !== $forwarded_proto_raw ) {
				$first_proto = trim( explode( ',', $forwarded_proto_raw )[0] );
				if ( 'https' === $first_proto ) {
					return true;
				}
			}

			if ( ! empty( $_SERVER['HTTP_CF_VISITOR'] ) ) {
				$cf_visitor = json_decode( (string) wp_unslash( $_SERVER['HTTP_CF_VISITOR'] ), true );
				if ( is_array( $cf_visitor ) && 'https' === strtolower( (string) ( $cf_visitor['scheme'] ?? '' ) ) ) {
					return true;
				}
			}
		}

		if ( function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
			return true;
		}

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true );
	}

	private function is_token_expired( string $expires_at ): bool {
		try {
			$dt = new DateTimeImmutable( $expires_at, new DateTimeZone( 'UTC' ) );
			return $dt->getTimestamp() <= time();
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/**
	 * دریافت زمان آخرین استفاده توکن از آپشن تله‌متری مجزا (با fallback برای مقادیر قدیمی).
	 */
	public static function get_token_last_used( string $token_id, string $fallback = '' ): string {
		$token_id = sanitize_key( $token_id );
		if ( '' === $token_id ) {
			return $fallback;
		}

		$telemetry = get_option( self::TELEMETRY_OPTION_KEY, [] );
		if ( is_array( $telemetry ) && ! empty( $telemetry[ $token_id ] ) && is_string( $telemetry[ $token_id ] ) ) {
			return $telemetry[ $token_id ];
		}

		return $fallback;
	}

	/**
	 * به‌روزرسانی آخرین زمان استفاده در آپشن جداگانه تله‌متری با Throttle ۵دقیقه‌ای (۳۰۰ ثانیه).
	 */
	private function touch_token_last_used( string $token_id ): void {
		$token_id = sanitize_key( $token_id );
		if ( '' === $token_id ) {
			return;
		}

		$telemetry = get_option( self::TELEMETRY_OPTION_KEY, [] );
		if ( ! is_array( $telemetry ) ) {
			$telemetry = [];
		}

		$prev = (string) ( $telemetry[ $token_id ] ?? '' );
		if ( '' !== $prev ) {
			try {
				$prev_ts = ( new DateTimeImmutable( $prev, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
				if ( ( time() - $prev_ts ) < 300 ) {
					return;
				}
			} catch ( \Throwable $e ) {
				// Proceed to refresh timestamp.
			}
		}

		$telemetry[ $token_id ] = gmdate( 'Y-m-d H:i:s' );
		update_option( self::TELEMETRY_OPTION_KEY, $telemetry, false );
	}

	/**
	 * کنترل نرخ درخواست با پنجره ۶۰ ثانیه‌ای (اتمیک روی Object Cache در صورت وجود، وگرنه Transient).
	 *
	 * @return bool|WP_Error
	 */
	private function check_rate_limit( string $token_hash, int $limit ) {
		$window_id = (int) floor( time() / 60 );
		$key       = 'wp_seo_mcp_rl_' . substr( $token_hash, 0, 12 ) . '_' . $window_id;

		if (
			function_exists( 'wp_using_ext_object_cache' )
			&& wp_using_ext_object_cache()
			&& function_exists( 'wp_cache_add' )
			&& function_exists( 'wp_cache_incr' )
		) {
			$group = 'wp_seo_mcp_rl';
			wp_cache_add( $key, 0, $group, 70 );
			$new_count = wp_cache_incr( $key, 1, $group );
			if ( false !== $new_count ) {
				if ( (int) $new_count > $limit ) {
					return new WP_Error(
						'mcp_rate_limited',
						sprintf( 'Rate limit exceeded (%d requests per minute).', $limit ),
						[ 'status' => 429 ]
					);
				}

				return true;
			}
		}

		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return new WP_Error(
				'mcp_rate_limited',
				sprintf( 'Rate limit exceeded (%d requests per minute).', $limit ),
				[ 'status' => 429 ]
			);
		}

		set_transient( $key, $count + 1, 70 );

		return true;
	}

	/**
	 * نرمال‌سازی فهرست Originهای مجاز CORS از تنظیمات (آرایه یا متن چندخطی/کاما).
	 *
	 * @param mixed $raw
	 * @return string[]
	 */
	public static function parse_allowed_cors_origins( $raw ): array {
		if ( is_string( $raw ) ) {
			$items = preg_split( '/[\r\n,]+/', $raw ) ?: [];
		} elseif ( is_array( $raw ) ) {
			$items = $raw;
		} else {
			return [];
		}

		$origins = [];
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$trimmed = trim( $item );
			if ( '' === $trimmed ) {
				continue;
			}
			if ( '*' === $trimmed ) {
				$origins[] = '*';
				continue;
			}
			$normalized = self::normalize_origin( $trimmed );
			if ( '' !== $normalized ) {
				$origins[] = $normalized;
			}
		}

		return array_values( array_unique( $origins ) );
	}

	/**
	 * ساخت هدرهای استاندارد CORS با پشتیبانی از فهرست Originهای مجاز و متد DELETE.
	 *
	 * @param array<string, string> $extra
	 * @return array<string, string>
	 */
	public static function build_cors_headers( array $extra = [], ?string $request_origin = null ): array {
		$settings        = get_settings();
		$allowed_origins = self::parse_allowed_cors_origins( $settings['allowed_cors_origins'] ?? [] );
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'wp_seo_mcp_allowed_cors_origins', $allowed_origins );
			if ( is_array( $filtered ) ) {
				$allowed_origins = self::parse_allowed_cors_origins( $filtered );
			}
		}

		$headers = [
			'Access-Control-Allow-Methods'  => 'GET, POST, DELETE, OPTIONS',
			'Access-Control-Allow-Headers'  => 'Authorization, Content-Type, Mcp-Session-Id, MCP-Protocol-Version, X-SEO-MCP-Key',
			'Access-Control-Expose-Headers' => 'Mcp-Session-Id, MCP-Protocol-Version, WWW-Authenticate',
		];

		if ( empty( $allowed_origins ) || in_array( '*', $allowed_origins, true ) ) {
			$headers['Access-Control-Allow-Origin'] = '*';
		} else {
			$raw_origin = $request_origin;
			if ( null === $raw_origin && ! empty( $_SERVER['HTTP_ORIGIN'] ) ) {
				$raw_origin = (string) wp_unslash( $_SERVER['HTTP_ORIGIN'] );
			}
			$norm_origin = is_string( $raw_origin ) ? self::normalize_origin( $raw_origin ) : '';
			if ( '' !== $norm_origin && in_array( $norm_origin, $allowed_origins, true ) ) {
				$headers['Access-Control-Allow-Origin'] = $norm_origin;
			}
			$headers['Vary'] = 'Origin';
		}

		return array_merge( $headers, $extra );
	}

	private static function normalize_origin( string $raw ): string {
		$parts = wp_parse_url( trim( $raw ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return '';
		}
		$host = strtolower( (string) $parts['host'] );
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

		return $scheme . '://' . $host . $port;
	}
}
