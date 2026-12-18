<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Admin\Admin_Preview_Renderer;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Elementor_Text;

function run_v360_wave3_batch_widgets_tests(): void {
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

	$GLOBALS['wp_test_posts'][361] = new WP_Post( [
		'ID'          => 361,
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_name'   => 'batch-page',
		'post_title'  => 'صفحه تست ویرایش گروهی',
	] );

	$elements = [
		[
			'id'       => 'sec_batch',
			'elType'   => 'container',
			'settings' => [ '_keep_empty_obj' => new stdClass() ],
			'elements' => [
				[
					'id'         => 'w_h1',
					'elType'     => 'widget',
					'widgetType' => 'heading',
					'settings'   => [
						'title'       => 'عنوان قدیمی صفحه',
						'header_size' => 'h2',
					],
				],
				[
					'id'         => 'w_txt',
					'elType'     => 'widget',
					'widgetType' => 'text-editor',
					'settings'   => [
						'editor' => '<p>پاراگراف قدیمی</p>',
					],
				],
				[
					'id'         => 'w_wd',
					'elType'     => 'widget',
					'widgetType' => 'wd_title',
					'settings'   => [
						'title' => 'کارت قدیمی',
						'tag'   => 'h4',
					],
				],
				[
					'id'         => 'w_same',
					'elType'     => 'widget',
					'widgetType' => 'button',
					'settings'   => [
						'text' => 'شروع مشاوره',
					],
				],
				[
					'id'         => 'w_dyn',
					'elType'     => 'widget',
					'widgetType' => 'heading',
					'settings'   => [
						'title'       => 'تیتر داینامیک',
						'header_size' => 'h2',
						'__dynamic__' => [ 'title' => '[elementor-tag id="1"]' ],
					],
				],
			],
		],
	];

	update_post_meta( 361, '_elementor_edit_mode', 'builder' );
	update_post_meta( 361, '_elementor_data', wp_slash( (string) wp_json_encode( $elements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );

	$guard   = new Guard( new Auth() );
	$adapter = new Native_Adapter();
	$logger  = new Audit_Logger( $adapter );
	$tool    = new Tool_Elementor_Text( $guard, $logger );

	// 1. Batch limit (> 20 items) rejected
	$too_many = [];
	for ( $i = 0; $i < 21; $i++ ) {
		$too_many[] = [ 'widget_id' => 'w_' . $i, 'text' => 'x' ];
	}
	$limit_err = $tool->handle( [
		'action'  => 'batch_update_widgets',
		'post_id' => 361,
		'items'   => $too_many,
	] );
	test_assert_true( is_wp_error( $limit_err ) && 'mcp_batch_limit_exceeded' === $limit_err->get_error_code(), 'W3.1: >20 items rejected with mcp_batch_limit_exceeded' );

	// 2. All-or-Nothing pre-flight failure (valid + missing + dynamic + duplicate) writes 0 changes
	$fail_res = $tool->handle( [
		'action'  => 'batch_update_widgets',
		'post_id' => 361,
		'items'   => [
			[ 'widget_id' => 'w_h1', 'text' => 'نباید ذخیره شود' ],
			[ 'widget_id' => 'w_h1', 'text' => 'تکراری روی همان فیلد' ],
			[ 'widget_id' => 'w_missing', 'text' => 'ناموجود' ],
			[ 'widget_id' => 'w_dyn', 'text' => 'قفل داینامیک' ],
		],
	] );
	test_assert_true( is_wp_error( $fail_res ) && 'mcp_batch_validation_failed' === $fail_res->get_error_code(), 'W3.2: Mixed invalid batch fails pre-flight with mcp_batch_validation_failed' );
	$err_data = is_wp_error( $fail_res ) ? $fail_res->get_error_data() : [];
	test_assert_same( 3, count( $err_data['item_errors'] ?? [] ), 'W3.3: All 3 invalid items reported in item_errors' );
	$h1_unchanged = Elementor_DOM_Helper::read_widget_state( 361, 'w_h1' );
	test_assert_same( 'عنوان قدیمی صفحه', $h1_unchanged['text'] ?? '', 'W3.4: All-or-Nothing guarantee: w_h1 was not modified on failed batch' );

	// 3. Dry-run preview returns diff without writing
	$dry_res = $tool->handle( [
		'action'  => 'batch_update_widgets',
		'post_id' => 361,
		'dry_run' => true,
		'items'   => [
			[ 'widget_id' => 'w_h1', 'text' => 'عنوان جدید صفحه', 'tag' => 'h1' ],
			[ 'widget_id' => 'w_same', 'text' => 'شروع مشاوره' ],
		],
	] );
	test_assert_same( 'dry_run', $dry_res['status'] ?? '', 'W3.5: dry_run returns status=dry_run' );
	test_assert_same( 1, $dry_res['would_update_count'] ?? -1, 'W3.6: dry_run reports would_update_count=1' );
	test_assert_same( 1, $dry_res['unchanged_count'] ?? -1, 'W3.7: dry_run reports unchanged_count=1' );
	$h1_after_dry = Elementor_DOM_Helper::read_widget_state( 361, 'w_h1' );
	test_assert_same( 'عنوان قدیمی صفحه', $h1_after_dry['text'] ?? '', 'W3.8: dry_run writes 0 changes' );

	// 4. Live atomic batch update (heading + text-editor + wd_title + 1 unchanged)
	$live_res = $tool->handle( [
		'action'          => 'batch_update_widgets',
		'post_id'         => 361,
		'idempotency_key' => 'batch_home_v360_01',
		'items'           => [
			[ 'widget_id' => 'w_h1', 'text' => 'عنوان جدید صفحه', 'tag' => 'h1' ],
			[ 'widget_id' => 'w_txt', 'text' => '<p>پاراگراف <strong>جدید</strong></p>' ],
			[ 'widget_id' => 'w_wd', 'text' => 'کارت جدید وودمارت', 'tag' => 'h3' ],
			[ 'widget_id' => 'w_same', 'text' => 'شروع مشاوره' ],
		],
	] );
	test_assert_true( ! is_wp_error( $live_res ), 'W3.9: live_safe batch_update_widgets succeeds' );
	test_assert_same( 'applied', $live_res['status'] ?? '', 'W3.10: batch status is applied' );
	test_assert_same( 3, $live_res['updated_count'] ?? -1, 'W3.11: updated_count is 3' );
	test_assert_same( 1, $live_res['unchanged_count'] ?? -1, 'W3.12: unchanged_count is 1' );
	test_assert_same( true, $live_res['verification']['verified'] ?? false, 'W3.13: Read-After-Write verification verified=true' );
	test_assert_same( 'verified', $live_res['verification']['status'] ?? '', 'W3.14: Verification status is exact "verified"' );
	test_assert_same( 3, $live_res['verification']['verified_count'] ?? -1, 'W3.15: verified_count is 3' );

	$h1_live  = Elementor_DOM_Helper::read_widget_state( 361, 'w_h1' );
	$txt_live = Elementor_DOM_Helper::read_widget_state( 361, 'w_txt' );
	$wd_live  = Elementor_DOM_Helper::read_widget_state( 361, 'w_wd' );
	test_assert_same( 'عنوان جدید صفحه', $h1_live['text'] ?? '', 'W3.16: w_h1 text persisted' );
	test_assert_same( 'h1', $h1_live['tag'] ?? '', 'W3.17: w_h1 tag persisted as h1' );
	test_assert_same( '<p>پاراگراف <strong>جدید</strong></p>', $txt_live['text'] ?? '', 'W3.18: w_txt HTML persisted' );
	test_assert_same( 'کارت جدید وودمارت', $wd_live['text'] ?? '', 'W3.19: wd_title text persisted' );
	test_assert_same( 'h3', $wd_live['tag'] ?? '', 'W3.20: wd_title tag persisted as h3' );

	$raw_after = (string) get_post_meta( 361, '_elementor_data', true );
	test_assert_true( false !== strpos( $raw_after, '"_keep_empty_obj":{}' ), 'W3.21: Lossless stdClass {} preserved after batch update' );

	// 5. Idempotency replay protection
	$replay_res = $tool->handle( [
		'action'          => 'batch_update_widgets',
		'post_id'         => 361,
		'idempotency_key' => 'batch_home_v360_01',
		'items'           => [
			[ 'widget_id' => 'w_h1', 'text' => 'تغییر دوباره' ],
		],
	] );
	test_assert_same( 'duplicate_ignored', $replay_res['status'] ?? '', 'W3.22: Duplicate idempotency_key returns duplicate_ignored' );
	test_assert_same( true, $replay_res['idempotent_replay'] ?? false, 'W3.23: idempotent_replay flag is true' );
	test_assert_same( (int) ( $live_res['log_id'] ?? -1 ), (int) ( $replay_res['log_id'] ?? -2 ), 'W3.24: Replay returns original log_id' );

	// 6. Rollback conflict detection & forced atomic rollback
	$log_id = (int) ( $live_res['log_id'] ?? 0 );
	Elementor_DOM_Helper::update_widget_text( 361, [ 'widget_id' => 'w_txt', 'text' => '<p>ویرایش دستی وسط کار</p>' ] );

	$rb_conflict = $logger->rollback( $log_id, false );
	test_assert_true( is_wp_error( $rb_conflict ) && 'mcp_rollback_conflict' === $rb_conflict->get_error_code(), 'W3.25: Rollback detects manual edit on one widget and returns mcp_rollback_conflict' );
	$h1_still_new = Elementor_DOM_Helper::read_widget_state( 361, 'w_h1' );
	test_assert_same( 'عنوان جدید صفحه', $h1_still_new['text'] ?? '', 'W3.26: Conflict aborts rollback atomically before reverting other widgets' );

	$rb_forced = $logger->rollback( $log_id, true );
	test_assert_true( true === $rb_forced, 'W3.27: Forced rollback succeeds atomically' );
	test_assert_same( 'عنوان قدیمی صفحه', Elementor_DOM_Helper::read_widget_state( 361, 'w_h1' )['text'] ?? '', 'W3.28: w_h1 reverted to original' );
	test_assert_same( 'h2', Elementor_DOM_Helper::read_widget_state( 361, 'w_h1' )['tag'] ?? '', 'W3.29: w_h1 tag reverted to h2' );
	test_assert_same( '<p>پاراگراف قدیمی</p>', Elementor_DOM_Helper::read_widget_state( 361, 'w_txt' )['text'] ?? '', 'W3.30: w_txt reverted to original' );
	test_assert_same( 'h4', Elementor_DOM_Helper::read_widget_state( 361, 'w_wd' )['tag'] ?? '', 'W3.31: wd_title tag reverted to h4' );

	// 7. Staging mode + stale snapshot detection + apply_staged
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'staging',
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	$staged_res = $tool->handle( [
		'action'  => 'batch_update_widgets',
		'post_id' => 361,
		'items'   => [
			[ 'widget_id' => 'w_h1', 'text' => 'عنوان استیج‌شده' ],
			[ 'widget_id' => 'w_wd', 'text' => 'کارت استیج‌شده', 'tag' => 'h3' ],
		],
	] );
	test_assert_same( 'staged_for_approval', $staged_res['status'] ?? '', 'W3.32: Staging mode returns staged_for_approval' );
	test_assert_same( 2, $staged_res['staged_count'] ?? -1, 'W3.33: staged_count is 2' );
	$staged_id = (int) ( $staged_res['log_id'] ?? 0 );

	$apply_staged = $logger->apply_staged( $staged_id );
	test_assert_true( true === $apply_staged, 'W3.34: apply_staged applies elementor:widget_batch cleanly' );
	test_assert_same( 'عنوان استیج‌شده', Elementor_DOM_Helper::read_widget_state( 361, 'w_h1' )['text'] ?? '', 'W3.35: Staged w_h1 applied' );
	test_assert_same( 'h3', Elementor_DOM_Helper::read_widget_state( 361, 'w_wd' )['tag'] ?? '', 'W3.36: Staged wd_title tag applied' );

	// Stale snapshot test
	$staged_2 = $tool->handle( [
		'action'  => 'batch_update_widgets',
		'post_id' => 361,
		'items'   => [
			[ 'widget_id' => 'w_h1', 'text' => 'عنوان استیج دوم' ],
		],
	] );
	$staged_2_id = (int) ( $staged_2['log_id'] ?? 0 );
	Elementor_DOM_Helper::update_widget_text( 361, [ 'widget_id' => 'w_h1', 'text' => 'تغییر خارجی قبل از تایید' ] );
	$stale_res = $logger->apply_staged( $staged_2_id );
	test_assert_true( is_wp_error( $stale_res ) && 'mcp_stale_snapshot' === $stale_res->get_error_code(), 'W3.37: apply_staged blocks stale batch snapshot with mcp_stale_snapshot' );

	// 8. Admin_Preview_Renderer multi-row batch diff table + XSS escaping
	$old_batch_json = (string) wp_json_encode( [
		'items' => [
			[ 'widget_id' => 'w_wd', 'widget_type' => 'wd_title', 'field' => 'title', 'text' => 'تیتر قدیم', 'tag' => 'h4' ],
		],
	], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$new_batch_json = (string) wp_json_encode( [
		'items' => [
			[ 'widget_id' => 'w_wd', 'widget_type' => 'wd_title', 'field' => 'title', 'text' => 'تیتر جدید <script>alert(1)</script>', 'tag' => 'h3' ],
		],
	], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

	$diff_html = Admin_Preview_Renderer::render_diff( $old_batch_json, $new_batch_json );
	test_assert_true( false !== strpos( $diff_html, 'wp-seo-mcp-batch-table' ), 'W3.38: render_diff auto-delegates widget batch JSON to multi-row table' );
	test_assert_true( false !== strpos( $diff_html, 'w_wd' ) && false !== strpos( $diff_html, 'wd_title' ), 'W3.39: Batch table displays widget_id and widget_type' );
	test_assert_true( false !== strpos( $diff_html, '&lt;h4&gt;' ) && false !== strpos( $diff_html, '&lt;h3&gt;' ), 'W3.40: Batch table displays escaped tag badges' );
	test_assert_true( false === strpos( $diff_html, '<script>' ), 'W3.41: Batch table neutralizes XSS payloads' );

	// 9. Negative & concurrency tests: icon-box missing field, Atomic_Lock contention, and schema filter
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page' ],
	] );
	$GLOBALS['wp_test_posts'][362] = new WP_Post( [
		'ID'          => 362,
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_name'   => 'batch-icon-box',
		'post_title'  => 'صفحه تست icon-box',
	] );
	update_post_meta( 362, '_elementor_edit_mode', 'builder' );
	update_post_meta( 362, '_elementor_data', wp_slash( (string) wp_json_encode( [
		[
			'id'       => 'sec_ib',
			'elType'   => 'container',
			'elements' => [
				[
					'id'         => 'w_ib_1',
					'elType'     => 'widget',
					'widgetType' => 'icon-box',
					'settings'   => [
						'title_text'       => 'عنوان باکس',
						'description_text' => 'توضیح باکس',
						'title_size'       => 'h3',
					],
				],
			],
		],
	], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );

	$missing_field_batch = $tool->handle( [
		'action'  => 'batch_update_widgets',
		'post_id' => 362,
		'items'   => [
			[ 'widget_id' => 'w_ib_1', 'text' => 'بدون فیلد' ],
		],
	] );
	test_assert_true( is_wp_error( $missing_field_batch ) && 'mcp_batch_validation_failed' === $missing_field_batch->get_error_code(), 'W3.42: icon-box batch update without explicit field fails validation' );

	$bad_backslash_link = $tool->handle( [
		'action'    => 'update_link',
		'post_id'   => 362,
		'widget_id' => 'w_ib_1',
		'url'       => '/\\evil.com',
	] );
	test_assert_true( is_wp_error( $bad_backslash_link ) && 'mcp_unsafe_url' === $bad_backslash_link->get_error_code(), 'W3.43: Backslash open-redirect URL blocked in update_link' );

	// Atomic_Lock contention test using shared post lock key
	$held_token = \WP_SEO_MCP\Security\Atomic_Lock::acquire( 'wp_seo_mcp_post_mut_362', 10, 0 );
	test_assert_true( null !== $held_token, 'W3.44: Shared post lock acquired for contention test' );
	$locked_res = $tool->handle( [
		'action'    => 'update_widget',
		'post_id'   => 362,
		'widget_id' => 'w_ib_1',
		'field'     => 'title_text',
		'text'      => 'نباید هنگام قفل اعمال شود',
	] );
	test_assert_true( is_wp_error( $locked_res ) && 'mcp_concurrent_mutation' === $locked_res->get_error_code(), 'W3.45: Concurrent update_widget blocked by shared post Atomic_Lock' );
	if ( null !== $held_token ) {
		\WP_SEO_MCP\Security\Atomic_Lock::release( 'wp_seo_mcp_post_mut_362', $held_token );
	}
}
