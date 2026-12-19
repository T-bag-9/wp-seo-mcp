<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Performance;

use WP_SEO_MCP\MCP\Finding_Formatter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only, shared-hosting-safe auditor for PHP/OPcache/Object-Cache environment,
 * wp_options autoload bloat, database bloat counters, table sizes, WP-Cron, and Action Scheduler.
 */
class Perf_Server_Auditor {

	public const AUTOLOAD_WARNING_BYTES  = 512000;  // 500 KB
	public const AUTOLOAD_CRITICAL_BYTES = 1048576; // 1 MB

	/**
	 * Audit PHP runtime, memory limits, extensions, OPcache, and persistent object cache.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_environment(): array {
		$findings     = [];
		$memory_limit = (string) ini_get( 'memory_limit' );
		$mem_bytes    = $this->parse_size_to_bytes( $memory_limit );
		$peak_bytes   = (int) memory_get_peak_usage( true );
		$max_exec     = (int) ini_get( 'max_execution_time' );

		$ext_list   = [ 'opcache', 'curl', 'dom', 'gd', 'imagick', 'sodium', 'openssl', 'intl', 'zip' ];
		$extensions = [];
		foreach ( $ext_list as $ext ) {
			$loaded = extension_loaded( $ext );
			if ( 'opcache' === $ext && ! $loaded ) {
				$loaded = extension_loaded( 'Zend OPcache' );
			}
			$extensions[ $ext ] = $loaded;
		}

		$opcache = $this->inspect_opcache( $extensions['opcache'] );

		$ext_obj_cache     = function_exists( 'wp_using_ext_object_cache' ) && (bool) wp_using_ext_object_cache();
		$dropin_exists     = defined( 'WP_CONTENT_DIR' ) && file_exists( WP_CONTENT_DIR . '/object-cache.php' );
		$redis_detected    = defined( 'WP_REDIS_VERSION' ) || class_exists( 'Redis', false );
		$memcached_detected = class_exists( 'Memcached', false );
		$backend           = 'none';
		if ( $ext_obj_cache || $dropin_exists ) {
			if ( $redis_detected ) {
				$backend = 'redis';
			} elseif ( $memcached_detected ) {
				$backend = 'memcached';
			} else {
				$backend = 'external_dropin';
			}
		}

		if ( $mem_bytes > 0 && $mem_bytes < 134217728 ) { // < 128 MB
			$findings[] = Finding_Formatter::make(
				'perf-env-low-memory',
				'low_php_memory_limit',
				'high',
				0.95,
				[],
				[
					'memory_limit'       => $memory_limit,
					'memory_limit_bytes' => $mem_bytes,
					'recommended_min'    => '256M',
				],
				[
					'summary' => 'Increase PHP memory_limit to at least 256M for WordPress + WooCommerce/Elementor workloads.',
				],
				false
			);
		}

		if ( ! $opcache['enabled'] && ! $opcache['restricted'] ) {
			$findings[] = Finding_Formatter::make(
				'perf-env-opcache-disabled',
				'opcache_disabled',
				'medium',
				0.9,
				[],
				[ 'opcache' => $opcache ],
				[
					'summary' => 'Enable PHP OPcache in hosting PHP settings to eliminate repeated PHP bytecode compilation.',
				],
				false
			);
		} elseif ( $opcache['enabled'] && null !== $opcache['hit_rate_pct'] && $opcache['hit_rate_pct'] < 90.0 ) {
			$findings[] = Finding_Formatter::make(
				'perf-env-opcache-hit-rate',
				'opcache_low_hit_rate',
				'low',
				0.8,
				[],
				[ 'opcache' => $opcache ],
				[
					'summary' => 'OPcache hit rate is below 90%; consider increasing opcache.memory_consumption or opcache.max_accelerated_files.',
				],
				false
			);
		}

		if ( ! $ext_obj_cache ) {
			$findings[] = Finding_Formatter::make(
				'perf-env-no-object-cache',
				'no_persistent_object_cache',
				'medium',
				0.9,
				[],
				[
					'wp_using_ext_object_cache' => $ext_obj_cache,
					'object_cache_dropin'       => $dropin_exists,
					'redis_available'           => $redis_detected,
					'memcached_available'       => $memcached_detected,
				],
				[
					'summary' => 'Enable a persistent object cache (Redis or Memcached) to reduce repetitive wp_options and query load.',
				],
				false
			);
		}

		return [
			'php'          => [
				'version'            => PHP_VERSION,
				'sapi'               => PHP_SAPI,
				'memory_limit'       => $memory_limit,
				'memory_limit_bytes' => $mem_bytes,
				'peak_usage_bytes'   => $peak_bytes,
				'peak_usage_mb'      => round( $peak_bytes / 1048576, 2 ),
				'wp_memory_limit'    => defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '',
				'wp_max_memory'      => defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : '',
				'max_execution_time' => $max_exec,
			],
			'extensions'   => $extensions,
			'opcache'      => $opcache,
			'object_cache' => [
				'active'              => $ext_obj_cache,
				'dropin_present'      => $dropin_exists,
				'backend'             => $backend,
				'redis_detected'      => $redis_detected,
				'memcached_detected'  => $memcached_detected,
			],
			'findings'     => $findings,
		];
	}

	/**
	 * Audit wp_options autoloaded payload, database bloat counters, and largest tables.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_database_health( int $top_limit = 20 ): array {
		global $wpdb;

		$top_limit = max( 1, min( 30, $top_limit ) );
		$findings  = [];

		// 1. Autoloaded wp_options summary & top N offenders.
		$autoload_summary_row = $wpdb->get_row(
			"SELECT COUNT(*) AS total_count, COALESCE(SUM(LENGTH(option_value)), 0) AS total_bytes FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on')",
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		$autoload_count = (int) ( $autoload_summary_row['total_count'] ?? 0 );
		$autoload_bytes = (int) ( $autoload_summary_row['total_bytes'] ?? 0 );
		$autoload_kb    = round( $autoload_bytes / 1024, 2 );

		$autoload_status = 'ok';
		if ( $autoload_bytes > self::AUTOLOAD_CRITICAL_BYTES ) {
			$autoload_status = 'critical';
		} elseif ( $autoload_bytes >= self::AUTOLOAD_WARNING_BYTES ) {
			$autoload_status = 'warning';
		}

		$top_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, LENGTH(option_value) AS size_bytes, autoload FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on') ORDER BY size_bytes DESC LIMIT %d",
				$top_limit
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		$top_autoloaded = [];
		foreach ( is_array( $top_rows ) ? $top_rows : [] as $row ) {
			$opt_name = (string) ( $row['option_name'] ?? '' );
			$bytes    = (int) ( $row['size_bytes'] ?? 0 );
			$top_autoloaded[] = [
				'option_name' => $opt_name,
				'size_bytes'  => $bytes,
				'size_kb'     => round( $bytes / 1024, 2 ),
				'autoload'    => (string) ( $row['autoload'] ?? 'yes' ),
				'owner'       => self::attribute_option_owner( $opt_name ),
			];
		}

		if ( 'critical' === $autoload_status || 'warning' === $autoload_status ) {
			$findings[] = Finding_Formatter::make(
				'perf-db-autoload-' . $autoload_status,
				'critical' === $autoload_status ? 'autoload_options_critical' : 'autoload_options_warning',
				'critical' === $autoload_status ? 'critical' : 'high',
				0.95,
				[],
				[
					'autoload_bytes' => $autoload_bytes,
					'autoload_kb'    => $autoload_kb,
					'autoload_count' => $autoload_count,
					'top_offenders'  => array_slice( $top_autoloaded, 0, 5 ),
				],
				[
					'summary' => sprintf(
						'Autoloaded wp_options total %.1f KB (%s). Review top attributed options and disable autoload on stale/large plugin data.',
						$autoload_kb,
						$autoload_status
					),
				],
				true
			);
		}

		// 2. Bounded database bloat counters.
		$now               = time();
		$timeout_like      = $wpdb->esc_like( '_transient_timeout_' ) . '%';
		$expired_transients = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) > 0 AND CAST(option_value AS UNSIGNED) < %d",
				$timeout_like,
				$now
			)
		);
		$revisions_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
		$trashed_count   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'" );
		$orphaned_meta   = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL"
		);

		if ( $expired_transients > 500 ) {
			$findings[] = Finding_Formatter::make(
				'perf-db-expired-transients',
				'expired_transients_bloat',
				'medium',
				0.9,
				[],
				[ 'expired_transients' => $expired_transients ],
				[ 'summary' => 'Clean up expired transients from wp_options to shrink table size and index scans.' ],
				true
			);
		}
		if ( $revisions_count > 1000 ) {
			$findings[] = Finding_Formatter::make(
				'perf-db-revisions',
				'post_revisions_bloat',
				'low',
				0.85,
				[],
				[ 'post_revisions' => $revisions_count ],
				[ 'summary' => 'Limit WP_POST_REVISIONS in wp-config.php and prune old revisions.' ],
				true
			);
		}
		if ( $orphaned_meta > 1000 ) {
			$findings[] = Finding_Formatter::make(
				'perf-db-orphaned-postmeta',
				'orphaned_postmeta_bloat',
				'medium',
				0.9,
				[],
				[ 'orphaned_postmeta' => $orphaned_meta ],
				[ 'summary' => 'Prune orphaned postmeta rows whose parent posts no longer exist.' ],
				true
			);
		}

		// 3. Top 15 largest tables via information_schema (graceful fallback if restricted).
		$tables_available = false;
		$largest_tables   = [];
		$has_last_err     = property_exists( $wpdb, 'last_error' );
		$prev_error       = $has_last_err ? (string) $wpdb->last_error : '';
		if ( $has_last_err ) {
			$wpdb->last_error = '';
		}
		$table_rows       = $wpdb->get_results(
			'SELECT table_name, data_length, index_length, (data_length + index_length) AS total_bytes, table_rows FROM information_schema.TABLES WHERE table_schema = DATABASE() ORDER BY total_bytes DESC LIMIT 15',
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		$query_err = $has_last_err ? (string) $wpdb->last_error : '';
		if ( is_array( $table_rows ) && ! empty( $table_rows ) && '' === $query_err ) {
			$tables_available = true;
			foreach ( $table_rows as $trow ) {
				$tbytes = (int) ( $trow['total_bytes'] ?? 0 );
				$largest_tables[] = [
					'table_name'  => (string) ( $trow['table_name'] ?? '' ),
					'total_bytes' => $tbytes,
					'total_mb'    => round( $tbytes / 1048576, 2 ),
					'data_bytes'  => (int) ( $trow['data_length'] ?? 0 ),
					'index_bytes' => (int) ( $trow['index_length'] ?? 0 ),
					'rows_est'    => (int) ( $trow['table_rows'] ?? 0 ),
				];
			}
		}
		if ( $has_last_err ) {
			$wpdb->last_error = $prev_error;
		}

		return [
			'autoload' => [
				'status'         => $autoload_status,
				'total_count'    => $autoload_count,
				'total_bytes'    => $autoload_bytes,
				'total_kb'       => $autoload_kb,
				'warning_bytes'  => self::AUTOLOAD_WARNING_BYTES,
				'critical_bytes' => self::AUTOLOAD_CRITICAL_BYTES,
				'top_options'    => $top_autoloaded,
			],
			'bloat_counters' => [
				'expired_transients' => $expired_transients,
				'post_revisions'     => $revisions_count,
				'trashed_posts'      => $trashed_count,
				'orphaned_postmeta'  => $orphaned_meta,
			],
			'tables' => [
				'available' => $tables_available,
				'top_15'    => $largest_tables,
			],
			'findings' => $findings,
		];
	}

	/**
	 * Audit WP-Cron schedule/lock health and Action Scheduler queues (when installed).
	 *
	 * @return array<string, mixed>
	 */
	public function audit_cron_and_queues(): array {
		global $wpdb;

		$findings         = [];
		$now              = time();
		$disable_wp_cron  = defined( 'DISABLE_WP_CRON' ) && (bool) DISABLE_WP_CRON;
		$doing_cron_raw   = get_transient( 'doing_cron' );
		$doing_cron_age   = null;
		if ( is_numeric( $doing_cron_raw ) && (float) $doing_cron_raw > 0 ) {
			$doing_cron_age = max( 0, $now - (int) $doing_cron_raw );
		}

		$cron_array = function_exists( '_get_cron_array' ) ? _get_cron_array() : get_option( 'cron', [] );
		$total_events   = 0;
		$overdue_events = 0;
		if ( is_array( $cron_array ) ) {
			foreach ( $cron_array as $timestamp => $hooks ) {
				if ( ! is_numeric( $timestamp ) || ! is_array( $hooks ) ) {
					continue;
				}
				$ts = (int) $timestamp;
				foreach ( $hooks as $hook_events ) {
					if ( is_array( $hook_events ) ) {
						$count = count( $hook_events );
						$total_events += $count;
						if ( $ts < ( $now - 300 ) ) {
							$overdue_events += $count;
						}
					}
				}
			}
		}

		if ( null !== $doing_cron_age && $doing_cron_age > 300 ) {
			$findings[] = Finding_Formatter::make(
				'perf-cron-lock-stuck',
				'wp_cron_lock_stuck',
				'high',
				0.9,
				[],
				[ 'doing_cron_age_sec' => $doing_cron_age ],
				[ 'summary' => 'The doing_cron transient lock appears stuck (>5 minutes). Investigate stalled WP-Cron execution or switch to system cron.' ],
				false
			);
		}

		if ( $overdue_events > 0 ) {
			$findings[] = Finding_Formatter::make(
				'perf-cron-overdue',
				'wp_cron_overdue_events',
				$overdue_events > 10 ? 'high' : 'medium',
				0.9,
				[],
				[
					'overdue_events'  => $overdue_events,
					'total_events'    => $total_events,
					'disable_wp_cron' => $disable_wp_cron,
				],
				[ 'summary' => 'Overdue WP-Cron events detected (>5 minutes late). Ensure real system cron or reliable WP-Cron runner is active.' ],
				false
			);
		}

		// Action Scheduler inspection (only when table exists).
		$as_table    = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table  = $wpdb->prefix . 'actionscheduler_logs';
		$as_present  = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $as_table ) ) ) === $as_table;
		$as_summary  = [
			'installed'        => $as_present,
			'pending'          => 0,
			'failed'           => 0,
			'in_progress'      => 0,
			'stuck_in_progress' => 0,
			'logs_count'       => 0,
		];

		if ( $as_present ) {
			$status_rows = $wpdb->get_results(
				"SELECT status, COUNT(*) AS cnt FROM {$as_table} GROUP BY status",
				defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
			);
			foreach ( is_array( $status_rows ) ? $status_rows : [] as $srow ) {
				$st  = (string) ( $srow['status'] ?? '' );
				$cnt = (int) ( $srow['cnt'] ?? 0 );
				if ( 'pending' === $st ) {
					$as_summary['pending'] = $cnt;
				} elseif ( 'failed' === $st ) {
					$as_summary['failed'] = $cnt;
				} elseif ( 'in-progress' === $st ) {
					$as_summary['in_progress'] = $cnt;
				}
			}

			$stuck_cutoff = gmdate( 'Y-m-d H:i:s', $now - 3600 );
			$as_summary['stuck_in_progress'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$as_table} WHERE status = 'in-progress' AND last_attempt_gmt < %s",
					$stuck_cutoff
				)
			);

			$logs_present = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $logs_table ) ) ) === $logs_table;
			if ( $logs_present ) {
				$as_summary['logs_count'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$logs_table}" );
			}

			if ( $as_summary['failed'] > 20 ) {
				$findings[] = Finding_Formatter::make(
					'perf-as-failed',
					'action_scheduler_failed_jobs',
					'high',
					0.9,
					[],
					[ 'failed_count' => $as_summary['failed'] ],
					[ 'summary' => 'High number of failed Action Scheduler jobs detected. Inspect WooCommerce -> Status -> Scheduled Actions.' ],
					false
				);
			}
			if ( $as_summary['pending'] > 1000 ) {
				$findings[] = Finding_Formatter::make(
					'perf-as-backlog',
					'action_scheduler_backlog',
					'high',
					0.9,
					[],
					[ 'pending_count' => $as_summary['pending'] ],
					[ 'summary' => 'Large Action Scheduler pending backlog (>1000). Consider WP-CLI queue runner or increasing batch concurrency.' ],
					false
				);
			}
			if ( $as_summary['stuck_in_progress'] > 0 ) {
				$findings[] = Finding_Formatter::make(
					'perf-as-stuck',
					'action_scheduler_stuck_jobs',
					'high',
					0.95,
					[],
					[ 'stuck_in_progress' => $as_summary['stuck_in_progress'] ],
					[ 'summary' => 'Action Scheduler jobs stuck in-progress for >1 hour (likely PHP timeout or OOM).' ],
					false
				);
			}
			if ( $as_summary['logs_count'] > 100000 ) {
				$findings[] = Finding_Formatter::make(
					'perf-as-logs-bloat',
					'action_scheduler_logs_bloat',
					'medium',
					0.9,
					[],
					[ 'logs_count' => $as_summary['logs_count'] ],
					[ 'summary' => 'Action Scheduler logs table exceeds 100,000 rows; prune old completed action logs.' ],
					false
				);
			}
		}

		return [
			'wp_cron' => [
				'disable_wp_cron'    => $disable_wp_cron,
				'doing_cron_age_sec' => $doing_cron_age,
				'total_events'       => $total_events,
				'overdue_events'     => $overdue_events,
			],
			'action_scheduler' => $as_summary,
			'findings'         => $findings,
		];
	}

	/**
	 * Heuristic owner attribution for wp_options autoloaded keys.
	 */
	public static function attribute_option_owner( string $option_name ): string {
		$lower = strtolower( $option_name );
		$prefixes = [
			'_transient_'         => 'transients',
			'_site_transient_'    => 'transients',
			'woocommerce_'        => 'woocommerce',
			'wc_'                 => 'woocommerce',
			'elementor_'          => 'elementor',
			'rank_math_'          => 'rank_math',
			'rank-math-'          => 'rank_math',
			'wpseo'               => 'yoast_seo',
			'yoast_'              => 'yoast_seo',
			'litespeed.'          => 'litespeed_cache',
			'wp_rocket_'          => 'wp_rocket',
			'flying_press_'       => 'flyingpress',
			'woodmart_'           => 'woodmart',
			'wp_seo_mcp_'         => 'wp_seo_mcp',
			'actionscheduler_'    => 'action_scheduler',
		];
		foreach ( $prefixes as $prefix => $owner ) {
			if ( str_starts_with( $lower, $prefix ) ) {
				return $owner;
			}
		}
		if ( in_array( $lower, [ 'cron', 'rewrite_rules', 'wp_user_roles', 'active_plugins', 'sidebars_widgets' ], true ) ) {
			return 'wordpress_core';
		}
		return 'other';
	}

	/**
	 * @return array<string, mixed>
	 */
	private function inspect_opcache( bool $ext_loaded ): array {
		$result = [
			'enabled'           => false,
			'restricted'        => false,
			'hit_rate_pct'      => null,
			'used_memory_mb'    => null,
			'free_memory_mb'    => null,
			'wasted_percentage' => null,
		];

		if ( ! function_exists( 'opcache_get_status' ) ) {
			return $result;
		}

		try {
			$status = @opcache_get_status( false );
		} catch ( \Throwable $e ) {
			$result['restricted'] = true;
			return $result;
		}

		if ( ! is_array( $status ) ) {
			if ( $ext_loaded || '' !== (string) ini_get( 'opcache.restrict_api' ) ) {
				$result['restricted'] = true;
			}
			return $result;
		}

		$result['enabled'] = ! empty( $status['opcache_enabled'] );
		if ( isset( $status['opcache_statistics']['opcache_hit_rate'] ) ) {
			$result['hit_rate_pct'] = round( (float) $status['opcache_statistics']['opcache_hit_rate'], 2 );
		}
		if ( isset( $status['memory_usage']['used_memory'] ) ) {
			$result['used_memory_mb'] = round( (float) $status['memory_usage']['used_memory'] / 1048576, 2 );
		}
		if ( isset( $status['memory_usage']['free_memory'] ) ) {
			$result['free_memory_mb'] = round( (float) $status['memory_usage']['free_memory'] / 1048576, 2 );
		}
		if ( isset( $status['memory_usage']['current_wasted_percentage'] ) ) {
			$result['wasted_percentage'] = round( (float) $status['memory_usage']['current_wasted_percentage'], 2 );
		}

		return $result;
	}

	private function parse_size_to_bytes( string $val ): int {
		$val = trim( $val );
		if ( '' === $val || '-1' === $val ) {
			return -1;
		}
		$last = strtolower( substr( $val, -1 ) );
		$num  = (int) $val;
		switch ( $last ) {
			case 'g':
				return $num * 1073741824;
			case 'm':
				return $num * 1048576;
			case 'k':
				return $num * 1024;
			default:
				return $num;
		}
	}
}
