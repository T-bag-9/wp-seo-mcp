<?php

declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\Integrations\Gutenberg_Service;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Gutenberg_Blocks {

	private Guard $guard;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'edit_gutenberg_blocks',
			'Safely inspect and edit Gutenberg blocks (core/heading, core/paragraph, core/button, core/image, core/list-item, core/quote, core/details, core/table) using parse_blocks/serialize_blocks, and sync image ALT attributes from the Media Library.',
			[
				'type'       => 'object',
				'properties' => [
					'action'        => [
						'type'        => 'string',
						'enum'        => [ 'list_blocks', 'update_block', 'sync_image_alts' ],
						'description' => 'Operation to perform on Gutenberg blocks.',
					],
					'post_id'       => [
						'type'        => 'integer',
						'description' => 'Target WordPress post ID.',
					],
					'block_path'    => [
						'type'        => 'string',
						'description' => 'Dot-separated block index path (e.g. "0" or "1.0.2") for update_block.',
					],
					'text'          => [
						'type'        => 'string',
						'description' => 'Updated text for core/heading, core/paragraph, core/button, core/list-item, core/quote, or core/table cell.',
					],
					'level'         => [
						'type'        => 'integer',
						'description' => 'Heading level (1-6) for core/heading.',
					],
					'url'           => [
						'type'        => 'string',
						'description' => 'Link URL for core/button.',
					],
					'is_external'   => [
						'type'        => 'boolean',
						'description' => 'Open link in a new tab (target="_blank") for core/button.',
					],
					'nofollow'      => [
						'type'        => 'boolean',
						'description' => 'Add rel="nofollow" for core/button.',
					],
					'alt'           => [
						'type'        => 'string',
						'description' => 'Image ALT text for core/image.',
					],
					'caption'       => [
						'type'        => 'string',
						'description' => 'Image figcaption text for core/image.',
					],
					'citation'      => [
						'type'        => 'string',
						'description' => 'Citation (<cite>) text for core/quote.',
					],
					'summary'       => [
						'type'        => 'string',
						'description' => 'Summary (<summary>) text for core/details.',
					],
					'table_section' => [
						'type'        => 'string',
						'enum'        => [ 'head', 'body', 'foot' ],
						'description' => 'Table section for core/table cell updates (default "body").',
					],
					'row'           => [
						'type'        => 'integer',
						'description' => 'Zero-based row index for core/table cell updates.',
					],
					'col'           => [
						'type'        => 'integer',
						'description' => 'Zero-based column index for core/table cell updates.',
					],
					'dry_run'       => [
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'For sync_image_alts: preview changes without writing (default true).',
					],
				],
				'required'   => [ 'action', 'post_id' ],
			],
			[ $this, 'execute' ],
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
	 * @return array<string, mixed>|\WP_Error
	 */
	public function execute( array $args ) {
		$action  = sanitize_key( (string) ( $args['action'] ?? '' ) );
		$post_id = (int) ( $args['post_id'] ?? 0 );

		if ( $post_id <= 0 ) {
			return new \WP_Error( 'mcp_invalid_post', 'post_id must be a positive integer.' );
		}

		if ( 'list_blocks' === $action ) {
			return $this->handle_list_blocks( $post_id );
		}

		if ( 'update_block' === $action ) {
			return $this->handle_update_block( $post_id, $args );
		}

		if ( 'sync_image_alts' === $action ) {
			return $this->handle_sync_image_alts( $post_id, $args );
		}

		return new \WP_Error( 'mcp_invalid_action', 'Invalid action. Use list_blocks, update_block, or sync_image_alts.' );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function handle_list_blocks( int $post_id ) {
		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$editable = $this->guard->assert_content_editable( $post_id );
		if ( is_wp_error( $editable ) ) {
			return $editable;
		}

		return Gutenberg_Service::list_blocks( $post_id );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|\WP_Error
	 */
	private function handle_update_block( int $post_id, array $args ) {
		$scope = $this->guard->require_scope( 'content_write' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$post = $this->guard->validate_post_access( $post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$editable = $this->guard->assert_content_editable( $post_id );
		if ( is_wp_error( $editable ) ) {
			return $editable;
		}

		if ( $this->guard->is_post_locked( $post_id ) ) {
			return new \WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user.' );
		}

		$block_path = trim( (string) ( $args['block_path'] ?? '' ) );
		if ( '' === $block_path ) {
			return new \WP_Error( 'mcp_missing_param', 'block_path is required for update_block.' );
		}

		$listed = Gutenberg_Service::list_blocks( $post_id );
		if ( is_wp_error( $listed ) ) {
			return $listed;
		}

		if ( empty( $listed['is_gutenberg'] ) ) {
			return new \WP_Error( 'mcp_no_gutenberg_blocks', 'Post does not contain Gutenberg blocks.' );
		}

		$before = Gutenberg_Service::read_block_state( $post_id, $block_path );
		if ( null === $before ) {
			return new \WP_Error( 'mcp_block_not_found', "Gutenberg block at path '{$block_path}' was not found." );
		}

		if ( empty( $before['editable'] ) ) {
			$reason = (string) ( $before['lock_reason'] ?? 'This block type is locked for editing.' );
			return new \WP_Error( 'mcp_block_locked', $reason );
		}

		$validated = $this->build_block_payloads( $before, $args );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		[ $old_payload, $new_payload ] = $validated;

		$old_json = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post_id, 'gutenberg:block', $new_json );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_gutenberg_blocks',
				$post_id,
				'gutenberg:block',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return [
				'status'     => 'pending_approval',
				'log_id'     => $log_id,
				'post_id'    => $post_id,
				'block_path' => $block_path,
				'block_name' => $before['block_name'],
				'before'     => $old_payload,
				'proposed'   => $new_payload,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post_id,
			fn() => $this->logger->execute_live_mutation(
				'edit_gutenberg_blocks',
				$post_id,
				'gutenberg:block',
				$old_json,
				$new_json,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		$after = Gutenberg_Service::read_block_state( $post_id, $block_path );

		return [
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'post_id'      => $post_id,
			'block_path'   => $block_path,
			'block_name'   => $before['block_name'],
			'before'       => $old_payload,
			'after'        => $after,
			'verification' => $exec['verification'],
		];
	}

	/**
	 * Validate block-specific update arguments and build old/new payloads for Audit_Logger.
	 *
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $args
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}|\WP_Error
	 */
	private function build_block_payloads( array $before, array $args ) {
		$block_name = (string) $before['block_name'];
		$block_path = (string) $before['block_path'];

		$old_payload = [
			'block_path' => $block_path,
			'block_name' => $block_name,
		];
		$new_payload = [
			'block_path' => $block_path,
			'block_name' => $block_name,
		];

		if ( 'core/heading' === $block_name ) {
			$has_text  = array_key_exists( 'text', $args );
			$has_level = array_key_exists( 'level', $args );
			if ( ! $has_text && ! $has_level ) {
				return new \WP_Error( 'mcp_missing_param', 'Provide text and/or level for core/heading.' );
			}
			if ( $has_text ) {
				$text = trim( wp_kses_post( (string) $args['text'] ) );
				if ( '' === $text ) {
					return new \WP_Error( 'mcp_invalid_param', 'Heading text cannot be empty.' );
				}
				$old_payload['text'] = (string) ( $before['text'] ?? '' );
				$new_payload['text'] = $text;
			}
			if ( $has_level ) {
				$level = (int) $args['level'];
				if ( $level < 1 || $level > 6 ) {
					return new \WP_Error( 'mcp_invalid_param', 'Heading level must be between 1 and 6.' );
				}
				$old_payload['level'] = (int) ( $before['level'] ?? 2 );
				$new_payload['level'] = $level;
			}
			return [ $old_payload, $new_payload ];
		}

		if ( 'core/paragraph' === $block_name ) {
			if ( ! array_key_exists( 'text', $args ) ) {
				return new \WP_Error( 'mcp_missing_param', 'text is required for core/paragraph.' );
			}
			$text = trim( wp_kses_post( (string) $args['text'] ) );
			if ( '' === $text ) {
				return new \WP_Error( 'mcp_invalid_param', 'Paragraph text cannot be empty.' );
			}
			$old_payload['text'] = (string) ( $before['text'] ?? '' );
			$new_payload['text'] = $text;
			return [ $old_payload, $new_payload ];
		}

		if ( 'core/button' === $block_name ) {
			$has_any = false;
			if ( array_key_exists( 'text', $args ) ) {
				$text = trim( sanitize_text_field( (string) $args['text'] ) );
				if ( '' === $text ) {
					return new \WP_Error( 'mcp_invalid_param', 'Button text cannot be empty.' );
				}
				$old_payload['text'] = (string) ( $before['text'] ?? '' );
				$new_payload['text'] = $text;
				$has_any             = true;
			}
			if ( array_key_exists( 'url', $args ) ) {
				$safe_url = Elementor_V2_Service::sanitize_link_url( (string) $args['url'] );
				if ( is_wp_error( $safe_url ) ) {
					return $safe_url;
				}
				$old_payload['url'] = (string) ( $before['url'] ?? '' );
				$new_payload['url'] = $safe_url;
				$has_any            = true;
			}
			if ( array_key_exists( 'is_external', $args ) ) {
				$old_payload['is_external'] = (bool) ( $before['is_external'] ?? false );
				$new_payload['is_external'] = (bool) $args['is_external'];
				$has_any                    = true;
			}
			if ( array_key_exists( 'nofollow', $args ) ) {
				$old_payload['nofollow'] = (bool) ( $before['nofollow'] ?? false );
				$new_payload['nofollow'] = (bool) $args['nofollow'];
				$has_any                 = true;
			}
			if ( ! $has_any ) {
				return new \WP_Error( 'mcp_missing_param', 'Provide at least one of text, url, is_external, or nofollow for core/button.' );
			}
			return [ $old_payload, $new_payload ];
		}

		if ( 'core/image' === $block_name ) {
			$has_any = false;
			if ( array_key_exists( 'alt', $args ) ) {
				$old_payload['alt'] = (string) ( $before['alt'] ?? '' );
				$new_payload['alt'] = sanitize_text_field( (string) $args['alt'] );
				$has_any            = true;
			}
			if ( array_key_exists( 'caption', $args ) ) {
				$old_payload['caption'] = (string) ( $before['caption'] ?? '' );
				$new_payload['caption'] = Gutenberg_Service::sanitize_inline_html( (string) $args['caption'] );
				$has_any                = true;
			}
			if ( ! $has_any ) {
				return new \WP_Error( 'mcp_missing_param', 'Provide alt or caption for core/image.' );
			}
			return [ $old_payload, $new_payload ];
		}

		if ( 'core/list-item' === $block_name ) {
			if ( ! array_key_exists( 'text', $args ) ) {
				return new \WP_Error( 'mcp_missing_param', 'text is required for core/list-item.' );
			}
			$text = Gutenberg_Service::sanitize_inline_html( (string) $args['text'] );
			if ( '' === $text ) {
				return new \WP_Error( 'mcp_invalid_param', 'List item text cannot be empty.' );
			}
			$old_payload['text'] = (string) ( $before['text'] ?? '' );
			$new_payload['text'] = $text;
			return [ $old_payload, $new_payload ];
		}

		if ( 'core/quote' === $block_name ) {
			$has_any = false;
			if ( array_key_exists( 'text', $args ) ) {
				if ( ! empty( $before['has_inner_blocks'] ) ) {
					return new \WP_Error( 'mcp_quote_has_inner_blocks', 'This core/quote uses innerBlocks; edit the inner core/paragraph block directly or pass citation only.' );
				}
				$text = trim( wp_kses_post( (string) $args['text'] ) );
				if ( '' === $text ) {
					return new \WP_Error( 'mcp_invalid_param', 'Quote text cannot be empty.' );
				}
				$old_payload['text'] = (string) ( $before['text'] ?? '' );
				$new_payload['text'] = $text;
				$has_any             = true;
			}
			if ( array_key_exists( 'citation', $args ) ) {
				$old_payload['citation'] = (string) ( $before['citation'] ?? '' );
				$new_payload['citation'] = Gutenberg_Service::sanitize_inline_html( (string) $args['citation'] );
				$has_any                 = true;
			}
			if ( ! $has_any ) {
				return new \WP_Error( 'mcp_missing_param', 'Provide text or citation for core/quote.' );
			}
			return [ $old_payload, $new_payload ];
		}

		if ( 'core/details' === $block_name ) {
			if ( ! array_key_exists( 'summary', $args ) ) {
				return new \WP_Error( 'mcp_missing_param', 'summary is required for core/details.' );
			}
			$summary = trim( sanitize_text_field( wp_strip_all_tags( (string) $args['summary'] ) ) );
			if ( '' === $summary ) {
				return new \WP_Error( 'mcp_invalid_param', 'Details summary cannot be empty.' );
			}
			$old_payload['summary'] = (string) ( $before['summary'] ?? '' );
			$new_payload['summary'] = $summary;
			return [ $old_payload, $new_payload ];
		}

		if ( 'core/table' === $block_name ) {
			if ( ! array_key_exists( 'text', $args ) ) {
				return new \WP_Error( 'mcp_missing_param', 'text is required for core/table cell update.' );
			}
			if ( ! array_key_exists( 'row', $args ) || ! array_key_exists( 'col', $args ) ) {
				return new \WP_Error( 'mcp_missing_param', 'row and col are required for core/table cell update.' );
			}
			$section = isset( $args['table_section'] ) ? strtolower( trim( (string) $args['table_section'] ) ) : 'body';
			if ( ! in_array( $section, [ 'head', 'body', 'foot' ], true ) ) {
				return new \WP_Error( 'mcp_invalid_table_section', 'table_section must be one of head, body, foot.' );
			}
			$row_idx  = (int) $args['row'];
			$col_idx  = (int) $args['col'];
			$sections = is_array( $before['sections'] ?? null ) ? $before['sections'] : [];
			if ( $row_idx < 0 || $col_idx < 0 || ! isset( $sections[ $section ][ $row_idx ][ $col_idx ]['text'] ) ) {
				return new \WP_Error( 'mcp_table_cell_out_of_bounds', sprintf( 'Table cell %s[%d][%d] is out of bounds.', $section, $row_idx, $col_idx ) );
			}
			$old_payload['table_section'] = $section;
			$old_payload['row']           = $row_idx;
			$old_payload['col']           = $col_idx;
			$old_payload['text']          = (string) $sections[ $section ][ $row_idx ][ $col_idx ]['text'];

			$new_payload['table_section'] = $section;
			$new_payload['row']           = $row_idx;
			$new_payload['col']           = $col_idx;
			$new_payload['text']          = Gutenberg_Service::sanitize_inline_html( (string) $args['text'] );
			return [ $old_payload, $new_payload ];
		}

		return new \WP_Error( 'mcp_block_locked', "Block type '{$block_name}' is not supported." );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|\WP_Error
	 */
	private function handle_sync_image_alts( int $post_id, array $args ) {
		$scope = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$dry_run = ! array_key_exists( 'dry_run', $args ) || (bool) $args['dry_run'];

		$post = $this->guard->validate_post_access( $post_id, ! $dry_run );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$editable = $this->guard->assert_content_editable( $post_id );
		if ( is_wp_error( $editable ) ) {
			return $editable;
		}

		if ( ! $dry_run && $this->guard->is_post_locked( $post_id ) ) {
			return new \WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user.' );
		}

		$inspection = Gutenberg_Service::inspect_image_alts( $post_id );
		if ( is_wp_error( $inspection ) ) {
			return $inspection;
		}

		if ( $dry_run ) {
			return array_merge(
				[
					'status'  => 'dry_run',
					'post_id' => $post_id,
				],
				$inspection
			);
		}

		if ( empty( $inspection['pending_sync'] ) ) {
			return array_merge(
				[
					'status'  => 'up_to_date',
					'post_id' => $post_id,
				],
				$inspection
			);
		}

		$old_items = [];
		$new_items = [];
		foreach ( $inspection['pending_sync'] as $item ) {
			$old_items[] = [
				'block_path' => (string) $item['block_path'],
				'alt'        => (string) $item['old_alt'],
			];
			$new_items[] = [
				'block_path' => (string) $item['block_path'],
				'alt'        => (string) $item['new_alt'],
			];
		}

		$old_json = (string) wp_json_encode( $old_items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post_id, 'gutenberg:alt_sync', $new_json );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_gutenberg_blocks',
				$post_id,
				'gutenberg:alt_sync',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return [
				'status'                   => 'pending_approval',
				'log_id'                   => $log_id,
				'post_id'                  => $post_id,
				'pending_sync_count'       => count( $new_items ),
				'pending_sync'             => $inspection['pending_sync'],
				'missing_in_media_library' => $inspection['missing_in_media_library'],
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post_id,
			fn() => $this->logger->execute_live_mutation(
				'edit_gutenberg_blocks',
				$post_id,
				'gutenberg:alt_sync',
				$old_json,
				$new_json,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'status'                   => 'applied',
			'log_id'                   => $exec['log_id'],
			'post_id'                  => $post_id,
			'synced_count'             => count( $new_items ),
			'synced'                   => $inspection['pending_sync'],
			'missing_in_media_library' => $inspection['missing_in_media_library'],
			'verification'             => $exec['verification'],
		];
	}
}
