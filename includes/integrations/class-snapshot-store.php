<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unified polymorphic snapshot store backed by {$wpdb->prefix}seo_mcp_snapshots.
 *
 * Replaces unbounded wp_options blobs (CWV history, regression baselines) and
 * provides shared time-series persistence for SEO & Performance Intelligence
 * with automatic retention pruning.
 */
class Snapshot_Store {

	public const TYPE_CWV_MOBILE          = 'cwv_mobile';
	public const TYPE_CWV_DESKTOP         = 'cwv_desktop';
	public const TYPE_REGRESSION_BASELINE = 'regression_baseline';
	public const TYPE_PERF_HEALTH         = 'perf_health';

	public const DEFAULT_RETENTION_DAYS = 90;
	public const DEFAULT_MAX_PER_TARGET = 30;

	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'seo_mcp_snapshots';
	}

	public function table_exists(): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$table = $this->get_table_name();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		return $found === $table;
	}

	/**
	 * Persist a snapshot payload into {$wpdb->prefix}seo_mcp_snapshots.
	 *
	 * @param array<string, mixed> $payload
	 */
	public function save(
		string $snapshot_type,
		string $target_key,
		array $payload,
		int $post_id = 0,
		?string $captured_at = null,
		bool $replace_target = false
	): int {
		global $wpdb;
		if ( ! $this->table_exists() ) {
			return 0;
		}

		$type = substr( sanitize_key( $snapshot_type ), 0, 32 );
		$key  = substr( trim( $target_key ), 0, 191 );
		if ( '' === $type || '' === $key ) {
			return 0;
		}

		$table   = $this->get_table_name();
		$ts      = $this->normalize_mysql_datetime( $captured_at );
		$encoded = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $replace_target ) {
			$wpdb->delete(
				$table,
				[
					'snapshot_type' => $type,
					'target_key'    => $key,
				],
				[ '%s', '%s' ]
			);
		}

		$wpdb->insert(
			$table,
			[
				'snapshot_type' => $type,
				'target_key'    => $key,
				'post_id'       => max( 0, $post_id ),
				'captured_at'   => $ts,
				'payload_json'  => $encoded,
			],
			[ '%s', '%s', '%d', '%s', '%s' ]
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update an existing snapshot row in place (used for same-day deduplication).
	 *
	 * @param array<string, mixed> $payload
	 */
	public function update_row( int $id, array $payload, ?string $captured_at = null ): bool {
		global $wpdb;
		if ( $id <= 0 || ! $this->table_exists() ) {
			return false;
		}

		$table   = $this->get_table_name();
		$encoded = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$data    = [ 'payload_json' => $encoded ];
		$formats = [ '%s' ];

		if ( null !== $captured_at ) {
			$data['captured_at'] = $this->normalize_mysql_datetime( $captured_at );
			$formats[]           = '%s';
		}

		$updated = $wpdb->update(
			$table,
			$data,
			[ 'id' => $id ],
			$formats,
			[ '%d' ]
		);

		return false !== $updated;
	}

	/**
	 * Fetch the latest snapshot row for (snapshot_type, target_key).
	 *
	 * @return array{id: int, snapshot_type: string, target_key: string, post_id: int, captured_at: string, payload: array<string, mixed>}|null
	 */
	public function get_latest( string $snapshot_type, string $target_key ): ?array {
		$rows = $this->get_history( $snapshot_type, $target_key, 1 );
		return ! empty( $rows ) ? $rows[ count( $rows ) - 1 ] : null;
	}

	/**
	 * Fetch up to $limit most recent snapshots for (snapshot_type, target_key) in chronological order (oldest -> newest).
	 *
	 * @return array<int, array{id: int, snapshot_type: string, target_key: string, post_id: int, captured_at: string, payload: array<string, mixed>}>
	 */
	public function get_history( string $snapshot_type, string $target_key, int $limit = self::DEFAULT_MAX_PER_TARGET ): array {
		global $wpdb;
		if ( ! $this->table_exists() ) {
			return [];
		}

		$type  = substr( sanitize_key( $snapshot_type ), 0, 32 );
		$key   = substr( trim( $target_key ), 0, 191 );
		$limit = max( 1, min( 200, $limit ) );
		if ( '' === $type || '' === $key ) {
			return [];
		}

		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, snapshot_type, target_key, post_id, captured_at, payload_json FROM {$table} WHERE snapshot_type = %s AND target_key = %s ORDER BY captured_at DESC, id DESC LIMIT %d",
				$type,
				$key,
				$limit
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return [];
		}

		$rows = array_reverse( $rows );
		$out  = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$decoded = json_decode( (string) ( $row['payload_json'] ?? '{}' ), true );
			$out[]   = [
				'id'            => (int) ( $row['id'] ?? 0 ),
				'snapshot_type' => (string) ( $row['snapshot_type'] ?? $type ),
				'target_key'    => (string) ( $row['target_key'] ?? $key ),
				'post_id'       => (int) ( $row['post_id'] ?? 0 ),
				'captured_at'   => (string) ( $row['captured_at'] ?? '' ),
				'payload'       => is_array( $decoded ) ? $decoded : [],
			];
		}

		return $out;
	}

	/**
	 * Count stored snapshots for a specific (snapshot_type, target_key).
	 */
	public function count_for_target( string $snapshot_type, string $target_key ): int {
		$all = $this->get_history( $snapshot_type, $target_key, 200 );
		return count( $all );
	}

	/**
	 * Trim oldest rows for a single (snapshot_type, target_key) exceeding $max_per_target.
	 */
	public function enforce_target_cap( string $snapshot_type, string $target_key, int $max_per_target = self::DEFAULT_MAX_PER_TARGET ): int {
		global $wpdb;
		if ( ! $this->table_exists() ) {
			return 0;
		}

		$max_keep = max( 1, min( 200, $max_per_target ) );
		$all      = $this->get_history( $snapshot_type, $target_key, 200 );
		$excess   = count( $all ) - $max_keep;
		if ( $excess <= 0 ) {
			return 0;
		}

		$table   = $this->get_table_name();
		$deleted = 0;
		foreach ( array_slice( $all, 0, $excess ) as $old_row ) {
			$rid = (int) ( $old_row['id'] ?? 0 );
			if ( $rid > 0 ) {
				$deleted += (int) $wpdb->delete( $table, [ 'id' => $rid ], [ '%d' ] );
			}
		}

		return $deleted;
	}

	/**
	 * Prune snapshots older than $retention_days and enforce per-target retention caps.
	 * Called by run_daily_retention().
	 */
	public function prune_old( int $retention_days = self::DEFAULT_RETENTION_DAYS, int $max_per_target = self::DEFAULT_MAX_PER_TARGET ): int {
		global $wpdb;
		$deleted = 0;

		if ( $this->table_exists() ) {
			$days   = max( 1, min( 365, $retention_days ) );
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * 86400 ) );
			$table  = $this->get_table_name();

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$deleted += (int) $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE captured_at < %s",
					$cutoff
				)
			);

			$max_keep = max( 1, min( 200, $max_per_target ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$all_rows = $wpdb->get_results(
				"SELECT id, snapshot_type, target_key, captured_at FROM {$table} ORDER BY captured_at DESC, id DESC LIMIT 2000",
				defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
			);
			if ( is_array( $all_rows ) && ! empty( $all_rows ) ) {
				$seen = [];
				foreach ( $all_rows as $r ) {
					$gk          = (string) ( $r['snapshot_type'] ?? '' ) . '|' . (string) ( $r['target_key'] ?? '' );
					$seen[ $gk ] = ( $seen[ $gk ] ?? 0 ) + 1;
					if ( $seen[ $gk ] > $max_keep ) {
						$rid = (int) ( $r['id'] ?? 0 );
						if ( $rid > 0 ) {
							$deleted += (int) $wpdb->delete( $table, [ 'id' => $rid ], [ '%d' ] );
						}
					}
				}
			}
		}

		$deleted += $this->prune_legacy_regression_options( $retention_days );

		return $deleted;
	}

	/**
	 * Idempotently migrate legacy wp_seo_mcp_cwv_history and wp_seo_mcp_regression_baseline_*
	 * options into {$wpdb->prefix}seo_mcp_snapshots.
	 *
	 * @return array{cwv_migrated: int, regression_migrated: int}
	 */
	public function migrate_legacy_options(): array {
		$cwv_migrated        = 0;
		$regression_migrated = 0;

		if ( ! $this->table_exists() ) {
			return [
				'cwv_migrated'        => 0,
				'regression_migrated' => 0,
			];
		}

		$legacy_cwv = get_option( 'wp_seo_mcp_cwv_history', null );
		if ( is_array( $legacy_cwv ) && ! empty( $legacy_cwv ) ) {
			foreach ( $legacy_cwv as $key => $list ) {
				if ( ! is_array( $list ) ) {
					continue;
				}
				foreach ( $list as $snap ) {
					if ( ! is_array( $snap ) ) {
						continue;
					}
					$strategy = 'desktop' === ( $snap['strategy'] ?? '' ) ? 'desktop' : 'mobile';
					$type     = 'desktop' === $strategy ? self::TYPE_CWV_DESKTOP : self::TYPE_CWV_MOBILE;
					$pid      = (int) ( $snap['post_id'] ?? 0 );
					$ts       = isset( $snap['recorded_at'] ) && is_string( $snap['recorded_at'] ) ? $snap['recorded_at'] : null;
					$id       = $this->save( $type, (string) $key, $snap, $pid, $ts, false );
					if ( $id > 0 ) {
						$cwv_migrated++;
					}
				}
			}
			delete_option( 'wp_seo_mcp_cwv_history' );
		}

		foreach ( $this->find_legacy_regression_option_names() as $opt_name ) {
			$snap_id  = substr( $opt_name, strlen( 'wp_seo_mcp_regression_baseline_' ) );
			$baseline = get_option( $opt_name, null );
			if ( is_array( $baseline ) && isset( $baseline['posts'] ) ) {
				$ts = isset( $baseline['captured_at'] ) && is_string( $baseline['captured_at'] ) ? $baseline['captured_at'] : null;
				$id = $this->save( self::TYPE_REGRESSION_BASELINE, sanitize_key( $snap_id ) ?: 'latest', $baseline, 0, $ts, true );
				if ( $id > 0 ) {
					$regression_migrated++;
				}
			}
			delete_option( $opt_name );
		}

		return [
			'cwv_migrated'        => $cwv_migrated,
			'regression_migrated' => $regression_migrated,
		];
	}

	private function prune_legacy_regression_options( int $retention_days ): int {
		$cutoff_ts = time() - ( max( 1, min( 365, $retention_days ) ) * 86400 );
		$deleted   = 0;

		foreach ( $this->find_legacy_regression_option_names() as $opt_name ) {
			$val = get_option( $opt_name, null );
			$ts  = ( is_array( $val ) && ! empty( $val['captured_at'] ) ) ? strtotime( (string) $val['captured_at'] ) : false;
			if ( false === $ts || $ts < $cutoff_ts ) {
				delete_option( $opt_name );
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * @return string[]
	 */
	private function find_legacy_regression_option_names(): array {
		$prefix = 'wp_seo_mcp_regression_baseline_';
		if ( defined( 'WP_SEO_MCP_TEST_MODE' ) && WP_SEO_MCP_TEST_MODE && isset( $GLOBALS['wp_test_options'] ) && is_array( $GLOBALS['wp_test_options'] ) ) {
			$names = [];
			foreach ( array_keys( $GLOBALS['wp_test_options'] ) as $k ) {
				if ( str_starts_with( (string) $k, $prefix ) ) {
					$names[] = (string) $k;
				}
			}
			return $names;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cols = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 200",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		return is_array( $cols ) ? array_map( 'strval', $cols ) : [];
	}

	private function normalize_mysql_datetime( ?string $raw ): string {
		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$ts = strtotime( trim( $raw ) );
			if ( false !== $ts ) {
				return gmdate( 'Y-m-d H:i:s', $ts );
			}
		}
		return gmdate( 'Y-m-d H:i:s' );
	}
}
