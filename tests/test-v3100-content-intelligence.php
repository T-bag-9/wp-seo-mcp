<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Content_Quality_Analyzer;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

function run_v3100_content_intelligence_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	// 1. score_to_grade mapping (A+ to F)
	test_assert_same( 'A+', Content_Quality_Analyzer::score_to_grade( 98 ), 'V3100.1: 98 maps to A+' );
	test_assert_same( 'A', Content_Quality_Analyzer::score_to_grade( 91 ), 'V3100.2: 91 maps to A' );
	test_assert_same( 'A-', Content_Quality_Analyzer::score_to_grade( 86 ), 'V3100.3: 86 maps to A-' );
	test_assert_same( 'B+', Content_Quality_Analyzer::score_to_grade( 81 ), 'V3100.4: 81 maps to B+' );
	test_assert_same( 'B', Content_Quality_Analyzer::score_to_grade( 76 ), 'V3100.5: 76 maps to B' );
	test_assert_same( 'B-', Content_Quality_Analyzer::score_to_grade( 71 ), 'V3100.6: 71 maps to B-' );
	test_assert_same( 'C+', Content_Quality_Analyzer::score_to_grade( 66 ), 'V3100.7: 66 maps to C+' );
	test_assert_same( 'C', Content_Quality_Analyzer::score_to_grade( 61 ), 'V3100.8: 61 maps to C' );
	test_assert_same( 'D', Content_Quality_Analyzer::score_to_grade( 52 ), 'V3100.9: 52 maps to D' );
	test_assert_same( 'F', Content_Quality_Analyzer::score_to_grade( 35 ), 'V3100.10: 35 maps to F' );

	// 2. Persian readability & orthography checks
	$fa_wall = implode( ' ', array_fill( 0, 130, 'کلمه' ) );
	$fa_text = "سلام ، این متن تست می شود تا كتاب ها و سايت را بررسی کند.\n" . $fa_wall;
	$fa_res  = Content_Quality_Analyzer::analyze(
		[
			'post_id'          => 3001,
			'url'              => 'https://example.com/fa-post/',
			'title'            => 'راهنمای کامل سئو سایت وردپرس برای کسب‌وکارهای آنلاین',
			'meta_description' => 'در این راهنمای جامع با اصول سئو سایت وردپرس، بهینه‌سازی سرعت، ساختار هدینگ و لینک‌سازی داخلی آشنا می‌شوید.',
			'canonical'        => 'https://example.com/fa-post/',
			'word_count'       => 160,
			'plain_text'       => $fa_text,
			'headings'         => [
				'counts' => [ 'h1' => 1, 'h2' => 2, 'h3' => 1 ],
				'items'  => [
					[ 'tag' => 'h1', 'text' => 'راهنمای سئو' ],
					[ 'tag' => 'h2', 'text' => 'بخش اول' ],
					[ 'tag' => 'h3', 'text' => 'زیربخش' ],
				],
			],
			'links'            => [ 'internal_count' => 3, 'external_count' => 1 ],
			'images'           => [ 'total_images' => 2, 'missing_alt_count' => 0 ],
			'json_ld'          => [ 'types' => [ 'Article' ] ],
		],
		[],
		'auto'
	);

	test_assert_same( 'fa', $fa_res['detected_language'] ?? '', 'V3100.11: auto-detects Persian (fa)' );
	test_assert_same( Content_Quality_Analyzer::SCORE_DISCLAIMER, $fa_res['score_disclaimer'] ?? '', 'V3100.12: includes score_disclaimer' );
	test_assert_true( ( $fa_res['readability_metrics']['persian_issues']['missing_zwnj_count'] ?? 0 ) >= 2, 'V3100.13: detects missing Persian ZWNJ (می شود / کتاب ها)' );
	test_assert_true( ( $fa_res['readability_metrics']['persian_issues']['arabic_char_count'] ?? 0 ) >= 2, 'V3100.14: detects Arabic ي/ك characters' );
	test_assert_true( ( $fa_res['readability_metrics']['persian_issues']['punctuation_spacing_count'] ?? 0 ) >= 1, 'V3100.15: detects punctuation spacing issue' );
	test_assert_true( ( $fa_res['readability_metrics']['long_paragraph_count'] ?? 0 ) >= 1, 'V3100.16: detects wall-of-text paragraph (>120 words)' );
	test_assert_true( 5 === count( $fa_res['dimensions'] ?? [] ), 'V3100.17: returns all 5 scoring dimensions' );
	test_assert_true( ! empty( $fa_res['editorial_findings'] ) && isset( $fa_res['editorial_findings'][0]['finding_id'] ), 'V3100.18: formats editorial_findings with Finding_Formatter' );
	test_assert_true( 'inspect_editable_surfaces' === ( $fa_res['recommended_next_steps'][0]['tool'] ?? '' ), 'V3100.19: recommends inspect_editable_surfaces -> compile_optimization_bundle' );

	// 3. English readability (Flesch Reading Ease)
	$en_text = "Short clear sentences make content easy to read. Users scan headings quickly. Good structure helps everyone understand your point.";
	$en_res  = Content_Quality_Analyzer::analyze(
		[
			'post_id'          => 3002,
			'url'              => 'https://example.com/en-post/',
			'title'            => 'Complete Guide to WordPress Technical SEO Optimization',
			'meta_description' => 'Learn how to optimize WordPress technical SEO, headings, internal links, and structured data for better organic visibility.',
			'canonical'        => 'https://example.com/en-post/',
			'word_count'       => 200,
			'plain_text'       => $en_text,
			'headings'         => [ 'counts' => [ 'h1' => 1, 'h2' => 2 ], 'items' => [ [ 'tag' => 'h1', 'text' => 'Title' ], [ 'tag' => 'h2', 'text' => 'Sub' ] ] ],
			'links'            => [ 'internal_count' => 2 ],
			'images'           => [ 'total_images' => 1, 'missing_alt_count' => 0 ],
			'json_ld'          => [ 'types' => [ 'Article' ] ],
		],
		[],
		'auto'
	);
	test_assert_same( 'en', $en_res['detected_language'] ?? '', 'V3100.20: auto-detects English (en)' );
	test_assert_true( is_float( $en_res['readability_metrics']['flesch_reading_ease'] ?? null ) && $en_res['readability_metrics']['flesch_reading_ease'] > 40.0, 'V3100.21: computes Flesch Reading Ease for English' );
	test_assert_true( ( $en_res['overall_score'] ?? 0 ) >= 85 && in_array( $en_res['overall_grade'] ?? '', [ 'A+', 'A', 'A-' ], true ), 'V3100.22: clean English page scores >= 85 (A-/A/A+)' );

	// 4. Tool_Rendered_Content action=audit_readability_and_quality (mocked HTTP)
	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$logger  = new Audit_Logger( $adapter, $auth );

	$GLOBALS['wp_test_posts'][3003] = new WP_Post( [
		'ID'           => 3003,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'quality-test',
		'post_title'   => 'تست کیفیت محتوا',
		'post_content' => '<p>این محتوا می شود تست شود و كتاب را بررسی کند.</p>',
	] );
	$adapter->update_field( 3003, 'title', 'آموزش کامل بهینه‌سازی محتوای سئو در وردپرس' );
	$adapter->update_field( 3003, 'description', 'در این آموزش با روش‌های حرفه‌ای نگارش و بهینه‌سازی محتوای سئو در وردپرس آشنا می‌شوید.' );

	$mock_html = '<!DOCTYPE html><html><head><title>آموزش کامل بهینه‌سازی محتوای سئو در وردپرس</title>'
		. '<meta name="description" content="در این آموزش با روش‌های حرفه‌ای نگارش و بهینه‌سازی محتوای سئو در وردپرس آشنا می‌شوید.">'
		. '<link rel="canonical" href="http://example.com/quality-test/">'
		. '</head><body><main><h1>تست کیفیت محتوا</h1><h2>بخش اول</h2>'
		. '<p>این محتوا می شود تست شود و كتاب را بررسی کند.</p>'
		. '<a href="http://example.com/other/">لینک داخلی</a>'
		. '</main></body></html>';

	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200, 'message' => 'OK' ],
		'body'     => $mock_html,
	];

	$rendered_tool = new Tool_Rendered_Content( $guard, $adapter );
	$tool_res      = $rendered_tool->handle( [
		'action'  => 'audit_readability_and_quality',
		'post_id' => 3003,
	] );
	test_assert_true( ! is_wp_error( $tool_res ), 'V3100.23: audit_readability_and_quality executes cleanly' );
	$tool_arr = is_array( $tool_res ) ? $tool_res : [];
	test_assert_same( 'audit_readability_and_quality', $tool_arr['action'] ?? '', 'V3100.24: returns action=audit_readability_and_quality' );
	test_assert_same( 'untrusted_external_data', $tool_arr['content_trust'] ?? '', 'V3100.25: preserves content_trust=untrusted_external_data' );
	test_assert_true( isset( $tool_arr['overall_score'], $tool_arr['overall_grade'], $tool_arr['dimensions'] ), 'V3100.26: returns overall_score, overall_grade, and dimensions' );

	// 5. Report_Generator health_grade & grade_disclaimer
	$indexer    = new Content_Indexer( $guard, $adapter );
	$gsc_store  = new GSC_Store();
	$report_gen = new Report_Generator( $guard, $adapter, $logger, null, $indexer, null, $gsc_store );

	$snap = $report_gen->build_health_snapshot( 28 );
	test_assert_true( ! empty( $snap['health_grade'] ) && ! empty( $snap['grade_disclaimer'] ), 'V3100.27: build_health_snapshot includes health_grade and grade_disclaimer' );

	$exec_json = $report_gen->generate( 'executive_health', 'json', [ 'days' => 30 ] );
	test_assert_true( ! is_wp_error( $exec_json ) && ! empty( $exec_json['data']['health_grade'] ), 'V3100.28: executive_health JSON includes health_grade' );

	$exec_html = $report_gen->generate( 'executive_health', 'html', [ 'days' => 30 ] );
	test_assert_true( ! is_wp_error( $exec_html ) && false !== strpos( (string) ( $exec_html['html'] ?? '' ), 'گرید سلامت' ), 'V3100.29: executive_health HTML renders health grade KPI' );

	$exec_csv = $report_gen->generate( 'executive_health', 'csv', [ 'days' => 30 ] );
	test_assert_true( ! is_wp_error( $exec_csv ) && false !== strpos( (string) ( $exec_csv['csv'] ?? '' ), 'health_grade' ), 'V3100.30: executive_health CSV includes health_grade row' );

	// 6. MCP_Resources editorial_polish_workflow
	$resources = new MCP_Resources( $guard, $adapter, $logger, null, $report_gen );
	$catalog   = $resources->read_resource( 'wp-seo://playbooks/catalog' );
	$cat_json  = (string) ( $catalog['contents'][0]['text'] ?? '' );
	test_assert_true( false !== strpos( $cat_json, 'editorial_polish_workflow' ), 'V3100.31: playbooks catalog lists editorial_polish_workflow' );

	$prompts     = $resources->list_prompts();
	$prompt_names = array_column( $prompts, 'name' );
	test_assert_true( in_array( 'editorial_polish_workflow', $prompt_names, true ), 'V3100.32: list_prompts includes editorial_polish_workflow' );

	$bad_prompt = $resources->get_prompt( 'editorial_polish_workflow', [] );
	test_assert_true( is_wp_error( $bad_prompt ), 'V3100.33: editorial_polish_workflow requires post_id' );

	$ok_prompt   = $resources->get_prompt( 'editorial_polish_workflow', [ 'post_id' => 3003, 'lang' => 'fa' ] );
	$prompt_text = (string) ( $ok_prompt['messages'][0]['content']['text'] ?? '' );
	test_assert_true(
		! is_wp_error( $ok_prompt )
		&& false !== strpos( $prompt_text, 'audit_readability_and_quality' )
		&& false !== strpos( $prompt_text, 'inspect_editable_surfaces' )
		&& false !== strpos( $prompt_text, 'compile_optimization_bundle' ),
		'V3100.34: editorial_polish_workflow prompt chains audit -> inspect -> bundle compiler'
	);

	// 7. Regression: Template-variable / empty seo_meta falls back to rendered title & meta_description
	$tpl_res = Content_Quality_Analyzer::analyze(
		[
			'post_id'          => 3004,
			'url'              => 'https://example.com/tpl-meta/',
			'title'            => 'Complete Guide to WordPress Caching and Speed',
			'meta_description' => 'Learn how to configure page caching, object caching, and CDN rules in WordPress for sub-second load times.',
			'canonical'        => 'https://example.com/tpl-meta/',
			'word_count'       => 220,
			'plain_text'       => $en_text,
			'headings'         => [ 'counts' => [ 'h1' => 1, 'h2' => 2 ], 'items' => [ [ 'tag' => 'h1', 'text' => 'Title' ], [ 'tag' => 'h2', 'text' => 'Sub' ] ] ],
			'links'            => [ 'internal_count' => 2 ],
			'images'           => [ 'total_images' => 1, 'missing_alt_count' => 0 ],
			'json_ld'          => [ 'types' => [ 'Article' ] ],
		],
		[
			'title'       => '%title% %sep% %sitename%',
			'description' => '%%excerpt%%',
		],
		'en'
	);
	test_assert_same( 100, $tpl_res['dimensions']['meta_quality']['score'] ?? -1, 'V3100.35: template-variable seo_meta falls back to rendered title & meta_description' );

	// 8. Regression: Elementor/shortcode post with empty post_content analyzes rendered HTML with preserved paragraph boundaries
	$GLOBALS['wp_test_posts'][3005] = new WP_Post( [
		'ID'           => 3005,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => 'elementor-rendered-test',
		'post_title'   => 'صفحه المنتور',
		'post_content' => '[elementor-template id="99"]',
	] );
	$p65_a = implode( ' ', array_fill( 0, 65, 'سلام' ) );
	$p65_b = implode( ' ', array_fill( 0, 65, 'درود' ) );
	$el_html = '<!DOCTYPE html><html><head><title>آموزش المنتور و سئو وردپرس</title>'
		. '<meta name="description" content="آموزش کامل طراحی صفحه با المنتور و بهینه‌سازی ساختار هدینگ و خوانایی در وردپرس.">'
		. '<link rel="canonical" href="http://example.com/elementor-rendered-test/">'
		. '</head><body><main><h1>آموزش المنتور</h1><h2>بخش اول</h2>'
		. '<p>' . $p65_a . '.</p>'
		. '<p>' . $p65_b . ' می شود.</p>'
		. '<a href="http://example.com/other/">لینک داخلی</a>'
		. '</main></body></html>';
	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200, 'message' => 'OK' ],
		'body'     => $el_html,
	];
	$el_res = $rendered_tool->handle( [
		'action'  => 'audit_readability_and_quality',
		'post_id' => 3005,
	] );
	test_assert_true( ! is_wp_error( $el_res ), 'V3100.36: Elementor/shortcode page audits rendered HTML cleanly' );
	test_assert_same( 0, $el_res['readability_metrics']['long_paragraph_count'] ?? -1, 'V3100.37: rendered <p> boundaries prevent false wall_of_text_paragraphs' );
	test_assert_true( ( $el_res['readability_metrics']['persian_issues']['missing_zwnj_count'] ?? 0 ) >= 1, 'V3100.38: detects Persian issues from rendered HTML even when post_content is a shortcode' );
}
