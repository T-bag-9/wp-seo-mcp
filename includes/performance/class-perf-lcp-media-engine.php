<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Performance;

use DOMDocument;
use DOMElement;
use DOMXPath;
use WP_Query;
use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\MCP\Finding_Formatter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only, shared-hosting-safe auditor for LCP/CLS HTML signals,
 * plugin/theme/third-party asset attribution, Persian/RTL font loading, and oversized media.
 */
class Perf_LCP_Media_Engine {

	private const PERSIAN_FONT_FAMILIES = [
		'vazirmatn',
		'vazir',
		'estedad',
		'iransans',
		'iransansx',
		'yekanbakh',
		'yekan',
		'shabnam',
		'dana',
	];

	/**
	 * Audit candidate LCP hero images, CLS missing dimensions, and inline CSS background-image risks.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_page_lcp_cls( string $url, int $post_id = 0, ?string $prefetched_html = null ): array {
		$fetched = $this->resolve_html( $url, $prefetched_html );
		if ( ! $fetched['ok'] ) {
			return [
				'url'           => $url,
				'post_id'       => $post_id,
				'probe_state'   => $fetched['state'],
				'waf_signature' => $fetched['waf_signature'],
				'error'         => $fetched['error'],
				'hero_images'   => [],
				'missing_dimensions' => [],
				'hero_bg_risks' => [],
				'findings'      => [],
			];
		}

		$dom      = $this->load_dom( $fetched['html'] );
		$xpath    = new DOMXPath( $dom );
		$findings = [];

		// Check <link rel="preload" as="image"> in <head>.
		$has_image_preload = false;
		$preload_nodes     = $xpath->query( '//head//link[@rel="preload" and @as="image"]' );
		if ( $preload_nodes && $preload_nodes->length > 0 ) {
			$has_image_preload = true;
		}

		// Candidate hero/LCP images: prefer inside main/article/elementor image/product gallery first.
		$hero_candidates = [];
		$priority_nodes  = $xpath->query( '//main//img | //article//img | //*[contains(@class,"elementor-widget-image")]//img | //*[contains(@class,"woocommerce-product-gallery")]//img' );
		if ( $priority_nodes && $priority_nodes->length > 0 ) {
			foreach ( $priority_nodes as $node ) {
				if ( $node instanceof DOMElement && $this->is_candidate_content_image( $node ) ) {
					$hero_candidates[] = $node;
					if ( count( $hero_candidates ) >= 2 ) {
						break;
					}
				}
			}
		}

		// Fallback to all <img> tags if semantic containers are absent.
		$all_imgs = $xpath->query( '//img' );
		if ( empty( $hero_candidates ) && $all_imgs ) {
			foreach ( $all_imgs as $node ) {
				if ( $node instanceof DOMElement && $this->is_candidate_content_image( $node ) ) {
					$hero_candidates[] = $node;
					if ( count( $hero_candidates ) >= 2 ) {
						break;
					}
				}
			}
		}

		$hero_report        = [];
		$any_high_priority  = false;
		$lazy_hero_urls     = [];

		foreach ( $hero_candidates as $idx => $img ) {
			$src           = $this->get_image_src( $img );
			$loading       = strtolower( trim( $img->getAttribute( 'loading' ) ) );
			$fetchpriority = strtolower( trim( $img->getAttribute( 'fetchpriority' ) ) );
			$has_w         = '' !== trim( $img->getAttribute( 'width' ) );
			$has_h         = '' !== trim( $img->getAttribute( 'height' ) );

			if ( 'high' === $fetchpriority ) {
				$any_high_priority = true;
			}
			if ( 'lazy' === $loading ) {
				$lazy_hero_urls[] = $src;
			}

			$hero_report[] = [
				'rank'           => $idx + 1,
				'src'            => $src,
				'loading'        => '' !== $loading ? $loading : 'auto',
				'fetchpriority'  => '' !== $fetchpriority ? $fetchpriority : 'auto',
				'has_dimensions' => $has_w && $has_h,
			];
		}

		if ( ! empty( $lazy_hero_urls ) ) {
			$findings[] = Finding_Formatter::make(
				'lcp-img-lazy-' . ( $post_id > 0 ? $post_id : substr( md5( $url ), 0, 8 ) ),
				'lcp_image_lazy_loaded',
				'high',
				0.92,
				[ $url ],
				[ 'lazy_hero_images' => $lazy_hero_urls ],
				[
					'tool'    => 'manage_performance_optimizations',
					'summary' => 'Hero/LCP candidate image has loading="lazy". Enable lcp_fix_above_fold or remove lazy-loading on the above-the-fold image.',
					'params'  => [ 'action' => 'preview_tweaks', 'tweaks' => [ 'lcp_fix_above_fold' => true ] ],
				],
				true
			);
		}

		if ( ! empty( $hero_report ) && ! $any_high_priority && ! $has_image_preload ) {
			$findings[] = Finding_Formatter::make(
				'lcp-img-priority-' . ( $post_id > 0 ? $post_id : substr( md5( $url ), 0, 8 ) ),
				'lcp_image_missing_fetchpriority',
				'medium',
				0.85,
				[ $url ],
				[
					'hero_image_src'    => $hero_report[0]['src'],
					'has_image_preload' => false,
				],
				[
					'tool'    => 'manage_performance_optimizations',
					'summary' => 'No hero/LCP image has fetchpriority="high" or a <link rel="preload" as="image"> hint.',
					'params'  => [ 'action' => 'preview_tweaks', 'tweaks' => [ 'lcp_fix_above_fold' => true ] ],
				],
				true
			);
		}

		// CLS: scan all <img> tags for missing explicit width/height.
		$missing_dim_samples = [];
		$missing_dim_count   = 0;
		$total_images        = 0;
		if ( $all_imgs ) {
			foreach ( $all_imgs as $img ) {
				if ( ! $img instanceof DOMElement ) {
					continue;
				}
				$total_images++;
				$w = trim( $img->getAttribute( 'width' ) );
				$h = trim( $img->getAttribute( 'height' ) );
				if ( '' === $w || '' === $h ) {
					$missing_dim_count++;
					if ( count( $missing_dim_samples ) < 10 ) {
						$missing_dim_samples[] = $this->get_image_src( $img );
					}
				}
			}
		}

		if ( $missing_dim_count > 0 ) {
			$findings[] = Finding_Formatter::make(
				'cls-img-dims-' . ( $post_id > 0 ? $post_id : substr( md5( $url ), 0, 8 ) ),
				'images_missing_dimensions',
				'medium',
				0.9,
				[ $url ],
				[
					'total_images'         => $total_images,
					'missing_count'        => $missing_dim_count,
					'sample_image_sources' => $missing_dim_samples,
				],
				[ 'summary' => 'Add explicit width and height attributes to images to prevent Cumulative Layout Shift (CLS).' ],
				false
			);
		}

		// Detect inline style background-image on top-level hero / Elementor first sections.
		$hero_bg_risks = [];
		$bg_nodes      = $xpath->query( '//*[contains(@style,"background-image") and (contains(@class,"hero") or contains(@class,"elementor-section") or contains(@class,"elementor-top-section") or contains(@class,"e-con"))]' );
		if ( $bg_nodes ) {
			foreach ( $bg_nodes as $bnode ) {
				if ( ! $bnode instanceof DOMElement ) {
					continue;
				}
				$style = $bnode->getAttribute( 'style' );
				if ( preg_match( '/background-image\s*:\s*url\(\s*["\']?([^"\')]+)["\']?\s*\)/i', $style, $bm ) ) {
					$hero_bg_risks[] = trim( $bm[1] );
					if ( count( $hero_bg_risks ) >= 3 ) {
						break;
					}
				}
			}
		}

		if ( ! empty( $hero_bg_risks ) ) {
			$findings[] = Finding_Formatter::make(
				'lcp-css-bg-' . ( $post_id > 0 ? $post_id : substr( md5( $url ), 0, 8 ) ),
				'hero_css_background_image_lcp_risk',
				'low',
				0.75,
				[ $url ],
				[ 'background_images' => $hero_bg_risks ],
				[ 'summary' => 'Hero section uses inline CSS background-image; the browser preload scanner discovers CSS backgrounds late. Prefer an <img> tag or preload the LCP image via lcp_image_preload_url.' ],
				false
			);
		}

		return [
			'url'                => $url,
			'post_id'            => $post_id,
			'probe_state'        => $fetched['state'],
			'has_image_preload'  => $has_image_preload,
			'total_images'       => $total_images,
			'hero_images'        => $hero_report,
			'missing_dimensions' => [
				'count'   => $missing_dim_count,
				'samples' => $missing_dim_samples,
			],
			'hero_bg_risks'      => $hero_bg_risks,
			'findings'           => $findings,
		];
	}

	/**
	 * Attribute <script> and <link rel="stylesheet"> assets to plugins, themes, WP core, or third parties.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_page_assets( string $url, int $post_id = 0, ?string $prefetched_html = null ): array {
		$fetched = $this->resolve_html( $url, $prefetched_html );
		if ( ! $fetched['ok'] ) {
			return [
				'url'                     => $url,
				'post_id'                 => $post_id,
				'probe_state'             => $fetched['state'],
				'waf_signature'           => $fetched['waf_signature'],
				'error'                   => $fetched['error'],
				'scripts_count'           => 0,
				'styles_count'            => 0,
				'by_owner'                => [],
				'third_party_hosts'       => [],
				'render_blocking_scripts' => [],
				'findings'                => [],
			];
		}

		$dom       = $this->load_dom( $fetched['html'] );
		$xpath     = new DOMXPath( $dom );
		$site_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );

		$by_owner                = [];
		$third_party_hosts       = [];
		$render_blocking_scripts = [];
		$scripts_count           = 0;
		$styles_count            = 0;

		$add_owner = static function ( string $owner, string $type, string $asset_url ) use ( &$by_owner ): void {
			if ( ! isset( $by_owner[ $owner ] ) ) {
				$by_owner[ $owner ] = [
					'owner'   => $owner,
					'scripts' => 0,
					'styles'  => 0,
					'total'   => 0,
					'samples' => [],
				];
			}
			if ( 'script' === $type ) {
				$by_owner[ $owner ]['scripts']++;
			} else {
				$by_owner[ $owner ]['styles']++;
			}
			$by_owner[ $owner ]['total']++;
			if ( count( $by_owner[ $owner ]['samples'] ) < 5 ) {
				$by_owner[ $owner ]['samples'][] = $asset_url;
			}
		};

		// Scripts
		$script_nodes = $xpath->query( '//script[@src]' );
		if ( $script_nodes ) {
			foreach ( $script_nodes as $sn ) {
				if ( ! $sn instanceof DOMElement ) {
					continue;
				}
				$src = trim( $sn->getAttribute( 'src' ) );
				if ( '' === $src ) {
					continue;
				}
				$scripts_count++;
				$owner = $this->attribute_asset_owner( $src, $site_host );
				$add_owner( $owner, 'script', $src );

				if ( str_starts_with( $owner, 'third_party:' ) ) {
					$tp_host                       = substr( $owner, 12 );
					$third_party_hosts[ $tp_host ] = ( $third_party_hosts[ $tp_host ] ?? 0 ) + 1;
				}

				// Check if render-blocking inside <head>.
				$in_head = false;
				$parent  = $sn->parentNode;
				while ( $parent instanceof DOMElement ) {
					if ( 'head' === strtolower( $parent->tagName ) ) {
						$in_head = true;
						break;
					}
					$parent = $parent->parentNode;
				}
				if ( $in_head
					&& ! $sn->hasAttribute( 'defer' )
					&& ! $sn->hasAttribute( 'async' )
					&& 'module' !== strtolower( trim( $sn->getAttribute( 'type' ) ) )
				) {
					$render_blocking_scripts[] = [
						'src'   => $src,
						'owner' => $owner,
					];
				}
			}
		}

		// Stylesheets
		$style_nodes = $xpath->query( '//link[@rel="stylesheet" and @href]' );
		if ( $style_nodes ) {
			foreach ( $style_nodes as $ln ) {
				if ( ! $ln instanceof DOMElement ) {
					continue;
				}
				$href = trim( $ln->getAttribute( 'href' ) );
				if ( '' === $href ) {
					continue;
				}
				$styles_count++;
				$owner = $this->attribute_asset_owner( $href, $site_host );
				$add_owner( $owner, 'style', $href );

				if ( str_starts_with( $owner, 'third_party:' ) ) {
					$tp_host                       = substr( $owner, 12 );
					$third_party_hosts[ $tp_host ] = ( $third_party_hosts[ $tp_host ] ?? 0 ) + 1;
				}
			}
		}

		uasort( $by_owner, static fn( array $a, array $b ): int => $b['total'] <=> $a['total'] );

		$findings = [];
		if ( ! empty( $render_blocking_scripts ) ) {
			$findings[] = Finding_Formatter::make(
				'assets-rb-scripts-' . ( $post_id > 0 ? $post_id : substr( md5( $url ), 0, 8 ) ),
				'render_blocking_head_scripts',
				count( $render_blocking_scripts ) >= 5 ? 'high' : 'medium',
				0.9,
				[ $url ],
				[
					'count'   => count( $render_blocking_scripts ),
					'scripts' => array_slice( $render_blocking_scripts, 0, 10 ),
				],
				[ 'summary' => 'Move non-critical <head> scripts to footer or apply defer/async via your cache plugin or conditional dequeue.' ],
				false
			);
		}
		if ( count( $third_party_hosts ) >= 4 ) {
			$findings[] = Finding_Formatter::make(
				'assets-3p-' . ( $post_id > 0 ? $post_id : substr( md5( $url ), 0, 8 ) ),
				'excessive_third_party_hosts',
				'medium',
				0.8,
				[ $url ],
				[ 'third_party_hosts' => $third_party_hosts ],
				[ 'summary' => 'High number of external third-party asset domains detected; self-host fonts/scripts where possible to reduce DNS/TLS latency.' ],
				false
			);
		}

		return [
			'url'                     => $url,
			'post_id'                 => $post_id,
			'probe_state'             => $fetched['state'],
			'scripts_count'           => $scripts_count,
			'styles_count'            => $styles_count,
			'by_owner'                => array_values( $by_owner ),
			'third_party_hosts'       => $third_party_hosts,
			'render_blocking_scripts' => $render_blocking_scripts,
			'findings'                => $findings,
		];
	}

	/**
	 * Audit Persian/RTL font loading risks: Google Fonts, legacy formats, missing font-display: swap, competing families.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_persian_fonts( string $url, int $post_id = 0, ?string $prefetched_html = null ): array {
		$fetched = $this->resolve_html( $url, $prefetched_html );
		if ( ! $fetched['ok'] ) {
			return [
				'url'                  => $url,
				'post_id'              => $post_id,
				'probe_state'          => $fetched['state'],
				'waf_signature'        => $fetched['waf_signature'],
				'error'                => $fetched['error'],
				'google_fonts_links'   => [],
				'legacy_font_formats'  => [],
				'font_face_count'      => 0,
				'missing_font_display' => 0,
				'persian_families'     => [],
				'findings'             => [],
			];
		}

		$html     = $fetched['html'];
		$findings = [];
		$dom      = $this->load_dom( $html );
		$xpath    = new DOMXPath( $dom );

		// 1. External Google Fonts links.
		$google_fonts_links = [];
		$link_nodes         = $xpath->query( '//link[@href]' );
		if ( $link_nodes ) {
			foreach ( $link_nodes as $ln ) {
				if ( ! $ln instanceof DOMElement ) {
					continue;
				}
				$href = trim( $ln->getAttribute( 'href' ) );
				if ( '' !== $href && ( str_contains( $href, 'fonts.googleapis.com' ) || str_contains( $href, 'fonts.gstatic.com' ) ) ) {
					$google_fonts_links[] = $href;
				}
			}
		}

		// 2. Scan inline <style> @font-face blocks.
		$font_face_count      = 0;
		$missing_font_display = 0;
		$legacy_formats       = [];
		$persian_families     = [];

		$style_blocks = [];
		$style_nodes  = $xpath->query( '//style' );
		if ( $style_nodes ) {
			foreach ( $style_nodes as $sn ) {
				$style_blocks[] = (string) $sn->textContent;
			}
		}
		$combined_css = implode( "\n", $style_blocks );

		if ( preg_match_all( '/@font-face\s*\{([^}]*)\}/is', $combined_css, $ff_matches ) ) {
			$font_face_count = count( $ff_matches[1] );
			foreach ( $ff_matches[1] as $block ) {
				if ( ! preg_match( '/font-display\s*:\s*(swap|optional)/i', $block ) ) {
					$missing_font_display++;
				}
				$has_woff2 = (bool) preg_match( '/\.woff2(?:["\'\)\s?]|$)/i', $block );
				if ( ! $has_woff2 && preg_match( '/\.(ttf|otf|eot|woff)(?:["\'\)\s?]|$)/i', $block, $fm ) ) {
					$legacy_formats[] = strtolower( $fm[1] );
				}
				if ( preg_match( '/font-family\s*:\s*["\']?([^;"\'\n]+)/i', $block, $fam ) ) {
					$fam_clean = strtolower( trim( $fam[1] ) );
					foreach ( self::PERSIAN_FONT_FAMILIES as $pf ) {
						if ( str_contains( $fam_clean, $pf ) ) {
							$canonical = ( 'vazir' === $pf ) ? 'vazirmatn' : $pf;
							$persian_families[ $canonical ] = true;
							break;
						}
					}
				}
			}
		}

		// Also check preloaded font URLs for legacy formats.
		$font_preloads = $xpath->query( '//link[@rel="preload" and @as="font" and @href]' );
		if ( $font_preloads ) {
			foreach ( $font_preloads as $fp ) {
				if ( ! $fp instanceof DOMElement ) {
					continue;
				}
				$fhref = strtolower( trim( $fp->getAttribute( 'href' ) ) );
				if ( ! str_contains( $fhref, '.woff2' ) && preg_match( '/\.(ttf|otf|eot|woff)(?:\?|$)/i', $fhref, $fm ) ) {
					$legacy_formats[] = strtolower( $fm[1] );
				}
			}
		}

		$legacy_formats   = array_values( array_unique( $legacy_formats ) );
		$persian_list     = array_keys( $persian_families );
		$id_suffix        = $post_id > 0 ? (string) $post_id : substr( md5( $url ), 0, 8 );

		if ( ! empty( $google_fonts_links ) ) {
			$findings[] = Finding_Formatter::make(
				'fonts-google-' . $id_suffix,
				'external_google_fonts_detected',
				'high',
				0.92,
				[ $url ],
				[ 'google_fonts_links' => array_slice( $google_fonts_links, 0, 5 ) ],
				[
					'tool'    => 'manage_performance_optimizations',
					'summary' => 'External Google Fonts detected (high latency/blocking risk on Persian/Iranian networks). Self-host fonts or enable disable_elementor_google_fonts.',
					'params'  => [ 'action' => 'preview_tweaks', 'tweaks' => [ 'disable_elementor_google_fonts' => true ] ],
				],
				true
			);
		}
		if ( ! empty( $legacy_formats ) ) {
			$findings[] = Finding_Formatter::make(
				'fonts-legacy-' . $id_suffix,
				'legacy_font_formats_without_woff2',
				'medium',
				0.9,
				[ $url ],
				[ 'legacy_formats' => $legacy_formats ],
				[ 'summary' => 'Convert legacy font formats (' . implode( ', ', $legacy_formats ) . ') to WOFF2 to cut font payload by 30-50%.' ],
				false
			);
		}
		if ( $missing_font_display > 0 ) {
			$findings[] = Finding_Formatter::make(
				'fonts-display-' . $id_suffix,
				'font_face_missing_display_swap',
				'medium',
				0.9,
				[ $url ],
				[ 'missing_count' => $missing_font_display, 'font_face_count' => $font_face_count ],
				[
					'tool'    => 'manage_performance_optimizations',
					'summary' => 'Add font-display: swap (or enable force_font_display_swap) to prevent invisible text (FOIT) during font loading.',
					'params'  => [ 'action' => 'preview_tweaks', 'tweaks' => [ 'force_font_display_swap' => true ] ],
				],
				true
			);
		}
		if ( $font_face_count > 6 ) {
			$findings[] = Finding_Formatter::make(
				'fonts-excess-' . $id_suffix,
				'excessive_font_face_declarations',
				'low',
				0.8,
				[ $url ],
				[ 'font_face_count' => $font_face_count ],
				[ 'summary' => sprintf( '%d @font-face declarations found (>6). Trim unused font weights to reduce bandwidth.', $font_face_count ) ],
				false
			);
		}
		if ( count( $persian_list ) > 1 ) {
			$findings[] = Finding_Formatter::make(
				'fonts-competing-' . $id_suffix,
				'competing_persian_font_families',
				'medium',
				0.85,
				[ $url ],
				[ 'persian_families' => $persian_list ],
				[ 'summary' => 'Multiple competing Persian font families loaded simultaneously (' . implode( ', ', $persian_list ) . '). Standardize on a single family.' ],
				false
			);
		}

		return [
			'url'                  => $url,
			'post_id'              => $post_id,
			'probe_state'          => $fetched['state'],
			'google_fonts_links'   => $google_fonts_links,
			'legacy_font_formats'  => $legacy_formats,
			'font_face_count'      => $font_face_count,
			'missing_font_display' => $missing_font_display,
			'persian_families'     => $persian_list,
			'findings'             => $findings,
		];
	}

	/**
	 * Audit oversized image attachments (>= $min_kb or width > 2560px).
	 *
	 * @return array<string, mixed>
	 */
	public function audit_oversized_media( int $min_kb = 300, int $limit = 30 ): array {
		$min_kb = max( 50, min( 5000, $min_kb ) );
		$limit  = max( 1, min( 50, $limit ) );

		$q = new WP_Query(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => min( 150, $limit * 4 ),
				'no_found_rows'  => true,
			]
		);

