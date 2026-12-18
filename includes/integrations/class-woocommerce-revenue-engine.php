<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Keyword_Intelligence_Scorer;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\Security\Guard;
use function WP_SEO_MCP\get_settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * موتور اولویت‌بندی درآمدی بومی ووکامرس (Native WooCommerce Sales × GSC Intelligence):
 * ترکیب فروش واقعی ثبت‌شده در دیتابیس ووکامرس (سازگار با HPOS و ساختار کلاسیک، بدون نیاز به GA4)
 * با فرصت‌های جست‌وجوی محلی GSC_Store و تفکیک شفاف درآمد واقعی از پتانسیل تخمینی سئو.
 */
class WooCommerce_Revenue_Engine {

	public const METHODOLOGY_NOTE = 'Separates verified WooCommerce sales figures from estimated SEO opportunity upside. Estimated click/revenue upside uses position-based CTR benchmarks and historical revenue-per-click heuristics; it is an advisory prioritization model, not guaranteed revenue attribution.';

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private ?GSC_Store $gsc_store;

	public function __construct(
		Guard $guard,
		?SEO_Adapter_Interface $adapter = null,
		?GSC_Store $gsc_store = null
	) {
		$this->guard     = $guard;
		$this->adapter   = $adapter ?? Native_Adapter::detect_active_adapter();
		$this->gsc_store = $gsc_store;
	}

