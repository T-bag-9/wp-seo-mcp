<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_SEO_Controls {

	private const ALLOWED_ROBOTS = [
		'index',
		'noindex',
		'follow',
		'nofollow',
		'noarchive',
		'nosnippet',
		'noimageindex',
	];

	private Guard $guard;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'manage_seo_controls',
			'Read or safely manage active SEO plugin robots directives (always staged), Open Graph / Twitter social metadata, featured images, and public taxonomy archive SEO settings.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'               => [
						'type'        => 'string',
						'enum'        => [ 'get_controls', 'set_robots', 'set_social', 'set_featured_image', 'set_taxonomy_seo' ],
						'description' => 'Operation to perform.',
					],
					'post_id'              => [
						'type'        => 'integer',
						'description' => 'WordPress post/page ID (for post actions).',
					],
					'directives'           => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string', 'enum' => self::ALLOWED_ROBOTS ],
						'description' => 'Robots directives for set_robots.',
					],
					'og_title'             => [ 'type' => 'string' ],
					'og_description'       => [ 'type' => 'string' ],
					'og_image_id'          => [ 'type' => 'integer' ],
					'twitter_title'        => [ 'type' => 'string' ],
					'twitter_description'  => [ 'type' => 'string' ],
					'twitter_use_facebook' => [ 'type' => 'boolean' ],
					'attachment_id'        => [
						'type'        => 'integer',
						'description' => 'Image attachment ID for set_featured_image.',
					],
					'term_id'              => [
						'type'        => 'integer',
						'description' => 'Taxonomy term ID (for get_controls or set_taxonomy_seo).',
					],
					'taxonomy'             => [
						'type'        => 'string',
						'description' => 'Public taxonomy slug (for get_controls or set_taxonomy_seo).',
					],
					'seo_title'            => [ 'type' => 'string' ],
					'seo_description'      => [ 'type' => 'string' ],
					'term_description'     => [ 'type' => 'string' ],
					'robots'               => [
						'type'  => 'array',
						'items' => [ 'type' => 'string', 'enum' => self::ALLOWED_ROBOTS ],
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			]
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		switch ( $action ) {
			case 'get_controls':
				return $this->get_controls( $args );

			case 'set_robots':
				return $this->set_robots( $args );

			case 'set_social':
				return $this->set_social( $args );

			case 'set_featured_image':
				return $this->set_featured_image( $args );

			case 'set_taxonomy_seo':
				return $this->set_taxonomy_seo( $args );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use get_controls, set_robots, set_social, set_featured_image, or set_taxonomy_seo.' );
		}
	}

	/**
	 * @return array|WP_Error
	 */
	private function get_controls( array $args ) {
		if ( ! empty( $args['term_id'] ) && ! empty( $args['taxonomy'] ) ) {
			$term_id  = (int) $args['term_id'];
			$taxonomy = sanitize_key( (string) $args['taxonomy'] );

			if ( ! $this->is_public_taxonomy( $taxonomy ) ) {
				return new WP_Error( 'mcp_invalid_taxonomy', sprintf( 'Taxonomy "%s" is not a public taxonomy.', $taxonomy ) );
			}

			$data = $this->logger->read_taxonomy_seo( $term_id, $taxonomy );
			if ( null === $data ) {
				return new WP_Error( 'mcp_term_not_found', 'Taxonomy term not found.' );
			}

			return [
				'scope'         => 'taxonomy',
				'term_id'       => $term_id,
				'taxonomy'      => $taxonomy,
				'controls'      => $data,
				'content_trust' => 'untrusted_external_data',
			];
		}

		$post_id = (int) ( $args['post_id'] ?? 0 );
		$post    = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		return [
			'scope'         => 'post',
			'post_id'       => $post->ID,
			'controls'      => [
				'robots'            => $this->logger->read_robots_control( $post->ID ),
				'social'            => $this->logger->read_social_control( $post->ID ),
				'featured_image_id' => (int) $this->logger->read_featured_image_control( $post->ID ),
			],
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function set_robots( array $args ) {
		$scope_check = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->validate_writable_post( (int) ( $args['post_id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$raw_directives = isset( $args['directives'] ) && is_array( $args['directives'] ) ? $args['directives'] : null;
		if ( null === $raw_directives ) {
			return new WP_Error( 'mcp_missing_directives', 'directives array is required for set_robots.' );
		}

		$clean = $this->sanitize_robots_list( $raw_directives );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$old_directives = $this->logger->read_robots_control( $post->ID );
		$old_json       = (string) wp_json_encode( $old_directives, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json       = (string) wp_json_encode( $clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $old_json === $new_json ) {
			return [
				'post_id'    => $post->ID,
				'status'     => 'unchanged',
				'directives' => $clean,
			];
		}

		$warnings         = [];
		$preflight_impact = null;
		if ( in_array( 'noindex', $clean, true ) && 'publish' === $post->post_status ) {
			$warnings[] = 'Target post is currently published; verify sitemap exclusion and GSC traffic before approving noindex.';
			if ( class_exists( Preflight_Analyzer::class ) ) {
				$preflight        = new Preflight_Analyzer( Native_Adapter::detect_active_adapter(), $this->guard, null, class_exists( GSC_Store::class ) ? new GSC_Store() : null );
				$preflight_impact = $preflight->analyze_url_impact( $post->ID, '', 'noindex' );
			}
		}

		// RISK_HIGH: always staged even in live_safe mode
		$this->guard->should_stage_changes( Guard::RISK_HIGH );

		$log_id = $this->logger->record(
			'manage_seo_controls',
			$post->ID,
			'control:robots',
			$old_json,
			$new_json,
			Audit_Logger::STATUS_PENDING,
			[ 'risk_level' => Guard::RISK_HIGH ]
		);

		$result = [
			'post_id'    => $post->ID,
			'status'     => 'staged_for_approval',
			'risk'       => Guard::RISK_HIGH,
			'log_id'     => $log_id,
			'old_value'  => $old_directives,
			'new_value'  => $clean,
		];
		if ( ! empty( $warnings ) ) {
			$result['warnings'] = $warnings;
		}
		if ( null !== $preflight_impact ) {
			$result['preflight_impact'] = $preflight_impact;
		}

		return $result;
	}

	/**
	 * @return array|WP_Error
	 */
	private function set_social( array $args ) {
		$scope_check = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->validate_writable_post( (int) ( $args['post_id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$updates = [];
		if ( array_key_exists( 'og_title', $args ) && is_string( $args['og_title'] ) ) {
			$updates['og_title'] = $this->guard->sanitize_seo_text( $args['og_title'], 120 );
		}
		if ( array_key_exists( 'og_description', $args ) && is_string( $args['og_description'] ) ) {
			$updates['og_description'] = $this->guard->sanitize_seo_text( $args['og_description'], 320 );
		}
		if ( array_key_exists( 'twitter_title', $args ) && is_string( $args['twitter_title'] ) ) {
			$updates['twitter_title'] = $this->guard->sanitize_seo_text( $args['twitter_title'], 120 );
		}
		if ( array_key_exists( 'twitter_description', $args ) && is_string( $args['twitter_description'] ) ) {
			$updates['twitter_description'] = $this->guard->sanitize_seo_text( $args['twitter_description'], 320 );
		}
		if ( array_key_exists( 'twitter_use_facebook', $args ) ) {
			$updates['twitter_use_facebook'] = ! empty( $args['twitter_use_facebook'] ) ? 'on' : 'off';
		}
		if ( array_key_exists( 'og_image_id', $args ) ) {
			$img_id = (int) $args['og_image_id'];
			if ( $img_id > 0 ) {
				if ( ! wp_attachment_is_image( $img_id ) ) {
					return new WP_Error( 'mcp_invalid_image', 'og_image_id is not a valid image attachment.' );
				}
				$updates['og_image_id'] = (string) $img_id;
				$updates['og_image']    = (string) wp_get_attachment_url( $img_id );
			} else {
				$updates['og_image_id'] = '';
				$updates['og_image']    = '';
			}
		}

		if ( empty( $updates ) ) {
			return new WP_Error( 'mcp_no_fields_provided', 'Provide at least one social metadata field to update.' );
		}

		$current_all = $this->logger->read_social_control( $post->ID );
		$old_subset  = [];
		$new_subset  = [];
		foreach ( $updates as $k => $v ) {
			if ( (string) ( $current_all[ $k ] ?? '' ) !== (string) $v ) {
				$old_subset[ $k ] = (string) ( $current_all[ $k ] ?? '' );
				$new_subset[ $k ] = (string) $v;
			}
		}

		if ( empty( $new_subset ) ) {
			return [
				'post_id' => $post->ID,
				'status'  => 'unchanged',
			];
		}

		$old_json = (string) wp_json_encode( $old_subset, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_subset, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
			$log_id = $this->logger->record(
				'manage_seo_controls',
				$post->ID,
				'control:social',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING
			);

			return [
				'post_id'   => $post->ID,
				'status'    => 'staged_for_approval',
				'log_id'    => $log_id,
				'old_value' => $old_subset,
				'new_value' => $new_subset,
			];
		}

		if ( ! $this->logger->write_social_control( $post->ID, $new_subset ) ) {
			return new WP_Error( 'mcp_social_save_failed', 'Failed to update social metadata.' );
		}

		$verification = $this->logger->verify_mutation( $post->ID, 'control:social', $new_json );

		$log_id = $this->logger->record(
			'manage_seo_controls',
			$post->ID,
			'control:social',
			$old_json,
			$new_json,
			Audit_Logger::STATUS_APPLIED
		);

		return [
			'post_id'      => $post->ID,
			'status'       => 'applied',
			'log_id'       => $log_id,
			'old_value'    => $old_subset,
			'new_value'    => $new_subset,
			'verification' => $verification,
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function set_featured_image( array $args ) {
		$scope_check = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->validate_writable_post( (int) ( $args['post_id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$attachment_id = (int) ( $args['attachment_id'] ?? 0 );
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'mcp_invalid_image', 'attachment_id must be a valid image attachment (> 0).' );
		}

		$old_id = $this->logger->read_featured_image_control( $post->ID );
		$new_id = (string) $attachment_id;

		if ( $old_id === $new_id ) {
			return [
				'post_id'       => $post->ID,
				'attachment_id' => $attachment_id,
				'status'        => 'unchanged',
			];
		}

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
			$log_id = $this->logger->record(
				'manage_seo_controls',
				$post->ID,
				'control:featured_image',
				$old_id,
				$new_id,
				Audit_Logger::STATUS_PENDING
			);

			return [
				'post_id'   => $post->ID,
				'status'    => 'staged_for_approval',
				'log_id'    => $log_id,
				'old_value' => $old_id,
				'new_value' => $new_id,
			];
		}

		if ( ! $this->logger->write_featured_image_control( $post->ID, $new_id ) ) {
			return new WP_Error( 'mcp_featured_image_save_failed', 'Failed to set featured image.' );
		}

		$verification = $this->logger->verify_mutation( $post->ID, 'control:featured_image', $new_id );

		$log_id = $this->logger->record(
			'manage_seo_controls',
			$post->ID,
			'control:featured_image',
			$old_id,
			$new_id,
			Audit_Logger::STATUS_APPLIED
		);

		return [
			'post_id'      => $post->ID,
			'status'       => 'applied',
			'log_id'       => $log_id,
			'old_value'    => $old_id,
			'new_value'    => $new_id,
			'verification' => $verification,
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function set_taxonomy_seo( array $args ) {
		$scope_check = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		if ( array_key_exists( 'robots', $args ) ) {
			$tech_scope = $this->guard->require_scope( 'technical_admin' );
			if ( is_wp_error( $tech_scope ) ) {
				return $tech_scope;
			}
		}

		if ( ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Write operations are blocked.' );
		}

		if ( ! current_user_can( 'manage_categories' ) ) {
			return new WP_Error( 'mcp_capability_denied', 'Bound user lacks manage_categories capability.' );
		}

		$term_id  = (int) ( $args['term_id'] ?? 0 );
		$taxonomy = isset( $args['taxonomy'] ) && is_string( $args['taxonomy'] ) ? sanitize_key( $args['taxonomy'] ) : '';

		if ( $term_id <= 0 || '' === $taxonomy || ! $this->is_public_taxonomy( $taxonomy ) ) {
			return new WP_Error( 'mcp_invalid_taxonomy_term', 'Valid term_id and public taxonomy are required.' );
		}

		$current = $this->logger->read_taxonomy_seo( $term_id, $taxonomy );
		if ( null === $current ) {
			return new WP_Error( 'mcp_term_not_found', 'Taxonomy term not found.' );
		}

		$updates = [];
		if ( array_key_exists( 'seo_title', $args ) && is_string( $args['seo_title'] ) ) {
			$updates['seo_title'] = $this->guard->sanitize_seo_text( $args['seo_title'], 120 );
		}
		if ( array_key_exists( 'seo_description', $args ) && is_string( $args['seo_description'] ) ) {
			$updates['seo_description'] = $this->guard->sanitize_seo_text( $args['seo_description'], 320 );
		}
		if ( array_key_exists( 'term_description', $args ) && is_string( $args['term_description'] ) ) {
			$updates['term_description'] = sanitize_textarea_field( $args['term_description'] );
		}

		$risk = Guard::RISK_MEDIUM;
		if ( array_key_exists( 'robots', $args ) && is_array( $args['robots'] ) ) {
			$clean_robots = $this->sanitize_robots_list( $args['robots'] );
			if ( is_wp_error( $clean_robots ) ) {
				return $clean_robots;
			}
			$updates['robots'] = $clean_robots;
			if ( in_array( 'noindex', $clean_robots, true ) ) {
				$risk = Guard::RISK_HIGH;
			}
		}

		if ( empty( $updates ) ) {
			return new WP_Error( 'mcp_no_fields_provided', 'Provide at least one taxonomy field to update (seo_title, seo_description, term_description, or robots).' );
		}

		$old_payload = [ 'taxonomy' => $taxonomy ];
		$new_payload = [ 'taxonomy' => $taxonomy ];
		$changed     = false;

		foreach ( $updates as $k => $v ) {
			if ( $current[ $k ] !== $v ) {
				$old_payload[ $k ] = $current[ $k ];
				$new_payload[ $k ] = $v;
				$changed           = true;
			}
		}

		if ( ! $changed ) {
			return [
				'term_id'  => $term_id,
				'taxonomy' => $taxonomy,
				'status'   => 'unchanged',
			];
		}

		$old_json = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $this->guard->should_stage_changes( $risk ) ) {
			$log_id = $this->logger->record(
				'manage_seo_controls',
				$term_id,
				'term:seo',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => $risk ]
			);

			return [
				'term_id'   => $term_id,
				'taxonomy'  => $taxonomy,
				'status'    => 'staged_for_approval',
				'risk'      => $risk,
				'log_id'    => $log_id,
				'old_value' => $old_payload,
				'new_value' => $new_payload,
			];
		}

		if ( ! $this->logger->write_taxonomy_seo( $term_id, $new_payload ) ) {
			return new WP_Error( 'mcp_taxonomy_save_failed', 'Failed to update taxonomy SEO settings.' );
		}

		$verification = $this->logger->verify_mutation( $term_id, 'term:seo', $new_json );

		$log_id = $this->logger->record(
			'manage_seo_controls',
			$term_id,
			'term:seo',
			$old_json,
			$new_json,
			Audit_Logger::STATUS_APPLIED,
			[ 'risk_level' => $risk ]
		);

		return [
			'term_id'      => $term_id,
			'taxonomy'     => $taxonomy,
			'status'       => 'applied',
			'risk'         => $risk,
			'log_id'       => $log_id,
			'old_value'    => $old_payload,
			'new_value'    => $new_payload,
			'verification' => $verification,
		];
	}

	/**
	 * @return \WP_Post|WP_Error
	 */
	private function validate_writable_post( int $post_id ) {
		$post = $this->guard->validate_post_access( $post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return new WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user in WordPress.' );
		}

		return $post;
	}

	/**
	 * @return string[]|WP_Error
	 */
	private function sanitize_robots_list( array $raw ) {
		$clean = [];
		foreach ( $raw as $d ) {
			if ( ! is_string( $d ) ) {
				continue;
			}
			$val = sanitize_key( $d );
			if ( ! in_array( $val, self::ALLOWED_ROBOTS, true ) ) {
				return new WP_Error( 'mcp_invalid_robots_directive', sprintf( 'Invalid robots directive "%s".', $d ) );
			}
			$clean[] = $val;
		}
		$clean = array_values( array_unique( $clean ) );

		if ( in_array( 'index', $clean, true ) && in_array( 'noindex', $clean, true ) ) {
			return new WP_Error( 'mcp_conflicting_robots', 'Cannot combine "index" and "noindex" directives.' );
		}
		if ( in_array( 'follow', $clean, true ) && in_array( 'nofollow', $clean, true ) ) {
			return new WP_Error( 'mcp_conflicting_robots', 'Cannot combine "follow" and "nofollow" directives.' );
		}

		return $clean;
	}

	private function is_public_taxonomy( string $taxonomy ): bool {
		$public = get_taxonomies( [ 'public' => true ], 'names' );
		return is_array( $public ) && in_array( $taxonomy, $public, true );
	}
}
