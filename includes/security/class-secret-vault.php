<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Secret_Vault {

	/**
	 * رمزنگاری یک رشته حساس با libsodium (اولویت اول) یا AES-256-GCM همراه با اثرانگشت کلید برای تشخیص چرخش Salt.
	 *
	 * @return array{cipher: string, nonce: string, tag: string, ciphertext: string, key_fingerprint: string}|WP_Error
	 */
	public static function encrypt( string $plaintext, string $context = 'gsc-v1' ) {
		$key = self::derive_key( $context );
		$fp  = self::compute_key_fingerprint( $key );

		if ( function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ct    = sodium_crypto_secretbox( $plaintext, $nonce, $key );
			return [
				'cipher'          => 'sodium_secretbox',
				'nonce'           => base64_encode( $nonce ),
				'tag'             => '',
				'ciphertext'      => base64_encode( $ct ),
				'key_fingerprint' => $fp,
			];
		}

		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$nonce = random_bytes( 12 );
			$tag   = '';
			$ct    = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag );
			if ( false === $ct ) {
				return new WP_Error( 'mcp_vault_encrypt_failed', 'OpenSSL AES-256-GCM encryption failed.' );
			}
			return [
				'cipher'          => 'aes-256-gcm',
				'nonce'           => base64_encode( $nonce ),
				'tag'             => base64_encode( $tag ),
				'ciphertext'      => base64_encode( $ct ),
				'key_fingerprint' => $fp,
			];
		}

		return new WP_Error(
			'mcp_no_crypto_extension',
			'Neither libsodium nor OpenSSL AES-256-GCM is available on this PHP installation.'
		);
	}

	/**
	 * رمزگشایی امن پاکت ذخیره‌شده همراه با تشخیص صریح چرخش Salt وردپرس و محافظت طول Nonce/Tag در PHP 8+.
	 *
	 * @return string|WP_Error
	 */
	public static function decrypt( array $envelope, string $context = 'gsc-v1' ) {
		$key = self::derive_key( $context );

		if ( ! empty( $envelope['key_fingerprint'] ) && is_string( $envelope['key_fingerprint'] ) ) {
			$expected_fp = self::compute_key_fingerprint( $key );
			if ( ! hash_equals( $expected_fp, $envelope['key_fingerprint'] ) ) {
				return new WP_Error(
					'mcp_vault_salt_changed',
					'WordPress authentication salts changed since this secret was stored. Please re-save the credentials.'
				);
			}
		}

		$cipher = (string) ( $envelope['cipher'] ?? '' );
		$nonce  = base64_decode( (string) ( $envelope['nonce'] ?? '' ), true );
		$ct     = base64_decode( (string) ( $envelope['ciphertext'] ?? '' ), true );

		if ( false === $nonce || false === $ct || '' === $ct ) {
			return new WP_Error( 'mcp_vault_corrupt_envelope', 'Stored encrypted payload is malformed.' );
		}

		if ( 'sodium_secretbox' === $cipher ) {
			if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
				return new WP_Error( 'mcp_vault_missing_sodium', 'libsodium is required to decrypt this stored secret.' );
			}

			$expected_nonce_len = defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ? (int) SODIUM_CRYPTO_SECRETBOX_NONCEBYTES : 24;
			if ( strlen( $nonce ) !== $expected_nonce_len ) {
				return new WP_Error( 'mcp_vault_corrupt_envelope', 'Stored sodium nonce has an invalid length.' );
			}

			try {
				$plain = @sodium_crypto_secretbox_open( $ct, $nonce, $key );
			} catch ( Throwable $e ) {
				return new WP_Error(
					'mcp_vault_decrypt_failed',
					'Could not decrypt stored secret (WordPress salts may have rotated or data was altered).'
				);
			}

			if ( false === $plain ) {
				return new WP_Error(
					'mcp_vault_decrypt_failed',
					'Could not decrypt stored secret (WordPress salts may have rotated or data was altered).'
				);
			}
			return $plain;
		}

		if ( 'aes-256-gcm' === $cipher ) {
			if ( ! function_exists( 'openssl_decrypt' ) ) {
				return new WP_Error( 'mcp_vault_missing_openssl', 'OpenSSL is required to decrypt this stored secret.' );
			}
			$tag = base64_decode( (string) ( $envelope['tag'] ?? '' ), true );
			if ( false === $tag || 12 !== strlen( $nonce ) || 16 !== strlen( $tag ) ) {
				return new WP_Error( 'mcp_vault_corrupt_envelope', 'Stored AES-GCM authentication tag or nonce has an invalid length.' );
			}
			$plain = @openssl_decrypt( $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag );
			if ( false === $plain ) {
				return new WP_Error(
					'mcp_vault_decrypt_failed',
					'Could not decrypt stored secret (WordPress salts may have rotated or data was altered).'
				);
			}
			return $plain;
		}

		return new WP_Error( 'mcp_vault_unsupported_cipher', sprintf( 'Unsupported cipher "%s".', $cipher ) );
	}

	/**
	 * بررسی سریع بدون رمزگشایی کامل برای تشخیص ناهماهنگی Salt در پیشخوان.
	 */
	public static function has_salt_mismatch( array $envelope, string $context = 'gsc-v1' ): bool {
		if ( empty( $envelope['key_fingerprint'] ) || ! is_string( $envelope['key_fingerprint'] ) ) {
			return false;
		}
		$current_fp = self::compute_key_fingerprint( self::derive_key( $context ) );
		return ! hash_equals( $current_fp, $envelope['key_fingerprint'] );
	}

	private static function derive_key( string $context ): string {
		$clean_ctx = sanitize_key( $context );
		if ( '' === $clean_ctx ) {
			$clean_ctx = 'default';
		}

		if ( function_exists( 'wp_salt' ) ) {
			$material = (string) wp_salt( 'auth' ) . '|' . (string) wp_salt( 'secure_auth' );
		} else {
			$material = ( defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : 'wp-seo-mcp' )
				. '|'
				. ( defined( 'SECURE_AUTH_KEY' ) ? (string) SECURE_AUTH_KEY : ABSPATH );
		}

		// Keeps 100% backward compatibility with v1.7.0 GSC_Store when context='gsc-v1'.
		return hash( 'sha256', 'wp-seo-mcp-' . $clean_ctx . ':' . $material, true );
	}

	private static function compute_key_fingerprint( string $raw_key ): string {
		return substr( hash( 'sha256', 'wp-seo-mcp-fp:' . $raw_key ), 0, 16 );
	}
}