		$oversized = [];
		$scanned   = 0;
		$posts     = is_array( $q->posts ?? null ) ? $q->posts : [];

		foreach ( $posts as $att ) {
			if ( ! is_object( $att ) || empty( $att->ID ) ) {
				continue;
			}
			$att_id = (int) $att->ID;
			$scanned++;

			$meta  = get_post_meta( $att_id, '_wp_attachment_metadata', true );
			$meta  = is_array( $meta ) ? $meta : [];
			$w     = (int) ( $meta['width'] ?? 0 );
			$h     = (int) ( $meta['height'] ?? 0 );
			$bytes = (int) ( $meta['filesize'] ?? 0 );

			if ( $bytes <= 0 && function_exists( 'get_attached_file' ) ) {
				$file = (string) get_attached_file( $att_id );
				if ( '' !== $file && file_exists( $file ) ) {
					$fs = @filesize( $file );
					if ( false !== $fs ) {
						$bytes = (int) $fs;
					}
				}
			}

			$size_kb = round( $bytes / 1024, 1 );
			if ( $size_kb >= $min_kb || $w > 2560 ) {
				$oversized[] = [
					'attachment_id'      => $att_id,
					'title'              => (string) ( $att->post_title ?? '' ),
					'width'              => $w,
					'height'             => $h,
					'size_kb'            => $size_kb,
					'size_bytes'         => $bytes,
					'recommended_action' => [
						'tool'   => 'manage_bulk_operations',
						'params' => [
							'action'   => 'create_job',
							'job_type' => 'bulk_media_resize',
							'dry_run'  => true,
							'items'    => [ [ 'attachment_id' => $att_id, 'max_width' => 1920, 'quality' => 82, 'preserve_original' => true ] ],
						],
					],
				];
			}
		}

