<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RankMath_Redirect_Adapter implements Redirect_Adapter_Interface {

	public function get_provider_name(): string {
		return 'rankmath';
	}

	public function supports_404_logs(): bool {
		global $wpdb;
		return $this->table_exists( $wpdb->prefix . 'rank_math_404_logs' );
	}

	public function get_404_logs( int $limit ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'rank_math_404_logs';
		if ( ! $this->table_exists( $table ) ) {
			return [];
		}

		$limit = max( 1, min( 50, $limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT uri, times_accessed, accessed FROM {$table} ORDER BY times_accessed DESC LIMIT %d", $limit ),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = [
				'uri'            => (string) ( $row['uri'] ?? '' ),
				'times_accessed' => (int) ( $row['times_accessed'] ?? 0 ),
				'last_accessed'  => (string) ( $row['accessed'] ?? '' ),
			];
		}

		return $out;
	}

	public function supports_redirects(): bool {
		global $wpdb;
		return $this->table_exists( $wpdb->prefix . 'rank_math_redirections' );
	}

	public function get_active_redirects( int $limit = 200 ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( ! $this->table_exists( $table ) ) {
			return [];
		}

		$limit = max( 1, min( 500, $limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, sources, url_to, header_code, status FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d", 'active', $limit ),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = [
				'id'          => (int) ( $row['id'] ?? 0 ),
				'patterns'    => $this->extract_source_patterns( $row['sources'] ?? '' ),
				'url_to'      => trim( (string) ( $row['url_to'] ?? '' ) ),
				'header_code' => (int) ( $row['header_code'] ?? 301 ),
			];
		}

		return $out;
	}

	/**
	 * پیش‌فیلتر SQL روی ستون sources سپس تطابق دقیق روی آرایه unserializeشده (بدون سقف ۲۰۰ تایی).
	 */
	public function redirect_exists( string $source_uri ): bool {
		$needle = trim( $source_uri, '/' );
		if ( '' === $needle ) {
			return false;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( ! $this->table_exists( $table ) ) {
			return false;
		}

		$like = '%' . $wpdb->esc_like( $needle ) . '%';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sources FROM {$table} WHERE status = %s AND sources LIKE %s LIMIT %d",
				'active',
				$like,
				100
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			foreach ( $this->extract_source_patterns( $row['sources'] ?? '' ) as $pattern ) {
				if ( trim( $pattern, '/' ) === $needle ) {
					return true;
				}
			}
		}

		return false;
	}

	public function insert_redirect( array $payload ) {
		global $wpdb;

		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( ! $this->table_exists( $table ) ) {
			return new WP_Error( 'mcp_rm_table_missing', 'Rank Math Redirections table does not exist.' );
		}

		$source_uri  = '/' . ltrim( (string) ( $payload['source_uri'] ?? '' ), '/' );
		$target_url  = esc_url_raw( (string) ( $payload['target_url'] ?? '' ) );
		$header_code = (int) ( $payload['header_code'] ?? 301 );
		$now         = current_time( 'mysql' );

		$sources = maybe_serialize(
			[
				[
					'ignore'     => '',
					'pattern'    => ltrim( $source_uri, '/' ),
					'comparison' => 'exact',
				],
			]
		);

		$inserted = $wpdb->insert(
			$table,
			[
				'sources'     => $sources,
				'url_to'      => $target_url,
				'header_code' => $header_code,
				'hits'        => 0,
				'status'      => 'active',
				'created'     => $now,
				'updated'     => $now,
			],
			[ '%s', '%s', '%d', '%d', '%s', '%s', '%s' ]
		);

		if ( ! $inserted ) {
			return new WP_Error( 'mcp_redirect_insert_failed', 'Failed to insert redirect into Rank Math table.' );
		}

		$redirection_id = (int) $wpdb->insert_id;

		$cache_table = $wpdb->prefix . 'rank_math_redirections_cache';
		if ( $this->table_exists( $cache_table ) ) {
			$wpdb->delete( $cache_table, [ 'from_url' => ltrim( $source_uri, '/' ) ], [ '%s' ] );
		}

		return $redirection_id;
	}

	public function rollback_redirect( string $redirect_ref ): bool {
		$redirection_id = (int) $redirect_ref;
		if ( $redirection_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( ! $this->table_exists( $table ) ) {
			return false;
		}

		$updated = $wpdb->update(
			$table,
			[
				'status'  => 'trashed',
				'updated' => current_time( 'mysql' ),
			],
			[ 'id' => $redirection_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		$cache_table = $wpdb->prefix . 'rank_math_redirections_cache';
		if ( $this->table_exists( $cache_table ) ) {
			$wpdb->delete( $cache_table, [ 'redirection_id' => $redirection_id ], [ '%d' ] );
		}

		return false !== $updated;
	}

	private function table_exists( string $table_name ): bool {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name;
	}

	/**
	 * @param mixed $raw_sources
	 * @return string[]
	 */
	private function extract_source_patterns( $raw_sources ): array {
		$data = maybe_unserialize( $raw_sources );
		if ( ! is_array( $data ) ) {
			return [];
		}

		$patterns = [];
		foreach ( $data as $item ) {
			if ( is_array( $item ) && ! empty( $item['pattern'] ) ) {
				$patterns[] = (string) $item['pattern'];
			}
		}

		return $patterns;
	}
}
