<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\MCP\Tool_Registry;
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
			'Update the alternative text (_wp_attachment_image_alt) for a WordPress media image attachment. Respects execution mode and logs previous value for rollback.',
			[
				'type'       => 'object',
				'required'   => [ 'attachment_id', 'alt_text' ],
				'properties' => [
					'attachment_id' => [
						'type'        => 'integer',
						'description' => 'The WordPress attachment post ID.',
					],
					'alt_text'      => [
						'type'        => 'string',
						'description' => 'Descriptive SEO-friendly alt text (recommended under 125 characters).',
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

		$new_alt = $this->guard->sanitize_seo_text( (string) ( $args['alt_text'] ?? '' ), 180 );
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

		$saved = update_post_meta( $post->ID, '_wp_attachment_image_alt', wp_slash( $new_alt ) );
		if ( false === $saved ) {
			return new WP_Error( 'mcp_alt_save_failed', 'Failed to save media alt text.' );
		}

		$verification = $this->logger->verify_mutation( $post->ID, 'media:alt', $new_alt );

		$log_id = $this->logger->record(
			'update_media_alt',
			$post->ID,
			'media:alt',
			$old_alt,
			$new_alt,
			Audit_Logger::STATUS_APPLIED,
			[ 'risk_level' => Guard::RISK_LOW ]
		);

		return [
			'attachment_id' => $post->ID,
			'status'        => 'applied',
			'log_id'        => $log_id,
			'old_value'     => $old_alt,
			'new_value'     => $new_alt,
			'verification'  => $verification,
		];
	}
}
