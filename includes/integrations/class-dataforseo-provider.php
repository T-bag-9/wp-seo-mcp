<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_SEO_MCP\Security\Secret_Vault;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DataForSEO_Provider implements SEO_Data_Provider_Interface {

	public const VAULT_CONTEXT       = 'byok-dataforseo-v1';
	public const OPTION_KEY          = 'wp_seo_mcp_byok_dataforseo';
	public const USAGE_OPTION_KEY    = 'wp_seo_mcp_byok_dataforseo_usage';
	public const METRICS_CACHE_TTL   = 1209600; // 14 days
	public const SERP_CACHE_TTL      = 86400;   // 24 hours
	public const DEFAULT_DAILY_CAP   = 50;
	public const DEFAULT_MONTHLY_CAP = 500;

	private const ENDPOINT_KEYWORDS = 'https://api.dataforseo.com/v3/keywords_data/google_ads/search_volume/live';
	private const ENDPOINT_SERP     = 'https://api.dataforseo.com/v3/serp/google/organic/live/regular';

	public function get_provider_id(): string {
		return 'dataforseo';
	}

	public function get_display_name(): string {
		return 'DataForSEO';
	}

	public function is_configured(): bool {
		$opt = get_option( self::OPTION_KEY, [] );
		return is_array( $opt ) && ! empty( $opt['envelope'] ) && is_array( $opt['envelope'] );
	}

	/**
	 * @return string[]
	 */
	public function get_capabilities(): array {
		return [ 'search_volume', 'keyword_difficulty', 'serp', 'geo_targeting' ];
	}

	public function is_enabled(): bool {
		$opt = get_option( self::OPTION_KEY, [] );
		return is_array( $opt ) && ! empty( $opt['enabled'] );
	}

	/**
	 * Encrypt and store DataForSEO credentials using Secret_Vault.
	 *
	 * @param array<string, mixed> $config
	 * @return array<string, mixed>|WP_Error
	 */
	public function save_credentials( string $login, string $password, array $config = [] ) {
		$clean_login = trim( $login );
		$clean_pass  = trim( $password );
		if ( '' === $clean_login || '' === $clean_pass ) {
			return new WP_Error( 'mcp_invalid_credentials', 'Both login and password are required for DataForSEO.' );
		}

		$payload = (string) wp_json_encode(
			[
				'login'    => $clean_login,
				'password' => $clean_pass,
			]
		);

		$envelope = Secret_Vault::encrypt( $payload, self::VAULT_CONTEXT );
		if ( is_wp_error( $envelope ) ) {
			return $envelope;
		}

		$existing    = get_option( self::OPTION_KEY, [] );
		$existing    = is_array( $existing ) ? $existing : [];
		$daily_cap   = isset( $config['daily_cap'] ) ? max( 1, min( 10000, (int) $config['daily_cap'] ) ) : (int) ( $existing['daily_cap'] ?? self::DEFAULT_DAILY_CAP );
		$monthly_cap = isset( $config['monthly_cap'] ) ? max( 1, min( 100000, (int) $config['monthly_cap'] ) ) : (int) ( $existing['monthly_cap'] ?? self::DEFAULT_MONTHLY_CAP );
		$enabled     = array_key_exists( 'enabled', $config ) ? (bool) $config['enabled'] : true;

		update_option(
			self::OPTION_KEY,
			[
				'envelope'    => $envelope,
				'enabled'     => $enabled,
				'daily_cap'   => $daily_cap,
				'monthly_cap' => $monthly_cap,
			],
			false
		);

		return $this->get_status();
	}

	public function delete_credentials(): void {
		delete_option( self::OPTION_KEY );
	}

	/**
	 * @param array<string, mixed> $config
	 * @return array<string, mixed>
	 */
	public function update_settings( array $config ): array {
		$opt = get_option( self::OPTION_KEY, [] );
		$opt = is_array( $opt ) ? $opt : [];

		if ( array_key_exists( 'enabled', $config ) ) {
			$opt['enabled'] = (bool) $config['enabled'];
		}
		if ( isset( $config['daily_cap'] ) ) {
			$opt['daily_cap'] = max( 1, min( 10000, (int) $config['daily_cap'] ) );
		}
		if ( isset( $config['monthly_cap'] ) ) {
			$opt['monthly_cap'] = max( 1, min( 100000, (int) $config['monthly_cap'] ) );
		}

		update_option( self::OPTION_KEY, $opt, false );
		return $this->get_status();
	}

	/**
	 * Non-sensitive provider status (never exposes credentials or encrypted envelope).
	 *
	 * @return array<string, mixed>
	 */
	public function get_status(): array {
		$opt   = get_option( self::OPTION_KEY, [] );
		$opt   = is_array( $opt ) ? $opt : [];
		$usage = $this->get_usage();

		return [
			'provider_id'  => $this->get_provider_id(),
			'display_name' => $this->get_display_name(),
			'configured'   => $this->is_configured(),
			'enabled'      => $this->is_enabled(),
			'capabilities' => $this->get_capabilities(),
			'daily_used'   => $usage['day_count'],
			'daily_cap'    => (int) ( $opt['daily_cap'] ?? self::DEFAULT_DAILY_CAP ),
			'monthly_used' => $usage['month_count'],
			'monthly_cap'  => (int) ( $opt['monthly_cap'] ?? self::DEFAULT_MONTHLY_CAP ),
		];
	}

	/**
	 * @param string[] $keywords
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_keyword_metrics( array $keywords, string $lang = 'en', int $location_code = 2840 ) {
		if ( ! $this->is_configured() || ! $this->is_enabled() ) {
			return new WP_Error( 'mcp_byok_not_configured', 'DataForSEO BYOK provider is not configured or disabled.' );
		}

		$clean_kws = [];
		foreach ( $keywords as $kw ) {
			$k = trim( sanitize_text_field( (string) $kw ) );
			if ( '' !== $k && ! in_array( $k, $clean_kws, true ) ) {
				$clean_kws[] = $k;
			}
		}
		if ( empty( $clean_kws ) ) {
			return new WP_Error( 'mcp_missing_keywords', 'At least one keyword is required.' );
		}
		$clean_kws = array_slice( $clean_kws, 0, 50 );
		sort( $clean_kws );

		$cache_key = 'wp_seo_mcp_df_kw_' . substr( hash( 'sha256', implode( '|', $clean_kws ) . '|' . $lang . '|' . $location_code ), 0, 24 );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			$cached['cached']        = true;
			$cached['content_trust'] = 'untrusted_external_data';
			return $cached;
		}

		$quota_check = $this->check_quota();
		if ( is_wp_error( $quota_check ) ) {
			return $quota_check;
		}

		$body_payload = [
			[
				'keywords'      => $clean_kws,
				'language_code' => $lang,
				'location_code' => $location_code,
			],
		];

		$resp = $this->send_api_request( self::ENDPOINT_KEYWORDS, $body_payload );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}

		$this->increment_usage();

		$items   = [];
		$results = (array) ( $resp['tasks'][0]['result'] ?? [] );
		foreach ( $results as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$items[] = [
				'keyword'       => (string) ( $row['keyword'] ?? '' ),
				'search_volume' => isset( $row['search_volume'] ) ? (int) $row['search_volume'] : null,
				'competition'   => isset( $row['competition'] ) ? (float) $row['competition'] : null,
				'kd'            => isset( $row['keyword_difficulty'] ) ? (int) $row['keyword_difficulty'] : null,
				'cpc'           => isset( $row['cpc'] ) ? (float) $row['cpc'] : null,
			];
		}

		$out = [
			'provider'      => $this->get_provider_id(),
			'lang'          => $lang,
			'location_code' => $location_code,
			'cached'        => false,
			'cache_ttl'     => self::METRICS_CACHE_TTL,
			'items'         => $items,
			'usage'         => $this->get_status(),
			'content_trust' => 'untrusted_external_data',
		];

		set_transient( $cache_key, $out, self::METRICS_CACHE_TTL );
		return $out;
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_serp_overview( string $keyword, string $lang = 'en', int $location_code = 2840 ) {
		if ( ! $this->is_configured() || ! $this->is_enabled() ) {
			return new WP_Error( 'mcp_byok_not_configured', 'DataForSEO BYOK provider is not configured or disabled.' );
		}

		$clean_kw = trim( sanitize_text_field( $keyword ) );
		if ( '' === $clean_kw ) {
			return new WP_Error( 'mcp_missing_keyword', 'A keyword is required for serp_overview.' );
		}

		$cache_key = 'wp_seo_mcp_df_serp_' . substr( hash( 'sha256', $clean_kw . '|' . $lang . '|' . $location_code ), 0, 24 );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			$cached['cached']        = true;
			$cached['content_trust'] = 'untrusted_external_data';
			return $cached;
		}

		$quota_check = $this->check_quota();
		if ( is_wp_error( $quota_check ) ) {
			return $quota_check;
		}

		$body_payload = [
			[
				'keyword'       => $clean_kw,
				'language_code' => $lang,
				'location_code' => $location_code,
				'depth'         => 10,
			],
		];

		$resp = $this->send_api_request( self::ENDPOINT_SERP, $body_payload );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}

		$this->increment_usage();

		$organic = [];
		$items   = (array) ( $resp['tasks'][0]['result'][0]['items'] ?? [] );
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( 'organic' !== ( $item['type'] ?? 'organic' ) ) {
				continue;
			}
			$organic[] = [
				'rank'   => (int) ( $item['rank_group'] ?? $item['rank_absolute'] ?? ( count( $organic ) + 1 ) ),
				'url'    => (string) ( $item['url'] ?? '' ),
				'domain' => (string) ( $item['domain'] ?? '' ),
				'title'  => (string) ( $item['title'] ?? '' ),
			];
			if ( count( $organic ) >= 10 ) {
				break;
			}
		}

		$out = [
			'provider'      => $this->get_provider_id(),
			'keyword'       => $clean_kw,
			'lang'          => $lang,
			'location_code' => $location_code,
			'cached'        => false,
			'cache_ttl'     => self::SERP_CACHE_TTL,
			'top_results'   => $organic,
			'usage'         => $this->get_status(),
			'content_trust' => 'untrusted_external_data',
		];

		set_transient( $cache_key, $out, self::SERP_CACHE_TTL );
		return $out;
	}

	/**
	 * @return array{day: string, day_count: int, month: string, month_count: int}
	 */
	private function get_usage(): array {
		$today = gmdate( 'Y-m-d' );
		$month = gmdate( 'Y-m' );
		$raw   = get_option( self::USAGE_OPTION_KEY, [] );
		$raw   = is_array( $raw ) ? $raw : [];

		return [
			'day'         => $today,
			'day_count'   => ( (string) ( $raw['day'] ?? '' ) === $today ) ? (int) ( $raw['day_count'] ?? 0 ) : 0,
			'month'       => $month,
			'month_count' => ( (string) ( $raw['month'] ?? '' ) === $month ) ? (int) ( $raw['month_count'] ?? 0 ) : 0,
		];
	}

	private function increment_usage(): void {
		$usage = $this->get_usage();
		$usage['day_count']++;
		$usage['month_count']++;
		update_option( self::USAGE_OPTION_KEY, $usage, false );
	}

	/**
	 * @return true|WP_Error
	 */
	private function check_quota() {
		$opt         = get_option( self::OPTION_KEY, [] );
		$opt         = is_array( $opt ) ? $opt : [];
		$daily_cap   = (int) ( $opt['daily_cap'] ?? self::DEFAULT_DAILY_CAP );
		$monthly_cap = (int) ( $opt['monthly_cap'] ?? self::DEFAULT_MONTHLY_CAP );
		$usage       = $this->get_usage();

		if ( $usage['day_count'] >= $daily_cap ) {
			return new WP_Error(
				'mcp_byok_quota_exceeded',
				sprintf( 'BYOK daily quota exceeded (%d/%d). Adjust daily_cap or wait until tomorrow.', $usage['day_count'], $daily_cap )
			);
		}
		if ( $usage['month_count'] >= $monthly_cap ) {
			return new WP_Error(
				'mcp_byok_quota_exceeded',
				sprintf( 'BYOK monthly quota exceeded (%d/%d). Adjust monthly_cap or wait until next month.', $usage['month_count'], $monthly_cap )
			);
		}

		return true;
	}

	/**
	 * @param array<int, array<string, mixed>> $payload
	 * @return array<string, mixed>|WP_Error
	 */
	private function send_api_request( string $url, array $payload ) {
		$opt      = get_option( self::OPTION_KEY, [] );
		$envelope = is_array( $opt['envelope'] ?? null ) ? $opt['envelope'] : [];
		$plain    = Secret_Vault::decrypt( $envelope, self::VAULT_CONTEXT );
		if ( is_wp_error( $plain ) ) {
			return $plain;
		}
		$creds = json_decode( $plain, true );
		if ( ! is_array( $creds ) || empty( $creds['login'] ) || empty( $creds['password'] ) ) {
			return new WP_Error( 'mcp_vault_corrupt_envelope', 'Decrypted DataForSEO credentials are invalid.' );
		}

		$filtered = apply_filters( 'wp_seo_mcp_byok_http_response', null, $url, $payload, $this->get_provider_id() );
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		if ( is_array( $filtered ) ) {
			return $filtered;
		}

		$resolved = Webhook_Dispatcher::resolve_safe_public_url( $url, true );
		if ( null === $resolved ) {
			return new WP_Error( 'mcp_ssrf_blocked', 'BYOK endpoint failed SSRF public-HTTPS check.' );
		}

		$auth_header = 'Basic ' . base64_encode( $creds['login'] . ':' . $creds['password'] );
		$resp        = Webhook_Dispatcher::execute_with_pinned_dns(
			$resolved,
			static fn() => wp_remote_post(
				$url,
				[
					'timeout'             => 8,
					'redirection'         => 0,
					'limit_response_size' => 1048576,
					'headers'             => [
						'Authorization' => $auth_header,
						'Content-Type'  => 'application/json',
					],
					'body'                => (string) wp_json_encode( $payload ),
				]
			)
		);

		if ( is_wp_error( $resp ) ) {
			return $resp;
		}

		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'mcp_byok_http_error',
				sprintf( 'DataForSEO returned HTTP %d.', $code )
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'mcp_byok_invalid_json', 'DataForSEO returned malformed JSON.' );
		}

		return $decoded;
	}
}
