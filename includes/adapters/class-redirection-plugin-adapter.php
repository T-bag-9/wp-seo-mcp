<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Redirection_Plugin_Adapter implements Redirect_Adapter_Interface {

	public function get_provider_name(): string {
		return 'redirection';
	}

	public function supports_404_logs(): bool {
		global $wpdb;
		return $this->table_exists( $wpdb->prefix . 'redirection_404' );
	}

	public function get_404_logs( int $limit ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'redirection_404';
		if ( ! $this->table_exists( $table ) ) {
			return [];
		}

		$limit = max( 1, min( 50, $limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT url, COUNT(*) AS times_accessed, MAX(created) AS accessed FROM {$table} GROUP BY url ORDER BY times_accessed DESC LIMIT %d",
				$limit
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = [
				'uri'            => (string) ( $row['url'] ?? '' ),
				'times_accessed' => (int) ( $row['times_accessed'] ?? 1 ),
				'last_accessed'  => (string) ( $row['accessed'] ?? $row['created'] ?? '' ),
			];
		}

		return $out;
	}

	public function supports_redirects(): bool {
		global $wpdb;
		return $this->table_exists( $wpdb->prefix . 'redirection_items' );
	}

	public function get_active_redirects( int $limit = 200 ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'redirection_items';
		if ( ! $this->table_exists( $table ) ) {
			return [];
		}

		$limit = max( 1, min( 500, $limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, url, action_data, action_code, status FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d",
				'enabled',
				$limit
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$src = trim( (string) ( $row['url'] ?? '' ) );
			$out[] = [
				'id'          => (int) ( $row['id'] ?? 0 ),
				'patterns'    => '' !== $src ? [ $src ] : [],
				'url_to'      => trim( (string) ( $row['action_data'] ?? '' ) ),
				'header_code' => (int) ( $row['action_code'] ?? 301 ),
			];
		}

		return $out;
	}

	/**
	 * بررسی مستقیم در دیتابیس بدون محدودیت ۲۰۰ ردیف اخیر.
	 */
	public function redirect_exists( string $source_uri ): bool {
		$needle = trim( $source_uri, '/' );
		if ( '' === $needle ) {
			return false;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'redirection_items';
		if ( ! $this->table_exists( $table ) ) {
			return false;
		}

		$with_slash  = '/' . $needle;
		$trail_slash = $with_slash . '/';
		$match_url   = untrailingslashit( strtolower( $with_slash ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE status = %s AND (match_url = %s OR url = %s OR url = %s OR url = %s) LIMIT 1",
				'enabled',
				$match_url,
				$with_slash,
				$trail_slash,
				$needle
			)
		);

		return null !== $found && '' !== (string) $found;
	}

	public function insert_redirect( array $payload ) {
		global $wpdb;

		$table = $wpdb->prefix . 'redirection_items';
		if ( ! $this->table_exists( $table ) ) {
			return new WP_Error( 'mcp_redirection_table_missing', 'Redirection items table does not exist.' );
		}

		$source_uri  = '/' . ltrim( (string) ( $payload['source_uri'] ?? '' ), '/' );
		$target_url  = esc_url_raw( (string) ( $payload['target_url'] ?? '' ) );
		$header_code = (int) ( $payload['header_code'] ?? 301 );

		$inserted = $wpdb->insert(
			$table,
			[
				'url'         => $source_uri,
				'match_url'   => untrailingslashit( strtolower( $source_uri ) ),
				'match_type'  => 'url',
				'action_type' => 410 === $header_code ? 'error' : 'url',
				'action_code' => $header_code,
				'action_data' => $target_url,
				'status'      => 'enabled',
				'group_id'    => 1,
			],
			[ '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d' ]
		);

		if ( ! $inserted ) {
			return new WP_Error( 'mcp_redirect_insert_failed', 'Failed to insert redirect into Redirection table.' );
		}

		return (int) $wpdb->insert_id;
	}

	public function rollback_redirect( string $redirect_ref ): bool {
		$id = (int) $redirect_ref;
		if ( $id <= 0 ) {
			return false;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'redirection_items';
		if ( ! $this->table_exists( $table ) ) {
			return false;
		}

		$updated = $wpdb->update(
			$table,
			[ 'status' => 'disabled' ],
			[ 'id' => $id ],
			[ '%s' ],
			[ '%d' ]
		);

		return false !== $updated;
	}

	private function table_exists( string $table_name ): bool {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name;
	}
}
