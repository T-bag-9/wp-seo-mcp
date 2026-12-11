<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Helpers\Path_Normalizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Internal_Link_Engine {

	public const MAX_NEW_LINKS_PER_POST  = 3;
	public const DEFAULT_TIME_BUDGET_SEC = 8.0;

	private const FORBIDDEN_WRAP_TAGS = [
		'a',
		'h1',
		'h2',
		'h3',
		'h4',
		'h5',
		'h6',
		'button',
		'script',
		'style',
		'code',
		'pre',
		'textarea',
		'noscript',
		'svg',
	];

	private const GENERIC_ANCHORS = [
		// Persian generic anchors
		'اینجا',
		'کلیک کنید',
		'اینجا کلیک کنید',
		'بیشتر بخوانید',
		'ادامه مطلب',
		'مشاهده بیشتر',
		'لینک',
		'این لینک',
		'این صفحه',
		'بیشتر',
		'مشاهده',
		// English generic anchors
		'click here',
		'here',
		'read more',
		'learn more',
		'more',
		'link',
		'this page',
		'website',
		'view more',
	];

	private Content_Indexer $indexer;

	public function __construct( Content_Indexer $indexer ) {
		$this->indexer = $indexer;
	}

	/**
	 * پیشنهاد لینک‌های داخلی هوشمند با امتیازدهی ترکیبی BM25 + تاکسونومی + نیاز ورودی + کشف انکر واقعی در متن.
	 *
	 * @return array|WP_Error
	 */
	public function suggest_opportunities(
		int $post_id = 0,
		string $direction = 'inbound',
		int $limit = 10,
		float $min_score = 0.15,
		float $time_budget_sec = self::DEFAULT_TIME_BUDGET_SEC
	) {
		$started_at      = microtime( true );
		$time_budget_sec = max( 0.0, min( 30.0, $time_budget_sec ) );
		$budget_exceeded = false;
		$limit           = max( 1, min( 30, $limit ) );
		$direction       = 'outbound' === strtolower( $direction ) ? 'outbound' : 'inbound';
		$rows            = $this->indexer->get_all_indexed_rows( 500 );

		if ( empty( $rows ) ) {
			return new WP_Error(
				'mcp_index_empty',
				'Content index is empty. Run analyze_internal_links with action="index_batch" first.'
			);
		}

		$by_id         = [];
		$by_path       = [];
		$parsed_tokens = [];
		$parsed_links  = [];
		$inbound_count = [];
		$df            = [];
		$doc_lengths   = [];

		foreach ( $rows as $row ) {
			$pid  = (int) ( $row['post_id'] ?? 0 );
			$path = (string) ( $row['url_path'] ?? '' );
			if ( $pid <= 0 ) {
				continue;
			}

			$by_id[ $pid ]         = $row;
			$inbound_count[ $pid ] = 0;
			if ( '' !== $path ) {
				$by_path[ $path ] = $pid;
			}

			$toks = json_decode( (string) ( $row['tokens_json'] ?? '{}' ), true );
			$toks = is_array( $toks ) ? $toks : [];
			$parsed_tokens[ $pid ] = $toks;

			$dl = 0;
			foreach ( $toks as $term => $freq ) {
				$f = (int) $freq;
				if ( $f > 0 ) {
					$dl         += $f;
					$df[ $term ] = ( $df[ $term ] ?? 0 ) + 1;
				}
			}
			$doc_lengths[ $pid ] = max( 1, $dl );

			$links = json_decode( (string) ( $row['outbound_links_json'] ?? '[]' ), true );
			$parsed_links[ $pid ] = is_array( $links ) ? $links : [];
		}

		foreach ( $parsed_links as $src_pid => $links ) {
			foreach ( $links as $lnk ) {
				$t_path = (string) ( $lnk['path'] ?? '' );
				if ( '' !== $t_path && isset( $by_path[ $t_path ] ) && $by_path[ $t_path ] !== $src_pid ) {
					$inbound_count[ $by_path[ $t_path ] ]++;
				}
			}
		}

		$doc_count  = max( 1, count( $by_id ) );
		$avg_dl     = max( 1.0, array_sum( $doc_lengths ) / $doc_count );
		$term_cache = [];

		if ( 'outbound' === $direction ) {
			if ( $post_id <= 0 || ! isset( $by_id[ $post_id ] ) ) {
				return new WP_Error( 'mcp_post_not_indexed', 'Source post_id must be present in the content index for outbound suggestions.' );
			}
			$source_ids = [ $post_id ];
			$target_ids = array_values(
				array_filter(
					array_keys( $by_id ),
					static fn( int $id ): bool => $id !== $post_id && 0 === (int) ( $by_id[ $id ]['is_noindex'] ?? 0 )
				)
			);
		} else {
			if ( $post_id > 0 ) {
				if ( ! isset( $by_id[ $post_id ] ) ) {
					return new WP_Error( 'mcp_post_not_indexed', 'Target post_id must be present in the content index.' );
				}
				if ( 1 === (int) ( $by_id[ $post_id ]['is_noindex'] ?? 0 ) ) {
					return new WP_Error( 'mcp_target_is_noindex', 'Target post is marked noindex and should not receive new internal links.' );
				}
				$target_ids = [ $post_id ];
			} else {
				// Prioritize orphan / under-linked indexable pages as targets.
				$candidates = array_filter(
					array_keys( $by_id ),
					static fn( int $id ): bool => 0 === (int) ( $by_id[ $id ]['is_noindex'] ?? 0 )
				);
				usort(
					$candidates,
					static function ( int $a, int $b ) use ( $inbound_count ): int {
						return ( $inbound_count[ $a ] ?? 0 ) <=> ( $inbound_count[ $b ] ?? 0 );
					}
				);
				$target_ids = array_slice( $candidates, 0, 10 );
			}
			$source_ids = array_keys( $by_id );
		}

		$suggestions     = [];
		$container_cache = [];

		foreach ( $target_ids as $t_id ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exceeded = true;
				break;
			}
			$target_row     = $by_id[ $t_id ];
			$target_path    = (string) ( $target_row['url_path'] ?? '' );
			$target_url     = (string) get_permalink( $t_id );
			$query_weights  = $this->build_target_query_weights( $target_row, $parsed_tokens[ $t_id ] ?? [] );
			$anchor_phrases = $this->extract_target_anchor_phrases( $target_row );

			if ( empty( $query_weights ) ) {
				continue;
			}

			foreach ( $source_ids as $s_id ) {
				if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$budget_exceeded = true;
					break 2;
				}
				if ( $s_id === $t_id ) {
					continue;
				}

				$source_row = $by_id[ $s_id ];
				if ( $this->already_links_to_path( $parsed_links[ $s_id ] ?? [], $target_path ) ) {
					continue;
				}

				$bm25_raw = $this->compute_bm25(
					$query_weights,
					$parsed_tokens[ $s_id ] ?? [],
					$doc_lengths[ $s_id ] ?? 1,
					$avg_dl,
					$doc_count,
					$df
				);
				$bm25_norm = 1.0 - exp( -$bm25_raw / 5.0 );

				$shared_terms = $this->count_shared_taxonomy_terms( $s_id, $t_id, $term_cache );
				$tax_bonus    = $shared_terms > 0 ? min( 0.15, 0.08 * $shared_terms ) : 0.0;

				$t_inbound     = (int) ( $inbound_count[ $t_id ] ?? 0 );
				$deficit_bonus = 0 === $t_inbound ? 0.10 : ( 1 === $t_inbound ? 0.05 : 0.0 );

				$pre_score = $bm25_norm + $tax_bonus + $deficit_bonus;
				if ( $pre_score < max( 0.05, $min_score - 0.20 ) ) {
					continue;
				}

				if ( ! array_key_exists( $s_id, $container_cache ) ) {
					$container_cache[ $s_id ] = $this->find_editable_containers(
						$s_id,
						(string) ( $source_row['editor_type'] ?? 'classic' )
					);
				}

				$anchor_match = $this->find_best_anchor_in_containers(
					$container_cache[ $s_id ],
					$anchor_phrases,
					$target_path
				);

				$anchor_bonus = null !== $anchor_match ? 0.20 : 0.0;
				$final_score  = round( min( 1.0, $pre_score + $anchor_bonus ), 3 );

				if ( $final_score < $min_score ) {
					continue;
				}

				$reasons = [];
				if ( $bm25_norm >= 0.15 ) {
					$reasons[] = sprintf( 'topical_bm25_match (%.2f)', $bm25_norm );
				}
				if ( $shared_terms > 0 ) {
					$reasons[] = sprintf( 'shared_taxonomy_terms (%d)', $shared_terms );
				}
				if ( 0 === $t_inbound ) {
					$reasons[] = 'orphan_target_priority';
				}
				if ( null !== $anchor_match ) {
					$reasons[] = 'exact_contextual_anchor_found';
				}

				$suggestions[] = [
					'source_post_id'     => $s_id,
					'source_title'       => (string) ( $source_row['title'] ?? '' ),
					'source_editor'      => (string) ( $source_row['editor_type'] ?? 'classic' ),
					'target_post_id'     => $t_id,
					'target_title'       => (string) ( $target_row['title'] ?? '' ),
					'target_url'         => $target_url,
					'target_inbound_cnt' => $t_inbound,
					'relevance_score'    => $final_score,
					'reasons'            => $reasons,
					'placement_ready'    => null !== $anchor_match,
					'anchor_suggestion'  => $anchor_match,
				];
			}
		}

		usort(
			$suggestions,
			static function ( array $a, array $b ): int {
				if ( $a['placement_ready'] !== $b['placement_ready'] ) {
					return $a['placement_ready'] ? -1 : 1;
				}
				return $b['relevance_score'] <=> $a['relevance_score'];
			}
		);

		$suggestions = array_slice( $suggestions, 0, $limit );
		$elapsed_ms  = (int) round( ( microtime( true ) - $started_at ) * 1000 );

		return [
			'direction'       => $direction,
			'post_id'         => $post_id > 0 ? $post_id : null,
			'indexed_pool'    => $doc_count,
			'count'           => count( $suggestions ),
			'suggestions'     => $suggestions,
			'partial'         => $budget_exceeded,
			'budget_exceeded' => $budget_exceeded,
			'time_budget_sec' => $time_budget_sec,
			'elapsed_ms'      => $elapsed_ms,
			'content_trust'   => 'untrusted_external_data',
		];
	}

	/**
	 * ممیزی سلامت انکرتکست‌ها (شناسایی انکرهای عمومی و انکرهای تکراری بیش‌ازحد بهینه‌شده).
	 */
	public function audit_anchors( int $limit = 30 ): array {
		$limit = max( 1, min( 100, $limit ) );
		$rows  = $this->indexer->get_all_indexed_rows( 500 );

		$generic_set = [];
		foreach ( self::GENERIC_ANCHORS as $g ) {
			$generic_set[ Content_Indexer::normalize_persian_and_latin( $g ) ] = true;
		}

		$generic_hits       = [];
		$target_anchor_dist = [];
		$total_links        = 0;

		foreach ( $rows as $row ) {
			$src_id = (int) ( $row['post_id'] ?? 0 );
			$links  = json_decode( (string) ( $row['outbound_links_json'] ?? '[]' ), true );
			if ( ! is_array( $links ) ) {
				continue;
			}

			foreach ( $links as $lnk ) {
				$t_path = (string) ( $lnk['path'] ?? '' );
				$anchor = trim( (string) ( $lnk['anchor'] ?? '' ) );
				if ( '' === $t_path ) {
					continue;
				}
				$total_links++;

				$norm_anchor = Content_Indexer::normalize_persian_and_latin(
					trim( preg_replace( '/\s+/u', ' ', $anchor ) ?? $anchor )
				);

				if ( '' === $norm_anchor || isset( $generic_set[ $norm_anchor ] ) ) {
					$generic_hits[] = [
						'source_post_id' => $src_id,
						'target_path'    => $t_path,
						'anchor'         => '' !== $anchor ? $anchor : '(empty)',
					];
					continue;
				}

				if ( ! isset( $target_anchor_dist[ $t_path ] ) ) {
					$target_anchor_dist[ $t_path ] = [
						'total'   => 0,
						'anchors' => [],
					];
				}
				$target_anchor_dist[ $t_path ]['total']++;
				$target_anchor_dist[ $t_path ]['anchors'][ $norm_anchor ] = ( $target_anchor_dist[ $t_path ]['anchors'][ $norm_anchor ] ?? 0 ) + 1;
			}
		}

		$repetitive = [];
		foreach ( $target_anchor_dist as $t_path => $info ) {
			$total = (int) $info['total'];
			if ( $total < 4 ) {
				continue;
			}
			arsort( $info['anchors'] );
			$top_anchor = (string) array_key_first( $info['anchors'] );
			$top_count  = (int) ( $info['anchors'][ $top_anchor ] ?? 0 );
			$ratio      = round( ( $top_count / $total ) * 100, 1 );

			if ( $top_count >= 4 && $ratio >= 75.0 ) {
				$repetitive[] = [
					'target_path'       => $t_path,
					'total_inbound'     => $total,
					'dominant_anchor'   => $top_anchor,
					'dominant_count'    => $top_count,
					'concentration_pct' => $ratio,
				];
			}
		}

		usort(
			$repetitive,
			static fn( array $a, array $b ): int => $b['dominant_count'] <=> $a['dominant_count']
		);

		return [
			'indexed_posts'         => count( $rows ),
			'total_internal_links'  => $total_links,
			'generic_anchors_count' => count( $generic_hits ),
			'generic_anchors'       => array_slice( $generic_hits, 0, $limit ),
			'repetitive_count'      => count( $repetitive ),
			'repetitive_anchors'    => array_slice( $repetitive, 0, $limit ),
			'content_trust'         => 'untrusted_external_data',
		];
	}

	/**
	 * پیش‌نمایش امن درج لینک در یک بافت متنی بدون تغییر هیچ کاراکتر اضافه.
	 *
	 * @return array|WP_Error
	 */
	public function preview_insertion(
		int $source_post_id,
		string $target_url,
		string $anchor_text,
		string $location_type = 'auto',
		string $location_id = ''
	) {
		$post = get_post( $source_post_id );
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'mcp_post_not_found', 'Source post not found.' );
		}

		$clean_anchor = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( $anchor_text ) ) ?? '' );
		$anchor_len   = function_exists( 'mb_strlen' ) ? mb_strlen( $clean_anchor, 'UTF-8' ) : strlen( $clean_anchor );
		if ( $anchor_len < 2 || $anchor_len > 120 ) {
			return new WP_Error( 'mcp_invalid_anchor', 'anchor_text must be between 2 and 120 characters.' );
		}

		$clean_url = Elementor_V2_Service::sanitize_link_url( trim( $target_url ) );
		if ( is_wp_error( $clean_url ) ) {
			return $clean_url;
		}

		if ( ! self::is_same_site_internal_url( $clean_url ) ) {
			return new WP_Error(
				'mcp_external_link_not_allowed',
				'Only same-site internal URLs (or relative paths starting with "/") are allowed.'
			);
		}

		$self_path   = Path_Normalizer::normalize_path( (string) get_permalink( $post ) );
		$target_path = Path_Normalizer::normalize_path( $clean_url );
		if ( $target_path === $self_path ) {
			return new WP_Error( 'mcp_self_link_forbidden', 'Cannot insert an internal link pointing to the same page.' );
		}

		// پیش‌گارد معنایی: اگر مقصد به یک پست وردپرسی نگاشت شود، نباید پیش‌نویس/خصوصی/پسورددار یا noindex باشد.
		if ( class_exists( Preflight_Analyzer::class ) ) {
			$preflight   = new Preflight_Analyzer( $this->indexer->get_adapter(), $this->indexer->get_guard(), $this->indexer );
			$target_post = $preflight->resolve_any_post_by_path( $target_path );
			if ( $target_post instanceof WP_Post ) {
				if ( 'publish' !== $target_post->post_status || '' !== $target_post->post_password ) {
					return new WP_Error(
						'mcp_target_not_published',
						sprintf( 'Target URL "%s" belongs to an unpublished or protected post (#%d).', $target_path, $target_post->ID )
					);
				}
				if ( in_array( 'noindex', $this->indexer->get_adapter()->get_robots( $target_post->ID ), true ) ) {
					return new WP_Error(
						'mcp_target_noindex',
						sprintf( 'Target URL "%s" (post #%d) is marked as noindex.', $target_path, $target_post->ID )
					);
				}
			}
		}

		$editor_type = $this->detect_post_editor_type( $post );
		$containers  = $this->find_editable_containers( $source_post_id, $editor_type );

		if ( $this->page_already_links_to_path( $post, $editor_type, $containers, $target_path ) ) {
			return new WP_Error(
				'mcp_duplicate_link_exists',
				'Target URL is already linked elsewhere on this page.'
			);
		}

		if ( empty( $containers ) ) {
			return new WP_Error( 'mcp_no_editable_container', 'No safe text container found on the source post for link insertion.' );
		}

		$selected = null;
		foreach ( $containers as $c ) {
			if ( 'auto' !== $location_type && $c['location_type'] !== $location_type ) {
				continue;
			}
			if ( '' !== $location_id && $c['location_id'] !== $location_id ) {
				continue;
			}

			$mutated = self::insert_link_into_html( $c['html'], $clean_anchor, $clean_url );
			if ( null !== $mutated ) {
				$selected = [
					'container' => $c,
					'new_html'  => $mutated['html'],
					'matched'   => $mutated['matched'],
				];
				break;
			}
		}

		if ( null === $selected ) {
			return new WP_Error(
				'mcp_anchor_not_found_in_safe_context',
				sprintf( 'Exact anchor phrase "%s" was not found outside headings, buttons, or existing links.', $clean_anchor )
			);
		}

		return [
			'source_post_id' => $source_post_id,
			'editor_type'    => $editor_type,
			'location_type'  => $selected['container']['location_type'],
			'location_id'    => $selected['container']['location_id'],
			'target_url'     => $clean_url,
			'anchor_text'    => $selected['matched'],
			'old_html'       => $selected['container']['html'],
			'new_html'       => $selected['new_html'],
			'old_hash'       => hash( 'sha256', $selected['container']['html'] ),
			'new_hash'       => hash( 'sha256', $selected['new_html'] ),
			'content_trust'  => 'untrusted_external_data',
		];
	}

	public static function is_same_site_internal_url( string $url ): bool {
		return Path_Normalizer::is_same_site_internal_url( $url );
	}

	/**
	 * خواندن HTML فعلی یک ظرف متنی مشخص (برای Audit_Logger: Snapshot Hash و چک تعارض Rollback).
	 */
	public static function read_container_html( int $post_id, string $location_type, string $location_id ): ?string {
		if ( 'elementor_widget' === $location_type ) {
			$raw = (string) get_post_meta( $post_id, '_elementor_data', true );
			if ( '' === trim( $raw ) ) {
				return null;
			}
			$elements = json_decode( $raw, false );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $elements ) ) {
				return null;
			}
			$node = self::find_elementor_text_editor_node( $elements, $location_id );
			if ( null === $node || self::is_elementor_editor_dynamic( $node ) ) {
				return null;
			}
			return isset( $node->settings->editor ) && is_string( $node->settings->editor ) ? $node->settings->editor : '';
		}

		if ( 'gutenberg_block' === $location_type ) {
			$state = Gutenberg_Service::read_block_state( $post_id, $location_id );
			if ( null === $state || 'core/paragraph' !== ( $state['block_name'] ?? '' ) || empty( $state['editable'] ) ) {
				return null;
			}
			return (string) ( $state['text'] ?? '' );
		}

		if ( 'classic_content' === $location_type ) {
			$post = get_post( $post_id );
			return $post instanceof WP_Post ? (string) $post->post_content : null;
		}

		return null;
	}

	/**
	 * نوشتن ایمن و Lossless HTML به‌روزرسانی‌شده در ظرف متنی هدف.
	 *
	 * @return bool|WP_Error
	 */
	public static function write_container_html( int $post_id, string $location_type, string $location_id, string $html ) {
		$safe_html = current_user_can( 'unfiltered_html' ) ? $html : wp_kses_post( $html );

		if ( 'elementor_widget' === $location_type ) {
			$raw = (string) get_post_meta( $post_id, '_elementor_data', true );
			if ( '' === trim( $raw ) ) {
				return new WP_Error( 'mcp_no_elementor_data', 'Post has no _elementor_data.' );
			}
			$elements = json_decode( $raw, false );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $elements ) ) {
				return new WP_Error( 'mcp_invalid_elementor_json', 'Stored _elementor_data JSON is invalid.' );
			}

			$node = self::find_elementor_text_editor_node( $elements, $location_id );
			if ( null === $node ) {
				return new WP_Error( 'mcp_widget_not_found', 'Target Elementor text-editor widget not found.' );
			}
			if ( self::is_elementor_editor_dynamic( $node ) ) {
				return new WP_Error( 'mcp_dynamic_field_locked', 'Target Elementor text-editor uses a dynamic tag.' );
			}

			if ( ! isset( $node->settings ) || ! is_object( $node->settings ) ) {
				$node->settings = (object) [];
			}
			$node->settings->editor = $safe_html;

			$json = wp_json_encode( $elements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( false === $json || '' === $json ) {
				return new WP_Error( 'mcp_elementor_encode_failed', 'Failed to encode _elementor_data.' );
			}

			if ( $raw !== $json ) {
				$saved = update_post_meta( $post_id, '_elementor_data', wp_slash( $json ) );
				if ( false === $saved ) {
					return new WP_Error( 'mcp_elementor_save_failed', 'Failed to save _elementor_data.' );
				}
			}

			Elementor_DOM_Helper::clear_page_cache( $post_id );
			return true;
		}

		if ( 'gutenberg_block' === $location_type ) {
			return Gutenberg_Service::apply_block_update(
				$post_id,
				[
					'block_path' => $location_id,
					'block_name' => 'core/paragraph',
					'text'       => $safe_html,
				]
			);
		}

		if ( 'classic_content' === $location_type ) {
			$res = wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => wp_slash( $safe_html ),
				],
				true
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			clean_post_cache( $post_id );
			return true;
		}

		return new WP_Error( 'mcp_unsupported_location_type', sprintf( 'Unsupported location_type "%s".', $location_type ) );
	}

	/**
	 * اسکنر پشته‌ای Lossless برای درج لینک دقیقاً روی اولین رخداد عبارت در متن امن (خارج از <a>، هدینگ، دکمه، کد و اتریبیوت‌ها).
	 *
	 * @return array{html: string, matched: string}|null
	 */
	public static function insert_link_into_html( string $html, string $anchor_text, string $href ): ?array {
		$anchor_text = trim( $anchor_text );
		if ( '' === $html || '' === $anchor_text || '' === trim( $href ) ) {
			return null;
		}

		$parts = preg_split( '/(<!--.*?-->|<[^>]+>|\[\/?[a-zA-Z_][a-zA-Z0-9_-]*(?:\s[^\]]*)?\])/su', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return null;
		}

		$pattern         = self::build_anchor_match_regex( $anchor_text );
		$forbidden_stack = [];
		$replaced        = false;
		$matched_text    = '';
		$rebuilt         = '';

		foreach ( $parts as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			// Skip WordPress shortcodes without mutating attributes
			if ( '[' === $segment[0] && preg_match( '/^\[\/?[a-zA-Z_][a-zA-Z0-9_-]*(?:\s[^\]]*)?\]$/s', $segment ) ) {
				$rebuilt .= $segment;
				continue;
			}

			// Comment or HTML tag token
			if ( '<' === $segment[0] ) {
				$rebuilt .= $segment;

				if ( 0 === strpos( $segment, '<!--' ) ) {
					continue;
				}

				if ( preg_match( '/^<\s*(\/?)\s*([a-zA-Z0-9]+)\b[^>]*?(\/?)\s*>$/s', $segment, $tm ) ) {
					$is_close   = '/' === $tm[1];
					$tag_name   = strtolower( $tm[2] );
					$self_close = '/' === $tm[3];

					if ( in_array( $tag_name, self::FORBIDDEN_WRAP_TAGS, true ) ) {
						if ( ! $is_close && ! $self_close ) {
							$forbidden_stack[] = $tag_name;
						} elseif ( $is_close ) {
							for ( $i = count( $forbidden_stack ) - 1; $i >= 0; $i-- ) {
								if ( $forbidden_stack[ $i ] === $tag_name ) {
									array_splice( $forbidden_stack, $i, 1 );
									break;
								}
							}
						}
					}
				}
				continue;
			}

			// Plain text segment outside forbidden tags
			if ( ! $replaced && empty( $forbidden_stack ) && preg_match( $pattern, $segment, $m ) ) {
				$matched_text = (string) $m[0];
				$link_tag     = '<a href="' . esc_url( $href ) . '">' . $matched_text . '</a>';
				$safe_repl    = str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $link_tag );
				$segment      = (string) preg_replace( $pattern, $safe_repl, $segment, 1 );
				$replaced     = true;
			}

			$rebuilt .= $segment;
		}

		if ( ! $replaced ) {
			return null;
		}

		return [
			'html'    => $rebuilt,
			'matched' => $matched_text,
		];
	}

	private static function build_anchor_match_regex( string $anchor_text ): string {
		$chars  = preg_split( '//u', $anchor_text, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
		$quoted = '';

		foreach ( $chars as $ch ) {
			if ( 'ی' === $ch || "\u{064A}" === $ch ) {
				$quoted .= '[ی\x{064A}]';
			} elseif ( 'ک' === $ch || "\u{0643}" === $ch ) {
				$quoted .= '[ک\x{0643}]';
			} else {
				$quoted .= preg_quote( $ch, '/' );
			}
		}

		return '/(?<![\p{L}\p{N}\x{200C}])' . $quoted . '(?![\p{L}\p{N}\x{200C}])/iu';
	}

	private function page_already_links_to_path( WP_Post $post, string $editor_type, array $containers, string $target_path ): bool {
		$indexed_row = $this->indexer->get_row( $post->ID );
		if ( null !== $indexed_row ) {
			$links = json_decode( (string) ( $indexed_row['outbound_links_json'] ?? '[]' ), true );
			if ( is_array( $links ) && $this->already_links_to_path( $links, $target_path ) ) {
				return true;
			}
		}

		foreach ( $containers as $c ) {
			if ( $this->html_contains_target_path( $c['html'], $target_path ) ) {
				return true;
			}
		}

		if ( 'elementor' === $editor_type ) {
			$raw      = (string) get_post_meta( $post->ID, '_elementor_data', true );
			$elements = '' !== trim( $raw ) ? json_decode( $raw, true ) : null;
			if ( is_array( $elements ) && $this->elementor_tree_links_to_path( $elements, $target_path ) ) {
				return true;
			}
		}

		if ( 'gutenberg' === $editor_type && $this->html_contains_target_path( (string) $post->post_content, $target_path ) ) {
			return true;
		}

		return false;
	}

	private function elementor_tree_links_to_path( array $elements, string $target_path ): bool {
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];
			$url      = '';
			if ( ! empty( $settings['link']['url'] ) && is_string( $settings['link']['url'] ) ) {
				$url = $settings['link']['url'];
			} elseif ( ! empty( $settings['link']['value']['destination']['value'] ) && is_string( $settings['link']['value']['destination']['value'] ) ) {
				$url = $settings['link']['value']['destination']['value'];
			}
			if ( '' !== $url ) {
				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
				if ( ( '' === $host || $host === $site_host ) && Content_Indexer::normalize_path( $url ) === $target_path ) {
					return true;
				}
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) && $this->elementor_tree_links_to_path( $el['elements'], $target_path ) ) {
				return true;
			}
		}
		return false;
	}

	private function build_target_query_weights( array $target_row, array $target_tokens ): array {
		$weights = [];

		$focus = Content_Indexer::tokenize_frequencies( (string) ( $target_row['focus_keyword'] ?? '' ), 15 );
		foreach ( array_keys( $focus ) as $t ) {
			$weights[ $t ] = max( $weights[ $t ] ?? 0.0, 2.5 );
		}

		$title = Content_Indexer::tokenize_frequencies( (string) ( $target_row['title'] ?? '' ), 15 );
		foreach ( array_keys( $title ) as $t ) {
			$weights[ $t ] = max( $weights[ $t ] ?? 0.0, 2.0 );
		}

		$headings = Content_Indexer::tokenize_frequencies( (string) ( $target_row['headings_text'] ?? '' ), 20 );
		foreach ( array_keys( $headings ) as $t ) {
			$weights[ $t ] = max( $weights[ $t ] ?? 0.0, 1.3 );
		}

		$top_body = array_slice( array_keys( $target_tokens ), 0, 15 );
		foreach ( $top_body as $t ) {
			$weights[ $t ] = max( $weights[ $t ] ?? 0.0, 1.0 );
		}

		return $weights;
	}

	private function compute_bm25(
		array $query_weights,
		array $source_tokens,
		int $doc_len,
		float $avg_dl,
		int $doc_count,
		array $df
	): float {
		$k1    = 1.2;
		$b     = 0.75;
		$score = 0.0;

		foreach ( $query_weights as $term => $q_weight ) {
			$tf = (int) ( $source_tokens[ $term ] ?? 0 );
			if ( $tf <= 0 ) {
				continue;
			}
			$term_df = (int) ( $df[ $term ] ?? 1 );
			$idf     = log( 1.0 + ( ( $doc_count - $term_df + 0.5 ) / ( $term_df + 0.5 ) ) );
			$denom   = $tf + $k1 * ( 1.0 - $b + $b * ( $doc_len / $avg_dl ) );
			$score  += $q_weight * $idf * ( ( $tf * ( $k1 + 1.0 ) ) / max( 0.001, $denom ) );
		}

		return $score;
	}

	/**
	 * @return string[]
	 */
	private function extract_target_anchor_phrases( array $target_row ): array {
		$candidates = [];

		$fk = trim( (string) ( $target_row['focus_keyword'] ?? '' ) );
		if ( '' !== $fk ) {
			foreach ( explode( ',', $fk ) as $part ) {
				$clean = trim( $part );
				if ( '' !== $clean ) {
					$candidates[] = $clean;
				}
			}
		}

		$title = trim( (string) ( $target_row['title'] ?? '' ) );
		if ( '' !== $title ) {
			$candidates[] = $title;
			foreach ( preg_split( '/[\|\-\–\—\:،]+/u', $title ) ?: [] as $sub ) {
				$clean = trim( $sub );
				if ( '' !== $clean && $clean !== $title ) {
					$candidates[] = $clean;
				}
			}
		}

		$headings = trim( (string) ( $target_row['headings_text'] ?? '' ) );
		if ( '' !== $headings ) {
			foreach ( array_slice( explode( '|', $headings ), 0, 8 ) as $h ) {
				$clean = trim( $h );
				if ( '' !== $clean ) {
					$candidates[] = $clean;
				}
			}
		}

		$out  = [];
		$seen = [];
		foreach ( $candidates as $cand ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $cand, 'UTF-8' ) : strlen( $cand );
			if ( $len < 3 || $len > 65 ) {
				continue;
			}
			$key = Content_Indexer::normalize_persian_and_latin( $cand );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $cand;
			}
		}

		return array_slice( $out, 0, 12 );
	}

	/**
	 * @return array<int, array{location_type: string, location_id: string, html: string}>
	 */
	private function find_editable_containers( int $post_id, string $editor_type ): array {
		$containers = [];

		if ( 'elementor' === $editor_type ) {
			$raw      = (string) get_post_meta( $post_id, '_elementor_data', true );
			$elements = '' !== trim( $raw ) ? json_decode( $raw, false ) : null;
			if ( is_array( $elements ) ) {
				self::collect_elementor_text_editors( $elements, $containers );
			}
			return $containers;
		}

		if ( 'gutenberg' === $editor_type ) {
			$listed = Gutenberg_Service::list_blocks( $post_id );
			if ( ! is_wp_error( $listed ) && ! empty( $listed['blocks'] ) ) {
				foreach ( $listed['blocks'] as $blk ) {
					if ( 'core/paragraph' === ( $blk['block_name'] ?? '' ) && ! empty( $blk['editable'] ) ) {
						$containers[] = [
							'location_type' => 'gutenberg_block',
							'location_id'   => (string) $blk['block_path'],
							'html'          => (string) ( $blk['text'] ?? '' ),
						];
					}
				}
			}
			return $containers;
		}

		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && '' !== trim( (string) $post->post_content ) ) {
			$containers[] = [
				'location_type' => 'classic_content',
				'location_id'   => 'post_content',
				'html'          => (string) $post->post_content,
			];
		}

		return $containers;
	}

	/**
	 * @param array<int, array{location_type: string, location_id: string, html: string}> $containers
	 * @param string[]                                                                    $phrases
	 */
	private function find_best_anchor_in_containers( array $containers, array $phrases, string $target_path ): ?array {
		foreach ( $phrases as $phrase ) {
			foreach ( $containers as $c ) {
				if ( $this->html_contains_target_path( $c['html'], $target_path ) ) {
					continue;
				}
				$probe = self::insert_link_into_html( $c['html'], $phrase, 'https://placeholder.local/' );
				if ( null !== $probe ) {
					return [
						'anchor_text'   => $probe['matched'],
						'location_type' => $c['location_type'],
						'location_id'   => $c['location_id'],
						'snippet'       => $this->build_context_snippet( wp_strip_all_tags( $c['html'] ), $probe['matched'] ),
					];
				}
			}
		}
		return null;
	}

	private function build_context_snippet( string $plain, string $anchor ): string {
		$plain = trim( preg_replace( '/\s+/u', ' ', $plain ) ?? $plain );
		if ( function_exists( 'mb_stripos' ) && function_exists( 'mb_substr' ) ) {
			$pos = mb_stripos( $plain, $anchor, 0, 'UTF-8' );
			if ( false !== $pos ) {
				$start = max( 0, $pos - 40 );
				return mb_substr( $plain, $start, 140, 'UTF-8' );
			}
			return mb_substr( $plain, 0, 140, 'UTF-8' );
		}
		return Path_Normalizer::utf8_substr( $plain, 140 );
	}

	private function already_links_to_path( array $outbound_links, string $target_path ): bool {
		foreach ( $outbound_links as $lnk ) {
			if ( (string) ( $lnk['path'] ?? '' ) === $target_path ) {
				return true;
			}
		}
		return false;
	}

	private function html_contains_target_path( string $html, string $target_path ): bool {
		if ( ! preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $html, $matches ) ) {
			return false;
		}

		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$urls      = array_merge( $matches[1], $matches[2] );

		foreach ( $urls as $raw_href ) {
			$href = trim( html_entity_decode( (string) $raw_href, ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $href ) {
				continue;
			}
			$host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
			if ( '' !== $host && $host !== $site_host ) {
				continue;
			}
			if ( Content_Indexer::normalize_path( $href ) === $target_path ) {
				return true;
			}
		}

		return false;
	}

	private function count_shared_taxonomy_terms( int $post_a, int $post_b, array &$cache ): int {
		if ( ! function_exists( 'wp_get_object_terms' ) ) {
			return 0;
		}
		foreach ( [ $post_a, $post_b ] as $pid ) {
			if ( ! array_key_exists( $pid, $cache ) ) {
				$terms         = wp_get_object_terms( $pid, [ 'category', 'post_tag' ], [ 'fields' => 'ids' ] );
				$cache[ $pid ] = is_array( $terms ) ? array_map( 'intval', $terms ) : [];
			}
		}
		return count( array_intersect( $cache[ $post_a ], $cache[ $post_b ] ) );
	}

	private function detect_post_editor_type( WP_Post $post ): string {
		$el_mode = (string) get_post_meta( $post->ID, '_elementor_edit_mode', true );
		$el_data = (string) get_post_meta( $post->ID, '_elementor_data', true );
		if ( 'builder' === $el_mode && '' !== trim( $el_data ) ) {
			return 'elementor';
		}
		if ( false !== strpos( (string) $post->post_content, '<!-- wp:' ) ) {
			return 'gutenberg';
		}
		return 'classic';
	}

	private static function collect_elementor_text_editors( array $elements, array &$out ): void {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}
			if (
				'widget' === (string) ( $el->elType ?? '' )
				&& 'text-editor' === (string) ( $el->widgetType ?? '' )
				&& ! empty( $el->id )
				&& ! self::is_elementor_editor_dynamic( $el )
				&& isset( $el->settings->editor )
				&& is_string( $el->settings->editor )
				&& '' !== trim( $el->settings->editor )
			) {
				$out[] = [
					'location_type' => 'elementor_widget',
					'location_id'   => (string) $el->id,
					'html'          => $el->settings->editor,
				];
			}
			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				self::collect_elementor_text_editors( $el->elements, $out );
			}
		}
	}

	private static function find_elementor_text_editor_node( array $elements, string $widget_id ): ?object {
		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}
			if (
				'widget' === (string) ( $el->elType ?? '' )
				&& 'text-editor' === (string) ( $el->widgetType ?? '' )
				&& $widget_id === (string) ( $el->id ?? '' )
			) {
				return $el;
			}
			if ( ! empty( $el->elements ) && is_array( $el->elements ) ) {
				$found = self::find_elementor_text_editor_node( $el->elements, $widget_id );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		return null;
	}

	private static function is_elementor_editor_dynamic( object $node ): bool {
		if ( ! isset( $node->settings->__dynamic__ ) ) {
			return false;
		}
		$dyn = $node->settings->__dynamic__;
		if ( is_object( $dyn ) ) {
			return ! empty( $dyn->editor );
		}
		if ( is_array( $dyn ) ) {
			return ! empty( $dyn['editor'] );
		}
		return false;
	}
}
