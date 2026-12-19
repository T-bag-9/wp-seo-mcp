<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Mutations\WooCommerce_Mutation_Handler;
use WP_SEO_MCP\Tools\Tool_WooCommerce_SEO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Bulk_Job_Runner {

	public const MAX_ITEMS_PER_JOB = 50;
	public const LOCK_TTL_SECONDS  = 120;

	public const JOB_BULK_META           = 'bulk_meta';
	public const JOB_BULK_MEDIA_ALT      = 'bulk_media_alt';
	public const JOB_BULK_ALT_SYNC       = 'bulk_alt_sync';
	public const JOB_BULK_REDIRECTS      = 'bulk_redirects';
	public const JOB_BULK_INTERNAL_LINKS = 'bulk_internal_links';
	public const JOB_BULK_WOO_PRODUCTS   = 'bulk_woo_products';
	public const JOB_BULK_DB_CLEANUP     = 'bulk_db_cleanup';
	public const JOB_BULK_BROKEN_LINKS   = 'bulk_broken_links';
	public const JOB_BULK_MEDIA_RESIZE   = 'bulk_media_resize';

	public const ALLOWED_JOB_TYPES = [
		self::JOB_BULK_META,
		self::JOB_BULK_MEDIA_ALT,
		self::JOB_BULK_ALT_SYNC,
		self::JOB_BULK_REDIRECTS,
		self::JOB_BULK_INTERNAL_LINKS,
		self::JOB_BULK_WOO_PRODUCTS,
		self::JOB_BULK_DB_CLEANUP,
		self::JOB_BULK_BROKEN_LINKS,
		self::JOB_BULK_MEDIA_RESIZE,
	];

	public const STATUS_QUEUED    = 'queued';
	public const STATUS_RUNNING   = 'running';
	public const STATUS_STEPPING  = 'stepping';
	public const STATUS_PAUSED    = 'paused';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_CANCELLED = 'cancelled';

	private const JOB_SCOPE_MAP = [
		self::JOB_BULK_META           => 'meta_write',
		self::JOB_BULK_MEDIA_ALT      => 'meta_write',
		self::JOB_BULK_ALT_SYNC       => 'meta_write',
		self::JOB_BULK_REDIRECTS      => 'technical_admin',
		self::JOB_BULK_INTERNAL_LINKS => 'content_write',
		self::JOB_BULK_WOO_PRODUCTS => 'content_write',
		self::JOB_BULK_DB_CLEANUP   => 'technical_admin',
		self::JOB_BULK_BROKEN_LINKS => 'read_only',
		self::JOB_BULK_MEDIA_RESIZE => 'technical_admin',
	];

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private Audit_Logger $logger;
	private ?Auth $auth;
	private Redirect_Adapter_Interface $redirect_adapter;
	private ?Content_Indexer $indexer;
	private ?Internal_Link_Engine $link_engine;

	/** @var array<int, int> */
	private array $dry_run_link_counts = [];

	/** @var array<string, string> */
	private array $dry_run_redirect_edges = [];

	/** @var array<string, string> */
	private array $batch_redirect_edges = [];

	/** @var array<string, int> */
	private array $dry_run_woo_skus = [];

	/** @var array<string, int> */
	private array $batch_woo_skus = [];

	public function __construct(
		Guard $guard,
		SEO_Adapter_Interface $adapter,
		Audit_Logger $logger,
		?Auth $auth = null,
		?Redirect_Adapter_Interface $redirect_adapter = null,
		?Content_Indexer $indexer = null,
		?Internal_Link_Engine $link_engine = null
	) {
		$this->guard            = $guard;
		$this->adapter          = $adapter;
		$this->logger           = $logger;
		$this->auth             = $auth;
		$this->redirect_adapter = $redirect_adapter ?? Null_Redirect_Adapter::detect_active_redirect_adapter();
		$this->indexer          = $indexer;
		$this->link_engine      = $link_engine;
	}

	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'seo_mcp_jobs';
	}

	public static function get_required_scope_for_job( string $job_type ): string {
		return self::JOB_SCOPE_MAP[ $job_type ] ?? 'technical_admin';
	}

	/**
	 * ایجاد یک Job گروهی جدید (با پشتیبانی از dry_run و idempotency_key).
	 *
	 * @return array|WP_Error
	 */
	public function create_job( string $job_type, array $items, bool $dry_run = false, string $idempotency_key = '' ) {
		$job_type = sanitize_key( $job_type );
		if ( ! in_array( $job_type, self::ALLOWED_JOB_TYPES, true ) ) {
			return new WP_Error(
				'mcp_invalid_job_type',
				sprintf( 'Unsupported job_type "%s". Allowed: %s.', $job_type, implode( ', ', self::ALLOWED_JOB_TYPES ) )
			);
		}

		if ( ! $dry_run ) {
			$scope_check = $this->guard->require_scope( self::get_required_scope_for_job( $job_type ) );
			if ( is_wp_error( $scope_check ) ) {
				return $scope_check;
			}

			if ( self::JOB_BULK_BROKEN_LINKS !== $job_type && ! $this->guard->is_write_allowed() ) {
				return new WP_Error(
					'mcp_read_only_mode',
					'Server is in read_only mode. Pass dry_run=true to simulate bulk operations without modifying data.'
				);
			}
		}

		$clean_items = array_values( array_filter( $items, 'is_array' ) );
		if ( empty( $clean_items ) ) {
			return new WP_Error( 'mcp_empty_bulk_items', 'items array must contain at least one item object.' );
		}

		if ( count( $clean_items ) > self::MAX_ITEMS_PER_JOB ) {
			return new WP_Error(
				'mcp_bulk_limit_exceeded',
				sprintf( 'Maximum %d items allowed per bulk job.', self::MAX_ITEMS_PER_JOB )
			);
		}

		$policy_eval = $this->guard->evaluate_policy( 'bulk_batch', 0, [ 'batch_size' => count( $clean_items ) ] );
		if ( ! $policy_eval['allowed'] ) {
			return new WP_Error(
				$policy_eval['rule_code'],
				$policy_eval['reason'],
				[ 'status' => 403 ]
			);
		}

		$clean_idem_key = substr( sanitize_text_field( trim( $idempotency_key ) ), 0, 64 );
		if ( ! $dry_run && '' !== $clean_idem_key ) {
			global $wpdb;
			$table    = $this->get_table_name();
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE idempotency_key = %s AND status != %s ORDER BY id DESC LIMIT 1",
					$clean_idem_key,
					self::STATUS_CANCELLED
				),
				ARRAY_A
			);
			if ( is_array( $existing ) && ! empty( $existing['batch_id'] ) ) {
				$summary                      = $this->format_job_summary( $existing, false );
				$summary['idempotent_replay'] = true;
				return $summary;
			}
		}

		$batch_id = 'batch_' . bin2hex( random_bytes( 8 ) );

		// حالت Dry Run: شبیه‌سازی سریع کل دسته بدون نوشتن در دیتابیس یا جدول seo_mcp_logs.
		if ( $dry_run ) {
			$this->dry_run_link_counts    = [];
			$this->dry_run_redirect_edges = [];
			$this->dry_run_woo_skus       = [];
			$results                      = [];
			$succeeded                    = 0;
			$failed                       = 0;
			$skipped                      = 0;

			foreach ( $clean_items as $idx => $item ) {
				$res       = $this->execute_single_item( $job_type, $item, $batch_id, true );
				$results[] = array_merge( [ 'index' => $idx ], $res );

				if ( 'error' === $res['outcome'] ) {
					$failed++;
				} elseif ( 'skipped' === $res['outcome'] ) {
					$skipped++;
				} else {
					$succeeded++;
				}
			}

			return [
				'batch_id'        => $batch_id,
				'job_type'        => $job_type,
				'dry_run'         => true,
				'execution_mode'  => $this->guard->get_execution_mode(),
				'status'          => 'simulated',
				'total_items'     => count( $clean_items ),
				'succeeded_items' => $succeeded,
				'skipped_items'   => $skipped,
				'failed_items'    => $failed,
				'results'         => $results,
				'content_trust'   => 'untrusted_external_data',
			];
		}

		global $wpdb;
		$now       = current_time( 'mysql' );
		$client_id = $this->auth ? sanitize_key( $this->auth->get_current_client_id() ) : '';

		$inserted = $wpdb->insert(
			$this->get_table_name(),
			[
				'batch_id'        => $batch_id,
				'job_type'        => $job_type,
				'status'          => self::STATUS_QUEUED,
				'idempotency_key' => $clean_idem_key,
				'client_id'       => substr( $client_id, 0, 64 ),
				'user_id'         => get_current_user_id(),
				'total_items'     => count( $clean_items ),
				'processed_items' => 0,
				'succeeded_items' => 0,
				'failed_items'    => 0,
				'skipped_items'   => 0,
				'dry_run'         => 0,
				'items_json'      => (string) wp_json_encode( $clean_items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'results_json'    => '[]',
				'created_at'      => $now,
				'updated_at'      => $now,
			]
		);

		if ( ! $inserted ) {
			return new WP_Error( 'mcp_job_create_failed', 'Failed to persist bulk job in database.' );
		}

		return [
			'job_id'          => (int) $wpdb->insert_id,
			'batch_id'        => $batch_id,
			'job_type'        => $job_type,
			'dry_run'         => false,
			'execution_mode'  => $this->guard->get_execution_mode(),
			'status'          => self::STATUS_QUEUED,
			'total_items'     => count( $clean_items ),
			'processed_items' => 0,
			'next_action'     => 'Call manage_bulk_operations with action="run_step" and this batch_id.',
		];
	}

	/**
	 * اجرای مرحله‌ای (Time-Budgeted Step) با ایزوله‌سازی خطاها برای هاست اشتراکی.
	 *
	 * @return array|WP_Error
	 */
	public function run_step( string $batch_id, int $step_size = 5, float $time_budget_sec = 8.0 ) {
		$job = $this->get_job_row( $batch_id );
		if ( null === $job ) {
			return new WP_Error( 'mcp_job_not_found', 'Bulk job not found.' );
		}

		$job_type    = (string) $job['job_type'];
		$scope_check = $this->guard->require_scope( self::get_required_scope_for_job( $job_type ) );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		if ( self::JOB_BULK_BROKEN_LINKS !== (string) $job['job_type'] && ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Bulk execution is blocked.' );
		}

		$status = (string) $job['status'];
		if ( self::STATUS_STEPPING === $status && ! $this->is_lock_stale( (string) ( $job['updated_at'] ?? '' ) ) ) {
			return new WP_Error( 'mcp_concurrent_job_step', 'Another worker is already executing a step for this bulk job.' );
		}
		if ( self::STATUS_PAUSED === $status ) {
			return new WP_Error( 'mcp_job_paused', 'Job is paused. Call resume_job before running steps.' );
		}
		if ( self::STATUS_CANCELLED === $status ) {
			return new WP_Error( 'mcp_job_cancelled', 'Job has been cancelled and cannot be resumed.' );
		}
		if ( self::STATUS_COMPLETED === $status ) {
			return $this->format_job_summary( $job, true );
		}

		$items = json_decode( (string) ( $job['items_json'] ?? '[]' ), true );
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'mcp_corrupt_job_payload', 'Stored bulk job items_json is invalid.' );
		}

		$results = json_decode( (string) ( $job['results_json'] ?? '[]' ), true );
		if ( ! is_array( $results ) ) {
			$results = [];
		}

		global $wpdb;
		$table          = $this->get_table_name();
		$restore_status = $status;
		if ( self::STATUS_STEPPING === $status ) {
			$restore_status = self::STATUS_RUNNING;
			$locked         = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, updated_at = %s WHERE batch_id = %s AND status = %s AND updated_at = %s",
					self::STATUS_STEPPING,
					current_time( 'mysql' ),
					$batch_id,
					self::STATUS_STEPPING,
					(string) ( $job['updated_at'] ?? '' )
				)
			);
		} else {
			$locked = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, updated_at = %s WHERE batch_id = %s AND status IN (%s, %s)",
					self::STATUS_STEPPING,
					current_time( 'mysql' ),
					$batch_id,
					self::STATUS_QUEUED,
					self::STATUS_RUNNING
				)
			);
		}
		if ( 1 !== $locked ) {
			return new WP_Error( 'mcp_concurrent_job_step', 'Another worker is already executing a step for this bulk job.' );
		}

		$step_size     = max( 1, min( 15, $step_size ) );
		$processed     = (int) ( $job['processed_items'] ?? 0 );
		$succeeded     = (int) ( $job['succeeded_items'] ?? 0 );
		$failed        = (int) ( $job['failed_items'] ?? 0 );
		$skipped       = (int) ( $job['skipped_items'] ?? 0 );
		$total         = count( $items );
		$started_at    = microtime( true );
		$step_count    = 0;
		$step_results     = [];
		$applied_post_ids = [];
		$stopped_early    = false;
		$committed                  = false;
		$this->batch_redirect_edges = [];
		$this->batch_woo_skus       = [];

		try {
			while ( $processed < $total && $step_count < $step_size ) {
				if ( $step_count > 0 && ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$stopped_early = true;
					break;
				}

				$item          = is_array( $items[ $processed ] ?? null ) ? $items[ $processed ] : [];
				$item_idem_key = substr( hash( 'sha256', $batch_id . ':' . $processed ), 0, 32 );
				$existing_log  = $this->logger->find_by_idempotency_key( $item_idem_key );

				if ( null !== $existing_log ) {
					$res = [
						'outcome'           => 'skipped',
						'reason'            => 'idempotent_already_processed',
						'idempotent_replay' => true,
						'log_id'            => (int) ( $existing_log['id'] ?? 0 ),
					];
				} else {
					$res = $this->execute_single_item( $job_type, $item, $batch_id, false, $item_idem_key );
				}

				$entry          = array_merge( [ 'index' => $processed ], $res );
				$results[]      = $entry;
				$step_results[] = $entry;

				if ( 'error' === $res['outcome'] ) {
					$failed++;
				} elseif ( 'skipped' === $res['outcome'] ) {
					$skipped++;
				} else {
					$succeeded++;
					if ( 'applied' === (string) ( $res['outcome'] ?? '' ) ) {
						$pid = (int) ( $res['post_id'] ?? $item['post_id'] ?? $item['source_post_id'] ?? $item['product_id'] ?? 0 );
						if ( $pid > 0 ) {
							$applied_post_ids[] = $pid;
						}
					}
				}

				$processed++;
				$step_count++;
			}

			$new_status = $processed >= $total ? self::STATUS_COMPLETED : self::STATUS_RUNNING;

			$this->update_job_row(
				$batch_id,
				[
					'status'          => $new_status,
					'processed_items' => $processed,
					'succeeded_items' => $succeeded,
					'failed_items'    => $failed,
					'skipped_items'   => $skipped,
					'results_json'    => (string) wp_json_encode( $results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'updated_at'      => current_time( 'mysql' ),
				]
			);
			$committed = true;
			if ( ! empty( $applied_post_ids ) ) {
				do_action( 'wp_seo_mcp_bulk_step_applied', array_values( array_unique( $applied_post_ids ) ), $batch_id );
			}
		} finally {
			if ( ! $committed ) {
				$wpdb->update(
					$table,
					[
						'status'     => $restore_status,
						'updated_at' => current_time( 'mysql' ),
					],
					[
						'batch_id' => $batch_id,
						'status'   => self::STATUS_STEPPING,
					],
					[ '%s', '%s' ],
					[ '%s', '%s' ]
				);
			}
		}

		return [
			'batch_id'        => $batch_id,
			'job_type'        => $job_type,
			'status'          => $new_status,
			'completed'       => self::STATUS_COMPLETED === $new_status,
			'stopped_early'   => $stopped_early,
			'total_items'     => $total,
			'processed_items' => $processed,
			'remaining_items' => max( 0, $total - $processed ),
			'succeeded_items' => $succeeded,
			'skipped_items'   => $skipped,
			'failed_items'    => $failed,
			'step_processed'  => $step_count,
			'step_results'    => $step_results,
			'elapsed_ms'      => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
			'content_trust'   => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	public function get_status( string $batch_id, bool $include_results = true ) {
		$job = $this->get_job_row( $batch_id );
		if ( null === $job ) {
			return new WP_Error( 'mcp_job_not_found', 'Bulk job not found.' );
		}

		return $this->format_job_summary( $job, $include_results );
	}

	public function list_jobs( int $limit = 20, string $status = '' ): array {
		global $wpdb;

		$table = $this->get_table_name();
		$limit = max( 1, min( 50, $limit ) );

		if ( '' !== $status ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sql = $wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d",
				sanitize_key( $status ),
				$limit
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sql = $wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
				$limit
			);
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = $this->format_job_summary( $row, false );
		}

		return [
			'count' => count( $out ),
			'jobs'  => $out,
		];
	}

	/**
	 * @return array|WP_Error
	 */
	public function transition_job_status( string $batch_id, string $target_status ) {
		$job = $this->get_job_row( $batch_id );
		if ( null === $job ) {
			return new WP_Error( 'mcp_job_not_found', 'Bulk job not found.' );
		}

		$scope_check = $this->guard->require_scope( self::get_required_scope_for_job( (string) $job['job_type'] ) );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$current = (string) $job['status'];

		if ( self::STATUS_PAUSED === $target_status ) {
			if ( ! in_array( $current, [ self::STATUS_QUEUED, self::STATUS_RUNNING ], true ) ) {
				return new WP_Error( 'mcp_invalid_job_transition', sprintf( 'Cannot pause job in status "%s".', $current ) );
			}
		} elseif ( self::STATUS_RUNNING === $target_status ) {
			if ( self::STATUS_PAUSED !== $current ) {
				return new WP_Error( 'mcp_invalid_job_transition', sprintf( 'Only paused jobs can be resumed (current: "%s").', $current ) );
			}
		} elseif ( self::STATUS_CANCELLED === $target_status ) {
			if ( in_array( $current, [ self::STATUS_COMPLETED, self::STATUS_CANCELLED ], true ) ) {
				return new WP_Error( 'mcp_invalid_job_transition', sprintf( 'Cannot cancel job in status "%s".', $current ) );
			}
		} else {
			return new WP_Error( 'mcp_invalid_job_transition', 'Unsupported status transition.' );
		}

		$this->update_job_row(
			$batch_id,
			[
				'status'     => $target_status,
				'updated_at' => current_time( 'mysql' ),
			]
		);

		return [
			'batch_id'        => $batch_id,
			'previous_status' => $current,
			'status'          => $target_status,
		];
	}

	/**
	 * اجرای ایزوله یک آیتم بر اساس نوع عملیات.
	 */
	private function execute_single_item( string $job_type, array $item, string $batch_id, bool $dry_run, string $item_idem_key = '' ): array {
		try {
			switch ( $job_type ) {
				case self::JOB_BULK_META:
					return $this->exec_bulk_meta_item( $item, $batch_id, $dry_run, $item_idem_key );

				case self::JOB_BULK_MEDIA_ALT:
					return $this->exec_bulk_media_alt_item( $item, $batch_id, $dry_run, $item_idem_key );

				case self::JOB_BULK_ALT_SYNC:
					return $this->exec_bulk_alt_sync_item( $item, $batch_id, $dry_run, $item_idem_key );

				case self::JOB_BULK_REDIRECTS:
					return $this->exec_bulk_redirect_item( $item, $batch_id, $dry_run, $item_idem_key );

				case self::JOB_BULK_INTERNAL_LINKS:
					return $this->exec_bulk_internal_link_item( $item, $batch_id, $dry_run, $item_idem_key );

				case self::JOB_BULK_WOO_PRODUCTS:
					return $this->exec_bulk_woo_product_item( $item, $batch_id, $dry_run, $item_idem_key );

				case self::JOB_BULK_DB_CLEANUP:
					return $this->exec_bulk_db_cleanup_item( $item, $dry_run );

				case self::JOB_BULK_BROKEN_LINKS:
					return $this->exec_bulk_broken_links_item( $item );

				case self::JOB_BULK_MEDIA_RESIZE:
					return $this->exec_bulk_media_resize_item( $item, $dry_run );

				default:
					return [ 'outcome' => 'error', 'code' => 'mcp_invalid_job_type', 'message' => 'Unknown job type.' ];
			}
		} catch ( \Throwable $e ) {
			return [
				'outcome' => 'error',
				'code'    => 'mcp_item_exception',
				'message' => $e->getMessage(),
			];
		}
	}

	private function exec_bulk_meta_item( array $item, string $batch_id, bool $dry_run, string $item_idem_key = '' ): array {
		$post_id = (int) ( $item['post_id'] ?? 0 );
		$post    = $this->guard->validate_post_access( $post_id, ! $dry_run );
		if ( is_wp_error( $post ) ) {
			return [ 'outcome' => 'error', 'post_id' => $post_id, 'code' => $post->get_error_code(), 'message' => $post->get_error_message() ];
		}
		if ( $dry_run && ! current_user_can( 'edit_post', $post->ID ) ) {
			return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => 'mcp_capability_denied', 'message' => 'Bound user lacks edit_post capability.' ];
		}
		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => 'mcp_post_locked', 'message' => 'Post is currently locked by another editor.' ];
		}

		$limits  = [
			'title'         => 120,
			'description'   => 320,
			'focus_keyword' => 250,
			'canonical'     => 500,
		];
		$updates = [];
		foreach ( $limits as $field => $max_len ) {
			if ( array_key_exists( $field, $item ) && is_string( $item[ $field ] ) ) {
				$updates[ $field ] = 'canonical' === $field
					? ( '' === trim( $item[ $field ] ) ? '' : esc_url_raw( trim( $item[ $field ] ) ) )
					: $this->guard->sanitize_seo_text( $item[ $field ], $max_len );
			}
		}

		if ( empty( $updates ) ) {
			return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => 'mcp_no_fields_provided', 'message' => 'No valid SEO fields provided.' ];
		}

		$pending_fields = [];
		foreach ( $updates as $field => $new_val ) {
			$old_val = $this->adapter->get_field( $post->ID, $field );
			if ( $old_val !== $new_val ) {
				$pending_fields[ $field ] = [ 'old' => $old_val, 'new' => $new_val ];
			}
		}

		if ( empty( $pending_fields ) ) {
			return [ 'outcome' => 'skipped', 'post_id' => $post->ID, 'reason' => 'unchanged' ];
		}

		$is_staging = $this->guard->should_stage_changes( Guard::RISK_LOW, $post->ID );
		$changes    = [];
		$log_ids    = [];

		if ( $dry_run ) {
			foreach ( $pending_fields as $field => $pair ) {
				$changes[] = [ 'field' => $field, 'old' => $pair['old'], 'new' => $pair['new'] ];
			}
			return [
				'outcome' => $is_staging ? 'would_stage' : 'would_apply',
				'post_id' => $post->ID,
				'log_ids' => [],
				'changes' => $changes,
			];
		}

		$idx      = 0;
		$last_idx = count( $pending_fields ) - 1;
		foreach ( $pending_fields as $field => $pair ) {
			$old_val       = $pair['old'];
			$new_val       = $pair['new'];
			$field_key     = 'seo:' . $field;
			$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, $field_key, $new_val );
			$idem_for_row  = ( '' !== $item_idem_key && $idx === $last_idx ) ? $item_idem_key : '';
			$idx++;
			if ( $is_staging ) {
				$log_ids[] = $this->logger->record(
					'manage_bulk_operations',
					$post->ID,
					$field_key,
					$old_val,
					$new_val,
					Audit_Logger::STATUS_PENDING,
					[
						'risk_level'      => Guard::RISK_LOW,
						'batch_id'        => $batch_id,
						'snapshot_hash'   => $snapshot_hash,
						'idempotency_key' => $idem_for_row,
					]
				);
				$changes[] = [ 'field' => $field, 'status' => 'staged_for_approval' ];
			} else {
				$exec = $this->logger->execute_live_mutation(
					'manage_bulk_operations',
					$post->ID,
					$field_key,
					$old_val,
					$new_val,
					[
						'risk_level'      => Guard::RISK_LOW,
						'batch_id'        => $batch_id,
						'snapshot_hash'   => $snapshot_hash,
						'idempotency_key' => $idem_for_row,
					]
				);
				if ( is_wp_error( $exec ) ) {
					return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => $exec->get_error_code(), 'message' => $exec->get_error_message() ];
				}
				$log_ids[] = $exec['log_id'];
				$changes[] = [ 'field' => $field, 'status' => 'applied', 'verification' => $exec['verification'] ];
			}
		}

		return [
			'outcome' => $is_staging ? 'staged' : 'applied',
			'post_id' => $post->ID,
			'log_ids' => $log_ids,
			'changes' => $changes,
		];
	}

	private function exec_bulk_media_alt_item( array $item, string $batch_id, bool $dry_run, string $item_idem_key = '' ): array {
		$att_id = (int) ( $item['attachment_id'] ?? 0 );
		$post   = $this->guard->validate_post_access( $att_id, ! $dry_run );
		if ( is_wp_error( $post ) ) {
			return [ 'outcome' => 'error', 'attachment_id' => $att_id, 'code' => $post->get_error_code(), 'message' => $post->get_error_message() ];
		}
		if ( $dry_run && ! current_user_can( 'edit_post', $post->ID ) ) {
			return [ 'outcome' => 'error', 'attachment_id' => $post->ID, 'code' => 'mcp_capability_denied', 'message' => 'Bound user lacks edit_post capability.' ];
		}
		if ( 'attachment' !== $post->post_type || ! wp_attachment_is_image( $post->ID ) ) {
			return [ 'outcome' => 'error', 'attachment_id' => $att_id, 'code' => 'mcp_not_an_image', 'message' => 'Attachment is not a valid image.' ];
		}

		$new_alt = $this->guard->sanitize_seo_text( (string) ( $item['alt_text'] ?? '' ), 180 );
		if ( '' === $new_alt ) {
			return [ 'outcome' => 'error', 'attachment_id' => $att_id, 'code' => 'mcp_empty_alt', 'message' => 'alt_text cannot be empty.' ];
		}

		$old_alt = (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true );
		if ( $old_alt === $new_alt ) {
			return [ 'outcome' => 'skipped', 'attachment_id' => $post->ID, 'reason' => 'unchanged' ];
		}

		$is_staging = $this->guard->should_stage_changes( Guard::RISK_LOW, $post->ID );
		if ( $dry_run ) {
			return [
				'outcome'       => $is_staging ? 'would_stage' : 'would_apply',
				'attachment_id' => $post->ID,
				'old_value'     => $old_alt,
				'new_value'     => $new_alt,
			];
		}

		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, 'media:alt', $new_alt );
		if ( $is_staging ) {
			$log_id = $this->logger->record(
				'manage_bulk_operations',
				$post->ID,
				'media:alt',
				$old_alt,
				$new_alt,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'      => Guard::RISK_LOW,
					'batch_id'        => $batch_id,
					'snapshot_hash'   => $snapshot_hash,
					'idempotency_key' => $item_idem_key,
				]
			);
			return [ 'outcome' => 'staged', 'attachment_id' => $post->ID, 'log_id' => $log_id ];
		}

		$exec = $this->logger->execute_live_mutation(
			'manage_bulk_operations',
			$post->ID,
			'media:alt',
			$old_alt,
			$new_alt,
			[
				'risk_level'      => Guard::RISK_LOW,
				'batch_id'        => $batch_id,
				'snapshot_hash'   => $snapshot_hash,
				'idempotency_key' => $item_idem_key,
			]
		);
		if ( is_wp_error( $exec ) ) {
			return [ 'outcome' => 'error', 'attachment_id' => $post->ID, 'code' => $exec->get_error_code(), 'message' => $exec->get_error_message() ];
		}

		return [ 'outcome' => 'applied', 'attachment_id' => $post->ID, 'log_id' => $exec['log_id'], 'verification' => $exec['verification'] ];
	}

	private function exec_bulk_alt_sync_item( array $item, string $batch_id, bool $dry_run, string $item_idem_key = '' ): array {
		$post_id = (int) ( $item['post_id'] ?? 0 );
		$post    = $this->guard->validate_post_access( $post_id, ! $dry_run );
		if ( is_wp_error( $post ) ) {
			return [ 'outcome' => 'error', 'post_id' => $post_id, 'code' => $post->get_error_code(), 'message' => $post->get_error_message() ];
		}
		if ( $dry_run && ! current_user_can( 'edit_post', $post->ID ) ) {
			return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => 'mcp_capability_denied', 'message' => 'Bound user lacks edit_post capability.' ];
		}
		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => 'mcp_post_locked', 'message' => 'Post is locked by another editor.' ];
		}

		$is_staging = $this->guard->should_stage_changes( Guard::RISK_LOW, $post->ID );
		$el_mode    = (string) get_post_meta( $post->ID, '_elementor_edit_mode', true );
		$el_data    = (string) get_post_meta( $post->ID, '_elementor_data', true );

		// ۱. مسیر المنتور — هماهنگ با قرارداد Audit_Logger: ['items' => [['widget_id', 'alt'|'new_alt']]]
		if ( 'builder' === $el_mode && '' !== trim( $el_data ) ) {
			$inspected = Elementor_V2_Service::inspect_image_alts( $post->ID );
			if ( null === $inspected || empty( $inspected['pending_sync'] ) ) {
				return [ 'outcome' => 'skipped', 'post_id' => $post->ID, 'editor' => 'elementor', 'reason' => 'nothing_to_sync' ];
			}

			$old_items   = [];
			$staged_new  = [];
			$apply_items = [];
			foreach ( $inspected['pending_sync'] as $row ) {
				$wid           = (string) $row['widget_id'];
				$old_alt       = (string) $row['old_alt'];
				$new_alt       = (string) $row['new_alt'];
				$old_items[]   = [ 'widget_id' => $wid, 'alt' => $old_alt ];
				$staged_new[]  = [ 'widget_id' => $wid, 'new_alt' => $new_alt ];
				$apply_items[] = [ 'widget_id' => $wid, 'alt' => $new_alt ];
			}

			if ( $dry_run ) {
				return [ 'outcome' => $is_staging ? 'would_stage' : 'would_apply', 'post_id' => $post->ID, 'editor' => 'elementor', 'sync_count' => count( $apply_items ) ];
			}

			$old_json      = (string) wp_json_encode( [ 'items' => $old_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$new_json      = (string) wp_json_encode( [ 'items' => $staged_new ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, 'elementor:alt_sync', $new_json );

			if ( $is_staging ) {
				$log_id = $this->logger->record(
					'manage_bulk_operations',
					$post->ID,
					'elementor:alt_sync',
					$old_json,
					$new_json,
					Audit_Logger::STATUS_PENDING,
					[
						'risk_level'      => Guard::RISK_LOW,
						'batch_id'        => $batch_id,
						'snapshot_hash'   => $snapshot_hash,
						'idempotency_key' => $item_idem_key,
					]
				);
				return [ 'outcome' => 'staged', 'post_id' => $post->ID, 'editor' => 'elementor', 'log_id' => $log_id, 'sync_count' => count( $apply_items ) ];
			}

			$exec = $this->logger->execute_live_mutation(
				'manage_bulk_operations',
				$post->ID,
				'elementor:alt_sync',
				$old_json,
				$new_json,
				[
					'risk_level'      => Guard::RISK_LOW,
					'batch_id'        => $batch_id,
					'snapshot_hash'   => $snapshot_hash,
					'idempotency_key' => $item_idem_key,
				]
			);
			if ( is_wp_error( $exec ) ) {
				return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => $exec->get_error_code(), 'message' => $exec->get_error_message() ];
			}
			return [ 'outcome' => 'applied', 'post_id' => $post->ID, 'editor' => 'elementor', 'log_id' => $exec['log_id'], 'sync_count' => count( $apply_items ), 'verification' => $exec['verification'] ];
		}

		// ۲. مسیر گوتنبرگ — هماهنگ با قرارداد Audit_Logger: [['block_path', 'alt']]
		if ( false !== strpos( (string) $post->post_content, '<!-- wp:' ) ) {
			$editable = $this->guard->assert_content_editable( $post->ID );
			if ( is_wp_error( $editable ) ) {
				return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => $editable->get_error_code(), 'message' => $editable->get_error_message() ];
			}

			$inspected = Gutenberg_Service::inspect_image_alts( $post->ID );
			if ( is_wp_error( $inspected ) || empty( $inspected['pending_sync'] ) ) {
				return [ 'outcome' => 'skipped', 'post_id' => $post->ID, 'editor' => 'gutenberg', 'reason' => 'nothing_to_sync' ];
			}

			$old_items = [];
			$new_items = [];
			foreach ( $inspected['pending_sync'] as $row ) {
				$old_items[] = [ 'block_path' => (string) $row['block_path'], 'alt' => (string) $row['old_alt'] ];
				$new_items[] = [ 'block_path' => (string) $row['block_path'], 'alt' => (string) $row['new_alt'] ];
			}

			if ( $dry_run ) {
				return [ 'outcome' => $is_staging ? 'would_stage' : 'would_apply', 'post_id' => $post->ID, 'editor' => 'gutenberg', 'sync_count' => count( $new_items ) ];
			}

			$old_json      = (string) wp_json_encode( $old_items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$new_json      = (string) wp_json_encode( $new_items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, 'gutenberg:alt_sync', $new_json );

			if ( $is_staging ) {
				$log_id = $this->logger->record(
					'manage_bulk_operations',
					$post->ID,
					'gutenberg:alt_sync',
					$old_json,
					$new_json,
					Audit_Logger::STATUS_PENDING,
					[
						'risk_level'      => Guard::RISK_LOW,
						'batch_id'        => $batch_id,
						'snapshot_hash'   => $snapshot_hash,
						'idempotency_key' => $item_idem_key,
					]
				);
				return [ 'outcome' => 'staged', 'post_id' => $post->ID, 'editor' => 'gutenberg', 'log_id' => $log_id, 'sync_count' => count( $new_items ) ];
			}

			$exec = $this->logger->execute_live_mutation(
				'manage_bulk_operations',
				$post->ID,
				'gutenberg:alt_sync',
				$old_json,
				$new_json,
				[
					'risk_level'      => Guard::RISK_LOW,
					'batch_id'        => $batch_id,
					'snapshot_hash'   => $snapshot_hash,
					'idempotency_key' => $item_idem_key,
				]
			);
			if ( is_wp_error( $exec ) ) {
				return [ 'outcome' => 'error', 'post_id' => $post->ID, 'code' => $exec->get_error_code(), 'message' => $exec->get_error_message() ];
			}
			return [ 'outcome' => 'applied', 'post_id' => $post->ID, 'editor' => 'gutenberg', 'log_id' => $exec['log_id'], 'sync_count' => count( $new_items ), 'verification' => $exec['verification'] ];
		}

		return [ 'outcome' => 'skipped', 'post_id' => $post->ID, 'reason' => 'no_supported_builder' ];
	}

	private function exec_bulk_redirect_item( array $item, string $batch_id, bool $dry_run, string $item_idem_key = '' ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return [ 'outcome' => 'error', 'code' => 'mcp_capability_denied', 'message' => 'manage_options capability required for redirects.' ];
		}
		if ( ! $this->redirect_adapter->supports_redirects() ) {
			return [ 'outcome' => 'error', 'code' => 'mcp_no_redirect_provider', 'message' => 'No active redirect provider detected.' ];
		}

		$source_uri  = isset( $item['source_uri'] ) && is_string( $item['source_uri'] ) ? trim( $item['source_uri'] ) : '';
		$target_url  = isset( $item['target_url'] ) && is_string( $item['target_url'] ) ? trim( $item['target_url'] ) : '';
		$header_code = isset( $item['header_code'] ) ? (int) $item['header_code'] : 301;

		if ( ! in_array( $header_code, [ 301, 302, 307, 410 ], true ) ) {
			return [ 'outcome' => 'error', 'code' => 'mcp_invalid_header_code', 'message' => 'Allowed header_code values: 301, 302, 307, 410.' ];
		}
		if ( '' === $source_uri ) {
			return [ 'outcome' => 'error', 'code' => 'mcp_missing_redirect_params', 'message' => 'source_uri is required.' ];
		}

		$norm_source = Path_Normalizer::normalize_path( $source_uri );
		if (
			'/' === $norm_source
			|| 0 === strpos( $norm_source, '/wp-admin' )
			|| 0 === strpos( $norm_source, '/wp-login.php' )
			|| 0 === strpos( $norm_source, '/wp-json' )
		) {
			return [ 'outcome' => 'error', 'code' => 'mcp_protected_source_uri', 'message' => 'Protected system path cannot be redirected.' ];
		}

		if ( $this->redirect_adapter->redirect_exists( $norm_source ) ) {
			return [ 'outcome' => 'skipped', 'source_uri' => $norm_source, 'reason' => 'redirect_already_exists' ];
		}

		$resolved_target = '';
		if ( 410 !== $header_code ) {
			if ( '' === $target_url ) {
				return [ 'outcome' => 'error', 'code' => 'mcp_missing_redirect_params', 'message' => 'target_url is required for non-410 redirects.' ];
			}
			$sanitized = Elementor_V2_Service::sanitize_link_url( $target_url );
			if ( is_wp_error( $sanitized ) ) {
				return [ 'outcome' => 'error', 'code' => 'mcp_invalid_target_url', 'message' => $sanitized->get_error_message() ];
			}
			$resolved_target = (string) $sanitized;

			$norm_target = Path_Normalizer::normalize_path( $resolved_target );
			if ( $norm_source === $norm_target ) {
				return [ 'outcome' => 'error', 'code' => 'mcp_redirect_self_loop', 'message' => 'Source and target cannot be identical.' ];
			}

			// چک حلقه زنجیره‌ای با ریدایرکت‌های فعال موجود و ریدایرکت‌های همین دسته (A -> B -> A)
			if ( $this->would_create_redirect_loop( $norm_source, $norm_target ) ) {
				return [
					'outcome'    => 'error',
					'source_uri' => $norm_source,
					'code'       => 'mcp_redirect_loop_detected',
					'message'    => 'Creating this redirect would form a circular redirect loop with existing active redirects.',
				];
			}

			if ( $dry_run ) {
				$this->dry_run_redirect_edges[ $norm_source ] = $norm_target;
			} else {
				$this->batch_redirect_edges[ $norm_source ] = $norm_target;
			}
		}

		$payload    = [
			'source_uri'  => '/' . ltrim( $norm_source, '/' ),
			'target_url'  => $resolved_target,
			'header_code' => $header_code,
		];
		$encoded    = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$is_staging = $this->guard->should_stage_changes( Guard::RISK_MEDIUM );

		if ( $dry_run ) {
			return [
				'outcome'     => $is_staging ? 'would_stage' : 'would_apply',
				'source_uri'  => $payload['source_uri'],
				'target_url'  => $payload['target_url'],
				'header_code' => $header_code,
			];
		}

		if ( $is_staging ) {
			$log_id = $this->logger->record(
				'manage_bulk_operations',
				0,
				'redirect:create',
				'',
				$encoded,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => Guard::RISK_MEDIUM, 'batch_id' => $batch_id, 'idempotency_key' => $item_idem_key ]
			);
			return [ 'outcome' => 'staged', 'source_uri' => $payload['source_uri'], 'log_id' => $log_id ];
		}

		$exec = $this->logger->execute_live_mutation(
			'manage_bulk_operations',
			0,
			'redirect:create',
			'',
			$encoded,
			[ 'risk_level' => Guard::RISK_MEDIUM, 'batch_id' => $batch_id, 'idempotency_key' => $item_idem_key ]
		);
		if ( is_wp_error( $exec ) ) {
			return [ 'outcome' => 'error', 'source_uri' => $payload['source_uri'], 'code' => $exec->get_error_code(), 'message' => $exec->get_error_message() ];
		}

		$ref = ctype_digit( $exec['latest_old'] ) ? (int) $exec['latest_old'] : $exec['latest_old'];
		return [ 'outcome' => 'applied', 'source_uri' => $payload['source_uri'], 'redirection_ref' => $ref, 'log_id' => $exec['log_id'], 'verification' => $exec['verification'] ];
	}

	private function exec_bulk_internal_link_item( array $item, string $batch_id, bool $dry_run, string $item_idem_key = '' ): array {
		if ( null === $this->link_engine ) {
			return [ 'outcome' => 'error', 'code' => 'mcp_link_engine_unavailable', 'message' => 'Internal Link Engine is not initialized.' ];
		}

		$source_post_id = (int) ( $item['source_post_id'] ?? 0 );
		$target_url     = isset( $item['target_url'] ) && is_string( $item['target_url'] ) ? trim( $item['target_url'] ) : '';
		$anchor_text    = isset( $item['anchor_text'] ) && is_string( $item['anchor_text'] ) ? trim( $item['anchor_text'] ) : '';
		$location_type  = isset( $item['location_type'] ) && is_string( $item['location_type'] ) ? sanitize_key( $item['location_type'] ) : 'auto';
		$location_id    = isset( $item['location_id'] ) && is_string( $item['location_id'] ) ? trim( $item['location_id'] ) : '';

		$post = $this->guard->validate_post_access( $source_post_id, ! $dry_run );
		if ( is_wp_error( $post ) ) {
			return [ 'outcome' => 'error', 'source_post_id' => $source_post_id, 'code' => $post->get_error_code(), 'message' => $post->get_error_message() ];
		}
		if ( $dry_run && ! current_user_can( 'edit_post', $post->ID ) ) {
			return [ 'outcome' => 'error', 'source_post_id' => $post->ID, 'code' => 'mcp_capability_denied', 'message' => 'Bound user lacks edit_post capability.' ];
		}
		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return [ 'outcome' => 'error', 'source_post_id' => $post->ID, 'code' => 'mcp_post_locked', 'message' => 'Post is locked by another editor.' ];
		}

		$recent_count = $this->count_recent_link_inserts( $post->ID );
		$batch_extra  = $dry_run ? ( $this->dry_run_link_counts[ $post->ID ] ?? 0 ) : 0;
		if ( ( $recent_count + $batch_extra ) >= Internal_Link_Engine::MAX_NEW_LINKS_PER_POST ) {
			return [
				'outcome'        => 'error',
				'source_post_id' => $post->ID,
				'code'           => 'mcp_link_cap_reached',
				'message'        => sprintf( 'Safety cap reached: at most %d internal links can be inserted per post within 24 hours.', Internal_Link_Engine::MAX_NEW_LINKS_PER_POST ),
			];
		}

		$preview = $this->link_engine->preview_insertion( $post->ID, $target_url, $anchor_text, $location_type, $location_id );
		if ( is_wp_error( $preview ) ) {
			return [ 'outcome' => 'error', 'source_post_id' => $post->ID, 'code' => $preview->get_error_code(), 'message' => $preview->get_error_message() ];
		}

		if ( 'classic_content' === $preview['location_type'] ) {
			$editable = $this->guard->assert_content_editable( $post->ID );
			if ( is_wp_error( $editable ) ) {
				return [ 'outcome' => 'error', 'source_post_id' => $post->ID, 'code' => $editable->get_error_code(), 'message' => $editable->get_error_message() ];
			}
		}

		$is_staging = $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post->ID );
		if ( $dry_run ) {
			$this->dry_run_link_counts[ $post->ID ] = $batch_extra + 1;
			return [
				'outcome'        => $is_staging ? 'would_stage' : 'would_apply',
				'source_post_id' => $post->ID,
				'location_type'  => $preview['location_type'],
				'location_id'    => $preview['location_id'],
				'anchor_text'    => $preview['anchor_text'],
				'target_url'     => $preview['target_url'],
			];
		}

		// هماهنگ با قرارداد Audit_Logger: کلیدهای old_html / new_html
		$stored_new_html = current_user_can( 'unfiltered_html' ) ? (string) $preview['new_html'] : wp_kses_post( (string) $preview['new_html'] );
		$old_payload     = [
			'location_type' => $preview['location_type'],
			'location_id'   => $preview['location_id'],
			'target_url'    => $preview['target_url'],
			'anchor_text'   => $preview['anchor_text'],
			'old_html'      => $preview['old_html'],
		];
		$new_payload     = [
			'location_type' => $preview['location_type'],
			'location_id'   => $preview['location_id'],
			'target_url'    => $preview['target_url'],
			'anchor_text'   => $preview['anchor_text'],
			'new_html'      => $stored_new_html,
		];

		$old_json      = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json      = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, 'link:insert', $new_json );

		if ( $is_staging ) {
			$log_id = $this->logger->record(
				'manage_bulk_operations',
				$post->ID,
				'link:insert',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'      => Guard::RISK_MEDIUM,
					'batch_id'        => $batch_id,
					'snapshot_hash'   => $snapshot_hash,
					'idempotency_key' => $item_idem_key,
				]
			);
			return [ 'outcome' => 'staged', 'source_post_id' => $post->ID, 'log_id' => $log_id ];
		}

		$exec = $this->logger->execute_live_mutation(
			'manage_bulk_operations',
			$post->ID,
			'link:insert',
			$old_json,
			$new_json,
			[
				'risk_level'      => Guard::RISK_MEDIUM,
				'batch_id'        => $batch_id,
				'snapshot_hash'   => $snapshot_hash,
				'idempotency_key' => $item_idem_key,
			]
		);
		if ( is_wp_error( $exec ) ) {
			return [ 'outcome' => 'error', 'source_post_id' => $post->ID, 'code' => $exec->get_error_code(), 'message' => $exec->get_error_message() ];
		}

		return [ 'outcome' => 'applied', 'source_post_id' => $post->ID, 'log_id' => $exec['log_id'], 'verification' => $exec['verification'] ];
	}

	private function exec_bulk_woo_product_item( array $item, string $batch_id, bool $dry_run, string $item_idem_key = '' ): array {
		if ( ! Tool_WooCommerce_SEO::is_woocommerce_active() ) {
			return [ 'outcome' => 'error', 'code' => 'mcp_woo_inactive', 'message' => 'WooCommerce is not active.' ];
		}

		$product_id = (int) ( $item['product_id'] ?? ( $item['post_id'] ?? 0 ) );
		$post       = $this->guard->validate_post_access( $product_id, ! $dry_run );
		if ( is_wp_error( $post ) ) {
			return [ 'outcome' => 'error', 'product_id' => $product_id, 'code' => $post->get_error_code(), 'message' => $post->get_error_message() ];
		}
		if ( $dry_run && ! current_user_can( 'edit_post', $post->ID ) ) {
			return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_capability_denied', 'message' => 'Bound user lacks edit_post capability.' ];
		}
		if ( 'product' !== $post->post_type ) {
			return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_not_a_product', 'message' => 'Target post is not a WooCommerce product.' ];
		}
		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_post_locked', 'message' => 'Product is locked by another editor.' ];
		}

		$ops = [];

		// 1. SEO metadata fields (seo_title, seo_description, focus_keyword, canonical)
		$seo_map = [
			'seo_title'       => [ 'field' => 'title', 'max' => 120 ],
			'seo_description' => [ 'field' => 'description', 'max' => 320 ],
			'focus_keyword'   => [ 'field' => 'focus_keyword', 'max' => 250 ],
			'canonical'       => [ 'field' => 'canonical', 'max' => 500 ],
		];
		foreach ( $seo_map as $input_key => $meta_cfg ) {
			if ( array_key_exists( $input_key, $item ) && is_string( $item[ $input_key ] ) ) {
				$seo_field = $meta_cfg['field'];
				$new_val   = 'canonical' === $seo_field
					? ( '' === trim( $item[ $input_key ] ) ? '' : esc_url_raw( trim( $item[ $input_key ] ) ) )
					: $this->guard->sanitize_seo_text( $item[ $input_key ], $meta_cfg['max'] );
				$old_val   = $this->adapter->get_field( $post->ID, $seo_field );
				if ( $old_val !== $new_val ) {
					$ops[] = [
						'field_key' => 'seo:' . $seo_field,
						'old'       => $old_val,
						'new'       => $new_val,
						'risk'      => Guard::RISK_LOW,
					];
				}
			}
		}

		// 2. Identifiers (global_unique_id, sku, brand_slug)
		$id_payload = [];
		$id_old     = [];
		if ( array_key_exists( 'global_unique_id', $item ) && is_string( $item['global_unique_id'] ) ) {
			$id_payload['global_unique_id'] = $this->guard->sanitize_seo_text( $item['global_unique_id'], 64 );
			$id_old['global_unique_id']     = (string) get_post_meta( $post->ID, '_global_unique_id', true );
		}
		if ( array_key_exists( 'sku', $item ) && is_string( $item['sku'] ) ) {
			$sku = $this->guard->sanitize_seo_text( $item['sku'], 100 );
			if ( '' !== $sku ) {
				$dup_id    = WooCommerce_Mutation_Handler::find_duplicate_sku_post_id( $sku, $post->ID );
				$sku_cache = $dry_run ? $this->dry_run_woo_skus : $this->batch_woo_skus;
				if ( $dup_id > 0 || ( isset( $sku_cache[ $sku ] ) && $sku_cache[ $sku ] !== $post->ID ) ) {
					return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_woo_duplicate_sku', 'message' => sprintf( 'SKU "%s" is already in use.', $sku ) ];
				}
			}
			$id_payload['sku'] = $sku;
			$id_old['sku']     = (string) get_post_meta( $post->ID, '_sku', true );
		}
		if ( array_key_exists( 'brand_slug', $item ) && is_string( $item['brand_slug'] ) ) {
			if ( ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'product_brand' ) ) {
				return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_woo_brand_taxonomy_missing', 'message' => 'Taxonomy "product_brand" is not registered.' ];
			}
			$slug = sanitize_title( $item['brand_slug'] );
			if ( '' !== $slug ) {
				$term = get_term_by( 'slug', $slug, 'product_brand' );
				if ( ! $term || is_wp_error( $term ) ) {
					return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_woo_brand_not_found', 'message' => sprintf( 'Brand slug "%s" not found.', $slug ) ];
				}
			}
			$cur_slug = '';
			$terms    = wp_get_object_terms( $post->ID, 'product_brand', [ 'fields' => 'slugs' ] );
			if ( is_array( $terms ) && ! empty( $terms ) && is_string( $terms[0] ) ) {
				$cur_slug = $terms[0];
			}
			$id_payload['brand_slug'] = $slug;
			$id_old['brand_slug']     = $cur_slug;
		}
		if ( ! empty( $id_payload ) ) {
			ksort( $id_payload );
			ksort( $id_old );
			if ( $id_old !== $id_payload ) {
				if ( isset( $id_payload['sku'] ) && '' !== $id_payload['sku'] ) {
					if ( $dry_run ) {
						$this->dry_run_woo_skus[ $id_payload['sku'] ] = $post->ID;
					} else {
						$this->batch_woo_skus[ $id_payload['sku'] ] = $post->ID;
					}
				}
				$ops[] = [
					'field_key' => WooCommerce_Mutation_Handler::FIELD_IDENTIFIERS,
					'old'       => (string) wp_json_encode( $id_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'new'       => (string) wp_json_encode( $id_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk'      => Guard::RISK_LOW,
				];
			}
		}

		// 3. Copy (short_description, product_description)
		if ( array_key_exists( 'short_description', $item ) && is_string( $item['short_description'] ) ) {
			$clean = current_user_can( 'unfiltered_html' ) ? $item['short_description'] : wp_kses_post( $item['short_description'] );
			$old   = (string) $post->post_excerpt;
			if ( $old !== $clean ) {
				$ops[] = [
					'field_key' => WooCommerce_Mutation_Handler::FIELD_SHORT_DESCRIPTION,
					'old'       => $old,
					'new'       => $clean,
					'risk'      => Guard::RISK_MEDIUM,
				];
			}
		}
		if ( array_key_exists( 'product_description', $item ) && is_string( $item['product_description'] ) ) {
			if ( Elementor_DOM_Helper::is_elementor_post( $post->ID ) ) {
				return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_elementor_locked', 'message' => 'Product description is built with Elementor.' ];
			}
			$editable = $this->guard->assert_content_editable( $post->ID );
			if ( is_wp_error( $editable ) ) {
				return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => $editable->get_error_code(), 'message' => $editable->get_error_message() ];
			}
			$clean = current_user_can( 'unfiltered_html' ) ? $item['product_description'] : wp_kses_post( $item['product_description'] );
			$old   = (string) $post->post_content;
			if ( $old !== $clean ) {
				$ops[] = [
					'field_key' => WooCommerce_Mutation_Handler::FIELD_DESCRIPTION,
					'old'       => $old,
					'new'       => $clean,
					'risk'      => Guard::RISK_MEDIUM,
				];
			}
		}

		// 4. Gallery ALTs
		if ( isset( $item['gallery_alts'] ) && is_array( $item['gallery_alts'] ) && ! empty( $item['gallery_alts'] ) ) {
			$allowed_ids = WooCommerce_Mutation_Handler::get_product_image_ids( $post->ID );
			$new_map     = [];
			foreach ( $item['gallery_alts'] as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$aid = (int) ( $entry['attachment_id'] ?? 0 );
				if ( $aid <= 0 || ! in_array( $aid, $allowed_ids, true ) ) {
					return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_woo_invalid_gallery_attachment', 'message' => sprintf( 'Attachment #%d does not belong to product #%d.', $aid, $post->ID ) ];
				}
				$alt = $this->guard->sanitize_seo_text( (string) ( $entry['alt_text'] ?? '' ), 180 );
				if ( '' === $alt ) {
					return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_empty_alt', 'message' => sprintf( 'alt_text for attachment #%d cannot be empty.', $aid ) ];
				}
				$new_map[ $aid ] = $alt;
			}
			ksort( $new_map );
			$old_alts = [];
			$new_alts = [];
			foreach ( $new_map as $aid => $new_alt ) {
				$old_alt = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
				if ( $old_alt !== $new_alt ) {
					$old_alts[] = [ 'attachment_id' => $aid, 'alt' => $old_alt ];
					$new_alts[] = [ 'attachment_id' => $aid, 'alt' => $new_alt ];
				}
			}
			if ( ! empty( $new_alts ) ) {
				$ops[] = [
					'field_key' => WooCommerce_Mutation_Handler::FIELD_GALLERY_ALTS,
					'old'       => (string) wp_json_encode( [ 'items' => $old_alts ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'new'       => (string) wp_json_encode( [ 'items' => $new_alts ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk'      => Guard::RISK_LOW,
				];
			}
		}

		$has_any_input = array_intersect(
			[ 'seo_title', 'seo_description', 'focus_keyword', 'canonical', 'global_unique_id', 'sku', 'brand_slug', 'short_description', 'product_description', 'gallery_alts' ],
			array_keys( $item )
		);
		if ( empty( $has_any_input ) ) {
			return [ 'outcome' => 'error', 'product_id' => $post->ID, 'code' => 'mcp_no_fields_provided', 'message' => 'No valid WooCommerce SEO fields provided.' ];
		}
		if ( empty( $ops ) ) {
			return [ 'outcome' => 'skipped', 'product_id' => $post->ID, 'reason' => 'unchanged' ];
		}

		if ( $dry_run ) {
			$would_stage = false;
			$changes     = [];
			foreach ( $ops as $op ) {
				$stg = $this->guard->should_stage_changes( $op['risk'], $post->ID );
				if ( $stg ) {
					$would_stage = true;
				}
				$changes[] = [ 'field_key' => $op['field_key'], 'mode' => $stg ? 'would_stage' : 'would_apply' ];
			}
			return [
				'outcome'    => $would_stage ? 'would_stage' : 'would_apply',
				'product_id' => $post->ID,
				'changes'    => $changes,
			];
		}

		$log_ids    = [];
		$changes    = [];
		$any_staged = false;
		$last_idx   = count( $ops ) - 1;

		foreach ( $ops as $idx => $op ) {
			$is_staging    = $this->guard->should_stage_changes( $op['risk'], $post->ID );
			$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, $op['field_key'], $op['new'] );
			$idem_for_row  = ( '' !== $item_idem_key && $idx === $last_idx ) ? $item_idem_key : '';

			if ( $is_staging ) {
				$any_staged = true;
				$log_ids[]  = $this->logger->record(
					'manage_bulk_operations',
					$post->ID,
					$op['field_key'],
					$op['old'],
					$op['new'],
					Audit_Logger::STATUS_PENDING,
					[
						'risk_level'      => $op['risk'],
						'batch_id'        => $batch_id,
						'snapshot_hash'   => $snapshot_hash,
						'idempotency_key' => $idem_for_row,
					]
				);
				$changes[]  = [ 'field_key' => $op['field_key'], 'status' => 'staged_for_approval' ];
			} else {
				$exec = $this->logger->execute_live_mutation(
					'manage_bulk_operations',
					$post->ID,
					$op['field_key'],
					$op['old'],
					$op['new'],
					[
						'risk_level'      => $op['risk'],
						'batch_id'        => $batch_id,
						'snapshot_hash'   => $snapshot_hash,
						'idempotency_key' => $idem_for_row,
					]
				);
				if ( is_wp_error( $exec ) ) {
					return [
						'outcome'    => 'error',
						'product_id' => $post->ID,
						'code'       => $exec->get_error_code(),
						'message'    => $exec->get_error_message(),
						'log_ids'    => $log_ids,
					];
				}
				$log_ids[] = $exec['log_id'];
				$changes[] = [ 'field_key' => $op['field_key'], 'status' => 'applied', 'verification' => $exec['verification'] ];
			}
		}

		return [
			'outcome'    => $any_staged ? 'staged' : 'applied',
			'product_id' => $post->ID,
			'log_ids'    => $log_ids,
			'changes'    => $changes,
		];
	}

	private function count_recent_link_inserts( int $post_id ): int {
		$cutoff = time() - 86400;
		$count  = 0;
		$tz     = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );

		foreach ( [ Audit_Logger::STATUS_APPLIED, Audit_Logger::STATUS_PENDING ] as $st ) {
			$rows = $this->logger->get_logs_for_post( $post_id, 50, $st );
			foreach ( $rows as $row ) {
				if ( 'link:insert' !== (string) ( $row['field_key'] ?? '' ) ) {
					continue;
				}
				$ts      = false;
				$raw_dt  = trim( (string) ( $row['created_at'] ?? '' ) );
				if ( '' !== $raw_dt ) {
					try {
						$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $raw_dt, $tz );
						if ( false === $dt ) {
							$dt = new DateTimeImmutable( $raw_dt, $tz );
						}
						$ts = $dt->getTimestamp();
					} catch ( Throwable $e ) {
						$ts = false;
					}
				}
				if ( false === $ts || $ts >= $cutoff ) {
					$count++;
				}
			}
		}

		return $count;
	}

	private function would_create_redirect_loop( string $norm_source, string $norm_target ): bool {
		$edges = [];
		foreach ( $this->redirect_adapter->get_active_redirects( 200 ) as $row ) {
			$raw_to = (string) ( $row['url_to'] ?? '' );
			if ( '' === trim( $raw_to ) ) {
				continue;
			}
			$to = Path_Normalizer::normalize_path( $raw_to );
			foreach ( (array) ( $row['patterns'] ?? [] ) as $pat ) {
				$clean_pat = trim( (string) $pat );
				if ( '' !== $clean_pat ) {
					$from           = Path_Normalizer::normalize_path( $clean_pat );
					$edges[ $from ] = $to;
				}
			}
		}
		$edges = array_merge( $edges, $this->dry_run_redirect_edges, $this->batch_redirect_edges );

		$cursor = $norm_target;
		for ( $hop = 0; $hop < 10; $hop++ ) {
			if ( ! isset( $edges[ $cursor ] ) ) {
				break;
			}
			$next = $edges[ $cursor ];
			if ( $next === $norm_source ) {
				return true;
			}
			$cursor = $next;
		}

		return false;
	}

	private function is_lock_stale( string $updated_at ): bool {
		$updated_at = trim( $updated_at );
		if ( '' === $updated_at ) {
			return true;
		}
		try {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $updated_at, $tz );
			if ( false === $dt ) {
				$dt = new DateTimeImmutable( $updated_at, $tz );
			}
			return ( time() - $dt->getTimestamp() ) >= self::LOCK_TTL_SECONDS;
		} catch ( Throwable $e ) {
			return true;
		}
	}

	private function get_job_row( string $batch_id ): ?array {
		global $wpdb;
		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id = %s LIMIT 1", sanitize_key( $batch_id ) ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	private function update_job_row( string $batch_id, array $data ): void {
		global $wpdb;
		$wpdb->update( $this->get_table_name(), $data, [ 'batch_id' => sanitize_key( $batch_id ) ] );
	}

	private function format_job_summary( array $job, bool $include_results ): array {
		$total     = (int) ( $job['total_items'] ?? 0 );
		$processed = (int) ( $job['processed_items'] ?? 0 );
		$out       = [
			'job_id'          => (int) ( $job['id'] ?? 0 ),
			'batch_id'        => (string) ( $job['batch_id'] ?? '' ),
			'job_type'        => (string) ( $job['job_type'] ?? '' ),
			'status'          => (string) ( $job['status'] ?? '' ),
			'client_id'       => (string) ( $job['client_id'] ?? '' ),
			'total_items'     => $total,
			'processed_items' => $processed,
			'remaining_items' => max( 0, $total - $processed ),
			'succeeded_items' => (int) ( $job['succeeded_items'] ?? 0 ),
			'skipped_items'   => (int) ( $job['skipped_items'] ?? 0 ),
			'failed_items'    => (int) ( $job['failed_items'] ?? 0 ),
			'created_at'      => (string) ( $job['created_at'] ?? '' ),
			'updated_at'      => (string) ( $job['updated_at'] ?? '' ),
		];

		if ( $include_results ) {
			$decoded        = json_decode( (string) ( $job['results_json'] ?? '[]' ), true );
			$out['results'] = is_array( $decoded ) ? $decoded : [];
		}

		return $out;
	}

	/**
	 * پاکسازی خودکار Jobهای نهایی‌شده (completed / cancelled) قدیمی‌تر از بازه نگهداری.
	 * Jobهای فعال یا متوقف‌شده (queued, running, stepping, paused) دست‌نخورده می‌مانند.
	 */
	public function prune_old_jobs( int $retention_days = 30 ): int {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return 0;
		}
		$retention_days = max( 1, min( 365, $retention_days ) );
		$cutoff         = function_exists( 'wp_date' )
			? (string) wp_date( 'Y-m-d H:i:s', time() - ( $retention_days * 86400 ) )
			: gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * 86400 ) );
		$table          = $this->get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE status IN ('completed', 'cancelled') AND updated_at < %s",
				$cutoff
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Irreversible bounded DB cleanup step (expired_transients, wc_expired_sessions, post_revisions, orphaned_postmeta).
	 *
	 * @param array<string, mixed> $item
	 * @return array<string, mixed>
	 */
	private function exec_bulk_db_cleanup_item( array $item, bool $dry_run ): array {
		global $wpdb;

		$target      = isset( $item['target'] ) && is_string( $item['target'] ) ? sanitize_key( $item['target'] ) : '';
		$batch_limit = max( 1, min( 500, (int) ( $item['batch_limit'] ?? 100 ) ) );
		$allowed     = [ 'expired_transients', 'wc_expired_sessions', 'post_revisions', 'orphaned_postmeta' ];
		if ( ! in_array( $target, $allowed, true ) ) {
			return [
				'outcome'    => 'error',
				'code'       => 'mcp_invalid_cleanup_target',
				'message'    => 'Invalid cleanup target. Use expired_transients, wc_expired_sessions, post_revisions, or orphaned_postmeta.',
				'reversible' => false,
			];
		}

		$now     = time();
		$matched = 0;
		$deleted = 0;

		if ( 'expired_transients' === $target ) {
			$like = $wpdb->esc_like( '_transient_timeout_' ) . '%';
			if ( $dry_run ) {
				$matched = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) > 0 AND CAST(option_value AS UNSIGNED) < %d",
						$like,
						$now
					)
				);
			} else {
				$timeout_names = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) > 0 AND CAST(option_value AS UNSIGNED) < %d LIMIT %d",
						$like,
						$now,
						$batch_limit
					)
				);
				$names_to_delete = [];
				if ( is_array( $timeout_names ) ) {
					foreach ( $timeout_names as $t_name ) {
						$t_name = (string) $t_name;
						if ( '' === $t_name ) {
							continue;
						}
						$names_to_delete[ $t_name ] = true;
						if ( str_starts_with( $t_name, '_transient_timeout_' ) ) {
							$names_to_delete[ '_transient_' . substr( $t_name, 19 ) ] = true;
						} elseif ( str_starts_with( $t_name, '_site_transient_timeout_' ) ) {
							$names_to_delete[ '_site_transient_' . substr( $t_name, 24 ) ] = true;
						}
					}
				}
				if ( ! empty( $names_to_delete ) ) {
					$delete_list  = array_keys( $names_to_delete );
					$placeholders = implode( ', ', array_fill( 0, count( $delete_list ), '%s' ) );
					$deleted      = (int) $wpdb->query(
						$wpdb->prepare(
							"DELETE FROM {$wpdb->options} WHERE option_name IN ({$placeholders})",
							...$delete_list
						)
					);
				}
			}
		} elseif ( 'wc_expired_sessions' === $target ) {
			$sess_table = $wpdb->prefix . 'woocommerce_sessions';
			$exists     = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sess_table ) ) === $sess_table;
			if ( $exists ) {
				if ( $dry_run ) {
					$matched = (int) $wpdb->get_var(
						$wpdb->prepare( "SELECT COUNT(*) FROM {$sess_table} WHERE session_expiry < %d", $now )
					);
				} else {
					$deleted = (int) $wpdb->query(
						$wpdb->prepare( "DELETE FROM {$sess_table} WHERE session_expiry < %d LIMIT %d", $now, $batch_limit )
					);
				}
			}
		} elseif ( 'post_revisions' === $target ) {
			if ( $dry_run ) {
				$matched = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
			} else {
				$rev_ids = $wpdb->get_col(
					$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' LIMIT %d", $batch_limit )
				);
				$rev_ids = array_values( array_filter( array_map( 'intval', is_array( $rev_ids ) ? $rev_ids : [] ), static fn( int $id ): bool => $id > 0 ) );
				if ( ! empty( $rev_ids ) ) {
					if ( function_exists( 'wp_delete_post_revision' ) ) {
						foreach ( $rev_ids as $rev_id ) {
							if ( wp_delete_post_revision( $rev_id ) ) {
								$deleted++;
							}
						}
					} else {
						$ids_csv = implode( ',', $rev_ids );
						$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$ids_csv})" );
						$deleted = (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$ids_csv})" );
					}
				}
			}
		} elseif ( 'orphaned_postmeta' === $target ) {
			if ( $dry_run ) {
				$matched = (int) $wpdb->get_var(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL"
				);
			} else {
				$meta_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT pm.meta_id FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL LIMIT %d",
						$batch_limit
					)
				);
				$meta_ids = array_values( array_filter( array_map( 'intval', is_array( $meta_ids ) ? $meta_ids : [] ), static fn( int $id ): bool => $id > 0 ) );
				if ( ! empty( $meta_ids ) ) {
					$ids_csv = implode( ',', $meta_ids );
					$deleted = (int) $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ({$ids_csv})" );
				}
			}
		}

		if ( ! $dry_run ) {
			$this->logger->record(
				'manage_bulk_operations',
				0,
				'db_cleanup:' . $target,
				'',
				(string) wp_json_encode( [ 'target' => $target, 'deleted_count' => $deleted, 'reversible' => false ] ),
				Audit_Logger::STATUS_APPLIED
			);
		}

		return [
			'outcome'       => $dry_run ? 'dry_run' : 'applied',
			'target'        => $target,
			'batch_limit'   => $batch_limit,
			'matched_count' => $dry_run ? $matched : $deleted,
			'deleted_count' => $deleted,
			'reversible'    => false,
		];
	}

	/**
	 * Resumable read-only broken link scan using Safe_HTTP_Probe.
	 *
	 * @param array<string, mixed> $item
	 * @return array<string, mixed>
	 */
	private function exec_bulk_broken_links_item( array $item ): array {
		$post_id  = (int) ( $item['post_id'] ?? 0 );
		$max_urls = max( 1, min( 10, (int) ( $item['max_urls'] ?? 5 ) ) );
		$post     = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return [
				'outcome' => 'error',
				'post_id' => $post_id,
				'code'    => $post->get_error_code(),
				'message' => $post->get_error_message(),
			];
		}

		$urls = [];
		$html = (string) ( $post->post_content ?? '' );
		if ( preg_match_all( '/href=["\'](https?:\/\/[^"\']+)["\']/i', $html, $m ) ) {
			foreach ( $m[1] as $u ) {
				$urls[ $u ] = true;
			}
		}
		$el_raw = (string) get_post_meta( $post_id, '_elementor_data', true );
		if ( '' !== $el_raw && preg_match_all( '/"(?:url|href)":"(https?:\\\\\/\\\\\/[^"]+)"/i', $el_raw, $em ) ) {
			foreach ( $em[1] as $u ) {
				$urls[ str_replace( '\\/', '/', $u ) ] = true;
			}
		}

		$target_urls      = array_slice( array_keys( $urls ), 0, $max_urls );
		$definite_broken  = [];
		$waf_challenged   = [];
		$transient_errors = [];
		$ok_count         = 0;

		foreach ( $target_urls as $u ) {
			$probe = Safe_HTTP_Probe::probe( $u, [ 'timeout' => 4, 'follow_redirects' => 2 ] );
			$code  = (int) ( $probe['http_status'] ?? 0 );
			$state = (string) ( $probe['state'] ?? '' );

			if ( in_array( $code, [ 404, 410 ], true ) ) {
				$definite_broken[] = [ 'url' => $u, 'http_status' => $code ];
			} elseif ( Safe_HTTP_Probe::STATE_WAF_CHALLENGED === $state ) {
				$waf_challenged[] = [ 'url' => $u, 'http_status' => $code, 'waf_signature' => $probe['waf_signature'] ?? '' ];
			} elseif ( $code >= 500 || in_array( $state, [ Safe_HTTP_Probe::STATE_NETWORK_ERROR, Safe_HTTP_Probe::STATE_LOOPBACK_BLOCKED ], true ) ) {
				$transient_errors[] = [ 'url' => $u, 'http_status' => $code, 'state' => $state ];
			} elseif ( ! empty( $probe['ok'] ) ) {
				$ok_count++;
			}
		}

		return [
			'outcome'          => 'applied',
			'post_id'          => $post_id,
			'urls_checked'     => count( $target_urls ),
			'ok_count'         => $ok_count,
			'definite_broken'  => $definite_broken,
			'waf_challenged'   => $waf_challenged,
			'transient_errors' => $transient_errors,
		];
	}

	/**
	 * Targeted oversized image resize job with optional .mcp-orig.{ext} backup.
	 *
	 * @param array<string, mixed> $item
	 * @return array<string, mixed>
	 */
	private function exec_bulk_media_resize_item( array $item, bool $dry_run ): array {
		$attachment_id     = (int) ( $item['attachment_id'] ?? 0 );
		$max_width         = max( 800, min( 2560, (int) ( $item['max_width'] ?? 1920 ) ) );
		$quality           = max( 60, min( 92, (int) ( $item['quality'] ?? 82 ) ) );
		$preserve_original = ! array_key_exists( 'preserve_original', $item ) || ! empty( $item['preserve_original'] );

		if ( $attachment_id <= 0 || ! function_exists( 'wp_attachment_is_image' ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return [
				'outcome'       => 'error',
				'attachment_id' => $attachment_id,
				'code'          => 'mcp_invalid_image_attachment',
				'message'       => 'Valid image attachment_id is required.',
			];
		}

		$file_path = function_exists( 'get_attached_file' ) ? (string) get_attached_file( $attachment_id ) : '';
		if ( '' === $file_path || ! file_exists( $file_path ) ) {
			return [
				'outcome'       => 'error',
				'attachment_id' => $attachment_id,
				'code'          => 'mcp_file_not_found',
				'message'       => 'Attachment file does not exist on disk.',
			];
		}

		$meta = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
		$meta = is_array( $meta ) ? $meta : [];
		$cur_w = (int) ( $meta['width'] ?? 0 );
		$cur_h = (int) ( $meta['height'] ?? 0 );
		$cur_b = (int) ( @filesize( $file_path ) ?: ( $meta['filesize'] ?? 0 ) );
		$cur_kb = round( $cur_b / 1024, 1 );
		$would_resize = $cur_w > $max_width;

		if ( $dry_run ) {
			return [
				'outcome'           => 'dry_run',
				'attachment_id'     => $attachment_id,
				'would_resize'      => $would_resize,
				'current_width'     => $cur_w,
				'current_height'    => $cur_h,
				'current_size_kb'   => $cur_kb,
				'target_max_width'  => $max_width,
				'preserve_original' => $preserve_original,
			];
		}

		if ( ! $would_resize && $cur_w > 0 ) {
			return [
				'outcome'        => 'skipped',
				'attachment_id'  => $attachment_id,
				'reason'         => 'already_within_max_width',
				'current_width'  => $cur_w,
				'target_max_width' => $max_width,
			];
		}

		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			return [
				'outcome'       => 'error',
				'attachment_id' => $attachment_id,
				'code'          => 'mcp_image_editor_unavailable',
				'message'       => 'WordPress wp_get_image_editor() is not available on this host.',
			];
		}

		$editor = wp_get_image_editor( $file_path );
		if ( is_wp_error( $editor ) ) {
			return [
				'outcome'       => 'error',
				'attachment_id' => $attachment_id,
				'code'          => 'mcp_image_editor_unavailable',
				'message'       => $editor->get_error_message(),
			];
		}

		$backup_path = '';
		if ( $preserve_original ) {
			$info        = pathinfo( $file_path );
			$ext         = isset( $info['extension'] ) ? '.' . $info['extension'] : '';
			$backup_path = ( $info['dirname'] ?? '' ) . DIRECTORY_SEPARATOR . ( $info['filename'] ?? 'image' ) . '.mcp-orig' . $ext;
			if ( ! file_exists( $backup_path ) ) {
				@copy( $file_path, $backup_path );
			}
		}

		if ( method_exists( $editor, 'set_quality' ) ) {
			$editor->set_quality( $quality );
		}
		$resized = $editor->resize( $max_width, null, false );
		if ( is_wp_error( $resized ) ) {
			return [
				'outcome'       => 'error',
				'attachment_id' => $attachment_id,
				'code'          => $resized->get_error_code(),
				'message'       => $resized->get_error_message(),
			];
		}

		$saved = $editor->save( $file_path );
		if ( is_wp_error( $saved ) ) {
			return [
				'outcome'       => 'error',
				'attachment_id' => $attachment_id,
				'code'          => $saved->get_error_code(),
				'message'       => $saved->get_error_message(),
			];
		}

		$new_w = (int) ( $saved['width'] ?? $max_width );
		$new_h = (int) ( $saved['height'] ?? $cur_h );
		$new_b = (int) ( @filesize( $file_path ) ?: $cur_b );

		$old_meta         = $meta;
		$meta['width']    = $new_w;
		$meta['height']   = $new_h;
		$meta['filesize'] = $new_b;
		update_post_meta( $attachment_id, '_wp_attachment_metadata', $meta );

		$this->logger->record(
			'manage_bulk_operations',
			$attachment_id,
			'media:resize',
			(string) wp_json_encode( [ 'width' => $old_meta['width'] ?? $cur_w, 'height' => $old_meta['height'] ?? $cur_h, 'filesize' => $cur_b ] ),
			(string) wp_json_encode( [ 'width' => $new_w, 'height' => $new_h, 'filesize' => $new_b, 'backup_path' => $backup_path ] ),
			Audit_Logger::STATUS_APPLIED
		);

		return [
			'outcome'       => 'applied',
			'attachment_id' => $attachment_id,
			'old_width'     => $cur_w,
			'new_width'     => $new_w,
			'new_height'    => $new_h,
			'old_size_kb'   => $cur_kb,
			'new_size_kb'   => round( $new_b / 1024, 1 ),
			'backup_path'   => $backup_path,
		];
	}
}
