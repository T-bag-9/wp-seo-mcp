<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Llms_Runtime {

	public const OPTION_KEY              = 'wp_seo_mcp_llms_txt';
	public const CACHE_TTL               = 3600;
	public const MAX_LLMS_FULL_POSTS     = 30;
	public const MAX_LLMS_FULL_BYTES     = 262144; // 256 KB
	public const MAX_MARKDOWN_POST_BYTES = 65536;  // 64 KB
	public const MAX_SCHEMAMAP_POSTS     = 100;

	private ?SEO_Adapter_Interface $adapter;

	public function __construct( ?SEO_Adapter_Interface $adapter = null ) {
		$this->adapter = $adapter;
	}

	public function register(): void {
		add_action( 'template_redirect', [ $this, 'maybe_serve_llms_txt' ], 1 );
	}

	/**
	 * تولید پاسخ مجازی برای /llms.txt، /llms-full.txt و /schemamap.xml (قابل تست مستقیم در CLI بدون exit).
	 *
	 * @return array{status: int, headers: array<string, string>, body: string}|null
	 */
	public function get_virtual_response( string $request_path ): ?array {
		$path_only = explode( '?', $request_path, 2 )[0];
		$path      = '/' . ltrim( $path_only, '/' );

		// ۱. مسیر کلاسیک /llms.txt (همیشه فعال در صورت ذخیره محتوا).
		$llms_path = $this->resolve_endpoint_path( '/llms.txt' );
		if ( $llms_path === $path ) {
			if ( defined( 'ABSPATH' ) && file_exists( ABSPATH . 'llms.txt' ) ) {
				return null;
			}

			$content = trim( (string) get_option( self::OPTION_KEY, '' ) );
			if ( '' === $content ) {
				return null;
			}

			return [
				'status'  => 200,
				'headers' => [
					'Content-Type' => 'text/plain; charset=utf-8',
					'X-Robots-Tag' => 'noindex',
				],
				'body'    => $content . "\n",
			];
		}

		// ۲. فایل تایید مجازی IndexNow (فقط در صورت فعال بودن Opt-in).
		$settings = \WP_SEO_MCP\get_settings();
		if ( ! empty( $settings['enable_indexnow'] ) ) {
			$idx_key = IndexNow_Client::get_active_key( false );
			if ( '' !== $idx_key ) {
				$idx_path = $this->resolve_endpoint_path( '/' . $idx_key . '.txt' );
				if ( $idx_path === $path ) {
					if ( defined( 'ABSPATH' ) && file_exists( ABSPATH . $idx_key . '.txt' ) ) {
						return null;
					}
					return [
						'status'  => 200,
						'headers' => [
							'Content-Type' => 'text/plain; charset=utf-8',
							'X-Robots-Tag' => 'noindex',
						],
						'body'    => $idx_key,
					];
				}
			}
		}

		// ۳. مسیرهای پیشرفته تحویل AI فقط در صورت فعال بودن Opt-in.
		if ( empty( $settings['enable_ai_markdown_delivery'] ) ) {
			return null;
		}

		$llms_full_path = $this->resolve_endpoint_path( '/llms-full.txt' );
		if ( $llms_full_path === $path ) {
			if ( defined( 'ABSPATH' ) && file_exists( ABSPATH . 'llms-full.txt' ) ) {
				return null;
			}
			return $this->build_llms_full_response();
		}

		$schemamap_path = $this->resolve_endpoint_path( '/schemamap.xml' );
		if ( $schemamap_path === $path ) {
			if ( defined( 'ABSPATH' ) && file_exists( ABSPATH . 'schemamap.xml' ) ) {
				return null;
			}
			return $this->build_schemamap_response();
		}

		return null;
	}

	/**
	 * تولید پاسخ Markdown تمیز برای یک نوشته/برگه منتشرشده با هدر Accept: text/markdown یا ?format=md.
	 * پیش‌فرض خاموش (Opt-in)، دارای کش Transient، سقف بایت و محافظت ضدنشت (بدون پیش‌نویس/خصوصی/noindex).
	 *
	 * @return array{status: int, headers: array<string, string>, body: string}|null
	 */
	public function get_markdown_post_response( WP_Post $post, string $accept_header = '', string $format_param = '' ): ?array {
		$settings = \WP_SEO_MCP\get_settings();
		if ( empty( $settings['enable_ai_markdown_delivery'] ) ) {
			return null;
		}

		$wants_md = ( 'md' === strtolower( trim( $format_param ) ) )
			|| ( false !== stripos( $accept_header, 'text/markdown' ) );
		if ( ! $wants_md ) {
			return null;
		}

		if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return null;
		}

		$allowed_types = is_array( $settings['allowed_post_types'] ?? null ) ? $settings['allowed_post_types'] : [ 'post', 'page' ];
		if ( ! in_array( $post->post_type, $allowed_types, true ) ) {
			return null;
		}

		$adapter = $this->get_adapter();
		if ( in_array( 'noindex', $adapter->get_robots( $post->ID ), true ) ) {
			return null;
		}

		$cache_key = 'wp_seo_mcp_md_post_' . md5( $post->ID . '|' . (string) $post->post_modified_gmt );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return [
				'status'  => 200,
				'headers' => [
					'Content-Type'       => 'text/markdown; charset=utf-8',
					'Vary'               => 'Accept',
					'X-Robots-Tag'       => 'noindex',
					'X-WP-SEO-MCP-Cache' => 'hit',
				],
				'body'    => $cached,
			];
		}

		$this->ensure_extractor_loaded();

		$meta = $adapter->get_meta( $post->ID );
		$url  = (string) get_permalink( $post->ID );
		$desc = trim( (string) ( $meta['description'] ?? '' ) );
		$body = Main_Content_Extractor::to_markdown( (string) $post->post_content, 'main', self::MAX_MARKDOWN_POST_BYTES );

		$frontmatter = [
			'---',
			'title: ' . $this->sanitize_yaml_line( (string) $post->post_title ),
			'url: ' . $url,
			'modified: ' . (string) $post->post_modified_gmt,
		];
		if ( '' !== $desc ) {
			$frontmatter[] = 'description: ' . $this->sanitize_yaml_line( $desc );
		}
		$frontmatter[] = '---';

		$markdown = implode( "\n", $frontmatter ) . "\n\n# " . trim( (string) $post->post_title ) . "\n\n" . $body . "\n";
		if ( strlen( $markdown ) > self::MAX_MARKDOWN_POST_BYTES ) {
			$markdown = $this->trim_bytes( $markdown, self::MAX_MARKDOWN_POST_BYTES ) . "\n";
		}

		set_transient( $cache_key, $markdown, self::CACHE_TTL );

		return [
			'status'  => 200,
			'headers' => [
				'Content-Type'       => 'text/markdown; charset=utf-8',
				'Vary'               => 'Accept',
				'X-Robots-Tag'       => 'noindex',
				'X-WP-SEO-MCP-Cache' => 'miss',
			],
			'body'    => $markdown,
		];
	}

	public function maybe_serve_llms_txt(): void {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
		$response    = $this->get_virtual_response( $request_uri );

		if ( null === $response && function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_queried_object' ) ) {
			$obj = get_queried_object();
			if ( $obj instanceof WP_Post ) {
				$accept   = isset( $_SERVER['HTTP_ACCEPT'] ) ? (string) $_SERVER['HTTP_ACCEPT'] : '';
				$format   = isset( $_GET['format'] ) && is_string( $_GET['format'] ) ? sanitize_key( $_GET['format'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$response = $this->get_markdown_post_response( $obj, $accept, $format );
			}
		}

		if ( null === $response ) {
			return;
		}

		global $wp_query;
		if ( isset( $wp_query ) && is_object( $wp_query ) ) {
			$wp_query->is_404 = false;
		}

		if ( ! headers_sent() ) {
			if ( function_exists( 'status_header' ) ) {
				status_header( $response['status'] );
			}
			foreach ( $response['headers'] as $name => $val ) {
				header( $name . ': ' . $val );
			}
		}

		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function build_llms_full_response(): array {
		$cache_key = 'wp_seo_mcp_llms_full_v1';
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return [
				'status'  => 200,
				'headers' => [
					'Content-Type'       => 'text/markdown; charset=utf-8',
					'X-Robots-Tag'       => 'noindex',
					'X-WP-SEO-MCP-Cache' => 'hit',
				],
				'body'    => $cached,
			];
		}

		$this->ensure_extractor_loaded();

		$settings      = \WP_SEO_MCP\get_settings();
		$allowed_types = is_array( $settings['allowed_post_types'] ?? null ) ? $settings['allowed_post_types'] : [ 'post', 'page' ];
		$adapter       = $this->get_adapter();

		$posts = ( new WP_Query(
			[
				'post_type'      => $allowed_types,
				'post_status'    => 'publish',
				'posts_per_page' => self::MAX_LLMS_FULL_POSTS,
				'has_password'   => false,
				'no_found_rows'  => true,
			]
		) )->posts;

		$site_name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'WordPress Site';
		$site_desc = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'description' ) : '';

		$out = '# ' . trim( $site_name ) . "\n\n";
		if ( '' !== trim( $site_desc ) ) {
			$out .= '> ' . trim( $site_desc ) . "\n\n";
		}
		$out .= 'Source: ' . home_url( '/' ) . "\n\n---\n\n";

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
				continue;
			}
			if ( in_array( 'noindex', $adapter->get_robots( $post->ID ), true ) ) {
				continue;
			}

			$meta    = $adapter->get_meta( $post->ID );
			$url     = (string) get_permalink( $post->ID );
			$desc    = trim( (string) ( $meta['description'] ?? '' ) );
			$md_body = Main_Content_Extractor::to_markdown( (string) $post->post_content, 'main', 8192 );

			$chunk = '## ' . trim( (string) $post->post_title ) . "\n"
				. 'URL: ' . $url . "\n";
			if ( '' !== $desc ) {
				$chunk .= 'Summary: ' . $desc . "\n";
			}
			$chunk .= "\n" . $md_body . "\n\n---\n\n";

			if ( strlen( $out ) + strlen( $chunk ) > self::MAX_LLMS_FULL_BYTES ) {
				break;
			}
			$out .= $chunk;
		}

		set_transient( $cache_key, $out, self::CACHE_TTL );

		return [
			'status'  => 200,
			'headers' => [
				'Content-Type'       => 'text/markdown; charset=utf-8',
				'X-Robots-Tag'       => 'noindex',
				'X-WP-SEO-MCP-Cache' => 'miss',
			],
			'body'    => $out,
		];
	}

	/**
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function build_schemamap_response(): array {
		$cache_key = 'wp_seo_mcp_schemamap_v1';
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return [
				'status'  => 200,
				'headers' => [
					'Content-Type'       => 'application/xml; charset=utf-8',
					'X-Robots-Tag'       => 'noindex',
					'X-WP-SEO-MCP-Cache' => 'hit',
				],
				'body'    => $cached,
			];
		}

		$settings      = \WP_SEO_MCP\get_settings();
		$allowed_types = is_array( $settings['allowed_post_types'] ?? null ) ? $settings['allowed_post_types'] : [ 'post', 'page' ];
		$adapter       = $this->get_adapter();

		$posts = ( new WP_Query(
			[
				'post_type'      => $allowed_types,
				'post_status'    => 'publish',
				'posts_per_page' => self::MAX_SCHEMAMAP_POSTS,
				'has_password'   => false,
				'no_found_rows'  => true,
			]
		) )->posts;

		$lines = [
			'<?xml version="1.0" encoding="UTF-8"?>',
			'<schemamap xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
		];

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
				continue;
			}
			if ( in_array( 'noindex', $adapter->get_robots( $post->ID ), true ) ) {
				continue;
			}

			$types = [];
			$ov    = Schema_Runtime::get_overrides( $post->ID );
			foreach ( (array) ( $ov['entities'] ?? [] ) as $ent ) {
				if ( is_array( $ent ) && ! empty( $ent['@type'] ) ) {
					$types[] = (string) $ent['@type'];
				}
			}
			$adapter_schemas = $adapter->get_post_schemas( $post->ID );
			foreach ( $adapter_schemas as $sc ) {
				if ( is_array( $sc ) && ! empty( $sc['@type'] ) ) {
					$types[] = (string) $sc['@type'];
				}
			}
			if ( empty( $types ) ) {
				$types[] = 'page' === $post->post_type ? 'WebPage' : 'Article';
			}
			$types = array_values( array_unique( $types ) );

			$loc     = htmlspecialchars( (string) get_permalink( $post->ID ), ENT_XML1 | ENT_QUOTES, 'UTF-8' );
			$lastmod = htmlspecialchars( (string) $post->post_modified_gmt, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
			$types_s = htmlspecialchars( implode( ',', $types ), ENT_XML1 | ENT_QUOTES, 'UTF-8' );

			$lines[] = '  <url>';
			$lines[] = '    <loc>' . $loc . '</loc>';
			if ( '' !== $lastmod ) {
				$lines[] = '    <lastmod>' . $lastmod . '</lastmod>';
			}
			$lines[] = '    <schema_types>' . $types_s . '</schema_types>';
			$lines[] = '  </url>';
		}

		$lines[] = '</schemamap>';
		$xml     = implode( "\n", $lines ) . "\n";

		set_transient( $cache_key, $xml, self::CACHE_TTL );

		return [
			'status'  => 200,
			'headers' => [
				'Content-Type'       => 'application/xml; charset=utf-8',
				'X-Robots-Tag'       => 'noindex',
				'X-WP-SEO-MCP-Cache' => 'miss',
			],
			'body'    => $xml,
		];
	}

	private function resolve_endpoint_path( string $endpoint ): string {
		$expected = (string) wp_parse_url( home_url( $endpoint ), PHP_URL_PATH );
		$expected = '/' . ltrim( $expected, '/' );
		return ( '' === $expected || '/' === $expected ) ? $endpoint : $expected;
	}

	private function get_adapter(): SEO_Adapter_Interface {
		if ( null === $this->adapter ) {
			$this->adapter = Native_Adapter::detect_active_adapter();
		}
		return $this->adapter;
	}

	private function ensure_extractor_loaded(): void {
		if ( ! class_exists( Main_Content_Extractor::class ) && defined( 'WP_SEO_MCP_DIR' ) ) {
			require_once WP_SEO_MCP_DIR . 'includes/helpers/class-main-content-extractor.php';
		}
	}

	private function sanitize_yaml_line( string $val ): string {
		$clean = trim( (string) preg_replace( '/[\r\n]+/', ' ', $val ) );
		return str_replace( '"', '\\"', $clean );
	}

	private function trim_bytes( string $text, int $max_bytes ): string {
		if ( strlen( $text ) <= $max_bytes ) {
			return $text;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return rtrim( mb_strcut( $text, 0, $max_bytes, 'UTF-8' ) );
		}
		$cut = substr( $text, 0, $max_bytes );
		return rtrim( (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut ) );
	}
}
