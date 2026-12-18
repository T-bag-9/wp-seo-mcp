<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Performance;

use DOMDocument;
use DOMElement;
use DOMXPath;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\Integrations\Snapshot_Store;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deep read-only auditor for Elementor (_elementor_data & _elementor_css), WoodMart theme
 * options, heavy iframes/chat widgets (diagnostics-only, zero DOM rewriting), and template
 * performance matrix correlated with stored CWV mobile snapshots.
 */
class Perf_Builder_Auditor {

	public const CSS_BLOAT_WARNING_BYTES  = 1048576; // 1 MB
	public const CSS_BLOAT_CRITICAL_BYTES = 3145728; // 3 MB

	private const HEAVY_WIDGETS = [
		'wd_products',
		'slides',
		'lottie',
		'posts',
		'woocommerce-products',
		'video',
		'google_maps',
		'image-carousel',
		'media-carousel',
		'table-of-contents',
		'loop-grid',
	];

	private const CHAT_SCRIPT_HOSTS = [
		'goftino.com',
		'crisp.chat',
		'raychat.io',
		'tawk.to',
		'intercom.io',
		'tidio.co',
		'imber.live',
	];

	private Guard $guard;
	private Snapshot_Store $snapshots;

	public function __construct( Guard $guard, ?Snapshot_Store $snapshots = null ) {
		$this->guard     = $guard;
		$this->snapshots = $snapshots ?? new Snapshot_Store();
	}

