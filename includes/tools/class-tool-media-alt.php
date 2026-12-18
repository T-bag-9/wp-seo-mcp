<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Media_Alt {

	private Guard $guard;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'list_missing_media_alt',
			'List image attachments in the WordPress Media Library that are missing alternative text (alt attribute), including image URL and parent post context.',
			[
				'type'       => 'object',
				'properties' => [
					'per_page' => [
						'type'        => 'integer',
						'description' => 'Maximum number of images to return (default: 20, max: 50).',
					],
					'page'     => [
						'type'        => 'integer',
						'description' => 'Page number (default: 1).',
					],
				],
			],
			[ $this, 'handle_list' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
			],
			'read_only'
		);

		$registry->register(
			'update_media_alt',
			'Update image attachment metadata (alt_text, title, caption, description) for a WordPress media image attachment. Respects execution mode and logs previous values for rollback.',
			[
				'type'       => 'object',
				'required'   => [ 'attachment_id' ],
				'properties' => [
					'attachment_id' => [
						'type'        => 'integer',
						'description' => 'The WordPress attachment post ID.',
					],
					'alt_text'      => [
						'type'        => 'string',
						'description' => 'Descriptive SEO-friendly alt text (recommended under 125 characters).',
					],
					'title'         => [
						'type'        => 'string',
						'description' => 'Attachment title (post_title, max 250 characters).',
					],
					'caption'       => [
						'type'        => 'string',
						'description' => 'Attachment caption (post_excerpt, max 500 characters; empty string clears caption).',
					],
					'description'   => [
						'type'        => 'string',
						'description' => 'Attachment description (post_content, max 2000 characters; empty string clears description).',
					],
				],
			],
			[ $this, 'handle_update' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			],
			'meta_write'
		);
	}

	public function handle_list( array $args ): array {
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = max( 1, min( 50, (int) ( $args['per_page'] ?? 20 ) ) );

		$query = new WP_Query(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'post_status'    => 'inherit',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'meta_query'     => [
					'relation' => 'OR',
					[
						'key'     => '_wp_attachment_image_alt',
						'compare' => 'NOT EXISTS',
					],
					[
						'key'     => '_wp_attachment_image_alt',
						'value'   => '',
						'compare' => '=',
					],
				],
			]
		);

		$images = [];
		foreach ( $query->posts as $attachment ) {
			if ( ! $attachment instanceof WP_Post ) {
				continue;
			}

			$parent_id    = (int) $attachment->post_parent;
			$parent_title = $parent_id > 0 ? get_the_title( $parent_id ) : '';

			$images[] = [
				'attachment_id' => $attachment->ID,
				'title'         => $attachment->post_title,
				'caption'       => $attachment->post_excerpt,
				'description'   => $attachment->post_content,
				'filename'      => wp_basename( (string) get_attached_file( $attachment->ID ) ),
				'url'           => (string) wp_get_attachment_url( $attachment->ID ),
				'parent_id'     => $parent_id,
				'parent_title'  => $parent_title,
			];
		}

		return [
			'pagination'    => [
				'page'         => $page,
				'per_page'     => $per_page,
				'total_images' => (int) $query->found_posts,
				'total_pages'  => (int) $query->max_num_pages,
			],
			'images'        => $images,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle_update( array $args ) {
		$attachment_id = (int) ( $args['attachment_id'] ?? 0 );
		$post          = $this->guard->validate_post_access( $attachment_id, true );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( 'attachment' !== $post->post_type || ! wp_attachment_is_image( $post->ID ) ) {
			return new WP_Error( 'mcp_not_an_image', 'Provided ID is not a valid image attachment.' );
		}

		$has_alt   = array_key_exists( 'alt_text', $args );
		$has_title = array_key_exists( 'title', $args );
		$has_cap   = array_key_exists( 'caption', $args );
		$has_desc  = array_key_exists( 'description', $args );

		if ( ! $has_alt && ! $has_title && ! $has_cap && ! $has_desc ) {
			return new WP_Error( 'mcp_no_media_fields', 'Provide at least one of alt_text, title, caption, or description.' );
		}

		// Backward-compatible alt_text-only path using media:alt.
		if ( $has_alt && ! $has_title && ! $has_cap && ! $has_desc ) {
			$new_alt = $this->guard->sanitize_seo_text( (string) $args['alt_text'], 180 );
			if ( '' === $new_alt ) {
				return new WP_Error( 'mcp_empty_alt', 'Alt text cannot be empty.' );
			}

			$old_alt = (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true );
			if ( $old_alt === $new_alt ) {
				return [
					'attachment_id' => $post->ID,
					'status'        => 'unchanged',
					'alt_text'      => $new_alt,
				];
			}

			if ( $this->guard->should_stage_changes() ) {
				$log_id = $this->logger->record(
					'update_media_alt',
					$post->ID,
					'media:alt',
					$old_alt,
					$new_alt,
					Audit_Logger::STATUS_PENDING,
					[ 'risk_level' => Guard::RISK_LOW ]
				);

				return [
					'attachment_id' => $post->ID,
					'status'        => 'staged_for_approval',
					'log_id'        => $log_id,
					'old_value'     => $old_alt,
					'new_value'     => $new_alt,
				];
			}

			$exec = Atomic_Lock::with_post_lock(
				$post->ID,
				fn() => $this->logger->execute_live_mutation(
					'update_media_alt',
					$post->ID,
					'media:alt',
					$old_alt,
					$new_alt,
					[ 'risk_level' => Guard::RISK_LOW ]
				)
			);
			if ( is_wp_error( $exec ) ) {
				return $exec;
			}

			return [
				'attachment_id' => $post->ID,
				'status'        => 'applied',
				'log_id'        => $exec['log_id'],
				'old_value'     => $exec['latest_old'],
				'new_value'     => $new_alt,
				'verification'  => $exec['verification'],
			];
		}

		// Multi-field media:fields path.
		$old_fields = [];
		$new_fields = [];

		if ( $has_alt ) {
			$new_alt = $this->guard->sanitize_seo_text( (string) $args['alt_text'], 180 );
			if ( '' === $new_alt ) {
				return new WP_Error( 'mcp_empty_alt', 'Alt text cannot be empty.' );
			}
			$old_alt = (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true );
			if ( $old_alt !== $new_alt ) {
				$old_fields['alt_text'] = $old_alt;
				$new_fields['alt_text'] = $new_alt;
			}
		}

		if ( $has_title ) {
			$new_title = trim( sanitize_text_field( wp_strip_all_tags( (string) $args['title'] ) ) );
			if ( '' === $new_title ) {
				return new WP_Error( 'mcp_empty_title', 'Attachment title cannot be empty.' );
			}
			$new_title = function_exists( 'mb_substr' ) ? mb_substr( $new_title, 0, 250 ) : substr( $new_title, 0, 250 );
			$old_title = (string) $post->post_title;
			if ( $old_title !== $new_title ) {
				$old_fields['title'] = $old_title;
				$new_fields['title'] = $new_title;
			}
		}

		if ( $has_cap ) {
			$new_cap = trim( sanitize_textarea_field( wp_strip_all_tags( (string) $args['caption'] ) ) );
			$new_cap = function_exists( 'mb_substr' ) ? mb_substr( $new_cap, 0, 500 ) : substr( $new_cap, 0, 500 );
			$old_cap = (string) $post->post_excerpt;
			if ( $old_cap !== $new_cap ) {
				$old_fields['caption'] = $old_cap;
				$new_fields['caption'] = $new_cap;
			}
		}

		if ( $has_desc ) {
			$new_desc = trim( sanitize_textarea_field( wp_strip_all_tags( (string) $args['description'] ) ) );
			$new_desc = function_exists( 'mb_substr' ) ? mb_substr( $new_desc, 0, 2000 ) : substr( $new_desc, 0, 2000 );
			$old_desc = (string) $post->post_content;
			if ( $old_desc !== $new_desc ) {
				$old_fields['description'] = $old_desc;
				$new_fields['description'] = $new_desc;
			}
		}

		if ( empty( $new_fields ) ) {
			return [
				'attachment_id' => $post->ID,
				'status'        => 'unchanged',
			];
		}

		$old_json      = (string) wp_json_encode( $old_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json      = (string) wp_json_encode( $new_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, 'media:fields', $new_json );

		if ( $this->guard->should_stage_changes() ) {
			$log_id = $this->logger->record(
				'update_media_alt',
				$post->ID,
				'media:fields',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => Guard::RISK_LOW,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return [
				'attachment_id' => $post->ID,
				'status'        => 'staged_for_approval',
				'log_id'        => $log_id,
				'old_fields'    => $old_fields,
				'new_fields'    => $new_fields,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'update_media_alt',
				$post->ID,
				'media:fields',
				$old_json,
				$new_json,
				[
					'risk_level'    => Guard::RISK_LOW,
					'snapshot_hash' => $snapshot_hash,
				]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'attachment_id' => $post->ID,
			'status'        => 'applied',
			'log_id'        => $exec['log_id'],
			'old_fields'    => $old_fields,
			'new_fields'    => $new_fields,
			'verification'  => $exec['verification'],
		];
	}
}
