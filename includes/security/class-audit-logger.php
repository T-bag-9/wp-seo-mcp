<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Error;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Mutations\Classic_HTML_Mutation_Handler;
use WP_SEO_MCP\Mutations\Controls_Mutation_Handler;
use WP_SEO_MCP\Mutations\Custom_Text_Mutation_Handler;
use WP_SEO_MCP\Mutations\Elementor_Mutation_Handler;
use WP_SEO_MCP\Mutations\Gutenberg_Mutation_Handler;
use WP_SEO_MCP\Mutations\Link_Redirect_Mutation_Handler;
use WP_SEO_MCP\Mutations\Meta_Mutation_Handler;
use WP_SEO_MCP\Mutations\Mutation_Bus;
use WP_SEO_MCP\Mutations\Performance_Mutation_Handler;
use WP_SEO_MCP\Mutations\Post_Core_Mutation_Handler;
use WP_SEO_MCP\Mutations\Schema_Site_Mutation_Handler;
use WP_SEO_MCP\Mutations\WooCommerce_Mutation_Handler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Audit_Logger {

	public const STATUS_PENDING        = 'pending';
	public const STATUS_APPLYING       = 'applying';
	public const STATUS_APPLIED        = 'applied';
	public const STATUS_APPLY_MISMATCH = 'apply_mismatch';
	public const STATUS_REVERTING      = 'reverting';
	public const STATUS_REVERTED       = 'reverted';
	public const STATUS_REJECTED       = 'rejected';
	public const LOCK_TTL_SECONDS      = 120;

	private SEO_Adapter_Interface $adapter;
	private ?Auth $auth;
	private Redirect_Adapter_Interface $redirect_adapter;
	private Mutation_Bus $bus;
	private ?array $last_verification = null;

	public function __construct(
		SEO_Adapter_Interface $adapter,
		?Auth $auth = null,
		?Redirect_Adapter_Interface $redirect_adapter = null,
		?Mutation_Bus $bus = null
	) {
		$this->adapter          = $adapter;
		$this->auth             = $auth;
		$this->redirect_adapter = $redirect_adapter ?? Null_Redirect_Adapter::detect_active_redirect_adapter();
		$this->bus              = $bus ?? new Mutation_Bus(
			[
				new Meta_Mutation_Handler( $this->adapter ),
				new Controls_Mutation_Handler( $this->adapter ),
				new Elementor_Mutation_Handler(),
				new Gutenberg_Mutation_Handler(),
				new Classic_HTML_Mutation_Handler(),
				new Post_Core_Mutation_Handler(),
				new Custom_Text_Mutation_Handler( $this->adapter ),
				new Schema_Site_Mutation_Handler(),
				new Link_Redirect_Mutation_Handler( $this->redirect_adapter, $this->adapter, $this->auth ),
				new WooCommerce_Mutation_Handler( $this->adapter ),
				new Performance_Mutation_Handler(), new \WP_SEO_MCP\Mutations\Media_Mutation_Handler(),
			]
		);
	}

	public function get_mutation_bus(): Mutation_Bus { return $this->bus; }
	public function get_last_verification(): ?array { return $this->last_verification; }
	public function verify_mutation( int $post_id, string $field_key, string $expected_new_value, ?string $pre_apply_hash = null ): array { return $this->last_verification = $this->bus->verify_applied( $post_id, $field_key, $expected_new_value, $pre_apply_hash ); }
	/** @param array<string, mixed> $meta @return array{log_id: int, latest_old: string, verification: array<string, mixed>}|WP_Error */
	public function execute_live_mutation( string $tool_name, int $post_id, string $field_key, string $old_value, string $new_value, array $meta = [] ) {
		$this->last_verification = null;
		$pre_hash                = ( isset( $meta['snapshot_hash'] ) && is_string( $meta['snapshot_hash'] ) && '' !== $meta['snapshot_hash'] ) ? $meta['snapshot_hash'] : $this->compute_live_snapshot_hash( $post_id, $field_key, $new_value );
		$latest_old              = $this->bus->apply( $post_id, $field_key, $old_value, $new_value );
		if ( is_wp_error( $latest_old ) ) { return $latest_old; }
		$verification = $this->verify_mutation( $post_id, $field_key, $new_value, $pre_hash );
		$log_id       = $this->record( $tool_name, $post_id, $field_key, (string) $latest_old, $new_value, self::STATUS_APPLIED, array_merge( $meta, [ 'snapshot_hash' => $pre_hash ] ) );
		if ( 'mismatch' === ( $verification['status'] ?? '' ) ) { do_action( 'wp_seo_mcp_write_verification_mismatch', $post_id, $field_key, $log_id, $verification ); }
		return [ 'log_id' => $log_id, 'latest_old' => (string) $latest_old, 'verification' => $verification ];
	}

	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'seo_mcp_logs';
	}

	public function record(
		string $tool_name,
		int $post_id,
		string $field_key,
		string $old_value,
		string $new_value,
		string $status = self::STATUS_APPLIED,
		array $meta = []
	): int {
		global $wpdb;

		$clean_status = sanitize_key( $status );
		$client_id    = isset( $meta['client_id'] ) && is_string( $meta['client_id'] )
			? sanitize_key( $meta['client_id'] )
			: ( $this->auth ? sanitize_key( $this->auth->get_current_client_id() ) : '' );
		$client_id    = substr( $client_id, 0, 64 );

		$risk_level = isset( $meta['risk_level'] ) && is_string( $meta['risk_level'] )
			? sanitize_key( $meta['risk_level'] )
			: 'medium';
		if ( ! in_array( $risk_level, [ 'low', 'medium', 'high' ], true ) ) {
			$risk_level = 'medium';
		}

		$snapshot_hash = isset( $meta['snapshot_hash'] ) && is_string( $meta['snapshot_hash'] )
			? sanitize_text_field( $meta['snapshot_hash'] )
			: '';

		if ( '' === $snapshot_hash ) {
			$snapshot_hash = self::STATUS_PENDING === $clean_status
				? $this->compute_live_snapshot_hash( $post_id, $field_key, $new_value )
				: hash( 'sha256', $old_value );
		}

		$batch_id        = isset( $meta['batch_id'] ) && is_string( $meta['batch_id'] )
			? substr( sanitize_key( $meta['batch_id'] ), 0, 64 )
			: '';
		$idempotency_key = isset( $meta['idempotency_key'] ) && is_string( $meta['idempotency_key'] )
			? substr( sanitize_text_field( trim( $meta['idempotency_key'] ) ), 0, 64 )
			: '';

		$data = [
			'created_at'      => current_time( 'mysql' ),
			'user_id'         => get_current_user_id(),
			'client_id'       => $client_id,
			'tool_name'       => sanitize_key( $tool_name ),
			'post_id'         => $post_id,
			'field_key'       => sanitize_text_field( $field_key ),
			'old_value'       => $old_value,
			'new_value'       => $new_value,
			'risk_level'      => $risk_level,
			'snapshot_hash'   => substr( $snapshot_hash, 0, 64 ),
			'status'          => $clean_status,
			'batch_id'        => $batch_id,
			'idempotency_key' => $idempotency_key,
			'approved_by'     => 0,
		];
		$formats = [ '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' ];

		if ( self::STATUS_PENDING === $clean_status ) {
			$ttl_days           = isset( $meta['ttl_days'] ) ? max( 1, (int) $meta['ttl_days'] ) : 7;
			$data['expires_at'] = $this->format_site_datetime( time() + ( $ttl_days * 86400 ) );
			$formats[]          = '%s';
		}

		$wpdb->insert( $this->get_table_name(), $data, $formats );
		$insert_id = (int) $wpdb->insert_id;

		if ( self::STATUS_APPLIED === $clean_status && $post_id > 0 && '' === $batch_id ) {
			do_action( 'wp_seo_mcp_mutation_applied', $post_id, $field_key, $insert_id );
		} elseif ( self::STATUS_PENDING === $clean_status ) {
			do_action( 'wp_seo_mcp_mutation_staged', $post_id, $field_key, $insert_id, $risk_level, $batch_id );
		}

		return $insert_id;
	}

	public function find_by_idempotency_key( string $key ): ?array {
		global $wpdb;

		$clean_key = substr( sanitize_text_field( trim( $key ) ), 0, 64 );
		if ( '' === $clean_key ) {
			return null;
		}

		$table = $this->get_table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE idempotency_key = %s AND status NOT IN ('rejected', 'reverted') ORDER BY id DESC LIMIT 1",
				$clean_key
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	public function get_log( int $log_id ): ?array {
		global $wpdb;

		$table = $this->get_table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $log_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	public function get_logs( int $limit = 50, string $status = '', int $offset = 0 ): array {
		global $wpdb;

		$table  = $this->get_table_name();
		$limit  = max( 1, min( 200, $limit ) );
		$offset = max( 0, $offset );
		$sql    = '' !== $status
			? $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d", sanitize_key( $status ), $limit, $offset )
			: $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset );
		$rows   = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	public function get_logs_for_post( int $post_id, int $limit = 20, string $status = self::STATUS_APPLIED ): array {
		global $wpdb;

		$table = $this->get_table_name();
		$limit = max( 1, min( 100, $limit ) );
		$sql   = '' !== $status
			? $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d AND status = %s ORDER BY id DESC LIMIT %d", $post_id, sanitize_key( $status ), $limit )
			: $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d ORDER BY id DESC LIMIT %d", $post_id, $limit );
		$rows  = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	public function get_logs_by_batch( string $batch_id, string $status = '' ): array {
		global $wpdb;
		$clean_batch = sanitize_key( $batch_id );
		if ( '' === $clean_batch ) {
			return [];
		}
		$table = $this->get_table_name();
		$sql   = '' !== $status
			? $wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id = %s AND status = %s ORDER BY id DESC LIMIT 500", $clean_batch, sanitize_key( $status ) )
			: $wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id = %s ORDER BY id DESC LIMIT 500", $clean_batch );
		$rows  = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	public function approve_batch( string $batch_id ): array {
		$ids             = array_map( static fn( array $r ): int => (int) ( $r['id'] ?? 0 ), array_reverse( $this->get_logs_by_batch( $batch_id, self::STATUS_PENDING ) ) );
		$res             = $this->bulk_apply_staged( $ids );
		$res['batch_id'] = sanitize_key( $batch_id );
		return $res;
	}

	public function reject_batch( string $batch_id ): array {
		$ids             = array_map( static fn( array $r ): int => (int) ( $r['id'] ?? 0 ), $this->get_logs_by_batch( $batch_id, self::STATUS_PENDING ) );
		$res             = $this->bulk_reject_staged( $ids );
		$res['batch_id'] = sanitize_key( $batch_id );
		return $res;
	}

	public function rollback_batch( string $batch_id, bool $force = false ): array {
		$clean_batch = sanitize_key( $batch_id );
		$rows        = $this->get_logs_by_batch( $clean_batch, self::STATUS_APPLIED );
		$reverted    = [];
		$conflicts   = 0;
		$failed      = 0;
		$errors      = [];
		foreach ( $rows as $row ) {
			$id = (int) ( $row['id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			$res = $this->rollback( $id, $force );
			if ( is_wp_error( $res ) ) {
				$code = $res->get_error_code();
				'mcp_rollback_conflict' === $code ? $conflicts++ : $failed++;
				$errors[ $id ] = [ 'code' => $code, 'message' => $res->get_error_message() ];
			} else {
				$reverted[] = $id;
			}
		}
		return [ 'batch_id' => $clean_batch, 'total' => count( $rows ), 'reverted_count' => count( $reverted ), 'conflict_count' => $conflicts, 'failed_count' => $failed, 'reverted_ids' => $reverted, 'errors' => $errors ];
	}

	/** @return bool|WP_Error */
	public function apply_staged( int $log_id, bool $strict_verify = false ) {
		global $wpdb;
		if ( 'read_only' === (string) ( \WP_SEO_MCP\get_settings()['execution_mode'] ?? 'read_only' ) ) { return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Applying staged changes is blocked.' ); }

		$this->last_verification = null;
		$log                     = $this->get_log( $log_id );
		if ( ! $log ) {
			return new WP_Error( 'mcp_log_not_found', 'Log entry not found.' );
		}

		$is_stale_lock = ( self::STATUS_APPLYING === $log['status'] && $this->is_locked_at_stale( isset( $log['locked_at'] ) ? (string) $log['locked_at'] : null ) );
		if ( self::STATUS_APPLYING === $log['status'] && ! $is_stale_lock ) {
			return new WP_Error( 'mcp_concurrent_mutation', 'This change is already being processed by another request.' );
		}
		if ( self::STATUS_PENDING !== $log['status'] && ! $is_stale_lock ) {
			return new WP_Error( 'mcp_log_not_pending', 'Only pending changes can be applied.' );
		}

		$expires_at = isset( $log['expires_at'] ) ? trim( (string) $log['expires_at'] ) : '';
		if ( '' !== $expires_at && $this->is_datetime_expired( $expires_at ) ) {
			return new WP_Error( 'mcp_approval_expired', 'This pending change has expired. Re-run the tool to create a fresh proposal.' );
		}

		$post_id   = (int) $log['post_id'];
		$field_key = (string) $log['field_key'];

		if ( $this->is_log_stale( $log ) ) {
			return new WP_Error( 'mcp_stale_snapshot', 'Target state changed after this item was staged. Re-run the tool to generate a fresh proposal.' );
		}

		$handler = $this->bus->resolve( $field_key );
		if ( null === $handler ) {
			return new WP_Error( 'mcp_unsupported_field_key', sprintf( 'No mutation handler registered for field_key "%s".', $field_key ) );
		}

		$cap_check = $this->bus->assert_capability( $handler, $post_id, $field_key );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		$lock_res = $this->acquire_log_lock( $log_id, self::STATUS_PENDING, self::STATUS_APPLYING );
		if ( is_wp_error( $lock_res ) ) {
			return $lock_res;
		}
		$post_tok = $post_id > 0 ? Atomic_Lock::acquire( 'wp_seo_mcp_post_mut_' . $post_id, Atomic_Lock::LOCK_TTL_SECONDS, 1500 ) : '';
		if ( null === $post_tok ) {
			$this->release_log_lock( $log_id, self::STATUS_PENDING, self::STATUS_APPLYING );
			return new WP_Error( 'mcp_concurrent_mutation', 'Another mutation is currently in progress for this post. Please retry shortly.' );
		}
		$table     = $this->get_table_name();
		$committed = false;
		try {
			$pre_hash   = $this->compute_live_snapshot_hash( $post_id, $field_key, (string) $log['new_value'] );
			$latest_old = $this->bus->apply( $post_id, $field_key, (string) $log['old_value'], (string) $log['new_value'] );
			if ( is_wp_error( $latest_old ) ) {
				return $latest_old;
			}

			$verification            = $this->bus->verify_applied( $post_id, $field_key, (string) $log['new_value'], $pre_hash );
			$this->last_verification = $verification;

			if ( 'mismatch' === ( $verification['status'] ?? '' ) ) {
				do_action( 'wp_seo_mcp_write_verification_mismatch', $post_id, $field_key, $log_id, $verification );
				if ( $strict_verify ) {
					$comp_res    = $this->bus->rollback( $post_id, $field_key, (string) $latest_old, (string) $log['new_value'], false );
					$compensated = ( true === $comp_res && 'verified' === ( $this->bus->verify_applied( $post_id, $field_key, (string) $latest_old )['status'] ?? '' ) );
					if ( $compensated ) {
						return new WP_Error( 'mcp_write_verification_failed', sprintf( 'Read-after-write verification mismatch for "%s" on post #%d; original state restored.', $field_key, $post_id ), [ 'verification' => $verification, 'compensated' => true, 'log_status' => self::STATUS_PENDING ] );
					}
					$wpdb->update( $table, [ 'old_value' => (string) $latest_old, 'status' => self::STATUS_APPLY_MISMATCH, 'approved_by' => get_current_user_id(), 'approved_at' => current_time( 'mysql' ), 'locked_at' => null ], [ 'id' => $log_id ], [ '%s', '%s', '%d', '%s', '%s' ], [ '%d' ] );
					$committed = true;
					return new WP_Error( 'mcp_write_verification_failed', sprintf( 'Read-after-write verification mismatch for "%s" on post #%d. Marked as apply_mismatch for human review.', $field_key, $post_id ), [ 'verification' => $verification, 'compensated' => false, 'log_status' => self::STATUS_APPLY_MISMATCH, 'requires_human_review' => true ] );
				}
			}

			$wpdb->update( $table, [ 'old_value' => (string) $latest_old, 'status' => self::STATUS_APPLIED, 'approved_by' => get_current_user_id(), 'approved_at' => current_time( 'mysql' ), 'locked_at' => null ], [ 'id' => $log_id ], [ '%s', '%s', '%d', '%s', '%s' ], [ '%d' ] );
			$committed = true;
			if ( $post_id > 0 ) {
				do_action( 'wp_seo_mcp_mutation_applied', $post_id, $field_key, $log_id );
			}
			return true;
		} catch ( Throwable $e ) {
			return new WP_Error( 'mcp_apply_exception', $e->getMessage() );
		} finally {
			if ( is_string( $post_tok ) && '' !== $post_tok ) { Atomic_Lock::release( 'wp_seo_mcp_post_mut_' . $post_id, $post_tok ); }
			if ( ! $committed ) { $this->release_log_lock( $log_id, self::STATUS_PENDING, self::STATUS_APPLYING ); }
		}
	}

	/** @param int[] $log_ids */
	public function bulk_apply_staged( array $log_ids ): array { return $this->bulk_transition( $log_ids, [ $this, 'apply_staged' ], true ); }

	/** @param int[] $log_ids */
	public function bulk_reject_staged( array $log_ids ): array { return $this->bulk_transition( $log_ids, [ $this, 'reject_staged' ], false ); }

	/** @param int[] $log_ids */
	private function bulk_transition( array $log_ids, callable $action, bool $collect_verifications = false ): array {
		$ids            = array_values( array_unique( array_filter( array_map( 'intval', $log_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$succeeded      = [];
		$errors         = [];
		$verifications  = [];
		$mismatch_count = 0;
		foreach ( $ids as $id ) {
			$res = $action( $id );
			if ( is_wp_error( $res ) ) {
				$errors[ $id ] = [ 'code' => $res->get_error_code(), 'message' => $res->get_error_message() ];
			} else {
				$succeeded[] = $id;
				if ( $collect_verifications && is_array( $this->last_verification ) ) {
					$verifications[ $id ] = $this->last_verification;
					if ( 'mismatch' === ( $this->last_verification['status'] ?? '' ) ) {
						$mismatch_count++;
					}
				}
			}
		}
		$out = [ 'total' => count( $ids ), 'success_count' => count( $succeeded ), 'failed_count' => count( $errors ), 'succeeded_ids' => $succeeded, 'errors' => $errors ];
		if ( $collect_verifications ) {
			$out['verifications']               = $verifications;
			$out['verification_warnings_count'] = $mismatch_count;
		}
		return $out;
	}

	public function prune_old_logs( int $retention_days = 90 ): int {
		global $wpdb;
		$cutoff = $this->format_site_datetime( time() - ( max( 1, $retention_days ) * 86400 ) );
		$table  = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status IN ('applied', 'rejected', 'reverted') AND created_at < %s", $cutoff ) );
		return false === $deleted ? 0 : (int) $deleted;
	}

	public function compute_live_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		return $this->bus->compute_snapshot_hash( $post_id, $field_key, $new_value_raw );
	}

	public function is_log_stale( array $log ): bool {
		$stored_hash = isset( $log['snapshot_hash'] ) ? trim( (string) $log['snapshot_hash'] ) : '';
		if ( '' === $stored_hash ) {
			return false;
		}
		$live_hash = $this->compute_live_snapshot_hash( (int) ( $log['post_id'] ?? 0 ), (string) ( $log['field_key'] ?? '' ), (string) ( $log['new_value'] ?? '' ) );
		return ! hash_equals( $stored_hash, $live_hash );
	}

	public function reject_stale_pending( int $limit = 100 ): array {
		$stale_ids = [];
		foreach ( $this->get_logs( max( 1, min( 200, $limit ) ), self::STATUS_PENDING ) as $row ) {
			if ( $this->is_log_stale( $row ) && (int) ( $row['id'] ?? 0 ) > 0 ) {
				$stale_ids[] = (int) $row['id'];
			}
		}
		$res = empty( $stale_ids ) ? [ 'total' => 0, 'success_count' => 0, 'failed_count' => 0, 'succeeded_ids' => [], 'errors' => [] ] : $this->bulk_reject_staged( $stale_ids );
		$res['stale_count'] = count( $stale_ids );
		return $res;
	}

	/** @return bool|WP_Error */
	public function reject_staged( int $log_id ) {
		$log = $this->get_log( $log_id );
		if ( ! $log || self::STATUS_PENDING !== $log['status'] ) {
			return new WP_Error( 'mcp_log_not_pending', 'Pending log entry not found.' );
		}
		global $wpdb;
		$wpdb->update( $this->get_table_name(), [ 'status' => self::STATUS_REJECTED ], [ 'id' => $log_id ], [ '%s' ], [ '%d' ] );
		return true;
	}

	/** @return bool|WP_Error */
	public function rollback( int $log_id, bool $force = false ) {
		global $wpdb;

		$log = $this->get_log( $log_id );
		if ( ! $log ) {
			return new WP_Error( 'mcp_log_not_found', 'Log entry not found.' );
		}

		$is_stale_lock = ( self::STATUS_REVERTING === $log['status'] && $this->is_locked_at_stale( isset( $log['locked_at'] ) ? (string) $log['locked_at'] : null ) );
		if ( self::STATUS_REVERTING === $log['status'] && ! $is_stale_lock ) {
			return new WP_Error( 'mcp_concurrent_mutation', 'This change is already being processed by another request.' );
		}
		$is_reversible_status = in_array( (string) $log['status'], [ self::STATUS_APPLIED, self::STATUS_APPLY_MISMATCH ], true );
		if ( ! $is_reversible_status && ! $is_stale_lock ) {
			return new WP_Error( 'mcp_log_not_applied', 'Only applied or apply_mismatch changes can be rolled back.' );
		}

		$post_id   = (int) $log['post_id'];
		$field_key = (string) $log['field_key'];

		$handler = $this->bus->resolve( $field_key );
		if ( null === $handler ) {
			return new WP_Error( 'mcp_unsupported_field_key', sprintf( 'No mutation handler registered for field_key "%s".', $field_key ) );
		}

		$cap_check = $this->bus->assert_capability( $handler, $post_id, $field_key );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		$base_status = self::STATUS_APPLY_MISMATCH === $log['status'] ? self::STATUS_APPLY_MISMATCH : self::STATUS_APPLIED;
		$lock_res    = $this->acquire_log_lock( $log_id, $base_status, self::STATUS_REVERTING );
		if ( is_wp_error( $lock_res ) ) {
			return $lock_res;
		}
		$post_tok = $post_id > 0 ? Atomic_Lock::acquire( 'wp_seo_mcp_post_mut_' . $post_id, Atomic_Lock::LOCK_TTL_SECONDS, 1500 ) : '';
		if ( null === $post_tok ) {
			$this->release_log_lock( $log_id, $base_status, self::STATUS_REVERTING );
			return new WP_Error( 'mcp_concurrent_mutation', 'Another mutation is currently in progress for this post. Please retry shortly.' );
		}
		$table     = $this->get_table_name();
		$committed = false;
		try {
			$ok = $this->bus->rollback( $post_id, $field_key, (string) $log['old_value'], (string) $log['new_value'], $force );
			if ( is_wp_error( $ok ) ) { return $ok; }
			if ( ! $ok ) { return new WP_Error( 'mcp_rollback_failed', 'Failed to restore previous value.' ); }
			$wpdb->update( $table, [ 'status' => self::STATUS_REVERTED, 'locked_at' => null ], [ 'id' => $log_id ], [ '%s', '%s' ], [ '%d' ] );
			$committed = true;
			return true;
		} catch ( Throwable $e ) {
			return new WP_Error( 'mcp_rollback_exception', $e->getMessage() );
		} finally {
			if ( is_string( $post_tok ) && '' !== $post_tok ) { Atomic_Lock::release( 'wp_seo_mcp_post_mut_' . $post_id, $post_tok ); }
			if ( ! $committed ) { $this->release_log_lock( $log_id, $base_status, self::STATUS_REVERTING ); }
		}
	}

	// =========================================================================
	// Backwards-Compatible Public Wrappers for Tools & Tests
	// =========================================================================
	public function insert_redirect( array $payload ) { return $this->redirect_adapter->insert_redirect( $payload ); }
	public function insert_rank_math_redirect( array $payload ) { return $this->insert_redirect( $payload ); }
	public function read_elementor_widget_state( int $post_id, string $widget_id, string $preferred_field = '' ): ?array { return Elementor_DOM_Helper::read_widget_state( $post_id, $widget_id, $preferred_field ); }
	public function update_elementor_widget_text( int $post_id, array $payload ): bool { return Elementor_DOM_Helper::update_widget_text( $post_id, $payload ); }
	public function update_elementor_widget_link( int $post_id, array $payload ): bool { return Elementor_DOM_Helper::update_widget_link( $post_id, $payload ); }
	public function read_robots_control( int $post_id ): array { return $this->adapter->get_robots( $post_id ); }
	public function write_robots_control( int $post_id, array $directives ): bool { return $this->adapter->update_robots( $post_id, $directives ); }
	public function read_social_control( int $post_id ): array { return $this->adapter->get_social( $post_id ); }
	public function write_social_control( int $post_id, array $payload ): bool { return $this->adapter->update_social( $post_id, $payload ); }
	public function read_featured_image_control( int $post_id ): string { return (string) (int) get_post_meta( $post_id, '_thumbnail_id', true ); }
	public function write_featured_image_control( int $post_id, string $attachment_id_str ): bool {
		$aid = (int) $attachment_id_str;
		if ( $aid <= 0 ) {
			delete_post_meta( $post_id, '_thumbnail_id' );
			clean_post_cache( $post_id );
			return true;
		}
		if ( (int) get_post_meta( $post_id, '_thumbnail_id', true ) === $aid ) {
			return true;
		}
		$saved = update_post_meta( $post_id, '_thumbnail_id', $aid );
		clean_post_cache( $post_id );
		return false !== $saved;
	}
	public function read_taxonomy_seo( int $term_id, string $taxonomy ): ?array { return $this->adapter->get_term_seo( $term_id, $taxonomy ); }
	public function write_taxonomy_seo( int $term_id, array $payload ): bool {
		$taxonomy = sanitize_key( (string) ( $payload['taxonomy'] ?? '' ) );
		return '' !== $taxonomy && $this->adapter->update_term_seo( $term_id, $taxonomy, $payload );
	}

	/**
	 * کسب قفل اتمیک روی ردیف لاگ با ستون locked_at در یک کوئری SQL.
	 *
	 * @return bool|WP_Error
	 */
	private function acquire_log_lock( int $log_id, string $base_status, string $lock_status ) {
		global $wpdb;
		$table        = $this->get_table_name();
		$now_utc      = gmdate( 'Y-m-d H:i:s' );
		$stale_cutoff = gmdate( 'Y-m-d H:i:s', time() - self::LOCK_TTL_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, locked_at = %s WHERE id = %d AND ( status = %s OR ( status = %s AND locked_at IS NOT NULL AND locked_at <= %s ) )", $lock_status, $now_utc, $log_id, $base_status, $lock_status, $stale_cutoff ) );
		if ( 1 !== $updated ) {
			return new WP_Error( 'mcp_concurrent_mutation', 'This change is already being processed by another request.' );
		}
		return true;
	}

	private function release_log_lock( int $log_id, string $base_status, string $lock_status ): void {
		global $wpdb;
		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, locked_at = NULL WHERE id = %d AND status = %s", $base_status, $log_id, $lock_status ) );
	}

	private function is_locked_at_stale( ?string $locked_at ): bool {
		$raw = is_string( $locked_at ) ? trim( $locked_at ) : '';
		if ( '' === $raw ) {
			return false;
		}
		try {
			$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $raw, new DateTimeZone( 'UTC' ) );
			return false === $dt || ( time() - $dt->getTimestamp() ) >= self::LOCK_TTL_SECONDS;
		} catch ( Throwable $e ) {
			return false;
		}
	}

	private function format_site_datetime( int $timestamp ): string {
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( 'Y-m-d H:i:s', $timestamp );
		}
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	private function is_datetime_expired( string $datetime ): bool {
		try {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
			$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $datetime, $tz );
			if ( false === $dt ) {
				$dt = new DateTimeImmutable( $datetime, $tz );
			}
			return $dt->getTimestamp() <= time();
		} catch ( Throwable $e ) {
			return true;
		}
	}
}
