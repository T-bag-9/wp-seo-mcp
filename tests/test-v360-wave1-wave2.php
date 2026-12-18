<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Elementor_Text;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

function run_v360_wave1_wave2_tests(): void {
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

	// =========================================================================
	// WAVE 1: H4-H6 extraction, DOM order, >20 cap, regex fallback, and Tool_Rendered_Content
	// =========================================================================
	$h4_blocks = '';
	for ( $i = 1; $i <= 25; $i++ ) {
		$h4_blocks .= '<h4>کارت شماره ' . $i . '</h4>';
	}

	$sample_html = '<!doctype html><html lang="fa"><head><title>تست صفحه اصلی</title></head><body>'
		. '<header><h4>هدینگ فوتر/هدر نباید در main باشد</h4></header>'
		. '<main>'
		. '<h1>آموزشگاه زبان انگلیسی کلام</h1>'
		. '<h2>چرا کلام؟</h2>'
		. $h4_blocks
		. '<h3>مشاوره رایگان</h3>'
		. '<h5>زیرتیتر سطح پنج</h5>'
		. '<h6>زیرتیتر سطح شش</h6>'
		. '<p>متن نمونه برای بررسی ساختار تیترها در صفحه.</p>'
		. '</main>'
		. '<footer><h4>دسترسی سریع فوتر</h4></footer>'
		. '</body></html>';

	$extracted = Main_Content_Extractor::extract( $sample_html, 'main' );
	test_assert_same( 1, $extracted['headings']['h1_count'] ?? -1, 'W1.1: Main_Content_Extractor counts H1' );
	test_assert_same( 1, $extracted['headings']['h2_count'] ?? -1, 'W1.2: Main_Content_Extractor counts H2' );
	test_assert_same( 1, $extracted['headings']['h3_count'] ?? -1, 'W1.3: Main_Content_Extractor counts H3' );
	test_assert_same( 25, $extracted['headings']['h4_count'] ?? -1, 'W1.4: Main_Content_Extractor counts all 25 H4s inside main (excluding header/footer)' );
	test_assert_same( 20, count( $extracted['headings']['h4'] ?? [] ), 'W1.5: Main_Content_Extractor caps H4 sample array at 20' );
	test_assert_same( 1, $extracted['headings']['h5_count'] ?? -1, 'W1.6: Main_Content_Extractor counts H5' );
	test_assert_same( 1, $extracted['headings']['h6_count'] ?? -1, 'W1.7: Main_Content_Extractor counts H6' );
	test_assert_same( 'زیرتیتر سطح پنج', $extracted['headings']['h5'][0] ?? '', 'W1.8: Main_Content_Extractor preserves Persian H5 text' );
	test_assert_same( 'زیرتیتر سطح شش', $extracted['headings']['h6'][0] ?? '', 'W1.9: Main_Content_Extractor preserves Persian H6 text' );

	// Verify ordered DOM sequence in headings.ordered (h1 -> h2 -> h4 ... -> h3 -> h5 -> h6)
	$ordered = $extracted['headings']['ordered'] ?? [];
	test_assert_same( 'h1', $ordered[0]['tag'] ?? '', 'W1.10: ordered[0] is h1' );
	test_assert_same( 'h2', $ordered[1]['tag'] ?? '', 'W1.11: ordered[1] is h2' );
	test_assert_same( 'h4', $ordered[2]['tag'] ?? '', 'W1.12: ordered[2] is h4 (preserves DOM order before h3)' );
	test_assert_same( 'h3', $ordered[27]['tag'] ?? '', 'W1.13: ordered[27] is h3 after 25 H4s' );
	test_assert_same( 'h5', $ordered[28]['tag'] ?? '', 'W1.14: ordered[28] is h5' );
	test_assert_same( 'h6', $ordered[29]['tag'] ?? '', 'W1.15: ordered[29] is h6' );

	// Verify regex fallback also extracts H4-H6 and counts accurately
	$regex_method = new ReflectionMethod( Main_Content_Extractor::class, 'extract_fallback_regex' );
	$regex_method->setAccessible( true );
	$regex_res = $regex_method->invoke( null, $sample_html, 'main', 30, 15 );
	test_assert_same( 25, $regex_res['headings']['h4_count'] ?? -1, 'W1.16: Regex fallback counts all 25 H4s in main' );
	test_assert_same( 1, $regex_res['headings']['h5_count'] ?? -1, 'W1.17: Regex fallback counts H5' );
	test_assert_same( 1, $regex_res['headings']['h6_count'] ?? -1, 'W1.18: Regex fallback counts H6' );
	test_assert_same( 'h4', $regex_res['headings']['ordered'][2]['tag'] ?? '', 'W1.19: Regex fallback preserves ordered heading sequence' );

	// Verify Tool_Rendered_Content::parse_rendered_html(scope="main") reports H4-H6 instead of hardcoded 0
	$guard         = new Guard( new Auth() );
	$adapter       = new Native_Adapter();
	$rendered_tool = new Tool_Rendered_Content( $guard, $adapter );
	$parse_method  = new ReflectionMethod( Tool_Rendered_Content::class, 'parse_rendered_html' );
	$parse_method->setAccessible( true );
	$parsed_main = $parse_method->invoke( $rendered_tool, $sample_html, 'https://example.com/', 200, 'main' );

	test_assert_same( 25, $parsed_main['headings']['counts']['h4'] ?? -1, 'W1.20: audit_rendered_content(scope=main) reports h4=25' );
	test_assert_same( 1, $parsed_main['headings']['counts']['h5'] ?? -1, 'W1.21: audit_rendered_content(scope=main) reports h5=1' );
	test_assert_same( 1, $parsed_main['headings']['counts']['h6'] ?? -1, 'W1.22: audit_rendered_content(scope=main) reports h6=1' );
	test_assert_same( 'h4', $parsed_main['headings']['items'][2]['tag'] ?? '', 'W1.23: audit_rendered_content(scope=main) items preserve DOM order with H4' );

	// =========================================================================
	// WAVE 2: wd_title support, WIDGET_SCHEMA_MAP, and Elementor verify_written_state
	// =========================================================================
	$wd_schema = Elementor_DOM_Helper::get_widget_schema( 'wd_title' );
	test_assert_true( is_array( $wd_schema ), 'W2.1: wd_title exists in Elementor_DOM_Helper::get_widget_schema()' );
	test_assert_same( 'tag', $wd_schema['tag_key'] ?? '', 'W2.2: wd_title maps tag_key to "tag"' );
	test_assert_same( 'h4', $wd_schema['default_tag'] ?? '', 'W2.3: wd_title default_tag is "h4"' );
	test_assert_same( false, $wd_schema['supports_link'] ?? true, 'W2.4: wd_title supports_link is false' );

	$GLOBALS['wp_test_posts'][360] = new WP_Post( [
		'ID'          => 360,
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_name'   => 'home-wd',
		'post_title'  => 'صفحه اصلی وودمارت',
	] );

	$wd_elements = [
		[
			'id'       => 'sec_wd',
			'elType'   => 'container',
			'settings' => [ '_keep_empty_obj' => new stdClass() ],
			'elements' => [
				[
					'id'         => 'wd_card_1',
					'elType'     => 'widget',
					'widgetType' => 'wd_title',
					'settings'   => [
						'title'       => 'شروعی هوشمندانه برای آموزش زبان انگلیسی به فرزندتان',
						'subtitle'    => 'نوجوانان و بزرگسالان',
						'after_title' => '<p>توضیح کوتاه دوره</p>',
						'tag'         => 'h4',
					],
				],
				[
					'id'         => 'wd_dyn_1',
					'elType'     => 'widget',
					'widgetType' => 'wd_title',
					'settings'   => [
						'title'       => 'عنوان داینامیک',
						'tag'         => 'h3',
						'__dynamic__' => [
							'title' => '[elementor-tag id="1" name="post-title"]',
						],
					],
				],
			],
		],
	];

	update_post_meta( 360, '_elementor_edit_mode', 'builder' );
	update_post_meta( 360, '_elementor_data', wp_slash( (string) wp_json_encode( $wd_elements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );

	$logger  = new Audit_Logger( $adapter );
	$el_tool = new Tool_Elementor_Text( $guard, $logger );

	// 2.1 list_widgets exposes wd_title as editable=true
	$listed = $el_tool->handle( [ 'action' => 'list_widgets', 'post_id' => 360 ] );
	test_assert_true( ! is_wp_error( $listed ), 'W2.5: list_widgets succeeds on page with wd_title' );
	$by_id = [];
	if ( is_array( $listed ) ) {
		foreach ( $listed['widgets'] ?? [] as $w ) {
			$by_id[ $w['widget_id'] ] = $w;
		}
	}
	test_assert_true( ! empty( $by_id['wd_card_1']['editable'] ), 'W2.6: wd_title is listed as editable=true' );
	test_assert_same( 'h4', $by_id['wd_card_1']['fields']['tag'] ?? '', 'W2.7: wd_title lists current tag=h4' );
	test_assert_same( 'نوجوانان و بزرگسالان', $by_id['wd_card_1']['fields']['subtitle'] ?? '', 'W2.8: wd_title lists subtitle field' );
	test_assert_true( ! empty( $by_id['wd_dyn_1']['is_dynamic_text'] ), 'W2.9: wd_title dynamic tag is detected' );

	// 2.2 Dynamic tag protection on wd_title
	$dyn_err = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 360,
		'widget_id' => 'wd_dyn_1',
		'text'      => 'تلاش برای بازنویسی داینامیک',
	] );
	test_assert_true( is_wp_error( $dyn_err ) && 'mcp_dynamic_field_locked' === $dyn_err->get_error_code(), 'W2.10: Dynamic tag on wd_title blocks static overwrite' );

	// 2.3 Update wd_title default field (title) + tag h4 -> h3 in live_safe mode + Read-After-Write verification
	$upd_title = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 360,
		'widget_id' => 'wd_card_1',
		'text'      => 'مسیر اصولی یادگیری زبان انگلیسی از پایه تا آیلتس',
		'tag'       => 'h3',
	] );
	test_assert_true( ! is_wp_error( $upd_title ), 'W2.11: update_widget on wd_title (title + tag) succeeds' );
	test_assert_same( 'applied', $upd_title['status'] ?? '', 'W2.12: wd_title update status is applied' );
	test_assert_same( true, $upd_title['verification']['verified'] ?? false, 'W2.13: Elementor_Mutation_Handler::verify_written_state confirms verified=true' );
	test_assert_same( 'verified', $upd_title['verification']['status'] ?? '', 'W2.14: Verification status is exact "verified" (not just hash)' );

	$state_after = Elementor_DOM_Helper::read_widget_state( 360, 'wd_card_1', 'title' );
	test_assert_same( 'مسیر اصولی یادگیری زبان انگلیسی از پایه تا آیلتس', $state_after['text'] ?? '', 'W2.15: wd_title title persisted in _elementor_data' );
	test_assert_same( 'h3', $state_after['tag'] ?? '', 'W2.16: wd_title tag updated to h3 in _elementor_data' );

	// Ensure lossless stdClass empty object {} was preserved
	$raw_after = (string) get_post_meta( 360, '_elementor_data', true );
	test_assert_true( false !== strpos( $raw_after, '"_keep_empty_obj":{}' ), 'W2.17: Lossless stdClass {} preserved after wd_title edit' );

	// 2.4 Update wd_title subtitle & after_title fields
	$upd_sub = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 360,
		'widget_id' => 'wd_card_1',
		'field'     => 'subtitle',
		'text'      => 'دوره‌های نوجوانان و بزرگسالان',
	] );
	test_assert_same( 'applied', $upd_sub['status'] ?? '', 'W2.18: wd_title subtitle update applied' );
	$sub_state = Elementor_DOM_Helper::read_widget_state( 360, 'wd_card_1', 'subtitle' );
	test_assert_same( 'دوره‌های نوجوانان و بزرگسالان', $sub_state['text'] ?? '', 'W2.19: wd_title subtitle persisted without overwriting title' );

	$upd_after = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 360,
		'widget_id' => 'wd_card_1',
		'field'     => 'after_title',
		'text'      => '<p>توضیح <strong>جدید</strong> دوره</p><script>alert(1)</script>',
	] );
	test_assert_same( 'applied', $upd_after['status'] ?? '', 'W2.20: wd_title after_title update applied' );
	$after_state = Elementor_DOM_Helper::read_widget_state( 360, 'wd_card_1', 'after_title' );
	test_assert_true( false !== strpos( (string) ( $after_state['text'] ?? '' ), '<strong>جدید</strong>' ), 'W2.21: wd_title after_title keeps safe HTML' );
	test_assert_true( false === strpos( (string) ( $after_state['text'] ?? '' ), '<script>' ), 'W2.22: wd_title after_title strips unsafe <script>' );

	// 2.5 Invalid field & unsupported link on wd_title
	$bad_field = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 360,
		'widget_id' => 'wd_card_1',
		'field'     => 'nonexistent_field',
		'text'      => 'test',
	] );
	test_assert_true( is_wp_error( $bad_field ) && 'mcp_invalid_widget_field' === $bad_field->get_error_code(), 'W2.23: Invalid field on wd_title returns mcp_invalid_widget_field' );

	$bad_link = $el_tool->handle( [
		'action'    => 'update_link',
		'post_id'   => 360,
		'widget_id' => 'wd_card_1',
		'url'       => '/courses/',
	] );
	test_assert_true( is_wp_error( $bad_link ) && 'mcp_link_not_supported' === $bad_link->get_error_code(), 'W2.24: update_link on wd_title returns mcp_link_not_supported' );

	// 2.6 Rollback wd_title title + tag change cleanly
	$log_id = (int) ( $upd_title['log_id'] ?? 0 );
	$rb_res = $logger->rollback( $log_id );
	test_assert_true( ! is_wp_error( $rb_res ), 'W2.25: Rollback of wd_title mutation succeeds' );
	$state_reverted = Elementor_DOM_Helper::read_widget_state( 360, 'wd_card_1', 'title' );
	test_assert_same( 'شروعی هوشمندانه برای آموزش زبان انگلیسی به فرزندتان', $state_reverted['text'] ?? '', 'W2.26: wd_title title reverted to original' );
	test_assert_same( 'h4', $state_reverted['tag'] ?? '', 'W2.27: wd_title tag reverted to h4' );
}
