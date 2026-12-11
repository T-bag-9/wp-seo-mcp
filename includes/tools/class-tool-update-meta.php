<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Update_Meta {

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, SEO_Adapter_Interface $adapter, Audit_Logger $logger ) {
		$this->guard   = $guard;
		$this->adapter = $adapter;
		$this->logger  = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'update_seo_metadata',
			'Update SEO metadata (title, meta description, focus keyword, canonical URL) for a WordPress post or page. Respects execution mode (read_only, staging queue, or live_safe with automatic rollback snapshot).',
			[
				'type'       => 'object',
				'required'   => [ 'post_id' ],
				'properties' => [
					'post_id'       => [
						'type'        => 'integer',
						'description' => 'Target WordPress post or page ID.',
					],
					'title'         => [
						'type'        => 'string',
						'description' => 'New SEO title (recommended 45-60 characters).',
					],
					'description'   => [
						'type'        => 'string',
						'description' => 'New meta description (recommended 120-155 characters).',
					],
					'focus_keyword' => [
						'type'        => 'string',
						'description' => 'Primary focus keyword.',
					],
					'canonical'     => [
						'type'        => 'string',
						'description' => 'Optional canonical URL.',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			],
			'meta_write'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		$post    = $this->guard->validate_post_access( $post_id, true );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return new WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user in WordPress.' );
		}

		$field_limits = [
			'title'         => 120,
			'description'   => 320,
			'focus_keyword' => 250,
			'canonical'     => 500,
		];

		$updates = [];
		foreach ( $field_limits as $field => $max_len ) {
			if ( ! array_key_exists( $field, $args ) || ! is_string( $args[ $field ] ) ) {
				continue;
			}

			if ( 'canonical' === $field ) {
				$raw_can = trim( $args[ $field ] );
				if ( '' === $raw_can ) {
					$clean = '';
				} else {
					if ( 0 === strpos( $raw_can, '//' ) ) {
						return new WP_Error( 'mcp_invalid_canonical', 'canonical must be a valid http/https URL or empty string to clear.' );
					}
					$clean  = esc_url_raw( $raw_can );
					$scheme = '' !== $clean ? strtolower( (string) wp_parse_url( $clean, PHP_URL_SCHEME ) ) : '';
					if ( '' === $clean || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
						return new WP_Error( 'mcp_invalid_canonical', 'canonical must be a valid http/https URL or empty string to clear.' );
					}
				}
			} else {
				$clean = $this->guard->sanitize_seo_text( $args[ $field ], $max_len );
			}

			$updates[ $field ] = $clean;
		}

		if ( empty( $updates ) ) {
			return new WP_Error(
				'mcp_no_fields_provided',
				'Provide at least one SEO field to update (title, description, focus_keyword, or canonical).'
			);
		}

		$is_staging = $this->guard->should_stage_changes();
		$changes    = [];

		foreach ( $updates as $field => $new_value ) {
			$old_value = $this->adapter->get_field( $post->ID, $field );

			if ( $old_value === $new_value ) {
				$changes[] = [
					'field'  => $field,
					'status' => 'unchanged',
				];
				continue;
			}

			$field_key = 'seo:' . $field;

			if ( $is_staging ) {
				$log_id = $this->logger->record(
					'update_seo_metadata',
					$post->ID,
					$field_key,
					$old_value,
					$new_value,
					Audit_Logger::STATUS_PENDING,
					[ 'risk_level' => Guard::RISK_LOW ]
				);

				$changes[] = [
					'field'     => $field,
					'status'    => 'staged_for_approval',
					'log_id'    => $log_id,
					'old_value' => $old_value,
					'new_value' => $new_value,
				];
			} else {
				$saved = $this->adapter->update_field( $post->ID, $field, $new_value );
				if ( ! $saved ) {
					return new WP_Error(
						'mcp_meta_save_failed',
						sprintf( 'Failed to save SEO field "%s".', $field )
					);
				}

				$verification = $this->logger->verify_mutation( $post->ID, $field_key, $new_value );

				$log_id = $this->logger->record(
					'update_seo_metadata',
					$post->ID,
					$field_key,
					$old_value,
					$new_value,
					Audit_Logger::STATUS_APPLIED,
					[ 'risk_level' => Guard::RISK_LOW ]
				);

				$changes[] = [
					'field'        => $field,
					'status'       => 'applied',
					'log_id'       => $log_id,
					'old_value'    => $old_value,
					'new_value'    => $new_value,
					'verification' => $verification,
				];
			}
		}

		return [
			'post_id'      => $post->ID,
			'seo_provider' => $this->adapter->get_provider_name(),
			'mode'         => $this->guard->get_execution_mode(),
			'changes'      => $changes,
		];
	}
}