		usort( $oversized, static fn( array $a, array $b ): int => $b['size_kb'] <=> $a['size_kb'] );
		$oversized = array_slice( $oversized, 0, $limit );

		$findings = [];
		if ( ! empty( $oversized ) ) {
			$findings[] = Finding_Formatter::make(
				'media-oversized-' . count( $oversized ),
				'oversized_media_attachments',
				'medium',
				0.9,
				[],
				[
					'count'    => count( $oversized ),
					'min_kb'   => $min_kb,
					'top_item' => $oversized[0],
				],
				[
					'tool'    => 'manage_bulk_operations',
					'summary' => sprintf( 'Found %d oversized image(s) (>=%d KB or >2560px wide). Run a dry-run bulk_media_resize job before resizing.', count( $oversized ), $min_kb ),
				],
				true
			);
		}

		return [
			'scanned_attachments' => $scanned,
			'oversized_count'     => count( $oversized ),
			'min_kb'              => $min_kb,
			'items'               => $oversized,
			'findings'            => $findings,
		];
	}

	/**
	 * Read-only audit of potentially unused image attachments across WordPress,
	 * Gutenberg, Classic HTML, Elementor (Classic + Atomic V4 + templates),
	 * WoodMart options/headers, WooCommerce galleries/categories, and SEO social meta.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_unused_media( int $limit = 20, int $page = 1, float $time_budget_sec = 8.0 ): array {
		$started_at      = microtime( true );
		$time_budget_sec = max( 0.5, min( 30.0, $time_budget_sec ) );
		$limit           = max( 1, min( 50, $limit ) );
		$page            = max( 1, $page );

		$refs            = $this->collect_media_references( $started_at, $time_budget_sec );
		$used_ids        = $refs['ids'];
		$used_paths      = $refs['paths'];
		$budget_exceeded = ! empty( $refs['budget_exceeded'] );

		$q = new WP_Query(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => 500,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			]
		);

		$posts             = is_array( $q->posts ?? null ) ? $q->posts : [];
		$scanned           = 0;
		$used_count        = 0;
		$unused_all        = [];
		$reclaimable_bytes = 0;

		foreach ( $posts as $att ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exceeded = true;
				break;
			}
			if ( ! is_object( $att ) || empty( $att->ID ) ) {
				continue;
			}
			$att_id = (int) $att->ID;
			$scanned++;

			$meta          = get_post_meta( $att_id, '_wp_attachment_metadata', true );
			$meta          = is_array( $meta ) ? $meta : [];
			$attached_file = (string) get_post_meta( $att_id, '_wp_attached_file', true );
			$att_url       = function_exists( 'wp_get_attachment_url' ) ? (string) wp_get_attachment_url( $att_id ) : '';

			if ( $this->is_attachment_referenced( $att_id, $meta, $attached_file, $att_url, $used_ids, $used_paths ) ) {
				$used_count++;
				continue;
			}

			$bytes = (int) ( $meta['filesize'] ?? 0 );
			if ( $bytes <= 0 && function_exists( 'get_attached_file' ) ) {
				$disk_file = (string) get_attached_file( $att_id );
				if ( '' !== $disk_file && file_exists( $disk_file ) ) {
					$fs = @filesize( $disk_file );
					if ( false !== $fs ) {
						$bytes = (int) $fs;
					}
				}
			}

			$reclaimable_bytes += max( 0, $bytes );
			$unused_all[]       = [
				'attachment_id' => $att_id,
				'title'         => (string) ( $att->post_title ?? '' ),
				'url'           => $att_url,
				'attached_file' => $attached_file,
				'mime_type'     => (string) ( $att->post_mime_type ?? '' ),
				'post_parent'   => (int) ( $att->post_parent ?? 0 ),
				'uploaded_at'   => (string) ( $att->post_date ?? '' ),
				'width'         => (int) ( $meta['width'] ?? 0 ),
				'height'        => (int) ( $meta['height'] ?? 0 ),
				'size_bytes'    => $bytes,
				'size_kb'       => round( $bytes / 1024, 1 ),
				'confidence'    => ! empty( $refs['scan_truncated'] ) ? 0.7 : 0.85,
			];
		}

		usort( $unused_all, static fn( array $a, array $b ): int => $b['size_bytes'] <=> $a['size_bytes'] );

		$total_unused = count( $unused_all );
		$total_pages  = max( 1, (int) ceil( $total_unused / $limit ) );
		$offset       = ( $page - 1 ) * $limit;
		$items        = array_slice( $unused_all, $offset, $limit );

		$reclaimable_kb = round( $reclaimable_bytes / 1024, 1 );
		$reclaimable_mb = round( $reclaimable_bytes / 1048576, 2 );

		$scan_truncated = ! empty( $refs['scan_truncated'] ) || $budget_exceeded || $scanned >= 500;
		$elapsed_ms     = (int) round( ( microtime( true ) - $started_at ) * 1000 );

		$findings = [];
		if ( $total_unused > 0 ) {
			$findings[] = Finding_Formatter::make(
				'media-unused-' . $total_unused,
				'unused_media_candidates_detected',
				$reclaimable_mb >= 10.0 ? 'medium' : 'low',
				$scan_truncated ? 0.7 : 0.85,
				[],
				[
					'unused_count'   => $total_unused,
					'reclaimable_kb' => $reclaimable_kb,
					'reclaimable_mb' => $reclaimable_mb,
					'scan_truncated' => $scan_truncated,
					'top_item'       => $unused_all[0],
				],
				[
					'summary' => sprintf(
						'Found %d potentially unused image(s) totaling %.2f MB. Advisory read-only list — verify backup and dynamic CSS/theme usage before manual deletion.',
						$total_unused,
						$reclaimable_mb
					),
				],
				false
			);
		}

		return [
			'advisory_only'       => true,
			'scanned_attachments' => $scanned,
			'used_count'          => $used_count,
			'unused_count'        => $total_unused,
			'reclaimable_bytes'   => $reclaimable_bytes,
			'reclaimable_kb'      => $reclaimable_kb,
			'reclaimable_mb'      => $reclaimable_mb,
			'page'                => $page,
			'limit'               => $limit,
			'total_pages'         => $total_pages,
			'scan_truncated'      => $scan_truncated,
			'partial'             => $budget_exceeded,
			'budget_exceeded'     => $budget_exceeded,
			'time_budget_sec'     => $time_budget_sec,
			'elapsed_ms'          => $elapsed_ms,
			'sources_checked'     => $refs['sources_checked'],
			'safety_note'         => 'Read-only advisory scan. Always take a backup and check dynamic CSS, third-party widgets, or external embeds before deleting files.',
			'items'               => $items,
			'findings'            => $findings,
		];
	}

	/**
	 * Collect referenced attachment IDs and upload paths across WordPress, Elementor,
	 * WoodMart, WooCommerce, and SEO plugin metadata (bounded for shared hosting).
	 *
	 * @return array{ids: array<int, true>, paths: array<string, true>, sources_checked: array<int, string>, scan_truncated: bool, budget_exceeded: bool}
	 */
	private function collect_media_references( float $started_at = 0.0, float $time_budget_sec = 8.0 ): array {
		global $wpdb;

		if ( $started_at <= 0.0 ) {
			$started_at = microtime( true );
		}
		$ids             = [];
		$paths           = [];
		$sources_checked = [ 'site_identity_and_theme_options', 'seo_global_options' ];
		$scan_truncated  = false;
		$budget_exceeded = false;

		// 1. Site identity & active theme / WoodMart options.
		foreach ( [ 'site_icon', 'custom_logo' ] as $id_opt ) {
			$val = (int) get_option( $id_opt, 0 );
			if ( $val > 0 ) {
				$ids[ $val ] = true;
			}
		}

		$stylesheet  = (string) get_option( 'stylesheet', '' );
		$option_keys = [
			'xts-woodmart-options',
			'whb_default_header',
			'rank-math-options-titles',
			'wpseo_titles',
			'wpseo_social',
			'seopress_social_option_name',
			'aioseo_options',
		];
		if ( '' !== $stylesheet ) {
			$option_keys[] = 'theme_mods_' . $stylesheet;
		}
		foreach ( $option_keys as $opt_key ) {
			$opt_val = get_option( $opt_key, null );
			if ( null !== $opt_val && '' !== $opt_val && false !== $opt_val ) {
				$this->extract_references_from_mixed( $opt_val, $ids, $paths );
			}
		}

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return [
				'ids'             => $ids,
				'paths'           => $paths,
				'sources_checked' => $sources_checked,
				'scan_truncated'  => $scan_truncated,
				'budget_exceeded' => $budget_exceeded,
			];
		}

		// Additional WoodMart Header Builder options (whb_*).
		if ( ! empty( $wpdb->options ) ) {
			$whb_like = $wpdb->esc_like( 'whb_' ) . '%';
			$whb_vals = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d",
					$whb_like,
					20
				)
			);
			if ( is_array( $whb_vals ) ) {
				foreach ( $whb_vals as $raw_whb ) {
					$unser = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $raw_whb ) : $raw_whb;
					$this->extract_references_from_mixed( $unser, $ids, $paths );
				}
			}
		}

		// 2. Post meta: featured images, WooCommerce galleries, and SEO OG/Twitter images.
		if ( ! empty( $wpdb->postmeta ) ) {
			$sources_checked[] = 'post_meta_thumbnails_galleries_seo';
			$meta_keys         = [
				'_thumbnail_id',
				'_product_image_gallery',
				'rank_math_facebook_image_id',
				'rank_math_twitter_image_id',
				'rank_math_facebook_image',
				'rank_math_twitter_image',
				'_yoast_wpseo_opengraph-image-id',
				'_yoast_wpseo_twitter-image-id',
				'_yoast_wpseo_opengraph-image',
				'_yoast_wpseo_twitter-image',
				'_seopress_social_fb_img_attachment_id',
				'_seopress_social_twitter_img_attachment_id',
				'_seopress_social_fb_img',
				'_seopress_social_twitter_img',
			];
			$placeholders = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );
			$meta_vals    = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ({$placeholders}) LIMIT %d",
					...array_merge( $meta_keys, [ 5000 ] )
				)
			);
			if ( is_array( $meta_vals ) ) {
				if ( count( $meta_vals ) >= 5000 ) {
					$scan_truncated = true;
				}
				foreach ( $meta_vals as $mv ) {
					$mv_str = trim( (string) $mv );
					if ( '' === $mv_str ) {
						continue;
					}
					if ( preg_match( '/^\d+(?:\s*,\s*\d+)*$/', $mv_str ) ) {
						foreach ( explode( ',', $mv_str ) as $id_part ) {
							$int_id = (int) trim( $id_part );
							if ( $int_id > 0 ) {
								$ids[ $int_id ] = true;
							}
						}
					} else {
						$this->extract_references_from_text( $mv_str, $ids, $paths, false );
					}
				}
			}
		}

		// 3. Term meta: WooCommerce category thumbnails & SEO term social images.
		if ( ! empty( $wpdb->termmeta ) ) {
			$sources_checked[] = 'term_meta_thumbnails_seo';
			$tkeys             = [ 'thumbnail_id', 'image', 'rank_math_facebook_image_id', 'rank_math_twitter_image_id' ];
			$tplaceholders     = implode( ', ', array_fill( 0, count( $tkeys ), '%s' ) );
			$tvals             = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->termmeta} WHERE meta_key IN ({$tplaceholders}) LIMIT %d",
					...array_merge( $tkeys, [ 2000 ] )
				)
			);
			if ( is_array( $tvals ) ) {
				if ( count( $tvals ) >= 2000 ) {
					$scan_truncated = true;
				}
				foreach ( $tvals as $tv ) {
					$tv_str = trim( (string) $tv );
					if ( ctype_digit( $tv_str ) && (int) $tv_str > 0 ) {
						$ids[ (int) $tv_str ] = true;
					} elseif ( '' !== $tv_str ) {
						$this->extract_references_from_text( $tv_str, $ids, $paths, false );
					}
				}
			}
		}

		// 4. Elementor _elementor_data (batched to avoid shared-hosting memory spikes).
		if ( ! empty( $wpdb->postmeta ) && ! empty( $wpdb->posts ) && ! $budget_exceeded ) {
			$sources_checked[] = 'elementor_data_and_templates';
			$el_batch_size     = 50;
			$el_max_rows       = 1000;
			$el_offset         = 0;

			while ( $el_offset < $el_max_rows ) {
				if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$budget_exceeded = true;
					$scan_truncated  = true;
					break;
				}
				$el_rows = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type != %s AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit') LIMIT %d OFFSET %d",
						'_elementor_data',
						'revision',
						$el_batch_size,
						$el_offset
					)
				);
				if ( ! is_array( $el_rows ) || empty( $el_rows ) ) {
					break;
				}
				$row_count = count( $el_rows );
				foreach ( $el_rows as $el_json ) {
					if ( is_string( $el_json ) && '' !== $el_json ) {
						$this->extract_references_from_text( $el_json, $ids, $paths, true );
					}
					unset( $el_json );
				}
				unset( $el_rows );
				$el_offset += $row_count;
				if ( $row_count < $el_batch_size ) {
					break;
				}
				if ( $el_offset >= $el_max_rows ) {
					$scan_truncated = true;
				}
			}
		}

		// 5. Post content (batched Classic HTML, Gutenberg blocks, WoodMart cms_block, wp_block).
		if ( ! empty( $wpdb->posts ) && ! $budget_exceeded ) {
			$sources_checked[]  = 'post_content_gutenberg_classic_blocks';
			$content_batch_size = 100;
			$content_max_rows   = 1500;
			$content_offset     = 0;

			while ( $content_offset < $content_max_rows ) {
				if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$budget_exceeded = true;
					$scan_truncated  = true;
					break;
				}
				$contents = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('revision', 'attachment', 'nav_menu_item', 'oembed_cache', 'customize_changeset', 'wp_navigation') AND post_status NOT IN ('trash', 'auto-draft') AND post_content != '' LIMIT %d OFFSET %d",
						$content_batch_size,
						$content_offset
					)
				);
				if ( ! is_array( $contents ) || empty( $contents ) ) {
					break;
				}
				$row_count = count( $contents );
				foreach ( $contents as $content ) {
					if ( is_string( $content ) && '' !== $content ) {
						$this->extract_references_from_text( $content, $ids, $paths, false );
					}
					unset( $content );
				}
				unset( $contents );
				$content_offset += $row_count;
				if ( $row_count < $content_batch_size ) {
					break;
				}
				if ( $content_offset >= $content_max_rows ) {
					$scan_truncated = true;
				}
			}
		}

		return [
			'ids'             => $ids,
			'paths'           => $paths,
			'sources_checked' => $sources_checked,
			'scan_truncated'  => $scan_truncated,
			'budget_exceeded' => $budget_exceeded,
		];
	}

	/**
	 * Recursively extract image IDs and upload paths from options/theme_mods arrays or strings.
	 *
	 * @param mixed              $value
	 * @param array<int, true>   $ids
	 * @param array<string,true> $paths
	 */
	private function extract_references_from_mixed( $value, array &$ids, array &$paths, int $depth = 0, string $parent_key = '' ): void {
		if ( $depth > 8 ) {
			return;
		}
		if ( is_string( $value ) ) {
			if ( '' !== $value ) {
				$this->extract_references_from_text( $value, $ids, $paths, false );
			}
			return;
		}
		if ( is_int( $value ) ) {
			if ( $value > 0 && preg_match( '/(?:logo|icon|image|img|avatar|banner|bg|thumb|photo|favicon|media)/i', $parent_key ) ) {
				$ids[ $value ] = true;
			}
			return;
		}
		if ( ! is_array( $value ) ) {
			return;
		}

		if ( isset( $value['id'] ) && ( is_int( $value['id'] ) || ( is_string( $value['id'] ) && ctype_digit( $value['id'] ) ) ) ) {
			$has_media_hint = isset( $value['url'] ) || isset( $value['thumbnail'] ) || isset( $value['source'] )
				|| preg_match( '/(?:logo|icon|image|img|avatar|banner|bg|thumb|photo|favicon|media)/i', $parent_key );
			if ( $has_media_hint && (int) $value['id'] > 0 ) {
				$ids[ (int) $value['id'] ] = true;
			}
		}

		foreach ( $value as $k => $v ) {
			$k_str = is_string( $k ) ? $k : $parent_key;
			if ( is_string( $v ) && ctype_digit( $v ) && (int) $v > 0
				&& preg_match( '/(?:logo|icon|image|img|avatar|banner|bg|thumb|photo|favicon|media)/i', $k_str )
			) {
				$ids[ (int) $v ] = true;
			}
			$this->extract_references_from_mixed( $v, $ids, $paths, $depth + 1, $k_str );
		}
	}

	/**
	 * Extract attachment IDs and /wp-content/uploads/ paths from HTML or Elementor JSON.
	 *
	 * @param array<int, true>   $ids
	 * @param array<string,true> $paths
	 */
	private function extract_references_from_text( string $text, array &$ids, array &$paths, bool $is_elementor ): void {
		$normalized = $is_elementor ? str_replace( '\\/', '/', $text ) : $text;

		if ( preg_match_all( '/wp-image-(\d+)/i', $normalized, $m ) ) {
			foreach ( $m[1] as $raw_id ) {
				$int_id = (int) $raw_id;
				if ( $int_id > 0 ) {
					$ids[ $int_id ] = true;
				}
			}
		}

		if ( $is_elementor ) {
			// Elementor image objects: {"url":"...","id":123} or {"id":123,"url":"..."} or Atomic V4 {"id":{"$$type":"number","value":123}}.
			if ( preg_match_all( '/"(?:url|source)"\s*:\s*"[^"]*"\s*,\s*"id"\s*:\s*"?(\d+)"?|"id"\s*:\s*"?(\d+)"?\s*,\s*"(?:url|size|source)"/i', $normalized, $em ) ) {
				foreach ( $em[1] as $raw_id ) {
					if ( '' !== $raw_id && (int) $raw_id > 0 ) {
						$ids[ (int) $raw_id ] = true;
					}
				}
				foreach ( $em[2] as $raw_id ) {
					if ( '' !== $raw_id && (int) $raw_id > 0 ) {
						$ids[ (int) $raw_id ] = true;
					}
				}
			}
			if ( preg_match_all( '/"image"\s*:\s*\{[^{}]{0,250}"value"\s*:\s*(\d+)/i', $normalized, $am ) ) {
				foreach ( $am[1] as $raw_id ) {
					if ( (int) $raw_id > 0 ) {
						$ids[ (int) $raw_id ] = true;
					}
				}
			}
		} else {
			// Gutenberg image/cover/media-text blocks & gallery shortcodes.
			if ( preg_match_all( '/<!--\s*wp:(?:image|cover|media-text|gallery)\s+\{[^}]{0,400}"(?:id|mediaId)"\s*:\s*(\d+)/i', $normalized, $gm ) ) {
				foreach ( $gm[1] as $raw_id ) {
					if ( (int) $raw_id > 0 ) {
						$ids[ (int) $raw_id ] = true;
					}
				}
			}
			if ( preg_match_all( '/\[gallery[^\]]*ids=["\']([\d,\s]+)["\']/i', $normalized, $sm ) ) {
				foreach ( $sm[1] as $csv ) {
					foreach ( explode( ',', $csv ) as $raw_id ) {
						$int_id = (int) trim( $raw_id );
						if ( $int_id > 0 ) {
							$ids[ $int_id ] = true;
						}
					}
				}
			}
		}

		// Extract /wp-content/uploads/... paths (supports Persian/URL-encoded filenames).
		if ( preg_match_all( '~(?:wp-content/uploads/)([^\s"\'<>\\\\)\\}?#]+)~i', $normalized, $um ) ) {
			foreach ( $um[1] as $rel ) {
				$norm_path = $this->normalize_upload_path( $rel );
				if ( '' !== $norm_path ) {
					$paths[ $norm_path ] = true;
				}
			}
		}
	}

	private function normalize_upload_path( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		$raw = str_replace( '\\', '/', $raw );
		$pos = stripos( $raw, 'wp-content/uploads/' );
		if ( false !== $pos ) {
			$raw = substr( $raw, $pos + 19 );
		}
		$qpos = strpos( $raw, '?' );
		if ( false !== $qpos ) {
			$raw = substr( $raw, 0, $qpos );
		}
		$hpos = strpos( $raw, '#' );
		if ( false !== $hpos ) {
			$raw = substr( $raw, 0, $hpos );
		}
		$raw = ltrim( rawurldecode( $raw ), '/' );
		return strtolower( $raw );
	}

	/**
	 * Determine whether an attachment is referenced by ID, full path, thumbnail size, or -scaled counterpart.
	 *
	 * @param array<string, mixed> $meta
	 * @param array<int, true>     $used_ids
	 * @param array<string, true>  $used_paths
	 */
	private function is_attachment_referenced(
		int $att_id,
		array $meta,
		string $attached_file,
		string $att_url,
		array $used_ids,
		array $used_paths
	): bool {
		if ( isset( $used_ids[ $att_id ] ) ) {
			return true;
		}

		$candidates = [];
		foreach ( [ $attached_file, (string) ( $meta['file'] ?? '' ), $att_url ] as $raw_ref ) {
			$norm = $this->normalize_upload_path( $raw_ref );
			if ( '' !== $norm ) {
				$candidates[ $norm ] = true;
			}
		}

		$dir = '';
		if ( ! empty( $candidates ) ) {
			$first = (string) array_key_first( $candidates );
			$d     = dirname( $first );
			$dir   = ( '.' === $d || '/' === $d ) ? '' : ( $d . '/' );
		}

		if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
			$orig_norm = $this->normalize_upload_path( $dir . ltrim( $meta['original_image'], '/' ) );
			if ( '' !== $orig_norm ) {
				$candidates[ $orig_norm ] = true;
			}
		}

		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size_info ) {
				if ( is_array( $size_info ) && ! empty( $size_info['file'] ) && is_string( $size_info['file'] ) ) {
					$sz_norm = $this->normalize_upload_path( $dir . ltrim( $size_info['file'], '/' ) );
					if ( '' !== $sz_norm ) {
						$candidates[ $sz_norm ] = true;
					}
				}
			}
		}

		// Also include unscaled counterpart if filename ends with -scaled.{ext}.
		foreach ( array_keys( $candidates ) as $cand ) {
			$unscaled = preg_replace( '/-scaled(\.[a-z0-9]+)$/i', '$1', $cand );
			if ( is_string( $unscaled ) && '' !== $unscaled && $unscaled !== $cand ) {
				$candidates[ $unscaled ] = true;
			}
		}

		foreach ( array_keys( $candidates ) as $cand ) {
			if ( isset( $used_paths[ $cand ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array{ok: bool, state: string, html: string, waf_signature: string, error: string}
	 */
	private function resolve_html( string $url, ?string $prefetched_html ): array {
		if ( null !== $prefetched_html ) {
			return [
				'ok'            => true,
				'state'         => Safe_HTTP_Probe::STATE_OK,
				'html'          => $prefetched_html,
				'waf_signature' => '',
				'error'         => '',
			];
		}

		$probe = Safe_HTTP_Probe::probe(
			$url,
			[
				'same_site_only' => true,
				'include_body'   => true,
				'timeout'        => 5,
			]
		);

		return [
			'ok'            => ! empty( $probe['ok'] ),
			'state'         => (string) ( $probe['state'] ?? Safe_HTTP_Probe::STATE_NETWORK_ERROR ),
			'html'          => (string) ( $probe['body'] ?? '' ),
			'waf_signature' => (string) ( $probe['waf_signature'] ?? '' ),
			'error'         => (string) ( $probe['error'] ?? '' ),
		];
	}

	private function load_dom( string $html ): DOMDocument {
		$dom  = new DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return $dom;
	}

	private function is_candidate_content_image( DOMElement $img ): bool {
		$src = strtolower( $this->get_image_src( $img ) );
		if ( '' === $src || str_starts_with( $src, 'data:image/svg+xml' ) ) {
			return false;
		}
		$w = (int) $img->getAttribute( 'width' );
		$h = (int) $img->getAttribute( 'height' );
		if ( ( $w > 0 && $w <= 40 ) || ( $h > 0 && $h <= 40 ) ) {
			return false;
		}
		return true;
	}

	private function get_image_src( DOMElement $img ): string {
		$src = trim( $img->getAttribute( 'src' ) );
		if ( '' === $src ) {
			$src = trim( $img->getAttribute( 'data-src' ) );
		}
		return $src;
	}

	private function attribute_asset_owner( string $asset_url, string $site_host ): string {
		if ( preg_match( '#/wp-content/plugins/([^/]+)/#i', $asset_url, $m ) ) {
			return 'plugin:' . strtolower( $m[1] );
		}
		if ( preg_match( '#/wp-content/themes/([^/]+)/#i', $asset_url, $m ) ) {
			return 'theme:' . strtolower( $m[1] );
		}
		if ( preg_match( '#/wp-(?:includes|admin)/#i', $asset_url ) ) {
			return 'wp_core';
		}

		$host = strtolower( (string) wp_parse_url( $asset_url, PHP_URL_HOST ) );
		if ( '' !== $host && '' !== $site_host && $host !== $site_host ) {
			return 'third_party:' . $host;
		}
		return 'site_other';
	}
}