	/**
	 * Deep Elementor audit: widget-to-bloat attribution, section vs flexbox container ratio,
	 * first-section hero background-image LCP risk, and global Elementor optimization settings.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function audit_elementor_deep( int $post_id = 0, int $limit = 10 ) {
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$posts = [ $post ];
		} else {
			$limit = max( 1, min( 20, $limit ) );
			$query = new WP_Query(
				[
					'post_type'      => $this->guard->get_allowed_post_types(),
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'has_password'   => false,
					'meta_key'       => '_elementor_edit_mode',
					'meta_value'     => 'builder',
					'no_found_rows'  => true,
				]
			);
			$posts = is_array( $query->posts ?? null ) ? $query->posts : [];
		}

		$findings        = [];
		$global_settings = $this->inspect_elementor_global_settings( $findings );
		$pages           = [];

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$pid      = (int) $post->ID;
			$raw_data = (string) get_post_meta( $pid, '_elementor_data', true );
			$elements = '' !== trim( $raw_data ) ? json_decode( $raw_data, true ) : [];
			if ( ! is_array( $elements ) ) {
				$elements = [];
			}

			$widget_counts    = [];
			$heavy_widgets    = [];
			$legacy_sections  = 0;
			$flex_containers  = 0;
			$total_widgets    = 0;

			$this->walk_elementor_tree(
				$elements,
				$widget_counts,
				$heavy_widgets,
				$legacy_sections,
				$flex_containers,
				$total_widgets
			);

			arsort( $widget_counts, SORT_NUMERIC );
			arsort( $heavy_widgets, SORT_NUMERIC );
			$heavy_total = array_sum( $heavy_widgets );

			// First-section hero background image LCP check.
			$hero_bg_url = '';
			if ( ! empty( $elements[0] ) && is_array( $elements[0] ) ) {
				$first_settings = is_array( $elements[0]['settings'] ?? null ) ? $elements[0]['settings'] : [];
				if ( ! empty( $first_settings['background_image']['url'] ) && is_string( $first_settings['background_image']['url'] ) ) {
					$hero_bg_url = trim( $first_settings['background_image']['url'] );
				} elseif ( ! empty( $first_settings['background_overlay_image']['url'] ) && is_string( $first_settings['background_overlay_image']['url'] ) ) {
					$hero_bg_url = trim( $first_settings['background_overlay_image']['url'] );
				}
			}

			$total_containers = $legacy_sections + $flex_containers;
			$flex_ratio_pct   = $total_containers > 0 ? round( ( $flex_containers / $total_containers ) * 100, 1 ) : 0.0;
			$permalink        = (string) get_permalink( $pid );

			if ( $heavy_total >= 3 || $total_widgets > 80 ) {
				$findings[] = Finding_Formatter::make(
					'el-deep-heavy-' . $pid,
					'heavy_elementor_widgets_detected',
					'high',
					0.9,
					'' !== $permalink ? [ $permalink ] : [],
					[
						'post_id'            => $pid,
						'widget_count'       => $total_widgets,
						'heavy_widget_count' => $heavy_total,
						'heavy_widgets'      => $heavy_widgets,
					],
					[ 'summary' => sprintf( 'Elementor page #%d has %d widgets (%d heavy widget instances). Replace or simplify heavy sliders/grids/carousels.', $pid, $total_widgets, $heavy_total ) ],
					false
				);
			}

			if ( $legacy_sections >= 5 ) {
				$findings[] = Finding_Formatter::make(
					'el-deep-legacy-' . $pid,
					'legacy_elementor_sections_detected',
					'medium',
					0.85,
					'' !== $permalink ? [ $permalink ] : [],
					[
						'post_id'                  => $pid,
						'legacy_sections_count'    => $legacy_sections,
						'flexbox_containers_count' => $flex_containers,
						'flexbox_ratio_pct'        => $flex_ratio_pct,
					],
					[ 'summary' => 'Convert legacy Elementor Section/Column wrappers to Flexbox/Grid Containers to reduce DOM depth and wrapper nodes.' ],
					false
				);
			}

			if ( '' !== $hero_bg_url ) {
				$findings[] = Finding_Formatter::make(
					'el-deep-hero-bg-' . $pid,
					'elementor_hero_background_image_lcp',
					'medium',
					0.85,
					'' !== $permalink ? [ $permalink ] : [],
					[ 'post_id' => $pid, 'background_image_url' => $hero_bg_url ],
					[
						'tool'    => 'manage_performance_optimizations',
						'summary' => 'Top Elementor hero section uses a CSS background image (late LCP discovery). Prefer an Image widget with fetchpriority="high" or preload it via lcp_image_preload_url.',
						'params'  => [ 'action' => 'preview_tweaks', 'tweaks' => [ 'lcp_image_preload_url' => $hero_bg_url ] ],
					],
					true
				);
			}

			$pages[] = [
				'post_id'                  => $pid,
				'title'                    => (string) $post->post_title,
				'widget_count'             => $total_widgets,
				'heavy_widget_count'       => $heavy_total,
				'heavy_widgets'            => $heavy_widgets,
				'widget_breakdown'         => $widget_counts,
				'legacy_sections_count'    => $legacy_sections,
				'flexbox_containers_count' => $flex_containers,
				'flexbox_ratio_pct'        => $flex_ratio_pct,
				'hero_background_image'    => $hero_bg_url,
			];
		}

		return [
			'action'          => 'builder_perf_deep',
			'scanned_pages'   => count( $pages ),
			'global_settings' => $global_settings,
			'pages'           => $pages,
			'findings'        => $findings,
		];
	}

	/**
	 * Audit _elementor_css postmeta bloat (total bytes/rows + top offending posts).
	 *
	 * @return array<string, mixed>
	 */
	public function audit_elementor_css_bloat( int $top_limit = 15 ): array {
		global $wpdb;

		$top_limit = max( 1, min( 30, $top_limit ) );
		$sum_row   = $wpdb->get_row(
			"SELECT COUNT(*) AS total_rows, COALESCE(SUM(LENGTH(meta_value)), 0) AS total_bytes FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_css'",
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		$total_rows  = (int) ( $sum_row['total_rows'] ?? 0 );
		$total_bytes = (int) ( $sum_row['total_bytes'] ?? 0 );
		$total_kb    = round( $total_bytes / 1024, 2 );

		$status = 'ok';
		if ( $total_bytes > self::CSS_BLOAT_CRITICAL_BYTES ) {
			$status = 'critical';
		} elseif ( $total_bytes >= self::CSS_BLOAT_WARNING_BYTES ) {
			$status = 'warning';
		}

		$top_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, LENGTH(meta_value) AS size_bytes FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_css' ORDER BY size_bytes DESC LIMIT %d",
				$top_limit
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);

		$top_posts = [];
		foreach ( is_array( $top_rows ) ? $top_rows : [] as $r ) {
			$pid   = (int) ( $r['post_id'] ?? 0 );
			$bytes = (int) ( $r['size_bytes'] ?? 0 );
			$post  = $pid > 0 ? get_post( $pid ) : null;
			$top_posts[] = [
				'post_id'    => $pid,
				'title'      => $post ? (string) $post->post_title : 'Post #' . $pid,
				'size_bytes' => $bytes,
				'size_kb'    => round( $bytes / 1024, 2 ),
			];
		}

		$findings = [];
		if ( 'warning' === $status || 'critical' === $status ) {
			$findings[] = Finding_Formatter::make(
				'el-css-bloat-' . $status,
				'elementor_css_postmeta_bloat',
				'critical' === $status ? 'critical' : 'medium',
				0.95,
				[],
				[
					'status'      => $status,
					'total_rows'  => $total_rows,
					'total_bytes' => $total_bytes,
					'total_kb'    => $total_kb,
					'top_posts'   => array_slice( $top_posts, 0, 5 ),
				],
				[ 'summary' => sprintf( '_elementor_css postmeta totals %.1f KB across %d rows (%s). Regenerate Elementor CSS files and switch CSS Print Method to External File.', $total_kb, $total_rows, $status ) ],
				false
			);
		}

		return [
			'action'         => 'elementor_css_bloat',
			'status'         => $status,
			'total_rows'     => $total_rows,
			'total_bytes'    => $total_bytes,
			'total_kb'       => $total_kb,
			'warning_bytes'  => self::CSS_BLOAT_WARNING_BYTES,
			'critical_bytes' => self::CSS_BLOAT_CRITICAL_BYTES,
			'top_posts'      => $top_posts,
			'findings'       => $findings,
		];
	}

