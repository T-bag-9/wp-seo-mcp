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
