<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Error;
use WP_Post;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Internal_Links_Manager {

	private Guard $guard;
	private Internal_Link_Engine $engine;
	private Audit_Logger $logger;
	private ?Content_Indexer $indexer;

	public function __construct(
		Guard $guard,
		Internal_Link_Engine $engine,
		Audit_Logger $logger,
		?Content_Indexer $indexer = null
	) {
		$this->guard   = $guard;
		$this->engine  = $engine;
		$this->logger  = $logger;
		$this->indexer = $indexer;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'manage_internal_links',
			'Smart internal linking engine: suggest topical/BM25 opportunities, audit anchor text health, preview lossless link insertion across Classic/Gutenberg/Elementor, and safely apply/stage links.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'         => [
						'type'        => 'string',
						'enum'        => [ 'suggest', 'audit_anchors', 'preview_insert', 'apply_insert' ],
						'description' => 'Operation to perform.',
					],
					'post_id'        => [
						'type'        => 'integer',
						'description' => 'Optional post ID for action=suggest.',
					],
					'direction'      => [
						'type'        => 'string',
						'enum'        => [ 'inbound', 'outbound' ],
						'description' => 'Suggestion direction for action=suggest (default: inbound).',
					],
					'limit'          => [
						'type'        => 'integer',
						'description' => 'Maximum results for suggest (default 10, max 30) or audit_anchors (default 30).',
					],
					'min_score'      => [
						'type'        => 'number',
						'description' => 'Minimum relevance score (0-1) for action=suggest (default: 0.15).',
					],
					'source_post_id' => [
						'type'        => 'integer',
						'description' => 'Source post ID for preview_insert / apply_insert.',
					],
					'target_url'     => [
						'type'        => 'string',
						'description' => 'Same-site target URL or relative path for preview_insert / apply_insert.',
					],
					'anchor_text'    => [
						'type'        => 'string',
						'description' => 'Exact anchor phrase present in safe text for preview_insert / apply_insert.',
					],
					'location_type'  => [
						'type'        => 'string',
						'enum'        => [ 'auto', 'elementor_widget', 'gutenberg_block', 'classic_content' ],
						'description' => 'Target container type (default: auto).',
					],
					'location_id'    => [
						'type'        => 'string',
						'description' => 'Optional widget ID or Gutenberg block_path.',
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
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		switch ( $action ) {
			case 'suggest':
				return $this->handle_suggest( $args );

			case 'audit_anchors':
				return $this->engine->audit_anchors( (int) ( $args['limit'] ?? 30 ) );

			case 'preview_insert':
				return $this->handle_preview_insert( $args );

			case 'apply_insert':
				return $this->handle_apply_insert( $args );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use suggest, audit_anchors, preview_insert, or apply_insert.' );
		}
	}

	/**
	 * @return array|WP_Error
	 */
	private function handle_suggest( array $args ) {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		}

		$direction = isset( $args['direction'] ) && is_string( $args['direction'] ) ? $args['direction'] : 'inbound';
		$limit     = (int) ( $args['limit'] ?? 10 );
		$min_score = (float) ( $args['min_score'] ?? 0.15 );

		return $this->engine->suggest_opportunities( $post_id, $direction, $limit, $min_score );
	}

	/**
	 * @return array|WP_Error
	 */
	private function handle_preview_insert( array $args ) {
		$source_post_id = (int) ( $args['source_post_id'] ?? 0 );
		$target_url     = isset( $args['target_url'] ) && is_string( $args['target_url'] ) ? trim( $args['target_url'] ) : '';
		$anchor_text    = isset( $args['anchor_text'] ) && is_string( $args['anchor_text'] ) ? $args['anchor_text'] : '';
		$location_type  = isset( $args['location_type'] ) && is_string( $args['location_type'] ) ? sanitize_key( $args['location_type'] ) : 'auto';
		$location_id    = isset( $args['location_id'] ) && is_string( $args['location_id'] ) ? trim( $args['location_id'] ) : '';

		$post = $this->guard->validate_post_access( $source_post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( '' === $target_url || '' === trim( $anchor_text ) ) {
			return new WP_Error( 'mcp_missing_param', 'source_post_id, target_url, and anchor_text are required.' );
		}

		return $this->engine->preview_insertion( $source_post_id, $target_url, $anchor_text, $location_type, $location_id );
	}

	/**
	 * @return array|WP_Error
	 */
	private function handle_apply_insert( array $args ) {
		$scope = $this->guard->require_scope( 'content_write' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$source_post_id = (int) ( $args['source_post_id'] ?? 0 );
		$target_url     = isset( $args['target_url'] ) && is_string( $args['target_url'] ) ? trim( $args['target_url'] ) : '';
		$anchor_text    = isset( $args['anchor_text'] ) && is_string( $args['anchor_text'] ) ? $args['anchor_text'] : '';
		$location_type  = isset( $args['location_type'] ) && is_string( $args['location_type'] ) ? sanitize_key( $args['location_type'] ) : 'auto';
		$location_id    = isset( $args['location_id'] ) && is_string( $args['location_id'] ) ? trim( $args['location_id'] ) : '';

		$post = $this->guard->validate_post_access( $source_post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( $this->guard->is_post_locked( $source_post_id ) ) {
			return new WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user.' );
		}

		if ( 'classic_content' === $location_type ) {
			$editable = $this->guard->assert_content_editable( $source_post_id );
			if ( is_wp_error( $editable ) ) {
				return $editable;
			}
		}

		if ( '' === $target_url || '' === trim( $anchor_text ) ) {
			return new WP_Error( 'mcp_missing_param', 'source_post_id, target_url, and anchor_text are required.' );
		}

		if ( ! Internal_Link_Engine::is_same_site_internal_url( $target_url ) ) {
			return new WP_Error(
				'mcp_external_link_not_allowed',
				'Only same-site internal URLs (or relative paths starting with "/") are allowed.'
			);
		}

		if ( $this->count_recent_link_inserts( $source_post_id ) >= Internal_Link_Engine::MAX_NEW_LINKS_PER_POST ) {
			return new WP_Error(
				'mcp_link_cap_reached',
				sprintf( 'Safety cap reached: at most %d internal links can be inserted per post within 24 hours.', Internal_Link_Engine::MAX_NEW_LINKS_PER_POST )
			);
		}

		$preview = $this->engine->preview_insertion( $source_post_id, $target_url, $anchor_text, $location_type, $location_id );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		if ( 'classic_content' === (string) $preview['location_type'] ) {
			$editable = $this->guard->assert_content_editable( $source_post_id );
			if ( is_wp_error( $editable ) ) {
				return $editable;
			}
		}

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
		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $source_post_id, 'link:insert', $new_json );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
			$log_id = $this->logger->record(
				'manage_internal_links',
				$source_post_id,
				'link:insert',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return [
				'status'         => 'pending_approval',
				'log_id'         => $log_id,
				'source_post_id' => $source_post_id,
				'location_type'  => $preview['location_type'],
				'location_id'    => $preview['location_id'],
				'target_url'     => $preview['target_url'],
				'anchor_text'    => $preview['anchor_text'],
			];
		}

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $source_post_id );
		}

		$written = Internal_Link_Engine::write_container_html(
			$source_post_id,
			(string) $preview['location_type'],
			(string) $preview['location_id'],
			(string) $preview['new_html']
		);
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		$log_id = $this->logger->record(
			'manage_internal_links',
			$source_post_id,
			'link:insert',
			$old_json,
			$new_json,
			Audit_Logger::STATUS_APPLIED,
			[
				'risk_level'    => Guard::RISK_MEDIUM,
				'snapshot_hash' => $snapshot_hash,
			]
		);

		if ( null !== $this->indexer ) {
			$fresh_post = get_post( $source_post_id );
			if ( $fresh_post instanceof WP_Post && 'publish' === $fresh_post->post_status ) {
				$this->indexer->index_post( $fresh_post, true );
			}
		}

		return [
			'status'         => 'applied',
			'log_id'         => $log_id,
			'source_post_id' => $source_post_id,
			'location_type'  => $preview['location_type'],
			'location_id'    => $preview['location_id'],
			'target_url'     => $preview['target_url'],
			'anchor_text'    => $preview['anchor_text'],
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
				$ts     = false;
				$raw_dt = trim( (string) ( $row['created_at'] ?? '' ) );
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
}