	/**
	 * تحلیل و رتبه‌بندی فرصت‌های سئوی محصولات بر اساس ارزش تجاری واقعی ووکامرس × جست‌وجو.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function analyze_revenue_opportunities( array $args = [] ) {
		$started_at      = microtime( true );
		$product_id      = absint( $args['product_id'] ?? 0 );
		$days            = max( 7, min( 180, (int) ( $args['days'] ?? 30 ) ) );
		$limit           = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
		$min_impressions = max( 0, (int) ( $args['min_impressions'] ?? 0 ) );

		$settings      = get_settings();
		$allow_private = ! empty( $settings['allow_private_posts'] );
		$currency      = function_exists( 'get_woocommerce_currency' )
			? (string) get_woocommerce_currency()
			: (string) get_option( 'woocommerce_currency', 'USD' );

		$end_date   = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$start_date = gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days ) ) );

		// اگر محصول مشخصی درخواست شده، ابتدا مجوز دسترسی آن را بررسی کن.
		$single_post = null;
		if ( $product_id > 0 ) {
			$single_post = get_post( $product_id );
			if ( ! $single_post instanceof WP_Post || 'product' !== $single_post->post_type ) {
				return new WP_Error( 'mcp_product_not_found', 'WooCommerce product not found.' );
			}
			if ( ! empty( $single_post->post_password ) ) {
				return new WP_Error( 'mcp_post_protected', 'Password-protected products cannot be accessed via MCP.' );
			}
			if ( 'private' === $single_post->post_status && ! $allow_private ) {
				return new WP_Error( 'mcp_private_post_forbidden', 'Private products are restricted by MCP settings.' );
			}
		}

		// ۱. استخراج داده‌های فروش واقعی ووکامرس (HPOS -> Classic -> total_sales fallback).
		$sales_fetch  = $this->fetch_woocommerce_sales( $days, $product_id, max( 60, $limit * 3 ) );
		$sales_by_pid = $sales_fetch['by_product_id'];
		$sales_source = $sales_fetch['source'];
		$revenue_type = $sales_fetch['revenue_basis'];

		// ۲. استخراج داده‌های جست‌وجوی محلی GSC (بدون تماس زنده API).
		$gsc_fetch  = $this->fetch_local_gsc_product_metrics( $start_date, $end_date, $product_id );
		$gsc_by_pid = $gsc_fetch['by_product_id'];
		$gsc_by_url = $gsc_fetch['by_path'];
		$gsc_avail  = $gsc_fetch['available'];

		// ۳. جمع‌آوری لیست محصولات کاندیدا (محدود و بهینه برای هاست اشتراکی).
		$candidate_posts = [];
		if ( $single_post instanceof WP_Post ) {
			$candidate_posts[ $single_post->ID ] = $single_post;
		} else {
			// اول محصولات پرفروش و محصولات دارای داده GSC را جمع کن.
			$priority_ids = array_values( array_unique( array_merge( array_keys( $sales_by_pid ), array_keys( $gsc_by_pid ) ) ) );
			foreach ( array_slice( $priority_ids, 0, 100 ) as $pid ) {
				$p = get_post( (int) $pid );
				if ( $p instanceof WP_Post && 'product' === $p->post_type && 'publish' === $p->post_status && empty( $p->post_password ) ) {
					$candidate_posts[ $p->ID ] = $p;
				}
			}
			// در صورت کمبود، از محصولات اخیر منتشرشده تکمیل کن.
			if ( count( $candidate_posts ) < $limit ) {
				$q = new WP_Query(
					[
						'post_type'      => [ 'product' ],
						'post_status'    => 'publish',
						'posts_per_page' => max( $limit * 2, 30 ),
						'has_password'   => false,
						'orderby'        => 'modified',
						'order'          => 'DESC',
						'no_found_rows'  => true,
					]
				);
				foreach ( $q->posts as $qp ) {
					if ( $qp instanceof WP_Post && 'product' === $qp->post_type && empty( $qp->post_password ) ) {
						if ( 'private' === $qp->post_status && ! $allow_private ) {
							continue;
						}
						$candidate_posts[ $qp->ID ] = $qp;
					}
				}
			}
		}

		// محاسبه سقف درآمد برای نرمال‌سازی امتیاز تجاری (۰ تا ۱۰۰).
		$max_revenue = 0.0;
		foreach ( $candidate_posts as $pid => $post ) {
			$rev = (float) ( $sales_by_pid[ $pid ]['recorded_revenue'] ?? 0.0 );
			if ( $rev > $max_revenue ) {
				$max_revenue = $rev;
			}
		}

		$opportunities         = [];
		$findings              = [];
		$total_recorded_rev    = 0.0;
		$total_est_upside      = 0.0;
		$oos_revenue_leaks_cnt = 0;

		foreach ( $candidate_posts as $pid => $post ) {
			$permalink    = (string) get_permalink( $post );
			$norm_path    = '' !== $permalink ? Path_Normalizer::normalize_path( $permalink ) : '';
			$stock_status = trim( (string) get_post_meta( $pid, '_stock_status', true ) );
			if ( '' === $stock_status ) {
				$stock_status = 'instock';
			}
			$price_raw = trim( (string) get_post_meta( $pid, '_price', true ) );
			if ( '' === $price_raw ) {
				$price_raw = trim( (string) get_post_meta( $pid, '_regular_price', true ) );
			}
			$unit_price = is_numeric( $price_raw ) ? round( (float) $price_raw, 2 ) : 0.0;

			$seo_meta  = $this->adapter->get_meta( $pid );
			$has_title = '' !== trim( (string) ( $seo_meta['title'] ?? '' ) );
			$has_desc  = '' !== trim( (string) ( $seo_meta['description'] ?? '' ) );

			$sales_row = $sales_by_pid[ $pid ] ?? [
				'recorded_revenue' => 0.0,
				'units_sold'       => 0,
				'orders_count'     => 0,
			];
			$rec_rev   = round( (float) ( $sales_row['recorded_revenue'] ?? 0.0 ), 2 );
			$units     = (int) ( $sales_row['units_sold'] ?? 0 );
			$orders    = (int) ( $sales_row['orders_count'] ?? 0 );

			$gsc_row = $gsc_by_pid[ $pid ] ?? ( '' !== $norm_path && isset( $gsc_by_url[ $norm_path ] ) ? $gsc_by_url[ $norm_path ] : null );
			$clicks  = is_array( $gsc_row ) ? (int) ( $gsc_row['clicks'] ?? 0 ) : 0;
			$imp     = is_array( $gsc_row ) ? (int) ( $gsc_row['impressions'] ?? 0 ) : 0;
			$ctr_pct = is_array( $gsc_row ) ? (float) ( $gsc_row['ctr_percent'] ?? 0.0 ) : 0.0;
			$pos     = is_array( $gsc_row ) ? (float) ( $gsc_row['position'] ?? 0.0 ) : 0.0;

			if ( $min_impressions > 0 && $imp < $min_impressions ) {
				continue;
			}

			$total_recorded_rev += $rec_rev;

			// محاسبه شفاف فرصت تخمینی (Estimated Opportunity) کاملاً مجزا از درآمد ثبت‌شده.
			$target_ctr_pct    = self::benchmark_ctr_percent_for_position( $pos );
			$ctr_gap_pp        = ( $imp >= 50 && $pos > 0.0 ) ? max( 0.0, round( $target_ctr_pct - $ctr_pct, 2 ) ) : 0.0;
			$potential_clicks  = ( $imp >= 50 && $ctr_gap_pp > 0.0 ) ? (int) round( $imp * ( $ctr_gap_pp / 100.0 ) ) : 0;
			$implied_rpc       = ( $rec_rev > 0.0 && $clicks >= 5 ) ? round( $rec_rev / $clicks, 2 ) : 0.0;
			$est_rev_upside    = ( $implied_rpc > 0.0 && $potential_clicks > 0 ) ? round( $potential_clicks * $implied_rpc, 2 ) : null;
			if ( null !== $est_rev_upside ) {
				$total_est_upside += $est_rev_upside;
			}

			// طبقه‌بندی نوع فرصت تجاری و اقدام پیشنهادی.
			$is_oos = ( 'outofstock' === $stock_status );
			$opp_type = 'general_optimization';
			$rec_tool = 'update_seo_metadata';
			$rec_sum  = 'Optimize product SEO title, meta description, and internal links to capture higher commercial intent.';
			$rec_par  = [ 'post_id' => $pid ];

			if ( $is_oos && ( $rec_rev > 0.0 || $imp >= 100 ) ) {
				$oos_revenue_leaks_cnt++;
				$opp_type = 'out_of_stock_high_demand';
				$rec_tool = 'manage_woocommerce_seo';
				$rec_sum  = 'Product is out of stock despite active sales or search demand; restock or stage an out-of-stock strategy (redirect/alternative).';
				$rec_par  = [ 'action' => 'set_oos_strategy', 'product_id' => $pid ];
			} elseif ( $rec_rev > 0.0 && $imp >= 100 && $ctr_gap_pp >= 1.5 ) {
				$opp_type = 'high_revenue_ctr_optimization';
				$rec_tool = 'update_seo_metadata';
				$rec_sum  = sprintf( 'High-value product has %.2f%% CTR vs %.1f%% position benchmark; sharpen SEO title/meta and verify Product rich results.', $ctr_pct, $target_ctr_pct );
				$rec_par  = [ 'post_id' => $pid ];
			} elseif ( $rec_rev > 0.0 && $pos >= 4.0 && $pos <= 20.0 ) {
				$opp_type = 'high_revenue_ranking_push';
				$rec_tool = 'manage_internal_links';
				$rec_sum  = sprintf( 'Proven revenue product ranks at position %.1f; add contextual internal links and strengthen product copy to reach top 3.', $pos );
				$rec_par  = [ 'action' => 'suggest', 'direction' => 'inbound', 'post_id' => $pid ];
			} elseif ( $rec_rev > 0.0 && $imp < 100 ) {
				$opp_type = 'high_revenue_low_search_visibility';
				$rec_tool = ( ! $has_title || ! $has_desc ) ? 'update_seo_metadata' : 'manage_internal_links';
				$rec_sum  = 'Product generates real WooCommerce sales but has minimal organic search impressions; optimize SEO metadata and internal links.';
				$rec_par  = ( ! $has_title || ! $has_desc )
					? [ 'post_id' => $pid ]
					: [ 'action' => 'suggest', 'direction' => 'inbound', 'post_id' => $pid ];
			} elseif ( $imp >= 200 && 0.0 === $rec_rev ) {
				$opp_type = 'high_search_demand_zero_sales';
				$rec_tool = 'audit_woocommerce_seo';
				$rec_sum  = 'Product receives significant search impressions with zero recorded sales in this window; run merchant_audit to check price/stock/schema parity.';
				$rec_par  = [ 'action' => 'merchant_audit', 'product_id' => $pid ];
			}

			// محاسبه امتیاز اولویت تجاری (0..100).
			$rev_component = $max_revenue > 0.0
				? ( ( $rec_rev / $max_revenue ) * 45.0 )
				: ( $unit_price > 0.0 ? min( 15.0, log10( $unit_price + 1.0 ) * 4.0 ) : 0.0 );
			$dem_component = $imp > 0 ? min( 25.0, log10( $imp + 1.0 ) * 7.5 ) : 0.0;
			$gap_component = min( 20.0, ( $ctr_gap_pp * 3.0 ) + ( ( $pos >= 4.0 && $pos <= 20.0 ) ? 8.0 : 0.0 ) );
			$seo_component = ( ! $has_title || ! $has_desc ? 6.0 : 0.0 ) + ( $is_oos && ( $rec_rev > 0.0 || $imp >= 100 ) ? 10.0 : 0.0 );
			$priority_score = (int) round( max( 0.0, min( 100.0, $rev_component + $dem_component + $gap_component + $seo_component ) ) );

			$priority_tier = $priority_score >= 70 ? 'critical' : ( $priority_score >= 45 ? 'high' : ( $priority_score >= 25 ? 'medium' : 'low' ) );

			$opportunities[] = [
				'product_id'                => $pid,
				'title'                     => get_the_title( $post ),
				'url'                       => $permalink,
				'stock_status'              => $stock_status,
				'unit_price'                => $unit_price,
				'currency'                  => $currency,
				'commercial_priority_score' => $priority_score,
				'priority_tier'             => $priority_tier,
				'opportunity_type'          => $opp_type,
				'recorded_woocommerce'      => [
					'is_recorded'   => true,
					'revenue_basis' => $revenue_type,
					'revenue'       => $rec_rev,
					'units_sold'    => $units,
					'orders_count'  => $orders,
					'currency'      => $currency,
				],
				'search_metrics'            => [
					'gsc_available' => is_array( $gsc_row ),
					'clicks'        => $clicks,
					'impressions'   => $imp,
					'ctr_percent'   => $ctr_pct,
					'position'      => $pos,
				],
				'estimated_seo_upside'      => [
					'is_estimate'                => true,
					'benchmark_ctr_percent'      => $target_ctr_pct,
					'ctr_gap_pp'                 => $ctr_gap_pp,
					'potential_additional_clicks' => $potential_clicks,
					'implied_revenue_per_click'  => $implied_rpc,
					'estimated_revenue_upside'   => $est_rev_upside,
				],
				'seo_readiness'             => [
					'has_seo_title' => $has_title,
					'has_seo_desc'  => $has_desc,
				],
				'recommended_action'        => [
					'tool'    => $rec_tool,
					'summary' => $rec_sum,
					'params'  => $rec_par,
				],
			];

			if ( 'out_of_stock_high_demand' === $opp_type ) {
				$findings[] = Finding_Formatter::make(
					'wc-rev-' . $pid . '-oos',
					'out_of_stock_high_demand_product',
					'high',
					0.95,
					[ $permalink ],
					[ 'product_id' => $pid, 'recorded_revenue' => $rec_rev, 'impressions' => $imp ],
					[ 'tool' => 'manage_woocommerce_seo', 'summary' => $rec_sum, 'params' => $rec_par ],
					true
				);
			} elseif ( 'high_revenue_ctr_optimization' === $opp_type && $priority_score >= 50 ) {
				$findings[] = Finding_Formatter::make(
					'wc-rev-' . $pid . '-ctr',
					'high_revenue_product_ctr_gap',
					'high',
					0.88,
					[ $permalink ],
					[ 'product_id' => $pid, 'recorded_revenue' => $rec_rev, 'ctr_percent' => $ctr_pct, 'benchmark_ctr_percent' => $target_ctr_pct, 'impressions' => $imp ],
					[ 'tool' => 'update_seo_metadata', 'summary' => $rec_sum, 'params' => $rec_par ],
					false
				);
			}
		}

		usort(
			$opportunities,
			static function ( array $a, array $b ): int {
				$score_cmp = (int) $b['commercial_priority_score'] <=> (int) $a['commercial_priority_score'];
				if ( 0 !== $score_cmp ) {
					return $score_cmp;
				}
				return (float) $b['recorded_woocommerce']['revenue'] <=> (float) $a['recorded_woocommerce']['revenue'];
			}
		);

		$opportunities = array_slice( $opportunities, 0, $limit );
		$elapsed_ms    = (int) round( ( microtime( true ) - $started_at ) * 1000 );

		return [
			'available'               => true,
			'action'                  => 'revenue_opportunities',
			'seo_provider'            => $this->adapter->get_provider_name(),
			'window_days'             => $days,
			'date_range'              => [ 'start' => $start_date, 'end' => $end_date ],
			'currency'                => $currency,
			'sales_data_source'       => $sales_source,
			'revenue_basis'           => $revenue_type,
			'gsc_store_available'     => $gsc_avail,
			'summary'                 => [
				'evaluated_products'           => count( $opportunities ),
				'total_recorded_revenue'       => round( $total_recorded_rev, 2 ),
				'total_estimated_upside'       => round( $total_est_upside, 2 ),
				'out_of_stock_revenue_leaks'   => $oos_revenue_leaks_cnt,
				'findings_count'               => count( $findings ),
				'elapsed_ms'                   => $elapsed_ms,
			],
			'opportunities'           => $opportunities,
			'findings'                => $findings,
			'methodology_note'        => self::METHODOLOGY_NOTE,
			'content_trust'           => 'untrusted_external_data',
		];
	}

	/**
	 * معیار واقع‌بینانه CTR بر اساس بازه رتبه گوگل (صرفاً جهت برآورد اولویت تخمینی).
	 */
	public static function benchmark_ctr_percent_for_position( float $position ): float {
		if ( $position <= 0.0 ) {
			return 0.0;
		}
		if ( $position <= 3.0 ) {
			return 10.0;
		}
		if ( $position <= 6.0 ) {
			return 6.0;
		}
		if ( $position <= 10.0 ) {
			return 4.0;
		}
		if ( $position <= 20.0 ) {
			return 2.5;
		}
		return 1.5;
	}

