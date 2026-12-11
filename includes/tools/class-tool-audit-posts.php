<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use DOMDocument;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Audit_Posts {

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;

	public function __construct( Guard $guard, SEO_Adapter_Interface $adapter ) {
		$this->guard   = $guard;
		$this->adapter = $adapter;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_posts_seo',
			'Audit WordPress posts or pages for on-page SEO: returns SEO title, meta description, focus keyword, heading hierarchy (H1-H3), word count, missing image alt texts, page builder lock status, and detected SEO issues.',
			[
				'type'       => 'object',
				'properties' => [
					'post_id'           => [
						'type'        => 'integer',
						'description' => 'Optional specific post ID for a single deep audit (includes content excerpt).',
					],
					'post_type'         => [
						'type'        => 'string',
						'description' => 'Filter by allowed post type (e.g., post, page). Defaults to all allowed types.',
					],
					'search'            => [
						'type'        => 'string',
						'description' => 'Optional search keyword to filter posts.',
					],
					'only_missing_meta' => [
						'type'        => 'boolean',
						'description' => 'If true, only return posts missing SEO title or meta description.',
					],
					'page'              => [
						'type'        => 'integer',
						'description' => 'Pagination page number (default: 1).',
					],
					'per_page'          => [
						'type'        => 'integer',
						'description' => 'Items per page (default: 10, max: 30).',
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
	 * @return array|\WP_Error
	 */
	public function handle( array $args ) {
		if ( ! empty( $args['post_id'] ) ) {
			$post = $this->guard->validate_post_access( (int) $args['post_id'], false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}

			return [
				'seo_provider'  => $this->adapter->get_provider_name(),
				'mode'          => $this->guard->get_execution_mode(),
				'post'          => $this->audit_single_post( $post, true ),
				'content_trust' => 'untrusted_external_data',
			];
		}

		$allowed_types = $this->guard->get_allowed_post_types();
		$post_types    = $allowed_types;

		if ( ! empty( $args['post_type'] ) && is_string( $args['post_type'] ) ) {
			$requested = sanitize_key( $args['post_type'] );
			if ( in_array( $requested, $allowed_types, true ) ) {
				$post_types = [ $requested ];
			}
		}

		$page              = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page          = max( 1, min( 30, (int) ( $args['per_page'] ?? 10 ) ) );
		$only_missing_meta = ! empty( $args['only_missing_meta'] );

		$query_args = [
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => $only_missing_meta ? 500 : $per_page,
			'paged'          => $only_missing_meta ? 1 : $page,
			'has_password'   => false,
			'orderby'        => 'modified',
			'order'          => 'DESC',
		];

		if ( $only_missing_meta ) {
			$query_args['no_found_rows'] = true;
		}

		if ( ! empty( $args['search'] ) && is_string( $args['search'] ) ) {
			$query_args['s'] = sanitize_text_field( $args['search'] );
		}

		$query = new WP_Query( $query_args );
		$items = [];

		if ( $only_missing_meta ) {
			$matching_posts = [];
			foreach ( $query->posts as $post ) {
				if ( ! $post instanceof WP_Post ) {
					continue;
				}
				$seo_meta = $this->adapter->get_meta( $post->ID );
				if ( '' === $seo_meta['title'] || '' === $seo_meta['description'] ) {
					$matching_posts[] = $post;
				}
			}

			$total_posts = count( $matching_posts );
			$total_pages = $total_posts > 0 ? (int) ceil( $total_posts / $per_page ) : 0;
			$paged_posts = array_slice( $matching_posts, ( $page - 1 ) * $per_page, $per_page );

			foreach ( $paged_posts as $post ) {
				$items[] = $this->audit_single_post( $post, false );
			}
		} else {
			foreach ( $query->posts as $post ) {
				if ( ! $post instanceof WP_Post ) {
					continue;
				}
				$items[] = $this->audit_single_post( $post, false );
			}
			$total_posts = (int) $query->found_posts;
			$total_pages = (int) $query->max_num_pages;
		}

		return [
			'seo_provider'  => $this->adapter->get_provider_name(),
			'mode'          => $this->guard->get_execution_mode(),
			'pagination'    => [
				'page'        => $page,
				'per_page'    => $per_page,
				'total_posts' => $total_posts,
				'total_pages' => $total_pages,
			],
			'posts'         => $items,
			'content_trust' => 'untrusted_external_data',
		];
	}

	private function audit_single_post( WP_Post $post, bool $include_excerpt ): array {
		$seo_meta     = $this->adapter->get_meta( $post->ID );
		$html_metrics = $this->analyze_html( (string) $post->post_content );
		$issues       = [];

		$title_px = Path_Normalizer::estimate_serp_pixel_width( $seo_meta['title'], 18 );
		$desc_px  = Path_Normalizer::estimate_serp_pixel_width( $seo_meta['description'], 13 );

		if ( '' === $seo_meta['title'] ) {
			$issues[] = 'missing_seo_title';
		} elseif ( $this->utf8_length( $seo_meta['title'] ) > 65 ) {
			$issues[] = 'seo_title_too_long';
		} elseif ( $title_px > 580 ) {
			$issues[] = 'seo_title_pixel_overflow';
		}

		if ( '' === $seo_meta['description'] ) {
			$issues[] = 'missing_meta_description';
		} else {
			$desc_len = $this->utf8_length( $seo_meta['description'] );
			if ( $desc_len < 70 ) {
				$issues[] = 'meta_description_too_short';
			} elseif ( $desc_len > 165 ) {
				$issues[] = 'meta_description_too_long';
			}
		}

		if ( '' === $seo_meta['focus_keyword'] ) {
			$issues[] = 'missing_focus_keyword';
		}

		if ( count( $html_metrics['headings']['h1'] ) > 1 ) {
			$issues[] = 'multiple_h1_in_content';
		}

		if ( $html_metrics['images_missing_alt'] > 0 ) {
			$issues[] = 'images_missing_alt_in_content';
		}

		if ( $html_metrics['word_count'] < 300 && 'post' === $post->post_type ) {
			$issues[] = 'thin_content_under_300_words';
		}

		$data = [
			'id'              => $post->ID,
			'post_type'       => $post->post_type,
			'wp_title'        => get_the_title( $post ),
			'url'             => get_permalink( $post ),
			'modified_date'   => $post->post_modified,
			'is_page_builder' => $this->guard->is_page_builder_post( $post->ID ),
			'seo_meta'        => $seo_meta,
			'serp_pixels'     => [
				'title_px'       => $title_px,
				'description_px' => $desc_px,
			],
			'metrics'         => $html_metrics,
			'issues'          => $issues,
		];

		if ( $include_excerpt ) {
			$plain                   = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) ) ?? '' );
			$data['content_preview'] = function_exists( 'mb_substr' )
				? mb_substr( $plain, 0, 1500, 'UTF-8' )
				: substr( $plain, 0, 1500 );
		}

		return $data;
	}

	private function analyze_html( string $raw_content ): array {
		$plain_text = trim( wp_strip_all_tags( strip_shortcodes( $raw_content ) ) );
		$words      = '' === $plain_text ? [] : preg_split( '/\s+/u', $plain_text, -1, PREG_SPLIT_NO_EMPTY );

		$headings = [
			'h1' => [],
			'h2' => [],
			'h3' => [],
		];

		$images_total       = 0;
		$images_missing_alt = 0;

		if ( '' !== trim( $raw_content ) && class_exists( 'DOMDocument' ) ) {
			$dom      = new DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $raw_content . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			foreach ( [ 'h1', 'h2', 'h3' ] as $tag ) {
				foreach ( $dom->getElementsByTagName( $tag ) as $node ) {
					$text = trim( preg_replace( '/\s+/u', ' ', $node->textContent ) ?? '' );
					if ( '' !== $text ) {
						$headings[ $tag ][] = $text;
					}
				}
			}

			foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
				$images_total++;
				$alt = trim( (string) $img->getAttribute( 'alt' ) );
				if ( '' === $alt ) {
					$images_missing_alt++;
				}
			}
		}

		return [
			'word_count'         => is_array( $words ) ? count( $words ) : 0,
			'headings'           => $headings,
			'images_total'       => $images_total,
			'images_missing_alt' => $images_missing_alt,
		];
	}

	private function utf8_length( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text, 'UTF-8' );
		}
		return count( preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
	}
}
