<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Performance\Perf_LCP_Media_Engine;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consolidated read-only MCP tool for LCP/CLS HTML audit, plugin/theme/3p asset attribution,
 * Persian/RTL font loading diagnostics, and oversized media detection.
 */
class Tool_Assets_LCP {

	private Guard $guard;
	private Perf_LCP_Media_Engine $engine;

	public function __construct( Guard $guard, ?Perf_LCP_Media_Engine $engine = null ) {
		$this->guard  = $guard;
		$this->engine = $engine ?? new Perf_LCP_Media_Engine();
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_assets_and_lcp',
			'Audit page LCP/CLS image signals, plugin/theme/third-party script & stylesheet attribution, Persian/RTL font bottlenecks, oversized media, and unused media attachments.',
			[
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => [
					'action'  => [
						'type'        => 'string',
						'enum'        => [
							'audit_page_lcp_cls',
							'audit_page_assets',
							'audit_persian_fonts',
							'audit_oversized_media',
							'audit_unused_media',
							'full_page_audit',
						],
						'description' => 'LCP/asset/font/media diagnostic action to perform.',
					],
					'post_id' => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Optional WordPress post ID (validated via Guard).',
					],
					'url'     => [
						'type'        => 'string',
						'description' => 'Optional same-site URL (defaults to home_url).',
					],
					'min_kb'  => [
						'type'        => 'integer',
						'minimum'     => 50,
						'maximum'     => 5000,
						'default'     => 300,
						'description' => 'Minimum image file size in KB for audit_oversized_media (50..5000, default 300).',
					],
					'limit'   => [
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 50,
						'default'     => 20,
						'description' => 'Max oversized or unused media items to return (1..50, default 20).',
					],
					'page'    => [
						'type'        => 'integer',
						'minimum'     => 1,
						'default'     => 1,
						'description' => 'Pagination page number for audit_unused_media (default 1).',
					],
				],
				'required'             => [ 'action' ],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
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
		$scope = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$action  = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';
		$post_id = max( 0, (int) ( $args['post_id'] ?? 0 ) );
		$min_kb  = max( 50, min( 5000, (int) ( $args['min_kb'] ?? 300 ) ) );
		$limit   = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
		$page    = max( 1, (int) ( $args['page'] ?? 1 ) );

		if ( 'audit_oversized_media' === $action ) {
			return array_merge(
				[ 'action' => $action ],
				$this->engine->audit_oversized_media( $min_kb, $limit )
			);
		}

		if ( 'audit_unused_media' === $action ) {
			return array_merge(
				[ 'action' => $action ],
				$this->engine->audit_unused_media( $limit, $page )
			);
		}

		$target_url = $this->resolve_target_url( $args, $post_id );
		if ( is_wp_error( $target_url ) ) {
			return $target_url;
		}

		switch ( $action ) {
			case 'audit_page_lcp_cls':
				return array_merge( [ 'action' => $action ], $this->engine->audit_page_lcp_cls( $target_url, $post_id ) );

			case 'audit_page_assets':
				return array_merge( [ 'action' => $action ], $this->engine->audit_page_assets( $target_url, $post_id ) );

			case 'audit_persian_fonts':
				return array_merge( [ 'action' => $action ], $this->engine->audit_persian_fonts( $target_url, $post_id ) );

			case 'full_page_audit':
				$probe = Safe_HTTP_Probe::probe(
					$target_url,
					[
						'same_site_only' => true,
						'include_body'   => true,
						'timeout'        => 5,
					]
				);
				$html = ! empty( $probe['ok'] ) ? (string) ( $probe['body'] ?? '' ) : null;
				if ( null === $html ) {
					return [
						'action'        => 'full_page_audit',
						'url'           => $target_url,
						'post_id'       => $post_id,
						'probe_state'   => (string) ( $probe['state'] ?? Safe_HTTP_Probe::STATE_NETWORK_ERROR ),
						'waf_signature' => (string) ( $probe['waf_signature'] ?? '' ),
						'error'         => (string) ( $probe['error'] ?? '' ),
						'findings'      => [],
					];
				}
				$lcp    = $this->engine->audit_page_lcp_cls( $target_url, $post_id, $html );
				$assets = $this->engine->audit_page_assets( $target_url, $post_id, $html );
				$fonts  = $this->engine->audit_persian_fonts( $target_url, $post_id, $html );
				$media  = $this->engine->audit_oversized_media( $min_kb, $limit );

				return [
					'action'          => 'full_page_audit',
					'url'             => $target_url,
					'post_id'         => $post_id,
					'probe_state'     => (string) ( $probe['state'] ?? Safe_HTTP_Probe::STATE_OK ),
					'lcp_cls'         => $lcp,
					'assets'          => $assets,
					'persian_fonts'   => $fonts,
					'oversized_media' => $media,
					'findings'        => array_merge(
						$lcp['findings'] ?? [],
						$assets['findings'] ?? [],
						$fonts['findings'] ?? [],
						$media['findings'] ?? []
					),
				];

			default:
				return new WP_Error(
					'mcp_invalid_action',
					'Invalid action. Use audit_page_lcp_cls, audit_page_assets, audit_persian_fonts, audit_oversized_media, audit_unused_media, or full_page_audit.'
				);
		}
	}

	/**
	 * @param array<string, mixed> $args
	 * @return string|WP_Error
	 */
	private function resolve_target_url( array $args, int $post_id ) {
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$link = get_permalink( $post_id );
			if ( is_string( $link ) && '' !== $link ) {
				return $link;
			}
		}

		$raw_url = isset( $args['url'] ) && is_string( $args['url'] ) ? trim( $args['url'] ) : '';
		return '' !== $raw_url ? $raw_url : home_url( '/' );
	}
}
