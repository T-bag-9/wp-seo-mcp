<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\Competitor_Intelligence_Engine;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Competitor_Intelligence {

	private Guard $guard;
	private Competitor_Intelligence_Engine $engine;

	public function __construct( Guard $guard, Competitor_Intelligence_Engine $engine ) {
		$this->guard  = $guard;
		$this->engine = $engine;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'analyze_competitors',
			'SSRF-hardened external competitor URL inspection (inspect_url) and structural/content/schema gap comparison against a site post (compare_with_post) for 1..3 competitor URLs.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'          => [
						'type'        => 'string',
						'enum'        => [ 'inspect_url', 'compare_with_post' ],
						'description' => 'Operation to execute.',
					],
					'url'             => [
						'type'        => 'string',
						'description' => 'Public HTTPS competitor URL for inspect_url.',
					],
					'post_id'         => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Internal WordPress post/page ID for compare_with_post.',
					],
					'competitor_urls' => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string' ],
						'description' => 'List of 1..3 public HTTPS competitor URLs for compare_with_post.',
					],
					'force_refresh'   => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Bypass 24h transient cache (default false).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => true,
			],
			'read_only'
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function handle( array $args ) {
		$scope = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$action        = sanitize_key( (string) ( $args['action'] ?? '' ) );
		$force_refresh = ! empty( $args['force_refresh'] );

		if ( 'inspect_url' === $action ) {
			$url = isset( $args['url'] ) && is_string( $args['url'] ) ? $args['url'] : '';
			return $this->engine->inspect_url( $url, $force_refresh );
		}

		if ( 'compare_with_post' === $action ) {
			$post_id         = (int) ( $args['post_id'] ?? 0 );
			$competitor_urls = isset( $args['competitor_urls'] ) && is_array( $args['competitor_urls'] ) ? $args['competitor_urls'] : [];
			return $this->engine->compare_with_post( $post_id, $competitor_urls, $force_refresh );
		}

		return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use inspect_url or compare_with_post.' );
	}
}
