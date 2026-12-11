<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_SEO_MCP\Helpers\Path_Normalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GSC_Client {

	private const TOKEN_URL               = 'https://oauth2.googleapis.com/token';
	private const API_BASE                = 'https://searchconsole.googleapis.com/webmasters/v3/sites/';
	private const URL_INSPECTION_ENDPOINT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
	private const SCOPE                   = 'https://www.googleapis.com/auth/webmasters.readonly';
	private const TOKEN_TTL               = 3300;  // 55 min
	private const REPORT_TTL              = 21600; // 6 hours
	public const INSPECTION_CACHE_TTL     = 86400; // 24 hours
	public const INSPECTION_DAILY_LIMIT   = 2000;  // Google official per-property daily limit
	public const INSPECTION_SAFE_CAP      = 1800;  // Default soft safety cap leaving headroom
	public const INSPECTION_QUOTA_OPTION  = 'wp_seo_mcp_gsc_inspection_quota';
	public const SCOPE_WEB                = 'web';
	public const SCOPE_GENERATIVE_AI      = 'generativeAi';
	public const ALLOWED_SEARCH_SCOPES    = [ self::SCOPE_WEB, self::SCOPE_GENERATIVE_AI ];

	public static function normalize_search_scope( string $scope ): string {
		$clean = strtolower( trim( $scope ) );
		if ( in_array( $clean, [ 'generativeai', 'generative_ai', 'ai', 'ai_search' ], true ) ) {
			return self::SCOPE_GENERATIVE_AI;
		}
		return self::SCOPE_WEB;
	}

	public function is_configured(): bool {
		return null !== GSC_Store::load_credentials();
	}

	/**
	 * @return array|WP_Error
	 */
	public function query_search_analytics( array $body, bool $use_cache = true ) {
		$creds = GSC_Store::load_credentials();
		if ( null === $creds ) {
			return new WP_Error(
				'gsc_not_configured',
				'Google Search Console is not configured. Connect via Settings -> SEO MCP or define WP_SEO_MCP_GSC_KEY_FILE and WP_SEO_MCP_GSC_SITE_URL in wp-config.php.'
			);
		}

		$site_url  = (string) $creds['site_url'];
		$cache_key = 'wp_seo_mcp_gsc_' . md5( $site_url . '|' . (string) wp_json_encode( $body ) );

		if ( $use_cache ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$access_token = $this->get_access_token( $creds );
		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$endpoint = self::API_BASE . rawurlencode( $site_url ) . '/searchAnalytics/query';

		$response = wp_safe_remote_post(
			$endpoint,
			[
				'timeout'            => 20,
				'reject_unsafe_urls' => true,
				'headers'            => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
				'body'               => (string) wp_json_encode( $body ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			$msg = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'Unexpected GSC API response.';
			if ( 400 === $code && self::SCOPE_GENERATIVE_AI === (string) ( $body['scope'] ?? '' ) && false !== stripos( $msg, 'scope' ) ) {
				return new WP_Error(
					'gsc_scope_unsupported',
					sprintf( 'Google Search Console API did not accept scope="generativeAi" on this property: %s', $msg )
				);
			}
			return new WP_Error( 'gsc_api_error', sprintf( 'GSC API error (%d): %s', $code, $msg ) );
		}

		$rows = isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : [];

		if ( $use_cache ) {
			set_transient( $cache_key, $rows, self::REPORT_TTL );
		}

		return $rows;
	}

	/**
	 * دریافت داده‌های جست‌وجوی مولد (Generative AI: AI Overviews / AI Mode / Discover AI) از GSC API.
	 * مطابق محدودیت رسمی API گوگل، ابعاد فقط در سطح date/page قابل درخواست هستند (بدون کوئری و میانگین رتبه).
	 *
	 * @return array|WP_Error
	 */
	public function query_ai_search_analytics( array $body, bool $use_cache = true ) {
		$req = $body;
		$req['scope'] = self::SCOPE_GENERATIVE_AI;
		if ( isset( $req['dimensions'] ) && is_array( $req['dimensions'] ) ) {
			$req['dimensions'] = array_values(
				array_filter(
					array_map( 'strval', $req['dimensions'] ),
					static fn( string $d ): bool => in_array( $d, [ 'date', 'page', 'country', 'device' ], true )
				)
			);
			if ( empty( $req['dimensions'] ) ) {
				$req['dimensions'] = [ 'page' ];
			}
		} else {
			$req['dimensions'] = [ 'page' ];
		}

		return $this->query_search_analytics( $req, $use_cache );
	}

	/**
	 * دریافت وضعیت سهمیه روزانه Google URL Inspection API (بازنشانی خودکار بر اساس تاریخ UTC).
	 *
	 * @return array{date: string, used: int, daily_cap: int, google_daily_limit: int, remaining: int, exhausted: bool, last_429_at: string}
	 */
	public function get_inspection_quota_status( ?string $utc_date = null ): array {
		$today = ( is_string( $utc_date ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $utc_date ) )
			? $utc_date
			: gmdate( 'Y-m-d' );
		$cap   = self::resolve_inspection_daily_cap();
		$raw   = get_option( self::INSPECTION_QUOTA_OPTION, [] );

		$used        = 0;
		$last_429_at = '';
		if ( is_array( $raw ) && (string) ( $raw['date'] ?? '' ) === $today ) {
			$used        = max( 0, (int) ( $raw['used'] ?? 0 ) );
			$last_429_at = (string) ( $raw['last_429_at'] ?? '' );
		}

		return [
			'date'               => $today,
			'used'               => $used,
			'daily_cap'          => $cap,
			'google_daily_limit' => self::INSPECTION_DAILY_LIMIT,
			'remaining'          => max( 0, $cap - $used ),
			'exhausted'          => $used >= $cap,
			'last_429_at'        => $last_429_at,
		];
	}

	/**
	 * بررسی وضعیت واقعی ایندکس و کنونیکال یک URL از طریق Google URL Inspection API v1
	 * همراه با کش ۲۴ ساعته Transient و مدیریت سهمیه روزانه.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function inspect_url(
		string $inspection_url,
		bool $force_refresh = false,
		string $language_code = '',
		?string $utc_date = null
	) {
		$creds = GSC_Store::load_credentials();
		if ( null === $creds ) {
			return new WP_Error(
				'gsc_not_configured',
				'Google Search Console is not configured. Connect via Settings -> SEO MCP or define WP_SEO_MCP_GSC_KEY_FILE and WP_SEO_MCP_GSC_SITE_URL in wp-config.php.'
			);
		}

		$clean_url = trim( $inspection_url );
		$scheme    = strtolower( (string) wp_parse_url( $clean_url, PHP_URL_SCHEME ) );
		$host      = (string) wp_parse_url( $clean_url, PHP_URL_HOST );
		if ( '' === $clean_url || '' === $host || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new WP_Error( 'gsc_invalid_inspection_url', 'inspection_url must be a valid http or https URL.' );
		}

		$site_url  = (string) $creds['site_url'];
		$norm_url  = Path_Normalizer::normalize_url( $clean_url );
		$cache_key = 'wp_seo_mcp_url_insp_' . md5( $site_url . '|' . $norm_url );

		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				$cached['quota']  = $this->get_inspection_quota_status( $utc_date );
				return $cached;
			}
		}

		$quota = $this->get_inspection_quota_status( $utc_date );
		if ( $quota['exhausted'] ) {
			return new WP_Error(
				'gsc_inspection_quota_exceeded',
				sprintf(
					'Daily URL Inspection safety quota reached (%d/%d used on %s UTC). Use cached results or retry after UTC midnight.',
					$quota['used'],
					$quota['daily_cap'],
					$quota['date']
				),
				[ 'quota' => $quota ]
			);
		}

		$access_token = $this->get_access_token( $creds );
		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$payload = [
			'inspectionUrl' => $clean_url,
			'siteUrl'       => $site_url,
		];
		if ( '' !== trim( $language_code ) ) {
			$payload['languageCode'] = trim( $language_code );
		}

		$response = wp_safe_remote_post(
			self::URL_INSPECTION_ENDPOINT,
			[
				'timeout'            => 20,
				'reject_unsafe_urls' => true,
				'headers'            => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
				'body'               => (string) wp_json_encode( $payload ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 429 === $code ) {
			$this->mark_inspection_rate_limited( $utc_date );
			return new WP_Error(
				'gsc_inspection_rate_limited',
				'Google URL Inspection API rate limit (HTTP 429) reached. Pause inspection calls and retry later.',
				[ 'quota' => $this->get_inspection_quota_status( $utc_date ) ]
			);
		}

		if ( 403 === $code ) {
			$msg = is_array( $data ) && isset( $data['error']['message'] )
				? (string) $data['error']['message']
				: 'Service Account lacks URL Inspection permission or URL does not belong to the configured GSC property.';
			return new WP_Error( 'gsc_inspection_forbidden', sprintf( 'GSC URL Inspection forbidden (403): %s', $msg ) );
		}

		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			$msg = is_array( $data ) && isset( $data['error']['message'] )
				? (string) $data['error']['message']
				: 'Unexpected GSC URL Inspection API response.';
			return new WP_Error( 'gsc_api_error', sprintf( 'GSC URL Inspection API error (%d): %s', $code, $msg ) );
		}

		$quota_after = $this->consume_inspection_quota( $utc_date );
		$parsed      = self::parse_inspection_response( $data, $clean_url, $site_url );

		set_transient( $cache_key, $parsed, self::INSPECTION_CACHE_TTL );

		$parsed['cached'] = false;
		$parsed['quota']  = $quota_after;
		return $parsed;
	}

	/**
	 * بررسی دسته‌ای و زمان‌بندی‌شده مجموعه‌ای از URLها با حفظ سقف سهمیه و بودجه زمانی ۸ ثانیه‌ای.
	 *
	 * @param string[] $urls
	 * @return array<string, mixed>
	 */
	public function inspect_urls_batch(
		array $urls,
		bool $force_refresh = false,
		int $max_batch = 10,
		float $time_budget_sec = 8.0,
		?string $utc_date = null
	): array {
		$started_at      = microtime( true );
		$max_batch       = max( 1, min( 10, $max_batch ) );
		$time_budget_sec = max( 1.0, min( 20.0, $time_budget_sec ) );

		$unique_urls = [];
		foreach ( $urls as $raw ) {
			if ( ! is_string( $raw ) ) {
				continue;
			}
			$u = trim( $raw );
			if ( '' !== $u && ! isset( $unique_urls[ $u ] ) ) {
				$unique_urls[ $u ] = $u;
				if ( count( $unique_urls ) >= $max_batch ) {
					break;
				}
			}
		}

		$results            = [];
		$errors             = [];
		$cache_hits         = 0;
		$api_calls          = 0;
		$indexed_count      = 0;
		$not_indexed_count  = 0;
		$canonical_mismatch = 0;
		$stopped_early      = false;
		$stop_reason        = '';

		foreach ( array_values( $unique_urls ) as $u ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$stopped_early = true;
				$stop_reason   = 'time_budget_reached';
				break;
			}

			$res = $this->inspect_url( $u, $force_refresh, '', $utc_date );
			if ( is_wp_error( $res ) ) {
				$err_code     = $res->get_error_code();
				$errors[ $u ] = [
					'code'    => $err_code,
					'message' => $res->get_error_message(),
				];
				if ( in_array( $err_code, [ 'gsc_inspection_quota_exceeded', 'gsc_inspection_rate_limited', 'gsc_not_configured' ], true ) ) {
					$stopped_early = true;
					$stop_reason   = $err_code;
					break;
				}
				continue;
			}

			if ( ! empty( $res['cached'] ) ) {
				$cache_hits++;
			} else {
				$api_calls++;
			}

			$idx = is_array( $res['index_status'] ?? null ) ? $res['index_status'] : [];
			if ( ! empty( $idx['is_indexed'] ) ) {
				$indexed_count++;
			} else {
				$not_indexed_count++;
			}
			if ( false === ( $idx['canonical_match'] ?? null ) ) {
				$canonical_mismatch++;
			}

			unset( $res['quota'] );
			$results[] = $res;
		}

		return [
			'summary' => [
				'requested_count'          => count( $unique_urls ),
				'processed_count'          => count( $results ),
				'error_count'              => count( $errors ),
				'cache_hits'               => $cache_hits,
				'api_calls'                => $api_calls,
				'indexed_count'            => $indexed_count,
				'not_indexed_count'        => $not_indexed_count,
				'canonical_mismatch_count' => $canonical_mismatch,
				'stopped_early'            => $stopped_early,
				'stop_reason'              => $stop_reason,
				'elapsed_ms'               => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
			],
			'quota'   => $this->get_inspection_quota_status( $utc_date ),
			'results' => $results,
			'errors'  => $errors,
		];
	}

	/**
	 * پارس استاندارد و شفاف پاسخ Google URL Inspection API v1 همراه با مقایسه googleCanonical و userCanonical.
	 *
	 * @return array<string, mixed>
	 */
	public static function parse_inspection_response( array $data, string $inspection_url, string $site_url = '' ): array {
		$ir  = isset( $data['inspectionResult'] ) && is_array( $data['inspectionResult'] ) ? $data['inspectionResult'] : $data;
		$idx = isset( $ir['indexStatusResult'] ) && is_array( $ir['indexStatusResult'] ) ? $ir['indexStatusResult'] : [];
		$rr  = isset( $ir['richResultsResult'] ) && is_array( $ir['richResultsResult'] ) ? $ir['richResultsResult'] : [];

		$verdict          = strtoupper( trim( (string) ( $idx['verdict'] ?? 'VERDICT_UNSPECIFIED' ) ) );
		$is_indexed       = 'PASS' === $verdict;
		$coverage_state   = trim( (string) ( $idx['coverageState'] ?? '' ) );
		$indexing_state   = strtoupper( trim( (string) ( $idx['indexingState'] ?? '' ) ) );
		$robots_state     = strtoupper( trim( (string) ( $idx['robotsTxtState'] ?? '' ) ) );
		$fetch_state      = strtoupper( trim( (string) ( $idx['pageFetchState'] ?? '' ) ) );
		$last_crawl_time  = trim( (string) ( $idx['lastCrawlTime'] ?? '' ) );
		$crawled_as       = strtoupper( trim( (string) ( $idx['crawledAs'] ?? '' ) ) );
		$google_canonical = trim( (string) ( $idx['googleCanonical'] ?? '' ) );
		$user_canonical   = trim( (string) ( $idx['userCanonical'] ?? '' ) );

		$sitemaps = [];
		if ( isset( $idx['sitemap'] ) && is_array( $idx['sitemap'] ) ) {
			foreach ( array_slice( $idx['sitemap'], 0, 10 ) as $sm ) {
				if ( is_string( $sm ) && '' !== trim( $sm ) ) {
					$sitemaps[] = trim( $sm );
				}
			}
		}

		$referring_urls = [];
		if ( isset( $idx['referringUrls'] ) && is_array( $idx['referringUrls'] ) ) {
			foreach ( array_slice( $idx['referringUrls'], 0, 10 ) as $ru ) {
				if ( is_string( $ru ) && '' !== trim( $ru ) ) {
					$referring_urls[] = trim( $ru );
				}
			}
		}

		// مقایسه دقیق googleCanonical با userCanonical (یا URL بررسی‌شده در صورت نبود userCanonical) با نرمال‌سازی UTF-8/اسلش.
		$canonical_match           = null;
		$canonical_mismatch_reason = '';
		if ( '' !== $google_canonical ) {
			$norm_google = Path_Normalizer::normalize_url( $google_canonical );
			$ref_url     = '' !== $user_canonical ? $user_canonical : $inspection_url;
			$norm_ref    = Path_Normalizer::normalize_url( $ref_url );
			$canonical_match = ( $norm_google === $norm_ref );
			if ( ! $canonical_match ) {
				$canonical_mismatch_reason = '' !== $user_canonical
					? 'google_ignored_user_canonical'
					: 'google_selected_different_canonical';
			}
		}

		// پارس Rich Results
		$rr_verdict = strtoupper( trim( (string) ( $rr['verdict'] ?? '' ) ) );
		$rr_types   = [];
		$rr_issues  = [];
		if ( isset( $rr['detectedItems'] ) && is_array( $rr['detectedItems'] ) ) {
			foreach ( $rr['detectedItems'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$rtype = trim( (string) ( $item['richResultType'] ?? '' ) );
				if ( '' !== $rtype ) {
					$rr_types[] = $rtype;
				}
				foreach ( (array) ( $item['items'] ?? [] ) as $sub ) {
					if ( ! is_array( $sub ) ) {
						continue;
					}
					foreach ( (array) ( $sub['issues'] ?? [] ) as $iss ) {
						if ( is_array( $iss ) && count( $rr_issues ) < 10 ) {
							$rr_issues[] = [
								'type'     => $rtype,
								'severity' => strtoupper( (string) ( $iss['severity'] ?? '' ) ),
								'message'  => trim( (string) ( $iss['issueMessage'] ?? '' ) ),
							];
						}
					}
				}
			}
		}

		$summary_parts = [];
		if ( $is_indexed ) {
			$summary_parts[] = 'URL is indexed by Google' . ( '' !== $coverage_state ? ' (' . $coverage_state . ')' : '' ) . '.';
		} else {
			$summary_parts[] = 'URL is NOT indexed by Google' . ( '' !== $coverage_state ? ': ' . $coverage_state : '' ) . '.';
		}
		if ( false === $canonical_match ) {
			$summary_parts[] = sprintf(
				'Canonical mismatch: Google selected "%s" instead of "%s".',
				$google_canonical,
				'' !== $user_canonical ? $user_canonical : $inspection_url
			);
		}
		if ( 'DISALLOWED' === $robots_state ) {
			$summary_parts[] = 'Crawl blocked by robots.txt.';
		}

		return [
			'inspection_url'    => $inspection_url,
			'site_url'          => $site_url,
			'inspected_at'      => gmdate( 'c' ),
			'inspection_link'   => trim( (string) ( $ir['inspectionResultLink'] ?? '' ) ),
			'index_status'      => [
				'verdict'                   => $verdict,
				'is_indexed'                => $is_indexed,
				'coverage_state'            => $coverage_state,
				'indexing_state'            => $indexing_state,
				'robots_txt_state'          => $robots_state,
				'page_fetch_state'          => $fetch_state,
				'last_crawl_time'           => $last_crawl_time,
				'crawled_as'                => $crawled_as,
				'google_canonical'          => $google_canonical,
				'user_canonical'            => $user_canonical,
				'canonical_match'           => $canonical_match,
				'canonical_mismatch_reason' => $canonical_mismatch_reason,
				'sitemaps'                  => $sitemaps,
				'referring_urls'            => $referring_urls,
			],
			'rich_results'      => [
				'verdict'        => $rr_verdict,
				'detected_types' => array_values( array_unique( $rr_types ) ),
				'issues_count'   => count( $rr_issues ),
				'issues'         => $rr_issues,
			],
			'diagnosis_summary' => implode( ' ', $summary_parts ),
		];
	}

	private static function resolve_inspection_daily_cap(): int {
		if ( defined( 'WP_SEO_MCP_URL_INSPECTION_DAILY_CAP' ) && is_numeric( WP_SEO_MCP_URL_INSPECTION_DAILY_CAP ) ) {
			return max( 1, min( self::INSPECTION_DAILY_LIMIT, (int) WP_SEO_MCP_URL_INSPECTION_DAILY_CAP ) );
		}
		return self::INSPECTION_SAFE_CAP;
	}

	/**
	 * @return array{date: string, used: int, daily_cap: int, google_daily_limit: int, remaining: int, exhausted: bool, last_429_at: string}
	 */
	private function consume_inspection_quota( ?string $utc_date = null ): array {
		$cur    = $this->get_inspection_quota_status( $utc_date );
		$record = [
			'date'        => $cur['date'],
			'used'        => $cur['used'] + 1,
			'last_429_at' => $cur['last_429_at'],
		];
		update_option( self::INSPECTION_QUOTA_OPTION, $record, false );
		return $this->get_inspection_quota_status( $utc_date );
	}

	private function mark_inspection_rate_limited( ?string $utc_date = null ): void {
		$cur    = $this->get_inspection_quota_status( $utc_date );
		$record = [
			'date'        => $cur['date'],
			'used'        => $cur['used'],
			'last_429_at' => gmdate( 'c' ),
		];
		update_option( self::INSPECTION_QUOTA_OPTION, $record, false );
	}

	/**
	 * @param array{site_url: string, client_email: string, private_key: string, token_uri: string, source: string} $creds
	 * @return string|WP_Error
	 */
	private function get_access_token( array $creds ) {
		$token_uri = ! empty( $creds['token_uri'] ) ? trim( (string) $creds['token_uri'] ) : self::TOKEN_URL;
		if ( ! GSC_Store::is_allowed_token_uri( $token_uri ) ) {
			return new WP_Error(
				'mcp_invalid_gsc_token_uri',
				'GSC token_uri is not an official Google OAuth2 token endpoint.'
			);
		}

		$token_key  = GSC_Store::get_access_token_transient_key( (string) $creds['client_email'], $token_uri );
		$cached_tok = get_transient( $token_key );

		if ( is_string( $cached_tok ) && '' !== $cached_tok ) {
			return $cached_tok;
		}

		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'gsc_openssl_missing', 'PHP OpenSSL extension is required for Service Account authentication.' );
		}

		$now    = time();
		$header = $this->base64url_encode( (string) wp_json_encode( [ 'alg' => 'RS256', 'typ' => 'JWT' ] ) );
		$claims = $this->base64url_encode(
			(string) wp_json_encode(
				[
					'iss'   => (string) $creds['client_email'],
					'scope' => self::SCOPE,
					'aud'   => $token_uri,
					'iat'   => $now,
					'exp'   => $now + 3600,
				]
			)
		);

		$signing_input = $header . '.' . $claims;
		$signature     = '';

		$signed = openssl_sign( $signing_input, $signature, (string) $creds['private_key'], OPENSSL_ALGO_SHA256 );
		if ( ! $signed ) {
			return new WP_Error( 'gsc_jwt_sign_failed', 'Failed to sign JWT using Service Account private key.' );
		}

		$jwt = $signing_input . '.' . $this->base64url_encode( $signature );

		$response = wp_safe_remote_post(
			$token_uri,
			[
				'timeout'            => 15,
				'reject_unsafe_urls' => true,
				'body'               => [
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$err = isset( $body['error_description'] ) ? (string) $body['error_description'] : 'Could not obtain Google OAuth access token.';
			return new WP_Error( 'gsc_token_error', $err );
		}

		$token = (string) $body['access_token'];
		set_transient( $token_key, $token, self::TOKEN_TTL );

		return $token;
	}

	private function base64url_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
