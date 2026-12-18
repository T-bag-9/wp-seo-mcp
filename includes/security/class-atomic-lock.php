<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared owner-verified atomic lock backed strictly by MySQL {$wpdb->options}.
 *
 * Uses INSERT IGNORE + conditional stale-takeover UPDATE + owner-verified DELETE
 * and transactional SELECT ... FOR UPDATE fencing so stalled workers cannot
 * overwrite newer state or delete another worker's active lock.
 */
class Atomic_Lock {

	public const LOCK_TTL_SECONDS = 10;

	/**
	 * Execute a callback under a shared per-post atomic lock (prevents lost updates across single, batch, staged, and rollback mutations).
	 *
	 * @return mixed
	 */
	public static function with_post_lock( int $post_id, callable $callback ) {
		if ( $post_id <= 0 ) {
			return $callback();
		}
		$lock_key   = 'wp_seo_mcp_post_mut_' . $post_id;
		$lock_token = self::acquire( $lock_key, self::LOCK_TTL_SECONDS, 1500 );
		if ( null === $lock_token ) {
			return new \WP_Error(
				'mcp_concurrent_mutation',
				'Another mutation is currently in progress for this post. Please retry shortly.'
			);
		}
		try {
			return $callback();
		} finally {
			self::release( $lock_key, $lock_token );
		}
	}

	/**
	 * Acquire an owner-identified atomic lock in {$wpdb->options}.
	 *
	 * @return string|null Exact lock value ("{expires_at}:{owner_token}") on success, or null on failure.
	 */
	public static function acquire( string $lock_key, int $ttl_sec = self::LOCK_TTL_SECONDS, int $max_wait_ms = 1500 ): ?string {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return null;
		}

		$owner_token = bin2hex( random_bytes( 8 ) );
		$deadline    = microtime( true ) + ( max( 0, $max_wait_ms ) / 1000.0 );

		do {
			$now        = time();
			$expires_at = $now + max( 1, $ttl_sec );
			$lock_value = $expires_at . ':' . $owner_token;

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$inserted = (int) $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$lock_key,
					$lock_value
				)
			);
			if ( 1 === $inserted ) {
				return $lock_value;
			}

			// Atomic stale-lock takeover: strictly compares parsed expiration timestamp before ':'.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$taken = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d",
					$lock_value,
					$lock_key,
					$now
				)
			);
			if ( 1 === $taken ) {
				return $lock_value;
			}

			if ( $max_wait_ms <= 0 || microtime( true ) >= $deadline ) {
				break;
			}
			usleep( 50000 );
		} while ( microtime( true ) < $deadline );

		return null;
	}

	/**
	 * Atomically release a lock ONLY if the stored option_value still matches the caller's exact lock_value.
	 */
	public static function release( string $lock_key, string $lock_value ): bool {
		if ( '' === $lock_key || '' === $lock_value ) {
			return false;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$lock_key,
				$lock_value
			)
		);

		return 1 === $deleted;
	}

	/**
	 * Verify that the caller still owns an unexpired lock in {$wpdb->options}.
	 */
	public static function assert_held( string $lock_key, string $lock_value ): bool {
		if ( '' === $lock_key || '' === $lock_value || ! str_contains( $lock_value, ':' ) ) {
			return false;
		}

		$expires_at = (int) explode( ':', $lock_value, 2 )[0];
		if ( $expires_at <= time() ) {
			return false;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$stored = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE",
				$lock_key
			)
		);

		return is_string( $stored ) && hash_equals( $lock_value, $stored );
	}

	/**
	 * Execute a write callback inside a database transaction fenced by owner-verified lock check.
	 */
	public static function commit_under_lock( string $lock_key, string $lock_value, callable $writer ): bool {
		global $wpdb;
		$has_db = isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options );

		if ( $has_db ) {
			$wpdb->query( 'START TRANSACTION' );
		}

		try {
			if ( ! self::assert_held( $lock_key, $lock_value ) ) {
				if ( $has_db ) {
					$wpdb->query( 'ROLLBACK' );
				}
				return false;
			}

			$writer();

			if ( $has_db ) {
				$wpdb->query( 'COMMIT' );
			}
			return true;
		} catch ( \Throwable $e ) {
			if ( $has_db ) {
				$wpdb->query( 'ROLLBACK' );
			}
			throw $e;
		}
	}

	public static function flush_option_cache( string $option_key ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option_key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	public static function flush_transient_cache( string $transient_key ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( '_transient_' . $transient_key, 'options' );
			wp_cache_delete( '_transient_timeout_' . $transient_key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
}
