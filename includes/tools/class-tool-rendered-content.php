<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use DOMDocument;
use DOMXPath;
use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Content_Quality_Analyzer;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Rendered_Content {

	private const CACHE_TTL = 600; // 10 minutes

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;

	public function __construct( Guard $guard, SEO_Adapter_Interface $adapter ) {
		$this->guard   = $guard;
		$this->adapter = $adapter;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_rendered_content',
			'Audit the live rendered HTML of a WordPress post/page (via same-site HTTP GET, 10-min transient cache), diff it against raw post_content, detect stored-vs-rendered SEO/schema drift, run Persian/URL normalization checks, or audit citation readiness.',
			[
				'type'       => 'object',
				'required'   => [ 'action', 'post_id' ],
				'properties' => [
					'action'        => [
						'type'        => 'string',
						'enum'        => [ 'audit_page', 'diff_vs_post_content', 'normalize_check', 'audit_citation_readiness', 'audit_stored_vs_rendered', 'audit_readability_and_quality', 'audit_persian_orthography' ],
						'description' => 'Operation to perform.',
					],
					'post_id'       => [
						'type'        => 'integer',
						'description' => 'Target WordPress post or page ID.',
					],
					'force_refresh' => [
						'type'        => 'boolean',
						'description' => 'Bypass 10-minute transient cache for audit_page (default: false).',
					],
					'scope'         => [
						'type'        => 'string',
						'enum'        => [ 'main', 'full' ],
						'default'     => 'main',
						'description' => 'DOM extraction scope: "main" (default, strips header/nav/footer/aside noise) or "full" (entire document).',
					],
					'lang'          => [
						'type'        => 'string',
						'enum'        => [ 'auto', 'fa', 'en', 'mixed' ],
						'default'     => 'auto',
						'description' => 'Language hint for audit_readability_and_quality (default: auto).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
			]
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action        = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';
		$post_id       = (int) ( $args['post_id'] ?? 0 );
		$force_refresh = ! empty( $args['force_refresh'] );
		$scope         = ( isset( $args['scope'] ) && 'full' === $args['scope'] ) ? 'full' : 'main';

		switch ( $action ) {
			case 'audit_page':
				return $this->audit_page( $post_id, $force_refresh, $scope );

			case 'diff_vs_post_content':
				return $this->diff_vs_post_content( $post_id, $force_refresh, $scope );

			case 'normalize_check':
				return $this->normalize_check( $post_id, $force_refresh, $scope );

			case 'audit_citation_readiness':
				return $this->audit_citation_readiness( $post_id, $force_refresh, $scope );

			case 'audit_stored_vs_rendered':
				return $this->audit_stored_vs_rendered( $post_id, $force_refresh, $scope );

			case 'audit_readability_and_quality':
				$lang = isset( $args['lang'] ) && is_string( $args['lang'] ) ? sanitize_key( $args['lang'] ) : 'auto';
				return $this->audit_readability_and_quality( $post_id, $force_refresh, $scope, $lang );

			case 'audit_persian_orthography':
				return $this->audit_persian_orthography( $post_id );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use audit_page, diff_vs_post_content, normalize_check, audit_citation_readiness, audit_stored_vs_rendered, audit_readability_and_quality, or audit_persian_orthography.' );
		}
	}

	/**
	 * Audit Persian orthography and propose lossless HTML-safe fixes for a post.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function audit_persian_orthography( int $post_id ) {
		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$raw_html   = (string) ( $post->post_content ?? '' );
		$plain_text = trim( (string) ( $post->post_title ?? '' ) . "\n" . wp_strip_all_tags( $raw_html ) );
		$audit      = Content_Quality_Analyzer::audit_persian_orthography( $plain_text );
		$fixes      = Content_Quality_Analyzer::propose_persian_orthography_fixes( $raw_html );

		return [
			'post_id'     => $post_id,
			'title'       => (string) ( $post->post_title ?? '' ),
			'orthography' => $audit,
			'fixes'       => $fixes,
		];
	}

	/**
	 * @return array|WP_Error
	 */
	public function audit_page( int $post_id, bool $force_refresh = false, string $scope = 'main' ) {
		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$url = (string) get_permalink( $post->ID );
		if ( ! $this->guard->is_same_site_url( $url ) ) {
			return new WP_Error( 'mcp_ssrf_blocked', 'Permalink host does not match site host.' );
		}

		$scope     = ( 'full' === $scope ) ? 'full' : 'main';
		$cache_key = 'wp_seo_mcp_rnd_' . md5( $post->ID . '|' . (string) $post->post_modified_gmt . '|' . $scope );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$response = wp_safe_remote_get(
			$url,
			[
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => 2097152,
				'user-agent'          => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '1.3.0' ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			return new WP_Error(
				'mcp_unexpected_http_status',
				sprintf( 'Expected HTTP 200 for rendered page, received %d.', $status_code ),
				[ 'http_status' => $status_code ]
			);
		}

		$html = (string) wp_remote_retrieve_body( $response );
		if ( '' === trim( $html ) ) {
			return new WP_Error( 'mcp_empty_rendered_html', 'Rendered HTML response body was empty.' );
		}

		$parsed                  = $this->parse_rendered_html( $html, $url, $status_code, $scope );
		$parsed['post_id']       = $post->ID;
		$parsed['url']           = $url;
		$parsed['cached']        = false;
		$parsed['content_trust'] = 'untrusted_external_data';

		set_transient( $cache_key, $parsed, self::CACHE_TTL );

		return $parsed;
	}

	/**
	 * @return array|WP_Error
	 */
	private function diff_vs_post_content( int $post_id, bool $force_refresh, string $scope = 'main' ) {
		$rendered = $this->audit_page( $post_id, $force_refresh, $scope );
		if ( is_wp_error( $rendered ) ) {
			return $rendered;
		}

		$post        = get_post( $post_id );
		$raw_content = $post ? (string) $post->post_content : '';
		$raw_stats   = $this->analyze_raw_post_content( $raw_content );

		$r_counts = $rendered['headings']['counts'] ?? [];
		$r_h1_h3  = [
			'h1' => (int) ( $r_counts['h1'] ?? 0 ),
			'h2' => (int) ( $r_counts['h2'] ?? 0 ),
			'h3' => (int) ( $r_counts['h3'] ?? 0 ),
		];

		$word_diff = (int) $rendered['word_count'] - $raw_stats['word_count'];
		$link_diff = (int) $rendered['links']['internal_count'] - $raw_stats['internal_links'];

		return [
			'post_id'       => $post_id,
			'rendered'      => [
				'word_count'     => (int) $rendered['word_count'],
				'headings_h1_h3' => $r_h1_h3,
				'internal_links' => (int) $rendered['links']['internal_count'],
			],
			'post_content'  => $raw_stats,
			'diff'          => [
				'word_count_delta'     => $word_diff,
				'internal_links_delta' => $link_diff,
				'h1_delta'             => $r_h1_h3['h1'] - $raw_stats['headings_h1_h3']['h1'],
				'h2_delta'             => $r_h1_h3['h2'] - $raw_stats['headings_h1_h3']['h2'],
				'h3_delta'             => $r_h1_h3['h3'] - $raw_stats['headings_h1_h3']['h3'],
				'sync_warning'         => abs( $word_diff ) > 100 || $r_h1_h3['h1'] !== $raw_stats['headings_h1_h3']['h1'],
			],
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function normalize_check( int $post_id, bool $force_refresh, string $scope = 'main' ) {
		$rendered = $this->audit_page( $post_id, $force_refresh, $scope );
		if ( is_wp_error( $rendered ) ) {
			return $rendered;
		}

		$post     = get_post( $post_id );
		$seo_meta = $this->adapter->get_meta( $post_id );

		$h1_texts = [];
		foreach ( $rendered['headings']['items'] ?? [] as $item ) {
			if ( 'h1' === ( $item['tag'] ?? '' ) ) {
				$h1_texts[] = (string) $item['text'];
			}
		}

		$subjects = [
			'wp_title'           => $post ? (string) $post->post_title : '',
			'post_name'          => $post ? (string) $post->post_name : '',
			'seo_title'          => (string) ( $seo_meta['title'] ?? '' ),
			'seo_description'    => (string) ( $seo_meta['description'] ?? '' ),
			'seo_focus_keyword'  => (string) ( $seo_meta['focus_keyword'] ?? '' ),
			'rendered_h1'        => implode( ' | ', $h1_texts ),
			'rendered_canonical' => (string) ( $rendered['canonical'] ?? '' ),
		];

		$issues = [];
		foreach ( $subjects as $field => $val ) {
			if ( '' === $val ) {
				continue;
			}

			if ( in_array( $field, [ 'post_name', 'rendered_canonical' ], true ) && preg_match( '/%25(?:d8|d9|da|db)/i', $val ) ) {
				$issues[] = [
					'field' => $field,
					'issue' => 'double_percent_encoded',
					'note'  => 'URL/slug appears double percent-encoded (%25d8%25...).',
				];
			}

			$check_val = 'post_name' === $field ? rawurldecode( $val ) : $val;

			if ( preg_match( '/[\x{064A}\x{0643}]/u', $check_val ) ) {
				$issues[] = [
					'field' => $field,
					'issue' => 'arabic_yeh_kaf',
					'note'  => 'Contains Arabic Yeh (ي) or Kaf (ك) instead of Persian ی/ک.',
				];
			}

			if ( preg_match( '/[\x{0660}-\x{0669}]/u', $check_val ) ) {
				$issues[] = [
					'field' => $field,
					'issue' => 'arabic_indic_digits',
					'note'  => 'Contains Arabic-Indic digits (٠-٩) instead of Persian/ASCII digits.',
				];
			}

			if ( preg_match( '/\s\x{200C}|\x{200C}\s/u', $check_val ) ) {
				$issues[] = [
					'field' => $field,
					'issue' => 'space_adjacent_to_zwnj',
					'note'  => 'Contains redundant space adjacent to zero-width non-joiner (نیم‌فاصله).',
				];
			}
		}

		return [
			'post_id'       => $post_id,
			'issues_count'  => count( $issues ),
			'issues'        => $issues,
			'content_trust' => 'untrusted_external_data',
		];
	}

	private function parse_rendered_html( string $html, string $page_url, int $status_code, string $scope = 'main' ): array {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return [
				'http_status'      => $status_code,
				'title'            => '',
				'meta_description' => '',
				'meta_robots'      => '',
				'canonical'        => '',
				'open_graph'       => [],
				'headings'         => [ 'counts' => [ 'h1' => 0, 'h2' => 0, 'h3' => 0, 'h4' => 0, 'h5' => 0, 'h6' => 0 ], 'items' => [] ],
				'word_count'       => 0,
				'links'            => [ 'internal_count' => 0, 'external_count' => 0, 'internal_links' => [] ],
				'images'           => [ 'total_images' => 0, 'missing_alt_count' => 0, 'missing_alt' => [] ],
				'json_ld'          => [ 'types' => [], 'nodes' => [] ],
			];
		}

		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$xpath = new DOMXPath( $dom );

		$title_nodes = $dom->getElementsByTagName( 'title' );
		$title       = $title_nodes->length > 0 ? $this->clean_text( $title_nodes->item( 0 )->textContent ) : '';

		$meta_desc   = '';
		$meta_robots = '';
		$og          = [];

		foreach ( $dom->getElementsByTagName( 'meta' ) as $meta ) {
			$name     = strtolower( trim( (string) $meta->getAttribute( 'name' ) ) );
			$property = strtolower( trim( (string) $meta->getAttribute( 'property' ) ) );
			$content  = trim( (string) $meta->getAttribute( 'content' ) );

			if ( 'description' === $name && '' === $meta_desc ) {
				$meta_desc = $content;
			} elseif ( 'robots' === $name && '' === $meta_robots ) {
				$meta_robots = $content;
			}

			if ( in_array( $property, [ 'og:title', 'og:description', 'og:image', 'og:type' ], true ) ) {
				$og[ $property ] = $content;
			}
		}

		$canonical = '';
		foreach ( $dom->getElementsByTagName( 'link' ) as $link ) {
			$rel = strtolower( trim( (string) $link->getAttribute( 'rel' ) ) );
			if ( 'canonical' === $rel ) {
				$canonical = trim( (string) $link->getAttribute( 'href' ) );
				break;
			}
		}

		$json_ld_types = [];
		$json_ld_nodes = [];
		foreach ( $dom->getElementsByTagName( 'script' ) as $script ) {
			if ( 'application/ld+json' !== strtolower( trim( (string) $script->getAttribute( 'type' ) ) ) ) {
				continue;
			}
			$decoded = json_decode( (string) $script->textContent, true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}
			$items = isset( $decoded['@graph'] ) && is_array( $decoded['@graph'] ) ? $decoded['@graph'] : [ $decoded ];
			foreach ( $items as $node ) {
				if ( ! is_array( $node ) || empty( $node['@type'] ) ) {
					continue;
				}
				$node_types = is_array( $node['@type'] ) ? $node['@type'] : [ $node['@type'] ];
				foreach ( $node_types as $t ) {
					$json_ld_types[] = (string) $t;
				}
				$json_ld_nodes[] = [
					'@type' => $node['@type'],
					'@id'   => (string) ( $node['@id'] ?? '' ),
					'label' => (string) ( $node['name'] ?? $node['headline'] ?? '' ),
				];
			}
		}

		if ( 'main' === $scope ) {
			$main = Main_Content_Extractor::extract( $html, 'main', 80, 30 );

			$heading_counts = [
				'h1' => (int) ( $main['headings']['h1_count'] ?? 0 ),
				'h2' => (int) ( $main['headings']['h2_count'] ?? 0 ),
				'h3' => (int) ( $main['headings']['h3_count'] ?? 0 ),
				'h4' => (int) ( $main['headings']['h4_count'] ?? 0 ),
				'h5' => (int) ( $main['headings']['h5_count'] ?? 0 ),
				'h6' => (int) ( $main['headings']['h6_count'] ?? 0 ),
			];
			$heading_items = [];
			if ( ! empty( $main['headings']['ordered'] ) && is_array( $main['headings']['ordered'] ) ) {
				foreach ( $main['headings']['ordered'] as $ordered_item ) {
					if ( is_array( $ordered_item ) && isset( $ordered_item['tag'], $ordered_item['text'] ) ) {
						$heading_items[] = [
							'tag'  => (string) $ordered_item['tag'],
							'text' => (string) $ordered_item['text'],
						];
					}
				}
			} else {
				foreach ( [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ] as $htag ) {
					foreach ( (array) ( $main['headings'][ $htag ] ?? [] ) as $htext ) {
						$heading_items[] = [ 'tag' => $htag, 'text' => (string) $htext ];
					}
				}
			}

			$internal_links = [];
			foreach ( (array) ( $main['links']['internal_samples'] ?? [] ) as $sample ) {
				$internal_links[] = [
					'href'   => (string) ( $sample['path'] ?? '' ),
					'anchor' => (string) ( $sample['anchor'] ?? '' ),
					'rel'    => (string) ( $sample['rel'] ?? '' ),
				];
			}

			$missing_alt = [];
			foreach ( (array) ( $main['images']['missing_alt_samples'] ?? [] ) as $src ) {
				$missing_alt[] = [ 'src' => (string) $src ];
			}

			return [
				'http_status'       => $status_code,
				'scope'             => 'main',
				'container_matched' => $main['container_matched'] ?? 'body',
				'title'             => $title,
				'meta_description'  => $meta_desc,
				'meta_robots'       => $meta_robots,
				'canonical'         => $canonical,
				'open_graph'        => $og,
				'headings'          => [
					'counts' => $heading_counts,
					'items'  => $heading_items,
				],
				'word_count'        => (int) ( $main['word_count'] ?? 0 ),
				'plain_text'        => $this->extract_rendered_plain_text( $html, 'main' ),
				'links'             => [
					'internal_count' => (int) ( $main['links']['internal_count'] ?? 0 ),
					'external_count' => (int) ( $main['links']['external_count'] ?? 0 ),
					'internal_links' => $internal_links,
				],
				'images'            => [
					'total_images'      => (int) ( $main['images']['total'] ?? 0 ),
					'missing_alt_count' => (int) ( $main['images']['missing_alt_count'] ?? 0 ),
					'missing_alt'       => $missing_alt,
				],
				'json_ld'           => [
					'types' => array_values( array_unique( $json_ld_types ) ),
					'nodes' => $json_ld_nodes,
				],
			];
		}

		$heading_items  = [];
		$heading_counts = [ 'h1' => 0, 'h2' => 0, 'h3' => 0, 'h4' => 0, 'h5' => 0, 'h6' => 0 ];
		foreach ( $xpath->query( '//h1|//h2|//h3|//h4|//h5|//h6' ) ?: [] as $node ) {
			$tag = strtolower( $node->nodeName );
			if ( isset( $heading_counts[ $tag ] ) ) {
				$heading_counts[ $tag ]++;
				$heading_items[] = [
					'tag'  => $tag,
					'text' => $this->clean_text( $node->textContent ),
				];
			}
		}

		$site_host      = strtolower( (string) wp_parse_url( $page_url, PHP_URL_HOST ) );
		$internal_count = 0;
		$external_count = 0;
		$internal_seen  = [];
		$internal_links = [];

		foreach ( $dom->getElementsByTagName( 'a' ) as $anchor ) {
			$href = trim( (string) $anchor->getAttribute( 'href' ) );
			if ( '' === $href || '#' === $href[0] || 0 === stripos( $href, 'mailto:' ) || 0 === stripos( $href, 'tel:' ) || 0 === stripos( $href, 'javascript:' ) ) {
				continue;
			}

			$host        = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
			$is_internal = ( '' === $host || $host === $site_host );

			if ( $is_internal ) {
				$internal_count++;
				if ( ! isset( $internal_seen[ $href ] ) && count( $internal_links ) < 80 ) {
					$internal_seen[ $href ] = true;
					$internal_links[]       = [
						'href'   => $href,
						'anchor' => $this->clean_text( $anchor->textContent ),
						'rel'    => trim( (string) $anchor->getAttribute( 'rel' ) ),
					];
				}
			} else {
				$external_count++;
			}
		}

		$total_images  = 0;
		$missing_alt   = [];
		$missing_count = 0;
		foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
			$total_images++;
			$alt = trim( (string) $img->getAttribute( 'alt' ) );
			if ( '' === $alt ) {
				$missing_count++;
				if ( count( $missing_alt ) < 30 ) {
					$src           = (string) ( $img->getAttribute( 'src' ) ?: $img->getAttribute( 'data-src' ) );
					$missing_alt[] = [ 'src' => $src ];
				}
			}
		}

		// Strip script, style, noscript, svg before counting visible words
		foreach ( $xpath->query( '//script|//style|//noscript|//svg' ) ?: [] as $noise ) {
			if ( $noise->parentNode ) {
				$noise->parentNode->removeChild( $noise );
			}
		}
		$body_nodes = $dom->getElementsByTagName( 'body' );
		$body_text  = $body_nodes->length > 0 ? $this->clean_text( $body_nodes->item( 0 )->textContent ) : '';
		$words      = '' === $body_text ? [] : preg_split( '/\s+/u', $body_text, -1, PREG_SPLIT_NO_EMPTY );

		return [
			'http_status'      => $status_code,
			'title'            => $title,
			'meta_description' => $meta_desc,
			'meta_robots'      => $meta_robots,
			'canonical'        => $canonical,
			'open_graph'       => $og,
			'headings'         => [
				'counts' => $heading_counts,
				'items'  => $heading_items,
			],
			'word_count'       => is_array( $words ) ? count( $words ) : 0,
			'plain_text'       => $this->extract_rendered_plain_text( $html, 'full' ),
			'links'            => [
				'internal_count' => $internal_count,
				'external_count' => $external_count,
				'internal_links' => $internal_links,
			],
			'images'           => [
				'total_images'      => $total_images,
				'missing_alt_count' => $missing_count,
				'missing_alt'       => $missing_alt,
			],
			'json_ld'          => [
				'types' => array_values( array_unique( $json_ld_types ) ),
				'nodes' => $json_ld_nodes,
			],
		];
	}

	private function analyze_raw_post_content( string $raw_content ): array {
		$plain = trim( wp_strip_all_tags( strip_shortcodes( $raw_content ) ) );
		$words = '' === $plain ? [] : preg_split( '/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY );

		$h_counts       = [ 'h1' => 0, 'h2' => 0, 'h3' => 0 ];
		$internal_links = 0;
		$site_host      = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		if ( '' !== trim( $raw_content ) && class_exists( 'DOMDocument' ) ) {
			$dom      = new DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $raw_content . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			foreach ( [ 'h1', 'h2', 'h3' ] as $tag ) {
				$h_counts[ $tag ] = $dom->getElementsByTagName( $tag )->length;
			}
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$href = trim( (string) $a->getAttribute( 'href' ) );
				$host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
				if ( '' !== $href && '#' !== $href[0] && ( '' === $host || $host === $site_host ) ) {
					$internal_links++;
				}
			}
		}

		return [
			'word_count'     => is_array( $words ) ? count( $words ) : 0,
			'headings_h1_h3' => $h_counts,
			'internal_links' => $internal_links,
		];
	}

	private function clean_text( string $text ): string {
		return trim( preg_replace( '/\s+/u', ' ', $text ) ?? '' );
	}

	/**
	 * ممیزی آمادگی استناد AI (Citation-Readiness) روی HTML رندرشده صفحه.
	 *
	 * @return array|WP_Error
	 */
	public function audit_citation_readiness( int $post_id, bool $force_refresh = false, string $scope = 'main' ) {
		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$url = (string) get_permalink( $post->ID );
		if ( ! $this->guard->is_same_site_url( $url ) ) {
			return new WP_Error( 'mcp_ssrf_blocked', 'Permalink host does not match site host.' );
		}

		$scope     = ( 'full' === $scope ) ? 'full' : 'main';
		$cache_key = 'wp_seo_mcp_cit_' . md5( $post->ID . '|' . (string) $post->post_modified_gmt . '|' . $scope );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$response = wp_safe_remote_get(
			$url,
			[
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => 2097152,
				'user-agent'          => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '2.1.0' ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			return new WP_Error(
				'mcp_unexpected_http_status',
				sprintf( 'Expected HTTP 200 for rendered page, received %d.', $status_code ),
				[ 'http_status' => $status_code ]
			);
		}

		$html = (string) wp_remote_retrieve_body( $response );
		if ( '' === trim( $html ) ) {
			return new WP_Error( 'mcp_empty_rendered_html', 'Rendered HTML response body was empty.' );
		}

		$parsed     = $this->parse_rendered_html( $html, $url, $status_code, $scope );
		$json_types = (array) ( $parsed['json_ld']['types'] ?? [] );
		$context    = [
			'post_modified_gmt'    => (string) ( $post->post_modified_gmt ?? '' ),
			'post_date_gmt'        => (string) ( $post->post_date_gmt ?? '' ),
			'meta_robots'          => (string) ( $parsed['meta_robots'] ?? '' ),
			'is_noindex'           => in_array( 'noindex', $this->adapter->get_robots( $post->ID ), true ),
			'images_total'         => (int) ( $parsed['images']['total_images'] ?? 0 ),
			'images_missing_alt'   => (int) ( $parsed['images']['missing_alt_count'] ?? 0 ),
			'internal_links_count' => (int) ( $parsed['links']['internal_count'] ?? 0 ),
			'external_links_count' => (int) ( $parsed['links']['external_count'] ?? 0 ),
		];
		$analysis   = Main_Content_Extractor::analyze_citation_readiness( $html, $json_types, $scope, $context );

		$is_elementor  = '' !== trim( (string) get_post_meta( $post->ID, '_elementor_data', true ) );
		$findings      = [];
		if ( (int) $analysis['score'] < 65 ) {
			$findings[] = Finding_Formatter::make(
				'citation-readiness-low-' . $post->ID,
				'low_ai_citation_readiness',
				(int) $analysis['score'] < 40 ? 'high' : 'medium',
				0.85,
				[ $url ],
				[
					'advisory_only' => true,
					'score'         => $analysis['score'],
					'grade'         => $analysis['grade'],
					'subscores'     => $analysis['subscores'],
					'signals'       => $analysis['signals'],
				],
				[
					'tool'    => $is_elementor ? 'edit_elementor_text' : 'edit_gutenberg_blocks',
					'summary' => 'Improve weak subscores (semantic headings, direct answer paragraphs, structured lists/accordions/tables, entity schema, or freshness).',
					'params'  => [ 'post_id' => $post->ID ],
				],
				false
			);
		}

		$result = [
			'action'           => 'audit_citation_readiness',
			'advisory_only'    => true,
			'methodology_note' => $analysis['methodology_note'],
			'post_id'          => $post->ID,
			'url'              => $url,
			'scope'            => $scope,
			'cached'           => false,
			'score'            => $analysis['score'],
			'grade'            => $analysis['grade'],
			'breakdown'        => $analysis['breakdown'],
			'subscores'        => $analysis['subscores'],
			'signals'          => $analysis['signals'],
			'recommendations'  => $analysis['recommendations'],
			'findings_count'   => count( $findings ),
			'findings'         => $findings,
			'content_trust'    => 'untrusted_external_data',
		];

		set_transient( $cache_key, $result, self::CACHE_TTL );
		return $result;
	}

	/**
	 * تشخیص تضاد بین متا، کنونیکال، روبوتز، کارت OG و اسکیمای ذخیره‌شده در آداپتور سئو با خروجی واقعی HTML زنده.
	 *
	 * @return array|WP_Error
	 */
	public function audit_stored_vs_rendered( int $post_id, bool $force_refresh = false, string $scope = 'main' ) {
		$rendered = $this->audit_page( $post_id, $force_refresh, $scope );
		if ( is_wp_error( $rendered ) ) {
			return $rendered;
		}

		$url         = (string) ( $rendered['url'] ?? get_permalink( $post_id ) );
		$stored_meta = $this->adapter->get_meta( $post_id );
		$stored_rob  = $this->adapter->get_robots( $post_id );
		$stored_soc  = $this->adapter->get_social( $post_id );
		$overrides   = class_exists( Schema_Runtime::class ) ? Schema_Runtime::get_overrides( $post_id ) : [ 'disabled_types' => [], 'entities' => [] ];

		$drifts   = [];
		$findings = [];

		$add_drift = static function (
			string $code,
			string $field,
			string $severity,
			$stored_val,
			$rendered_val,
			string $note,
			string $recommended_tool
		) use ( &$drifts, &$findings, $post_id, $url ): void {
			$drifts[]   = [
				'code'     => $code,
				'field'    => $field,
				'severity' => $severity,
				'stored'   => $stored_val,
				'rendered' => $rendered_val,
				'note'     => $note,
			];
			$findings[] = Finding_Formatter::make(
				'drift-' . $post_id . '-' . sanitize_key( $code ),
				$code,
				$severity,
				0.9,
				[ $url ],
				[
					'post_id'  => $post_id,
					'field'    => $field,
					'stored'   => $stored_val,
					'rendered' => $rendered_val,
					'note'     => $note,
				],
				[
					'tool'    => $recommended_tool,
					'summary' => $note,
					'params'  => [ 'post_id' => $post_id ],
				],
				false
			);
		};

		// ۱. عنوان سئو (رد شدن از متغیرهای قالب مثل %title% یا %%title%%).
		$stored_title   = $this->clean_text( (string) ( $stored_meta['title'] ?? '' ) );
		$rendered_title = $this->clean_text( (string) ( $rendered['title'] ?? '' ) );
		if ( '' !== $stored_title && ! $this->has_template_variables( $stored_title ) ) {
			$st_norm = Path_Normalizer::normalize_persian_and_latin( html_entity_decode( $stored_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$rn_norm = Path_Normalizer::normalize_persian_and_latin( html_entity_decode( $rendered_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' === $rn_norm || ( $st_norm !== $rn_norm && false === strpos( $rn_norm, $st_norm ) ) ) {
				$add_drift(
					'seo_title_drift',
					'title',
					'' === $rn_norm ? 'high' : 'medium',
					$stored_title,
					$rendered_title,
					'Live rendered <title> differs from stored SEO adapter title (possible stale page cache, theme override, or conflicting SEO plugin).',
					'audit_site_health'
				);
			}
		}

		// ۲. توضیحات متا.
		$stored_desc   = $this->clean_text( (string) ( $stored_meta['description'] ?? '' ) );
		$rendered_desc = $this->clean_text( (string) ( $rendered['meta_description'] ?? '' ) );
		if ( '' !== $stored_desc && ! $this->has_template_variables( $stored_desc ) ) {
			$sd_norm = Path_Normalizer::normalize_persian_and_latin( html_entity_decode( $stored_desc, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$rd_norm = Path_Normalizer::normalize_persian_and_latin( html_entity_decode( $rendered_desc, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( $sd_norm !== $rd_norm ) {
				$add_drift(
					'meta_description_drift',
					'description',
					'' === $rd_norm ? 'high' : 'medium',
					$stored_desc,
					$rendered_desc,
					'Live rendered <meta name="description"> differs from stored SEO adapter description.',
					'update_seo_metadata'
				);
			}
		}

		// ۳. کنونیکال سفارشی.
		$stored_can   = trim( (string) ( $stored_meta['canonical'] ?? '' ) );
		$rendered_can = trim( (string) ( $rendered['canonical'] ?? '' ) );
		if ( '' !== $stored_can ) {
			if ( '' === $rendered_can || Path_Normalizer::normalize_url( $stored_can ) !== Path_Normalizer::normalize_url( $rendered_can ) ) {
				$add_drift(
					'canonical_drift',
					'canonical',
					'high',
					$stored_can,
					$rendered_can,
					'Live rendered <link rel="canonical"> does not match stored custom canonical URL.',
					'audit_indexability_conflicts'
				);
			}
		}

		// ۴. دستورات روبوتز (noindex / nofollow).
		$rendered_rob_raw    = strtolower( (string) ( $rendered['meta_robots'] ?? '' ) );
		$rendered_rob_tokens = array_values( array_filter( array_map( 'trim', explode( ',', $rendered_rob_raw ) ) ) );
		$stored_noindex      = in_array( 'noindex', $stored_rob, true );
		$rendered_noindex    = in_array( 'noindex', $rendered_rob_tokens, true );
		if ( $stored_noindex !== $rendered_noindex ) {
			$add_drift(
				'robots_noindex_drift',
				'robots',
				'critical',
				$stored_rob,
				$rendered_rob_tokens,
				'Critical indexability drift: stored noindex directive does not match live rendered <meta name="robots">.',
				'manage_seo_controls'
			);
		}
		$stored_nofollow   = in_array( 'nofollow', $stored_rob, true );
		$rendered_nofollow = in_array( 'nofollow', $rendered_rob_tokens, true );
		if ( $stored_nofollow !== $rendered_nofollow ) {
			$add_drift(
				'robots_nofollow_drift',
				'robots',
				'medium',
				$stored_rob,
				$rendered_rob_tokens,
				'Stored nofollow directive differs from live rendered <meta name="robots">.',
				'manage_seo_controls'
			);
		}

		// ۵. کارت‌های Open Graph.
		$rendered_og = is_array( $rendered['open_graph'] ?? null ) ? $rendered['open_graph'] : [];
		foreach ( [ 'og_title' => 'og:title', 'og_description' => 'og:description' ] as $sk => $rk ) {
			$sv = $this->clean_text( (string) ( $stored_soc[ $sk ] ?? '' ) );
			$rv = $this->clean_text( (string) ( $rendered_og[ $rk ] ?? '' ) );
			if ( '' !== $sv && ! $this->has_template_variables( $sv ) ) {
				$sn = Path_Normalizer::normalize_persian_and_latin( html_entity_decode( $sv, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$rn = Path_Normalizer::normalize_persian_and_latin( html_entity_decode( $rv, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( $sn !== $rn ) {
					$add_drift(
						$sk . '_drift',
						$rk,
						'medium',
						$sv,
						$rv,
						sprintf( 'Live rendered %s differs from stored social metadata.', $rk ),
						'manage_seo_controls'
					);
				}
			}
		}

		// ۶. گراف اسکیما: بررسی اعمال‌شدن disable_entity و upsert_entity و کشف اسکیماهای تکراری.
		$rendered_types_lc = array_map( 'strtolower', (array) ( $rendered['json_ld']['types'] ?? [] ) );
		foreach ( (array) ( $overrides['disabled_types'] ?? [] ) as $disabled_type ) {
			$dt = trim( (string) $disabled_type );
			if ( '' !== $dt && in_array( strtolower( $dt ), $rendered_types_lc, true ) ) {
				$add_drift(
					'schema_disable_not_effective',
					'json_ld',
					'high',
					[ 'disabled_type' => $dt ],
					$rendered['json_ld']['types'] ?? [],
					sprintf( 'Schema type "%s" is marked disabled in MCP overrides but still appears in live rendered JSON-LD (check page cache or theme/plugin output).', $dt ),
					'manage_schema_graph'
				);
			}
		}
		foreach ( (array) ( $overrides['entities'] ?? [] ) as $ek => $ent ) {
			$etype = is_array( $ent ) && ! empty( $ent['@type'] ) && is_string( $ent['@type'] ) ? trim( $ent['@type'] ) : '';
			if ( '' !== $etype && ! in_array( strtolower( $etype ), $rendered_types_lc, true ) ) {
				$add_drift(
					'schema_override_not_rendered',
					'json_ld',
					'high',
					[ 'entity_key' => (string) $ek, 'schema_type' => $etype ],
					$rendered['json_ld']['types'] ?? [],
					sprintf( 'MCP schema override "%s" (%s) is saved in post meta but missing from live rendered JSON-LD.', (string) $ek, $etype ),
					'manage_schema_graph'
				);
			}
		}

		// تشخیص اسکیماهای تکراری در خروجی رندر (نشانه‌ای از تداخل دو افزونه سئو یا قالب).
		$singleton_types = [ 'article', 'blogposting', 'newsarticle', 'faqpage', 'product', 'website', 'webpage' ];
		$node_type_freq  = [];
		foreach ( (array) ( $rendered['json_ld']['nodes'] ?? [] ) as $node ) {
			if ( ! is_array( $node ) || empty( $node['@type'] ) ) {
				continue;
			}
			foreach ( (array) $node['@type'] as $nt ) {
				$nt_lc = strtolower( trim( (string) $nt ) );
				if ( in_array( $nt_lc, $singleton_types, true ) ) {
					$node_type_freq[ $nt_lc ] = ( $node_type_freq[ $nt_lc ] ?? 0 ) + 1;
				}
			}
		}
		$duplicate_schema_types = [];
		foreach ( $node_type_freq as $nt_lc => $cnt ) {
			if ( $cnt > 1 ) {
				$duplicate_schema_types[ $nt_lc ] = $cnt;
				$add_drift(
					'duplicate_rendered_schema_' . $nt_lc,
					'json_ld',
					'high',
					'single_expected',
					[ 'type' => $nt_lc, 'count' => $cnt ],
					sprintf( 'Duplicate JSON-LD "%s" nodes (%d instances) detected in live HTML — likely conflicting SEO plugins or theme schema output.', $nt_lc, $cnt ),
					'audit_site_health'
				);
			}
		}

		return [
			'action'                 => 'audit_stored_vs_rendered',
			'post_id'                => $post_id,
			'url'                    => $url,
			'seo_provider'           => $this->adapter->get_provider_name(),
			'in_sync'                => empty( $drifts ),
			'drift_count'            => count( $drifts ),
			'drifts'                 => $drifts,
			'duplicate_schema_types' => $duplicate_schema_types,
			'findings_count'         => count( $findings ),
			'findings'               => $findings,
			'content_trust'          => 'untrusted_external_data',
		];
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	private function audit_readability_and_quality( int $post_id, bool $force_refresh = false, string $scope = 'main', string $lang = 'auto' ) {
		$rendered = $this->audit_page( $post_id, $force_refresh, $scope );
		if ( is_wp_error( $rendered ) ) {
			return $rendered;
		}

		$post     = get_post( $post_id );
		$seo_meta = $this->adapter->get_meta( $post_id );
		if ( ! is_array( $seo_meta ) ) {
			$seo_meta = [];
		}

		if ( empty( $rendered['plain_text'] ) && $post instanceof \WP_Post ) {
			$raw_html = (string) $post->post_content;
			$with_nl  = (string) preg_replace( '#<(?:br\s*/?|/(?:p|div|li|h[1-6]|blockquote))>#i', "\n\n", $raw_html );
			$text     = html_entity_decode( wp_strip_all_tags( $with_nl ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$text     = (string) preg_replace( "/[ \t]+/u", ' ', $text );
			$text     = (string) preg_replace( "/\n{3,}/", "\n\n", $text );
			$rendered['plain_text'] = trim( $text );
		}

		$analysis                  = Content_Quality_Analyzer::analyze( $rendered, $seo_meta, $lang );
		$analysis['action']        = 'audit_readability_and_quality';
		$analysis['scope']         = $scope;
		$analysis['content_trust'] = 'untrusted_external_data';

		return $analysis;
	}

	private function extract_rendered_plain_text( string $html, string $scope = 'main' ): string {
		if ( '' === trim( $html ) ) {
			return '';
		}

		$target_html = $html;
		if ( 'main' === $scope && class_exists( 'DOMDocument' ) && class_exists( 'DOMXPath' ) ) {
			$dom      = new DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			$xpath = new DOMXPath( $dom );
			$root  = null;
			foreach ( [
				'//main',
				'//*[@role="main"]',
				'//article',
				'//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]',
				'//*[contains(concat(" ", normalize-space(@class), " "), " elementor-location-single ")]',
			] as $expr ) {
				$nodes = $xpath->query( $expr );
				if ( $nodes && $nodes->length > 0 ) {
					$root = $nodes->item( 0 );
					break;
				}
			}
			if ( null === $root ) {
				$bodies = $xpath->query( '//body' );
				$root   = ( $bodies && $bodies->length > 0 ) ? $bodies->item( 0 ) : $dom->documentElement;
			}
			if ( $root ) {
				$noise = $xpath->query( './/head | .//title | .//script | .//style | .//noscript | .//template | .//svg | .//iframe | .//header | .//nav | .//footer | .//aside', $root );
				if ( $noise ) {
					$rm = [];
					foreach ( $noise as $n ) {
						if ( $n !== $root ) {
							$rm[] = $n;
						}
					}
					foreach ( $rm as $n ) {
						if ( null !== $n->parentNode ) {
							$n->parentNode->removeChild( $n );
						}
					}
				}
				$saved = $dom->saveHTML( $root );
				if ( is_string( $saved ) && '' !== $saved ) {
					$target_html = $saved;
				}
			}
		} else {
			$target_html = (string) preg_replace( '#<(head|title|script|style|noscript|template|svg|iframe)\b[^>]*>.*?</\1>#is', ' ', $target_html );
		}

		$with_nl = (string) preg_replace( '#<(?:br\s*/?|/(?:p|li|blockquote|h[1-6]|div))>#i', "\n\n", $target_html );
		$text    = html_entity_decode( wp_strip_all_tags( $with_nl ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text    = (string) preg_replace( "/[ \t\r]+/u", ' ', $text );
		$text    = (string) preg_replace( "/ *\n */u", "\n", $text );
		$text    = (string) preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( $text );
	}

	private function has_template_variables( string $value ): bool {
		return (bool) preg_match( '/%[a-zA-Z0-9_\-]+%|%%[a-zA-Z0-9_\-]+%%|#(?:post_title|site_title|separator_sa)/', $value );
	}
}
