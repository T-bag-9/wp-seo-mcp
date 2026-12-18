<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Elementor_Text;
use WP_SEO_MCP\Tools\Tool_Post_Core_Text;

function run_v370_wave1_elementor_repeaters_and_post_core_tests(): void {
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
	// PART A: Elementor Repeaters & Extended Widgets
	// =========================================================================
	$GLOBALS['wp_test_posts'][701] = new WP_Post( [
		'ID'          => 701,
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_name'   => 'wave1-repeaters',
		'post_title'  => 'صفحه تست ویجت‌های تکراری المنتور',
	] );

	$elements = [
		[
			'id'       => 'sec_w1',
			'elType'   => 'container',
			'settings' => [ '_keep_empty_obj' => new stdClass() ],
			'elements' => [
				[
					'id'         => 'w_acc',
					'elType'     => 'widget',
					'widgetType' => 'accordion',
					'settings'   => [
						'title_html_tag' => 'div',
						'tabs'           => [
							[
								'_id'         => 'tab_a1',
								'tab_title'   => 'سوال اول چیست؟',
								'tab_content' => '<p>پاسخ اول</p>',
							],
							[
								'_id'         => 'tab_a2',
								'tab_title'   => 'سوال دوم چیست؟',
								'tab_content' => '<p>پاسخ دوم</p>',
								'__dynamic__' => [ 'tab_title' => '[elementor-tag id="9"]' ],
							],
						],
					],
				],
				[
					'id'         => 'w_ilist',
					'elType'     => 'widget',
					'widgetType' => 'icon-list',
					'settings'   => [
						'icon_list' => [
							[
								'_id'  => 'il_1',
								'text' => 'پشتیبانی ۲۴ ساعته',
								'icon' => [ 'value' => 'fas fa-check' ],
							],
						],
					],
				],
				[
					'id'         => 'w_price',
					'elType'     => 'widget',
					'widgetType' => 'price-table',
					'settings'   => [
						'heading'       => 'پکیج حرفه‌ای',
						'sub_heading'   => 'مناسب شرکت‌ها',
						'heading_tag'   => 'h3',
						'features_list' => [
							[ '_id' => 'f_1', 'item_text' => 'مشاوره ماهانه' ],
							[ '_id' => 'f_2', 'item_text' => 'گزارش هفتگی' ],
						],
					],
				],
				[
					'id'         => 'w_cta',
					'elType'     => 'widget',
					'widgetType' => 'call-to-action',
					'settings'   => [
						'title'       => 'همین حالا شروع کنید',
						'description' => '<p>توضیح CTA</p>',
						'button'      => 'ثبت‌نام',
						'title_tag'   => 'h2',
					],
				],
				[
					'id'         => 'w_testi',
					'elType'     => 'widget',
					'widgetType' => 'testimonial',
					'settings'   => [
						'testimonial_content' => 'بهترین تجربه سئو',
						'testimonial_name'    => 'علی رضایی',
						'testimonial_job'     => 'مدیر محصول',
					],
				],
				[
					'id'         => 'w_alert',
					'elType'     => 'widget',
					'widgetType' => 'alert',
					'settings'   => [
						'alert_title'       => 'توجه مهم',
						'alert_description' => '<p>مهلت ثبت‌نام محدود است.</p>',
					],
				],
				[
					'id'         => 'w_img_custom',
					'elType'     => 'widget',
					'widgetType' => 'image',
					'settings'   => [
						'caption_source' => 'custom',
						'caption'        => 'کپشن سفارشی تصویر',
					],
				],
				[
					'id'         => 'w_img_att',
					'elType'     => 'widget',
					'widgetType' => 'image',
					'settings'   => [
						'caption_source' => 'attachment',
						'caption'        => 'کپشن کتابخانه رسانه',
					],
				],
			],
		],
	];

	update_post_meta( 701, '_elementor_edit_mode', 'builder' );
	update_post_meta( 701, '_elementor_data', wp_slash( (string) wp_json_encode( $elements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );

	$guard   = new Guard( new Auth() );
	$adapter = new Native_Adapter();
	$logger  = new Audit_Logger( $adapter );
	$el_tool = new Tool_Elementor_Text( $guard, $logger );

	// 1. list_widgets exposes repeaters & extended widgets
	$listed = $el_tool->handle( [ 'action' => 'list_widgets', 'post_id' => 701 ] );
	test_assert_true( ! is_wp_error( $listed ), 'W1A.1: list_widgets succeeds with repeaters & extended widgets' );
	$by_id = [];
	foreach ( (array) ( $listed['widgets'] ?? [] ) as $w ) {
		$by_id[ $w['widget_id'] ] = $w;
	}
	test_assert_same( 'سوال اول چیست؟', $by_id['w_acc']['fields']['tabs[0].tab_title'] ?? '', 'W1A.2: accordion exposes tabs[0].tab_title' );
	test_assert_same( 'پشتیبانی ۲۴ ساعته', $by_id['w_ilist']['fields']['icon_list[0].text'] ?? '', 'W1A.3: icon-list exposes icon_list[0].text' );
	test_assert_same( 'مشاوره ماهانه', $by_id['w_price']['fields']['features_list[0].item_text'] ?? '', 'W1A.4: price-table exposes features_list[0].item_text' );
	test_assert_true( ! empty( $by_id['w_img_custom']['editable'] ), 'W1A.5: image with caption_source=custom is editable' );
	test_assert_true( false === ( $by_id['w_img_att']['editable'] ?? true ), 'W1A.6: image with caption_source=attachment is locked' );

	// 2. Single repeater update on accordion + icon-list + extended scalar widgets
	$acc_upd = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_acc',
		'field'     => 'tabs[0].tab_title',
		'text'      => 'چگونه شروع کنیم؟',
	] );
	test_assert_true( ! is_wp_error( $acc_upd ) && 'verified' === ( $acc_upd['verification']['status'] ?? '' ), 'W1A.7: accordion tabs[0].tab_title updated and verified' );
	test_assert_same( 'چگونه شروع کنیم؟', Elementor_DOM_Helper::read_widget_state( 701, 'w_acc', 'tabs[0].tab_title' )['text'] ?? '', 'W1A.8: accordion repeater value persisted' );

	$il_upd = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_ilist',
		'field'     => 'icon_list[0].text',
		'text'      => 'پشتیبانی تخصصی و سریع',
	] );
	test_assert_true( ! is_wp_error( $il_upd ) && 'verified' === ( $il_upd['verification']['status'] ?? '' ), 'W1A.9: icon-list icon_list[0].text updated and verified' );

	$cta_upd = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_cta',
		'field'     => 'button',
		'text'      => 'مشاوره رایگان',
	] );
	test_assert_true( ! is_wp_error( $cta_upd ) && 'verified' === ( $cta_upd['verification']['status'] ?? '' ), 'W1A.10: call-to-action button updated and verified' );

	$tes_upd = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_testi',
		'field'     => 'testimonial_name',
		'text'      => 'سارا محمدی',
	] );
	test_assert_true( ! is_wp_error( $tes_upd ) && 'verified' === ( $tes_upd['verification']['status'] ?? '' ), 'W1A.11: testimonial_name updated and verified' );

	$al_upd = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_alert',
		'field'     => 'alert_title',
		'text'      => 'اطلاعیه جدید',
	] );
	test_assert_true( ! is_wp_error( $al_upd ) && 'verified' === ( $al_upd['verification']['status'] ?? '' ), 'W1A.12: alert_title updated and verified' );

	$img_ok = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_img_custom',
		'text'      => 'کپشن به‌روزشده تصویر',
	] );
	test_assert_true( ! is_wp_error( $img_ok ) && 'verified' === ( $img_ok['verification']['status'] ?? '' ), 'W1A.13: image custom caption updated and verified' );

	$img_lock = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_img_att',
		'text'      => 'نباید تغییر کند',
	] );
	test_assert_true( is_wp_error( $img_lock ) && 'mcp_image_caption_locked' === $img_lock->get_error_code(), 'W1A.14: image attachment caption blocked with mcp_image_caption_locked' );

	// 3. Batch update targeting flat + multiple items in same repeater widget (price-table + accordion)
	$batch_res = $el_tool->handle( [
		'action'  => 'batch_update_widgets',
		'post_id' => 701,
		'items'   => [
			[ 'widget_id' => 'w_price', 'field' => 'heading', 'text' => 'پکیج سازمانی', 'tag' => 'h2' ],
			[ 'widget_id' => 'w_price', 'field' => 'features_list[0].item_text', 'text' => 'مشاوره اختصاصی' ],
			[ 'widget_id' => 'w_price', 'field' => 'features_list[1].item_text', 'text' => 'گزارش روزانه' ],
			[ 'widget_id' => 'w_acc', 'field' => 'tabs[0].tab_content', 'text' => '<p>پاسخ به‌روزشده</p>' ],
		],
	] );
	test_assert_true( ! is_wp_error( $batch_res ) && 'verified' === ( $batch_res['verification']['status'] ?? '' ), 'W1A.15: Batch update across flat + multiple repeater items succeeds and verifies' );
	test_assert_same( 'پکیج سازمانی', Elementor_DOM_Helper::read_widget_state( 701, 'w_price', 'heading' )['text'] ?? '', 'W1A.16: price-table flat heading persisted' );
	test_assert_same( 'مشاوره اختصاصی', Elementor_DOM_Helper::read_widget_state( 701, 'w_price', 'features_list[0].item_text' )['text'] ?? '', 'W1A.17: price-table features_list[0] persisted' );
	test_assert_same( 'گزارش روزانه', Elementor_DOM_Helper::read_widget_state( 701, 'w_price', 'features_list[1].item_text' )['text'] ?? '', 'W1A.18: price-table features_list[1] persisted' );

	$raw_701 = (string) get_post_meta( 701, '_elementor_data', true );
	test_assert_true( false !== strpos( $raw_701, '"_id":"f_1"' ) && false !== strpos( $raw_701, '"_keep_empty_obj":{}' ), 'W1A.19: Repeater item _id and empty stdClass {} preserved losslessly' );

	// 4. Negative cases: out-of-bounds index, invalid sub-field, dynamic tag on repeater item
	$oob_err = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_acc',
		'field'     => 'tabs[99].tab_title',
		'text'      => 'خارج از محدوده',
	] );
	test_assert_true( is_wp_error( $oob_err ) && 'mcp_repeater_index_out_of_bounds' === $oob_err->get_error_code(), 'W1A.20: Out-of-bounds repeater index rejected' );

	$bad_sub_err = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_acc',
		'field'     => 'tabs[0].nonexistent',
		'text'      => 'نامعتبر',
	] );
	test_assert_true( is_wp_error( $bad_sub_err ) && 'mcp_invalid_widget_field' === $bad_sub_err->get_error_code(), 'W1A.21: Invalid repeater sub-field rejected' );

	$dyn_rep_err = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_acc',
		'field'     => 'tabs[1].tab_title',
		'text'      => 'نباید روی داینامیک بنویسد',
	] );
	test_assert_true( is_wp_error( $dyn_rep_err ) && 'mcp_dynamic_field_locked' === $dyn_rep_err->get_error_code(), 'W1A.22: Dynamic tag on repeater item blocks overwrite' );

	// 5. Rollback of repeater batch (normal, conflict, force=true) + staging -> apply_staged
	$batch_log_id = (int) ( $batch_res['log_id'] ?? 0 );
	Elementor_DOM_Helper::update_widget_text( 701, [ 'widget_id' => 'w_price', 'field' => 'features_list[1].item_text', 'text' => 'تغییر دستی' ] );
	$rb_conflict = $logger->rollback( $batch_log_id, false );
	test_assert_true( is_wp_error( $rb_conflict ) && 'mcp_rollback_conflict' === $rb_conflict->get_error_code(), 'W1A.23: Repeater batch rollback detects manual edit conflict' );

	$rb_forced = $logger->rollback( $batch_log_id, true );
	test_assert_true( true === $rb_forced, 'W1A.24: Forced repeater batch rollback succeeds' );
	test_assert_same( 'پکیج حرفه‌ای', Elementor_DOM_Helper::read_widget_state( 701, 'w_price', 'heading' )['text'] ?? '', 'W1A.25: price-table heading reverted' );
	test_assert_same( 'گزارش هفتگی', Elementor_DOM_Helper::read_widget_state( 701, 'w_price', 'features_list[1].item_text' )['text'] ?? '', 'W1A.26: price-table features_list[1] reverted' );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'staging',
		'allowed_post_types' => [ 'post', 'page' ],
	] );
	$staged_rep = $el_tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 701,
		'widget_id' => 'w_ilist',
		'field'     => 'icon_list[0].text',
		'text'      => 'متن استیج‌شده لیست',
	] );
	test_assert_same( 'staged_for_approval', $staged_rep['status'] ?? '', 'W1A.27: Staging mode stages repeater update' );
	test_assert_true( true === $logger->apply_staged( (int) ( $staged_rep['log_id'] ?? 0 ) ), 'W1A.28: apply_staged applies repeater update' );
	test_assert_same( 'متن استیج‌شده لیست', Elementor_DOM_Helper::read_widget_state( 701, 'w_ilist', 'icon_list[0].text' )['text'] ?? '', 'W1A.29: Staged repeater update persisted' );

	// =========================================================================
	// PART B: Core Post Text Editing (edit_post_core_text)
	// =========================================================================
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	$GLOBALS['wp_test_posts'][702] = new WP_Post( [
		'ID'           => 702,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'immutable-slug-702',
		'post_title'   => 'عنوان اصلی مقاله',
		'post_excerpt' => 'خلاصه اولیه مقاله',
		'post_content' => '<p>محتوای اصلی که هرگز نباید تغییر کند.</p>',
	] );

	$core_tool = new Tool_Post_Core_Text( $guard, $logger );

	// 1. inspect_post_text
	$insp = $core_tool->handle( [ 'action' => 'inspect_post_text', 'post_id' => 702 ] );
	test_assert_true( ! is_wp_error( $insp ), 'W1B.1: inspect_post_text succeeds' );
	test_assert_same( 'عنوان اصلی مقاله', $insp['post_title'] ?? '', 'W1B.2: inspect_post_text returns post_title' );
	test_assert_same( 'خلاصه اولیه مقاله', $insp['post_excerpt'] ?? '', 'W1B.3: inspect_post_text returns post_excerpt' );
	$hash_702 = (string) ( $insp['content_hash'] ?? '' );
	test_assert_true( '' !== $hash_702, 'W1B.4: inspect_post_text returns content_hash' );

	// 2. dry_run writes 0 changes
	$dry = $core_tool->handle( [
		'action'       => 'update_post_text',
		'post_id'      => 702,
		'post_title'   => 'پیش‌نمایش عنوان',
		'post_excerpt' => 'پیش‌نمایش خلاصه',
		'dry_run'      => true,
	] );
	test_assert_same( 'dry_run', $dry['status'] ?? '', 'W1B.5: dry_run returns status=dry_run' );
	test_assert_same( 'عنوان اصلی مقاله', $GLOBALS['wp_test_posts'][702]->post_title, 'W1B.6: dry_run does not mutate post_title' );

	// 3. Negative checks: empty title, XSS stripping, stale hash, scope enforcement
	$empty_err = $core_tool->handle( [
		'action'     => 'update_post_text',
		'post_id'    => 702,
		'post_title' => '   <script>alert(1)</script>   ',
	] );
	test_assert_true( is_wp_error( $empty_err ) && 'mcp_empty_post_title' === $empty_err->get_error_code(), 'W1B.7: Empty/script-only post_title rejected' );

	$stale_err = $core_tool->handle( [
		'action'        => 'update_post_text',
		'post_id'       => 702,
		'post_title'    => 'نباید اعمال شود',
		'expected_hash' => str_repeat( '0', 64 ),
	] );
	test_assert_true( is_wp_error( $stale_err ) && 'mcp_stale_post_text' === $stale_err->get_error_code(), 'W1B.8: expected_hash mismatch returns mcp_stale_post_text' );

	$ro_auth = new Auth();
	$ro_auth->set_client_context( 'cli_ro', [ 'read_only' ] );
	$ro_core = new Tool_Post_Core_Text( new Guard( $ro_auth ), $logger );
	$ro_err  = $ro_core->handle( [ 'action' => 'update_post_text', 'post_id' => 702, 'post_title' => 'غیرمجاز' ] );
	test_assert_true( is_wp_error( $ro_err ) && 'mcp_insufficient_scope' === $ro_err->get_error_code(), 'W1B.9: read_only token cannot run update_post_text' );

	// 4. Live update + XSS sanitization + immutability + Read-After-Write verification + Atomic_Lock contention
	$live = $core_tool->handle( [
		'action'        => 'update_post_text',
		'post_id'       => 702,
		'post_title'    => 'عنوان جدید <b>سئو</b>',
		'post_excerpt'  => 'خلاصه جدید <script>bad()</script>مقاله',
		'expected_hash' => $hash_702,
	] );
	test_assert_true( ! is_wp_error( $live ) && 'applied' === ( $live['status'] ?? '' ), 'W1B.10: Live update_post_text succeeds' );
	test_assert_same( 'verified', $live['verification']['status'] ?? '', 'W1B.11: Post_Core_Mutation_Handler verifies written state' );
	test_assert_same( 'عنوان جدید سئو', $GLOBALS['wp_test_posts'][702]->post_title, 'W1B.12: post_title sanitized and updated' );
	test_assert_same( 'خلاصه جدید مقاله', $GLOBALS['wp_test_posts'][702]->post_excerpt, 'W1B.13: post_excerpt sanitized and updated' );
	test_assert_same( '<p>محتوای اصلی که هرگز نباید تغییر کند.</p>', $GLOBALS['wp_test_posts'][702]->post_content, 'W1B.14: post_content remains 100% immutable' );
	test_assert_same( 'immutable-slug-702', $GLOBALS['wp_test_posts'][702]->post_name, 'W1B.15: post_name (slug) remains 100% immutable' );

	$tok = Atomic_Lock::acquire( 'wp_seo_mcp_post_mut_702', 10, 0 );
	$lck = $core_tool->handle( [ 'action' => 'update_post_text', 'post_id' => 702, 'post_title' => 'قفل' ] );
	test_assert_true( is_wp_error( $lck ) && 'mcp_concurrent_mutation' === $lck->get_error_code(), 'W1B.16: Atomic_Lock blocks concurrent edit_post_core_text' );
	if ( null !== $tok ) {
		Atomic_Lock::release( 'wp_seo_mcp_post_mut_702', $tok );
	}

	// 5. Rollback (conflict + force=true) + staging -> apply_staged
	$log_id = (int) ( $live['log_id'] ?? 0 );
	$GLOBALS['wp_test_posts'][702]->post_title = 'ویرایش دستی عنوان';
	$rb_c = $logger->rollback( $log_id, false );
	test_assert_true( is_wp_error( $rb_c ) && 'mcp_rollback_conflict' === $rb_c->get_error_code(), 'W1B.17: Post_Core rollback detects manual edit conflict' );
	test_assert_true( true === $logger->rollback( $log_id, true ), 'W1B.18: Forced Post_Core rollback succeeds' );
	test_assert_same( 'عنوان اصلی مقاله', $GLOBALS['wp_test_posts'][702]->post_title, 'W1B.19: post_title reverted to original' );
	test_assert_same( 'خلاصه اولیه مقاله', $GLOBALS['wp_test_posts'][702]->post_excerpt, 'W1B.20: post_excerpt reverted to original' );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'staging',
		'allowed_post_types' => [ 'post', 'page' ],
	] );
	$stg = $core_tool->handle( [ 'action' => 'update_post_text', 'post_id' => 702, 'post_title' => 'عنوان استیج‌شده' ] );
	test_assert_same( 'staged_for_approval', $stg['status'] ?? '', 'W1B.21: Staging mode returns staged_for_approval' );
	test_assert_true( true === $logger->apply_staged( (int) ( $stg['log_id'] ?? 0 ) ), 'W1B.22: apply_staged applies post_core:fields cleanly' );
	test_assert_same( 'عنوان استیج‌شده', $GLOBALS['wp_test_posts'][702]->post_title, 'W1B.23: Staged post_title applied' );

	// 6. Profile gating check
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'staging',
		'tool_profile'       => 'content_editor',
		'allowed_post_types' => [ 'post', 'page' ],
	] );
	$rt_ce = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $rt_ce['registry']->has( 'edit_post_core_text' ), 'W1B.24: content_editor profile exposes edit_post_core_text' );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'read_only',
		'tool_profile'       => 'audit_only',
		'allowed_post_types' => [ 'post', 'page' ],
	] );
	$rt_ao = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( ! $rt_ao['registry']->has( 'edit_post_core_text' ), 'W1B.25: audit_only profile hides edit_post_core_text' );
}
