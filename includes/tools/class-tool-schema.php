<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Schema {

	private const REQUIRED_FIELDS_BY_TYPE = [
		'Article'                 => [ 'headline', 'author', 'datePublished' ],
		'BlogPosting'             => [ 'headline', 'author', 'datePublished' ],
		'NewsArticle'             => [ 'headline', 'author', 'datePublished' ],
		'Course'                  => [ 'name', 'description', 'provider' ],
		'FAQPage'                 => [ 'mainEntity' ],
		'LocalBusiness'           => [ 'name', 'address' ],
		'EducationalOrganization' => [ 'name', 'address' ],
	];

	/**
	 * تفکیک دقیق «اعتبار ساختاری Schema.org» از «واجد شرایط بودن برای نمایش Rich Result در گوگل».
	 *
	 * @return array{schema_type: string, rich_result_status: string, eligible_broadly: bool, note: string}
	 */
	public static function get_rich_result_policy( string $schema_type ): array {
		$type = trim( $schema_type );
		switch ( $type ) {
			case 'FAQPage':
				return [
					'schema_type'        => $type,
					'rich_result_status' => 'restricted',
					'eligible_broadly'   => false,
					'note'               => 'Structurally valid for semantic clarity and machine parsing, but Google restricts FAQ rich results primarily to authoritative government and health websites (since Aug 2023).',
				];

			case 'HowTo':
				return [
					'schema_type'        => $type,
					'rich_result_status' => 'deprecated_rich_result',
					'eligible_broadly'   => false,
					'note'               => 'Google deprecated HowTo rich results across desktop and mobile; use only for semantic structure, not rich snippet expectations.',
				];

			case 'Course':
			case 'Product':
			case 'Article':
			case 'BlogPosting':
			case 'NewsArticle':
			case 'LocalBusiness':
			case 'EducationalOrganization':
			case 'Event':
			case 'Recipe':
			case 'Review':
				return [
					'schema_type'        => $type,
					'rich_result_status' => 'eligible_subject_to_guidelines',
					'eligible_broadly'   => true,
					'note'               => 'Eligible for Google rich results or structured search features when all required properties and content quality policies are met.',
				];

			default:
				return [
					'schema_type'        => '' !== $type ? $type : 'Unknown',
					'rich_result_status' => 'entity_graph_only',
					'eligible_broadly'   => false,
					'note'               => 'Anchors Knowledge Graph and entity relationships; does not trigger a standalone SERP rich snippet.',
				];
		}
	}

	private Guard $guard;

	private SEO_Adapter_Interface $adapter;

	public function __construct( Guard $guard, ?SEO_Adapter_Interface $adapter = null ) {
		$this->guard   = $guard;
		$this->adapter = $adapter ?? Native_Adapter::detect_active_adapter();
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_schema_markup',
			'Audit active SEO plugin Schema (JSON-LD) metadata stored for published posts/pages and report missing or incomplete required schema fields.',
			[
				'type'       => 'object',
				'properties' => [
					'post_id'   => [
						'type'        => 'integer',
						'description' => 'Optional specific post ID to audit.',
					],
					'post_type' => [
						'type'        => 'string',
						'description' => 'Optional allowed post type filter.',
					],
					'limit'     => [
						'type'        => 'integer',
						'description' => 'Maximum posts to audit (default: 20, max: 50).',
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
		$posts = [];

		if ( ! empty( $args['post_id'] ) ) {
			$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$limit         = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
			$allowed_types = $this->guard->get_allowed_post_types();
			$post_types    = $allowed_types;

			if ( ! empty( $args['post_type'] ) && is_string( $args['post_type'] ) ) {
				$requested = sanitize_key( $args['post_type'] );
				if ( in_array( $requested, $allowed_types, true ) ) {
					$post_types = [ $requested ];
				}
			}

			$query = new WP_Query(
				[
					'post_type'      => $post_types,
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				]
			);

			$posts = $query->posts;
		}

		$findings           = [];
		$schema_evaluations = [];
		$posts_with_schema  = 0;

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$schemas   = $this->adapter->get_post_schemas( $post->ID );
			$overrides = class_exists( Schema_Runtime::class ) ? Schema_Runtime::get_overrides( $post->ID ) : [ 'entities' => [] ];
			$ov_ents   = isset( $overrides['entities'] ) && is_array( $overrides['entities'] ) ? $overrides['entities'] : [];

			foreach ( $ov_ents as $ent_key => $ent_node ) {
				if ( is_array( $ent_node ) && ! empty( $ent_node['@type'] ) ) {
					$schemas[ 'mcp_override:' . (string) $ent_key ] = $ent_node;
				}
			}

			$permalink = (string) get_permalink( $post );

			if ( empty( $schemas ) ) {
				$findings[] = Finding_Formatter::make(
					'schema-' . $post->ID . '-missing',
					'missing_schema_markup',
					'medium',
					0.9,
					[ $permalink ],
					[ 'post_id' => $post->ID, 'post_type' => $post->post_type, 'wp_title' => get_the_title( $post ) ],
					[ 'tool' => 'manage_schema_graph', 'summary' => sprintf( 'Assign an appropriate Schema template (e.g., Article, Course, Organization, or FAQPage) via %s or manage_schema_graph.', strtoupper( $this->adapter->get_provider_name() ) ), 'params' => [ 'post_id' => $post->ID ] ],
					false
				);
				continue;
			}

			$posts_with_schema++;
			$post_eval_items = [];

			foreach ( $schemas as $meta_key => $schema ) {
				$type = $this->extract_schema_type( is_array( $schema ) ? $schema : [] );
				if ( '' === $type ) {
					continue;
				}

				$policy  = self::get_rich_result_policy( $type );
				$dynamic = ! empty( $schema['metadata']['dynamic'] );
				$missing = [];

				if ( ! $dynamic && isset( self::REQUIRED_FIELDS_BY_TYPE[ $type ] ) ) {
					foreach ( self::REQUIRED_FIELDS_BY_TYPE[ $type ] as $req_field ) {
						if ( ! $this->has_non_empty_field( $schema, $req_field ) ) {
							$missing[] = $req_field;
						}
					}
				}

				$post_eval_items[] = [
					'source_key'              => (string) $meta_key,
					'schema_type'             => $type,
					'structural_validity'     => empty( $missing ) ? 'valid' : 'incomplete',
					'missing_fields'          => $missing,
					'rich_result_eligibility' => $policy,
				];

				if ( ! empty( $missing ) ) {
					$findings[] = Finding_Formatter::make(
						'schema-' . $post->ID . '-' . sanitize_key( $type ),
						'incomplete_schema_markup',
						'medium',
						0.85,
						[ $permalink ],
						[
							'post_id'        => $post->ID,
							'meta_key'       => $meta_key,
							'schema_type'    => $type,
							'missing_fields' => $missing,
						],
						[ 'tool' => 'manage_schema_graph', 'summary' => sprintf( 'Populate missing required %s schema fields: %s.', $type, implode( ', ', $missing ) ), 'params' => [ 'post_id' => $post->ID ] ],
						false
					);
				}
			}

			if ( ! empty( $post_eval_items ) ) {
				$schema_evaluations[] = [
					'post_id'  => $post->ID,
					'url'      => $permalink,
					'entities' => $post_eval_items,
				];
			}
		}

		return [
			'summary'            => [
				'scanned_posts'     => count( $posts ),
				'posts_with_schema' => $posts_with_schema,
				'findings_count'    => count( $findings ),
			],
			'schema_evaluations' => $schema_evaluations,
			'findings'           => $findings,
			'content_trust'      => 'untrusted_external_data',
		];
	}

	private function extract_schema_type( array $schema ): string {
		if ( ! empty( $schema['@type'] ) && is_string( $schema['@type'] ) ) {
			return $schema['@type'];
		}
		if ( ! empty( $schema['metadata']['type'] ) && is_string( $schema['metadata']['type'] ) ) {
			return $schema['metadata']['type'];
		}
		return '';
	}

	private function has_non_empty_field( array $schema, string $field ): bool {
		if ( ! array_key_exists( $field, $schema ) ) {
			return false;
		}
		$val = $schema[ $field ];
		if ( is_string( $val ) ) {
			return '' !== trim( $val );
		}
		return ! empty( $val );
	}
}
