<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use DOMDocument;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Internal_Links {

	private Guard $guard;
	private ?Content_Indexer $indexer;

	public function __construct( Guard $guard, ?Content_Indexer $indexer = null ) {
		$this->guard   = $guard;
		$this->indexer = $indexer;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'analyze_internal_links',
			'Analyze internal link graph and site architecture (BFS click_depth, unreachable/deep pages, canonical states, redirect hops) from the unified Classic/Gutenberg/Elementor content index, and manage incremental content indexing.',
			[
				'type'       => 'object',
				'properties' => [
					'action'         => [
						'type'        => 'string',
						'enum'        => [ 'graph', 'architecture_graph', 'index_batch', 'index_status' ],
						'description' => 'Operation mode: graph (default), architecture_graph (BFS click_depth, redirects & indexability graph), index_batch (build/refresh index), or index_status.',
					],
					'limit'          => [
						'type'        => 'integer',
						'description' => 'Maximum number of recent published posts to scan for graph (default: 100, max: 300).',
					],
					'only_orphans'   => [
						'type'        => 'boolean',
						'description' => 'If true, return only pages with zero inbound internal links.',
					],
					'rebuild'        => [
						'type'        => 'boolean',
						'description' => 'For action=architecture_graph: recompute and persist BFS click_depth, inbound_count, and redirect_hops (default: true).',
					],
					'deep_threshold' => [
						'type'        => 'integer',
						'description' => 'For action=architecture_graph: click_depth threshold to flag deep pages (default: 4, range 2..10).',
					],
					'root_post_id'   => [
						'type'        => 'integer',
						'description' => 'Optional explicit root/homepage post_id for BFS click_depth calculation.',
					],
					'cursor'         => [
						'type'        => 'integer',
						'description' => 'Page cursor (starting at 1) for action=index_batch.',
					],
					'batch_size'     => [
						'type'        => 'integer',
						'description' => 'Posts per batch for action=index_batch (default: 20, max: 40).',
					],
					'force'          => [
						'type'        => 'boolean',
						'description' => 'Force reindexing even if content_hash is unchanged (for action=index_batch).',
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
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : 'graph';

		if ( 'index_status' === $action ) {
			if ( null === $this->indexer ) {
				return new WP_Error( 'mcp_indexer_unavailable', 'Content Indexer is not initialized.' );
			}
			return $this->indexer->get_index_status();
		}

		if ( 'index_batch' === $action ) {
			if ( null === $this->indexer ) {
				return new WP_Error( 'mcp_indexer_unavailable', 'Content Indexer is not initialized.' );
			}
			$cursor     = max( 1, (int) ( $args['cursor'] ?? 1 ) );
			$batch_size = max( 1, min( 40, (int) ( $args['batch_size'] ?? 20 ) ) );
			$force      = ! empty( $args['force'] );
			return $this->indexer->index_batch( $cursor, $batch_size, $force );
		}

		if ( 'architecture_graph' === $action ) {
			if ( null === $this->indexer ) {
				return new WP_Error( 'mcp_indexer_unavailable', 'Content Indexer is not initialized.' );
			}
			return $this->handle_architecture_graph( $args );
		}

		if ( 'graph' !== $action ) {
			return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use graph, architecture_graph, index_batch, or index_status.' );
		}

		$limit        = max( 10, min( 300, (int) ( $args['limit'] ?? 100 ) ) );
		$only_orphans = ! empty( $args['only_orphans'] );

		if ( null !== $this->indexer ) {
			$indexed_rows = $this->indexer->get_all_indexed_rows( $limit );
			if ( ! empty( $indexed_rows ) ) {
				return $this->build_graph_from_index( $indexed_rows, $only_orphans );
			}
		}

		return $this->build_graph_live_fallback( $limit, $only_orphans );
	}

	private function build_graph_from_index( array $indexed_rows, bool $only_orphans ): array {
		$home     = rtrim( home_url( '/' ), '/' );
		$path_map = [];
		$nodes    = [];

		foreach ( $indexed_rows as $row ) {
			$pid = (int) ( $row['post_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$url_path  = (string) ( $row['url_path'] ?? '/' );
			$norm_path = Content_Indexer::normalize_path( $url_path );
			$permalink = (string) get_permalink( $pid );
			if ( '' === $permalink ) {
				$permalink = $home . ( '/' === $norm_path ? '/' : $norm_path . '/' );
			}

			$path_map[ $norm_path ] = $pid;
			$nodes[ $pid ]          = [
				'id'              => $pid,
				'title'           => (string) ( $row['title'] ?? '' ),
				'url'             => $permalink,
				'post_type'       => (string) ( $row['post_type'] ?? 'post' ),
				'editor_type'     => (string) ( $row['editor_type'] ?? 'classic' ),
				'click_depth'     => array_key_exists( 'click_depth', $row ) ? (int) $row['click_depth'] : -1,
				'canonical_state' => (string) ( $row['canonical_state'] ?? 'self' ),
				'redirect_hops'   => array_key_exists( 'redirect_hops', $row ) ? (int) $row['redirect_hops'] : 0,
				'in_sitemap'      => array_key_exists( 'in_sitemap', $row ) ? ( 1 === (int) $row['in_sitemap'] ) : true,
				'inbound_count'   => 0,
				'outbound_count'  => 0,
				'outbound_ids'    => [],
			];
		}

		foreach ( $indexed_rows as $row ) {
			$pid = (int) ( $row['post_id'] ?? 0 );
			if ( ! isset( $nodes[ $pid ] ) ) {
				continue;
			}
			$outbound_raw = json_decode( (string) ( $row['outbound_links_json'] ?? '[]' ), true );
			if ( ! is_array( $outbound_raw ) ) {
				continue;
			}

			$targets = [];
			foreach ( $outbound_raw as $lnk ) {
				$raw_path = is_array( $lnk ) ? (string) ( $lnk['path'] ?? '' ) : (string) $lnk;
				if ( '' === $raw_path ) {
					continue;
				}
				$norm = Content_Indexer::normalize_path( $raw_path );
				if ( isset( $path_map[ $norm ] ) && $path_map[ $norm ] !== $pid ) {
					$targets[ $path_map[ $norm ] ] = true;
				}
			}

			$linked_targets                    = array_keys( $targets );
			$nodes[ $pid ]['outbound_count']   = count( $linked_targets );
			$nodes[ $pid ]['outbound_ids']     = $linked_targets;

			foreach ( $linked_targets as $target_id ) {
				if ( isset( $nodes[ $target_id ] ) ) {
					$nodes[ $target_id ]['inbound_count']++;
				}
			}
		}

		$result                 = $this->finalize_graph_response( $nodes, $only_orphans );
		$result['index_source'] = 'unified_index';
		return $result;
	}

	/**
	 * اجرای خزنده هیبریدی دیتابیس و تولید گزارش گراف معماری سایت همراه با Findingهای ساختاریافته.
	 *
	 * @return array<string, mixed>
	 */
	private function handle_architecture_graph( array $args ): array {
		$limit          = max( 10, min( 500, (int) ( $args['limit'] ?? 300 ) ) );
		$deep_threshold = max( 2, min( 10, (int) ( $args['deep_threshold'] ?? 4 ) ) );
		$root_post_id   = max( 0, (int) ( $args['root_post_id'] ?? 0 ) );
		$rebuild        = ! array_key_exists( 'rebuild', $args ) || ! empty( $args['rebuild'] );

		$graph = $this->indexer->rebuild_architecture_graph(
			[
				'max_nodes'      => $limit,
				'deep_threshold' => $deep_threshold,
				'root_post_id'   => $root_post_id,
				'persist'        => $rebuild,
			]
		);

		$home               = rtrim( home_url( '/' ), '/' );
		$deep_pages         = [];
		$unreachable_pages  = [];
		$redirected_pages   = [];
		$findings           = [];

		foreach ( (array) ( $graph['nodes'] ?? [] ) as $pid => $node ) {
			$url = (string) get_permalink( (int) $pid );
			if ( '' === $url ) {
				$p   = (string) ( $node['url_path'] ?? '/' );
				$url = $home . ( '/' === $p ? '/' : $p . '/' );
			}
			$depth = (int) ( $node['click_depth'] ?? -1 );
			$hops  = (int) ( $node['redirect_hops'] ?? 0 );

			if ( $depth >= $deep_threshold && empty( $node['is_noindex'] ) ) {
				$deep_pages[] = [
					'post_id'       => (int) $pid,
					'title'         => (string) ( $node['title'] ?? '' ),
					'url'           => $url,
					'click_depth'   => $depth,
					'inbound_count' => (int) ( $node['inbound_count'] ?? 0 ),
				];
				if ( count( $findings ) < 40 ) {
					$findings[] = Finding_Formatter::make(
						'arch-deep-' . $pid,
						'deep_click_depth',
						$depth >= ( $deep_threshold + 2 ) ? 'high' : 'medium',
						0.9,
						[ $url ],
						[ 'post_id' => (int) $pid, 'click_depth' => $depth, 'threshold' => $deep_threshold ],
						[ 'tool' => 'manage_internal_links', 'summary' => sprintf( 'Page is %d clicks from homepage (>= %d). Add contextual internal links from shallower hub pages.', $depth, $deep_threshold ), 'params' => [ 'action' => 'suggest', 'direction' => 'inbound', 'post_id' => (int) $pid ] ],
						false
					);
				}
			} elseif ( -1 === $depth && empty( $node['is_noindex'] ) ) {
				$unreachable_pages[] = [
					'post_id'       => (int) $pid,
					'title'         => (string) ( $node['title'] ?? '' ),
					'url'           => $url,
					'inbound_count' => (int) ( $node['inbound_count'] ?? 0 ),
				];
				if ( count( $findings ) < 40 ) {
					$findings[] = Finding_Formatter::make(
						'arch-unreachable-' . $pid,
						'unreachable_from_homepage',
						'high',
						0.9,
						[ $url ],
						[ 'post_id' => (int) $pid, 'inbound_count' => (int) ( $node['inbound_count'] ?? 0 ) ],
						[ 'tool' => 'manage_internal_links', 'summary' => 'Indexable page cannot be reached via internal links from the homepage. Add an inbound link from an indexed hub page.', 'params' => [ 'action' => 'suggest', 'direction' => 'inbound', 'post_id' => (int) $pid ] ],
						false
					);
				}
			}

			if ( $hops > 0 ) {
				$is_loop            = Content_Indexer::REDIRECT_LOOP_HOPS === $hops;
				$is_chain           = ! $is_loop && $hops >= 2;
				$redirected_pages[] = [
					'post_id'      => (int) $pid,
					'title'        => (string) ( $node['title'] ?? '' ),
					'url'          => $url,
					'hops'         => $hops,
					'is_loop'      => $is_loop,
					'is_chain'     => $is_chain,
					'final_target' => (string) ( $node['redirect_final'] ?? '' ),
				];
				if ( count( $findings ) < 40 ) {
					$issue = $is_loop ? 'live_page_redirect_loop' : ( $is_chain ? 'live_page_redirect_chain' : 'live_page_redirected' );
					$findings[] = Finding_Formatter::make(
						'arch-redir-' . $pid,
						$issue,
						$is_loop ? 'critical' : 'high',
						0.95,
						[ $url ],
						[ 'post_id' => (int) $pid, 'hops' => $hops, 'final_target' => (string) ( $node['redirect_final'] ?? '' ) ],
						[ 'tool' => 'manage_404_and_redirects', 'summary' => 'Published live post is intercepted by an active redirect rule. Audit redirects to eliminate chains/loops or unpublish the source.', 'params' => [ 'action' => 'audit_redirects' ] ],
						true
					);
				}
			}
		}

		$links_to_redirects = array_slice( (array) ( $graph['links_to_redirects'] ?? [] ), 0, 30 );
		if ( ! empty( $links_to_redirects ) && count( $findings ) < 45 ) {
			$findings[] = Finding_Formatter::make(
				'arch-links-to-redirects',
				'internal_links_to_redirected_urls',
				'medium',
				0.9,
				array_values( array_unique( array_map( static fn( array $x ): string => $home . (string) $x['source_path'], array_slice( $links_to_redirects, 0, 10 ) ) ) ),
				[ 'count' => count( $graph['links_to_redirects'] ?? [] ), 'samples' => array_slice( $links_to_redirects, 0, 10 ) ],
				[ 'tool' => 'manage_404_and_redirects', 'summary' => 'Update internal links to point directly to final destination URLs instead of redirected paths.', 'params' => [ 'action' => 'audit_redirects' ] ],
				false
			);
		}

		return [
			'action'             => 'architecture_graph',
			'index_source'       => 'unified_index',
			'summary'            => [
				'total_nodes'                 => (int) $graph['total_nodes'],
				'reachable_count'             => (int) $graph['reachable_count'],
				'unreachable_count'           => (int) $graph['unreachable_count'],
				'orphan_count'                => (int) $graph['orphan_count'],
				'deep_pages_count'            => (int) $graph['deep_pages_count'],
				'deep_threshold'              => (int) $graph['deep_threshold'],
				'max_depth'                   => (int) $graph['max_depth'],
				'depth_distribution'          => $graph['depth_distribution'],
				'canonical_conflicts_count'   => (int) $graph['canonical_conflicts_count'],
				'redirected_live_pages_count' => (int) $graph['redirected_live_pages_count'],
				'redirect_chains_count'       => (int) $graph['redirect_chains_count'],
				'redirect_loops_count'        => (int) $graph['redirect_loops_count'],
				'links_to_redirects_count'    => (int) $graph['links_to_redirects_count'],
				'sitemap_excluded_count'      => (int) $graph['sitemap_excluded_count'],
				'root_strategy'               => (string) $graph['root_strategy'],
				'root_post_ids'               => (array) $graph['root_post_ids'],
				'updated_rows'                => (int) $graph['updated_rows'],
				'elapsed_ms'                  => (int) $graph['elapsed_ms'],
			],
			'deep_pages'         => array_slice( $deep_pages, 0, 30 ),
			'unreachable_pages'  => array_slice( $unreachable_pages, 0, 30 ),
			'redirected_pages'   => array_slice( $redirected_pages, 0, 30 ),
			'links_to_redirects' => $links_to_redirects,
			'findings_count'     => count( $findings ),
			'findings'           => $findings,
			'content_trust'      => 'untrusted_external_data',
		];
	}

	private function build_graph_live_fallback( int $limit, bool $only_orphans ): array {
		$query = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'has_password'   => false,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			]
		);

		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$path_map  = [];
		$nodes     = [];

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$permalink = (string) get_permalink( $post );
			$norm_path = Content_Indexer::normalize_path( $permalink );

			$path_map[ $norm_path ] = $post->ID;
			$nodes[ $post->ID ]     = [
				'id'             => $post->ID,
				'title'          => get_the_title( $post ),
				'url'            => $permalink,
				'post_type'      => $post->post_type,
				'inbound_count'  => 0,
				'outbound_count' => 0,
				'outbound_ids'   => [],
			];
		}

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$targets = [];
			if ( '' !== trim( $post->post_content ) ) {
				foreach ( $this->extract_internal_target_ids( $post->post_content, $site_host, $path_map, $post->ID ) as $tid ) {
					$targets[ $tid ] = true;
				}
			}

			$el_mode = (string) get_post_meta( $post->ID, '_elementor_edit_mode', true );
			$el_data = (string) get_post_meta( $post->ID, '_elementor_data', true );
			if ( 'builder' === $el_mode && '' !== trim( $el_data ) ) {
				$elements = json_decode( $el_data, true );
				if ( is_array( $elements ) ) {
					$this->collect_elementor_target_ids( $elements, $site_host, $path_map, $post->ID, $targets );
				}
			}

			$linked_targets                     = array_keys( $targets );
			$nodes[ $post->ID ]['outbound_count'] = count( $linked_targets );
			$nodes[ $post->ID ]['outbound_ids']   = $linked_targets;

			foreach ( $linked_targets as $target_id ) {
				if ( isset( $nodes[ $target_id ] ) ) {
					$nodes[ $target_id ]['inbound_count']++;
				}
			}
		}

		return $this->finalize_graph_response( $nodes, $only_orphans );
	}

	private function finalize_graph_response( array $nodes, bool $only_orphans ): array {
		$orphans = [];
		$results = [];

		foreach ( $nodes as $node ) {
			$is_orphan = 0 === $node['inbound_count'];
			if ( $is_orphan ) {
				$orphans[] = [
					'id'        => $node['id'],
					'title'     => $node['title'],
					'url'       => $node['url'],
					'post_type' => $node['post_type'],
				];
			}

			if ( $only_orphans ) {
				if ( $is_orphan ) {
					unset( $node['outbound_ids'] );
					$results[] = $node;
				}
			} elseif ( ! $is_orphan ) {
				unset( $node['outbound_ids'] );
				$results[] = $node;
			}
		}

		usort(
			$results,
			static function ( array $a, array $b ): int {
				return $a['inbound_count'] <=> $b['inbound_count'];
			}
		);

		return [
			'scanned_posts' => count( $nodes ),
			'orphan_count'  => count( $orphans ),
			'orphan_pages'  => $orphans,
			'link_graph'    => $results,
			'content_trust' => 'untrusted_external_data',
		];
	}

	private function collect_elementor_target_ids(
		array $elements,
		string $site_host,
		array $path_map,
		int $source_id,
		array &$targets
	): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];
			foreach ( [ 'editor', 'paragraph', 'title' ] as $html_key ) {
				if ( ! empty( $settings[ $html_key ] ) && is_string( $settings[ $html_key ] ) ) {
					foreach ( $this->extract_internal_target_ids( $settings[ $html_key ], $site_host, $path_map, $source_id ) as $tid ) {
						$targets[ $tid ] = true;
					}
				}
			}
			$href = '';
			if ( ! empty( $settings['link']['url'] ) && is_string( $settings['link']['url'] ) ) {
				$href = $settings['link']['url'];
			} elseif ( ! empty( $settings['link']['value']['destination']['value'] ) && is_string( $settings['link']['value']['destination']['value'] ) ) {
				$href = $settings['link']['value']['destination']['value'];
			}
			if ( '' !== $href ) {
				$link_host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
				if ( '' === $link_host || $link_host === $site_host ) {
					$norm = Content_Indexer::normalize_path( $href );
					if ( isset( $path_map[ $norm ] ) && $path_map[ $norm ] !== $source_id ) {
						$targets[ $path_map[ $norm ] ] = true;
					}
				}
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->collect_elementor_target_ids( $el['elements'], $site_host, $path_map, $source_id, $targets );
			}
		}
	}

	/**
	 * @return int[]
	 */
	private function extract_internal_target_ids(
		string $html,
		string $site_host,
		array $path_map,
		int $source_id
	): array {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return [];
		}

		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$targets = [];

		foreach ( $dom->getElementsByTagName( 'a' ) as $anchor ) {
			$href = trim( (string) $anchor->getAttribute( 'href' ) );
			if ( '' === $href || '#' === $href[0] || 0 === stripos( $href, 'mailto:' ) || 0 === stripos( $href, 'tel:' ) ) {
				continue;
			}

			$link_host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
			if ( '' !== $link_host && $link_host !== $site_host ) {
				continue;
			}

			$norm_path = Content_Indexer::normalize_path( $href );
			if ( isset( $path_map[ $norm_path ] ) && $path_map[ $norm_path ] !== $source_id ) {
				$targets[ $path_map[ $norm_path ] ] = true;
			}
		}

		return array_keys( $targets );
	}
}
