<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\Classic_HTML_Service;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Classic_HTML {

	private const MAX_BATCH_ITEMS = 15;

	private Guard $guard;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'edit_classic_html_text',
			'Safely inspect and edit text or link attributes inside Classic HTML posts and opt-in structural HTML blocks (such as WoodMart cms_block) using DOMDocument, preserving all CSS classes/attributes and blocking page builders, shortcodes, and unsafe scripts.',
			[
				'type'       => 'object',
				'required'   => [ 'action', 'post_id' ],
				'properties' => [
					'action'          => [
						'type'        => 'string',
						'enum'        => [ 'list_nodes', 'preview_update', 'update_node', 'batch_update_nodes' ],
						'description' => 'Operation: list_nodes (read-only), preview_update (read-only dry-run), update_node, or batch_update_nodes (atomic 1..15 nodes).',
					],
					'post_id'         => [
						'type'        => 'integer',
						'description' => 'Target WordPress Classic HTML post or opt-in structural block post ID.',
					],
					'node_path'       => [
						'type'        => 'string',
						'description' => 'Deterministic DOM path from list_nodes (e.g., "div[0]/p[1]" or "div[0]/a[0]") for update_node / preview_update.',
					],
					'text'            => [
						'type'        => 'string',
						'description' => 'Updated text or safe inline HTML for the target node.',
					],
					'href'            => [
						'type'        => 'string',
						'description' => 'Updated link URL (http/https, relative /, tel:, sms:, mailto:) for <a> nodes only.',
					],
					'is_external'     => [
						'type'        => 'boolean',
						'description' => 'Open link in new tab (target="_blank") for <a> nodes.',
					],
					'nofollow'        => [
						'type'        => 'boolean',
						'description' => 'Add/remove rel="nofollow" for <a> nodes.',
					],
					'expected_hash'   => [
						'type'        => 'string',
						'description' => 'Optional node_hash from list_nodes to prevent stale edits.',
					],
					'items'           => [
						'type'        => 'array',
						'description' => 'Array of 1..15 node update objects for batch_update_nodes or preview_update: [{node_path, text?, href?, is_external?, nofollow?, expected_hash?}].',
						'items'       => [
							'type'       => 'object',
							'required'   => [ 'node_path' ],
							'properties' => [
								'node_path'     => [ 'type' => 'string' ],
								'text'          => [ 'type' => 'string' ],
								'href'          => [ 'type' => 'string' ],
								'is_external'   => [ 'type' => 'boolean' ],
								'nofollow'      => [ 'type' => 'boolean' ],
								'expected_hash' => [ 'type' => 'string' ],
							],
						],
					],
					'dry_run'         => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'For batch_update_nodes: preview changes without writing (default false).',
					],
					'idempotency_key' => [
						'type'        => 'string',
						'description' => 'Optional client-supplied idempotency key (max 64 chars) for batch_update_nodes.',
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
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function handle( array $args ) {
		$action  = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';
		$post_id = (int) ( $args['post_id'] ?? 0 );

		if ( $post_id <= 0 ) {
			return new WP_Error( 'mcp_invalid_post', 'post_id must be a positive integer.' );
		}

		if ( 'list_nodes' === $action ) {
			return $this->list_nodes( $post_id );
		}

		if ( 'preview_update' === $action ) {
			return $this->preview_update( $post_id, $args );
		}

		if ( 'update_node' === $action ) {
			return $this->update_node( $post_id, $args );
		}

		if ( 'batch_update_nodes' === $action ) {
			return $this->batch_update_nodes( $post_id, $args );
		}

		return new WP_Error(
			'mcp_invalid_action',
			'Invalid action. Use list_nodes, preview_update, update_node, or batch_update_nodes.'
		);
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	private function list_nodes( int $post_id ) {
		$scope_check = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		return Classic_HTML_Service::list_nodes( $post->ID );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function preview_update( int $post_id, array $args ) {
		$scope_check = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$updates = $this->extract_updates_from_args( $args );
		if ( is_wp_error( $updates ) ) {
			return $updates;
		}

		$preview = Classic_HTML_Service::preview_updates( $post->ID, $updates );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		return [
			'post_id'            => $post->ID,
			'status'             => 'dry_run',
			'would_update_count' => count( $preview['changes'] ),
			'unchanged_count'    => count( $preview['unchanged_paths'] ),
			'unchanged_paths'    => $preview['unchanged_paths'],
			'changes'            => $preview['changes'],
		];
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function update_node( int $post_id, array $args ) {
		$post = $this->validate_writable_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$single = $this->build_single_update_item( $args );
		if ( is_wp_error( $single ) ) {
			return $single;
		}

		$preview = Classic_HTML_Service::preview_updates( $post->ID, [ $single ] );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		if ( empty( $preview['changes'] ) ) {
			return [
				'post_id'   => $post->ID,
				'node_path' => (string) $single['node_path'],
				'status'    => 'unchanged',
			];
		}

		$change      = $preview['changes'][0];
		$old_payload = $change['old_value'];
		$new_payload = $change['new_value'];
		$old_json    = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json    = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_classic_html_text',
				$post->ID,
				'classic_html:node',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => Guard::RISK_MEDIUM ]
			);

			return [
				'post_id'   => $post->ID,
				'node_path' => (string) $change['node_path'],
				'tag'       => (string) $change['tag'],
				'status'    => 'staged_for_approval',
				'log_id'    => $log_id,
				'old_value' => $old_payload,
				'new_value' => $new_payload,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_classic_html_text',
				$post->ID,
				'classic_html:node',
				$old_json,
				$new_json,
				[ 'risk_level' => Guard::RISK_MEDIUM ]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'post_id'      => $post->ID,
			'node_path'    => (string) $change['node_path'],
			'tag'          => (string) $change['tag'],
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'old_value'    => $old_payload,
			'new_value'    => $new_payload,
			'verification' => $exec['verification'],
		];
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function batch_update_nodes( int $post_id, array $args ) {
		$dry_run = ! empty( $args['dry_run'] );

		if ( $dry_run ) {
			$scope_check = $this->guard->require_scope( 'content_write' );
			if ( is_wp_error( $scope_check ) ) {
				return $scope_check;
			}
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		} else {
			$post = $this->validate_writable_post( $post_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		}

		$raw_items = isset( $args['items'] ) && is_array( $args['items'] ) ? array_values( $args['items'] ) : [];
		if ( empty( $raw_items ) ) {
			return new WP_Error( 'mcp_missing_batch_items', 'Provide a non-empty "items" array (1..15 nodes) for batch_update_nodes.' );
		}
		if ( count( $raw_items ) > self::MAX_BATCH_ITEMS ) {
			return new WP_Error(
				'mcp_batch_limit_exceeded',
				sprintf( 'Maximum %d nodes allowed per batch_update_nodes call.', self::MAX_BATCH_ITEMS )
			);
		}

		$idempotency_key = isset( $args['idempotency_key'] ) && is_string( $args['idempotency_key'] )
			? substr( sanitize_text_field( trim( $args['idempotency_key'] ) ), 0, 64 )
			: '';

		if ( ! $dry_run && '' !== $idempotency_key ) {
			$existing = $this->logger->find_by_idempotency_key( $idempotency_key );
			if ( is_array( $existing ) && (int) ( $existing['post_id'] ?? 0 ) === $post->ID && 'classic_html:batch' === (string) ( $existing['field_key'] ?? '' ) ) {
				return [
					'post_id'           => $post->ID,
					'status'            => 'duplicate_ignored',
					'idempotent_replay' => true,
					'log_id'            => (int) ( $existing['id'] ?? 0 ),
					'existing_status'   => (string) ( $existing['status'] ?? '' ),
				];
			}
		}

		$preview = Classic_HTML_Service::preview_updates( $post->ID, $raw_items );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		if ( empty( $preview['changes'] ) ) {
			return [
				'post_id'         => $post->ID,
				'status'          => 'unchanged',
				'unchanged_count' => count( $preview['unchanged_paths'] ),
				'unchanged_paths' => $preview['unchanged_paths'],
			];
		}

		if ( $dry_run ) {
			return [
				'post_id'            => $post->ID,
				'status'             => 'dry_run',
				'would_update_count' => count( $preview['changes'] ),
				'unchanged_count'    => count( $preview['unchanged_paths'] ),
				'unchanged_paths'    => $preview['unchanged_paths'],
				'changes'            => $preview['changes'],
			];
		}

		$old_items = [];
		$new_items = [];
		foreach ( $preview['changes'] as $ch ) {
			$old_items[] = $ch['old_value'];
			$new_items[] = $ch['new_value'];
		}

		$old_json = (string) wp_json_encode( [ 'items' => $old_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( [ 'items' => $new_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$meta     = [ 'risk_level' => Guard::RISK_MEDIUM ];
		if ( '' !== $idempotency_key ) {
			$meta['idempotency_key'] = $idempotency_key;
		}

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_classic_html_text',
				$post->ID,
				'classic_html:batch',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				$meta
			);

			return [
				'post_id'         => $post->ID,
				'status'          => 'staged_for_approval',
				'log_id'          => $log_id,
				'staged_count'    => count( $new_items ),
				'unchanged_count' => count( $preview['unchanged_paths'] ),
				'old_value'       => [ 'items' => $old_items ],
				'new_value'       => [ 'items' => $new_items ],
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_classic_html_text',
				$post->ID,
				'classic_html:batch',
				$old_json,
				$new_json,
				$meta
			)
		);

		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'post_id'         => $post->ID,
			'status'          => 'applied',
			'log_id'          => $exec['log_id'],
			'updated_count'   => count( $new_items ),
			'unchanged_count' => count( $preview['unchanged_paths'] ),
			'old_value'       => [ 'items' => $old_items ],
			'new_value'       => [ 'items' => $new_items ],
			'verification'    => $exec['verification'],
		];
	}

	/**
	 * @return \WP_Post|WP_Error
	 */
	private function validate_writable_post( int $post_id ) {
		$scope_check = $this->guard->require_scope( 'content_write' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->guard->validate_post_access( $post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return new WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user in WordPress.' );
		}

		return $post;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function extract_updates_from_args( array $args ) {
		if ( isset( $args['items'] ) && is_array( $args['items'] ) && ! empty( $args['items'] ) ) {
			if ( count( $args['items'] ) > self::MAX_BATCH_ITEMS ) {
				return new WP_Error(
					'mcp_batch_limit_exceeded',
					sprintf( 'Maximum %d nodes allowed per preview_update call.', self::MAX_BATCH_ITEMS )
				);
			}
			return array_values( $args['items'] );
		}

		$single = $this->build_single_update_item( $args );
		if ( is_wp_error( $single ) ) {
			return $single;
		}

		return [ $single ];
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function build_single_update_item( array $args ) {
		$node_path = isset( $args['node_path'] ) && is_string( $args['node_path'] ) ? trim( $args['node_path'] ) : '';
		if ( '' === $node_path ) {
			return new WP_Error( 'mcp_missing_node_path', 'node_path is required.' );
		}

		$item = [ 'node_path' => $node_path ];
		foreach ( [ 'text', 'href', 'is_external', 'nofollow', 'expected_hash' ] as $k ) {
			if ( array_key_exists( $k, $args ) ) {
				$item[ $k ] = $args[ $k ];
			}
		}

		return $item;
	}
}
