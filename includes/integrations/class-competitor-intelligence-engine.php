<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use DOMDocument;
use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Competitor_Intelligence_Engine {

	public const CACHE_TTL               = 86400; // 24 hours
	public const DEFAULT_TIME_BUDGET_SEC = 8.0;
	public const MAX_COMPETITORS         = 3;
	public const MAX_REDIRECTS           = 3;
	public const MAX_RESPONSE_BYTES      = 1572864; // 1.5 MB
	public const REQUEST_TIMEOUT_SEC     = 5;

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private ?Tool_Rendered_Content $rendered_tool;

	public function __construct(
		Guard $guard,
		SEO_Adapter_Interface $adapter,
		?Tool_Rendered_Content $rendered_tool = null
	) {
		$this->guard         = $guard;
		$this->adapter       = $adapter;
		$this->rendered_tool = $rendered_tool;
	}

	/**
	 * Safely fetch and inspect a single external competitor URL (SSRF-hardened, 24h cached).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function inspect_url( string $url, bool $force_refresh = false ) {
		$clean_url = trim( $url );
		if ( '' === $clean_url || ! Webhook_Dispatcher::is_safe_public_url( $clean_url, true ) ) {
			return new WP_Error(
				'mcp_ssrf_blocked',
				'Competitor URL must be a valid public HTTPS URL (localhost, private/reserved IPs, and non-HTTPS schemes are blocked).'
			);
		}

		$cache_key = 'wp_seo_mcp_comp_' . substr( hash( 'sha256', $clean_url ), 0, 24 );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$cached['cached']        = true;
				$cached['content_trust'] = 'untrusted_external_data';
				return $cached;
			}
		}

		$fetched = $this->safe_fetch_with_redirects( $clean_url );
		if ( is_wp_error( $fetched ) ) {
			return $fetched;
		}

		$status_code = (int) ( $fetched['code'] ?? 0 );
		$body        = (string) ( $fetched['body'] ?? '' );
		$final_url   = (string) ( $fetched['final_url'] ?? $clean_url );

		if ( $this->is_waf_blocked( $status_code, $body ) ) {
			$res = [
				'url'           => $clean_url,
				'final_url'     => $final_url,
				'http_status'   => $status_code,
				'fetch_status'  => 'blocked_by_waf',
				'cached'        => false,
				'word_count'    => null,
				'title'         => '',
				'headings'      => [ 'counts' => [], 'items' => [] ],
				'schema_types'  => [],
				'content_trust' => 'untrusted_external_data',
			];
			set_transient( $cache_key, $res, 3600 );
			return $res;
		}

		if ( $status_code < 200 || $status_code >= 300 || '' === trim( $body ) ) {
			return [
				'url'           => $clean_url,
				'final_url'     => $final_url,
				'http_status'   => $status_code,
				'fetch_status'  => 'http_error',
				'cached'        => false,
				'word_count'    => null,
				'title'         => '',
				'headings'      => [ 'counts' => [], 'items' => [] ],
				'schema_types'  => [],
				'content_trust' => 'untrusted_external_data',
			];
		}

		$extracted = $this->extract_competitor_structure( $body, $final_url );
		if ( $this->is_js_rendered_shell( $body, (int) ( $extracted['word_count'] ?? 0 ) ) ) {
			$res = [
				'url'           => $clean_url,
				'final_url'     => $final_url,
				'http_status'   => $status_code,
				'fetch_status'  => 'js_rendered_shell',
				'cached'        => false,
				'word_count'    => null,
				'title'         => (string) ( $extracted['title'] ?? '' ),
				'headings'      => [ 'counts' => [], 'items' => [] ],
				'schema_types'  => (array) ( $extracted['schema_types'] ?? [] ),
				'content_trust' => 'untrusted_external_data',
			];
			set_transient( $cache_key, $res, 3600 );
			return $res;
		}

		$res = array_merge(
			[
				'url'          => $clean_url,
				'final_url'    => $final_url,
				'http_status'  => $status_code,
				'fetch_status' => 'ok',
				'cached'       => false,
			],
			$extracted,
			[ 'content_trust' => 'untrusted_external_data' ]
		);

		set_transient( $cache_key, $res, self::CACHE_TTL );
		return $res;
	}

	/**
	 * Compare an internal WordPress post against 1..3 external competitor URLs.
	 *
	 * @param string[] $competitor_urls
	 * @return array<string, mixed>|WP_Error
	 */
	public function compare_with_post(
		int $post_id,
		array $competitor_urls,
		bool $force_refresh = false,
		float $time_budget_sec = self::DEFAULT_TIME_BUDGET_SEC
	) {
		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$clean_urls = [];
		foreach ( $competitor_urls as $u ) {
			if ( is_string( $u ) && '' !== trim( $u ) ) {
				$trimmed = trim( $u );
				if ( ! in_array( $trimmed, $clean_urls, true ) ) {
					$clean_urls[] = $trimmed;
				}
			}
		}
		if ( empty( $clean_urls ) ) {
			return new WP_Error( 'mcp_missing_competitor_urls', 'At least 1 competitor URL (max 3) is required.' );
		}
		if ( count( $clean_urls ) > self::MAX_COMPETITORS ) {
			$clean_urls = array_slice( $clean_urls, 0, self::MAX_COMPETITORS );
		}

		$started_at      = microtime( true );
		$time_budget_sec = max( 0.05, min( 20.0, $time_budget_sec ) );

		$self_summary = $this->build_self_summary( $post_id, $force_refresh );
		if ( is_wp_error( $self_summary ) ) {
			return $self_summary;
		}

		$competitors      = [];
		$budget_exhausted = false;

		foreach ( $clean_urls as $comp_url ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exhausted = true;
				break;
			}

			$inspected = $this->inspect_url( $comp_url, $force_refresh );
			if ( is_wp_error( $inspected ) ) {
				$competitors[] = [
					'url'          => $comp_url,
					'fetch_status' => 'error',
					'error_code'   => $inspected->get_error_code(),
					'error'        => $inspected->get_error_message(),
				];
				continue;
			}

			$competitors[] = $inspected;
		}

		$gaps       = $this->compute_gaps( $self_summary, $competitors );
		$findings   = $this->build_gap_findings( $post_id, (string) ( $self_summary['url'] ?? '' ), $gaps );
		$next_steps = [
			[
				'step'    => 1,
				'tool'    => 'inspect_editable_surfaces',
				'purpose' => 'Locate Gutenberg blocks or Elementor widgets to add missing subheadings and sections.',
				'params'  => [ 'post_id' => $post_id ],
			],
			[
				'step'    => 2,
				'tool'    => 'manage_schema_graph',
				'purpose' => 'Inspect or add missing JSON-LD schema types (e.g., FAQPage, HowTo) identified in competitor gaps.',
				'params'  => [ 'post_id' => $post_id ],
			],
			[
				'step'    => 3,
				'tool'    => 'compile_optimization_bundle',
				'purpose' => 'Lint and stage content, heading, and schema improvements atomically.',
				'params'  => [ 'action' => 'lint_bundle' ],
			],
		];

		return [
			'action'                 => 'compare_with_post',
			'post_id'                => $post_id,
			'self_summary'           => $self_summary,
			'competitors'            => $competitors,
			'gaps'                   => $gaps,
			'findings'               => $findings,
			'recommended_next_steps' => $next_steps,
			'budget_exhausted'       => $budget_exhausted,
			'content_trust'          => 'untrusted_external_data',
		];
	}

	/**
	 * @return array{code: int, body: string, final_url: string}|WP_Error
	 */
	private function safe_fetch_with_redirects( string $url ) {
		$current_url = $url;

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$resolved = Webhook_Dispatcher::resolve_safe_public_url( $current_url, true );
			if ( null === $resolved ) {
				return new WP_Error(
					'mcp_ssrf_blocked',
					sprintf( 'Redirect target "%s" failed SSRF public-HTTPS validation.', $current_url )
				);
			}

			$filtered = apply_filters( 'wp_seo_mcp_competitor_fetch_response', null, $current_url );
			if ( is_wp_error( $filtered ) ) {
				return $filtered;
			}

			if ( is_array( $filtered ) ) {
				$code    = (int) ( $filtered['code'] ?? 200 );
				$headers = array_change_key_case( (array) ( $filtered['headers'] ?? [] ), CASE_LOWER );
				$body    = (string) ( $filtered['body'] ?? '' );
			} else {
				$resp = Webhook_Dispatcher::execute_with_pinned_dns(
					$resolved,
					static fn() => wp_remote_get(
						$current_url,
						[
							'timeout'             => self::REQUEST_TIMEOUT_SEC,
							'redirection'         => 0,
							'limit_response_size' => self::MAX_RESPONSE_BYTES,
							'user-agent'          => 'WP-SEO-MCP/' . ( defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '4.1.0' ),
						]
					)
				);
				if ( is_wp_error( $resp ) ) {
					return $resp;
				}
				$code        = (int) wp_remote_retrieve_response_code( $resp );
				$raw_headers = wp_remote_retrieve_headers( $resp );
				$headers     = is_array( $raw_headers ) ? array_change_key_case( $raw_headers, CASE_LOWER ) : [];
				if ( $raw_headers instanceof \Traversable ) {
					$headers = [];
					foreach ( $raw_headers as $hk => $hv ) {
						$headers[ strtolower( (string) $hk ) ] = $hv;
					}
				}
				$body = (string) wp_remote_retrieve_body( $resp );
			}

			if ( in_array( $code, [ 301, 302, 303, 307, 308 ], true ) ) {
				$location = trim( (string) ( $headers['location'] ?? '' ) );
				if ( '' === $location ) {
					return new WP_Error( 'mcp_invalid_redirect', 'Redirect response missing Location header.' );
				}
				$next_url = $this->resolve_redirect_url( $current_url, $location );
				if ( ! Webhook_Dispatcher::is_safe_public_url( $next_url, true ) ) {
					return new WP_Error(
						'mcp_ssrf_blocked',
						sprintf( 'Redirect target "%s" blocked by SSRF guard.', $next_url )
					);
				}
				$current_url = $next_url;
				continue;
			}

			return [
				'code'      => $code,
				'body'      => $body,
				'final_url' => $current_url,
			];
		}

		return new WP_Error( 'mcp_too_many_redirects', 'Exceeded maximum allowed redirects (3).' );
	}

	private function resolve_redirect_url( string $base_url, string $location ): string {
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$parts = wp_parse_url( $base_url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $location;
		}
		if ( str_starts_with( $location, '//' ) ) {
			return $parts['scheme'] . ':' . $location;
		}
		$origin = $parts['scheme'] . '://' . $parts['host'];
		if ( ! empty( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}
		if ( str_starts_with( $location, '/' ) ) {
			return $origin . $location;
		}
		return $origin . '/' . ltrim( $location, '/' );
	}

	private function is_waf_blocked( int $status_code, string $body ): bool {
		if ( in_array( $status_code, [ 403, 429, 503 ], true ) ) {
			return true;
		}
		return (bool) preg_match( '/cf-browser-verification|attention required!\s*\|\s*cloudflare|\/cdn-cgi\/challenge-platform|just a moment\.\.\.|g-recaptcha|hcaptcha/i', $body );
	}

	private function is_js_rendered_shell( string $body, int $word_count ): bool {
		if ( $word_count >= 30 ) {
			return false;
		}
		return (bool) preg_match( '/id=["\'](?:root|app|__next)["\']|__NEXT_DATA__|window\.__NUXT__|enable javascript/i', $body );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function extract_competitor_structure( string $html, string $page_url ): array {
		$main = Main_Content_Extractor::extract( $html, 'main', 30, 15 );

		$title          = '';
		$meta_desc      = '';
		$canonical      = '';
		$schema_types   = [];
		$faq_questions  = [];
		$internal_links = 0;
		$external_links = 0;
		$comp_host      = strtolower( (string) wp_parse_url( $page_url, PHP_URL_HOST ) );

		if ( class_exists( DOMDocument::class ) ) {
			$dom  = new DOMDocument();
			$prev = libxml_use_internal_errors( true );
			$flags = ( defined( 'LIBXML_NONET' ) ? LIBXML_NONET : 0 ) | LIBXML_NOERROR | LIBXML_NOWARNING;
			$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, $flags );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );

			$t_nodes = $dom->getElementsByTagName( 'title' );
			if ( $t_nodes->length > 0 ) {
				$title = trim( (string) preg_replace( '/\s+/u', ' ', (string) $t_nodes->item( 0 )->textContent ) );
			}

			foreach ( $dom->getElementsByTagName( 'meta' ) as $meta ) {
				if ( 'description' === strtolower( trim( (string) $meta->getAttribute( 'name' ) ) ) && '' === $meta_desc ) {
					$meta_desc = trim( (string) $meta->getAttribute( 'content' ) );
				}
			}

			foreach ( $dom->getElementsByTagName( 'link' ) as $link ) {
				if ( 'canonical' === strtolower( trim( (string) $link->getAttribute( 'rel' ) ) ) ) {
					$canonical = trim( (string) $link->getAttribute( 'href' ) );
					break;
				}
			}

			foreach ( $dom->getElementsByTagName( 'a' ) as $anchor ) {
				$href = trim( (string) $anchor->getAttribute( 'href' ) );
				if ( '' === $href || '#' === $href[0] || 0 === stripos( $href, 'mailto:' ) || 0 === stripos( $href, 'tel:' ) || 0 === stripos( $href, 'javascript:' ) ) {
					continue;
				}
				$href_host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
				if ( '' === $href_host || ( '' !== $comp_host && $href_host === $comp_host ) ) {
					$internal_links++;
				} else {
					$external_links++;
				}
			}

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
					$types = is_array( $node['@type'] ) ? $node['@type'] : [ $node['@type'] ];
					foreach ( $types as $t ) {
						$ts = trim( (string) $t );
						if ( '' !== $ts && ! in_array( $ts, $schema_types, true ) ) {
							$schema_types[] = $ts;
						}
					}
					if ( in_array( 'FAQPage', $types, true ) && ! empty( $node['mainEntity'] ) && is_array( $node['mainEntity'] ) ) {
						foreach ( $node['mainEntity'] as $q_item ) {
							if ( is_array( $q_item ) && ! empty( $q_item['name'] ) ) {
								$q_text = trim( (string) $q_item['name'] );
								if ( '' !== $q_text && ! in_array( $q_text, $faq_questions, true ) ) {
									$faq_questions[] = $q_text;
								}
							}
						}
					} elseif ( in_array( 'Question', $types, true ) && ! empty( $node['name'] ) ) {
						$q_text = trim( (string) $node['name'] );
						if ( '' !== $q_text && ! in_array( $q_text, $faq_questions, true ) ) {
							$faq_questions[] = $q_text;
						}
					}
				}
			}
		}

		$heading_items = [];
		foreach ( (array) ( $main['headings']['ordered'] ?? [] ) as $h ) {
			if ( is_array( $h ) && isset( $h['tag'], $h['text'] ) ) {
				$heading_items[] = [
					'tag'  => (string) $h['tag'],
					'text' => (string) $h['text'],
				];
			}
		}

		return [
			'title'            => $title,
			'meta_description' => $meta_desc,
			'canonical'        => $canonical,
			'word_count'       => (int) ( $main['word_count'] ?? 0 ),
			'headings'         => [
				'counts' => [
					'h1' => (int) ( $main['headings']['h1_count'] ?? 0 ),
					'h2' => (int) ( $main['headings']['h2_count'] ?? 0 ),
					'h3' => (int) ( $main['headings']['h3_count'] ?? 0 ),
					'h4' => (int) ( $main['headings']['h4_count'] ?? 0 ),
					'h5' => (int) ( $main['headings']['h5_count'] ?? 0 ),
					'h6' => (int) ( $main['headings']['h6_count'] ?? 0 ),
				],
				'items'  => $heading_items,
			],
			'internal_links'   => $internal_links,
			'external_links'   => $external_links,
			'schema_types'     => $schema_types,
			'faq_questions'    => array_slice( $faq_questions, 0, 20 ),
		];
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	private function build_self_summary( int $post_id, bool $force_refresh ) {
		$tool = $this->rendered_tool ?? new Tool_Rendered_Content( $this->guard, $this->adapter );
		$res  = $tool->audit_page( $post_id, $force_refresh, 'main' );
		if ( ! is_wp_error( $res ) ) {
			return [
				'post_id'        => $post_id,
				'url'            => (string) ( $res['url'] ?? get_permalink( $post_id ) ),
				'title'          => (string) ( $res['title'] ?? '' ),
				'word_count'     => (int) ( $res['word_count'] ?? 0 ),
				'headings'       => (array) ( $res['headings'] ?? [ 'counts' => [], 'items' => [] ] ),
				'internal_links' => (int) ( $res['links']['internal_count'] ?? 0 ),
				'external_links' => (int) ( $res['links']['external_count'] ?? 0 ),
				'schema_types'   => (array) ( $res['json_ld']['types'] ?? [] ),
			];
		}

		// Fallback to post_content if loopback HTTP is unavailable in offline environments
		$post = get_post( $post_id );
		if ( ! $post ) {
			return $res;
		}
		$main = Main_Content_Extractor::extract( (string) $post->post_content, 'main', 30, 15 );
		$meta = $this->adapter->get_meta( $post_id );

		return [
			'post_id'        => $post_id,
			'url'            => (string) get_permalink( $post_id ),
			'title'          => (string) ( $meta['title'] ?? $post->post_title ),
			'word_count'     => (int) ( $main['word_count'] ?? 0 ),
			'headings'       => [
				'counts' => [
					'h1' => (int) ( $main['headings']['h1_count'] ?? 0 ),
					'h2' => (int) ( $main['headings']['h2_count'] ?? 0 ),
					'h3' => (int) ( $main['headings']['h3_count'] ?? 0 ),
				],
				'items'  => (array) ( $main['headings']['ordered'] ?? [] ),
			],
			'internal_links' => (int) ( $main['links']['internal_count'] ?? 0 ),
			'external_links' => (int) ( $main['links']['external_count'] ?? 0 ),
			'schema_types'   => [],
		];
	}

	/**
	 * @param array<string, mixed> $self_summary
	 * @param array<int, array<string, mixed>> $competitors
	 * @return array<string, mixed>
	 */
	private function compute_gaps( array $self_summary, array $competitors ): array {
		$ok_comps = array_values(
			array_filter(
				$competitors,
				static fn( array $c ): bool => 'ok' === ( $c['fetch_status'] ?? '' )
			)
		);

		if ( empty( $ok_comps ) ) {
			return [
				'comparable_competitors' => 0,
				'word_count_gap'         => [
					'self_words'           => (int) ( $self_summary['word_count'] ?? 0 ),
					'competitor_avg_words' => null,
					'competitor_max_words' => null,
					'delta_vs_avg'         => null,
				],
				'missing_headings'       => [],
				'missing_schema_types'   => [],
				'question_gaps'          => [],
			];
		}

		$self_words = (int) ( $self_summary['word_count'] ?? 0 );
		$comp_words = array_map( static fn( array $c ): int => (int) ( $c['word_count'] ?? 0 ), $ok_comps );
		$avg_words  = (int) round( array_sum( $comp_words ) / count( $comp_words ) );
		$max_words  = max( $comp_words );

		$self_norm_headings = [];
		foreach ( (array) ( $self_summary['headings']['items'] ?? [] ) as $h ) {
			$norm = Path_Normalizer::normalize_persian_and_latin( (string) ( $h['text'] ?? '' ) );
			if ( '' !== $norm ) {
				$self_norm_headings[ $norm ] = true;
			}
		}

		$missing_headings = [];
		$seen_h           = [];
		$question_gaps    = [];
		foreach ( $ok_comps as $comp ) {
			foreach ( (array) ( $comp['headings']['items'] ?? [] ) as $h ) {
				$tag  = strtolower( (string) ( $h['tag'] ?? '' ) );
				$text = trim( (string) ( $h['text'] ?? '' ) );
				if ( '' === $text || ! in_array( $tag, [ 'h2', 'h3' ], true ) ) {
					continue;
				}
				$norm = Path_Normalizer::normalize_persian_and_latin( $text );
				if ( '' === $norm || isset( $self_norm_headings[ $norm ] ) || isset( $seen_h[ $norm ] ) ) {
					continue;
				}
				$seen_h[ $norm ]    = true;
				$missing_headings[] = [
					'tag'        => $tag,
					'text'       => $text,
					'source_url' => (string) ( $comp['url'] ?? '' ),
				];

				if ( preg_match( '/[?؟]$|\b(?:how|what|why|when|where|who)\b|(?:چگونه|چرا|چیست|آیا)/iu', $text ) ) {
					$question_gaps[] = $text;
				}
			}
		}

		$self_schemas   = array_map( 'strtolower', (array) ( $self_summary['schema_types'] ?? [] ) );
		$missing_schema = [];
		foreach ( $ok_comps as $comp ) {
			foreach ( (array) ( $comp['schema_types'] ?? [] ) as $st ) {
				$st_str = trim( (string) $st );
				if ( '' !== $st_str && ! in_array( strtolower( $st_str ), $self_schemas, true ) && ! in_array( $st_str, $missing_schema, true ) ) {
					$missing_schema[] = $st_str;
				}
			}
		}

		return [
			'comparable_competitors' => count( $ok_comps ),
			'word_count_gap'         => [
				'self_words'           => $self_words,
				'competitor_avg_words' => $avg_words,
				'competitor_max_words' => $max_words,
				'delta_vs_avg'         => $avg_words - $self_words,
			],
			'missing_headings'       => array_slice( $missing_headings, 0, 20 ),
			'missing_schema_types'   => $missing_schema,
			'question_gaps'          => array_slice( $question_gaps, 0, 10 ),
		];
	}

	/**
	 * @param array<string, mixed> $gaps
	 * @return array<int, array<string, mixed>>
	 */
	private function build_gap_findings( int $post_id, string $self_url, array $gaps ): array {
		$findings = [];
		$urls     = '' !== $self_url ? [ $self_url ] : [];

		$delta = $gaps['word_count_gap']['delta_vs_avg'] ?? null;
		if ( is_int( $delta ) && $delta >= 250 ) {
			$findings[] = Finding_Formatter::make(
				sprintf( 'comp-%d-word-gap', $post_id ),
				'competitor_word_count_gap',
				'medium',
				0.82,
				$urls,
				$gaps['word_count_gap'],
				[
					'tool'    => 'compile_optimization_bundle',
					'summary' => sprintf( 'Expand content depth by ~%d words to match competitor average.', $delta ),
					'params'  => [ 'post_id' => $post_id ],
				],
				true
			);
		}

		if ( ! empty( $gaps['missing_headings'] ) ) {
			$findings[] = Finding_Formatter::make(
				sprintf( 'comp-%d-heading-gap', $post_id ),
				'competitor_heading_coverage_gap',
				'medium',
				0.85,
				$urls,
				[ 'missing_count' => count( $gaps['missing_headings'] ) ],
				[
					'tool'    => 'inspect_editable_surfaces',
					'summary' => 'Add missing H2/H3 subtopics and FAQ questions covered by competitors.',
					'params'  => [ 'post_id' => $post_id ],
				],
				true
			);
		}

		if ( ! empty( $gaps['missing_schema_types'] ) ) {
			$findings[] = Finding_Formatter::make(
				sprintf( 'comp-%d-schema-gap', $post_id ),
				'competitor_schema_gap',
				'low',
				0.88,
				$urls,
				[ 'missing_schema_types' => $gaps['missing_schema_types'] ],
				[
					'tool'    => 'manage_schema_graph',
					'summary' => 'Add missing structured data types present on competitor pages.',
					'params'  => [ 'post_id' => $post_id ],
				],
				true
			);
		}

		return $findings;
	}
}
