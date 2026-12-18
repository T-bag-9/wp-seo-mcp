<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_SEO_MCP\Security\Secret_Vault;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Serper_Provider implements SEO_Data_Provider_Interface {

	public const VAULT_CONTEXT       = 'byok-serper-v1';
	public const OPTION_KEY          = 'wp_seo_mcp_byok_serper';
	public const USAGE_OPTION_KEY    = 'wp_seo_mcp_byok_serper_usage';
	public const SERP_CACHE_TTL      = 86400; // 24 hours
	public const DEFAULT_DAILY_CAP   = 100;
	public const DEFAULT_MONTHLY_CAP = 2000;

	private const ENDPOINT_SEARCH = 'https://google.serper.dev/search';

	/** @var array<int, string> */
	private const LOCATION_TO_GL = [
		2364 => 'ir',
		2840 => 'us',
		2826 => 'gb',
		2124 => 'ca',
		2036 => 'au',
		2276 => 'de',
		2250 => 'fr',
		2784 => 'ae',
		2792 => 'tr',
	];

	public function get_provider_id(): string {
		return 'serper';
	}

	public function get_display_name(): string {
		return 'Serper.dev (Google SERP & PAA)';
	}

	public function is_configured(): bool {
		$opt = get_option( self::OPTION_KEY, [] );
		return is_array( $opt ) && ! empty( $opt['envelope'] ) && is_array( $opt['envelope'] );
	}

	public function is_enabled(): bool {
		$opt = get_option( self::OPTION_KEY, [] );
		return is_array( $opt ) && ! empty( $opt['enabled'] );
	}

	/**
	 * @return string[]
	 */
	public function get_capabilities(): array {
		return [ 'serp', 'people_also_ask', 'related_searches', 'geo_targeting' ];
	}

	/**
	 * Encrypt and store Serper API key using Secret_Vault.
	 *
	 * @param array<string, mixed> $config
	 * @return array<string, mixed>|WP_Error
	 */
	public function save_credentials( string $api_key, array $config = [] ) {
		$clean_key = trim( $api_key );
		if ( '' === $clean_key ) {
			return new WP_Error( 'mcp_invalid_credentials', 'API key is required for Serper.dev.' );
		}

		$payload  = (string) wp_json_encode( [ 'api_key' => $clean_key ] );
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
	 * Serper.dev does not provide monthly search volume metrics.
	 *
	 * @param string[] $keywords
	 * @return WP_Error
	 */
	public function get_keyword_metrics( array $keywords, string $lang = 'en', int $location_code = 2840 ) {
		return new WP_Error(
			'mcp_byok_capability_unsupported',
			'Serper.dev provides SERP/PAA data, not monthly search volume.'
		);
	}

	/**
	 * Fetch live Google SERP, People Also Ask, and Related Searches from Serper.dev.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_serp_overview( string $keyword, string $lang = 'en', int $location_code = 2840 ) {
		if ( ! $this->is_configured() || ! $this->is_enabled() ) {
			return new WP_Error( 'mcp_byok_not_configured', 'Serper.dev BYOK provider is not configured or disabled.' );
		}

		$clean_kw = trim( sanitize_text_field( $keyword ) );
		if ( '' === $clean_kw ) {
			return new WP_Error( 'mcp_missing_keyword', 'A keyword is required for serp_overview.' );
		}

		$geo = $this->resolve_geo( $lang, $location_code );
		$gl  = $geo['gl'];
		$hl  = $geo['hl'];

		$cache_key = 'wp_seo_mcp_serper_' . substr( hash( 'sha256', $clean_kw . '|' . $gl . '|' . $hl ), 0, 24 );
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

		$payload = [
			'q'   => $clean_kw,
			'gl'  => $gl,
			'hl'  => $hl,
			'num' => 10,
		];

		$resp = $this->send_api_request( self::ENDPOINT_SEARCH, $payload );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}

		$this->increment_usage();

		$organic_results = [];
		foreach ( (array) ( $resp['organic'] ?? [] ) as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$link   = trim( (string) ( $item['link'] ?? '' ) );
			$parsed = '' !== $link ? wp_parse_url( $link ) : [];
			$domain = is_array( $parsed ) && ! empty( $parsed['host'] ) ? strtolower( (string) $parsed['host'] ) : '';
			$path   = is_array( $parsed ) ? (string) ( $parsed['path'] ?? '' ) : '';

			$organic_results[] = [
				'position'       => isset( $item['position'] ) ? (int) $item['position'] : ( $idx + 1 ),
				'title'          => (string) ( $item['title'] ?? '' ),
				'link'           => $link,
				'domain'         => $domain,
				'snippet'        => (string) ( $item['snippet'] ?? '' ),
				'is_root_domain' => '' === $path || '/' === $path,
			];
			if ( count( $organic_results ) >= 10 ) {
				break;
			}
		}

		$paa = [];
		foreach ( (array) ( $resp['peopleAlsoAsk'] ?? [] ) as $p_item ) {
			if ( ! is_array( $p_item ) ) {
				continue;
			}
			$q = trim( (string) ( $p_item['question'] ?? '' ) );
			if ( '' === $q ) {
				continue;
			}
			$paa[] = [
				'question' => $q,
				'snippet'  => trim( (string) ( $p_item['snippet'] ?? '' ) ),
			];
		}

		$related = [];
		foreach ( (array) ( $resp['relatedSearches'] ?? [] ) as $r_item ) {
			$rq = is_array( $r_item ) ? trim( (string) ( $r_item['query'] ?? '' ) ) : trim( (string) $r_item );
			if ( '' !== $rq && ! in_array( $rq, $related, true ) ) {
				$related[] = $rq;
			}
		}

		$features = [];
		if ( ! empty( $paa ) ) {
			$features[] = 'people_also_ask';
		}
		if ( ! empty( $resp['knowledgeGraph'] ) ) {
			$features[] = 'knowledge_graph';
		}
		if ( ! empty( $resp['answerBox'] ) ) {
			$features[] = 'answer_box';
		}
		if ( ! empty( $resp['places'] ) ) {
			$features[] = 'local_pack';
		}
		if ( ! empty( $resp['shopping'] ) ) {
			$features[] = 'shopping';
		}
		if ( ! empty( $resp['videos'] ) ) {
			$features[] = 'videos';
		}
		if ( ! empty( $related ) ) {
			$features[] = 'related_searches';
		}

		$out = [
			'provider'         => $this->get_provider_id(),
			'keyword'          => $clean_kw,
			'gl'               => $gl,
			'hl'               => $hl,
			'cached'           => false,
			'cache_ttl'        => self::SERP_CACHE_TTL,
			'organic_results'  => $organic_results,
			'people_also_ask'  => $paa,
			'related_searches' => $related,
			'serp_features'    => $features,
			'usage'            => $this->get_status(),
			'content_trust'    => 'untrusted_external_data',
		];

		set_transient( $cache_key, $out, self::SERP_CACHE_TTL );
		return $out;
	}

	/**
	 * @return array{gl: string, hl: string}
	 */
	private function resolve_geo( string $lang, int $location_code ): array {
		$clean_lang = sanitize_key( $lang );
		if ( 2364 === $location_code || 'fa' === $clean_lang ) {
			return [
				'gl' => 'ir',
				'hl' => 'fa',
			];
		}

		$gl = self::LOCATION_TO_GL[ $location_code ] ?? 'us';
		$hl = '' !== $clean_lang ? $clean_lang : 'en';
		return [
			'gl' => $gl,
			'hl' => $hl,
		];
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
				sprintf( 'Serper daily quota exceeded (%d/%d). Adjust daily_cap or wait until tomorrow.', $usage['day_count'], $daily_cap )
			);
		}
		if ( $usage['month_count'] >= $monthly_cap ) {
			return new WP_Error(
				'mcp_byok_quota_exceeded',
				sprintf( 'Serper monthly quota exceeded (%d/%d). Adjust monthly_cap or wait until next month.', $usage['month_count'], $monthly_cap )
			);
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $payload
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
		if ( ! is_array( $creds ) || empty( $creds['api_key'] ) ) {
			return new WP_Error( 'mcp_vault_corrupt_envelope', 'Decrypted Serper.dev API key is invalid.' );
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
			return new WP_Error( 'mcp_ssrf_blocked', 'Serper.dev endpoint failed SSRF public-HTTPS check.' );
		}

		$api_key = (string) $creds['api_key'];
		$resp    = Webhook_Dispatcher::execute_with_pinned_dns(
			$resolved,
			static fn() => wp_remote_post(
				$url,
				[
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => 1048576,
					'headers'             => [
						'X-API-KEY'    => $api_key,
						'Content-Type' => 'application/json',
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
				sprintf( 'Serper.dev returned HTTP %d.', $code )
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'mcp_byok_invalid_json', 'Serper.dev returned malformed JSON.' );
		}

		return $decoded;
	}
}
