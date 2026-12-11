<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Mutations\WooCommerce_Mutation_Handler;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_WooCommerce_Manager {

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private Audit_Logger $logger;
	private Redirect_Adapter_Interface $redirect_adapter;

	public function __construct(
		Guard $guard,
		SEO_Adapter_Interface $adapter,
		Audit_Logger $logger,
		?Redirect_Adapter_Interface $redirect_adapter = null
	) {
		$this->guard            = $guard;
		$this->adapter          = $adapter;
		$this->logger           = $logger;
		$this->redirect_adapter = $redirect_adapter ?? Null_Redirect_Adapter::detect_active_redirect_adapter();
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'manage_woocommerce_seo',
			'Safely update WooCommerce product SEO data: identifiers (GTIN/_global_unique_id, unique SKU, product_brand), short/long product descriptions (Elementor-safe), product gallery image ALTs, and out-of-stock SEO strategies (always staged). Respects execution mode with automatic rollback snapshots.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'            => [
						'type'        => 'string',
						'enum'        => [ 'update_identifiers', 'update_copy', 'update_gallery_alts', 'set_oos_strategy', 'update_category_seo' ],
						'description' => 'WooCommerce SEO mutation action to perform.',
					],
					'product_id'        => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Target WooCommerce product post ID (required for product actions).',
					],
					'term_id'           => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Target product_cat term ID (for update_category_seo).',
					],
					'seo_title'         => [
						'type'        => 'string',
						'description' => 'Custom SEO title for product_cat (in update_category_seo).',
					],
					'seo_description'   => [
						'type'        => 'string',
						'description' => 'Custom SEO meta description for product_cat (in update_category_seo).',
					],
					'global_unique_id'  => [
						'type'        => 'string',
						'description' => 'GTIN, UPC, EAN, or ISBN (WooCommerce _global_unique_id) for update_identifiers.',
					],
					'sku'               => [
						'type'        => 'string',
						'description' => 'Unique product SKU for update_identifiers.',
					],
					'brand_slug'        => [
						'type'        => 'string',
						'description' => 'Existing product_brand taxonomy slug (empty string clears) for update_identifiers.',
					],
					'short_description' => [
						'type'        => 'string',
						'description' => 'Sanitized HTML for product short description (post_excerpt) in update_copy.',
					],
					'description'       => [
						'type'        => 'string',
						'description' => 'Sanitized HTML for product long description (post_content; blocked on Elementor products) in update_copy.',
					],
					'gallery_alts'      => [
						'type'        => 'array',
						'description' => 'Array of {attachment_id, alt_text} belonging to this product featured/gallery images for update_gallery_alts.',
						'items'       => [
							'type'       => 'object',
							'required'   => [ 'attachment_id', 'alt_text' ],
							'properties' => [
								'attachment_id' => [ 'type' => 'integer', 'minimum' => 1 ],
								'alt_text'      => [ 'type' => 'string' ],
							],
						],
					],
					'oos_strategy'      => [
						'type'        => 'string',
						'enum'        => [ 'keep_index', 'noindex_follow', 'redirect_302', 'redirect_301', 'gone_410' ],
						'description' => 'Out-of-stock SEO strategy (always staged for admin approval).',
					],
					'replacement_url'   => [
						'type'        => 'string',
						'description' => 'Same-site target URL or relative path for redirect_302 / redirect_301.',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => false,
				'openWorldHint'   => false,
			],
			'content_write'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		if ( ! Tool_WooCommerce_SEO::is_woocommerce_active() ) {
			return [
				'available' => false,
				'action'    => $action,
				'message'   => 'WooCommerce is not active on this WordPress installation.',
			];
		}

		if ( ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. WooCommerce modifications are disabled.' );
		}

		if ( 'update_category_seo' === $action ) {
			return $this->handle_update_category_seo( $args );
		}

		$product_id = (int) ( $args['product_id'] ?? 0 );
		$post       = $this->guard->validate_post_access( $product_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
			return new WP_Error( 'mcp_not_a_product', 'Specified post_id is not a WooCommerce product.' );
		}
		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return new WP_Error( 'mcp_post_locked', 'Product is currently locked by another editor.' );
		}

		switch ( $action ) {
			case 'update_identifiers':
				return $this->handle_update_identifiers( $post, $args );

			case 'update_copy':
				return $this->handle_update_copy( $post, $args );

			case 'update_gallery_alts':
				return $this->handle_update_gallery_alts( $post, $args );

			case 'set_oos_strategy':
				return $this->handle_oos_strategy( $post, $args );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use update_identifiers, update_copy, update_gallery_alts, set_oos_strategy, or update_category_seo.' );
		}
	}

	/**
	 * @return array|WP_Error
	 */
	private function handle_update_category_seo( array $args ) {
		$scope = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'edit_others_posts' ) ) {
			return new WP_Error( 'mcp_capability_denied', 'Editor or Administrator capability is required to edit product_cat SEO.' );
		}

		$term_id = (int) ( $args['term_id'] ?? 0 );
		if ( $term_id <= 0 ) {
			return new WP_Error( 'mcp_missing_term_id', 'term_id is required for update_category_seo.' );
		}

		$current = $this->logger->read_taxonomy_seo( $term_id, 'product_cat' );
		if ( null === $current ) {
			return new WP_Error( 'mcp_term_not_found', 'WooCommerce product_cat term not found.' );
		}

		$new_payload = [ 'taxonomy' => 'product_cat' ];
		$old_payload = [ 'taxonomy' => 'product_cat' ];

		if ( array_key_exists( 'seo_title', $args ) && is_string( $args['seo_title'] ) ) {
			$new_payload['seo_title'] = $this->guard->sanitize_seo_text( $args['seo_title'], 120 );
			$old_payload['seo_title'] = (string) ( $current['seo_title'] ?? '' );
		}
		if ( array_key_exists( 'seo_description', $args ) && is_string( $args['seo_description'] ) ) {
			$new_payload['seo_description'] = $this->guard->sanitize_seo_text( $args['seo_description'], 320 );
			$old_payload['seo_description'] = (string) ( $current['seo_description'] ?? '' );
		}
		if ( array_key_exists( 'description', $args ) && is_string( $args['description'] ) ) {
			$new_payload['description'] = wp_kses_post( trim( $args['description'] ) );
			$old_payload['description'] = (string) ( $current['description'] ?? '' );
		}

		if ( count( $new_payload ) <= 1 ) {
			return new WP_Error( 'mcp_no_category_fields', 'Provide at least one of seo_title, seo_description, or description.' );
		}

		$old_json      = $this->encode_json( $old_payload );
		$new_json      = $this->encode_json( $new_payload );
		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $term_id, 'term:seo', $new_json );

		if ( $old_json === $new_json ) {
			return [
				'term_id'  => $term_id,
				'taxonomy' => 'product_cat',
				'action'   => 'update_category_seo',
				'status'   => 'unchanged',
			];
		}

		if ( $this->guard->should_stage_changes( Guard::RISK_LOW ) ) {
			$log_id = $this->logger->record(
				'manage_woocommerce_seo',
				$term_id,
				'term:seo',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => Guard::RISK_LOW, 'snapshot_hash' => $snapshot_hash ]
			);
			return [
				'term_id'        => $term_id,
				'taxonomy'       => 'product_cat',
				'action'         => 'update_category_seo',
				'status'         => 'staged_for_approval',
				'log_id'         => $log_id,
				'execution_mode' => $this->guard->get_execution_mode(),
			];
		}

		$latest_old = $this->logger->get_mutation_bus()->apply( $term_id, 'term:seo', $old_json, $new_json );
		if ( is_wp_error( $latest_old ) ) {
			return $latest_old;
		}
		$log_id = $this->logger->record(
			'manage_woocommerce_seo',
			$term_id,
			'term:seo',
			(string) $latest_old,
			$new_json,
			Audit_Logger::STATUS_APPLIED,
			[ 'risk_level' => Guard::RISK_LOW, 'snapshot_hash' => $snapshot_hash ]
		);
		return [
			'term_id'        => $term_id,
			'taxonomy'       => 'product_cat',
			'action'         => 'update_category_seo',
			'status'         => 'applied',
			'log_id'         => $log_id,
			'execution_mode' => $this->guard->get_execution_mode(),
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function handle_update_identifiers( WP_Post $post, array $args ) {
		$payload = [];

		if ( array_key_exists( 'global_unique_id', $args ) && is_string( $args['global_unique_id'] ) ) {
			$payload['global_unique_id'] = $this->guard->sanitize_seo_text( $args['global_unique_id'], 64 );
		}
		if ( array_key_exists( 'sku', $args ) && is_string( $args['sku'] ) ) {
			$sku = $this->guard->sanitize_seo_text( $args['sku'], 100 );
			if ( '' !== $sku ) {
				$dup_id = WooCommerce_Mutation_Handler::find_duplicate_sku_post_id( $sku, $post->ID );
				if ( $dup_id > 0 ) {
					return new WP_Error(
						'mcp_woo_duplicate_sku',
						sprintf( 'SKU "%s" is already assigned to product #%d.', $sku, $dup_id )
					);
				}
			}
			$payload['sku'] = $sku;
		}
		if ( array_key_exists( 'brand_slug', $args ) && is_string( $args['brand_slug'] ) ) {
			if ( ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'product_brand' ) ) {
				return new WP_Error( 'mcp_woo_brand_taxonomy_missing', 'Taxonomy "product_brand" is not registered on this site.' );
			}
			$slug = sanitize_title( $args['brand_slug'] );
			if ( '' !== $slug ) {
				$term = get_term_by( 'slug', $slug, 'product_brand' );
				if ( ! $term || is_wp_error( $term ) ) {
					return new WP_Error( 'mcp_woo_brand_not_found', sprintf( 'Brand slug "%s" does not exist.', $slug ) );
				}
			}
			$payload['brand_slug'] = $slug;
		}

		if ( empty( $payload ) ) {
			return new WP_Error( 'mcp_no_fields_provided', 'Provide at least one of global_unique_id, sku, or brand_slug.' );
		}

		ksort( $payload );
		$current = $this->read_current_identifiers( $post->ID, array_keys( $payload ) );
		if ( $current === $payload ) {
			return [
				'product_id' => $post->ID,
				'action'     => 'update_identifiers',
				'status'     => 'unchanged',
			];
		}

		$old_json = $this->encode_json( $current );
		$new_json = $this->encode_json( $payload );

		return $this->commit_mutation(
			$post->ID,
			WooCommerce_Mutation_Handler::FIELD_IDENTIFIERS,
			$old_json,
			$new_json,
			Guard::RISK_LOW,
			'update_identifiers',
			[ 'updated_fields' => array_keys( $payload ) ]
		);
	}

	/**
	 * @return array|WP_Error
	 */
	private function handle_update_copy( WP_Post $post, array $args ) {
		$targets = [];

		if ( array_key_exists( 'short_description', $args ) && is_string( $args['short_description'] ) ) {
			$clean = current_user_can( 'unfiltered_html' ) ? $args['short_description'] : wp_kses_post( $args['short_description'] );
			$old   = (string) $post->post_excerpt;
			if ( $old !== $clean ) {
				$targets[ WooCommerce_Mutation_Handler::FIELD_SHORT_DESCRIPTION ] = [ 'old' => $old, 'new' => $clean ];
			}
		}

		if ( array_key_exists( 'description', $args ) && is_string( $args['description'] ) ) {
			if ( Elementor_DOM_Helper::is_elementor_post( $post->ID ) ) {
				return new WP_Error(
					'mcp_elementor_locked',
					'Product long description is built with Elementor; use edit_elementor_text instead.'
				);
			}
			$editable = $this->guard->assert_content_editable( $post->ID );
			if ( is_wp_error( $editable ) ) {
				return $editable;
			}
			$clean = current_user_can( 'unfiltered_html' ) ? $args['description'] : wp_kses_post( $args['description'] );
			$old   = (string) $post->post_content;
			if ( $old !== $clean ) {
				$targets[ WooCommerce_Mutation_Handler::FIELD_DESCRIPTION ] = [ 'old' => $old, 'new' => $clean ];
			}
		}

		if ( ! array_key_exists( 'short_description', $args ) && ! array_key_exists( 'description', $args ) ) {
			return new WP_Error( 'mcp_no_fields_provided', 'Provide short_description and/or description.' );
		}

		if ( empty( $targets ) ) {
			return [
				'product_id' => $post->ID,
				'action'     => 'update_copy',
				'status'     => 'unchanged',
			];
		}

		$results = [];
		$log_ids = [];
		$status  = 'applied';

		foreach ( $targets as $field_key => $pair ) {
			$res = $this->commit_mutation(
				$post->ID,
				$field_key,
				$pair['old'],
				$pair['new'],
				Guard::RISK_MEDIUM,
				'update_copy'
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$status    = (string) $res['status'];
			$log_ids[] = (int) $res['log_id'];
			$results[] = [ 'field_key' => $field_key, 'status' => $status, 'log_id' => (int) $res['log_id'] ];
		}

		return [
			'product_id'     => $post->ID,
			'action'         => 'update_copy',
			'execution_mode' => $this->guard->get_execution_mode(),
			'status'         => $status,
			'log_ids'        => $log_ids,
			'changes'        => $results,
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function handle_update_gallery_alts( WP_Post $post, array $args ) {
		$raw_items = isset( $args['gallery_alts'] ) && is_array( $args['gallery_alts'] ) ? $args['gallery_alts'] : [];
		if ( empty( $raw_items ) ) {
			return new WP_Error( 'mcp_empty_gallery_alts', 'gallery_alts must be a non-empty array of {attachment_id, alt_text}.' );
		}

		$allowed_ids = WooCommerce_Mutation_Handler::get_product_image_ids( $post->ID );
		$new_map     = [];

		foreach ( $raw_items as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$aid = (int) ( $entry['attachment_id'] ?? 0 );
			if ( $aid <= 0 || ! in_array( $aid, $allowed_ids, true ) ) {
				return new WP_Error(
					'mcp_woo_invalid_gallery_attachment',
					sprintf( 'Attachment #%d does not belong to product #%d featured image or gallery.', $aid, $post->ID )
				);
			}
			$alt = $this->guard->sanitize_seo_text( (string) ( $entry['alt_text'] ?? '' ), 180 );
			if ( '' === $alt ) {
				return new WP_Error( 'mcp_empty_alt', sprintf( 'alt_text for attachment #%d cannot be empty.', $aid ) );
			}
			$new_map[ $aid ] = $alt;
		}

		if ( empty( $new_map ) ) {
			return new WP_Error( 'mcp_empty_gallery_alts', 'No valid gallery_alts items provided.' );
		}

		ksort( $new_map );
		$old_items = [];
		$new_items = [];
		foreach ( $new_map as $aid => $new_alt ) {
			$old_alt = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
			if ( $old_alt !== $new_alt ) {
				$old_items[] = [ 'attachment_id' => $aid, 'alt' => $old_alt ];
				$new_items[] = [ 'attachment_id' => $aid, 'alt' => $new_alt ];
			}
		}

		if ( empty( $new_items ) ) {
			return [
				'product_id' => $post->ID,
				'action'     => 'update_gallery_alts',
				'status'     => 'unchanged',
			];
		}

		return $this->commit_mutation(
			$post->ID,
			WooCommerce_Mutation_Handler::FIELD_GALLERY_ALTS,
			$this->encode_json( [ 'items' => $old_items ] ),
			$this->encode_json( [ 'items' => $new_items ] ),
			Guard::RISK_LOW,
			'update_gallery_alts',
			[ 'updated_images_count' => count( $new_items ) ]
		);
	}

	/**
	 * Out-of-stock SEO strategy is high-risk and ALWAYS staged for admin approval.
	 *
	 * @return array|WP_Error
	 */
	private function handle_oos_strategy( WP_Post $post, array $args ) {
		$scope_check = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$strategy = isset( $args['oos_strategy'] ) && is_string( $args['oos_strategy'] ) ? sanitize_key( $args['oos_strategy'] ) : '';
		$allowed  = [ 'keep_index', 'noindex_follow', 'redirect_302', 'redirect_301', 'gone_410' ];
		if ( ! in_array( $strategy, $allowed, true ) ) {
			return new WP_Error( 'mcp_invalid_oos_strategy', 'Invalid oos_strategy. Use keep_index, noindex_follow, redirect_302, redirect_301, or gone_410.' );
		}

		$stock_status = trim( (string) get_post_meta( $post->ID, '_stock_status', true ) );
		if ( 'keep_index' !== $strategy && 'outofstock' !== $stock_status ) {
			return new WP_Error(
				'mcp_woo_product_in_stock',
				sprintf( 'Strategy "%s" is restricted to outofstock products (current stock_status: "%s").', $strategy, '' !== $stock_status ? $stock_status : 'unknown' )
			);
		}

		// 1. Robots strategies (always staged)
		if ( 'keep_index' === $strategy || 'noindex_follow' === $strategy ) {
			$target_robots = 'keep_index' === $strategy ? [ 'follow', 'index' ] : [ 'follow', 'noindex' ];
			$live_robots   = $this->adapter->get_robots( $post->ID );
			sort( $live_robots );
			$old_json      = $this->encode_json( array_values( array_unique( $live_robots ) ) );
			$new_json      = $this->encode_json( $target_robots );
			$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, WooCommerce_Mutation_Handler::FIELD_ROBOTS, $new_json );

			$log_id = $this->logger->record(
				'manage_woocommerce_seo',
				$post->ID,
				WooCommerce_Mutation_Handler::FIELD_ROBOTS,
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => Guard::RISK_HIGH,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return [
				'product_id'   => $post->ID,
				'action'       => 'set_oos_strategy',
				'oos_strategy' => $strategy,
				'status'       => 'staged_for_approval',
				'log_id'       => $log_id,
				'note'         => 'High-risk out-of-stock strategies are always staged for administrator review.',
			];
		}

		// 2. Redirect / 410 strategies (delegated to existing redirect:create handler, always staged)
		if ( ! $this->redirect_adapter->supports_redirects() ) {
			return new WP_Error( 'mcp_no_redirect_provider', 'No active redirect provider detected for redirect/410 OOS strategy.' );
		}

		$permalink   = (string) get_permalink( $post );
		$norm_source = Path_Normalizer::normalize_path( $permalink );
		if ( '/' === $norm_source || '' === $norm_source ) {
			return new WP_Error( 'mcp_protected_source_uri', 'Cannot create redirect from site root.' );
		}
		if ( $this->redirect_adapter->redirect_exists( $norm_source ) ) {
			return new WP_Error( 'mcp_redirect_exists', sprintf( 'A redirect already exists for %s.', $norm_source ) );
		}

		$header_code     = 'gone_410' === $strategy ? 410 : ( 'redirect_301' === $strategy ? 301 : 302 );
		$resolved_target = '';

		if ( 410 !== $header_code ) {
			$raw_target = isset( $args['replacement_url'] ) && is_string( $args['replacement_url'] ) ? trim( $args['replacement_url'] ) : '';
			if ( '' === $raw_target ) {
				return new WP_Error( 'mcp_missing_replacement_url', 'replacement_url is required for redirect_302 and redirect_301.' );
			}
			if ( ! Path_Normalizer::is_same_site_internal_url( $raw_target ) ) {
				return new WP_Error( 'mcp_external_redirect_blocked', 'replacement_url must be a same-site URL or relative path.' );
			}
			$sanitized = Elementor_V2_Service::sanitize_link_url( $raw_target );
			if ( is_wp_error( $sanitized ) ) {
				return $sanitized;
			}
			$resolved_target = (string) $sanitized;
			if ( $norm_source === Path_Normalizer::normalize_path( $resolved_target ) ) {
				return new WP_Error( 'mcp_redirect_self_loop', 'replacement_url cannot point to the same product URL.' );
			}
		}

		$payload = [
			'source_uri'  => '/' . ltrim( $norm_source, '/' ),
			'target_url'  => $resolved_target,
			'header_code' => $header_code,
		];
		$encoded = $this->encode_json( $payload );

		$log_id = $this->logger->record(
			'manage_woocommerce_seo',
			0,
			'redirect:create',
			'',
			$encoded,
			Audit_Logger::STATUS_PENDING,
			[ 'risk_level' => Guard::RISK_HIGH ]
		);

		return [
			'product_id'   => $post->ID,
			'action'       => 'set_oos_strategy',
			'oos_strategy' => $strategy,
			'source_uri'   => $payload['source_uri'],
			'target_url'   => $payload['target_url'],
			'header_code'  => $header_code,
			'status'       => 'staged_for_approval',
			'log_id'       => $log_id,
			'note'         => 'High-risk out-of-stock redirect/410 proposals are always staged for administrator review.',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function commit_mutation(
		int $post_id,
		string $field_key,
		string $old_value,
		string $new_value,
		string $risk_level,
		string $action,
		array $extra = []
	) {
		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post_id, $field_key, $new_value );
		$is_staging    = $this->guard->should_stage_changes( $risk_level );

		if ( $is_staging ) {
			$log_id = $this->logger->record(
				'manage_woocommerce_seo',
				$post_id,
				$field_key,
				$old_value,
				$new_value,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => $risk_level,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return array_merge(
				[
					'product_id'     => $post_id,
					'action'         => $action,
					'execution_mode' => $this->guard->get_execution_mode(),
					'status'         => 'staged_for_approval',
					'log_id'         => $log_id,
				],
				$extra
			);
		}

		$latest_old = $this->logger->get_mutation_bus()->apply( $post_id, $field_key, $old_value, $new_value );
		if ( is_wp_error( $latest_old ) ) {
			return $latest_old;
		}

		$log_id = $this->logger->record(
			'manage_woocommerce_seo',
			$post_id,
			$field_key,
			(string) $latest_old,
			$new_value,
			Audit_Logger::STATUS_APPLIED,
			[
				'risk_level'    => $risk_level,
				'snapshot_hash' => $snapshot_hash,
			]
		);

		return array_merge(
			[
				'product_id'     => $post_id,
				'action'         => $action,
				'execution_mode' => $this->guard->get_execution_mode(),
				'status'         => 'applied',
				'log_id'         => $log_id,
			],
			$extra
		);
	}

	/**
	 * @param string[] $keys
	 * @return array<string, string>
	 */
	private function read_current_identifiers( int $post_id, array $keys ): array {
		$state = [];
		foreach ( $keys as $key ) {
			if ( 'sku' === $key ) {
				$state['sku'] = (string) get_post_meta( $post_id, '_sku', true );
			} elseif ( 'global_unique_id' === $key ) {
				$state['global_unique_id'] = (string) get_post_meta( $post_id, '_global_unique_id', true );
			} elseif ( 'brand_slug' === $key ) {
				$slug = '';
				if ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'product_brand' ) ) {
					$terms = wp_get_object_terms( $post_id, 'product_brand', [ 'fields' => 'slugs' ] );
					if ( is_array( $terms ) && ! empty( $terms ) && is_string( $terms[0] ) ) {
						$slug = $terms[0];
					}
				}
				$state['brand_slug'] = $slug;
			}
		}
		ksort( $state );
		return $state;
	}

	private function encode_json( array $data ): string {
		return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
}