	/**
	 * Read-only WoodMart performance advisor inspecting xts-woodmart-options.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_woodmart_performance(): array {
		$opts   = get_option( 'xts-woodmart-options', [] );
		$active = defined( 'WOODMART_VERSION' ) || ( is_array( $opts ) && ! empty( $opts ) );
		if ( ! $active ) {
			return [
				'action'                   => 'woodmart_audit',
				'woodmart_active'          => false,
				'recommended_config_diffs' => [],
				'findings'                 => [],
			];
		}

		$opts     = is_array( $opts ) ? $opts : [];
		$diffs    = [];
		$findings = [];

		$combined_js  = ! empty( $opts['combined_js'] );
		$combined_css = ! empty( $opts['combined_css'] );
		if ( $combined_js || $combined_css ) {
			$diffs[] = [
				'setting'     => 'combined_js / combined_css',
				'current'     => 'enabled',
				'recommended' => 'disabled',
				'reason'      => 'WoodMart asset combining is counterproductive on HTTP/2+ and conflicts with LiteSpeed/WP Rocket.',
			];
			$findings[] = Finding_Formatter::make(
				'wm-combined-assets',
				'woodmart_combined_assets_enabled',
				'medium',
				0.9,
				[],
				[ 'combined_js' => $combined_js, 'combined_css' => $combined_css ],
				[ 'summary' => 'Disable Combine JS/CSS in WoodMart -> Performance -> JS/CSS.' ],
				false
			);
		}

		if ( empty( $opts['disable_gutenberg_css'] ) && ( defined( 'ELEMENTOR_VERSION' ) || 'external' === (string) get_option( 'elementor_css_print_method', '' ) ) ) {
			$diffs[] = [
				'setting'     => 'disable_gutenberg_css',
				'current'     => 'disabled',
				'recommended' => 'enabled',
				'reason'      => 'Site uses Elementor; disabling unused Gutenberg block CSS reduces stylesheet weight.',
			];
			$findings[] = Finding_Formatter::make(
				'wm-gutenberg-css',
				'woodmart_gutenberg_css_unneeded',
				'low',
				0.75,
				[],
				[ 'disable_gutenberg_css' => false ],
				[ 'summary' => 'Consider enabling Disable Gutenberg Styles in WoodMart -> Performance -> CSS on Elementor-built sites.' ],
				false
			);
		}

		if ( empty( $opts['font_icon_woff2_preload'] ) ) {
			$diffs[] = [
				'setting'     => 'font_icon_woff2_preload',
				'current'     => 'disabled',
				'recommended' => 'enabled',
				'reason'      => 'Preloading WoodMart icon font WOFF2 improves icon paint speed and reduces CLS.',
			];
			$findings[] = Finding_Formatter::make(
				'wm-icon-preload',
				'woodmart_icon_font_preload_missing',
				'low',
				0.75,
				[],
				[ 'font_icon_woff2_preload' => false ],
				[ 'summary' => 'Enable WoodMart icon font WOFF2 preload under Performance -> Fonts & Icons.' ],
				false
			);
		}

		$stack = ( new Perf_Cache_Bridge() )->detect_cache_stack();
		if ( ! empty( $opts['lazy_loading'] ) && ! empty( $stack['active_page_caches'] ) ) {
			$diffs[] = [
				'setting'     => 'lazy_loading',
				'current'     => 'enabled',
				'recommended' => 'disabled (keep only one lazy-loader active)',
				'reason'      => 'WoodMart lazy loading conflicts with active page-cache plugin lazy loading (' . implode( ', ', $stack['active_page_caches'] ) . ').',
			];
			$findings[] = Finding_Formatter::make(
				'wm-double-lazy',
				'woodmart_double_lazy_loading_conflict',
				'medium',
				0.85,
				[],
				[
					'woodmart_lazy_loading' => true,
					'active_page_caches'    => $stack['active_page_caches'],
				],
				[ 'summary' => 'Disable either WoodMart Lazy Loading or your cache plugin lazy loading to prevent double lazy-loading bugs.' ],
				false
			);
		}

		return [
			'action'                   => 'woodmart_audit',
			'woodmart_active'          => true,
			'recommended_config_diffs' => $diffs,
			'findings'                 => $findings,
		];
	}

	/**
	 * Diagnostics-only heavy embed auditor (Aparat, YouTube, Vimeo, Google Maps, chat widgets).
	 * NEVER rewrites DOM or wraps iframes.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function audit_heavy_embeds( int $post_id = 0, string $url = '', ?string $prefetched_html = null ) {
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$target_url = (string) get_permalink( $post_id );
		} else {
			$target_url = '' !== trim( $url ) ? trim( $url ) : home_url( '/' );
		}

		if ( null === $prefetched_html ) {
			$probe = Safe_HTTP_Probe::probe(
				$target_url,
				[
					'same_site_only' => true,
					'include_body'   => true,
					'timeout'        => 5,
				]
			);
			if ( empty( $probe['ok'] ) ) {
				return [
					'action'        => 'heavy_embeds',
					'url'           => $target_url,
					'post_id'       => $post_id,
					'probe_state'   => (string) ( $probe['state'] ?? Safe_HTTP_Probe::STATE_NETWORK_ERROR ),
					'waf_signature' => (string) ( $probe['waf_signature'] ?? '' ),
					'error'         => (string) ( $probe['error'] ?? '' ),
					'iframes'       => [],
					'chat_widgets'  => [],
					'findings'      => [],
				];
			}
			$html        = (string) ( $probe['body'] ?? '' );
			$probe_state = (string) ( $probe['state'] ?? Safe_HTTP_Probe::STATE_OK );
		} else {
			$html        = $prefetched_html;
			$probe_state = Safe_HTTP_Probe::STATE_OK;
		}

		$dom          = new DOMDocument();
		$prev         = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xpath = new DOMXPath( $dom );

		$iframes       = [];
		$eager_iframes = [];
		$chat_widgets  = [];

		$iframe_nodes = $xpath->query( '//iframe' );
		if ( $iframe_nodes ) {
			foreach ( $iframe_nodes as $if ) {
				if ( ! $if instanceof DOMElement ) {
					continue;
				}
				$src = trim( $if->getAttribute( 'src' ) );
				if ( '' === $src ) {
					$src = trim( $if->getAttribute( 'data-src' ) );
				}
				$loading  = strtolower( trim( $if->getAttribute( 'loading' ) ) );
				$provider = $this->classify_embed_provider( $src );
				$is_lazy  = 'lazy' === $loading;

				$entry = [
					'src'      => $src,
					'provider' => $provider,
					'loading'  => '' !== $loading ? $loading : 'eager',
					'is_lazy'  => $is_lazy,
				];
				$iframes[] = $entry;
				if ( ! $is_lazy ) {
					$eager_iframes[] = $entry;
				}
			}
		}

		$script_nodes = $xpath->query( '//script[@src]' );
		if ( $script_nodes ) {
			foreach ( $script_nodes as $sn ) {
				if ( ! $sn instanceof DOMElement ) {
					continue;
				}
				$src   = trim( $sn->getAttribute( 'src' ) );
				$lower = strtolower( $src );
				foreach ( self::CHAT_SCRIPT_HOSTS as $host ) {
					if ( str_contains( $lower, $host ) ) {
						$is_async = $sn->hasAttribute( 'async' ) || $sn->hasAttribute( 'defer' );
						$chat_widgets[] = [
							'src'      => $src,
							'provider' => $host,
							'deferred' => $is_async,
						];
						break;
					}
				}
			}
		}

		$findings  = [];
		$id_suffix = $post_id > 0 ? (string) $post_id : substr( md5( $target_url ), 0, 8 );
		if ( ! empty( $eager_iframes ) ) {
			$findings[] = Finding_Formatter::make(
				'embeds-eager-' . $id_suffix,
				'eager_heavy_iframes_detected',
				count( $eager_iframes ) >= 2 ? 'high' : 'medium',
				0.9,
				[ $target_url ],
				[ 'eager_iframes' => $eager_iframes ],
				[ 'summary' => 'Add loading="lazy" or use your cache plugin\'s iframe facade for Aparat/YouTube/Vimeo/Maps embeds.' ],
				false
			);
		}
		if ( ! empty( $chat_widgets ) ) {
			$findings[] = Finding_Formatter::make(
				'embeds-chat-' . $id_suffix,
				'third_party_chat_widget_impact',
				'medium',
				0.85,
				[ $target_url ],
				[ 'chat_widgets' => $chat_widgets ],
				[ 'summary' => 'Third-party chat widget scripts detected. Delay chat widget loading until user interaction/scroll to protect INP and TBT.' ],
				false
			);
		}

		return [
			'action'       => 'heavy_embeds',
			'url'          => $target_url,
			'post_id'      => $post_id,
			'probe_state'  => $probe_state,
			'iframes'      => $iframes,
			'chat_widgets' => $chat_widgets,
			'findings'     => $findings,
		];
	}

	/**
	 * Template performance matrix grouped by {builder}:{template} and correlated with
	 * latest stored CWV mobile snapshots in Snapshot_Store.
	 *
	 * @return array<string, mixed>
	 */
	public function audit_template_performance( int $limit = 50 ): array {
		$limit = max( 10, min( 100, $limit ) );
		$q     = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'has_password'   => false,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			]
		);
		$posts = is_array( $q->posts ?? null ) ? $q->posts : [];

		$matrix = [];
		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$pid     = (int) $post->ID;
			$el_mode = (string) get_post_meta( $pid, '_elementor_edit_mode', true );
			$el_raw  = (string) get_post_meta( $pid, '_elementor_data', true );

			if ( 'builder' === $el_mode || '' !== $el_raw ) {
				$builder = 'elementor';
			} elseif ( false !== strpos( (string) ( $post->post_content ?? '' ), '<!-- wp:' ) ) {
				$builder = 'gutenberg';
			} else {
				$builder = 'classic';
			}

			$tpl = trim( (string) get_post_meta( $pid, '_wp_page_template', true ) );
			if ( '' === $tpl ) {
				$tpl = 'default';
			}
			$key = $builder . ':' . $tpl;

			if ( ! isset( $matrix[ $key ] ) ) {
				$matrix[ $key ] = [
					'template_key'       => $key,
					'builder'            => $builder,
					'template'           => $tpl,
					'pages_count'        => 0,
					'_widget_sum'        => 0,
					'_widget_pages'      => 0,
					'_css_bytes_sum'     => 0,
					'_lcp_sum'           => 0.0,
					'_perf_sum'          => 0.0,
					'cwv_samples_count'  => 0,
				];
			}

			$matrix[ $key ]['pages_count']++;

			if ( 'elementor' === $builder && '' !== $el_raw ) {
				$decoded = json_decode( $el_raw, true );
				if ( is_array( $decoded ) ) {
					$wc_arr = [];
					$hv     = [];
					$ls     = 0;
					$fc     = 0;
					$tw     = 0;
					$this->walk_elementor_tree( $decoded, $wc_arr, $hv, $ls, $fc, $tw );
					$matrix[ $key ]['_widget_sum'] += $tw;
					$matrix[ $key ]['_widget_pages']++;
				}
			}

			$css_meta = get_post_meta( $pid, '_elementor_css', true );
			if ( is_string( $css_meta ) && '' !== $css_meta ) {
				$matrix[ $key ]['_css_bytes_sum'] += strlen( $css_meta );
			}

			// Correlate with latest mobile CWV snapshot stored in Snapshot_Store.
			$snap = $this->snapshots->get_latest( Snapshot_Store::TYPE_CWV_MOBILE, 'post_' . $pid . '_mobile' );
			if ( null === $snap ) {
				$snap = $this->snapshots->get_latest( Snapshot_Store::TYPE_CWV_MOBILE, (string) get_permalink( $pid ) );
			}
			if ( is_array( $snap ) && is_array( $snap['payload'] ?? null ) ) {
				$pl   = $snap['payload'];
				$lcp  = (float) ( $pl['lab_metrics']['lcp_ms'] ?? $pl['lcp_ms'] ?? 0.0 );
				$perf = (float) ( $pl['lab_scores']['performance'] ?? $pl['performance'] ?? -1.0 );
				if ( $lcp > 0.0 || $perf >= 0.0 ) {
					$matrix[ $key ]['cwv_samples_count']++;
					$matrix[ $key ]['_lcp_sum']  += $lcp;
					$matrix[ $key ]['_perf_sum'] += max( 0.0, $perf );
				}
			}
		}

		$templates = [];
		$findings  = [];
		foreach ( $matrix as $m ) {
			$cnt       = max( 1, $m['pages_count'] );
			$cwv_cnt   = $m['cwv_samples_count'];
			$avg_lcp   = $cwv_cnt > 0 ? round( $m['_lcp_sum'] / $cwv_cnt, 1 ) : null;
			$avg_perf  = $cwv_cnt > 0 ? round( $m['_perf_sum'] / $cwv_cnt, 1 ) : null;
			$avg_wid   = $m['_widget_pages'] > 0 ? round( $m['_widget_sum'] / $m['_widget_pages'], 1 ) : null;
			$avg_css   = round( ( $m['_css_bytes_sum'] / $cnt ) / 1024, 2 );

			$row = [
				'template_key'       => $m['template_key'],
				'builder'            => $m['builder'],
				'template'           => $m['template'],
				'pages_count'        => $m['pages_count'],
				'avg_widget_count'   => $avg_wid,
				'avg_css_meta_kb'    => $avg_css,
				'cwv_samples_count'  => $cwv_cnt,
				'avg_lab_lcp_ms'     => $avg_lcp,
				'avg_lab_performance' => $avg_perf,
			];
			$templates[] = $row;

			if ( $cwv_cnt >= 1 && ( ( null !== $avg_lcp && $avg_lcp >= 3000.0 ) || ( null !== $avg_perf && $avg_perf < 60.0 ) ) ) {
				$findings[] = Finding_Formatter::make(
					'tpl-slow-' . sanitize_key( str_replace( ':', '-', $m['template_key'] ) ),
					'slow_template_detected',
					'medium',
					0.85,
					[],
					$row,
					[ 'summary' => sprintf( 'Template "%s" averages LCP %.0fms / Performance %.0f across %d CWV sample(s). Audit shared header/footer/widgets on this template.', $m['template_key'], $avg_lcp ?? 0.0, $avg_perf ?? 0.0, $cwv_cnt ) ],
					false
				);
			}
		}

		return [
			'action'    => 'template_matrix',
			'templates' => $templates,
			'findings'  => $findings,
		];
	}

	/**
	 * @param array<int, mixed>  $elements
	 * @param array<string, int> $widget_counts
	 * @param array<string, int> $heavy_widgets
	 */
	private function walk_elementor_tree(
		array $elements,
		array &$widget_counts,
		array &$heavy_widgets,
		int &$legacy_sections,
		int &$flex_containers,
		int &$total_widgets
	): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$el_type = strtolower( (string) ( $el['elType'] ?? '' ) );
			if ( in_array( $el_type, [ 'section', 'column' ], true ) ) {
				$legacy_sections++;
			} elseif ( in_array( $el_type, [ 'container', 'e-flexbox', 'e-div-block', 'e-grid' ], true ) ) {
				$flex_containers++;
			} elseif ( 'widget' === $el_type ) {
				$wt = sanitize_key( (string) ( $el['widgetType'] ?? 'unknown' ) );
				$total_widgets++;
				$widget_counts[ $wt ] = ( $widget_counts[ $wt ] ?? 0 ) + 1;
				if ( in_array( $wt, self::HEAVY_WIDGETS, true ) ) {
					$heavy_widgets[ $wt ] = ( $heavy_widgets[ $wt ] ?? 0 ) + 1;
				}
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->walk_elementor_tree( $el['elements'], $widget_counts, $heavy_widgets, $legacy_sections, $flex_containers, $total_widgets );
			}
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $findings
	 * @return array<string, mixed>
	 */
	private function inspect_elementor_global_settings( array &$findings ): array {
		$opt_markup     = (string) get_option( 'elementor_experiment-e_optimized_markup', '' );
		$opt_cache      = (string) get_option( 'elementor_experiment-e_element_cache', '' );
		$google_font    = (string) get_option( 'elementor_google_font', '1' );
		$fa4_shim       = (string) get_option( 'elementor_load_fa4_shim', '' );
		$css_print      = (string) get_option( 'elementor_css_print_method', 'external' );

		if ( 'yes' === $fa4_shim ) {
			$findings[] = Finding_Formatter::make(
				'el-global-fa4-shim',
				'elementor_fa4_shim_enabled',
				'medium',
				0.9,
				[],
				[ 'elementor_load_fa4_shim' => 'yes' ],
				[ 'summary' => 'Disable Font Awesome 4 support in Elementor -> Settings -> Advanced to remove redundant legacy icon CSS.' ],
				false
			);
		}
		if ( 'internal' === $css_print ) {
			$findings[] = Finding_Formatter::make(
				'el-global-css-internal',
				'elementor_css_print_internal',
				'medium',
				0.85,
				[],
				[ 'elementor_css_print_method' => 'internal' ],
				[ 'summary' => 'Switch Elementor CSS Print Method to External File to enable browser caching and shrink HTML document size.' ],
				false
			);
		}
		if ( '0' !== $google_font && '' !== $google_font && 'no' !== strtolower( $google_font ) ) {
			$findings[] = Finding_Formatter::make(
				'el-global-google-fonts',
				'elementor_google_fonts_enabled',
				'low',
				0.8,
				[],
				[ 'elementor_google_font' => $google_font ],
				[
					'tool'    => 'manage_performance_optimizations',
					'summary' => 'Elementor Google Fonts are enabled; consider disabling them on Persian/RTL sites via disable_elementor_google_fonts.',
					'params'  => [ 'action' => 'preview_tweaks', 'tweaks' => [ 'disable_elementor_google_fonts' => true ] ],
				],
				true
			);
		}

		return [
			'optimized_markup' => $opt_markup,
			'element_cache'    => $opt_cache,
			'google_font'      => $google_font,
			'load_fa4_shim'    => $fa4_shim,
			'css_print_method' => $css_print,
		];
	}

	private function classify_embed_provider( string $src ): string {
		$lower = strtolower( $src );
		if ( str_contains( $lower, 'aparat.com' ) ) {
			return 'aparat';
		}
		if ( str_contains( $lower, 'youtube.com' ) || str_contains( $lower, 'youtube-nocookie.com' ) || str_contains( $lower, 'youtu.be' ) ) {
			return 'youtube';
		}
		if ( str_contains( $lower, 'vimeo.com' ) ) {
			return 'vimeo';
		}
		if ( str_contains( $lower, 'google.com/maps' ) || str_contains( $lower, 'maps.google.com' ) ) {
			return 'google_maps';
		}
		foreach ( self::CHAT_SCRIPT_HOSTS as $host ) {
			if ( str_contains( $lower, $host ) ) {
				return 'chat_widget';
			}
		}
		return 'other_iframe';
	}
}
