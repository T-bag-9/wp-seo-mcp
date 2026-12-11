<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Admin\Admin_Preview_Renderer;

function run_wave53_scale_and_ui_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. Static Scalability Contract: no unbounded posts_per_page / numberposts => -1 in includes/
	// =========================================================================
	$includes_dir = dirname( __DIR__ ) . '/includes';
	$it           = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $includes_dir, FilesystemIterator::SKIP_DOTS )
	);
	$checked_files = 0;
	foreach ( $it as $file ) {
		if ( ! $file instanceof SplFileInfo || ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
			continue;
		}
		$checked_files++;
		$src = (string) file_get_contents( $file->getPathname() );
		test_assert_true(
			1 !== preg_match( '/posts_per_page[\'"\s=>]+-1\b/i', $src ),
			$file->getFilename() . ' contains no unbounded posts_per_page => -1'
		);
		test_assert_true(
			1 !== preg_match( '/numberposts[\'"\s=>]+-1\b/i', $src ),
			$file->getFilename() . ' contains no unbounded numberposts => -1'
		);
	}
	test_assert_true( $checked_files > 40, "Scanned {$checked_files} PHP files in includes/ for scalability" );

	// =========================================================================
	// 2. Admin_Preview_Renderer::render_serp_preview() (RTL/LTR, meters, XSS)
	// =========================================================================
	$rtl_card = Admin_Preview_Renderer::render_serp_preview(
		'راهنمای سئوی وردپرس',
		'توضیحات متای فارسی برای پیش‌نمایش کارت گوگل در پنل مدیریت.',
		'https://example.com/seo-guide'
	);
	test_assert_true( false !== strpos( $rtl_card, 'dir="rtl"' ), 'SERP preview auto-detects dir="rtl" for Persian text' );
	test_assert_true( false !== strpos( $rtl_card, 'wp-seo-mcp-meter-warn' ) || false !== strpos( $rtl_card, 'wp-seo-mcp-meter-ok' ), 'SERP preview renders length meter classes' );

	$ltr_card = Admin_Preview_Renderer::render_serp_preview(
		str_repeat( 'Long English SEO Title ', 4 ), // > 60 chars.
		str_repeat( 'Long English meta description text ', 6 ), // > 160 chars.
		'https://example.com/en-guide'
	);
	test_assert_true( false !== strpos( $ltr_card, 'dir="ltr"' ), 'SERP preview auto-detects dir="ltr" for English text' );
	test_assert_true( false !== strpos( $ltr_card, 'wp-seo-mcp-meter-over' ), 'SERP preview marks >60 / >160 lengths with wp-seo-mcp-meter-over' );

	$xss_serp = Admin_Preview_Renderer::render_serp_preview(
		'<script>alert(1)</script>Title',
		'<img src=x onerror=alert(2)>Desc',
		'https://example.com/?q=<script>alert(3)</script>'
	);
	test_assert_true( false === strpos( $xss_serp, '<script>' ) && false === strpos( $xss_serp, '<img ' ), 'SERP preview neutralizes XSS payloads' );

	// =========================================================================
	// 3. Admin_Preview_Renderer::render_diff() (word diff, JSON, no-change, XSS)
	// =========================================================================
	$word_diff = Admin_Preview_Renderer::render_diff( 'Old SEO Title', 'New Better SEO Title' );
	test_assert_true( false !== strpos( $word_diff, 'wp-seo-mcp-diff-del' ) && false !== strpos( $word_diff, 'wp-seo-mcp-diff-ins' ), 'render_diff highlights deleted and inserted words' );

	$json_diff = Admin_Preview_Renderer::render_diff(
		[ 'noindex' => false, 'nofollow' => false ],
		[ 'noindex' => true, 'nofollow' => false ]
	);
	test_assert_true( false !== strpos( $json_diff, 'wp-seo-mcp-diff-row' ) && false !== strpos( $json_diff, 'Before' ) && false !== strpos( $json_diff, 'After' ), 'render_diff renders side-by-side columns for multi-line JSON/arrays' );

	$same_diff = Admin_Preview_Renderer::render_diff( 'Same Value', 'Same Value' );
	test_assert_true( false !== strpos( $same_diff, 'No textual change' ), 'render_diff handles identical values cleanly' );

	$xss_diff = Admin_Preview_Renderer::render_diff( 'Safe', '<script>alert(9)</script>' );
	test_assert_true( false === strpos( $xss_diff, '<script>' ), 'render_diff neutralizes XSS payloads' );

	$styles = Admin_Preview_Renderer::get_inline_styles();
	test_assert_true( false !== strpos( $styles, '.wp-seo-mcp-serp-card' ) && false !== strpos( $styles, '.wp-seo-mcp-diff-ins' ), 'get_inline_styles() returns SERP and Diff CSS' );
}
