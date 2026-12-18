<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Query;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opt-in Zero-Result Internal Search Telemetry.
 * Zero frontend hooks when enable_zero_result_search_telemetry is false.
 */
class Zero_Result_Search_Telemetry {

	public const OPTION_KEY         = 'wp_seo_mcp_zero_result_searches';
	public const MAX_STORED_QUERIES = 500;
	public const RETENTION_DAYS     = 90;
	public const RATE_LIMIT_PER_MIN = 30;
	private const RATE_TRANSIENT    = 'wp_seo_mcp_zrs_rl';

	public function register(): void {
		$settings = function_exists( '\\WP_SEO_MCP\\get_settings' ) ? \WP_SEO_MCP\get_settings() : [];
		if ( empty( $settings['enable_zero_result_search_telemetry'] ) ) {
			return;
		}

		if ( function_exists( 'add_action' ) ) {
			add_action( 'template_redirect', [ $this, 'maybe_record_current_search' ], 20 );
		}
	}

	public function maybe_record_current_search(): void {
		if ( ! function_exists( 'is_search' ) || ! is_search() ) {
			return;
		}
		global $wp_query;
		if ( ! is_object( $wp_query ) || 0 !== (int) ( $wp_query->found_posts ?? -1 ) ) {
			return;
		}

		$raw_query = function_exists( 'get_search_query' ) ? (string) get_search_query( false ) : '';
		$post_type = isset( $_GET['post_type'] ) && is_string( $_GET['post_type'] ) ? sanitize_key( $_GET['post_type'] ) : 'any';
		$ua        = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';

		$this->record_query( $raw_query, $post_type, $ua );
	}

	public function record_query( string $raw_query, string $post_type = 'any', string $user_agent = '', ?string $date = null ): bool {
		if ( '' !== $user_agent && preg_match( '/(?:bot|crawl|spider|slurp|bingpreview|headless|python-requests|curl|wget|scrapy)/i', $user_agent ) ) {
			return false;
		}

		$clean = trim( strtolower( Path_Normalizer::normalize_persian_and_latin( $raw_query ) ) );
		$clean = (string) preg_replace( '/\s+/u', ' ', $clean );
		$len   = strlen( $clean );
		if ( $len < 2 || $len > 120 ) {
			return false;
		}

		// Filter PII-like patterns (emails or 7+ consecutive digits).
		if ( false !== strpos( $clean, '@' ) || preg_match( '/\d{7,}/', $clean ) ) {
			return false;
		}

		// Lightweight transient rate limit to prevent DB write amplification.
		if ( function_exists( 'get_transient' ) && function_exists( 'set_transient' ) ) {
			$rl = (int) get_transient( self::RATE_TRANSIENT );
			if ( $rl >= self::RATE_LIMIT_PER_MIN ) {
				return false;
			}
			set_transient( self::RATE_TRANSIENT, $rl + 1, 60 );
		}

		$stored = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}

		$today = ( null !== $date && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) ? $date : gmdate( 'Y-m-d' );
		$pt    = '' !== $post_type ? sanitize_key( $post_type ) : 'any';

		if ( isset( $stored[ $clean ] ) && is_array( $stored[ $clean ] ) ) {
			$stored[ $clean ]['count']     = (int) ( $stored[ $clean ]['count'] ?? 0 ) + 1;
			$stored[ $clean ]['last_seen'] = $today;
			$stored[ $clean ]['post_type'] = $pt;
		} else {
			$stored[ $clean ] = [
				'query'     => $clean,
				'count'     => 1,
				'last_seen' => $today,
				'post_type' => $pt,
			];
		}

		if ( count( $stored ) > self::MAX_STORED_QUERIES ) {
			uasort(
				$stored,
				static function ( array $a, array $b ): int {
					$cmp = (int) ( $b['count'] ?? 0 ) <=> (int) ( $a['count'] ?? 0 );
					if ( 0 !== $cmp ) {
						return $cmp;
					}
					return strcmp( (string) ( $b['last_seen'] ?? '' ), (string) ( $a['last_seen'] ?? '' ) );
				}
			);
			$stored = array_slice( $stored, 0, self::MAX_STORED_QUERIES, true );
		}

