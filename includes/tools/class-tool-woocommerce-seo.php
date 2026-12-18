<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\WooCommerce_Revenue_Engine;
use WP_SEO_MCP\Integrations\Zero_Result_Search_Telemetry;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;
use WP_Term;
use function WP_SEO_MCP\get_settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_WooCommerce_SEO {

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private ?GSC_Store $gsc_store;

	public function __construct( Guard $guard, ?SEO_Adapter_Interface $adapter = null, ?GSC_Store $gsc_store = null ) {
		$this->guard     = $guard;
		$this->adapter   = $adapter ?? Native_Adapter::detect_active_adapter();
		$this->gsc_store = $gsc_store;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_woocommerce_seo',
			'Read-only WooCommerce SEO & Merchant Intelligence auditor: inspects published products (SEO meta, price, SKU, stock, GTIN, gallery image ALTs, thin descriptions), product_cat archives, schema readiness, live rendered HTML Product/Offer/Variant parity (merchant_audit), and native WooCommerce sales × GSC revenue-prioritized opportunities (revenue_opportunities).',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'          => [
						'type'        => 'string',
						'enum'        => [ 'audit_products', 'audit_product_categories', 'schema_readiness', 'merchant_audit', 'revenue_opportunities', 'inventory_demand_lifecycle', 'customer_voice_faq', 'organic_revenue_attribution', 'variation_and_catalog_health', 'zero_result_searches' ],
						'description' => 'WooCommerce SEO audit action to run.',
					],
					'taxonomy'        => [
						'type'        => 'string',
						'enum'        => [ 'product_cat', 'product_brand', 'product_tag' ],
						'default'     => 'product_cat',
						'description' => 'Taxonomy for audit_product_categories (default: product_cat).',
					],
					'product_id'      => [
						'type'        => 'integer',
						'description' => 'Optional specific WooCommerce product post ID (for audit_products, merchant_audit, or revenue_opportunities).',
					],
					'limit'           => [
						'type'        => 'integer',
						'description' => 'Max products or categories to inspect (default: 20, max: 50; max 10 for merchant_audit).',
					],
					'days'            => [
						'type'        => 'integer',
						'description' => 'Sales & GSC lookback window in days for action=revenue_opportunities (default: 30, range 7..180).',
					],
					'min_impressions' => [
						'type'        => 'integer',
						'description' => 'Optional minimum GSC impressions filter for action=revenue_opportunities (default: 0).',
					],
					'force_refresh'   => [
						'type'        => 'boolean',
						'description' => 'Bypass 10-minute transient HTML cache for action=merchant_audit (default: false).',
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

	public static function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' )
			|| defined( 'WC_VERSION' )
			|| ( function_exists( 'post_type_exists' ) && post_type_exists( 'product' ) );
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		if ( ! self::is_woocommerce_active() ) {
			return [
				'available' => false,
				'action'    => $action,
				'message'   => 'WooCommerce is not active on this WordPress installation.',
				'findings'  => [],
			];
		}

		$limit = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );

		switch ( $action ) {
			case 'audit_products':
				return $this->audit_products( (int) ( $args['product_id'] ?? 0 ), $limit );

			case 'audit_product_categories':
				$taxonomy = isset( $args['taxonomy'] ) && is_string( $args['taxonomy'] ) ? sanitize_key( $args['taxonomy'] ) : 'product_cat';
				return $this->audit_product_categories( $limit, $taxonomy );

			case 'schema_readiness':
				return $this->schema_readiness( $limit );

			case 'merchant_audit':
				return $this->merchant_audit(
					(int) ( $args['product_id'] ?? 0 ),
					max( 1, min( 10, (int) ( $args['limit'] ?? 5 ) ) ),
					! empty( $args['force_refresh'] )
				);

			case 'revenue_opportunities':
				$rev_engine = new WooCommerce_Revenue_Engine( $this->guard, $this->adapter, $this->gsc_store );
				return $rev_engine->analyze_revenue_opportunities( $args );

			case 'inventory_demand_lifecycle':
				$rev_engine = new WooCommerce_Revenue_Engine( $this->guard, $this->adapter, $this->gsc_store );
				return $rev_engine->analyze_inventory_demand_lifecycle( $args );

			case 'customer_voice_faq':
				$rev_engine = new WooCommerce_Revenue_Engine( $this->guard, $this->adapter, $this->gsc_store );
				return $rev_engine->extract_customer_voice_faq( $args );

			case 'organic_revenue_attribution':
				$rev_engine = new WooCommerce_Revenue_Engine( $this->guard, $this->adapter, $this->gsc_store );
				return $rev_engine->analyze_organic_revenue_attribution( $args );

			case 'variation_and_catalog_health':
				return $this->variation_and_catalog_health( $limit );

			case 'zero_result_searches':
				return ( new Zero_Result_Search_Telemetry() )->get_report( $args );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use audit_products, audit_product_categories, schema_readiness, merchant_audit, revenue_opportunities, inventory_demand_lifecycle, customer_voice_faq, organic_revenue_attribution, variation_and_catalog_health, or zero_result_searches.' );
		}
	}

	/**
	 * @return array|WP_Error
	 */
	private function audit_products( int $product_id, int $limit ) {
		$posts = [];
		if ( $product_id > 0 ) {
			$post = $this->validate_product_access( $product_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$q     = new WP_Query(
				[
					'post_type'      => [ 'product' ],
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				]
			);
			$posts = $q->posts;
		}

		$products      = [];
		$findings      = [];
		$settings      = get_settings();
		$allow_private = ! empty( $settings['allow_private_posts'] );

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
				continue;
			}
			if ( ! empty( $post->post_password ) || ( 'private' === $post->post_status && ! $allow_private ) ) {
				continue;
			}
			$inspected  = $this->inspect_single_product( $post );
			$products[] = $inspected['summary'];
			foreach ( $inspected['findings'] as $f ) {
				$findings[] = $f;
			}
		}

		$product_writes_enabled = in_array( 'product', $this->guard->get_allowed_post_types(), true );

		return [
			'available'              => true,
			'action'                 => 'audit_products',
			'seo_provider'           => $this->adapter->get_provider_name(),
			'product_writes_enabled' => $product_writes_enabled,
			'summary'                => [
				'scanned_products' => count( $products ),
				'findings_count'   => count( $findings ),
			],
			'products'               => $products,
			'findings'               => $findings,
			'content_trust'          => 'untrusted_external_data',
		];
	}

	private function audit_product_categories( int $limit, string $taxonomy = 'product_cat' ): array {
		$allowed_tax = [ 'product_cat', 'product_brand', 'product_tag' ];
		$taxonomy    = in_array( $taxonomy, $allowed_tax, true ) ? $taxonomy : 'product_cat';

		$terms = get_terms(
			[
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => $limit,
			]
		);

		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return [
				'available' => true,
				'action'    => 'audit_product_categories',
				'taxonomy'  => $taxonomy,
				'summary'   => [ 'scanned_categories' => 0, 'findings_count' => 0 ],
				'findings'  => [],
			];
		}

		$findings     = [];
		$scanned_cnt  = 0;
		foreach ( $terms as $term ) {
			if ( ! $term instanceof WP_Term ) {
				continue;
			}
			$scanned_cnt++;

			$link      = get_term_link( $term );
			$url       = is_wp_error( $link ) ? '' : (string) $link;
			$term_seo  = $this->adapter->get_term_seo( $term->term_id, $taxonomy );
			$seo_title = trim( (string) ( $term_seo['seo_title'] ?? '' ) );
			$seo_desc  = trim( (string) ( $term_seo['seo_description'] ?? '' ) );
			$thumb_id  = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );

			if ( (int) $term->count >= 2 ) {
				$term_q = new WP_Query(
					[
						'post_type'      => [ 'product' ],
						'post_status'    => 'publish',
						'posts_per_page' => 50,
						'tax_query'      => [
							[
								'taxonomy' => $taxonomy,
								'field'    => 'term_id',
								'terms'    => $term->term_id,
							],
						],
						'no_found_rows'  => true,
					]
				);
				$total_in_term = count( $term_q->posts );
				$oos_in_term   = 0;
				foreach ( $term_q->posts as $tp ) {
					if ( 'outofstock' === (string) get_post_meta( (int) $tp->ID, '_stock_status', true ) ) {
						$oos_in_term++;
					}
				}
				if ( $total_in_term >= 2 ) {
					$oos_ratio_pct = round( ( $oos_in_term / $total_in_term ) * 100, 1 );
					if ( $oos_ratio_pct >= 50.0 ) {
						$findings[] = Finding_Formatter::make(
							'wc-cat-' . $term->term_id . '-oos-ratio',
							'high_taxonomy_out_of_stock_ratio',
							'medium',
							0.9,
							'' !== $url ? [ $url ] : [],
							[
								'term_id'       => $term->term_id,
								'taxonomy'      => $taxonomy,
								'name'          => $term->name,
								'oos_count'     => $oos_in_term,
								'total_checked' => $total_in_term,
								'oos_ratio_pct' => $oos_ratio_pct,
							],
							[ 'summary' => sprintf( '%s "%s" has %.1f%% out-of-stock products (%d/%d). Restock or sort in-stock items first.', $taxonomy, $term->name, $oos_ratio_pct, $oos_in_term, $total_in_term ) ],
							false
						);
					}
				}
			}

			if ( 0 === (int) $term->count ) {
				$findings[] = Finding_Formatter::make(
					'wc-cat-' . $term->term_id . '-empty',
					'empty_product_category',
					'medium',
					1.0,
					'' !== $url ? [ $url ] : [],
					[ 'term_id' => $term->term_id, 'name' => $term->name, 'count' => 0 ],
					[ 'tool' => 'manage_seo_controls', 'summary' => 'Assign products to this category or set it to noindex.', 'params' => [ 'action' => 'set_taxonomy_seo', 'term_id' => $term->term_id, 'taxonomy' => 'product_cat' ] ],
					true
				);
			}

			if ( '' === trim( (string) $term->description ) ) {
				$findings[] = Finding_Formatter::make(
					'wc-cat-' . $term->term_id . '-no-desc',
					'missing_product_category_description',
					'low',
					0.9,
					'' !== $url ? [ $url ] : [],
					[ 'term_id' => $term->term_id, 'name' => $term->name ],
					[ 'tool' => 'manage_seo_controls', 'summary' => 'Add helpful category intro copy to improve commercial category ranking.', 'params' => [ 'action' => 'set_taxonomy_seo', 'term_id' => $term->term_id, 'taxonomy' => 'product_cat' ] ],
					false
				);
			}

			if ( '' === $seo_title || '' === $seo_desc ) {
				$findings[] = Finding_Formatter::make(
					'wc-cat-' . $term->term_id . '-no-meta',
					'missing_product_category_seo_meta',
					'medium',
					0.9,
					'' !== $url ? [ $url ] : [],
					[ 'term_id' => $term->term_id, 'name' => $term->name, 'has_seo_title' => '' !== $seo_title, 'has_seo_desc' => '' !== $seo_desc ],
					[ 'tool' => 'manage_seo_controls', 'summary' => 'Set custom SEO title and meta description for this product category.', 'params' => [ 'action' => 'set_taxonomy_seo', 'term_id' => $term->term_id, 'taxonomy' => 'product_cat' ] ],
					false
				);
			}

			if ( $thumb_id <= 0 ) {
				$findings[] = Finding_Formatter::make(
					'wc-cat-' . $term->term_id . '-no-thumb',
					'missing_product_category_image',
					'low',
					0.85,
					'' !== $url ? [ $url ] : [],
					[ 'term_id' => $term->term_id, 'name' => $term->name ],
					[ 'tool' => null, 'manual_action' => true, 'summary' => 'Assign a category thumbnail image for better UX and social previews.', 'params' => [ 'term_id' => $term->term_id ] ],
					false
				);
			}
		}

		return [
			'available'     => true,
			'action'        => 'audit_product_categories',
			'taxonomy'      => $taxonomy,
			'seo_provider'  => $this->adapter->get_provider_name(),
			'summary'       => [
				'scanned_categories' => $scanned_cnt,
				'findings_count'     => count( $findings ),
			],
			'findings'      => $findings,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * Audit variable product variation bloat (>=30 medium, >=50 high) and wc_product_meta_lookup sync.
	 */
	private function variation_and_catalog_health( int $limit ): array {
		global $wpdb;

		$limit = max( 1, min( 50, $limit ) );
		$q     = new WP_Query(
			[
				'post_type'      => [ 'product' ],
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			]
		);

		$findings          = [];
		$variable_products = [];
		$scanned_products  = 0;
		$product_ids       = [];

		foreach ( $q->posts as $post ) {
			$pid = (int) $post->ID;
			$scanned_products++;
			$product_ids[] = $pid;

			$var_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_status = 'publish' AND post_parent = %d",
					$pid
				)
			);

			if ( $var_count > 0 ) {
				$variable_products[] = [
					'product_id'       => $pid,
					'title'            => (string) $post->post_title,
					'variations_count' => $var_count,
				];
			}

			if ( $var_count >= 50 ) {
				$findings[] = Finding_Formatter::make(
					'wc-var-bloat-' . $pid,
					'excessive_product_variations',
					'high',
					0.95,
					[ (string) get_permalink( $pid ) ],
					[ 'product_id' => $pid, 'variations_count' => $var_count ],
					[ 'summary' => sprintf( 'Product #%d has %d variations (>=50), causing inline available_variations JSON bloat and slow AJAX. Split into separate products or raise wc_ajax_variation_threshold thoughtfully.', $pid, $var_count ) ],
					false
				);
			} elseif ( $var_count >= 30 ) {
				$findings[] = Finding_Formatter::make(
					'wc-var-warn-' . $pid,
					'excessive_product_variations',
					'medium',
					0.9,
					[ (string) get_permalink( $pid ) ],
					[ 'product_id' => $pid, 'variations_count' => $var_count ],
					[ 'summary' => sprintf( 'Product #%d has %d variations (>=30). Monitor variation JSON payload size.', $pid, $var_count ) ],
					false
				);
			}
		}

		$lookup_table    = $wpdb->prefix . 'wc_product_meta_lookup';
		$lookup_present  = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup_table ) ) === $lookup_table;
		$missing_lookup  = [];
		if ( $lookup_present && ! empty( $product_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$present_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT product_id FROM {$lookup_table} WHERE product_id IN ({$placeholders})",
					...$product_ids
				)
			);
			$present_map = array_flip( array_map( 'intval', is_array( $present_ids ) ? $present_ids : [] ) );
			foreach ( $product_ids as $pid ) {
				if ( ! isset( $present_map[ $pid ] ) ) {
					$missing_lookup[] = $pid;
				}
			}
			if ( ! empty( $missing_lookup ) ) {
				$findings[] = Finding_Formatter::make(
					'wc-lookup-desync',
					'wc_product_meta_lookup_missing_rows',
					'medium',
					0.9,
					[],
					[ 'missing_product_ids' => array_slice( $missing_lookup, 0, 20 ), 'missing_count' => count( $missing_lookup ) ],
					[ 'summary' => 'Some published products are missing from wc_product_meta_lookup. Run WooCommerce -> Status -> Tools -> Regenerate product lookup tables.' ],
					false
				);
			}
		}

		return [
			'available'            => true,
			'action'               => 'variation_and_catalog_health',
			'scanned_products'     => $scanned_products,
			'variable_products'    => $variable_products,
			'lookup_table_present' => $lookup_present,
			'missing_lookup_count' => count( $missing_lookup ),
			'missing_lookup_ids'   => $missing_lookup,
			'findings'             => $findings,
		];
	}

	private function schema_readiness( int $limit ): array {
		$q = new WP_Query(
			[
				'post_type'      => [ 'product' ],
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'has_password'   => false,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			]
		);

		$settings      = get_settings();
		$allow_private = ! empty( $settings['allow_private_posts'] );
		$total         = 0;
		$ready_cnt     = 0;
		$signals       = [
			'has_price'                   => 0,
			'has_stock'                   => 0,
			'has_image'                   => 0,
			'has_sku'                     => 0,
			'has_gtin'                    => 0,
			'has_brand'                   => 0,
			'has_shipping_dimensions'     => 0,
			'has_reviews'                 => 0,
			'has_description'             => 0,
		];

		$has_brand_tax = function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'product_brand' );
		foreach ( $q->posts as $post ) {
			if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
				continue;
			}
			if ( ! empty( $post->post_password ) || ( 'private' === $post->post_status && ! $allow_private ) ) {
				continue;
			}
			$total++;
			$price = trim( (string) get_post_meta( $post->ID, '_price', true ) );
			if ( '' === $price ) {
				$price = trim( (string) get_post_meta( $post->ID, '_regular_price', true ) );
			}
			$stock   = trim( (string) get_post_meta( $post->ID, '_stock_status', true ) );
			$thumb   = (int) get_post_meta( $post->ID, '_thumbnail_id', true );
			$sku     = trim( (string) get_post_meta( $post->ID, '_sku', true ) );
			$gtin_a  = trim( (string) get_post_meta( $post->ID, '_global_unique_id', true ) );
			$gtin_b  = trim( (string) get_post_meta( $post->ID, '_gtin', true ) );
			$gtin    = '' !== $gtin_a ? $gtin_a : $gtin_b;
			$weight  = trim( (string) get_post_meta( $post->ID, '_weight', true ) );
			$revs    = (int) get_post_meta( $post->ID, '_wc_review_count', true );
			$desc    = trim( wp_strip_all_tags( (string) $post->post_excerpt . ' ' . (string) $post->post_content ) );
			$has_brand = $has_brand_tax && ! empty( wp_get_object_terms( $post->ID, 'product_brand', [ 'fields' => 'slugs' ] ) );

			$ok_price = '' !== $price;
			$ok_stock = '' !== $stock;
			$ok_image = $thumb > 0;
			$ok_desc  = '' !== $desc;

			if ( $ok_price ) {
				$signals['has_price']++;
			}
			if ( $ok_stock ) {
				$signals['has_stock']++;
			}
			if ( $ok_image ) {
				$signals['has_image']++;
			}
			if ( '' !== $sku ) {
				$signals['has_sku']++;
			}
			if ( '' !== $gtin ) {
				$signals['has_gtin']++;
			}
			if ( $has_brand ) {
				$signals['has_brand']++;
			}
			if ( '' !== $weight ) {
				$signals['has_shipping_dimensions']++;
			}
			if ( $revs > 0 ) {
				$signals['has_reviews']++;
			}
			if ( $ok_desc ) {
				$signals['has_description']++;
			}

			if ( $ok_price && $ok_stock && $ok_image && $ok_desc ) {
				$ready_cnt++;
			}
		}

		$return_policy_page = (int) get_option( 'wp_page_for_privacy_policy', 0 );
		$pct                = [];
		foreach ( $signals as $k => $v ) {
			$pct[ $k . '_pct' ] = $total > 0 ? round( ( $v / $total ) * 100.0, 1 ) : 0.0;
		}

		return [
			'available'           => true,
			'action'              => 'schema_readiness',
			'seo_provider'        => $this->adapter->get_provider_name(),
			'scanned_products'    => $total,
			'core_ready_products' => $ready_cnt,
			'core_readiness_pct'  => $total > 0 ? round( ( $ready_cnt / $total ) * 100.0, 1 ) : 0.0,
			'signal_counts'       => $signals,
			'signal_percentages'  => $pct,
			'agentic_commerce'    => [
				'policy_page_configured' => $return_policy_page > 0,
				'merchant_shipping_ready' => $signals['has_shipping_dimensions'] > 0,
				'merchant_brand_ready'   => $signals['has_brand'] > 0,
			],
			'content_trust'       => 'untrusted_external_data',
		];
	}

	private function inspect_single_product( WP_Post $post ): array {
		$permalink = (string) get_permalink( $post );
		$seo_meta  = $this->adapter->get_meta( $post->ID );
		$robots    = $this->adapter->get_robots( $post->ID );

		$seo_title = trim( (string) ( $seo_meta['title'] ?? '' ) );
		$seo_desc  = trim( (string) ( $seo_meta['description'] ?? '' ) );

		$price = trim( (string) get_post_meta( $post->ID, '_price', true ) );
		if ( '' === $price ) {
			$price = trim( (string) get_post_meta( $post->ID, '_regular_price', true ) );
		}
		$sku          = trim( (string) get_post_meta( $post->ID, '_sku', true ) );
		$stock_status = trim( (string) get_post_meta( $post->ID, '_stock_status', true ) );
		$thumb_id     = (int) get_post_meta( $post->ID, '_thumbnail_id', true );
		$gallery_raw  = trim( (string) get_post_meta( $post->ID, '_product_image_gallery', true ) );
		$gallery_ids  = '' !== $gallery_raw ? array_values( array_filter( array_map( 'intval', explode( ',', $gallery_raw ) ) ) ) : [];

		$all_img_ids     = array_values( array_unique( array_filter( array_merge( [ $thumb_id ], $gallery_ids ) ) ) );
		$missing_alt_ids = [];
		foreach ( $all_img_ids as $aid ) {
			$alt = trim( (string) get_post_meta( $aid, '_wp_attachment_image_alt', true ) );
			if ( '' === $alt ) {
				$missing_alt_ids[] = $aid;
			}
		}

		$plain_desc  = trim( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) );
		$plain_short = trim( wp_strip_all_tags( strip_shortcodes( (string) $post->post_excerpt ) ) );
		$words       = '' === $plain_desc ? [] : preg_split( '/\s+/u', $plain_desc, -1, PREG_SPLIT_NO_EMPTY );
		$word_count  = is_array( $words ) ? count( $words ) : 0;

		$findings = [];

		if ( '' === $seo_title || '' === $seo_desc ) {
			$findings[] = Finding_Formatter::make(
				'wc-prod-' . $post->ID . '-meta',
				'missing_product_seo_meta',
				'high',
				0.95,
				[ $permalink ],
				[ 'product_id' => $post->ID, 'has_title' => '' !== $seo_title, 'has_description' => '' !== $seo_desc ],
				[ 'tool' => 'update_seo_metadata', 'summary' => 'Add unique SEO title and meta description highlighting product benefits and specs.', 'params' => [ 'post_id' => $post->ID ] ],
				false
			);
		}

		if ( '' === $price ) {
			$findings[] = Finding_Formatter::make(
				'wc-prod-' . $post->ID . '-price',
				'missing_product_price',
				'high',
				0.95,
				[ $permalink ],
				[ 'product_id' => $post->ID ],
				[ 'tool' => null, 'manual_action' => true, 'summary' => 'Set product price so Product Offer schema is eligible for Google Merchant/Rich Results.', 'params' => [ 'product_id' => $post->ID ] ],
				true
			);
		}

		if ( '' === $sku ) {
			$findings[] = Finding_Formatter::make(
				'wc-prod-' . $post->ID . '-sku',
				'missing_product_sku',
				'medium',
				0.9,
				[ $permalink ],
				[ 'product_id' => $post->ID ],
				[ 'tool' => 'manage_woocommerce_seo', 'summary' => 'Add a unique SKU to strengthen Product structured data and inventory tracking.', 'params' => [ 'action' => 'update_identifiers', 'product_id' => $post->ID ] ],
				false
			);
		}

		if ( $thumb_id <= 0 ) {
			$findings[] = Finding_Formatter::make(
				'wc-prod-' . $post->ID . '-image',
				'missing_product_featured_image',
				'high',
				1.0,
				[ $permalink ],
				[ 'product_id' => $post->ID ],
				[ 'tool' => 'manage_seo_controls', 'summary' => 'Assign a high-quality featured product image (required for Product rich results).', 'params' => [ 'action' => 'set_featured_image', 'post_id' => $post->ID ] ],
				false
			);
		}

		if ( ! empty( $missing_alt_ids ) ) {
			$gallery_alt_templates = array_values(
				array_map(
					static fn( int $aid ): array => [
						'attachment_id' => $aid,
						'alt_text'      => '',
					],
					$missing_alt_ids
				)
			);
			$findings[]            = Finding_Formatter::make(
				'wc-prod-' . $post->ID . '-alt',
				'product_images_missing_alt',
				'medium',
				0.95,
				[ $permalink ],
				[ 'product_id' => $post->ID, 'missing_alt_attachment_ids' => $missing_alt_ids ],
				[ 'tool' => 'manage_woocommerce_seo', 'summary' => 'Add descriptive ALT text to all product featured and gallery images.', 'params' => [ 'action' => 'update_gallery_alts', 'product_id' => $post->ID, 'gallery_alts' => $gallery_alt_templates ] ],
				false
			);
		}

		if ( $word_count < 80 && '' === $plain_short ) {
			$findings[] = Finding_Formatter::make(
				'wc-prod-' . $post->ID . '-thin',
				'thin_product_description',
				'medium',
				0.85,
				[ $permalink ],
				[ 'product_id' => $post->ID, 'word_count' => $word_count, 'has_short_description' => false ],
				[ 'tool' => 'manage_woocommerce_seo', 'summary' => 'Write a unique product short or long description covering key features, use cases, and FAQs.', 'params' => [ 'action' => 'update_copy', 'product_id' => $post->ID ] ],
				false
			);
		}

		if ( 'outofstock' === $stock_status && ! in_array( 'noindex', $robots, true ) ) {
			$findings[] = Finding_Formatter::make(
				'wc-prod-' . $post->ID . '-oos',
				'out_of_stock_product_indexed',
				'low',
				0.8,
				[ $permalink ],
				[ 'product_id' => $post->ID, 'stock_status' => 'outofstock' ],
				[ 'tool' => 'manage_woocommerce_seo', 'summary' => 'Stage an out-of-stock strategy (redirect_302, redirect_301, gone_410, or noindex_follow) if discontinued.', 'params' => [ 'action' => 'set_oos_strategy', 'product_id' => $post->ID ] ],
				true
			);
		}

		return [
			'summary'  => [
				'product_id'      => $post->ID,
				'title'           => get_the_title( $post ),
				'url'             => $permalink,
				'price'           => $price,
				'sku'             => $sku,
				'stock_status'    => '' !== $stock_status ? $stock_status : 'unknown',
				'has_image'       => $thumb_id > 0,
				'missing_alt_cnt' => count( $missing_alt_ids ),
				'word_count'      => $word_count,
				'issues_count'    => count( $findings ),
			],
			'findings' => $findings,
		];
	}

	/**
	 * @return WP_Post|WP_Error
	 */
	private function validate_product_access( int $product_id ) {
		$post = get_post( $product_id );
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
			return new WP_Error( 'mcp_product_not_found', 'WooCommerce product not found.' );
		}
		if ( ! empty( $post->post_password ) ) {
			return new WP_Error( 'mcp_post_protected', 'Password-protected products cannot be accessed via MCP.' );
		}
		$settings = get_settings();
		if ( 'private' === $post->post_status && empty( $settings['allow_private_posts'] ) ) {
			return new WP_Error( 'mcp_private_post_forbidden', 'Private products are restricted by MCP settings.' );
		}
		return $post;
	}

	/**
	 * ممیزی تطابق تجاری زنده (Merchant SEO Intelligence):
	 * مقایسه قیمت، ارز، وضعیت موجودی، SKU، Variantها و Offer/AggregateOffer در HTML زنده محصول با دیتابیس ووکامرس.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function merchant_audit( int $product_id, int $limit, bool $force_refresh ) {
		$started_at      = microtime( true );
		$time_budget_sec = 8.0;
		$posts           = [];

		if ( $product_id > 0 ) {
			$post = $this->validate_product_access( $product_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$q = new WP_Query(
				[
					'post_type'      => [ 'product' ],
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				]
			);
			$posts = $q->posts;
		}

		$settings      = get_settings();
		$allow_private = ! empty( $settings['allow_private_posts'] );
		$audited       = [];
		$findings      = [];
		$in_sync_cnt   = 0;
		$drifted_cnt   = 0;
		$fetch_errors  = 0;
		$stopped_early = false;

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
				continue;
			}
			if ( ! empty( $post->post_password ) || ( 'private' === $post->post_status && ! $allow_private ) ) {
				continue;
			}
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$stopped_early = true;
				break;
			}

			$permalink = (string) get_permalink( $post );
			if ( ! $this->guard->is_same_site_url( $permalink ) ) {
				$fetch_errors++;
				continue;
			}

			$cache_key = 'wp_seo_mcp_wc_merch_' . md5( $post->ID . '|' . (string) $post->post_modified_gmt );
			$html      = '';
			$cached    = false;

			if ( ! $force_refresh ) {
				$cached_html = get_transient( $cache_key );
				if ( is_string( $cached_html ) && '' !== $cached_html ) {
					$html   = $cached_html;
					$cached = true;
				}
			}

			if ( '' === $html ) {
				$res = wp_safe_remote_get(
					$permalink,
					[
						'timeout'             => 6,
						'redirection'         => 0,
						'limit_response_size' => 2097152,
						'reject_unsafe_urls'  => true,
						'user-agent'          => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '2.6.0' ),
					]
				);
				if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
					$fetch_errors++;
					$http_code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
					$findings[] = Finding_Formatter::make(
						'wc-merch-' . $post->ID . '-fetch',
						'merchant_product_fetch_failed',
						'high',
						0.95,
						[ $permalink ],
						[ 'product_id' => $post->ID, 'http_status' => $http_code, 'error' => is_wp_error( $res ) ? $res->get_error_message() : '' ],
						[ 'tool' => 'audit_rendered_content', 'summary' => 'Product URL failed to return HTTP 200 for live merchant schema verification.', 'params' => [ 'action' => 'audit_page', 'post_id' => $post->ID ] ],
						false
					);
					continue;
				}
				$html = (string) wp_remote_retrieve_body( $res );
				if ( '' !== $html ) {
					set_transient( $cache_key, $html, 600 );
				}
			}

			$variations = $this->load_product_variations( $post->ID );
			$parity     = $this->analyze_product_merchant_parity( $post, $html, $variations );
			$parity['cached'] = $cached;

			if ( $parity['in_sync'] ) {
				$in_sync_cnt++;
			} else {
				$drifted_cnt++;
			}

			$audited[] = $parity['summary'];
			foreach ( $parity['findings'] as $f ) {
				$findings[] = $f;
			}
		}

		return [
			'available'     => true,
			'action'        => 'merchant_audit',
			'seo_provider'  => $this->adapter->get_provider_name(),
			'store_currency' => strtoupper( trim( (string) get_option( 'woocommerce_currency', 'USD' ) ) ),
			'summary'       => [
				'scanned_products' => count( $audited ),
				'in_sync_count'    => $in_sync_cnt,
				'drifted_count'    => $drifted_cnt,
				'fetch_errors'     => $fetch_errors,
				'findings_count'   => count( $findings ),
				'stopped_early'    => $stopped_early,
				'elapsed_ms'       => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
			],
			'products'      => $audited,
			'findings'      => $findings,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * تحلیل قطعی و قابل تست تطابق داده‌های تجاری محصول ووکامرس با HTML زنده و JSON-LD.
	 *
	 * @param WP_Post[] $variations
	 * @return array{in_sync: bool, summary: array<string, mixed>, findings: array<int, array<string, mixed>>}
	 */
	public function analyze_product_merchant_parity( WP_Post $product, string $rendered_html, array $variations = [] ): array {
		$pid          = (int) $product->ID;
		$permalink    = (string) get_permalink( $product );
		$currency     = strtoupper( trim( (string) get_option( 'woocommerce_currency', 'USD' ) ) );
		$stored_sku   = trim( (string) get_post_meta( $pid, '_sku', true ) );
		$stored_stock = strtolower( trim( (string) get_post_meta( $pid, '_stock_status', true ) ) );

		$raw_sale  = trim( (string) get_post_meta( $pid, '_sale_price', true ) );
		$raw_price = trim( (string) get_post_meta( $pid, '_price', true ) );
		$raw_reg   = trim( (string) get_post_meta( $pid, '_regular_price', true ) );
		$active_price_str = '' !== $raw_price ? $raw_price : ( '' !== $raw_sale ? $raw_sale : $raw_reg );
		$stored_price     = $this->parse_numeric_price( $active_price_str );

		// تحلیل متغیرها (Variable Product Variations)
		$is_variable       = ! empty( $variations );
		$var_prices        = [];
		$var_instock_cnt   = 0;
		$var_oos_cnt       = 0;
		$var_missing_price = [];
		$var_missing_sku   = [];

		foreach ( $variations as $var ) {
			if ( ! $var instanceof WP_Post ) {
				continue;
			}
			$vp_raw = trim( (string) get_post_meta( $var->ID, '_price', true ) );
			if ( '' === $vp_raw ) {
				$vp_raw = trim( (string) get_post_meta( $var->ID, '_regular_price', true ) );
			}
			$vp = $this->parse_numeric_price( $vp_raw );
			if ( null !== $vp ) {
				$var_prices[] = $vp;
			} else {
				$var_missing_price[] = (int) $var->ID;
			}
			$vs = strtolower( trim( (string) get_post_meta( $var->ID, '_stock_status', true ) ) );
			if ( 'outofstock' === $vs ) {
				$var_oos_cnt++;
			} else {
				$var_instock_cnt++;
			}
			if ( '' === trim( (string) get_post_meta( $var->ID, '_sku', true ) ) ) {
				$var_missing_sku[] = (int) $var->ID;
			}
		}

		$expected_min_price = ! empty( $var_prices ) ? min( $var_prices ) : $stored_price;
		$expected_max_price = ! empty( $var_prices ) ? max( $var_prices ) : $stored_price;
		$expected_stock     = $is_variable
			? ( $var_instock_cnt > 0 ? 'instock' : 'outofstock' )
			: ( '' !== $stored_stock ? $stored_stock : 'instock' );

		// استخراج نودهای Product / ProductGroup و تگ‌های OG از HTML زنده
		$extracted      = $this->extract_rendered_product_signals( $rendered_html );
		$product_nodes  = $extracted['product_nodes'];
		$og_price       = $this->parse_numeric_price( $extracted['og_price'] );
		$findings       = [];

		if ( empty( $product_nodes ) ) {
			$findings[] = Finding_Formatter::make(
				'wc-merch-' . $pid . '-no-schema',
				'missing_rendered_product_schema',
				'critical',
				0.95,
				[ $permalink ],
				[ 'product_id' => $pid ],
				[ 'tool' => 'audit_schema_markup', 'summary' => 'No Product or ProductGroup JSON-LD found in rendered HTML. Ensure WooCommerce or active SEO plugin outputs Product schema.', 'params' => [ 'post_id' => $pid ] ],
				false
			);
		} else {
			if ( count( $product_nodes ) > 1 ) {
				$findings[] = Finding_Formatter::make(
					'wc-merch-' . $pid . '-dup-schema',
					'duplicate_rendered_product_schema',
					'high',
					0.95,
					[ $permalink ],
					[ 'product_id' => $pid, 'product_nodes_count' => count( $product_nodes ) ],
					[ 'tool' => 'audit_site_health', 'summary' => sprintf( 'Found %d top-level Product/ProductGroup JSON-LD nodes on one page (likely WooCommerce + SEO plugin duplication).', count( $product_nodes ) ), 'params' => [ 'action' => 'plugin_conflicts' ] ],
					true
				);
			}

			$primary      = $product_nodes[0];
			$primary_type = is_array( $primary['@type'] ?? null ) ? implode( ',', $primary['@type'] ) : (string) ( $primary['@type'] ?? 'Product' );
			$rendered_sku = trim( (string) ( $primary['sku'] ?? '' ) );
			$has_variants = ! empty( $primary['hasVariant'] ) && is_array( $primary['hasVariant'] );
			$offers_info  = $this->extract_offers_summary( $primary );

			// بررسی فیلدهای الزامی Offer
			$missing_offer_fields = [];
			if ( ! $offers_info['has_offers'] ) {
				$missing_offer_fields[] = 'offers';
			} else {
				if ( null === $offers_info['price'] && null === $offers_info['low_price'] ) {
					$missing_offer_fields[] = 'price';
				}
				if ( '' === $offers_info['currency'] ) {
					$missing_offer_fields[] = 'priceCurrency';
				}
				if ( '' === $offers_info['availability'] ) {
					$missing_offer_fields[] = 'availability';
				}
			}
			if ( ! empty( $missing_offer_fields ) ) {
				$findings[] = Finding_Formatter::make(
					'wc-merch-' . $pid . '-offer-fields',
					'merchant_missing_offer_fields',
					'high',
					0.95,
					[ $permalink ],
					[ 'product_id' => $pid, 'missing_fields' => $missing_offer_fields ],
					[ 'tool' => 'audit_woocommerce_seo', 'summary' => 'Rendered Product Offer schema is missing required Merchant fields: ' . implode( ', ', $missing_offer_fields ) . '.', 'params' => [ 'action' => 'audit_products', 'product_id' => $pid ] ],
					false
				);
			}

			// تطابق قیمت (Single Offer یا AggregateOffer lowPrice/highPrice)
			if ( $offers_info['has_offers'] && null !== $expected_min_price ) {
				$price_mismatch = false;
				if ( $offers_info['is_aggregate'] && null !== $offers_info['low_price'] ) {
					if ( abs( $offers_info['low_price'] - $expected_min_price ) > 0.01 ) {
						$price_mismatch = true;
					}
					if ( null !== $offers_info['high_price'] && null !== $expected_max_price && abs( $offers_info['high_price'] - $expected_max_price ) > 0.01 ) {
						$price_mismatch = true;
					}
				} elseif ( null !== $offers_info['price'] ) {
					if ( abs( $offers_info['price'] - $expected_min_price ) > 0.01 && ( null === $stored_price || abs( $offers_info['price'] - $stored_price ) > 0.01 ) ) {
						$price_mismatch = true;
					}
				}

				if ( $price_mismatch ) {
					$findings[] = Finding_Formatter::make(
						'wc-merch-' . $pid . '-price-drift',
						'merchant_price_mismatch',
						'critical',
						0.95,
						[ $permalink ],
						[
							'product_id'     => $pid,
							'stored_price'   => $stored_price,
							'expected_min'   => $expected_min_price,
							'expected_max'   => $expected_max_price,
							'rendered_price' => $offers_info['price'],
							'rendered_low'   => $offers_info['low_price'],
							'rendered_high'  => $offers_info['high_price'],
						],
						[ 'tool' => 'audit_rendered_content', 'summary' => 'Rendered Product JSON-LD price does not match WooCommerce database price (possible stale page cache or currency plugin conflict — causes Google Merchant disapproval).', 'params' => [ 'action' => 'audit_page', 'post_id' => $pid, 'force_refresh' => true ] ],
						true
					);
				}
			}

			// تطابق واحد ارز
			if ( $offers_info['has_offers'] && '' !== $offers_info['currency'] && '' !== $currency && strtoupper( $offers_info['currency'] ) !== $currency ) {
				$findings[] = Finding_Formatter::make(
					'wc-merch-' . $pid . '-currency',
					'merchant_currency_mismatch',
					'high',
					0.95,
					[ $permalink ],
					[ 'product_id' => $pid, 'store_currency' => $currency, 'rendered_currency' => $offers_info['currency'] ],
					[ 'tool' => null, 'manual_action' => true, 'summary' => sprintf( 'Rendered priceCurrency "%s" differs from WooCommerce store currency "%s".', $offers_info['currency'], $currency ), 'params' => [ 'product_id' => $pid ] ],
					true
				);
			}

			// تطابق وضعیت موجودی (InStock / OutOfStock / BackOrder)
			if ( $offers_info['has_offers'] && '' !== $offers_info['availability'] ) {
				$norm_avail = $this->normalize_schema_availability( $offers_info['availability'] );
				$exp_avail  = $this->map_wc_stock_to_availability( $expected_stock );
				if ( '' !== $norm_avail && '' !== $exp_avail && $norm_avail !== $exp_avail ) {
					$findings[] = Finding_Formatter::make(
						'wc-merch-' . $pid . '-availability',
						'merchant_availability_mismatch',
						'critical',
						0.95,
						[ $permalink ],
						[
							'product_id'            => $pid,
							'wc_stock_status'       => $expected_stock,
							'expected_availability' => $exp_avail,
							'rendered_availability' => $norm_avail,
						],
						[ 'tool' => 'audit_rendered_content', 'summary' => sprintf( 'Rendered Offer availability ("%s") contradicts WooCommerce stock status ("%s"). Purge page cache or fix schema integration.', $norm_avail, $expected_stock ), 'params' => [ 'action' => 'audit_page', 'post_id' => $pid, 'force_refresh' => true ] ],
						true
					);
				}
			}

			// تطابق SKU
			if ( '' !== $stored_sku && '' !== $rendered_sku && $stored_sku !== $rendered_sku ) {
				$findings[] = Finding_Formatter::make(
					'wc-merch-' . $pid . '-sku-drift',
					'merchant_sku_mismatch',
					'medium',
					0.9,
					[ $permalink ],
					[ 'product_id' => $pid, 'stored_sku' => $stored_sku, 'rendered_sku' => $rendered_sku ],
					[ 'tool' => 'manage_woocommerce_seo', 'summary' => sprintf( 'Rendered schema SKU ("%s") differs from WooCommerce stored SKU ("%s").', $rendered_sku, $stored_sku ), 'params' => [ 'action' => 'update_identifiers', 'product_id' => $pid ] ],
					false
				);
			}

			// بررسی کامل بودن اسکیمای محصولات متغیر (Variable Products)
			if ( $is_variable ) {
				$has_price_spread = null !== $expected_min_price && null !== $expected_max_price && abs( $expected_max_price - $expected_min_price ) > 0.01;
				$lacks_var_schema = ! $offers_info['is_aggregate'] && ! $has_variants && $offers_info['offer_count'] < 2 && $has_price_spread;
				if ( $lacks_var_schema || ! empty( $var_missing_price ) ) {
					$findings[] = Finding_Formatter::make(
						'wc-merch-' . $pid . '-variants',
						'merchant_variant_schema_incomplete',
						'medium',
						0.85,
						[ $permalink ],
						[
							'product_id'               => $pid,
							'variations_count'         => count( $variations ),
							'has_price_spread'         => $has_price_spread,
							'schema_type'              => $primary_type,
							'offer_is_aggregate'       => $offers_info['is_aggregate'],
							'has_variant_nodes'        => $has_variants,
							'variations_missing_price' => $var_missing_price,
							'variations_missing_sku'   => $var_missing_sku,
						],
						[ 'tool' => 'audit_woocommerce_seo', 'summary' => 'Variable product has multiple variations/prices, but rendered schema lacks AggregateOffer/hasVariant coverage or some variations are missing prices.', 'params' => [ 'action' => 'audit_products', 'product_id' => $pid ] ],
						false
					);
				}
			}
		}

		// تطابق تگ Open Graph product:price:amount در صورت وجود
		if ( null !== $og_price && null !== $expected_min_price && abs( $og_price - $expected_min_price ) > 0.01 && ( null === $stored_price || abs( $og_price - $stored_price ) > 0.01 ) ) {
			$findings[] = Finding_Formatter::make(
				'wc-merch-' . $pid . '-og-price',
				'merchant_og_price_mismatch',
				'low',
				0.85,
				[ $permalink ],
				[ 'product_id' => $pid, 'stored_price' => $stored_price, 'og_price' => $og_price ],
				[ 'tool' => 'manage_seo_controls', 'summary' => 'Open Graph product:price:amount meta tag disagrees with WooCommerce active price.', 'params' => [ 'action' => 'get_controls', 'post_id' => $pid ] ],
				false
			);
		}

		$rendered_offers_summary = ! empty( $product_nodes ) ? $this->extract_offers_summary( $product_nodes[0] ) : null;

		return [
			'in_sync'  => empty( $findings ),
			'summary'  => [
				'product_id'          => $pid,
				'title'               => get_the_title( $product ),
				'url'                 => $permalink,
				'is_variable'         => $is_variable,
				'variations_count'    => count( $variations ),
				'in_sync'             => empty( $findings ),
				'stored'              => [
					'price'        => $stored_price,
					'min_price'    => $expected_min_price,
					'max_price'    => $expected_max_price,
					'currency'     => $currency,
					'stock_status' => $expected_stock,
					'sku'          => $stored_sku,
				],
				'rendered'            => [
					'product_nodes_count' => count( $product_nodes ),
					'offers'              => $rendered_offers_summary,
					'og_price'            => $og_price,
				],
				'issues_count'        => count( $findings ),
			],
			'findings' => $findings,
		];
	}

	/**
	 * @return WP_Post[]
	 */
	private function load_product_variations( int $product_id ): array {
		$q = new WP_Query(
			[
				'post_type'      => [ 'product_variation' ],
				'post_status'    => 'publish',
				'post_parent'    => $product_id,
				'posts_per_page' => 50,
				'no_found_rows'  => true,
			]
		);
		$out = [];
		foreach ( $q->posts as $p ) {
			if ( $p instanceof WP_Post && (int) $p->post_parent === $product_id ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * @return array{product_nodes: array<int, array<string, mixed>>, og_price: string, og_currency: string}
	 */
	private function extract_rendered_product_signals( string $html ): array {
		$product_nodes = [];
		$og_price      = '';
		$og_currency   = '';

		if ( '' === trim( $html ) ) {
			return [ 'product_nodes' => [], 'og_price' => '', 'og_currency' => '' ];
		}

		if ( preg_match_all( '/<script\b[^>]*type\s*=\s*["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $matches ) ) {
			foreach ( $matches[1] as $raw_json ) {
				$decoded = json_decode( trim( $raw_json ), true );
				if ( ! is_array( $decoded ) ) {
					continue;
				}
				$is_list    = [] === $decoded || array_keys( $decoded ) === range( 0, count( $decoded ) - 1 );
				$candidates = isset( $decoded['@graph'] ) && is_array( $decoded['@graph'] )
					? $decoded['@graph']
					: ( $is_list ? $decoded : [ $decoded ] );
				foreach ( $candidates as $node ) {
					if ( ! is_array( $node ) || empty( $node['@type'] ) ) {
						continue;
					}
					$types = array_map( static fn( $t ): string => strtolower( trim( (string) $t ) ), (array) $node['@type'] );
					if ( in_array( 'product', $types, true ) || in_array( 'productgroup', $types, true ) ) {
						$product_nodes[] = $node;
					}
				}
			}
		}

		if ( preg_match_all( '/<meta\b[^>]*>/i', $html, $mtags ) ) {
			foreach ( $mtags[0] as $tag ) {
				$prop = preg_match( '/property\s*=\s*["\']([^"\']+)["\']/i', $tag, $pm ) ? strtolower( trim( $pm[1] ) ) : '';
				$cont = preg_match( '/content\s*=\s*["\']([^"\']*)["\']/i', $tag, $cm ) ? trim( $cm[1] ) : '';
				if ( 'product:price:amount' === $prop && '' === $og_price ) {
					$og_price = $cont;
				} elseif ( 'product:price:currency' === $prop && '' === $og_currency ) {
					$og_currency = $cont;
				}
			}
		}

		return [
			'product_nodes' => $product_nodes,
			'og_price'      => $og_price,
			'og_currency'   => $og_currency,
		];
	}

	/**
	 * @param array<string, mixed> $product_node
	 * @return array{has_offers: bool, is_aggregate: bool, offer_count: int, price: float|null, low_price: float|null, high_price: float|null, currency: string, availability: string}
	 */
	private function extract_offers_summary( array $product_node ): array {
		$offers_raw = $product_node['offers'] ?? null;

		// پشتیبانی از ProductGroup -> hasVariant[].offers
		if ( null === $offers_raw && ! empty( $product_node['hasVariant'] ) && is_array( $product_node['hasVariant'] ) ) {
			$var_offers = [];
			foreach ( $product_node['hasVariant'] as $v ) {
				if ( is_array( $v ) && ! empty( $v['offers'] ) ) {
					$vo = $v['offers'];
					if ( is_array( $vo ) && isset( $vo['@type'] ) ) {
						$var_offers[] = $vo;
					} elseif ( is_array( $vo ) ) {
						foreach ( $vo as $sub ) {
							if ( is_array( $sub ) ) {
								$var_offers[] = $sub;
							}
						}
					}
				}
			}
			if ( ! empty( $var_offers ) ) {
				$offers_raw = $var_offers;
			}
		}

		if ( ! is_array( $offers_raw ) || empty( $offers_raw ) ) {
			return [
				'has_offers'   => false,
				'is_aggregate' => false,
				'offer_count'  => 0,
				'price'        => null,
				'low_price'    => null,
				'high_price'   => null,
				'currency'     => '',
				'availability' => '',
			];
		}

		$list = isset( $offers_raw['@type'] ) || isset( $offers_raw['price'] ) || isset( $offers_raw['lowPrice'] )
			? [ $offers_raw ]
			: array_values( array_filter( $offers_raw, 'is_array' ) );

		$is_aggregate = false;
		$prices       = [];
		$low_price    = null;
		$high_price   = null;
		$currency     = '';
		$avails       = [];

		foreach ( $list as $offer ) {
			$otype = strtolower( (string) ( $offer['@type'] ?? 'offer' ) );
			if ( 'aggregateoffer' === $otype ) {
				$is_aggregate = true;
			}
			if ( isset( $offer['price'] ) ) {
				$p = $this->parse_numeric_price( (string) $offer['price'] );
				if ( null !== $p ) {
					$prices[] = $p;
				}
			}
			if ( isset( $offer['priceSpecification']['price'] ) ) {
				$p = $this->parse_numeric_price( (string) $offer['priceSpecification']['price'] );
				if ( null !== $p ) {
					$prices[] = $p;
				}
			}
			if ( isset( $offer['lowPrice'] ) ) {
				$lp = $this->parse_numeric_price( (string) $offer['lowPrice'] );
				if ( null !== $lp ) {
					$low_price = null === $low_price ? $lp : min( $low_price, $lp );
				}
			}
			if ( isset( $offer['highPrice'] ) ) {
				$hp = $this->parse_numeric_price( (string) $offer['highPrice'] );
				if ( null !== $hp ) {
					$high_price = null === $high_price ? $hp : max( $high_price, $hp );
				}
			}
			if ( '' === $currency && ! empty( $offer['priceCurrency'] ) ) {
				$currency = strtoupper( trim( (string) $offer['priceCurrency'] ) );
			} elseif ( '' === $currency && ! empty( $offer['priceSpecification']['priceCurrency'] ) ) {
				$currency = strtoupper( trim( (string) $offer['priceSpecification']['priceCurrency'] ) );
			}
			if ( ! empty( $offer['availability'] ) && is_string( $offer['availability'] ) ) {
				$avails[] = $this->normalize_schema_availability( $offer['availability'] );
			}
		}

		if ( count( $list ) > 1 && ! empty( $prices ) ) {
			$is_aggregate = true;
			$low_price    = null === $low_price ? min( $prices ) : min( $low_price, min( $prices ) );
			$high_price   = null === $high_price ? max( $prices ) : max( $high_price, max( $prices ) );
		}

		$availability = '';
		$avails       = array_values( array_filter( $avails ) );
		if ( ! empty( $avails ) ) {
			$availability = in_array( 'InStock', $avails, true )
				? 'InStock'
				: ( in_array( 'BackOrder', $avails, true ) ? 'BackOrder' : $avails[0] );
		}

		return [
			'has_offers'   => ! empty( $list ),
			'is_aggregate' => $is_aggregate,
			'offer_count'  => count( $list ),
			'price'        => ! empty( $prices ) ? $prices[0] : $low_price,
			'low_price'    => $low_price,
			'high_price'   => $high_price,
			'currency'     => $currency,
			'availability' => $availability,
		];
	}

	private function parse_numeric_price( string $raw ): ?float {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return null;
		}
		$persian = [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' ];
		$ascii   = [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ];
		$clean   = str_replace( $persian, $ascii, $trimmed );
		$clean   = str_replace( [ ',', '٬', ' ', "\u{00A0}" ], '', $clean );
		$clean   = (string) preg_replace( '/[^0-9.\-]/', '', $clean );
		if ( '' === $clean || ! is_numeric( $clean ) ) {
			return null;
		}
		return round( (float) $clean, 2 );
	}

	private function normalize_schema_availability( string $raw ): string {
		$lc = strtolower( trim( $raw ) );
		if ( false !== strpos( $lc, 'instock' ) || false !== strpos( $lc, 'in_stock' ) || false !== strpos( $lc, 'limitedavailability' ) ) {
			return 'InStock';
		}
		if ( false !== strpos( $lc, 'outofstock' ) || false !== strpos( $lc, 'out_of_stock' ) || false !== strpos( $lc, 'soldout' ) || false !== strpos( $lc, 'discontinued' ) ) {
			return 'OutOfStock';
		}
		if ( false !== strpos( $lc, 'backorder' ) || false !== strpos( $lc, 'preorder' ) ) {
			return 'BackOrder';
		}
		return '';
	}

	private function map_wc_stock_to_availability( string $wc_stock ): string {
		switch ( strtolower( trim( $wc_stock ) ) ) {
			case 'instock':
				return 'InStock';
			case 'outofstock':
				return 'OutOfStock';
			case 'onbackorder':
				return 'BackOrder';
			default:
				return '';
		}
	}
}
