<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\Optimization_Bundle_Compiler;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Optimization_Bundle {

	private Guard $guard;
	private Optimization_Bundle_Compiler $compiler;

	public function __construct( Guard $guard, Optimization_Bundle_Compiler $compiler ) {
		$this->guard    = $guard;
		$this->compiler = $compiler;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'compile_optimization_bundle',
			'Compile, pre-commit lint (SERP pixel width, cross-bundle/site cannibalization, live target locks), and stage a multi-surface SEO/content sprint bundle (seo_meta, post_core, media_meta, elementor_widget, gutenberg_block, classic_html_node, schema_patch) under one unified batch_id with optional Client_Approval_Portal link.',
			[
				'type'       => 'object',
				'required'   => [ 'action', 'operations' ],
				'properties' => [
					'action'               => [
						'type'        => 'string',
						'enum'        => [ 'lint_bundle', 'stage_bundle' ],
						'description' => 'lint_bundle (read-only pre-commit check) or stage_bundle (stages under unified batch_id).',
					],
					'operations'           => [
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => 25,
						'description' => '1..25 heterogeneous operations: {op_type, post_id, ...}.',
						'items'       => [
							'type'       => 'object',
							'required'   => [ 'op_type', 'post_id' ],
							'properties' => [
								'op_type' => [
									'type' => 'string',
									'enum' => [
										'seo_meta',
										'post_core',
										'media_meta',
										'elementor_widget',
										'gutenberg_block',
										'classic_html_node',
										'schema_patch',
										'internal_link',
										'redirect',
									],
								],
								'post_id' => [ 'type' => 'integer' ],
							],
							'additionalProperties' => true,
						],
					],
					'bundle_label'         => [
						'type'        => 'string',
						'description' => 'Optional slug/label prefix for the generated batch_id.',
					],
					'create_approval_link' => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'For stage_bundle: immediately issue a Client_Approval_Portal link for the staged batch_id.',
					],
					'ttl_hours'            => [
						'type'        => 'integer',
						'description' => 'Optional approval link TTL in hours (1..168, default 72).',
					],
					'client_label'         => [
						'type'        => 'string',
						'description' => 'Optional client label for the approval portal.',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => false,
				'idempotentHint'  => false,
				'openWorldHint'   => false,
			]
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function handle( array $args ) {
		$action     = sanitize_key( (string) ( $args['action'] ?? '' ) );
		$operations = isset( $args['operations'] ) && is_array( $args['operations'] ) ? $args['operations'] : [];

		if ( 'lint_bundle' === $action ) {
			$scope = $this->guard->require_scope( 'read_only' );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			$res = $this->compiler->lint_bundle( $operations );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			unset( $res['_compiled_items'] );
			return $res;
		}

		if ( 'stage_bundle' === $action ) {
			return $this->compiler->stage_bundle(
				$operations,
				[
					'bundle_label'         => $args['bundle_label'] ?? '',
					'create_approval_link' => ! empty( $args['create_approval_link'] ),
					'ttl_hours'            => $args['ttl_hours'] ?? 72,
					'client_label'         => $args['client_label'] ?? '',
				]
			);
		}

		return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use lint_bundle or stage_bundle.' );
	}
}