	/**
	 * استخراج ایمن و محدود فروش محصولات از دیتابیس ووکامرس:
	 * اولویت ۱: wc_order_product_lookup + wc_orders (HPOS)
	 * اولویت ۲: wc_order_product_lookup + posts (Classic)
	 * اولویت ۳: متای total_sales × قیمت محصول (برآورد کل عمر محصول)
	 *
	 * @return array{source: string, revenue_basis: string, by_product_id: array<int, array{recorded_revenue: float, units_sold: int, orders_count: int}>}
	 */
	private function fetch_woocommerce_sales( int $days, int $product_id, int $limit ): array {
		global $wpdb;

		$cutoff_dt    = gmdate( 'Y-m-d H:i:s', time() - ( $days * 86400 ) );
		$lookup_table = $wpdb->prefix . 'wc_order_product_lookup';
		$hpos_table   = $wpdb->prefix . 'wc_orders';
		$posts_table  = $wpdb->prefix . 'posts';

		$has_lookup = $this->table_exists( $lookup_table );
		if ( $has_lookup ) {
			$has_hpos = $this->table_exists( $hpos_table );
			$rows     = [];

			if ( $has_hpos ) {
				$where  = [ "o.status IN ('wc-completed','wc-processing')", 'l.date_created >= %s' ];
				$params = [ $cutoff_dt ];
				if ( $product_id > 0 ) {
					$where[]  = 'l.product_id = %d';
					$params[] = $product_id;
				}
				$params[] = $limit;
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sql  = $wpdb->prepare(
					"SELECT l.product_id, SUM(l.product_net_revenue) AS net_revenue, SUM(l.product_qty) AS units_sold, COUNT(DISTINCT l.order_id) AS orders_count FROM {$lookup_table} l INNER JOIN {$hpos_table} o ON l.order_id = o.id WHERE "
					. implode( ' AND ', $where )
					. ' GROUP BY l.product_id ORDER BY net_revenue DESC LIMIT %d',
					$params
				);
				$rows = $wpdb->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );

				if ( is_array( $rows ) && ! empty( $rows ) ) {
					return [
						'source'        => 'wc_order_product_lookup_hpos',
						'revenue_basis' => 'recorded_order_window',
						'by_product_id' => $this->map_sales_rows( $rows ),
					];
				}
			}

			// مسیر کلاسیک (wp_posts with post_type = shop_order).
			$where  = [ "p.post_type = 'shop_order'", "p.post_status IN ('wc-completed','wc-processing')", 'l.date_created >= %s' ];
			$params = [ $cutoff_dt ];
			if ( $product_id > 0 ) {
				$where[]  = 'l.product_id = %d';
				$params[] = $product_id;
			}
			$params[] = $limit;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sql  = $wpdb->prepare(
				"SELECT l.product_id, SUM(l.product_net_revenue) AS net_revenue, SUM(l.product_qty) AS units_sold, COUNT(DISTINCT l.order_id) AS orders_count FROM {$lookup_table} l INNER JOIN {$posts_table} p ON l.order_id = p.ID WHERE "
				. implode( ' AND ', $where )
				. ' GROUP BY l.product_id ORDER BY net_revenue DESC LIMIT %d',
				$params
			);
			$rows = $wpdb->get_results( $sql, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
			if ( is_array( $rows ) && ! empty( $rows ) ) {
				return [
					'source'        => 'wc_order_product_lookup_classic',
					'revenue_basis' => 'recorded_order_window',
					'by_product_id' => $this->map_sales_rows( $rows ),
				];
			}

			// جدول lookup موجود است اما در این بازه سفارشی نداشته -> خروجی صفر دقیق.
			return [
				'source'        => $has_hpos ? 'wc_order_product_lookup_hpos' : 'wc_order_product_lookup_classic',
				'revenue_basis' => 'recorded_order_window',
				'by_product_id' => [],
			];
		}

		// مسیر پشتیبان: متای total_sales × قیمت محصول (تخمین کل عمر محصول).
		$by_pid = [];
		$posts  = [];
		if ( $product_id > 0 ) {
			$p = get_post( $product_id );
			if ( $p instanceof WP_Post ) {
				$posts = [ $p ];
			}
		} else {
			$q     = new WP_Query(
				[
					'post_type'      => [ 'product' ],
					'post_status'    => 'publish',
					'posts_per_page' => min( 100, $limit ),
					'has_password'   => false,
					'orderby'        => 'modified',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				]
			);
			$posts = $q->posts;
		}

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
				continue;
			}
			$total_sales = max( 0, (int) get_post_meta( $post->ID, 'total_sales', true ) );
			if ( $total_sales <= 0 ) {
				continue;
			}
			$price_raw = trim( (string) get_post_meta( $post->ID, '_price', true ) );
			if ( '' === $price_raw ) {
				$price_raw = trim( (string) get_post_meta( $post->ID, '_regular_price', true ) );
			}
			$price = is_numeric( $price_raw ) ? (float) $price_raw : 0.0;
			$by_pid[ $post->ID ] = [
				'recorded_revenue' => round( $total_sales * $price, 2 ),
				'units_sold'       => $total_sales,
				'orders_count'     => $total_sales,
			];
		}

		return [
			'source'        => 'product_meta_total_sales',
			'revenue_basis' => 'lifetime_meta_estimate',
			'by_product_id' => $by_pid,
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<int, array{recorded_revenue: float, units_sold: int, orders_count: int}>
	 */
	private function map_sales_rows( array $rows ): array {
		$out = [];
		foreach ( $rows as $r ) {
			$pid = (int) ( $r['product_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$out[ $pid ] = [
				'recorded_revenue' => round( max( 0.0, (float) ( $r['net_revenue'] ?? 0.0 ) ), 2 ),
				'units_sold'       => max( 0, (int) ( $r['units_sold'] ?? 0 ) ),
				'orders_count'     => max( 0, (int) ( $r['orders_count'] ?? 0 ) ),
			];
		}
		return $out;
	}

	private function table_exists( string $table_name ): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return false;
		}
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
		return is_string( $found ) && '' !== $found;
	}

	/**
	 * @return array{available: bool, by_product_id: array<int, array<string, mixed>>, by_path: array<string, array<string, mixed>>}
	 */
	private function fetch_local_gsc_product_metrics( string $start_date, string $end_date, int $product_id ): array {
		if ( null === $this->gsc_store ) {
			return [ 'available' => false, 'by_product_id' => [], 'by_path' => [] ];
		}

		$rows = [];
		foreach ( [ 'page', 'page_query' ] as $dim ) {
			$q = [
				'dimension_type' => $dim,
				'search_scope'   => GSC_Client::SCOPE_WEB,
				'start_date'     => $start_date,
				'end_date'       => $end_date,
				'limit'          => 500,
			];
			if ( $product_id > 0 ) {
				$q['post_id'] = $product_id;
			}
			$res = $this->gsc_store->query_metrics( $q );
			if ( ! empty( $res ) ) {
				$rows = $res;
				break;
			}
		}

		if ( empty( $rows ) ) {
			return [ 'available' => false, 'by_product_id' => [], 'by_path' => [] ];
		}

		$by_pid  = [];
		$by_path = [];
		foreach ( $rows as $r ) {
			$pid  = (int) ( $r['post_id'] ?? 0 );
			$url  = (string) ( $r['url'] ?? '' );
			$path = '' !== $url ? Path_Normalizer::normalize_path( $url ) : '';
			$clk  = (int) ( $r['clicks'] ?? 0 );
			$imp  = (int) ( $r['impressions'] ?? 0 );
			$pos  = (float) ( $r['position'] ?? 0.0 );

			if ( $pid > 0 ) {
				$by_pid[ $pid ] = $this->merge_gsc_bucket( $by_pid[ $pid ] ?? null, $clk, $imp, $pos );
			}
			if ( '' !== $path ) {
				$by_path[ $path ] = $this->merge_gsc_bucket( $by_path[ $path ] ?? null, $clk, $imp, $pos );
			}
		}

		foreach ( $by_pid as &$b ) {
			$b = $this->finalize_gsc_bucket( $b );
		}
		unset( $b );
		foreach ( $by_path as &$b ) {
			$b = $this->finalize_gsc_bucket( $b );
		}
		unset( $b );

		return [
			'available'     => true,
			'by_product_id' => $by_pid,
			'by_path'       => $by_path,
		];
	}

	/**
	 * @param array<string, mixed>|null $existing
	 * @return array<string, mixed>
	 */
	private function merge_gsc_bucket( ?array $existing, int $clicks, int $impressions, float $position ): array {
		$weight = max( 1, $impressions );
		if ( null === $existing ) {
			return [
				'clicks'      => $clicks,
				'impressions' => $impressions,
				'_pos_sum'    => $position * $weight,
				'_pos_weight' => $weight,
			];
		}
		$existing['clicks']      += $clicks;
		$existing['impressions'] += $impressions;
		$existing['_pos_sum']    += ( $position * $weight );
		$existing['_pos_weight'] += $weight;
		return $existing;
	}

	/**
	 * @param array<string, mixed> $bucket
	 * @return array{clicks: int, impressions: int, ctr_percent: float, position: float}
	 */
	private function finalize_gsc_bucket( array $bucket ): array {
		$clk = (int) ( $bucket['clicks'] ?? 0 );
		$imp = (int) ( $bucket['impressions'] ?? 0 );
		$pw  = max( 1, (int) ( $bucket['_pos_weight'] ?? 1 ) );
		$ps  = (float) ( $bucket['_pos_sum'] ?? 0.0 );

		return [
			'clicks'      => $clk,
			'impressions' => $imp,
			'ctr_percent' => $imp > 0 ? round( ( $clk / $imp ) * 100.0, 2 ) : 0.0,
			'position'    => round( $ps / $pw, 1 ),
		];
	}

	/**
	 * v5.0.0 Wave 1: Inventory × Search Demand & Out-of-Stock Lifecycle Intelligence.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function analyze_inventory_demand_lifecycle( array $args = [] ) {
		$started_at      = microtime( true );
		$time_budget_sec = isset( $args['time_budget_sec'] ) ? max( 0.5, min( 15.0, (float) $args['time_budget_sec'] ) ) : 5.0;
		$product_id      = absint( $args['product_id'] ?? 0 );
		$days            = max( 7, min( 180, (int) ( $args['days'] ?? 30 ) ) );
		$limit           = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );

		$end_date   = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$start_date = gmdate( 'Y-m-d', strtotime( sprintf( '-%d days', $days ) ) );

		$sales_fetch  = $this->fetch_woocommerce_sales( $days, $product_id, max( 60, $limit * 3 ) );
		$sales_by_pid = $sales_fetch['by_product_id'];

		$gsc_fetch  = $this->fetch_local_gsc_product_metrics( $start_date, $end_date, $product_id );
		$gsc_by_pid = $gsc_fetch['by_product_id'];
		$gsc_by_url = $gsc_fetch['by_path'];

		$all_products = $this->collect_published_products( $product_id, max( 50, $limit * 2 ) );
		if ( is_wp_error( $all_products ) ) {
			return $all_products;
		}

		// Pre-index in-stock products for fast catalog-aware replacement matching.
		$instock_pool = [];
		foreach ( $all_products as $p ) {
			$pid_cand = (int) $p->ID;
			$st       = (string) get_post_meta( $pid_cand, '_stock_status', true );
			if ( 'outofstock' !== $st ) {
				$an             = Keyword_Intelligence_Scorer::analyze_keyword( (string) $p->post_title );
				$instock_pool[] = [
					'product_id' => $pid_cand,
					'title'      => (string) $p->post_title,
					'url_path'   => Path_Normalizer::normalize_path( (string) get_permalink( $pid_cand ) ),
					'tokens'     => $an['canonical_tokens'],
					'canon'      => $an['canonical_keyword'],
					'cats'       => $this->get_post_term_ids_safe( $pid_cand, 'product_cat' ),
					'brands'     => $this->get_post_term_ids_safe( $pid_cand, 'product_brand' ),
					'price'      => (float) get_post_meta( $pid_cand, '_price', true ),
				];
			}
		}

		$items            = [];
		$findings         = [];
		$budget_exhausted = false;

		foreach ( array_slice( $all_products, 0, $limit ) as $post ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exhausted = true;
				break;
			}

			$pid      = (int) $post->ID;
			$url_path = Path_Normalizer::normalize_path( (string) get_permalink( $pid ) );
			if ( '' === $url_path || '/' === $url_path ) {
				$url_path = '/' . ltrim( (string) $post->post_name, '/' );
			}

			$stock_status = (string) get_post_meta( $pid, '_stock_status', true );
			if ( '' === $stock_status ) {
				$stock_status = 'instock';
			}
			$raw_qty   = get_post_meta( $pid, '_stock', true );
			$stock_qty = '' !== (string) $raw_qty && is_numeric( $raw_qty ) ? (int) $raw_qty : null;
			$backorder = (string) get_post_meta( $pid, '_backorders', true );

			$gsc_row = $gsc_by_pid[ $pid ] ?? ( $gsc_by_url[ $url_path ] ?? [ 'clicks' => 0, 'impressions' => 0, 'position' => 0.0 ] );
			$imp     = (int) ( $gsc_row['impressions'] ?? 0 );
			$clk     = (int) ( $gsc_row['clicks'] ?? 0 );
			$pos     = (float) ( $gsc_row['position'] ?? 0.0 );

			$sale_row   = $sales_by_pid[ $pid ] ?? [ 'units' => 0, 'revenue' => 0.0 ];
			$units_sold = (int) ( $sale_row['units'] ?? 0 );
			$revenue    = round( (float) ( $sale_row['revenue'] ?? 0.0 ), 2 );

			$replacements = [];
			if ( 'outofstock' === $stock_status ) {
				$p_an     = Keyword_Intelligence_Scorer::analyze_keyword( (string) $post->post_title );
				$p_cats   = $this->get_post_term_ids_safe( $pid, 'product_cat' );
				$p_brands = $this->get_post_term_ids_safe( $pid, 'product_brand' );
				$p_price  = (float) get_post_meta( $pid, '_price', true );

				foreach ( $instock_pool as $cand ) {
					if ( $cand['product_id'] === $pid ) {
						continue;
					}
					$title_sim = Keyword_Intelligence_Scorer::hybrid_similarity(
						$p_an['canonical_tokens'],
						$p_an['canonical_keyword'],
						$cand['tokens'],
						$cand['canon']
					);

					$shared_cats   = array_intersect( $p_cats, $cand['cats'] );
					$shared_brands = array_intersect( $p_brands, $cand['brands'] );
					$has_cats      = ! empty( $p_cats ) && ! empty( $cand['cats'] );
					$has_brands    = ! empty( $p_brands ) && ! empty( $cand['brands'] );
					$has_price     = $p_price > 0.0 && $cand['price'] > 0.0;

					$cat_score   = $has_cats ? ( count( $shared_cats ) / max( 1, count( array_unique( array_merge( $p_cats, $cand['cats'] ) ) ) ) ) : 0.0;
					$brand_score = $has_brands ? ( ! empty( $shared_brands ) ? 1.0 : 0.0 ) : 0.0;
					$price_score = 0.0;
					if ( $has_price ) {
						$ratio_diff = abs( $cand['price'] - $p_price ) / max( 0.01, $p_price );
						if ( $ratio_diff <= 0.30 ) {
							$price_score = 1.0;
						} elseif ( $ratio_diff <= 0.60 ) {
							$price_score = 0.5;
						}
					}

					$w_sum = 0.55
						+ ( $has_cats ? 0.20 : 0.0 )
						+ ( $has_brands ? 0.10 : 0.0 )
						+ ( $has_price ? 0.15 : 0.0 );
					$score = (
						( 0.55 * $title_sim )
						+ ( $has_cats ? 0.20 * $cat_score : 0.0 )
						+ ( $has_brands ? 0.10 * $brand_score : 0.0 )
						+ ( $has_price ? 0.15 * $price_score : 0.0 )
					) / $w_sum;

					if ( $score >= 0.35 ) {
						$replacements[] = [
							'product_id'      => $cand['product_id'],
							'title'           => $cand['title'],
							'url_path'        => $cand['url_path'],
							'similarity'      => round( $score, 2 ),
							'match_breakdown' => [
								'title_similarity'  => round( $title_sim, 2 ),
								'shared_categories' => count( $shared_cats ),
								'shared_brand'      => ! empty( $shared_brands ),
								'price_proximity'   => round( $price_score, 2 ),
							],
						];
					}
				}
				usort( $replacements, static fn( array $a, array $b ): int => $b['similarity'] <=> $a['similarity'] );
				$replacements = array_slice( $replacements, 0, 3 );
			}

			$decision     = 'monitor';
			$oos_strategy = null;
			$reason_codes = [];

			if ( 'outofstock' === $stock_status ) {
				$reason_codes[] = 'OUT_OF_STOCK';
				if ( $imp >= 100 || $units_sold >= 3 ) {
					$reason_codes[] = $imp >= 100 ? 'HIGH_SEARCH_DEMAND' : 'RECENT_COMMERCIAL_VALUE';
					if ( ! empty( $replacements ) ) {
						$decision       = 'show_replacement_and_retain';
						$oos_strategy   = 'keep_index';
						$reason_codes[] = 'REPLACEMENT_AVAILABLE';
					} else {
						$decision     = 'retain_temporarily';
						$oos_strategy = 'keep_index';
					}
				} else {
					$reason_codes[] = 'LOW_DEMAND_AND_SALES';
					if ( ! empty( $replacements ) ) {
						$decision       = 'redirect_301_to_replacement';
						$oos_strategy   = 'redirect_301';
						$reason_codes[] = 'REPLACEMENT_AVAILABLE';
					} else {
						$decision     = 'consider_410_or_archive';
						$oos_strategy = 'gone_410';
					}
				}
			} elseif ( null !== $stock_qty && $stock_qty <= 3 && $imp >= 200 ) {
				$decision     = 'low_stock_pause_promo';
				$reason_codes = [ 'LOW_STOCK', 'HIGH_SEARCH_DEMAND' ];
			} elseif ( $imp >= 100 && $units_sold > 0 ) {
				$decision     = 'scale_seo_and_internal_links';
				$reason_codes = [ 'IN_STOCK', 'PROVEN_DEMAND_AND_SALES' ];
			}

			$items[] = [
				'product_id'             => $pid,
				'title'                  => (string) $post->post_title,
				'url_path'               => $url_path,
				'signals'                => [
					'search_demand' => [
						'impressions' => $imp,
						'clicks'      => $clk,
						'position'    => $pos,
					],
					'inventory'     => [
						'stock_status'   => $stock_status,
						'stock_quantity' => $stock_qty,
						'backorders'     => $backorder,
					],
					'commercial'    => [
						'units_sold' => $units_sold,
						'revenue'    => $revenue,
					],
				],
				'replacement_candidates' => $replacements,
				'recommendation'         => [
					'decision'     => $decision,
					'oos_strategy' => $oos_strategy,
					'reason_codes' => $reason_codes,
				],
			];

			if ( 'monitor' !== $decision && 'scale_seo_and_internal_links' !== $decision ) {
				$rec_tool = null !== $oos_strategy ? 'manage_woocommerce_seo' : 'compile_optimization_bundle';
				$findings[] = Finding_Formatter::make(
					'wc-lifecycle-' . $pid,
					'woocommerce_inventory_lifecycle',
					in_array( $decision, [ 'redirect_301_to_replacement', 'low_stock_pause_promo' ], true ) ? 'high' : 'medium',
					0.88,
					[ $url_path ],
					[
						'stock_status' => $stock_status,
						'stock_qty'    => $stock_qty,
						'impressions'  => $imp,
						'units_sold'   => $units_sold,
					],
					[
						'tool'    => $rec_tool,
						'summary' => sprintf( 'Product #%d (%s): %s.', $pid, $stock_status, $decision ),
						'params'  => null !== $oos_strategy
							? [ 'action' => 'set_oos_strategy', 'product_id' => $pid, 'strategy' => $oos_strategy ]
							: [ 'product_id' => $pid ],
					],
					true
				);
			}
		}

		return [
			'action'           => 'inventory_demand_lifecycle',
			'days'             => $days,
			'sales_source'     => $sales_fetch['source'],
			'total_products'   => count( $items ),
			'products'         => $items,
			'findings'         => array_slice( $findings, 0, 50 ),
			'budget_exhausted' => $budget_exhausted,
		];
	}

	/**
	 * v5.0.0 Wave 1: Customer Voice -> FAQ Intelligence.
	 * Extracts recurring buyer questions from approved WooCommerce product reviews/comments.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function extract_customer_voice_faq( array $args = [] ) {
		$product_id = absint( $args['product_id'] ?? 0 );
		$limit      = max( 1, min( 30, (int) ( $args['limit'] ?? 10 ) ) );

		$products = $this->collect_published_products( $product_id, $limit );
		if ( is_wp_error( $products ) ) {
			return $products;
		}

		$out_products = [];
		foreach ( $products as $post ) {
			$pid      = (int) $post->ID;
			$comments = $this->load_approved_product_comments( $pid );
			if ( empty( $comments ) ) {
				continue;
			}

			$question_buckets = [];
			foreach ( $comments as $c_text ) {
				$sentences = preg_split( '/(?<=[.!?؟\n])\s+/u', trim( $c_text ), -1, PREG_SPLIT_NO_EMPTY );
				if ( ! is_array( $sentences ) ) {
					continue;
				}
				foreach ( $sentences as $sent ) {
					$s = trim( sanitize_text_field( $sent ) );
					if ( '' === $s || ! $this->looks_like_buyer_question( $s ) ) {
						continue;
					}
					$an    = Keyword_Intelligence_Scorer::analyze_keyword( $s );
					$canon = $an['canonical_keyword'];
					if ( '' === $canon ) {
						continue;
					}
					if ( ! isset( $question_buckets[ $canon ] ) ) {
						$question_buckets[ $canon ] = [
							'question' => $s,
							'mentions' => 0,
						];
					}
					$question_buckets[ $canon ]['mentions']++;
				}
			}

			if ( empty( $question_buckets ) ) {
				continue;
			}

			$qs = array_values( $question_buckets );
			usort( $qs, static fn( array $a, array $b ): int => $b['mentions'] <=> $a['mentions'] );

			$out_products[] = [
				'product_id'          => $pid,
				'title'               => (string) $post->post_title,
				'reviews_scanned'     => count( $comments ),
				'extracted_questions' => array_slice( $qs, 0, 15 ),
			];
		}

		return [
			'action'          => 'customer_voice_faq',
			'products_count'  => count( $out_products ),
			'products'        => $out_products,
			'governance_note' => 'Customer-extracted questions require editorial review for accuracy before staging FAQPage schema via manage_schema_graph or compile_optimization_bundle.',
		];
	}

	/**
	 * @return WP_Post[]|WP_Error
	 */
	private function collect_published_products( int $product_id, int $limit ) {
		if ( $product_id > 0 ) {
			$p = get_post( $product_id );
			if ( ! $p instanceof WP_Post || 'product' !== $p->post_type ) {
				return new WP_Error( 'mcp_product_not_found', 'WooCommerce product not found.' );
			}
			return [ $p ];
		}

		if ( ! empty( $GLOBALS['wp_test_posts'] ) && is_array( $GLOBALS['wp_test_posts'] ) ) {
			$out = [];
			foreach ( $GLOBALS['wp_test_posts'] as $p ) {
				if ( $p instanceof WP_Post && 'product' === $p->post_type && 'publish' === $p->post_status ) {
					$out[] = $p;
					if ( count( $out ) >= $limit ) {
						break;
					}
				}
			}
			return $out;
		}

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
		return is_array( $q->posts ) ? $q->posts : [];
	}

	/**
	 * @return string[]
	 */
	private function load_approved_product_comments( int $product_id ): array {
		$texts = [];
		if ( ! empty( $GLOBALS['wp_test_comments'] ) && is_array( $GLOBALS['wp_test_comments'] ) ) {
			foreach ( $GLOBALS['wp_test_comments'] as $c ) {
				$c_pid = is_object( $c ) ? (int) ( $c->comment_post_ID ?? 0 ) : (int) ( $c['comment_post_ID'] ?? 0 );
				$c_app = is_object( $c ) ? (string) ( $c->comment_approved ?? '1' ) : (string) ( $c['comment_approved'] ?? '1' );
				$c_txt = is_object( $c ) ? (string) ( $c->comment_content ?? '' ) : (string) ( $c['comment_content'] ?? '' );
				if ( $c_pid === $product_id && in_array( $c_app, [ '1', 'approve' ], true ) && '' !== trim( $c_txt ) ) {
					$texts[] = $c_txt;
				}
			}
			return $texts;
		}

		if ( function_exists( 'get_comments' ) ) {
			foreach ( (array) get_comments( [ 'post_id' => $product_id, 'status' => 'approve', 'number' => 100 ] ) as $c ) {
				if ( is_object( $c ) && ! empty( $c->comment_content ) ) {
					$texts[] = (string) $c->comment_content;
				}
			}
		}
		return $texts;
	}

	private function looks_like_buyer_question( string $sentence ): bool {
		if ( false !== strpos( $sentence, '?' ) || false !== strpos( $sentence, '؟' ) ) {
			return true;
		}
		return (bool) preg_match( '/^(?:آیا|چطور|چگونه|چند|کدام|تفاوت|فرق)|(?:سازگار|مناسب|گارانتی|ارسال)|\b(?:does|can|how|is it|compatible|warranty|difference)\b/iu', $sentence );
	}

	/**
	 * True WooCommerce Organic Revenue Attribution via native Order Attribution metadata
	 * (_wc_order_attribution_source_type = 'organic', HPOS-first with Classic postmeta fallback).
	 *
	 * @param array<string, mixed> $args {
	 *     @type int $days       Lookback days (7..180, default 30).
	 *     @type int $limit      Max products to return (1..50, default 20).
	 *     @type int $product_id Optional single product ID filter.
	 * }
	 * @return array<string, mixed>
	 */
	public function analyze_organic_revenue_attribution( array $args = [] ): array {
		global $wpdb;

		$days       = max( 7, min( 180, (int) ( $args['days'] ?? 30 ) ) );
		$limit      = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
		$product_id = max( 0, (int) ( $args['product_id'] ?? 0 ) );
		$currency   = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'USD';

		$cutoff_dt    = gmdate( 'Y-m-d 00:00:00', time() - ( $days * 86400 ) );
		$lookup_table = $wpdb->prefix . 'wc_order_product_lookup';
		$hpos_table   = $wpdb->prefix . 'wc_orders';
		$hpos_meta    = $wpdb->prefix . 'wc_orders_meta';

		$has_lookup    = $this->table_exists( $lookup_table );
		$has_hpos      = $this->table_exists( $hpos_table );
		$has_hpos_meta = $this->table_exists( $hpos_meta );

		$raw_rows           = [];
		$attribution_source = 'unavailable';

		if ( $has_lookup && $has_hpos && $has_hpos_meta ) {
			$prod_sql = $product_id > 0 ? $wpdb->prepare( ' AND l.product_id = %d', $product_id ) : '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.id AS order_id, l.product_id, l.product_net_revenue, l.product_qty,
					        COALESCE(utm.meta_value, 'unknown') AS utm_source
					 FROM {$hpos_table} o
					 INNER JOIN {$hpos_meta} m ON m.order_id = o.id
					   AND m.meta_key = '_wc_order_attribution_source_type'
					   AND m.meta_value = 'organic'
					 INNER JOIN {$lookup_table} l ON l.order_id = o.id
					 LEFT JOIN {$hpos_meta} utm ON utm.order_id = o.id
					   AND utm.meta_key = '_wc_order_attribution_utm_source'
					 WHERE o.status IN ('wc-completed','wc-processing')
					   AND l.date_created >= %s {$prod_sql}
					 LIMIT 2000",
					$cutoff_dt
				),
				defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
			);
			if ( is_array( $rows ) && ! empty( $rows ) ) {
				$raw_rows           = $rows;
				$attribution_source = 'hpos_order_attribution';
			}
		}

		if ( empty( $raw_rows ) && $has_lookup ) {
			$prod_sql = $product_id > 0 ? $wpdb->prepare( ' AND l.product_id = %d', $product_id ) : '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID AS order_id, l.product_id, l.product_net_revenue, l.product_qty,
					        COALESCE(utm.meta_value, 'unknown') AS utm_source
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
					   AND m.meta_key = '_wc_order_attribution_source_type'
					   AND m.meta_value = 'organic'
					 INNER JOIN {$lookup_table} l ON l.order_id = p.ID
					 LEFT JOIN {$wpdb->postmeta} utm ON utm.post_id = p.ID
					   AND utm.meta_key = '_wc_order_attribution_utm_source'
					 WHERE p.post_type = 'shop_order'
					   AND p.post_status IN ('wc-completed','wc-processing')
					   AND l.date_created >= %s {$prod_sql}
					 LIMIT 2000",
					$cutoff_dt
				),
				defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
			);
			if ( is_array( $rows ) && ! empty( $rows ) ) {
				$raw_rows           = $rows;
				$attribution_source = 'classic_order_attribution';
			}
		}

		if ( empty( $raw_rows ) ) {
			return [
				'attribution_available' => false,
				'attribution_source'    => 'unavailable',
				'attribution_mode'      => 'unavailable_fallback_to_correlation',
				'window_days'           => $days,
				'currency'              => $currency,
				'guidance'              => 'No WooCommerce Order Attribution metadata (_wc_order_attribution_source_type = organic) found. Enable WooCommerce -> Settings -> Advanced -> Features -> Order Attribution, or use action=revenue_opportunities for GSC/sales correlation.',
				'summary'               => [
					'total_organic_revenue'     => 0.0,
					'organic_orders_count'      => 0,
					'organic_units_sold'        => 0,
					'total_store_revenue'       => 0.0,
					'organic_revenue_share_pct' => 0.0,
				],
				'products'              => [],
				'by_source'             => [],
			];
		}

		$all_sales           = $this->fetch_woocommerce_sales( $days, $product_id, 200 );
		$total_store_revenue = 0.0;
		foreach ( $all_sales['by_product_id'] ?? [] as $sr ) {
			$total_store_revenue += (float) ( $sr['recorded_revenue'] ?? $sr['revenue'] ?? $sr['net_revenue'] ?? 0.0 );
		}

		$start_date = gmdate( 'Y-m-d', time() - ( $days * 86400 ) );
		$end_date   = gmdate( 'Y-m-d', time() - ( 3 * 86400 ) );
		$gsc_data   = $this->fetch_local_gsc_product_metrics( $start_date, $end_date, $product_id );

		$by_product = [];
		$by_source  = [];
		$orders_set = [];
		$total_rev  = 0.0;
		$total_qty  = 0;

		foreach ( $raw_rows as $r ) {
			$oid = (int) ( $r['order_id'] ?? 0 );
			$pid = (int) ( $r['product_id'] ?? 0 );
			$rev = (float) ( $r['product_net_revenue'] ?? 0.0 );
			$qty = (int) ( $r['product_qty'] ?? 0 );
			$src = sanitize_key( (string) ( $r['utm_source'] ?? 'unknown' ) );
			if ( '' === $src ) {
				$src = 'unknown';
			}

			if ( $oid > 0 ) {
				$orders_set[ $oid ] = true;
			}
			$total_rev += $rev;
			$total_qty += $qty;

			if ( ! isset( $by_source[ $src ] ) ) {
				$by_source[ $src ] = [ 'source' => $src, 'revenue' => 0.0, 'units' => 0, 'orders' => [] ];
			}
			$by_source[ $src ]['revenue'] += $rev;
			$by_source[ $src ]['units']   += $qty;
			if ( $oid > 0 ) {
				$by_source[ $src ]['orders'][ $oid ] = true;
			}

			if ( $pid > 0 ) {
				if ( ! isset( $by_product[ $pid ] ) ) {
					$post = get_post( $pid );
					$path = Path_Normalizer::normalize_path( (string) get_permalink( $pid ) );
					$gsc  = $gsc_data['by_product_id'][ $pid ] ?? $gsc_data['by_path'][ $path ] ?? [ 'clicks' => 0, 'impressions' => 0 ];
					$by_product[ $pid ] = [
						'product_id'      => $pid,
						'title'           => $post ? (string) $post->post_title : 'Product #' . $pid,
						'url_path'        => $path,
						'organic_revenue' => 0.0,
						'organic_units'   => 0,
						'gsc_clicks'      => (int) ( $gsc['clicks'] ?? 0 ),
						'gsc_impressions' => (int) ( $gsc['impressions'] ?? 0 ),
					];
				}
				$by_product[ $pid ]['organic_revenue'] += $rev;
				$by_product[ $pid ]['organic_units']   += $qty;
			}
		}

		$products = array_values( $by_product );
		foreach ( $products as &$p ) {
			$p['organic_revenue'] = round( (float) $p['organic_revenue'], 2 );
		}
		unset( $p );
		usort( $products, static fn( array $a, array $b ): int => $b['organic_revenue'] <=> $a['organic_revenue'] );
		$products = array_slice( $products, 0, $limit );

		$sources_out = [];
		foreach ( $by_source as $s ) {
			$sources_out[] = [
				'source'  => $s['source'],
				'revenue' => round( (float) $s['revenue'], 2 ),
				'units'   => $s['units'],
				'orders'  => count( $s['orders'] ),
			];
		}
		usort( $sources_out, static fn( array $a, array $b ): int => $b['revenue'] <=> $a['revenue'] );

		$share_pct = $total_store_revenue > 0.0 ? round( ( $total_rev / $total_store_revenue ) * 100, 2 ) : 0.0;

		return [
			'attribution_available' => true,
			'attribution_source'    => $attribution_source,
			'window_days'           => $days,
			'currency'              => $currency,
			'summary'               => [
				'total_organic_revenue'     => round( $total_rev, 2 ),
				'organic_orders_count'      => count( $orders_set ),
				'organic_units_sold'        => $total_qty,
				'total_store_revenue'       => round( $total_store_revenue, 2 ),
				'organic_revenue_share_pct' => $share_pct,
			],
			'products'              => $products,
			'by_source'             => $sources_out,
		];
	}

	/**
	 * @return int[]
	 */
	private function get_post_term_ids_safe( int $post_id, string $taxonomy ): array {
		if ( ! function_exists( 'wp_get_post_terms' ) ) {
			return [];
		}
		$terms = wp_get_post_terms( $post_id, $taxonomy, [ 'fields' => 'ids' ] );
		if ( ! is_array( $terms ) ) {
			return [];
		}
		return array_values( array_map( 'intval', $terms ) );
	}
}
