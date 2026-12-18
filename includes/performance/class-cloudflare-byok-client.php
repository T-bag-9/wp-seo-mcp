<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Performance;

use WP_Error;
use WP_SEO_MCP\Security\Secret_Vault;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional Cloudflare BYOK client encrypted via Secret_Vault (autoload = false).
 * Supports zone cache status read, targeted URL purge (max 30 URLs), and purge_everything.
 */
class Cloudflare_BYOK_Client {

	public const OPTION_KEY    = 'wp_seo_mcp_byok_cloudflare';
	public const VAULT_CONTEXT = 'byok-cloudflare-v1';
	private const API_BASE     = 'https://api.cloudflare.com/client/v4/zones/';

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save_credentials( string $api_token, string $zone_id, bool $enabled = true ) {
		$token = trim( $api_token );
		$zone  = trim( $zone_id );
		if ( '' === $token || '' === $zone || ! preg_match( '/^[a-zA-Z0-9]{16,64}$/', $zone ) ) {
			return new WP_Error( 'mcp_invalid_credentials', 'Valid Cloudflare API token and alphanumeric zone_id are required.' );
		}

		$payload  = (string) wp_json_encode( [ 'api_token' => $token, 'zone_id' => $zone ] );
		$envelope = Secret_Vault::encrypt( $payload, self::VAULT_CONTEXT );
		if ( is_wp_error( $envelope ) ) {
			return $envelope;
		}

		update_option(
			self::OPTION_KEY,
			[
				'envelope'   => $envelope,
				'enabled'    => $enabled,
				'updated_at' => gmdate( 'c' ),
			],
			false
		);

		return self::get_status();
	}

	public static function delete_credentials(): void {
		delete_option( self::OPTION_KEY );
	}

	public static function is_configured(): bool {
		$opt = get_option( self::OPTION_KEY, [] );
		return is_array( $opt ) && ! empty( $opt['envelope'] ) && is_array( $opt['envelope'] );
	}

	public static function is_enabled(): bool {
		$opt = get_option( self::OPTION_KEY, [] );
		return is_array( $opt ) && ! empty( $opt['enabled'] ) && ! empty( $opt['envelope'] ) && is_array( $opt['envelope'] );
	}

