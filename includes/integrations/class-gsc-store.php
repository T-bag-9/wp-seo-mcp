<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Security\Secret_Vault;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GSC_Store {

	public const CONFIG_OPTION_KEY     = 'wp_seo_mcp_gsc_config';
	public const ALLOWED_DIMENSIONS    = [ 'page', 'query', 'page_query' ];
	public const ALLOWED_SEARCH_SCOPES = [ GSC_Client::SCOPE_WEB, GSC_Client::SCOPE_GENERATIVE_AI ];
	public const ALLOWED_TOKEN_URIS = [
		'https://oauth2.googleapis.com/token',
		'https://www.googleapis.com/oauth2/v4/token',
		'https://accounts.google.com/o/oauth2/token',
	];

	public static function is_allowed_token_uri( string $uri ): bool {
		$trimmed = trim( $uri );
		if ( '' === $trimmed ) {
			return false;
		}
		$parsed = wp_parse_url( $trimmed );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) || isset( $parsed['port'] ) || isset( $parsed['query'] ) || isset( $parsed['fragment'] ) ) {
			return false;
		}
		$normalized = strtolower( (string) $parsed['scheme'] ) . '://' . strtolower( (string) $parsed['host'] ) . (string) ( $parsed['path'] ?? '' );
		return in_array( $normalized, self::ALLOWED_TOKEN_URIS, true );
	}

	public static function get_access_token_transient_key( string $client_email, string $token_uri = 'https://oauth2.googleapis.com/token' ): string {
		return 'wp_seo_mcp_gsc_tok_' . md5( $client_email . '|' . $token_uri );
	}

	private static function clear_access_token_transients( array $emails ): void {
		delete_transient( 'wp_seo_mcp_gsc_access_token' );
		foreach ( array_unique( array_filter( array_map( 'strval', $emails ) ) ) as $email ) {
			delete_transient( 'wp_seo_mcp_gsc_tok_' . md5( $email ) );
			foreach ( self::ALLOWED_TOKEN_URIS as $uri ) {
				delete_transient( self::get_access_token_transient_key( $email, $uri ) );
			}
		}
	}

	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'seo_mcp_gsc_metrics';
	}

	/**
	 * بررسی منبع فعال احراز هویت GSC (اولویت: wp-config.php سپس تنظیم رمزنگاری‌شده پیشخوان).
	 *
	 * @return array{configured: bool, source: string, site_url: string, client_email: string, cipher: string, updated_at: string}
	 */
	public static function get_connection_status(): array {
		if (
			defined( 'WP_SEO_MCP_GSC_KEY_FILE' )
			&& defined( 'WP_SEO_MCP_GSC_SITE_URL' )
			&& is_string( WP_SEO_MCP_GSC_KEY_FILE )
			&& is_string( WP_SEO_MCP_GSC_SITE_URL )
			&& '' !== trim( WP_SEO_MCP_GSC_KEY_FILE )
			&& '' !== trim( WP_SEO_MCP_GSC_SITE_URL )
			&& is_readable( WP_SEO_MCP_GSC_KEY_FILE )
		) {
			$email = '';
			$raw   = @file_get_contents( WP_SEO_MCP_GSC_KEY_FILE );
			if ( is_string( $raw ) ) {
				$decoded = json_decode( $raw, true );
				if ( is_array( $decoded ) && ! empty( $decoded['client_email'] ) ) {
					$email = (string) $decoded['client_email'];
				}
			}

			return [
				'configured'       => true,
				'decryption_error' => false,
				'source'           => 'wp_config',
				'site_url'         => trim( WP_SEO_MCP_GSC_SITE_URL ),
				'client_email'     => self::mask_email( $email ),
				'cipher'           => 'filesystem',
				'updated_at'       => '',
			];
		}

		$saved = get_option( self::CONFIG_OPTION_KEY, [] );
		if ( is_array( $saved ) && ! empty( $saved['ciphertext'] ) && ! empty( $saved['site_url'] ) ) {
			$base = [
				'source'       => 'encrypted_option',
				'site_url'     => (string) $saved['site_url'],
				'client_email' => self::mask_email( (string) ( $saved['client_email'] ?? '' ) ),
				'cipher'       => (string) ( $saved['cipher'] ?? '' ),
				'updated_at'   => (string) ( $saved['updated_at'] ?? '' ),
			];

			if ( Secret_Vault::has_salt_mismatch( $saved, 'gsc-v1' ) ) {
				return array_merge(
					[
						'configured'       => false,
						'decryption_error' => true,
						'error_code'       => 'mcp_vault_salt_changed',
						'error_message'    => 'WordPress authentication salts changed since these credentials were stored. Please re-save your Service Account JSON.',
					],
					$base
				);
			}

			$plain = Secret_Vault::decrypt( $saved, 'gsc-v1' );
			if ( is_wp_error( $plain ) ) {
				return array_merge(
					[
						'configured'       => false,
						'decryption_error' => true,
						'error_code'       => $plain->get_error_code(),
						'error_message'    => $plain->get_error_message(),
					],
					$base
				);
			}

			return array_merge(
				[
					'configured'       => true,
					'decryption_error' => false,
				],
				$base
			);
		}

		return [
			'configured'       => false,
			'decryption_error' => false,
			'source'           => 'none',
			'site_url'         => '',
			'client_email'     => '',
			'cipher'           => '',
			'updated_at'       => '',
		];
	}

	/**
	 * اعتبارسنجی و ذخیره رمزنگاری‌شده Service Account JSON در wp_options (autoload=false).
	 *
	 * @return array|WP_Error
	 */
	public static function save_credentials( string $site_url, string $service_account_json ) {
		$clean_site_url = self::sanitize_gsc_property( $site_url );
		if ( is_wp_error( $clean_site_url ) ) {
			return $clean_site_url;
		}

		$decoded = json_decode( trim( $service_account_json ), true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return new WP_Error( 'mcp_invalid_gsc_json', 'Service Account JSON is not valid JSON.' );
		}

		$type         = (string) ( $decoded['type'] ?? '' );
		$client_email = trim( (string) ( $decoded['client_email'] ?? '' ) );
		$private_key  = (string) ( $decoded['private_key'] ?? '' );

		if ( 'service_account' !== $type ) {
			return new WP_Error( 'mcp_invalid_gsc_account_type', 'JSON must have type="service_account".' );
		}
		if ( '' === $client_email || false === strpos( $client_email, '@' ) ) {
			return new WP_Error( 'mcp_missing_gsc_email', 'Service Account JSON is missing a valid client_email.' );
		}
		if ( '' === trim( $private_key ) || false === strpos( $private_key, 'PRIVATE KEY' ) ) {
			return new WP_Error( 'mcp_missing_gsc_key', 'Service Account JSON is missing a PEM private_key.' );
		}

		if ( function_exists( 'openssl_pkey_get_private' ) ) {
			$pkey = @openssl_pkey_get_private( $private_key );
			if ( false === $pkey ) {
				return new WP_Error( 'mcp_invalid_gsc_private_key', 'OpenSSL could not parse the provided private_key.' );
			}
		}

		$token_uri = ! empty( $decoded['token_uri'] ) && is_string( $decoded['token_uri'] )
			? trim( $decoded['token_uri'] )
			: 'https://oauth2.googleapis.com/token';

		if ( ! self::is_allowed_token_uri( $token_uri ) ) {
			return new WP_Error(
				'mcp_invalid_gsc_token_uri',
				'Service Account JSON token_uri must point to an official Google OAuth2 token endpoint.'
			);
		}

		$minimal_secret = (string) wp_json_encode(
			[
				'client_email' => $client_email,
				'private_key'  => $private_key,
				'token_uri'    => $token_uri,
			],
			JSON_UNESCAPED_SLASHES
		);

		$encrypted = Secret_Vault::encrypt( $minimal_secret, 'gsc-v1' );
		if ( is_wp_error( $encrypted ) ) {
			return $encrypted;
		}

		$prev_saved = get_option( self::CONFIG_OPTION_KEY, [] );
		$prev_email = is_array( $prev_saved ) ? (string) ( $prev_saved['client_email'] ?? '' ) : '';

		$record = [
			'site_url'        => $clean_site_url,
			'client_email'    => sanitize_text_field( $client_email ),
			'cipher'          => $encrypted['cipher'],
			'nonce'           => $encrypted['nonce'],
			'tag'             => $encrypted['tag'],
			'ciphertext'      => $encrypted['ciphertext'],
			'key_fingerprint' => $encrypted['key_fingerprint'],
			'updated_at'      => current_time( 'mysql' ),
		];

		update_option( self::CONFIG_OPTION_KEY, $record, false );
		self::clear_access_token_transients( [ $prev_email, $client_email ] );

		return [
			'saved'        => true,
			'source'       => 'encrypted_option',
			'site_url'     => $clean_site_url,
			'client_email' => self::mask_email( $client_email ),
			'cipher'       => $encrypted['cipher'],
		];
	}

	public static function delete_credentials(): void {
		$saved  = get_option( self::CONFIG_OPTION_KEY, [] );
		$emails = [];
		if ( is_array( $saved ) && ! empty( $saved['client_email'] ) ) {
			$emails[] = (string) $saved['client_email'];
		}
		delete_option( self::CONFIG_OPTION_KEY );
		self::clear_access_token_transients( $emails );
	}

	/**
	 * بارگذاری و رمزگشایی اعتبارنامه‌های GSC (هرگز در خروجی MCP یا HTML بازگردانده نشود).
	 *
	 * @return array{site_url: string, client_email: string, private_key: string, token_uri: string, source: string}|null
	 */
	public static function load_credentials(): ?array {
		if (
			defined( 'WP_SEO_MCP_GSC_KEY_FILE' )
			&& defined( 'WP_SEO_MCP_GSC_SITE_URL' )
			&& is_string( WP_SEO_MCP_GSC_KEY_FILE )
			&& is_string( WP_SEO_MCP_GSC_SITE_URL )
			&& '' !== trim( WP_SEO_MCP_GSC_KEY_FILE )
			&& '' !== trim( WP_SEO_MCP_GSC_SITE_URL )
			&& is_readable( WP_SEO_MCP_GSC_KEY_FILE )
		) {
			$raw     = @file_get_contents( WP_SEO_MCP_GSC_KEY_FILE );
			$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( is_array( $decoded ) && ! empty( $decoded['client_email'] ) && ! empty( $decoded['private_key'] ) ) {
				$token_uri = ! empty( $decoded['token_uri'] ) && is_string( $decoded['token_uri'] )
					? trim( (string) $decoded['token_uri'] )
					: 'https://oauth2.googleapis.com/token';
				if ( ! self::is_allowed_token_uri( $token_uri ) ) {
					return null;
				}
				return [
					'site_url'     => trim( WP_SEO_MCP_GSC_SITE_URL ),
					'client_email' => (string) $decoded['client_email'],
					'private_key'  => (string) $decoded['private_key'],
					'token_uri'    => $token_uri,
					'source'       => 'wp_config',
				];
			}
		}

		$saved = get_option( self::CONFIG_OPTION_KEY, [] );
		if ( ! is_array( $saved ) || empty( $saved['ciphertext'] ) || empty( $saved['site_url'] ) ) {
			return null;
		}

		$plaintext = Secret_Vault::decrypt( $saved, 'gsc-v1' );
		if ( is_wp_error( $plaintext ) || ! is_string( $plaintext ) || '' === $plaintext ) {
			return null;
		}

		$decoded = json_decode( $plaintext, true );
		if ( ! is_array( $decoded ) || empty( $decoded['client_email'] ) || empty( $decoded['private_key'] ) ) {
			return null;
		}

		$token_uri = ! empty( $decoded['token_uri'] ) && is_string( $decoded['token_uri'] )
			? trim( (string) $decoded['token_uri'] )
			: 'https://oauth2.googleapis.com/token';
		if ( ! self::is_allowed_token_uri( $token_uri ) ) {
			return null;
		}

		return [
			'site_url'     => (string) $saved['site_url'],
			'client_email' => (string) $decoded['client_email'],
			'private_key'  => (string) $decoded['private_key'],
			'token_uri'    => $token_uri,
			'source'       => 'encrypted_option',
		];
	}

	/**
	 * همگام‌سازی صفحه‌بندی‌شده داده‌های GSC به جدول محلی {prefix}seo_mcp_gsc_metrics.
	 *
	 * @return array|WP_Error
	 */
	public function sync_date_range(
		GSC_Client $client,
		string $start_date,
		string $end_date,
		string $dimension_type = 'page_query',
		int $row_limit = 500,
		int $start_row = 0,
		string $search_scope = GSC_Client::SCOPE_WEB
	) {
		$dimension_type = sanitize_key( $dimension_type );
		$search_scope   = GSC_Client::normalize_search_scope( $search_scope );

		if ( ! in_array( $dimension_type, self::ALLOWED_DIMENSIONS, true ) ) {
			return new WP_Error( 'mcp_invalid_dimension', 'Allowed dimension_type values: page, query, page_query.' );
		}

		if ( GSC_Client::SCOPE_GENERATIVE_AI === $search_scope && 'page' !== $dimension_type ) {
			return new WP_Error(
				'mcp_generative_ai_dimension_unsupported',
				'Google Generative AI Search Console scope only supports dimension_type="page" (query-level breakdown is not provided by the API).'
			);
		}

		if ( ! $this->is_valid_date( $start_date ) || ! $this->is_valid_date( $end_date ) || $start_date > $end_date ) {
			return new WP_Error( 'mcp_invalid_date_range', 'Valid YYYY-MM-DD start_date <= end_date is required.' );
		}

		$row_limit = max( 1, min( 1000, $row_limit ) );
		$start_row = max( 0, $start_row );

		$dims = [ 'date' ];
		if ( 'page' === $dimension_type ) {
			$dims[] = 'page';
		} elseif ( 'query' === $dimension_type ) {
			$dims[] = 'query';
		} else {
			$dims[] = 'page';
			$dims[] = 'query';
		}

		$req_body = [
			'startDate'  => $start_date,
			'endDate'    => $end_date,
			'dimensions' => $dims,
			'rowLimit'   => $row_limit,
			'startRow'   => $start_row,
		];
		if ( GSC_Client::SCOPE_GENERATIVE_AI === $search_scope ) {
			$req_body['scope'] = GSC_Client::SCOPE_GENERATIVE_AI;
		}

		$rows = $client->query_search_analytics( $req_body, false );

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$post_id_cache = [];
		$inserted      = 0;
		$updated       = 0;
		$now           = current_time( 'mysql' );

		foreach ( $rows as $row ) {
			$keys        = isset( $row['keys'] ) && is_array( $row['keys'] ) ? $row['keys'] : [];
			$metric_date = isset( $keys[0] ) ? trim( (string) $keys[0] ) : '';
			if ( ! $this->is_valid_date( $metric_date ) ) {
				continue;
			}

			$page_url   = '';
			$query_text = '';

			if ( 'page' === $dimension_type ) {
				$page_url = (string) ( $keys[1] ?? '' );
			} elseif ( 'query' === $dimension_type ) {
				$query_text = (string) ( $keys[1] ?? '' );
			} else {
				$page_url   = (string) ( $keys[1] ?? '' );
				$query_text = (string) ( $keys[2] ?? '' );
			}

			$post_id = 0;
			if ( '' !== $page_url ) {
				if ( ! array_key_exists( $page_url, $post_id_cache ) ) {
					$post_id_cache[ $page_url ] = (int) url_to_postid( $page_url );
				}
				$post_id = $post_id_cache[ $page_url ];
			}

			$decoded_url = '' !== $page_url ? self::utf8_substr( rawurldecode( $page_url ), 500 ) : '';
			$clean_query = '' !== $query_text ? self::utf8_substr( trim( $query_text ), 255 ) : '';
			$url_hash    = '' !== $decoded_url ? md5( Content_Indexer::normalize_path( $decoded_url ) ) : '';
			$query_hash  = '' !== $clean_query ? md5( Content_Indexer::normalize_persian_and_latin( $clean_query ) ) : '';

			$position_val = GSC_Client::SCOPE_GENERATIVE_AI === $search_scope
				? 0.0
				: round( (float) ( $row['position'] ?? 0.0 ), 3 );

			$was_update = $this->upsert_metric_row(
				[
					'metric_date'    => $metric_date,
					'dimension_type' => $dimension_type,
					'search_scope'   => $search_scope,
					'url_hash'       => $url_hash,
					'page_url'       => $decoded_url,
					'post_id'        => $post_id,
					'query_hash'     => $query_hash,
					'query_text'     => $clean_query,
					'clicks'         => max( 0, (int) ( $row['clicks'] ?? 0 ) ),
					'impressions'    => max( 0, (int) ( $row['impressions'] ?? 0 ) ),
					'ctr'            => round( (float) ( $row['ctr'] ?? 0.0 ), 6 ),
					'position'       => $position_val,
					'synced_at'      => $now,
				]
			);

			if ( $was_update ) {
				$updated++;
			} else {
				$inserted++;
			}
		}

		$fetched_count = count( $rows );
		$has_more      = $fetched_count >= $row_limit;

		return [
			'dimension_type' => $dimension_type,
			'search_scope'   => $search_scope,
			'start_date'     => $start_date,
			'end_date'       => $end_date,
			'start_row'      => $start_row,
			'rows_fetched'   => $fetched_count,
			'rows_inserted'  => $inserted,
			'rows_updated'   => $updated,
			'has_more'       => $has_more,
			'next_start_row' => $has_more ? ( $start_row + $fetched_count ) : null,
			'data_source'    => 'verified_gsc_api',
		];
	}

	/**
	 * خواندن داده‌های تجمیع‌شده مستقیم در SQL با GROUP BY (بدون سقف 5000 ردیف خام).
	 */
	public function query_metrics( array $filters = [] ): array {
		global $wpdb;

		$table          = $this->get_table_name();
		$dimension_type = isset( $filters['dimension_type'] ) && in_array( $filters['dimension_type'], self::ALLOWED_DIMENSIONS, true )
			? (string) $filters['dimension_type']
			: 'page_query';
		$search_scope   = isset( $filters['search_scope'] ) && is_string( $filters['search_scope'] )
			? GSC_Client::normalize_search_scope( $filters['search_scope'] )
			: GSC_Client::SCOPE_WEB;
		$start_date     = isset( $filters['start_date'] ) && is_string( $filters['start_date'] ) && $this->is_valid_date( $filters['start_date'] )
			? $filters['start_date']
			: gmdate( 'Y-m-d', strtotime( '-31 days' ) );
		$end_date       = isset( $filters['end_date'] ) && is_string( $filters['end_date'] ) && $this->is_valid_date( $filters['end_date'] )
			? $filters['end_date']
			: gmdate( 'Y-m-d', strtotime( '-3 days' ) );
		$post_id        = isset( $filters['post_id'] ) ? absint( $filters['post_id'] ) : 0;
		$limit          = max( 1, min( 500, (int) ( $filters['limit'] ?? 100 ) ) );

		$where  = [ 'dimension_type = %s', 'search_scope = %s', 'metric_date >= %s', 'metric_date <= %s' ];
		$params = [ $dimension_type, $search_scope, $start_date, $end_date ];

		if ( $post_id > 0 ) {
			$where[]  = 'post_id = %d';
			$params[] = $post_id;
		}

		if ( 'page' === $dimension_type ) {
			$select_cols = "page_url, MAX(post_id) AS post_id, '' AS query_text";
			$group_by    = 'page_url';
		} elseif ( 'query' === $dimension_type ) {
			$select_cols = "'' AS page_url, 0 AS post_id, query_text";
			$group_by    = 'query_text';
		} else {
			$select_cols = 'page_url, MAX(post_id) AS post_id, query_text';
			$group_by    = 'page_url, query_text';
		}

		$agg_cols = 'SUM(clicks) AS total_clicks, SUM(impressions) AS total_impressions, '
			. 'SUM(position * CASE WHEN impressions > 0 THEN impressions ELSE 1 END) AS pos_weight_sum, '
			. 'SUM(CASE WHEN impressions > 0 THEN impressions ELSE 1 END) AS pos_weight_base';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT {$select_cols}, {$agg_cols} FROM {$table} WHERE " . implode( ' AND ', $where )
				. " GROUP BY {$group_by} ORDER BY total_impressions DESC, total_clicks DESC LIMIT %d",
			array_merge( $params, [ $limit ] )
		);

		$rows = $wpdb->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		$rows = is_array( $rows ) ? $rows : [];

		$formatted = [];
		foreach ( $rows as $r ) {
			$u = (string) ( $r['page_url'] ?? '' );
			$q = (string) ( $r['query_text'] ?? '' );
			if ( ( 'page' === $dimension_type && '' === $u ) || ( 'query' === $dimension_type && '' === $q ) || ( 'page_query' === $dimension_type && '' === $u && '' === $q ) ) {
				continue;
			}

			$clk      = (int) ( $r['total_clicks'] ?? $r['clicks'] ?? 0 );
			$imp      = (int) ( $r['total_impressions'] ?? $r['impressions'] ?? 0 );
			$pos_sum  = (float) ( $r['pos_weight_sum'] ?? 0.0 );
			$pos_base = (int) ( $r['pos_weight_base'] ?? 0 );

			$ctr = $imp > 0 ? round( ( $clk / $imp ) * 100, 2 ) : 0.0;
			$pos = GSC_Client::SCOPE_GENERATIVE_AI === $search_scope
				? null
				: ( $pos_base > 0 ? round( $pos_sum / $pos_base, 1 ) : round( (float) ( $r['position'] ?? 0.0 ), 1 ) );

			$row_out = [
				'clicks'       => $clk,
				'impressions'  => $imp,
				'ctr_percent'  => $ctr,
				'position'     => $pos,
				'search_scope' => $search_scope,
			];
			if ( 'query' !== $dimension_type ) {
				$row_out['url']     = $u;
				$row_out['post_id'] = (int) ( $r['post_id'] ?? 0 ) ?: null;
			}
			if ( 'page' !== $dimension_type ) {
				$row_out['query'] = $q;
			}
			$formatted[] = $row_out;
		}

		return $formatted;
	}

	/**
	 * استخراج سری زمانی روزانه تجمیع‌شده (برای موتور کشف ناهنجاری SEO Anomaly Detection و روند AI Search).
	 *
	 * @return array<int, array{metric_date: string, clicks: int, impressions: int, ctr_percent: float, position: float|null, search_scope: string}>
	 */
	public function query_daily_totals(
		string $start_date,
		string $end_date,
		string $dimension_type = 'page',
		string $search_scope = GSC_Client::SCOPE_WEB,
		int $post_id = 0
	): array {
		global $wpdb;

		if ( ! $this->is_valid_date( $start_date ) || ! $this->is_valid_date( $end_date ) || $start_date > $end_date ) {
			return [];
		}

		$table          = $this->get_table_name();
		$dimension_type = in_array( $dimension_type, self::ALLOWED_DIMENSIONS, true ) ? $dimension_type : 'page';
		$search_scope   = GSC_Client::normalize_search_scope( $search_scope );

		$where  = [ 'dimension_type = %s', 'search_scope = %s', 'metric_date >= %s', 'metric_date <= %s' ];
		$params = [ $dimension_type, $search_scope, $start_date, $end_date ];
		if ( $post_id > 0 ) {
			$where[]  = 'post_id = %d';
			$params[] = $post_id;
		}

		$agg_cols = 'SUM(clicks) AS total_clicks, SUM(impressions) AS total_impressions, '
			. 'SUM(position * CASE WHEN impressions > 0 THEN impressions ELSE 1 END) AS pos_weight_sum, '
			. 'SUM(CASE WHEN impressions > 0 THEN impressions ELSE 1 END) AS pos_weight_base';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT metric_date, {$agg_cols} FROM {$table} WHERE " . implode( ' AND ', $where )
				. ' GROUP BY metric_date ORDER BY metric_date ASC LIMIT %d',
			array_merge( $params, [ 180 ] )
		);

		$rows = $wpdb->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		$rows = is_array( $rows ) ? $rows : [];

		$out = [];
		foreach ( $rows as $r ) {
			$d = (string) ( $r['metric_date'] ?? '' );
			if ( '' === $d ) {
				continue;
			}
			$clk      = (int) ( $r['total_clicks'] ?? $r['clicks'] ?? 0 );
			$imp      = (int) ( $r['total_impressions'] ?? $r['impressions'] ?? 0 );
			$pos_sum  = (float) ( $r['pos_weight_sum'] ?? 0.0 );
			$pos_base = (int) ( $r['pos_weight_base'] ?? 0 );
			$out[]    = [
				'metric_date'  => $d,
				'clicks'       => $clk,
				'impressions'  => $imp,
				'ctr_percent'  => $imp > 0 ? round( ( $clk / $imp ) * 100.0, 2 ) : 0.0,
				'position'     => GSC_Client::SCOPE_GENERATIVE_AI === $search_scope
					? null
					: ( $pos_base > 0 ? round( $pos_sum / $pos_base, 1 ) : 0.0 ),
				'search_scope' => $search_scope,
			];
		}

		return $out;
	}

	/**
	 * آمار جدول تاریخچه محلی GSC با یک کوئری تجمیعی سبک SQL (بدون واکشی ردیف‌ها به حافظه PHP).
	 */
	public function get_sync_status(): array {
		global $wpdb;

		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			"SELECT COUNT(*) AS total_rows, COUNT(DISTINCT NULLIF(url_hash, '')) AS distinct_pages, COUNT(DISTINCT NULLIF(query_hash, '')) AS distinct_queries, MIN(metric_date) AS earliest_date, MAX(metric_date) AS latest_date, MAX(synced_at) AS last_synced_at FROM {$table}",
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		$row = is_array( $row ) ? $row : [];

		return [
			'connection'       => self::get_connection_status(),
			'total_rows'       => (int) ( $row['total_rows'] ?? 0 ),
			'distinct_pages'   => (int) ( $row['distinct_pages'] ?? 0 ),
			'distinct_queries' => (int) ( $row['distinct_queries'] ?? 0 ),
			'earliest_date'    => (string) ( $row['earliest_date'] ?? '' ),
			'latest_date'      => (string) ( $row['latest_date'] ?? '' ),
			'last_synced_at'   => (string) ( $row['last_synced_at'] ?? '' ),
		];
	}

	public function prune_old_metrics( int $retention_days = 180 ): int {
		global $wpdb;

		$retention_days = max( 30, $retention_days );
		$cutoff         = gmdate( 'Y-m-d', time() - ( $retention_days * 86400 ) );
		$table          = $this->get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE metric_date < %s", $cutoff )
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	private function upsert_metric_row( array $data ): bool {
		global $wpdb;

		$scope = GSC_Client::normalize_search_scope( (string) ( $data['search_scope'] ?? GSC_Client::SCOPE_WEB ) );
		$data['search_scope'] = $scope;

		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE metric_date = %s AND dimension_type = %s AND search_scope = %s AND url_hash = %s AND query_hash = %s LIMIT 1",
				$data['metric_date'],
				$data['dimension_type'],
				$scope,
				$data['url_hash'],
				$data['query_hash']
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		if ( is_array( $existing ) && ! empty( $existing['id'] ) ) {
			$wpdb->update(
				$table,
				[
					'search_scope' => $scope,
					'page_url'     => $data['page_url'],
					'post_id'      => $data['post_id'],
					'query_text'   => $data['query_text'],
					'clicks'       => $data['clicks'],
					'impressions'  => $data['impressions'],
					'ctr'          => $data['ctr'],
					'position'     => $data['position'],
					'synced_at'    => $data['synced_at'],
				],
				[ 'id' => (int) $existing['id'] ]
			);
			return true;
		}

		$wpdb->insert( $table, $data );
		return false;
	}

	/**
	 * @return string|WP_Error
	 */
	public static function sanitize_gsc_property( string $raw ) {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return new WP_Error( 'mcp_missing_gsc_site_url', 'GSC property URL (https://... or sc-domain:...) is required.' );
		}

		if ( 0 === stripos( $trimmed, 'sc-domain:' ) ) {
			$domain = strtolower( trim( substr( $trimmed, 10 ) ) );
			if ( '' === $domain || ! preg_match( '/^[a-z0-9.\-]+\.[a-z]{2,}$/i', $domain ) ) {
				return new WP_Error( 'mcp_invalid_gsc_property', 'Invalid sc-domain: property format.' );
			}
			return 'sc-domain:' . $domain;
		}

		$clean  = esc_url_raw( $trimmed );
		$scheme = '' !== $clean ? strtolower( (string) wp_parse_url( $clean, PHP_URL_SCHEME ) ) : '';
		if ( '' === $clean || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new WP_Error( 'mcp_invalid_gsc_property', 'GSC property must be an http/https URL or sc-domain:example.com.' );
		}

		return function_exists( 'trailingslashit' ) ? trailingslashit( $clean ) : ( rtrim( $clean, '/\\' ) . '/' );
	}

	private static function mask_email( string $email ): string {
		$email = trim( $email );
		if ( '' === $email || false === strpos( $email, '@' ) ) {
			return '';
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		$prefix                 = substr( $local, 0, min( 4, strlen( $local ) ) );
		return $prefix . '***@' . $domain;
	}

	private function is_valid_date( string $date ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	private static function utf8_substr( string $str, int $max ): string {
		return Path_Normalizer::utf8_substr( $str, $max );
	}
}
