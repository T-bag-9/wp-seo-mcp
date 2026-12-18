<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 100% Offline Asymmetric Signed License Manager (zero external HTTP calls, sanction-resistant).
 *
 * Supports:
 * - Ed25519 via libsodium (`WSM1.<base64url(json)>.<base64url(sig)>`, 32-byte base64url public key)
 * - ECDSA P-256 / RSA via OpenSSL (`WSM2.<base64url(json)>.<base64url(sig)>`, PEM public key — works on every PHP 8.3 host)
 *
 * Payload JSON: { v: 1, id: string, plan: string, domains: string[], issued_at: string, expires_at: string, customer?: string }
 */
class License_Manager {

	public const OPTION_KEY           = 'wp_seo_mcp_license_state';
	public const LOCK_KEY             = '_wp_seo_mcp_lock_license_state';
	public const VAULT_CONTEXT        = 'license-v1';
	public const TOKEN_PREFIX_ED25519 = 'WSM1';
	public const TOKEN_PREFIX_OPENSSL = 'WSM2';

	/**
	 * Public key generated via `php bin/issue-license.php init` (Ed25519 base64url OR OpenSSL PEM).
	 * Can also be supplied via WP_SEO_MCP_LICENSE_PUBLIC_KEY constant or `wp_seo_mcp_license_public_key` filter.
	 */
	public const DEFAULT_PUBLIC_KEY = '2hYU3WgUZ02PuRTcL9ebLuZDC-k0DSYLd08gdg35Cc8';

	/**
	 * Read persisted license state without making any network calls.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_state(): array {
		$defaults = self::default_state();
		$raw      = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $raw ) ) {
			return $defaults;
		}
		return array_merge( $defaults, $raw );
	}

	/**
	 * True only inside the offline CLI PHP unit-test harness (never in web/FPM/Apache requests).
	 */
	private static function is_cli_test_mode(): bool {
		return PHP_SAPI === 'cli'
			&& defined( 'WP_SEO_MCP_TEST_MODE' )
			&& true === constant( 'WP_SEO_MCP_TEST_MODE' );
	}

	/**
	 * Resolve configured public key string (Ed25519 base64url or OpenSSL PEM).
	 * Production requests strictly use the embedded DEFAULT_PUBLIC_KEY.
	 */
	public static function get_public_key_raw(): string {
		$raw = self::DEFAULT_PUBLIC_KEY;
		if ( self::is_cli_test_mode() ) {
			if ( defined( 'WP_SEO_MCP_LICENSE_PUBLIC_KEY' ) && is_string( constant( 'WP_SEO_MCP_LICENSE_PUBLIC_KEY' ) ) ) {
				$raw = (string) constant( 'WP_SEO_MCP_LICENSE_PUBLIC_KEY' );
			}
			$raw = (string) apply_filters( 'wp_seo_mcp_license_public_key', $raw );
		}

		return trim( $raw );
	}

	/**
	 * Compute effective display status including local_dev, domain_mismatch, expired, and invalid_signature.
	 */
	public static function get_effective_status(): string {
		if ( self::is_local_environment() ) {
			return 'local_dev';
		}

		$state    = self::get_state();
		$envelope = is_array( $state['key_envelope'] ?? null ) ? $state['key_envelope'] : [];
		if ( empty( $envelope ) ) {
			return 'inactive';
		}

		$plain = Secret_Vault::decrypt( $envelope, self::VAULT_CONTEXT );
		if ( is_wp_error( $plain ) || ! is_string( $plain ) || '' === $plain ) {
			return 'invalid_signature';
		}

		$verified = self::verify_token( $plain );
		if ( is_wp_error( $verified ) ) {
			$code = $verified->get_error_code();
			if ( 'mcp_license_expired' === $code ) {
				return 'expired';
			}
			if ( 'mcp_license_domain_mismatch' === $code ) {
				return 'domain_mismatch';
			}
			return 'invalid_signature';
		}

		return 'active';
	}

	public static function get_current_host(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return self::normalize_host( $host );
	}

