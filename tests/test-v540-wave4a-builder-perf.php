<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\Integrations\Snapshot_Store;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\Performance\Perf_Builder_Auditor;
use WP_SEO_MCP\Performance\Perf_Runtime_Tweaks;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Elementor_Audit;

if ( ! defined( 'ABSPATH' ) ) {
	require_once __DIR__ . '/bootstrap.php';
}

function run_v540_wave4a_builder_perf_tests(): void {
	wp_seo_mcp_test_reset();
	\WP_SEO_MCP\activate_plugin();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$snaps   = new Snapshot_Store();
	$auditor = new Perf_Builder_Auditor( $guard, $snaps );

	// =========================================================================
	// 1. Step 0 Polish: Preload Scope Guard on Archive Pages
	// =========================================================================
	update_option( Perf_Runtime_Tweaks::OPTION_KEY, [ 'lcp_image_preload_url' => 'https://example.com/hero.webp' ], false );
	if ( ! function_exists( 'is_front_page' ) ) {
		eval( 'function is_front_page(): bool { return ! empty( $GLOBALS["wp_test_is_front_page"] ); }' );
	}
	if ( ! function_exists( 'is_singular' ) ) {
		eval( 'function is_singular(): bool { return ! empty( $GLOBALS["wp_test_is_singular"] ); }' );
	}
	$tw = new Perf_Runtime_Tweaks();

	$GLOBALS['wp_test_is_front_page']   = false;
	$GLOBALS['wp_test_queried_post_id'] = 0;
	ob_start();
	$tw->render_lcp_image_preload();
	$archive_out = (string) ob_get_clean();
	test_assert_same( '', $archive_out, 'W4A.1: render_lcp_image_preload skips archive pages' );

	$GLOBALS['wp_test_queried_post_id'] = 9901;
	ob_start();
	$tw->render_lcp_image_preload();
	$singular_out = (string) ob_get_clean();
	test_assert_true( false !== strpos( $singular_out, 'rel="preload" as="image"' ), 'W4A.2: render_lcp_image_preload emits on singular pages' );

	// =========================================================================
	// 2. audit_elementor_deep(): Widgets, Containers, Hero BG & Global Settings
	// =========================================================================
	$GLOBALS['wp_test_posts'][9901] = new WP_Post( [ 'ID' => 9901, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Heavy Landing', 'post_name' => 'heavy-landing' ] );
	$GLOBALS['wp_test_post_meta'][9901]['_elementor_edit_mode'] = 'builder';
	$GLOBALS['wp_test_post_meta'][9901]['_wp_page_template']    = 'elementor_canvas';

	$el_tree = [
		[
			'id'       => 's1',
			'elType'   => 'section',
			'settings' => [ 'background_image' => [ 'url' => 'https://example.com/hero-bg.jpg' ] ],
			'elements' => [
				[
					'id'       => 'c1',
					'elType'   => 'column',
					'elements' => [
						[ 'id' => 'w1', 'elType' => 'widget', 'widgetType' => 'wd_products', 'settings' => [] ],
						[ 'id' => 'w2', 'elType' => 'widget', 'widgetType' => 'lottie', 'settings' => [] ],
						[ 'id' => 'w3', 'elType' => 'widget', 'widgetType' => 'slides', 'settings' => [] ],
					],
				],
			],
		],
		[ 'id' => 's2', 'elType' => 'section', 'elements' => [ [ 'id' => 'c2', 'elType' => 'column', 'elements' => [] ] ] ],
		[ 'id' => 's3', 'elType' => 'section', 'elements' => [] ],
		[ 'id' => 'f1', 'elType' => 'container', 'elements' => [] ],
	];
	update_post_meta( 9901, '_elementor_data', wp_slash( (string) wp_json_encode( $el_tree ) ) );
	update_option( 'elementor_load_fa4_shim', 'yes' );
	update_option( 'elementor_google_font', '1' );
	update_option( 'elementor_css_print_method', 'internal' );

	$deep = $auditor->audit_elementor_deep( 9901 );
	$deep_issues = array_column( $deep['findings'] ?? [], 'issue' );
	test_assert_same( 3, (int) ( $deep['pages'][0]['heavy_widget_count'] ?? 0 ), 'W4A.3: Counts 3 heavy widgets (wd_products, lottie, slides)' );
	test_assert_same( 5, (int) ( $deep['pages'][0]['legacy_sections_count'] ?? 0 ), 'W4A.4: Counts 5 legacy sections/columns' );
	test_assert_same( 1, (int) ( $deep['pages'][0]['flexbox_containers_count'] ?? 0 ), 'W4A.5: Counts 1 flexbox container' );
	test_assert_true( in_array( 'heavy_elementor_widgets_detected', $deep_issues, true ), 'W4A.6: Flags heavy_elementor_widgets_detected' );
	test_assert_true( in_array( 'legacy_elementor_sections_detected', $deep_issues, true ), 'W4A.7: Flags legacy_elementor_sections_detected' );
	test_assert_true( in_array( 'elementor_hero_background_image_lcp', $deep_issues, true ), 'W4A.8: Flags elementor_hero_background_image_lcp' );
	test_assert_true( in_array( 'elementor_fa4_shim_enabled', $deep_issues, true ), 'W4A.9: Flags elementor_fa4_shim_enabled' );
	test_assert_true( in_array( 'elementor_css_print_internal', $deep_issues, true ), 'W4A.10: Flags elementor_css_print_internal' );

	// =========================================================================
	// 3. audit_elementor_css_bloat()
	// =========================================================================
	$GLOBALS['wp_test_post_meta'][9901]['_elementor_css'] = str_repeat( 'c', 1200000 ); // ~1.2 MB (warning)
	$css_warn = $auditor->audit_elementor_css_bloat( 5 );
	test_assert_same( 'warning', $css_warn['status'] ?? '', 'W4A.11: 1.2MB _elementor_css triggers warning status' );
	test_assert_same( 9901, (int) ( $css_warn['top_posts'][0]['post_id'] ?? 0 ), 'W4A.12: Reports post 9901 as top _elementor_css offender' );

	$GLOBALS['wp_test_posts'][9902] = new WP_Post( [ 'ID' => 9902, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Huge CSS Page' ] );
	$GLOBALS['wp_test_post_meta'][9902]['_elementor_css'] = str_repeat( 'd', 2200000 ); // total ~3.4 MB (critical)
	$css_crit = $auditor->audit_elementor_css_bloat( 5 );
	test_assert_same( 'critical', $css_crit['status'] ?? '', 'W4A.13: >3MB _elementor_css triggers critical status' );

	// =========================================================================
	// 4. audit_woodmart_performance()
	// =========================================================================
	$wm_off = $auditor->audit_woodmart_performance();
	test_assert_same( false, $wm_off['woodmart_active'] ?? true, 'W4A.14: Clean inactive response when WoodMart is absent' );

	if ( ! defined( 'LSCWP_V' ) ) {
		define( 'LSCWP_V', '6.5.0' );
	}
	update_option( 'xts-woodmart-options', [ 'combined_js' => 1, 'lazy_loading' => 1, 'font_icon_woff2_preload' => 0 ] );
	$wm_on = $auditor->audit_woodmart_performance();
	$wm_issues = array_column( $wm_on['findings'] ?? [], 'issue' );
	test_assert_same( true, $wm_on['woodmart_active'] ?? false, 'W4A.15: Detects active WoodMart via xts-woodmart-options' );
	test_assert_true( in_array( 'woodmart_combined_assets_enabled', $wm_issues, true ), 'W4A.16: Flags combined_js enabled' );
	test_assert_true( in_array( 'woodmart_double_lazy_loading_conflict', $wm_issues, true ), 'W4A.17: Flags double lazy-loading conflict with LiteSpeed' );

	// =========================================================================
	// 5. audit_heavy_embeds() (Diagnostics-Only)
	// =========================================================================
	$embed_html = '<html><head><script src="https://www.goftino.com/widget/abc.js"></script></head><body>'
		. '<iframe src="https://www.aparat.com/video/video/embed/videohash/xyz"></iframe>'
		. '<iframe src="https://www.youtube.com/embed/abc123"></iframe>'
		. '<iframe src="https://maps.google.com/maps?q=tehran"></iframe>'
		. '<iframe src="https://player.vimeo.com/video/123" loading="lazy"></iframe>'
		. '</body></html>';

	$emb = $auditor->audit_heavy_embeds( 0, 'https://example.com/', $embed_html );
	$emb_providers = array_column( $emb['iframes'] ?? [], 'provider' );
	$emb_issues    = array_column( $emb['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'aparat', $emb_providers, true ), 'W4A.18: Classifies aparat.com iframe' );
	test_assert_true( in_array( 'youtube', $emb_providers, true ), 'W4A.19: Classifies youtube.com iframe' );
	test_assert_true( in_array( 'google_maps', $emb_providers, true ), 'W4A.20: Classifies google_maps iframe' );
	test_assert_true( in_array( 'eager_heavy_iframes_detected', $emb_issues, true ), 'W4A.21: Flags eager heavy iframes missing loading=lazy' );
	test_assert_true( in_array( 'third_party_chat_widget_impact', $emb_issues, true ), 'W4A.22: Flags goftino.com chat widget script' );

	Webhook_Dispatcher::set_dns_resolver( static fn( string $host ): array => [ '93.184.216.34' ] );
	try {
		$GLOBALS['wp_test_http_queue'][] = new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out' );
		$emb_loop = $auditor->audit_heavy_embeds( 0, 'https://example.com/' );
		test_assert_same( Safe_HTTP_Probe::STATE_LOOPBACK_BLOCKED, $emb_loop['probe_state'] ?? '', 'W4A.23: audit_heavy_embeds handles loopback_blocked cleanly' );
	} finally {
		Webhook_Dispatcher::set_dns_resolver( null );
	}

	// =========================================================================
	// 6. audit_template_performance() + Snapshot_Store CWV Correlation
	// =========================================================================
	$snaps->save(
		Snapshot_Store::TYPE_CWV_MOBILE,
		'post_9901_mobile',
		[
			'lab_metrics' => [ 'lcp_ms' => 4200 ],
			'lab_scores'  => [ 'performance' => 48 ],
		],
		9901
	);
	$tpl_res = $auditor->audit_template_performance( 50 );
	$tpl_issues = array_column( $tpl_res['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'slow_template_detected', $tpl_issues, true ), 'W4A.24: Correlates template with CWV snapshot and flags slow_template_detected' );

	// =========================================================================
	// 7. MCP Wiring via Tool_Elementor_Audit (NO New Top-Level Tool!)
	// =========================================================================
	$el_tool = new Tool_Elementor_Audit( $guard );
	$r_deep  = $el_tool->handle( [ 'action' => 'builder_perf_deep', 'post_id' => 9901 ] );
	$r_css   = $el_tool->handle( [ 'action' => 'elementor_css_bloat', 'top_limit' => 5 ] );
	$r_wm    = $el_tool->handle( [ 'action' => 'woodmart_audit' ] );
	$r_tpl   = $el_tool->handle( [ 'action' => 'template_matrix', 'limit' => 20 ] );
	test_assert_true( ! is_wp_error( $r_deep ) && 'builder_perf_deep' === ( $r_deep['action'] ?? '' ), 'W4A.25: Tool_Elementor_Audit(builder_perf_deep) works' );
	test_assert_true( ! is_wp_error( $r_css ) && 'elementor_css_bloat' === ( $r_css['action'] ?? '' ), 'W4A.26: Tool_Elementor_Audit(elementor_css_bloat) works' );
	test_assert_true( ! is_wp_error( $r_wm ) && 'woodmart_audit' === ( $r_wm['action'] ?? '' ), 'W4A.27: Tool_Elementor_Audit(woodmart_audit) works' );
	test_assert_true( ! is_wp_error( $r_tpl ) && 'template_matrix' === ( $r_tpl['action'] ?? '' ), 'W4A.28: Tool_Elementor_Audit(template_matrix) works' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v540_wave4a_builder_perf_tests();
	printf(
		"v5.4.0 Wave 4A Builder Perf -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
