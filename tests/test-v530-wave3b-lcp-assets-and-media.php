<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Performance\Perf_LCP_Media_Engine;
use WP_SEO_MCP\Performance\Perf_Runtime_Tweaks;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Assets_LCP;
use WP_SEO_MCP\Tools\Tool_Performance_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	require_once __DIR__ . '/bootstrap.php';
}

function run_v530_wave3b_lcp_assets_and_media_tests(): void {
	wp_seo_mcp_test_reset();
	\WP_SEO_MCP\activate_plugin();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );
	update_option( WP_SEO_MCP_OPTION_KEY, [ 'enabled' => true, 'enable_performance_module' => true, 'execution_mode' => 'live_safe' ] );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$logger  = new Audit_Logger( $adapter, $auth );

	// =========================================================================
	// 1. Version 5.3.0 & readme.txt Sync
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '5.3.0', '>=' ), 'W3B.1: WP_SEO_MCP_VERSION is >= 5.3.0' );
	$readme = (string) file_get_contents( WP_SEO_MCP_DIR . 'readme.txt' );
	test_assert_true( (bool) preg_match( '/Stable tag:\s*5\.\d+\.\d+/', $readme ), 'W3B.2: readme.txt Stable tag is 5.x' );

	// =========================================================================
	// 2. Step 0 Polish: Site-Wide Cache Purge & Persisted risk_level
	// =========================================================================
	$purge_all_fired = false;
	add_action(
		'litespeed_purge_all',
		static function () use ( &$purge_all_fired ): void {
			$purge_all_fired = true;
		}
	);
	$old_t = wp_json_encode( Perf_Runtime_Tweaks::get_tweaks() );
	$new_t = wp_json_encode( array_merge( Perf_Runtime_Tweaks::get_tweaks(), [ 'disable_emojis' => true ] ) );
	$logger->execute_live_mutation( 'manage_performance_optimizations', 0, 'perf:tweak', (string) $old_t, (string) $new_t );
	test_assert_true( $purge_all_fired, 'W3B.3: Site-wide perf:tweak ($post_id=0) triggers global purge_site_cache()' );

	$perf_mgr = new Tool_Performance_Manager( $guard, $logger );
	$staged   = $perf_mgr->handle( [ 'action' => 'apply_tweaks', 'tweaks' => [ 'wc_disable_cart_fragments_non_shop' => true ] ] );
	$log_row  = $logger->get_log( (int) ( $staged['log_id'] ?? 0 ) );
	test_assert_same( 'high', $log_row['risk_level'] ?? '', 'W3B.4: Tool_Performance_Manager persists risk_level=high in Audit_Logger' );

	// =========================================================================
	// 3. Perf_LCP_Media_Engine: LCP/CLS, Assets, Persian Fonts & Oversized Media
	// =========================================================================
	$engine = new Perf_LCP_Media_Engine();
	$html   = '<html><head>'
		. '<script src="https://example.com/wp-includes/js/jquery/jquery.min.js"></script>'
		. '<script src="https://example.com/wp-content/plugins/elementor/assets/js/frontend.min.js" defer></script>'
		. '<link rel="stylesheet" href="https://example.com/wp-content/themes/woodmart/style.css">'
		. '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Roboto">'
		. '<script src="https://cdn.thirdparty.io/widget.js"></script>'
		. '<style>'
		. '@font-face { font-family: "Vazirmatn"; src: url("vazir.ttf") format("truetype"); }'
		. '@font-face { font-family: "IRANSans"; src: url("iransans.woff2") format("woff2"); font-display: swap; }'
		. '</style>'
		. '</head><body>'
		. '<div class="hero elementor-top-section" style="background-image:url(\'hero-bg.jpg\')"></div>'
		. '<main><img src="https://example.com/hero.jpg" loading="lazy"></main>'
		. '</body></html>';

	$lcp = $engine->audit_page_lcp_cls( 'https://example.com/', 0, $html );
	$lcp_issues = array_column( $lcp['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'lcp_image_lazy_loaded', $lcp_issues, true ), 'W3B.5: Flags lcp_image_lazy_loaded on hero image' );
	test_assert_true( in_array( 'lcp_image_missing_fetchpriority', $lcp_issues, true ), 'W3B.6: Flags lcp_image_missing_fetchpriority' );
	test_assert_true( in_array( 'images_missing_dimensions', $lcp_issues, true ), 'W3B.7: Flags images_missing_dimensions' );
	test_assert_true( in_array( 'hero_css_background_image_lcp_risk', $lcp_issues, true ), 'W3B.8: Flags hero_css_background_image_lcp_risk' );

	Webhook_Dispatcher::set_dns_resolver( static fn( string $host ): array => [ '93.184.216.34' ] );
	try {
		$GLOBALS['wp_test_http_queue'][] = new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out' );
		$lcp_loop = $engine->audit_page_lcp_cls( 'https://example.com/' );
		test_assert_same( Safe_HTTP_Probe::STATE_LOOPBACK_BLOCKED, $lcp_loop['probe_state'] ?? '', 'W3B.9: Handles loopback_blocked cleanly' );
	} finally {
		Webhook_Dispatcher::set_dns_resolver( null );
	}

	$assets = $engine->audit_page_assets( 'https://example.com/', 0, $html );
	$owners = array_column( $assets['by_owner'] ?? [], 'owner' );
	test_assert_true( in_array( 'plugin:elementor', $owners, true ), 'W3B.10: Attributes plugin:elementor' );
	test_assert_true( in_array( 'theme:woodmart', $owners, true ), 'W3B.11: Attributes theme:woodmart' );
	test_assert_true( in_array( 'wp_core', $owners, true ), 'W3B.12: Attributes wp_core' );
	test_assert_true( in_array( 'third_party:cdn.thirdparty.io', $owners, true ), 'W3B.13: Attributes third_party host' );
	test_assert_same( 2, count( $assets['render_blocking_scripts'] ?? [] ), 'W3B.14: Detects 2 render-blocking <head> scripts' );

	$fonts = $engine->audit_persian_fonts( 'https://example.com/', 0, $html );
	$font_issues = array_column( $fonts['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'external_google_fonts_detected', $font_issues, true ), 'W3B.15: Flags external Google Fonts' );
	test_assert_true( in_array( 'legacy_font_formats_without_woff2', $font_issues, true ), 'W3B.16: Flags legacy .ttf without .woff2' );
	test_assert_true( in_array( 'font_face_missing_display_swap', $font_issues, true ), 'W3B.17: Flags missing font-display: swap' );
	test_assert_true( in_array( 'competing_persian_font_families', $font_issues, true ), 'W3B.18: Flags competing Persian font families' );

	$GLOBALS['wp_test_posts'][9801] = new WP_Post( [ 'ID' => 9801, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image', 'post_title' => 'Huge Banner' ] );
	$GLOBALS['wp_test_post_meta'][9801]['_wp_attachment_metadata'] = [ 'width' => 3200, 'height' => 1800, 'filesize' => 512000 ];
	$media = $engine->audit_oversized_media( 300, 10 );
	test_assert_same( 1, (int) ( $media['oversized_count'] ?? 0 ), 'W3B.19: Detects oversized attachment (>300KB / >2560px)' );

	// =========================================================================
	// 4. Perf_Runtime_Tweaks Wave 3B Tweaks & Protected Handle Denylist
	// =========================================================================
	$tw = new Perf_Runtime_Tweaks();
	$attr1 = $tw->filter_lcp_image_attributes( [ 'loading' => 'lazy', 'width' => 1200 ], null, 'large' );
	$attr2 = $tw->filter_lcp_image_attributes( [ 'loading' => 'lazy', 'width' => 1200 ], null, 'large' );
	test_assert_same( 'high', $attr1['fetchpriority'] ?? '', 'W3B.20: Sets fetchpriority=high on first image' );
	test_assert_true( ! isset( $attr1['loading'] ), 'W3B.21: Removes loading=lazy on first image' );
	test_assert_same( 'lazy', $attr2['loading'] ?? '', 'W3B.22: Keeps loading=lazy on subsequent images' );
	test_assert_same( 'swap', $tw->filter_font_display_swap(), 'W3B.23: force_font_display_swap returns swap' );

	$san = Perf_Runtime_Tweaks::sanitize_tweaks(
		[
			'conditional_dequeue_rules' => [
				[ 'handle' => 'jquery', 'type' => 'script', 'contexts' => [ 'front_page' ] ],
				[ 'handle' => 'elementor-frontend', 'type' => 'script', 'contexts' => [ 'front_page' ] ],
				[ 'handle' => 'wc-checkout', 'type' => 'script', 'contexts' => [ 'page' ] ],
				[ 'handle' => 'woodmart-theme', 'type' => 'style', 'contexts' => [ 'front_page' ] ],
				[ 'handle' => 'contact-form-7', 'type' => 'script', 'contexts' => [ 'front_page' ] ],
			],
		]
	);
	test_assert_same( 1, count( $san['conditional_dequeue_rules'] ?? [] ), 'W3B.24: Strips all protected handles from conditional_dequeue_rules' );
	test_assert_same( 'contact-form-7', $san['conditional_dequeue_rules'][0]['handle'] ?? '', 'W3B.25: Keeps non-protected handle contact-form-7' );

	$staged_dq = $perf_mgr->handle(
		[
			'action' => 'apply_tweaks',
			'tweaks' => [
				'conditional_dequeue_rules' => [ [ 'handle' => 'contact-form-7', 'type' => 'script', 'contexts' => [ 'front_page' ] ] ],
			],
		]
	);
	test_assert_same( 'staged_for_approval', $staged_dq['status'] ?? '', 'W3B.26: conditional_dequeue_rules forces staging for approval' );
	test_assert_same( 'high', $staged_dq['risk_level'] ?? '', 'W3B.27: Marks conditional_dequeue_rules as risk_level=high' );

	// =========================================================================
	// 5. Tool_Assets_LCP Registration & Profiles
	// =========================================================================
	test_assert_true( Tool_Registry::is_tool_in_profile( 'audit_assets_and_lcp', 'performance' ), 'W3B.28: performance profile includes audit_assets_and_lcp' );
	test_assert_true( Tool_Registry::is_tool_in_profile( 'audit_assets_and_lcp', 'audit_only' ), 'W3B.29: audit_only profile includes audit_assets_and_lcp' );
	test_assert_true( ! Tool_Registry::is_tool_in_profile( 'audit_assets_and_lcp', 'seo_core' ), 'W3B.30: seo_core profile excludes audit_assets_and_lcp' );

	$tool_lcp = new Tool_Assets_LCP( $guard, $engine );
	$media_r  = $tool_lcp->handle( [ 'action' => 'audit_oversized_media', 'min_kb' => 300 ] );
	test_assert_true( ! is_wp_error( $media_r ) && 1 === (int) ( $media_r['oversized_count'] ?? 0 ), 'W3B.31: audit_assets_and_lcp(audit_oversized_media) works' );

	// =========================================================================
	// 6. Bulk_Job_Runner: bulk_media_resize (dry-run + live with backup)
	// =========================================================================
	$tmp_file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wp_seo_mcp_test_resize_' . uniqid() . '.jpg';
	file_put_contents( $tmp_file, str_repeat( 'X', 2048 ) );
	$GLOBALS['wp_test_attached_files'][9801] = $tmp_file;

	if ( ! function_exists( 'wp_attachment_is_image' ) ) {
		eval( 'function wp_attachment_is_image( int $id ): bool { return isset( $GLOBALS["wp_test_attached_files"][ $id ] ); }' );
	}
	if ( ! function_exists( 'get_attached_file' ) ) {
		eval( 'function get_attached_file( int $id ): string { return (string) ( $GLOBALS["wp_test_attached_files"][ $id ] ?? "" ); }' );
	}
	if ( ! function_exists( 'wp_get_image_editor' ) ) {
		eval( '
			function wp_get_image_editor( string $path ) {
				return new class( $path ) {
					private string $path;
					public function __construct( string $p ) { $this->path = $p; }
					public function set_quality( int $q ) { return true; }
					public function resize( $w, $h, $crop = false ) { return true; }
					public function save( string $dest = "" ) {
						$target = "" !== $dest ? $dest : $this->path;
						file_put_contents( $target, str_repeat( "R", 512 ) );
						return [ "path" => $target, "width" => 1920, "height" => 1080 ];
					}
				};
			}
		' );
	}

	try {
		$job_runner = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth );
		$dry_r      = $job_runner->create_job( Bulk_Job_Runner::JOB_BULK_MEDIA_RESIZE, [ [ 'attachment_id' => 9801, 'max_width' => 1920, 'preserve_original' => true ] ], true );
		test_assert_same( true, $dry_r['results'][0]['would_resize'] ?? false, 'W3B.32: bulk_media_resize dry_run reports would_resize=true' );

		$live_r = $job_runner->create_job( Bulk_Job_Runner::JOB_BULK_MEDIA_RESIZE, [ [ 'attachment_id' => 9801, 'max_width' => 1920, 'preserve_original' => true ] ], false );
		$step_r = $job_runner->run_step( (string) ( $live_r['batch_id'] ?? '' ), 5 );
		$res_0  = $step_r['step_results'][0] ?? [];
		test_assert_same( 'applied', $res_0['outcome'] ?? '', 'W3B.33: bulk_media_resize live completes' );
		test_assert_same( 1920, (int) ( $res_0['new_width'] ?? 0 ), 'W3B.34: Updates metadata width to 1920' );
		$backup = (string) ( $res_0['backup_path'] ?? '' );
		test_assert_true( '' !== $backup && file_exists( $backup ), 'W3B.35: Creates .mcp-orig.{ext} backup when preserve_original=true' );
		if ( '' !== $backup && file_exists( $backup ) ) {
			@unlink( $backup );
		}
	} finally {
		if ( file_exists( $tmp_file ) ) {
			@unlink( $tmp_file );
		}
	}
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v530_wave3b_lcp_assets_and_media_tests();
	printf(
		"v5.3.0 Wave 3B LCP, Assets & Media -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
