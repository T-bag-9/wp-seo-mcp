<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Bulk_Operations {

	private Guard $guard;
	private Bulk_Job_Runner $runner;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Bulk_Job_Runner $runner, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->runner = $runner;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'manage_bulk_operations',
			'Create, step-execute, pause, resume, inspect, or batch-rollback safe bulk SEO jobs (bulk_meta, bulk_media_alt, bulk_alt_sync, bulk_redirects, bulk_internal_links, bulk_woo_products, bulk_db_cleanup, bulk_broken_links, bulk_media_resize) with per-item error isolation and dry-run simulation.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'          => [
						'type'        => 'string',
						'enum'        => [
							'create_job',
							'run_step',
							'get_status',
							'list_jobs',
							'pause_job',
							'resume_job',
							'cancel_job',
							'rollback_batch',
						],
						'description' => 'Bulk job lifecycle or batch rollback operation.',
					],
					'job_type'        => [
						'type'        => 'string',
						'enum'        => Bulk_Job_Runner::ALLOWED_JOB_TYPES,
						'description' => 'Required for action=create_job.',
					],
					'items'           => [
						'type'        => 'array',
						'items'       => [ 'type' => 'object' ],
						'description' => 'Array of up to 50 operation item objects for action=create_job.',
					],
					'dry_run'         => [
						'type'        => 'boolean',
						'description' => 'Simulate changes without writing to database or logs (for create_job).',
					],
					'idempotency_key' => [
						'type'        => 'string',
						'description' => 'Optional client-supplied idempotency key to prevent duplicate job creation on retries (for create_job).',
					],
					'batch_id'        => [
						'type'        => 'string',
						'description' => 'Target batch_id for run_step, get_status, pause_job, resume_job, cancel_job, or rollback_batch.',
					],
					'step_size'       => [
						'type'        => 'integer',
						'description' => 'Items to process in this step (1..15, default 5) for action=run_step.',
					],
					'include_results' => [
						'type'        => 'boolean',
						'description' => 'Include per-item results array in get_status (default true).',
					],
					'limit'           => [
						'type'        => 'integer',
						'description' => 'Max jobs to return in list_jobs (1..50, default 20).',
					],
					'status'          => [
						'type'        => 'string',
						'description' => 'Optional status filter for list_jobs.',
					],
					'force'           => [
						'type'        => 'boolean',
						'description' => 'Force batch rollback even if live values changed manually (for rollback_batch).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => false,
				'openWorldHint'   => false,
			],
			'read_only'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		if ( ! $this->guard->is_token_authenticated() && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'mcp_capability_denied',
				'Administrator (manage_options) capability is required for bulk operations.',
				[ 'status' => 403 ]
			);
		}

		$action   = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';
		$batch_id = isset( $args['batch_id'] ) && is_string( $args['batch_id'] ) ? sanitize_key( $args['batch_id'] ) : '';

		switch ( $action ) {
			case 'create_job':
				$job_type        = isset( $args['job_type'] ) && is_string( $args['job_type'] ) ? $args['job_type'] : '';
				$items           = isset( $args['items'] ) && is_array( $args['items'] ) ? $args['items'] : [];
				$dry_run         = ! empty( $args['dry_run'] );
				$idempotency_key = isset( $args['idempotency_key'] ) && is_string( $args['idempotency_key'] ) ? $args['idempotency_key'] : '';
				return $this->runner->create_job( $job_type, $items, $dry_run, $idempotency_key );

			case 'run_step':
				if ( '' === $batch_id ) {
					return new WP_Error( 'mcp_missing_batch_id', 'batch_id is required for run_step.' );
				}
				$step_size = (int) ( $args['step_size'] ?? 5 );
				return $this->runner->run_step( $batch_id, $step_size );

			case 'get_status':
				if ( '' === $batch_id ) {
					return new WP_Error( 'mcp_missing_batch_id', 'batch_id is required for get_status.' );
				}
				$include_results = ! array_key_exists( 'include_results', $args ) || (bool) $args['include_results'];
				return $this->runner->get_status( $batch_id, $include_results );

			case 'list_jobs':
				$limit  = (int) ( $args['limit'] ?? 20 );
				$status = isset( $args['status'] ) && is_string( $args['status'] ) ? $args['status'] : '';
				return $this->runner->list_jobs( $limit, $status );

			case 'pause_job':
				if ( '' === $batch_id ) {
					return new WP_Error( 'mcp_missing_batch_id', 'batch_id is required for pause_job.' );
				}
				return $this->runner->transition_job_status( $batch_id, Bulk_Job_Runner::STATUS_PAUSED );

			case 'resume_job':
				if ( '' === $batch_id ) {
					return new WP_Error( 'mcp_missing_batch_id', 'batch_id is required for resume_job.' );
				}
				return $this->runner->transition_job_status( $batch_id, Bulk_Job_Runner::STATUS_RUNNING );

			case 'cancel_job':
				if ( '' === $batch_id ) {
					return new WP_Error( 'mcp_missing_batch_id', 'batch_id is required for cancel_job.' );
				}
				return $this->runner->transition_job_status( $batch_id, Bulk_Job_Runner::STATUS_CANCELLED );

			case 'rollback_batch':
				return $this->handle_rollback_batch( $batch_id, ! empty( $args['force'] ) );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action for manage_bulk_operations.' );
		}
	}

	/**
	 * @return array|WP_Error
	 */
	private function handle_rollback_batch( string $batch_id, bool $force ) {
		if ( '' === $batch_id ) {
			return new WP_Error( 'mcp_missing_batch_id', 'batch_id is required for rollback_batch.' );
		}

		if ( ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Batch rollback is blocked.' );
		}

		$tech_check = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $tech_check ) ) {
			$job = $this->runner->get_status( $batch_id, false );
			if ( is_wp_error( $job ) || empty( $job['job_type'] ) ) {
				return $tech_check;
			}
			$job_scope = Bulk_Job_Runner::get_required_scope_for_job( (string) $job['job_type'] );
			$job_check = $this->guard->require_scope( $job_scope );
			if ( is_wp_error( $job_check ) ) {
				return $job_check;
			}
		}

		return $this->logger->rollback_batch( $batch_id, $force );
	}
}
