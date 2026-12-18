<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Preflight_Analyzer {

	private SEO_Adapter_Interface $adapter;
	private Guard $guard;
	private ?Content_Indexer $indexer;
	private ?GSC_Store $gsc_store;
	private Redirect_Adapter_Interface $redirect_adapter;

	public function __construct(
		SEO_Adapter_Interface $adapter,
		Guard $guard,
		?Content_Indexer $indexer = null,
		?GSC_Store $gsc_store = null,
		?Redirect_Adapter_Interface $redirect_adapter = null
	) {
		$this->adapter          = $adapter;
		$this->guard            = $guard;
		$this->indexer          = $indexer;
		$this->gsc_store        = $gsc_store;
		$this->redirect_adapter = $redirect_adapter ?? Null_Redirect_Adapter::detect_active_redirect_adapter();
	}

	/**
	 * یافتن نوشته/برگه منتشرشده متناظر با یک مسیر URL (سازگار با اسلاگ فارسی و محیط تست).
	 */
	public function resolve_published_post_by_path( string $raw_url ): ?WP_Post {
		$norm_path = Path_Normalizer::normalize_path( $raw_url );
		if ( '' === $norm_path ) {
			return null;
		}

		if ( '/' === $norm_path ) {
			$front_id = (int) get_option( 'page_on_front', 0 );
			if ( $front_id > 0 ) {
				$front_post = get_post( $front_id );
				if ( $front_post instanceof WP_Post && 'publish' === $front_post->post_status && empty( $front_post->post_password ) ) {
					return $front_post;
				}
			}
			return null;
		}

		if ( function_exists( 'url_to_postid' ) ) {
			$full = home_url( $norm_path );
			$pid  = (int) url_to_postid( $full );
			if ( $pid > 0 ) {
				$p = get_post( $pid );
				if ( $p instanceof WP_Post && 'publish' === $p->post_status && empty( $p->post_password ) ) {
					return $p;
				}
			}
		}

		$post = $this->resolve_any_post_by_path( $norm_path );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status && empty( $post->post_password ) ) {
			return $post;
		}

		return null;
	}

	/**
	 * یافتن هر پست (حتی پیش‌نویس/خصوصی/زباله‌دان) متناظر با یک مسیر URL برای گارد لینک داخلی و نشت llms.txt.
	 */
	public function resolve_any_post_by_path( string $raw_url ): ?WP_Post {
		$norm_path = Path_Normalizer::normalize_path( $raw_url );
		if ( '' === $norm_path || '/' === $norm_path ) {
			return null;
		}

		if ( null !== $this->indexer ) {
			foreach ( $this->indexer->get_all_indexed_rows( 500 ) as $row ) {
				if ( Path_Normalizer::normalize_path( (string) ( $row['url_path'] ?? '' ) ) === $norm_path ) {
					$p = get_post( (int) ( $row['post_id'] ?? 0 ) );
					if ( $p instanceof WP_Post ) {
						return $p;
					}
				}
			}
		}

		$q = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'any',
				'posts_per_page' => 200,
				'no_found_rows'  => true,
			]
		);

		foreach ( $q->posts as $p ) {
			if ( ! $p instanceof WP_Post ) {
				continue;
			}
			$p_path = Path_Normalizer::normalize_path( (string) get_permalink( $p ) );
			if ( $p_path === $norm_path ) {
				return $p;
			}
		}

		return null;
	}

	/**
	 * شبیه‌سازی تاثیر سئویی قبل از اعمال تغییر (Pre-Flight SEO Impact Dry-Run).
	 *
	 * @return array<string, mixed>
	 */
	public function analyze_url_impact( int $post_id = 0, string $raw_url = '', string $proposed_change = 'generic' ): array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof WP_Post && '' !== trim( $raw_url ) ) {
			$post = $this->resolve_any_post_by_path( $raw_url );
		}

		$url      = $post instanceof WP_Post ? (string) get_permalink( $post ) : ( '' !== trim( $raw_url ) ? home_url( Path_Normalizer::normalize_path( $raw_url ) ) : '' );
		$url_path = '' !== $url ? Path_Normalizer::normalize_path( $url ) : '/';
		$pid      = $post instanceof WP_Post ? $post->ID : 0;

		$gsc_summary = [
			'available'   => false,
			'clicks'      => 0,
			'impressions' => 0,
			'position'    => 0.0,
			'top_queries' => [],
		];

		if ( null !== $this->gsc_store ) {
			$end_date   = gmdate( 'Y-m-d' );
			$start_date = gmdate( 'Y-m-d', time() - ( 28 * 86400 ) );
			$rows       = $this->gsc_store->query_metrics(
				[
					'dimension_type' => 'page_query',
					'start_date'     => $start_date,
					'end_date'       => $end_date,
					'post_id'        => $pid > 0 ? $pid : null,
					'page_url'       => $pid <= 0 && '' !== $url ? $url : null,
					'limit'          => 10,
				]
			);

			if ( empty( $rows ) && '' !== $url ) {
				$rows = $this->gsc_store->query_metrics(
					[
						'dimension_type' => 'page',
						'start_date'     => $start_date,
						'end_date'       => $end_date,
						'post_id'        => $pid > 0 ? $pid : null,
						'page_url'       => $pid <= 0 ? $url : null,
						'limit'          => 5,
					]
				);
			}

			if ( ! empty( $rows ) ) {
				$gsc_summary['available'] = true;
				$pos_sum                  = 0.0;
				$pos_w                    = 0;
				foreach ( $rows as $r ) {
					$clk = (int) ( $r['clicks'] ?? 0 );
					$imp = (int) ( $r['impressions'] ?? 0 );
					$pos = (float) ( $r['position'] ?? 0.0 );
					$gsc_summary['clicks']      += $clk;
					$gsc_summary['impressions'] += $imp;
					$w                           = max( 1, $imp );
					$pos_sum                    += $pos * $w;
					$pos_w                      += $w;
					if ( ! empty( $r['query_text'] ) && count( $gsc_summary['top_queries'] ) < 5 ) {
						$gsc_summary['top_queries'][] = [
							'query'       => (string) $r['query_text'],
							'clicks'      => $clk,
							'impressions' => $imp,
							'position'    => round( $pos, 1 ),
						];
					}
				}
				$gsc_summary['position'] = $pos_w > 0 ? round( $pos_sum / $pos_w, 2 ) : 0.0;
			}
		}

		$inbound_from = [];
		if ( null !== $this->indexer && '' !== $url_path ) {
			foreach ( $this->indexer->get_all_indexed_rows( 500 ) as $row ) {
				$src_id = (int) ( $row['post_id'] ?? 0 );
				if ( $src_id <= 0 || $src_id === $pid ) {
					continue;
				}
				$out = json_decode( (string) ( $row['outbound_links_json'] ?? '[]' ), true );
				if ( is_array( $out ) ) {
					foreach ( $out as $link_item ) {
						$raw_link = is_array( $link_item ) ? (string) ( $link_item['path'] ?? '' ) : (string) $link_item;
						if ( '' !== $raw_link && Path_Normalizer::normalize_path( $raw_link ) === $url_path ) {
							$inbound_from[] = $src_id;
							break;
						}
					}
				}
			}
		}

		$robots    = $pid > 0 ? $this->adapter->get_robots( $pid ) : [];
		$canonical = $pid > 0 ? trim( $this->adapter->get_field( $pid, 'canonical' ) ) : '';
		$is_live   = $post instanceof WP_Post && 'publish' === $post->post_status && empty( $post->post_password );
		$has_redir = $this->redirect_adapter->supports_redirects() && $this->redirect_adapter->redirect_exists( $url_path );
		$arch_node = ( null !== $this->indexer && $pid > 0 ) ? $this->indexer->get_post_architecture( $pid ) : null;

		$dependent_children = 0;
		if ( null !== $this->indexer && $pid > 0 && null !== $arch_node && (int) $arch_node['outbound_count'] > 0 ) {
			$row = $this->indexer->get_row( $pid );
			$out = is_array( $row ) ? json_decode( (string) ( $row['outbound_links_json'] ?? '[]' ), true ) : [];
			if ( is_array( $out ) ) {
				foreach ( $out as $lnk ) {
					$lpath = is_array( $lnk ) ? (string) ( $lnk['path'] ?? '' ) : (string) $lnk;
					if ( '' === $lpath ) {
						continue;
					}
					$child = $this->resolve_published_post_by_path( $lpath );
					if ( $child instanceof WP_Post && $child->ID !== $pid ) {
						$c_arch = $this->indexer->get_post_architecture( $child->ID );
						if ( is_array( $c_arch ) && (int) ( $c_arch['inbound_count'] ?? 0 ) <= 1 ) {
							$dependent_children++;
						}
					}
				}
			}
		}

		$warnings = [];
		$risk     = 'low';

		if ( $is_live && in_array( $proposed_change, [ 'redirect', 'noindex', 'delete' ], true ) ) {
			$risk       = 'high';
			$warnings[] = sprintf( 'URL "%s" is currently live and published (200 OK).', $url_path );
		}
		if ( is_array( $arch_node ) && 0 === (int) $arch_node['click_depth'] && in_array( $proposed_change, [ 'redirect', 'noindex', 'delete' ], true ) ) {
			$risk       = 'critical';
			$warnings[] = 'Target is the site root/homepage (click_depth=0). This change will break site-wide crawl discovery.';
		} elseif ( $dependent_children > 0 && in_array( $proposed_change, [ 'redirect', 'noindex', 'delete' ], true ) ) {
			if ( 'low' === $risk || 'medium' === $risk ) {
				$risk = 'high';
			}
			$warnings[] = sprintf( 'Architecture hub warning: %d downstream page(s) rely solely on this page for inbound discovery and risk becoming orphaned.', $dependent_children );
		}
		if ( $gsc_summary['clicks'] > 0 || $gsc_summary['impressions'] >= 100 ) {
			$risk       = $gsc_summary['clicks'] >= 20 ? 'critical' : 'high';
			$warnings[] = sprintf(
				'Active organic search visibility (28d): %d clicks, %d impressions (avg pos %.1f).',
				$gsc_summary['clicks'],
				$gsc_summary['impressions'],
				$gsc_summary['position']
			);
		}
		if ( count( $inbound_from ) > 0 ) {
			if ( 'low' === $risk ) {
				$risk = 'medium';
			}
			$warnings[] = sprintf( '%d internal post(s) currently link to "%s".', count( $inbound_from ), $url_path );
		}
		if ( '' !== $canonical && '' !== $url && Path_Normalizer::normalize_url( $canonical ) !== Path_Normalizer::normalize_url( $url ) ) {
			$warnings[] = sprintf( 'Custom canonical points elsewhere: %s', $canonical );
		}
		if ( $has_redir ) {
			$warnings[] = sprintf( 'An active redirect rule already exists for "%s".', $url_path );
		}

		$blast_radius = $this->compute_blast_radius_details( $pid, $url_path, $post, $inbound_from, $gsc_summary, $dependent_children );

		$out_payload = [
			'post_id'             => $pid,
			'url'                 => $url,
			'url_path'            => $url_path,
			'is_live_published'   => $is_live,
			'proposed_change'     => sanitize_key( $proposed_change ),
			'impact_risk'         => $risk,
			'gsc_28d'             => $gsc_summary,
			'inbound_links_count' => count( $inbound_from ),
			'inbound_post_ids'    => array_slice( $inbound_from, 0, 15 ),
			'current_robots'      => $robots,
			'current_canonical'   => $canonical,
			'has_active_redirect' => $has_redir,
			'blast_radius'        => $blast_radius,
			'warnings'            => $warnings,
		];
		if ( is_array( $arch_node ) ) {
			$out_payload['architecture'] = [
				'click_depth'          => (int) $arch_node['click_depth'],
				'canonical_state'      => (string) $arch_node['canonical_state'],
				'redirect_hops'        => (int) $arch_node['redirect_hops'],
				'in_sitemap'           => (bool) $arch_node['in_sitemap'],
				'outbound_links_count' => (int) $arch_node['outbound_count'],
				'dependent_children'   => $dependent_children,
			];
		}

		return $out_payload;
	}

	/**
	 * Explicit Blast-Radius entry point for pre-edit / pre-delete safety checks.
	 *
	 * @return array<string, mixed>
	 */
	public function analyze_blast_radius( int $post_id = 0, string $raw_url = '', string $proposed_change = 'generic' ): array {
		return $this->analyze_url_impact( $post_id, $raw_url, $proposed_change );
	}

	/**
	 * @param int[]                $inbound_from
	 * @param array<string, mixed> $gsc_summary
	 * @return array<string, mixed>
	 */
	private function compute_blast_radius_details(
		int $pid,
		string $url_path,
		?WP_Post $post,
		array $inbound_from,
		array $gsc_summary,
		int $dependent_children
	): array {
		$menu_refs = [];
		if ( $pid > 0 && ! empty( $GLOBALS['wp_test_posts'] ) && is_array( $GLOBALS['wp_test_posts'] ) ) {
			foreach ( $GLOBALS['wp_test_posts'] as $tp ) {
				if ( $tp instanceof WP_Post && 'nav_menu_item' === $tp->post_type ) {
					$obj_id = (int) get_post_meta( (int) $tp->ID, '_menu_item_object_id', true );
					$m_url  = (string) get_post_meta( (int) $tp->ID, '_menu_item_url', true );
					if ( $obj_id === $pid || ( '' !== $m_url && Path_Normalizer::normalize_path( $m_url ) === $url_path ) ) {
						$menu_refs[] = [
							'menu_item_id' => (int) $tp->ID,
							'label'        => (string) $tp->post_title,
						];
					}
				}
			}
		} elseif ( $pid > 0 && function_exists( 'wp_get_nav_menus' ) && function_exists( 'wp_get_nav_menu_items' ) ) {
			foreach ( (array) wp_get_nav_menus() as $menu ) {
				if ( is_object( $menu ) && isset( $menu->term_id ) ) {
					foreach ( (array) wp_get_nav_menu_items( (int) $menu->term_id ) as $mi ) {
						if ( is_object( $mi ) && (int) ( $mi->object_id ?? 0 ) === $pid ) {
							$menu_refs[] = [
								'menu_item_id' => (int) ( $mi->ID ?? 0 ),
								'label'        => (string) ( $mi->title ?? '' ),
							];
						}
					}
				}
			}
		}

		$tax_count = 0;
		if ( $pid > 0 && $post instanceof WP_Post && function_exists( 'get_object_taxonomies' ) && function_exists( 'wp_get_object_terms' ) ) {
			$taxes = (array) get_object_taxonomies( $post->post_type, 'names' );
			if ( ! empty( $taxes ) ) {
				$terms = wp_get_object_terms( $pid, $taxes, [ 'fields' => 'ids' ] );
				if ( is_array( $terms ) ) {
					$tax_count = count( $terms );
				}
			}
		}

		$is_product   = $post instanceof WP_Post && 'product' === $post->post_type;
		$stock_status = $is_product && $pid > 0 ? (string) get_post_meta( $pid, '_stock_status', true ) : '';

		$score = min( 30, count( $inbound_from ) * 5 )
			+ min( 25, count( $menu_refs ) * 15 )
			+ min( 25, (int) floor( ( (int) ( $gsc_summary['clicks'] ?? 0 ) ) / 2 ) + ( (int) ( $gsc_summary['impressions'] ?? 0 ) >= 100 ? 10 : 0 ) )
			+ min( 15, $dependent_children * 8 )
			+ ( $is_product && 'instock' === $stock_status ? 10 : 0 );
		$score = (int) max( 0, min( 100, $score ) );
		$band  = $score >= 70 ? 'critical' : ( $score >= 40 ? 'high' : ( $score >= 15 ? 'medium' : 'low' ) );

		return [
			'blast_radius_score'  => $score,
			'blast_radius_band'   => $band,
			'inbound_links_count' => count( $inbound_from ),
			'menu_references'     => array_slice( $menu_refs, 0, 10 ),
			'taxonomy_term_count' => $tax_count,
			'dependent_children'  => $dependent_children,
			'gsc_28d_clicks'      => (int) ( $gsc_summary['clicks'] ?? 0 ),
			'gsc_28d_impressions' => (int) ( $gsc_summary['impressions'] ?? 0 ),
			'woo_is_product'      => $is_product,
			'woo_stock_status'    => $stock_status,
		];
	}

	/**
	 * بررسی هم‌نوع‌خواری (Cannibalization) پیش از انتشار محتوای جدید.
	 *
	 * @param string[] $headings
	 * @return array<string, mixed>
	 */
	public function check_cannibalization_before_publish(
		string $title,
		string $focus_keyword = '',
		array $headings = [],
		int $exclude_post_id = 0,
		int $limit = 5
	): array {
		$draft_tokens = $this->tokenize_text( $title . ' ' . $focus_keyword . ' ' . implode( ' ', $headings ) );
		$norm_focus   = trim( Path_Normalizer::normalize_persian_and_latin( $focus_keyword ) );
		$candidates   = $this->load_cannibalization_candidates();

		$gsc_by_post = [];
		if ( null !== $this->gsc_store ) {
			$rows = $this->gsc_store->query_metrics(
				[
					'dimension_type' => 'page',
					'start_date'     => gmdate( 'Y-m-d', time() - ( 28 * 86400 ) ),
					'end_date'       => gmdate( 'Y-m-d' ),
					'limit'          => 200,
				]
			);
			foreach ( $rows as $r ) {
				$gpid = (int) ( $r['post_id'] ?? 0 );
				if ( $gpid > 0 ) {
					$gsc_by_post[ $gpid ] = [
						'clicks'      => (int) ( $r['clicks'] ?? 0 ),
						'impressions' => (int) ( $r['impressions'] ?? 0 ),
					];
				}
			}
		}

		$matches = [];
		foreach ( $candidates as $cand ) {
			$pid = (int) ( $cand['post_id'] ?? 0 );
			if ( $pid <= 0 || $pid === $exclude_post_id || ! empty( $cand['is_noindex'] ) ) {
				continue;
			}

			$cand_tokens = $cand['tokens'];
			$shared      = array_values( array_intersect( $draft_tokens, $cand_tokens ) );
			if ( empty( $shared ) ) {
				continue;
			}

			$union_cnt  = count( array_unique( array_merge( $draft_tokens, $cand_tokens ) ) );
			$jaccard    = $union_cnt > 0 ? ( count( $shared ) / $union_cnt ) : 0.0;
			$cand_focus = trim( Path_Normalizer::normalize_persian_and_latin( (string) ( $cand['focus_keyword'] ?? '' ) ) );
			$cand_title = trim( Path_Normalizer::normalize_persian_and_latin( (string) ( $cand['title'] ?? '' ) ) );

			$exact_focus_match = ( '' !== $norm_focus && $norm_focus === $cand_focus );
			$focus_in_title    = ( '' !== $norm_focus && '' !== $cand_title && false !== strpos( $cand_title, $norm_focus ) );
			$score             = $jaccard + ( $exact_focus_match ? 0.45 : 0.0 ) + ( $focus_in_title ? 0.20 : 0.0 );
			$score             = min( 1.0, round( $score, 3 ) );

			if ( $score < 0.20 && ! $exact_focus_match ) {
				continue;
			}

			$matches[] = [
				'post_id'           => $pid,
				'title'             => (string) ( $cand['title'] ?? '' ),
				'url_path'          => (string) ( $cand['url_path'] ?? '' ),
				'focus_keyword'     => (string) ( $cand['focus_keyword'] ?? '' ),
				'overlap_score'     => $score,
				'exact_focus_match' => $exact_focus_match,
				'shared_tokens'     => array_slice( $shared, 0, 8 ),
				'gsc_28d'           => $gsc_by_post[ $pid ] ?? [ 'clicks' => 0, 'impressions' => 0 ],
			];
		}

		usort(
			$matches,
			static fn( array $a, array $b ): int => $b['overlap_score'] <=> $a['overlap_score']
		);
		$top_matches = array_slice( $matches, 0, max( 1, min( 20, $limit ) ) );

		$top_score = ! empty( $top_matches ) ? (float) $top_matches[0]['overlap_score'] : 0.0;
		$has_exact = ! empty( $top_matches ) && ! empty( $top_matches[0]['exact_focus_match'] );
		$verdict   = 'safe_to_publish';
		if ( $top_score >= 0.60 || $has_exact ) {
			$verdict = 'update_existing_recommended';
		} elseif ( $top_score >= 0.30 ) {
			$verdict = 'overlap_warning';
		}

		return [
			'verdict'            => $verdict,
			'top_overlap_score'  => $top_score,
			'competing_count'    => count( $matches ),
			'competing_posts'    => $top_matches,
			'draft_token_count'  => count( $draft_tokens ),
		];
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function load_cannibalization_candidates(): array {
		$rows = null !== $this->indexer ? $this->indexer->get_all_indexed_rows( 500 ) : [];
		if ( ! empty( $rows ) ) {
			$out = [];
			foreach ( $rows as $row ) {
				$decoded = json_decode( (string) ( $row['tokens_json'] ?? '[]' ), true );
				$tokens  = [];
				if ( is_array( $decoded ) && ! empty( $decoded ) ) {
					$first_key = array_key_first( $decoded );
					$tokens    = is_string( $first_key )
						? array_keys( $decoded )
						: array_values( array_filter( array_map( 'strval', $decoded ) ) );
				}
				if ( empty( $tokens ) ) {
					$tokens = $this->tokenize_text( (string) ( $row['title'] ?? '' ) . ' ' . (string) ( $row['headings_text'] ?? '' ) );
				}
				$out[] = [
					'post_id'       => (int) ( $row['post_id'] ?? 0 ),
					'title'         => (string) ( $row['title'] ?? '' ),
					'url_path'      => (string) ( $row['url_path'] ?? '' ),
					'focus_keyword' => (string) ( $row['focus_keyword'] ?? '' ),
					'is_noindex'    => ! empty( $row['is_noindex'] ),
					'tokens'        => array_values( array_unique( array_map( 'strval', $tokens ) ) ),
				];
			}
			return $out;
		}

		$q = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'has_password'   => false,
				'no_found_rows'  => true,
			]
		);

		$out = [];
		foreach ( $q->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$fk     = trim( $this->adapter->get_field( $post->ID, 'focus_keyword' ) );
			$robots = $this->adapter->get_robots( $post->ID );
			$out[]  = [
				'post_id'       => $post->ID,
				'title'         => (string) $post->post_title,
				'url_path'      => Path_Normalizer::normalize_path( (string) get_permalink( $post ) ),
				'focus_keyword' => $fk,
				'is_noindex'    => in_array( 'noindex', $robots, true ),
				'tokens'        => $this->tokenize_text( $post->post_title . ' ' . $fk . ' ' . wp_strip_all_tags( $post->post_content ) ),
			];
		}

		return $out;
	}

	/**
	 * @return string[]
	 */
	private function tokenize_text( string $text ): array {
		$norm = Path_Normalizer::normalize_persian_and_latin( $text );
		$norm = (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $norm );
		$parts = preg_split( '/\s+/u', trim( $norm ) ) ?: [];
		$stop  = [ 'the', 'and', 'for', 'with', 'that', 'this', 'from', 'در', 'به', 'از', 'با', 'برای', 'که', 'این', 'است', 'را', 'یک', 'و', 'یا' ];
		$out   = [];
		foreach ( $parts as $w ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $w, 'UTF-8' ) : strlen( $w );
			if ( $len >= 2 && ! in_array( $w, $stop, true ) ) {
				$out[ $w ] = true;
			}
		}
		return array_keys( $out );
	}
}
