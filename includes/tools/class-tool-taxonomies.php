<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Taxonomies {

	private Guard $guard;

	private SEO_Adapter_Interface $adapter;

	public function __construct( Guard $guard, ?SEO_Adapter_Interface $adapter = null ) {
		$this->guard   = $guard;
		$this->adapter = $adapter ?? Native_Adapter::detect_active_adapter();
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_taxonomy_archive_health',
			'Audit public WordPress taxonomy archives (category, post_tag, etc.) for empty terms, thin tag archives, missing term descriptions, and missing active SEO plugin metadata.',
			[
				'type'       => 'object',
				'properties' => [
					'taxonomy' => [
						'type'        => 'string',
						'description' => 'Public taxonomy slug (default: category).',
					],
					'limit'    => [
						'type'        => 'integer',
						'description' => 'Maximum terms to inspect (default: 50, max: 100).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
			],
			'read_only'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$taxonomy = isset( $args['taxonomy'] ) && is_string( $args['taxonomy'] )
			? sanitize_key( $args['taxonomy'] )
			: 'category';

		$public_taxonomies = get_taxonomies( [ 'public' => true ], 'names' );
		if ( ! in_array( $taxonomy, $public_taxonomies, true ) ) {
			return new WP_Error(
				'mcp_invalid_taxonomy',
				sprintf( 'Taxonomy "%s" is not a public taxonomy.', $taxonomy )
			);
		}

		$limit = max( 1, min( 100, (int) ( $args['limit'] ?? 50 ) ) );
		$terms = get_terms(
			[
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => $limit,
			]
		);

		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		$findings = [];

		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			if ( ! $term instanceof WP_Term ) {
				continue;
			}

			$term_link = get_term_link( $term );
			$url       = is_wp_error( $term_link ) ? '' : (string) $term_link;
			$term_seo  = $this->adapter->get_term_seo( $term->term_id, $taxonomy ) ?? [];
			$seo_title = trim( (string) ( $term_seo['seo_title'] ?? '' ) );
			$seo_desc  = trim( (string) ( $term_seo['seo_description'] ?? '' ) );
			$robots    = isset( $term_seo['robots'] ) && is_array( $term_seo['robots'] ) ? array_map( 'strval', $term_seo['robots'] ) : [];

			if ( 0 === (int) $term->count ) {
				$findings[] = Finding_Formatter::make(
					'tax-' . $term->term_id . '-empty',
					'empty_taxonomy_term',
					'medium',
					1.0,
					'' !== $url ? [ $url ] : [],
					[ 'term_id' => $term->term_id, 'name' => $term->name, 'taxonomy' => $taxonomy, 'count' => 0 ],
					[ 'tool' => 'manage_seo_controls', 'summary' => 'Assign posts to this term, set noindex, or remove the empty term.', 'params' => [ 'term_id' => $term->term_id ] ],
					true
				);
			} elseif ( 'post_tag' === $taxonomy && 1 === (int) $term->count ) {
				$findings[] = Finding_Formatter::make(
					'tax-' . $term->term_id . '-thin-tag',
					'thin_tag_archive',
					'low',
					0.85,
					'' !== $url ? [ $url ] : [],
					[ 'term_id' => $term->term_id, 'name' => $term->name, 'count' => 1, 'robots' => $robots ],
					[ 'tool' => 'manage_seo_controls', 'summary' => 'Consolidate single-post tag archives or set them to noindex to avoid thin content.', 'params' => [ 'term_id' => $term->term_id ] ],
					true
				);
			}

			if ( '' === trim( (string) $term->description ) ) {
				$findings[] = Finding_Formatter::make(
					'tax-' . $term->term_id . '-no-desc',
					'missing_taxonomy_description',
					'low',
					0.9,
					'' !== $url ? [ $url ] : [],
					[ 'term_id' => $term->term_id, 'name' => $term->name, 'taxonomy' => $taxonomy ],
					[ 'tool' => 'manage_seo_controls', 'summary' => 'Add a concise archive description for users and search engines.', 'params' => [ 'term_id' => $term->term_id ] ],
					false
				);
			}

			if ( '' === $seo_title || '' === $seo_desc ) {
				$findings[] = Finding_Formatter::make(
					'tax-' . $term->term_id . '-no-seo-meta',
					'missing_taxonomy_seo_meta',
					'medium',
					0.9,
					'' !== $url ? [ $url ] : [],
					[
						'term_id'          => $term->term_id,
						'name'             => $term->name,
						'has_seo_title'    => '' !== $seo_title,
						'has_seo_desc'     => '' !== $seo_desc,
					],
					[ 'tool' => 'manage_seo_controls', 'summary' => sprintf( 'Configure custom %s SEO title and meta description for this taxonomy term.', strtoupper( $this->adapter->get_provider_name() ) ), 'params' => [ 'term_id' => $term->term_id, 'taxonomy' => $taxonomy ] ],
					false
				);
			}
		}

		return [
			'summary'       => [
				'taxonomy'       => $taxonomy,
				'scanned_terms'  => is_array( $terms ) ? count( $terms ) : 0,
				'findings_count' => count( $findings ),
			],
			'findings'      => $findings,
			'content_trust' => 'untrusted_external_data',
		];
	}
}
