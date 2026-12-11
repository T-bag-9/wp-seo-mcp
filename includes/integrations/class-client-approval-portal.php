<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_SEO_MCP\Security\Audit_Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Client_Approval_Portal {

	public const REST_NAMESPACE     = 'seo-mcp/v1';
	public const ROUTE              = '/approval-portal';
	public const TOKENS_OPTION_KEY  = 'wp_seo_mcp_approval_tokens';
	public const RATE_LIMIT_MAX     = 15;
	public const RATE_LIMIT_WINDOW  = 300;
	public const DEFAULT_TTL_HOURS  = 72;
	public const MAX_TTL_HOURS      = 168;

	private Audit_Logger $logger;

	public function __construct( Audit_Logger $logger ) {
		$this->logger = $logger;
	}

	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'handle_get' ],
					'permission_callback' => '__return_true',
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'handle_post' ],
					'permission_callback' => '__return_true',
				],
			]
		);
	}

	/**
	 * صدور لینک تایید بدون نیاز به ورود به wp-admin با امضای HMAC-SHA256 مقید به یک batch_id.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_approval_link( string $batch_id, int $ttl_hours = self::DEFAULT_TTL_HOURS, string $client_label = '' ) {
		$clean_batch = sanitize_key( trim( $batch_id ) );
		if ( '' === $clean_batch ) {
			return new WP_Error( 'mcp_missing_batch_id', 'batch_id is required to generate a client approval link.' );
		}

		$pending = $this->get_pending_logs_for_batch( $clean_batch );
		if ( empty( $pending ) ) {
			return new WP_Error( 'mcp_batch_has_no_pending', sprintf( 'No pending staged changes found for batch "%s".', $clean_batch ) );
		}

		$ttl_hours = max( 1, min( self::MAX_TTL_HOURS, $ttl_hours ) );
		$now       = time();
		$exp       = $now + ( $ttl_hours * 3600 );
		$jti       = $this->generate_jti();

		$payload_arr = [
			'v'        => 1,
			'jti'      => $jti,
			'batch_id' => $clean_batch,
			'iat'      => $now,
			'exp'      => $exp,
		];
		$payload_b64 = self::base64url_encode( (string) wp_json_encode( $payload_arr ) );
		$sig         = hash_hmac( 'sha256', $payload_b64, self::get_signing_secret() );
		$token       = $payload_b64 . '.' . $sig;

		$store = $this->load_tokens_store();
		// پاکسازی توکن‌های منقضی‌شده هنگام صدور جدید.
		foreach ( $store as $k => $meta ) {
			if ( ! is_array( $meta ) || (int) ( $meta['exp'] ?? 0 ) < $now ) {
				unset( $store[ $k ] );
			}
		}

		$store[ $jti ] = [
			'batch_id'     => $clean_batch,
			'client_label' => sanitize_text_field( $client_label ),
			'created_at'   => gmdate( 'Y-m-d H:i:s', $now ),
			'exp'          => $exp,
			'used'         => false,
			'used_at'      => '',
			'decision'     => '',
		];
		update_option( self::TOKENS_OPTION_KEY, $store, false );

		$portal_url = rtrim( home_url( '/wp-json/' . self::REST_NAMESPACE . self::ROUTE ), '/' )
			. '?token=' . rawurlencode( $token ) . '&format=html';

		return [
			'batch_id'      => $clean_batch,
			'pending_count' => count( $pending ),
			'token'         => $token,
			'jti'           => $jti,
			'portal_url'    => $portal_url,
			'expires_at'    => gmdate( 'Y-m-d H:i:s', $exp ) . ' UTC',
			'ttl_hours'     => $ttl_hours,
			'one_time_use'  => true,
		];
	}

	/**
	 * اعتبارسنجی امضای HMAC، تاریخ انقضا، یک‌بارمصرفی و قید batch_id.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function verify_token( string $token ) {
		$token = trim( $token );
		if ( '' === $token || false === strpos( $token, '.' ) ) {
			return new WP_Error( 'mcp_invalid_approval_token', 'Invalid approval token format.' );
		}

		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return new WP_Error( 'mcp_invalid_approval_token', 'Malformed approval token.' );
		}

		list( $payload_b64, $sig ) = $parts;
		$expected_sig              = hash_hmac( 'sha256', $payload_b64, self::get_signing_secret() );
		if ( ! hash_equals( $expected_sig, $sig ) ) {
			return new WP_Error( 'mcp_invalid_approval_signature', 'Approval token signature verification failed.' );
		}

		$decoded = json_decode( self::base64url_decode( $payload_b64 ), true );
		if ( ! is_array( $decoded ) || empty( $decoded['jti'] ) || empty( $decoded['batch_id'] ) || empty( $decoded['exp'] ) ) {
			return new WP_Error( 'mcp_invalid_approval_payload', 'Approval token payload is incomplete.' );
		}

		$now = time();
		if ( (int) $decoded['exp'] < $now ) {
			return new WP_Error( 'mcp_approval_token_expired', 'This approval link has expired.' );
		}

		$jti   = sanitize_key( (string) $decoded['jti'] );
		$store = $this->load_tokens_store();
		if ( ! isset( $store[ $jti ] ) || ! is_array( $store[ $jti ] ) ) {
			return new WP_Error( 'mcp_approval_token_revoked', 'This approval link is no longer active.' );
		}

		$record = $store[ $jti ];
		if ( ! empty( $record['used'] ) ) {
			return new WP_Error( 'mcp_approval_token_used', 'This one-time approval link has already been used.' );
		}

		if ( (string) ( $record['batch_id'] ?? '' ) !== (string) $decoded['batch_id'] ) {
			return new WP_Error( 'mcp_approval_batch_mismatch', 'Approval token batch binding mismatch.' );
		}

		return [
			'jti'          => $jti,
			'batch_id'     => (string) $decoded['batch_id'],
			'exp'          => (int) $decoded['exp'],
			'client_label' => (string) ( $record['client_label'] ?? '' ),
		];
	}

	/**
	 * نمایش پیش‌نمایش تغییرات صف برای کارفرما (HTML یا JSON).
	 */
	public function handle_get( WP_REST_Request $request ): WP_REST_Response {
		$rl = $this->check_rate_limit( $request );
		if ( is_wp_error( $rl ) ) {
			return new WP_REST_Response( [ 'error' => $rl->get_error_code(), 'message' => $rl->get_error_message() ], 429 );
		}

		$token = (string) $request->get_param( 'token' );
		$ver   = $this->verify_token( $token );
		if ( is_wp_error( $ver ) ) {
			return new WP_REST_Response( [ 'error' => $ver->get_error_code(), 'message' => $ver->get_error_message() ], 403 );
		}

		$batch_id = (string) $ver['batch_id'];
		$items    = $this->get_pending_logs_for_batch( $batch_id );
		$format   = sanitize_key( (string) ( $request->get_param( 'format' ) ?? 'json' ) );

		if ( 'html' === $format ) {
			$html = $this->render_portal_html( $token, $ver, $items );
			return new WP_REST_Response(
				$html,
				200,
				[
					'Content-Type' => 'text/html; charset=utf-8',
					'X-Robots-Tag' => 'noindex, nofollow',
				]
			);
		}

		return new WP_REST_Response(
			[
				'batch_id'      => $batch_id,
				'client_label'  => $ver['client_label'],
				'expires_at'    => gmdate( 'Y-m-d H:i:s', (int) $ver['exp'] ) . ' UTC',
				'pending_count' => count( $items ),
				'items'         => $this->format_items_for_review( $items ),
			],
			200,
			[ 'X-Robots-Tag' => 'noindex, nofollow' ]
		);
	}

	/**
	 * اعمال تصمیم کارفرما (approve یا reject) و مصرف یک‌بارمصرف توکن.
	 */
	public function handle_post( WP_REST_Request $request ): WP_REST_Response {
		$rl = $this->check_rate_limit( $request );
		if ( is_wp_error( $rl ) ) {
			return new WP_REST_Response( [ 'error' => $rl->get_error_code(), 'message' => $rl->get_error_message() ], 429 );
		}

		$body     = json_decode( (string) $request->get_body(), true );
		$body     = is_array( $body ) ? $body : [];
		$token    = (string) ( $body['token'] ?? $request->get_param( 'token' ) ?? '' );
		$decision = sanitize_key( (string) ( $body['decision'] ?? $request->get_param( 'decision' ) ?? '' ) );

		if ( ! in_array( $decision, [ 'approve', 'reject' ], true ) ) {
			return new WP_REST_Response( [ 'error' => 'mcp_invalid_decision', 'message' => 'decision must be approve or reject.' ], 400 );
		}

		$ver = $this->verify_token( $token );
		if ( is_wp_error( $ver ) ) {
			return new WP_REST_Response( [ 'error' => $ver->get_error_code(), 'message' => $ver->get_error_message() ], 403 );
		}

		$batch_id = (string) $ver['batch_id'];
		$jti      = (string) $ver['jti'];
		$items    = $this->get_pending_logs_for_batch( $batch_id );
		$log_ids  = array_values( array_filter( array_map( static fn( array $r ): int => (int) ( $r['id'] ?? 0 ), $items ) ) );

		// اجرای تصمیم با کاربر مقیدشده افزونه (بدون نیاز به ورود کارفرما به wp-admin).
		$settings      = \WP_SEO_MCP\get_settings();
		$bound_user_id = (int) ( $settings['bound_user_id'] ?? 0 );
		$prev_user_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $bound_user_id > 0 && function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( $bound_user_id );
		}

		try {
			$outcome = 'approve' === $decision
				? $this->logger->bulk_apply_staged( $log_ids )
				: $this->logger->bulk_reject_staged( $log_ids );
		} finally {
			if ( $bound_user_id > 0 && function_exists( 'wp_set_current_user' ) ) {
				wp_set_current_user( $prev_user_id );
			}
		}

		// مصرف قطعی توکن (یک‌بارمصرف).
		$store = $this->load_tokens_store();
		if ( isset( $store[ $jti ] ) && is_array( $store[ $jti ] ) ) {
			$store[ $jti ]['used']     = true;
			$store[ $jti ]['used_at']  = gmdate( 'Y-m-d H:i:s' );
			$store[ $jti ]['decision'] = $decision;
			update_option( self::TOKENS_OPTION_KEY, $store, false );
		}

		$succeeded_ids = $outcome['succeeded_ids'] ?? [];
		$errors        = $outcome['errors'] ?? [];
		$format        = sanitize_key( (string) ( $body['format'] ?? $request->get_param( 'format' ) ?? 'json' ) );

		if ( 'html' === $format ) {
			$label_fa = 'approve' === $decision ? 'تایید و اعمال شد' : 'رد شد';
			$html     = '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8" />'
				. '<meta name="robots" content="noindex,nofollow" />'
				. '<title>نتیجه بررسی بسته سئو</title>'
				. '<style>body{font-family:Tahoma,Arial,sans-serif;background:#f8fafc;color:#0f172a;padding:24px;}'
				. '.card{max-width:640px;margin:0 auto;background:#fff;border-radius:10px;padding:24px;border-top:5px solid #1e3b2f;}</style></head><body>'
				. '<div class="card"><h1>تصمیم شما ثبت شد</h1>'
				. '<p>بسته <code dir="ltr">' . esc_html( $batch_id ) . '</code> با موفقیت <strong>' . esc_html( $label_fa ) . '</strong> (' . esc_html( (string) count( $succeeded_ids ) ) . ' مورد پردازش شد).</p>'
				. '<p style="color:#64748b;font-size:12px;">این لینک یک‌بارمصرف بود و اکنون غیرفعال شده است.</p>'
				. '</div></body></html>';

			return new WP_REST_Response(
				$html,
				200,
				[
					'Content-Type' => 'text/html; charset=utf-8',
					'X-Robots-Tag' => 'noindex, nofollow',
				]
			);
		}

		return new WP_REST_Response(
			[
				'batch_id'        => $batch_id,
				'decision'        => $decision,
				'token_consumed'  => true,
				'processed_count' => count( $log_ids ),
				'succeeded_ids'   => $succeeded_ids,
				'errors'          => $errors,
			],
			200,
			[ 'X-Robots-Tag' => 'noindex, nofollow' ]
		);
	}

	/**
	 * @return true|WP_Error
	 */
	private function check_rate_limit( WP_REST_Request $request ) {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'cli';
		$token = (string) ( $request->get_param( 'token' ) ?? '' );
		$key   = 'wp_seo_mcp_ap_rl_' . md5( $ip . '|' . substr( $token, 0, 24 ) );
		$hits  = (int) get_transient( $key );
		if ( $hits >= self::RATE_LIMIT_MAX ) {
			return new WP_Error( 'mcp_approval_rate_limited', 'Too many approval portal requests. Please wait a few minutes.' );
		}
		set_transient( $key, $hits + 1, self::RATE_LIMIT_WINDOW );
		return true;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function get_pending_logs_for_batch( string $batch_id ): array {
		$all = $this->logger->get_logs( 200, Audit_Logger::STATUS_PENDING );
		return array_values(
			array_filter(
				$all,
				static fn( array $row ): bool => (string) ( $row['batch_id'] ?? '' ) === $batch_id
			)
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<string, mixed>>
	 */
	private function format_items_for_review( array $items ): array {
		$out = [];
		foreach ( $items as $row ) {
			$pid   = (int) ( $row['post_id'] ?? 0 );
			$out[] = [
				'log_id'     => (int) ( $row['id'] ?? 0 ),
				'post_id'    => $pid,
				'url'        => $pid > 0 ? (string) get_permalink( $pid ) : '',
				'field_key'  => (string) ( $row['field_key'] ?? '' ),
				'risk_level' => (string) ( $row['risk_level'] ?? 'medium' ),
				'old_value'  => (string) ( $row['old_value'] ?? '' ),
				'new_value'  => (string) ( $row['new_value'] ?? '' ),
			];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed>             $ver
	 * @param array<int, array<string, mixed>> $items
	 */
	private function render_portal_html( string $token, array $ver, array $items ): string {
		$branding = Report_Generator::get_branding();
		$agency   = (string) ( $branding['agency_name'] ?? 'WP SEO MCP' );
		$accent   = preg_match( '/^#[0-9a-fA-F]{6}$/', (string) ( $branding['accent_color'] ?? '' ) ) ? (string) $branding['accent_color'] : '#1e3b2f';
		$rows     = '';
		foreach ( $this->format_items_for_review( $items ) as $it ) {
			$rows .= '<tr>'
				. '<td>' . esc_html( (string) $it['log_id'] ) . '</td>'
				. '<td><code>' . esc_html( (string) $it['field_key'] ) . '</code></td>'
				. '<td>' . esc_html( (string) $it['old_value'] ) . '</td>'
				. '<td>' . esc_html( (string) $it['new_value'] ) . '</td>'
				. '</tr>';
		}
		if ( '' === $rows ) {
			$rows = '<tr><td colspan="4">موردی در صف انتظار باقی نمانده است.</td></tr>';
		}

		$action_url = rtrim( home_url( '/wp-json/' . self::REST_NAMESPACE . self::ROUTE ), '/' );

		return '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8" />'
			. '<meta name="robots" content="noindex,nofollow" />'
			. '<title>پرتال تایید تغییرات سئو — ' . esc_html( $agency ) . '</title>'
			. '<style>body{font-family:Tahoma,Arial,sans-serif;background:#f8fafc;color:#0f172a;padding:24px;}'
			. '.card{max-width:900px;margin:0 auto;background:#fff;border-radius:10px;padding:24px;border-top:5px solid ' . esc_attr( $accent ) . ';}'
			. 'table{width:100%;border-collapse:collapse;margin:16px 0;font-size:13px;}th,td{border:1px solid #e2e8f0;padding:8px;text-align:right;}th{background:#f1f5f9;}'
			. '.btn{padding:10px 18px;border:0;border-radius:6px;cursor:pointer;font-weight:bold;margin-left:8px;}'
			. '.btn-ok{background:' . esc_attr( $accent ) . ';color:#fff;}.btn-no{background:#dc2626;color:#fff;}</style></head><body>'
			. '<div class="card"><h1>تایید تغییرات پیشنهادی سئو</h1>'
			. '<p>بسته: <code dir="ltr">' . esc_html( (string) $ver['batch_id'] ) . '</code> | آژانس: <strong>' . esc_html( $agency ) . '</strong></p>'
			. '<table><thead><tr><th>#</th><th>فیلد</th><th>مقدار فعلی</th><th>مقدار پیشنهادی</th></tr></thead><tbody>' . $rows . '</tbody></table>'
			. '<form method="post" action="' . esc_url( $action_url ) . '">'
			. '<input type="hidden" name="token" value="' . esc_attr( $token ) . '" />'
			. '<input type="hidden" name="format" value="html" />'
			. '<button class="btn btn-ok" type="submit" name="decision" value="approve">تایید و اعمال بسته</button>'
			. '<button class="btn btn-no" type="submit" name="decision" value="reject">رد کردن بسته</button>'
			. '</form></div></body></html>';
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function load_tokens_store(): array {
		$saved = get_option( self::TOKENS_OPTION_KEY, [] );
		return is_array( $saved ) ? $saved : [];
	}

	private static function get_signing_secret(): string {
		$salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : 'wp_seo_mcp_fallback_salt';
		return hash( 'sha256', 'wp-seo-mcp-approval-portal-v1|' . $salt, true );
	}

	private function generate_jti(): string {
		try {
			return 'ap_' . bin2hex( random_bytes( 12 ) );
		} catch ( \Throwable $e ) {
			return 'ap_' . md5( uniqid( '', true ) . microtime( true ) );
		}
	}

	private static function base64url_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	private static function base64url_decode( string $data ): string {
		$pad = strlen( $data ) % 4;
		if ( $pad > 0 ) {
			$data .= str_repeat( '=', 4 - $pad );
		}
		$decoded = base64_decode( strtr( $data, '-_', '+/' ), true );
		return false !== $decoded ? $decoded : '';
	}
}
