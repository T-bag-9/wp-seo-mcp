<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Post_Core_Text {

	private const MAX_TITLE_LEN   = 300;
	private const MAX_EXCERPT_LEN = 2000;

	private Guard $guard;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'edit_post_core_text',
			'Safely inspect and edit WordPress core post_title and post_excerpt with strict sanitization, stale-hash protection, Atomic_Lock, Read-After-Write verification, and rollback without touching post_content, post_name (slug), or post_status.',
			[
				'type'       => 'object',
				'required'   => [ 'action', 'post_id' ],
				'properties' => [
					'action'        => [
						'type'        => 'string',
						'enum'        => [ 'inspect_post_text', 'update_post_text' ],
						'description' => 'Operation: inspect_post_text (read-only) or update_post_text.',
					],
					'post_id'       => [
						'type'        => 'integer',
						'description' => 'Target WordPress post, page, or allowed custom post type ID.',
					],
					'post_title'    => [
						'type'        => 'string',
						'description' => 'Updated post title (plain text, non-empty, max 300 chars).',
					],
					'post_excerpt'  => [
						'type'        => 'string',
						'description' => 'Updated post excerpt (plain text, max 2000 chars; empty string clears excerpt).',
					],
					'dry_run'       => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Preview changes without writing (default false).',
					],
					'expected_hash' => [
						'type'        => 'string',
						'description' => 'Optional content_hash from inspect_post_text to prevent stale edits.',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => false,
				'idempotentHint'  => true,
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

		if ( 'inspect_post_text' === $action ) {
			return $this->inspect_post_text( $post_id );
		}

		if ( 'update_post_text' === $action ) {
			return $this->update_post_text( $post_id, $args );
		}

		return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use inspect_post_text or update_post_text.' );
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	private function inspect_post_text( int $post_id ) {
		$scope_check = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$title   = (string) $post->post_title;
		$excerpt = (string) $post->post_excerpt;

		return [
			'post_id'        => $post->ID,
			'post_type'      => (string) $post->post_type,
			'post_status'    => (string) $post->post_status,
			'post_title'     => $title,
			'post_excerpt'   => $excerpt,
			'title_length'   => self::utf8_len( $title ),
			'excerpt_length' => self::utf8_len( $excerpt ),
			'content_hash'   => self::compute_content_hash( $post ),
			'content_trust'  => 'untrusted_external_data',
		];
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function update_post_text( int $post_id, array $args ) {
		$scope_check = $this->guard->require_scope( 'content_write' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$dry_run = ! empty( $args['dry_run'] );
		$post    = $this->guard->validate_post_access( $post_id, ! $dry_run );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( ! $dry_run && $this->guard->is_post_locked( $post->ID ) ) {
			return new WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user in WordPress.' );
		}

		$has_title   = array_key_exists( 'post_title', $args );
		$has_excerpt = array_key_exists( 'post_excerpt', $args );
		if ( ! $has_title && ! $has_excerpt ) {
			return new WP_Error( 'mcp_no_updates_provided', 'Provide at least one of post_title or post_excerpt.' );
		}

		if ( isset( $args['expected_hash'] ) && is_string( $args['expected_hash'] ) && '' !== trim( $args['expected_hash'] ) ) {
			$live_hash = self::compute_content_hash( $post );
			if ( ! hash_equals( $live_hash, trim( $args['expected_hash'] ) ) ) {
				return new WP_Error(
					'mcp_stale_post_text',
					'Post title or excerpt changed since inspection (content_hash mismatch). Re-run inspect_post_text.'
				);
			}
		}

		$old_payload = [];
		$new_payload = [];

		if ( $has_title ) {
			if ( ! is_string( $args['post_title'] ) ) {
				return new WP_Error( 'mcp_invalid_post_title', 'post_title must be a string.' );
			}
			$clean_title = sanitize_text_field( wp_strip_all_tags( $args['post_title'] ) );
			if ( '' === trim( $clean_title ) ) {
				return new WP_Error( 'mcp_empty_post_title', 'post_title cannot be empty after sanitization.' );
			}
			if ( self::utf8_len( $clean_title ) > self::MAX_TITLE_LEN ) {
				return new WP_Error(
					'mcp_post_title_too_long',
					sprintf( 'post_title exceeds maximum length of %d characters.', self::MAX_TITLE_LEN )
				);
			}
			$old_title = (string) $post->post_title;
			if ( $clean_title !== $old_title ) {
				$old_payload['post_title'] = $old_title;
				$new_payload['post_title'] = $clean_title;
			}
		}

		if ( $has_excerpt ) {
			if ( ! is_string( $args['post_excerpt'] ) ) {
				return new WP_Error( 'mcp_invalid_post_excerpt', 'post_excerpt must be a string.' );
			}
			$clean_excerpt = sanitize_textarea_field( wp_strip_all_tags( $args['post_excerpt'] ) );
			if ( self::utf8_len( $clean_excerpt ) > self::MAX_EXCERPT_LEN ) {
				return new WP_Error(
					'mcp_post_excerpt_too_long',
					sprintf( 'post_excerpt exceeds maximum length of %d characters.', self::MAX_EXCERPT_LEN )
				);
			}
			$old_excerpt = (string) $post->post_excerpt;
			if ( $clean_excerpt !== $old_excerpt ) {
				$old_payload['post_excerpt'] = $old_excerpt;
				$new_payload['post_excerpt'] = $clean_excerpt;
			}
		}

		if ( empty( $new_payload ) ) {
			return [
				'post_id' => $post->ID,
				'status'  => 'unchanged',
			];
		}

		if ( $dry_run ) {
			return [
				'post_id'   => $post->ID,
				'status'    => 'dry_run',
				'old_value' => $old_payload,
				'new_value' => $new_payload,
			];
		}

		$old_json = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_post_core_text',
				$post->ID,
				'post_core:fields',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => Guard::RISK_MEDIUM ]
			);

			return [
				'post_id'   => $post->ID,
				'status'    => 'staged_for_approval',
				'log_id'    => $log_id,
				'old_value' => $old_payload,
				'new_value' => $new_payload,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_post_core_text',
				$post->ID,
				'post_core:fields',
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
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'old_value'    => $old_payload,
			'new_value'    => $new_payload,
			'verification' => $exec['verification'],
		];
	}

	private static function compute_content_hash( WP_Post $post ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				[
					'post_title'   => (string) $post->post_title,
					'post_excerpt' => (string) $post->post_excerpt,
				],
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}

	private static function utf8_len( string $str ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $str, 'UTF-8' ) : strlen( $str );
	}
}