	public static function normalize_host( string $host ): string {
		$clean = strtolower( trim( $host ) );
		if ( '' === $clean ) {
			return '';
		}
		if ( 0 === strpos( $clean, 'www.' ) && strlen( $clean ) > 4 ) {
			$clean = substr( $clean, 4 );
		}
		return $clean;
	}

	public static function is_local_environment( ?string $host = null ): bool {
		$target = null !== $host ? self::normalize_host( $host ) : self::get_current_host();
		if ( '' === $target ) {
			return false;
		}
		if ( in_array( $target, [ 'localhost', '127.0.0.1', '::1', '[::1]' ], true ) ) {
			return true;
		}
		foreach ( [ '.local', '.test', '.localhost' ] as $suffix ) {
			if ( strlen( $target ) > strlen( $suffix ) && substr( $target, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}
		return false;
	}

	public static function is_enforcement_enabled(): bool {
		if ( ! self::is_cli_test_mode() ) {
			return true;
		}
		$const = defined( 'WP_SEO_MCP_LICENSE_ENFORCE' ) && (bool) constant( 'WP_SEO_MCP_LICENSE_ENFORCE' );
		return (bool) apply_filters( 'wp_seo_mcp_license_enforce', $const );
	}

	/**
	 * Fast, 100% offline cryptographic license check used by Tool_Registry::execute().
	 */
	public static function is_active(): bool {
		if ( self::is_local_environment() ) {
			return true;
		}
		return 'active' === self::get_effective_status();
	}

	/**
	 * Verify an offline signed license token (Ed25519 WSM1 or OpenSSL ECDSA WSM2).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function verify_token( string $token, ?string $host = null ) {
		$pub_raw = self::get_public_key_raw();
		if ( '' === $pub_raw ) {
			return new WP_Error( 'mcp_license_no_public_key', 'License public key is not configured.' );
		}

		$clean = trim( $token );
		$parts = explode( '.', $clean );
		if ( 3 !== count( $parts ) || ! in_array( $parts[0], [ self::TOKEN_PREFIX_ED25519, self::TOKEN_PREFIX_OPENSSL ], true ) ) {
			return new WP_Error( 'mcp_license_malformed', 'License key format is invalid (expected WSM1.<payload>.<sig> or WSM2.<payload>.<sig>).' );
		}

		$prefix      = $parts[0];
		$payload_b64 = $parts[1];
		$sig_bin     = self::base64url_decode( $parts[2] );
		if ( false === $sig_bin || '' === $sig_bin ) {
			return new WP_Error( 'mcp_license_invalid_signature', 'License signature is malformed.' );
		}

		if ( self::TOKEN_PREFIX_ED25519 === $prefix ) {
			if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
				return new WP_Error( 'mcp_license_no_sodium', 'PHP libsodium extension is required to verify WSM1 (Ed25519) keys.' );
			}
			$pub_bin = self::base64url_decode( $pub_raw );
			if ( false === $pub_bin ) {
				$pub_bin = base64_decode( $pub_raw, true );
			}
			$pk_len  = defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' ) ? (int) SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES : 32;
			$sig_len = defined( 'SODIUM_CRYPTO_SIGN_BYTES' ) ? (int) SODIUM_CRYPTO_SIGN_BYTES : 64;
			if ( ! is_string( $pub_bin ) || strlen( $pub_bin ) !== $pk_len || strlen( $sig_bin ) !== $sig_len ) {
				return new WP_Error( 'mcp_license_invalid_signature', 'Ed25519 key or signature length is invalid.' );
			}
			if ( ! sodium_crypto_sign_verify_detached( $sig_bin, $payload_b64, $pub_bin ) ) {
				return new WP_Error( 'mcp_license_invalid_signature', 'License cryptographic signature verification failed.' );
			}
		} else {
			if ( ! function_exists( 'openssl_verify' ) ) {
				return new WP_Error( 'mcp_license_no_openssl', 'PHP OpenSSL extension is required to verify WSM2 keys.' );
			}
			$pem = self::normalize_pem_public_key( $pub_raw );
			$ok  = @openssl_verify( $payload_b64, $sig_bin, $pem, OPENSSL_ALGO_SHA256 );
			if ( 1 !== $ok ) {
				return new WP_Error( 'mcp_license_invalid_signature', 'License cryptographic signature verification failed.' );
			}
		}

		$payload_json = self::base64url_decode( $payload_b64 );
		$payload      = false !== $payload_json ? json_decode( $payload_json, true ) : null;
		if ( ! is_array( $payload ) || 1 !== (int) ( $payload['v'] ?? 0 ) ) {
			return new WP_Error( 'mcp_license_invalid_payload', 'License payload is invalid.' );
		}

		$domains = [];
		if ( isset( $payload['domains'] ) && is_array( $payload['domains'] ) ) {
			foreach ( $payload['domains'] as $d ) {
				if ( is_string( $d ) && '' !== trim( $d ) ) {
					$domains[] = self::normalize_host( $d );
				}
			}
		}
		if ( empty( $domains ) ) {
			return new WP_Error( 'mcp_license_invalid_payload', 'License payload contains no authorized domains.' );
		}

		$expires_at = isset( $payload['expires_at'] ) && is_string( $payload['expires_at'] ) ? trim( $payload['expires_at'] ) : '';
		if ( '' !== $expires_at ) {
			$exp_ts = strtotime( $expires_at );
			if ( false === $exp_ts || $exp_ts < time() ) {
				return new WP_Error( 'mcp_license_expired', 'License key has expired.' );
			}
		}

		$target_host = null !== $host ? self::normalize_host( $host ) : self::get_current_host();
		if ( ! self::is_local_environment( $target_host ) && ! self::host_matches_domains( $target_host, $domains ) ) {
			return new WP_Error(
				'mcp_license_domain_mismatch',
				sprintf( 'License key is not authorized for domain "%s".', $target_host )
			);
		}

		return [
			'id'         => sanitize_text_field( (string) ( $payload['id'] ?? '' ) ),
			'plan'       => sanitize_key( (string) ( $payload['plan'] ?? 'solo' ) ),
			'domains'    => $domains,
			'issued_at'  => sanitize_text_field( (string) ( $payload['issued_at'] ?? '' ) ),
			'expires_at' => $expires_at,
			'customer'   => sanitize_text_field( (string) ( $payload['customer'] ?? '' ) ),
		];
	}

	/**
	 * Activate an offline signed license key for the current site.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function activate( string $license_key ) {
		$clean_key = trim( sanitize_text_field( $license_key ) );
		if ( '' === $clean_key ) {
			return new WP_Error( 'mcp_missing_license_key', 'License key cannot be empty.' );
		}

		$verified = self::verify_token( $clean_key );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$envelope = Secret_Vault::encrypt( $clean_key, self::VAULT_CONTEXT );
		if ( is_wp_error( $envelope ) ) {
			return $envelope;
		}

		$state = [
			'status'          => 'active',
			'license_id'      => $verified['id'],
			'plan'            => $verified['plan'],
			'customer'        => $verified['customer'],
			'domains'         => $verified['domains'],
			'key_masked'      => self::mask_key( $clean_key ),
			'key_envelope'    => $envelope,
			'activated_host'  => self::get_current_host(),
			'issued_at'       => $verified['issued_at'],
			'expires_at'      => $verified['expires_at'],
			'last_checked_at' => time(),
		];

		if ( ! self::save_state_locked( $state ) ) {
			return new WP_Error( 'mcp_license_store_busy', 'Could not persist license state under atomic lock.' );
		}

		return $state;
	}

	/**
	 * Re-verify the stored encrypted license locally (zero HTTP calls).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function validate( bool $force = false ) {
		unset( $force );
		$state    = self::get_state();
		$envelope = is_array( $state['key_envelope'] ?? null ) ? $state['key_envelope'] : [];
		if ( empty( $envelope ) ) {
			return new WP_Error( 'mcp_license_not_activated', 'No license key is stored on this site.' );
		}

		$plain = Secret_Vault::decrypt( $envelope, self::VAULT_CONTEXT );
		if ( is_wp_error( $plain ) ) {
			return $plain;
		}

		$verified = self::verify_token( $plain );
		if ( is_wp_error( $verified ) ) {
			$code                     = $verified->get_error_code();
			$state['status']          = 'mcp_license_expired' === $code
				? 'expired'
				: ( 'mcp_license_domain_mismatch' === $code ? 'domain_mismatch' : 'invalid_signature' );
			$state['last_checked_at'] = time();
			self::save_state_locked( $state );
			return $verified;
		}

		$state['status']          = 'active';
		$state['license_id']      = $verified['id'];
		$state['plan']            = $verified['plan'];
		$state['customer']        = $verified['customer'];
		$state['domains']         = $verified['domains'];
		$state['expires_at']      = $verified['expires_at'];
		$state['last_checked_at'] = time();
		self::save_state_locked( $state );

		return $state;
	}

	/**
	 * Remove stored license state from this site.
	 *
	 * @return array<string, mixed>
	 */
	public static function deactivate(): array {
		$cleared = self::default_state();
		self::save_state_locked( $cleared, true );
		return $cleared;
	}

	/**
	 * Check whether a normalized host matches any authorized domain entry (exact, *.wildcard, or *).
	 *
	 * @param string[] $domains
	 */
	public static function host_matches_domains( string $host, array $domains ): bool {
		$clean_host = self::normalize_host( $host );
		if ( '' === $clean_host ) {
			return false;
		}

		foreach ( $domains as $pattern ) {
			$p = self::normalize_host( (string) $pattern );
			if ( '' === $p ) {
				continue;
			}
			if ( '*' === $p || $p === $clean_host ) {
				return true;
			}
			if ( 0 === strpos( $p, '*.' ) ) {
				$base = substr( $p, 2 );
				if ( '' !== $base && ( $clean_host === $base || ( strlen( $clean_host ) > strlen( $base ) + 1 && substr( $clean_host, -( strlen( $base ) + 1 ) ) === '.' . $base ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	public static function base64url_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * @return string|false
	 */
	public static function base64url_decode( string $data ) {
		$clean = strtr( trim( $data ), '-_', '+/' );
		$pad   = strlen( $clean ) % 4;
		if ( $pad > 0 ) {
			$clean .= str_repeat( '=', 4 - $pad );
		}
		return base64_decode( $clean, true );
	}

	private static function normalize_pem_public_key( string $raw ): string {
		if ( false !== strpos( $raw, '-----BEGIN PUBLIC KEY-----' ) ) {
			return $raw;
		}
		$clean = preg_replace( '/\s+/', '', $raw );
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( (string) $clean, 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	private static function mask_key( string $key ): string {
		$len = strlen( $key );
		if ( $len <= 12 ) {
			return str_repeat( '*', max( 4, $len ) );
		}
		return substr( $key, 0, 8 ) . '…' . substr( $key, -6 );
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function save_state_locked( array $state, bool $delete_on_inactive = false ): bool {
		$lock = Atomic_Lock::acquire( self::LOCK_KEY, Atomic_Lock::LOCK_TTL_SECONDS, 1500 );
		if ( null === $lock ) {
			return false;
		}
		try {
			Atomic_Lock::flush_option_cache( self::OPTION_KEY );
			if ( $delete_on_inactive ) {
				delete_option( self::OPTION_KEY );
				return true;
			}
			return false !== update_option( self::OPTION_KEY, $state, false )
				|| get_option( self::OPTION_KEY ) === $state;
		} finally {
			Atomic_Lock::release( self::LOCK_KEY, $lock );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function default_state(): array {
		return [
			'status'          => 'inactive',
			'license_id'      => '',
			'plan'            => '',
			'customer'        => '',
			'domains'         => [],
			'key_masked'      => '',
			'key_envelope'    => [],
			'activated_host'  => '',
			'issued_at'       => '',
			'expires_at'      => '',
			'last_checked_at' => 0,
		];
	}
}