		update_option( self::OPTION_KEY, $stored, false );
		return true;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public function get_report( array $args = [] ): array {
		$limit      = max( 1, min( 100, (int) ( $args['limit'] ?? 30 ) ) );
		$settings   = function_exists( '\\WP_SEO_MCP\\get_settings' ) ? \WP_SEO_MCP\get_settings() : [];
		$enabled    = ! empty( $settings['enable_zero_result_search_telemetry'] );
		$stored     = get_option( self::OPTION_KEY, [] );
		$woo_active = class_exists( 'WooCommerce', false ) || function_exists( 'wc_get_page_id' );

		if ( ! is_array( $stored ) ) {
			$stored = [];
		}

		$rows = array_values( $stored );
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$cmp = (int) ( $b['count'] ?? 0 ) <=> (int) ( $a['count'] ?? 0 );
				return 0 !== $cmp ? $cmp : strcmp( (string) ( $b['last_seen'] ?? '' ), (string) ( $a['last_seen'] ?? '' ) );
			}
		);
		$top_rows = array_slice( $rows, 0, $limit );
		$findings = [];

		foreach ( $top_rows as &$row ) {
			$q_text = (string) ( $row['query'] ?? '' );
			$cnt    = (int) ( $row['count'] ?? 0 );
			if ( $woo_active && '' !== $q_text ) {
				$row['catalog_match'] = $this->match_woo_catalog( $q_text );
			}
			if ( $cnt >= 5 ) {
				$findings[] = Finding_Formatter::make(
					'zrs-' . substr( md5( $q_text ), 0, 10 ),
					'high_demand_zero_result_search',
					$cnt >= 20 ? 'high' : 'medium',
					0.9,
					[],
					$row,
					[ 'summary' => sprintf( 'Internal search "%s" returned 0 results %d times. Create/restock content or add a search synonym/redirect.', $q_text, $cnt ) ],
					false
				);
			}
		}
		unset( $row );

		return [
			'enabled'       => $enabled,
			'total_tracked' => count( $rows ),
			'queries'       => $top_rows,
			'findings'      => $findings,
		];
	}

	public function prune_old( int $retention_days = self::RETENTION_DAYS ): int {
		$stored = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d', time() - ( max( 1, $retention_days ) * 86400 ) );
		$pruned = 0;
		foreach ( $stored as $key => $row ) {
			$last_seen = (string) ( $row['last_seen'] ?? '' );
			if ( '' !== $last_seen && $last_seen < $cutoff ) {
				unset( $stored[ $key ] );
				$pruned++;
			}
		}
		if ( $pruned > 0 ) {
			update_option( self::OPTION_KEY, $stored, false );
		}
		return $pruned;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function match_woo_catalog( string $query_text ): array {
		$match = [ 'matching_category' => null, 'out_of_stock_product' => null ];

		if ( function_exists( 'get_terms' ) ) {
			$cats = get_terms(
				[
					'taxonomy'   => 'product_cat',
					'hide_empty' => false,
					'search'     => $query_text,
					'number'     => 1,
				]
			);
			if ( is_array( $cats ) && ! empty( $cats ) && $cats[0] instanceof WP_Term ) {
				$match['matching_category'] = [
					'term_id' => $cats[0]->term_id,
					'name'    => $cats[0]->name,
				];
			}
		}

		if ( class_exists( '\\WP_Query' ) ) {
			$q = new WP_Query(
				[
					'post_type'      => [ 'product' ],
					'post_status'    => 'publish',
					's'              => $query_text,
					'posts_per_page' => 3,
					'no_found_rows'  => true,
				]
			);
			foreach ( $q->posts as $p ) {
				if ( 'outofstock' === (string) get_post_meta( (int) $p->ID, '_stock_status', true ) ) {
					$match['out_of_stock_product'] = [
						'product_id' => (int) $p->ID,
						'title'      => (string) $p->post_title,
					];
					break;
				}
			}
		}

		return $match;
	}
}