	/**
	 * @return array{configured: bool, enabled: bool, zone_id_masked: string, salt_mismatch: bool}
	 */
	public static function get_status(): array {
		$opt = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $opt ) || empty( $opt['envelope'] ) || ! is_array( $opt['envelope'] ) ) {
			return [
				'configured'     => false,
				'enabled'        => false,
				'zone_id_masked' => '',
				'salt_mismatch'  => false,
			];
		}

		$salt_mismatch = Secret_Vault::has_salt_mismatch( $opt['envelope'], self::VAULT_CONTEXT );
		$creds         = self::resolve_credentials();
		$zone_masked   = '';
		if ( is_array( $creds ) && ! empty( $creds['zone_id'] ) ) {
			$z           = (string) $creds['zone_id'];
			$zone_masked = strlen( $z ) > 8 ? substr( $z, 0, 4 ) . '****' . substr( $z, -4 ) : '****';
		}

		return [
			'configured'     => true,
			'enabled'        => ! empty( $opt['enabled'] ),
			'zone_id_masked' => $zone_masked,
			'salt_mismatch'  => $salt_mismatch,
		];
	}

	/**
	 * Read-only Cloudflare zone cache/performance settings.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_zone_cache_status() {
		$creds = self::resolve_credentials();
		if ( ! is_array( $creds ) ) {
			return new WP_Error( 'cloudflare_not_configured', 'Cloudflare BYOK credentials are not configured or cannot be decrypted.' );
		}

		$res = wp_remote_get(
			self::API_BASE . rawurlencode( $creds['zone_id'] ) . '/settings',
			[
				'timeout' => 5,
				'headers' => [
					'Authorization' => 'Bearer ' . $creds['api_token'],
					'Content-Type'  => 'application/json',
				],
			]
		);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'cloudflare_request_failed', $res->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $body ) || empty( $body['success'] ) ) {
			return new WP_Error( 'cloudflare_api_error', sprintf( 'Cloudflare settings request failed (HTTP %d).', $code ) );
		}

		$wanted   = [ 'cache_level', 'brotli', 'http3', 'always_use_https', 'automatic_platform_optimization' ];
		$settings = [];
		foreach ( (array) ( $body['result'] ?? [] ) as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && in_array( (string) $row['id'], $wanted, true ) ) {
				$settings[ (string) $row['id'] ] = $row['value'] ?? null;
			}
		}

		return [
			'ok'       => true,
			'settings' => $settings,
		];
	}

	/**
	 * Purge up to 30 specific URLs from Cloudflare edge cache.
	 *
	 * @param string[] $urls
	 * @return array<string, mixed>|WP_Error
	 */
	public function purge_urls( array $urls ) {
		$creds = self::resolve_credentials();
		if ( ! is_array( $creds ) ) {
			return new WP_Error( 'cloudflare_not_configured', 'Cloudflare BYOK credentials are not configured.' );
		}

		$clean = [];
		foreach ( $urls as $u ) {
			$s = trim( (string) $u );
			if ( '' !== $s && preg_match( '/^https?:\/\//i', $s ) ) {
				$clean[] = $s;
			}
		}
		$clean = array_slice( array_values( array_unique( $clean ) ), 0, 30 );
		if ( empty( $clean ) ) {
			return new WP_Error( 'cloudflare_empty_urls', 'Provide at least one valid HTTP/HTTPS URL to purge.' );
		}

		return $this->post_purge( $creds, [ 'files' => $clean ] );
	}

	/**
	 * Purge the entire Cloudflare zone cache.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function purge_everything() {
		$creds = self::resolve_credentials();
		if ( ! is_array( $creds ) ) {
			return new WP_Error( 'cloudflare_not_configured', 'Cloudflare BYOK credentials are not configured.' );
		}

		return $this->post_purge( $creds, [ 'purge_everything' => true ] );
	}

	/**
	 * @param array{api_token: string, zone_id: string} $creds
	 * @param array<string, mixed>                      $payload
	 * @return array<string, mixed>|WP_Error
	 */
	private function post_purge( array $creds, array $payload ) {
		$res = wp_remote_post(
			self::API_BASE . rawurlencode( $creds['zone_id'] ) . '/purge_cache',
			[
				'timeout' => 5,
				'headers' => [
					'Authorization' => 'Bearer ' . $creds['api_token'],
					'Content-Type'  => 'application/json',
				],
				'body'    => (string) wp_json_encode( $payload ),
			]
		);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'cloudflare_request_failed', $res->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $body ) || empty( $body['success'] ) ) {
			return new WP_Error( 'cloudflare_purge_failed', sprintf( 'Cloudflare purge_cache failed (HTTP %d).', $code ) );
		}

		return [
			'ok'       => true,
			'mode'     => ! empty( $payload['purge_everything'] ) ? 'purge_everything' : 'purge_urls',
			'purged'   => ! empty( $payload['purge_everything'] ) ? 'all' : count( (array) ( $payload['files'] ?? [] ) ),
		];
	}

	/**
	 * @return array{api_token: string, zone_id: string}|null
	 */
	private static function resolve_credentials(): ?array {
		$opt = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $opt ) || empty( $opt['envelope'] ) || ! is_array( $opt['envelope'] ) ) {
			return null;
		}
		$plain = Secret_Vault::decrypt( $opt['envelope'], self::VAULT_CONTEXT );
		if ( ! is_string( $plain ) || '' === $plain ) {
			return null;
		}
		$decoded = json_decode( $plain, true );
		if ( ! is_array( $decoded ) || empty( $decoded['api_token'] ) || empty( $decoded['zone_id'] ) ) {
			return null;
		}
		return [
			'api_token' => trim( (string) $decoded['api_token'] ),
			'zone_id'   => trim( (string) $decoded['zone_id'] ),
		];
	}
}
