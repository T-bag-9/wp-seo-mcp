<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Editable_Surfaces;
use WP_SEO_MCP\Tools\Tool_Site_Meta_Text;

function run_v370_wave3_surfaces_menus_custom_meta_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [
			'edit_post'          => true,
			'manage_options'     => true,
			'edit_others_posts'  => true,
			'edit_theme_options' => true,
		],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'                  => true,
		'bound_user_id'            => 1,
		'execution_mode'           => 'live_safe',
		'allowed_post_types'       => [ 'post', 'page', 'attachment' ],
		'allowed_custom_meta_keys' => [ 'hero_subtitle', 'cta_badge', 'non_scalar_meta' ],
	] );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$logger  = new Audit_Logger( $adapter, $auth );

	// =========================================================================
	// PART A: inspect_editable_surfaces
	// =========================================================================
	$surfaces_tool = new Tool_Editable_Surfaces( $guard, $adapter );

	// 1. Elementor page + 12 widgets for max_content_slots truncation test
	$GLOBALS['wp_test_posts'][901] = new WP_Post( [
		'ID'           => 901,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => 'wave3-elementor',
		'post_title'   => 'صفحه المنتور تست',
		'post_excerpt' => 'خلاصه المنتور',
	] );
	$el_widgets = [];
	for ( $i = 0; $i < 12; $i++ ) {
		$el_widgets[] = [
			'id'         => 'w_' . $i,
			'elType'     => 'widget',
			'widgetType' => 'heading',
			'settings'   => [ 'title' => 'تیتر ' . $i, 'header_size' => 'h2' ],
		];
	}
	update_post_meta( 901, '_elementor_edit_mode', 'builder' );
	update_post_meta( 901, '_elementor_data', (string) wp_json_encode( [
		[ 'id' => 'sec1', 'elType' => 'container', 'settings' => [], 'elements' => $el_widgets ],
	] ) );
	update_post_meta( 901, 'hero_subtitle', 'زیرتیتر سفارشی' );

	$el_res = $surfaces_tool->handle( [ 'post_id' => 901, 'max_content_slots' => 10 ] );
	test_assert_true( ! is_wp_error( $el_res ), 'W3A.1: inspect_editable_surfaces succeeds for Elementor' );
	test_assert_same( 'elementor', $el_res['editor_mode'] ?? '', 'W3A.2: Elementor editor_mode detected' );
	test_assert_same( 'edit_elementor_text', $el_res['recommended_content_tool'] ?? '', 'W3A.3: Elementor tool recommended' );
	test_assert_same( 12, $el_res['content']['total_slots'] ?? 0, 'W3A.4: Elementor total_slots = 12' );
	test_assert_true( ! empty( $el_res['content']['truncated'] ), 'W3A.5: max_content_slots=10 truncates 12 slots' );
	test_assert_same( 10, count( $el_res['content']['slots'] ?? [] ), 'W3A.6: slots sliced to 10' );
	test_assert_same( 'edit_post_core_text', $el_res['core']['tool'] ?? '', 'W3A.7: core tool mapped' );
	test_assert_same( 'زیرتیتر سفارشی', $el_res['custom_meta']['fields'][0]['value'] ?? '', 'W3A.8: custom_meta surfaced' );

	// 2. Gutenberg page + include filter
	$GLOBALS['wp_test_posts'][902] = new WP_Post( [
		'ID'           => 902,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'wave3-gb',
		'post_title'   => 'پست گوتنبرگ',
		'post_content' => "<!-- wp:paragraph -->\n<p>متن گوتنبرگ</p>\n<!-- /wp:paragraph -->",
	] );
	$gb_res = $surfaces_tool->handle( [ 'post_id' => 902, 'include' => [ 'core', 'content' ] ] );
	test_assert_same( 'gutenberg', $gb_res['editor_mode'] ?? '', 'W3A.9: Gutenberg editor_mode detected' );
	test_assert_same( 'edit_gutenberg_blocks', $gb_res['recommended_content_tool'] ?? '', 'W3A.10: Gutenberg tool recommended' );
	test_assert_true( isset( $gb_res['core'], $gb_res['content'] ) && ! isset( $gb_res['seo_meta'] ) && ! isset( $gb_res['media'] ), 'W3A.11: include filter restricts sections' );

	// 3. Classic HTML page
	$GLOBALS['wp_test_posts'][903] = new WP_Post( [
		'ID'           => 903,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'wave3-classic',
		'post_title'   => 'پست کلاسیک',
		'post_content' => '<h2>تیتر کلاسیک</h2><p>پاراگراف کلاسیک</p>',
	] );
	$ch_res = $surfaces_tool->handle( [ 'post_id' => 903 ] );
	test_assert_same( 'classic_html', $ch_res['editor_mode'] ?? '', 'W3A.12: Classic HTML editor_mode detected' );
	test_assert_same( 'edit_classic_html_text', $ch_res['recommended_content_tool'] ?? '', 'W3A.13: Classic HTML tool recommended' );

	// 4. Read-only scope check: empty-scope token is rejected; read_only token succeeds
	$auth->set_client_context( 'test_client', [] );
	$ro_err = $surfaces_tool->handle( [ 'post_id' => 901 ] );
	test_assert_true( is_wp_error( $ro_err ), 'W3A.14: inspect_editable_surfaces rejects empty-scope token' );
	$auth->set_client_context( 'test_client', [ 'read_only' ] );
	$ro_ok = $surfaces_tool->handle( [ 'post_id' => 901, 'include' => [ 'core' ] ] );
	test_assert_true( ! is_wp_error( $ro_ok ) && isset( $ro_ok['core'] ), 'W3A.15: inspect_editable_surfaces allows read_only scope' );
	$auth->set_client_context( '', [] );

	// =========================================================================
	// PART B: edit_site_and_meta_text (Navigation Menu Items)
	// =========================================================================
	$site_tool = new Tool_Site_Meta_Text( $guard, $logger );

	$GLOBALS['wp_test_posts'][910] = new WP_Post( [
		'ID'           => 910,
		'post_type'    => 'nav_menu_item',
		'post_status'  => 'publish',
		'post_title'   => 'صفحه اصلی',
		'post_excerpt' => 'بازگشت به خانه',
	] );
	$GLOBALS['wp_test_posts'][911] = new WP_Post( [
		'ID'           => 911,
		'post_type'    => 'nav_menu_item',
		'post_status'  => 'publish',
		'post_title'   => '',
		'post_excerpt' => '',
	] );
	$GLOBALS['wp_test_nav_menus'] = [
		(object) [ 'term_id' => 11, 'name' => 'منوی اصلی' ],
	];
	$GLOBALS['wp_test_nav_menu_items'][11] = [
		(object) [
			'ID'               => 910,
			'title'            => 'صفحه اصلی',
			'attr_title'       => 'بازگشت به خانه',
			'post_title'       => 'صفحه اصلی',
			'post_excerpt'     => 'بازگشت به خانه',
			'url'              => 'https://example.com/',
			'menu_item_parent' => 0,
		],
		(object) [
			'ID'               => 911,
			'title'            => 'برگه درباره ما',
			'attr_title'       => '',
			'post_title'       => '',
			'post_excerpt'     => '',
			'url'              => 'https://example.com/about/',
			'menu_item_parent' => 0,
		],
	];

	$menu_list = $site_tool->handle( [ 'action' => 'list_menu_items' ] );
	test_assert_true( ! is_wp_error( $menu_list ) && 2 === count( $menu_list['items'] ?? [] ), 'W3B.1: list_menu_items returns menu items' );
	$menu_hash      = (string) ( $menu_list['items'][0]['content_hash'] ?? '' );
	$menu_911_hash  = (string) ( $menu_list['items'][1]['content_hash'] ?? '' );
	test_assert_true( '' !== $menu_hash, 'W3B.2: list_menu_items includes content_hash' );
	test_assert_same( 'برگه درباره ما', $menu_list['items'][1]['title'] ?? '', 'W3B.2b: list_menu_items exposes display title when post_title is empty' );
	$menu_911_upd = $site_tool->handle( [
		'action'        => 'update_menu_item_text',
		'item_id'       => 911,
		'title'         => 'درباره ما',
		'expected_hash' => $menu_911_hash,
		'dry_run'       => true,
	] );
	test_assert_same( 'dry_run', $menu_911_upd['status'] ?? '', 'W3B.2c: list_menu_items content_hash matches update_menu_item_text when post_title is empty' );

	// dry_run
	$menu_dry = $site_tool->handle( [
		'action'  => 'update_menu_item_text',
		'item_id' => 910,
		'title'   => 'خانه جدید',
		'dry_run' => true,
	] );
	test_assert_same( 'dry_run', $menu_dry['status'] ?? '', 'W3B.3: menu dry_run returns preview' );
	test_assert_same( 'صفحه اصلی', $GLOBALS['wp_test_posts'][910]->post_title, 'W3B.4: menu dry_run does not mutate' );

	// Negative checks
	$bad_item = $site_tool->handle( [ 'action' => 'update_menu_item_text', 'item_id' => 901, 'title' => 'X' ] );
	test_assert_true( is_wp_error( $bad_item ) && 'mcp_invalid_menu_item' === $bad_item->get_error_code(), 'W3B.5: rejects non-nav_menu_item post' );

	$empty_menu_title = $site_tool->handle( [ 'action' => 'update_menu_item_text', 'item_id' => 910, 'title' => '   ' ] );
	test_assert_true( is_wp_error( $empty_menu_title ) && 'mcp_empty_menu_title' === $empty_menu_title->get_error_code(), 'W3B.6: rejects empty menu title' );

	$stale_menu = $site_tool->handle( [
		'action'        => 'update_menu_item_text',
		'item_id'       => 910,
		'title'         => 'خانه',
		'expected_hash' => 'wrong_hash',
	] );
	test_assert_true( is_wp_error( $stale_menu ) && 'mcp_stale_menu_item' === $stale_menu->get_error_code(), 'W3B.7: rejects stale expected_hash on menu item' );

	// Capability check (missing edit_theme_options)
	$GLOBALS['wp_test_users'][1]->caps['edit_theme_options'] = false;
	$no_cap = $site_tool->handle( [ 'action' => 'update_menu_item_text', 'item_id' => 910, 'title' => 'خانه' ] );
	test_assert_true( is_wp_error( $no_cap ) && 'mcp_forbidden' === $no_cap->get_error_code(), 'W3B.8: requires edit_theme_options capability' );
	$GLOBALS['wp_test_users'][1]->caps['edit_theme_options'] = true;

	// Atomic_Lock contention
	$m_lock_key = 'wp_seo_mcp_post_mut_910';
	$m_tok      = Atomic_Lock::acquire( $m_lock_key, 30, 0 );
	$m_locked   = $site_tool->handle( [ 'action' => 'update_menu_item_text', 'item_id' => 910, 'title' => 'قفل' ] );
	Atomic_Lock::release( $m_lock_key, (string) $m_tok );
	test_assert_true( is_wp_error( $m_locked ) && 'mcp_concurrent_mutation' === $m_locked->get_error_code(), 'W3B.9: menu write respects Atomic_Lock' );

	// Live update + verification + conflict rollback + force=true rollback
	$menu_live = $site_tool->handle( [
		'action'        => 'update_menu_item_text',
		'item_id'       => 910,
		'title'         => 'خانه',
		'attr_title'    => 'توضیح جدید منو',
		'expected_hash' => $menu_hash,
	] );
	test_assert_same( 'applied', $menu_live['status'] ?? '', 'W3B.10: menu live update applied' );
	test_assert_true( ! empty( $menu_live['verification']['verified'] ), 'W3B.11: menu live update verified' );
	test_assert_same( 'خانه', $GLOBALS['wp_test_posts'][910]->post_title, 'W3B.12: menu title persisted' );

	$GLOBALS['wp_test_posts'][910]->post_title = 'تغییر دستی منو';
	$menu_rb_conflict                          = $logger->rollback( (int) $menu_live['log_id'], false );
	test_assert_true( is_wp_error( $menu_rb_conflict ) && 'mcp_rollback_conflict' === $menu_rb_conflict->get_error_code(), 'W3B.13: menu rollback detects manual conflict' );

	$menu_rb_force = $logger->rollback( (int) $menu_live['log_id'], true );
	test_assert_true( true === $menu_rb_force, 'W3B.14: menu force=true rollback succeeds' );
	test_assert_same( 'صفحه اصلی', $GLOBALS['wp_test_posts'][910]->post_title, 'W3B.15: menu original title restored' );

	// Staging -> apply_staged for menu
	$settings                   = get_option( 'wp_seo_mcp_settings', [] );
	$settings['execution_mode'] = 'staging';
	update_option( 'wp_seo_mcp_settings', $settings );
	$menu_staged = $site_tool->handle( [ 'action' => 'update_menu_item_text', 'item_id' => 910, 'title' => 'منوی استیج‌شده' ] );
	test_assert_same( 'staged_for_approval', $menu_staged['status'] ?? '', 'W3B.16: menu staging returns staged_for_approval' );
	test_assert_true( true === $logger->apply_staged( (int) $menu_staged['log_id'] ), 'W3B.17: menu apply_staged succeeds' );
	test_assert_same( 'منوی استیج‌شده', $GLOBALS['wp_test_posts'][910]->post_title, 'W3B.18: staged menu title persisted' );

	$settings['execution_mode'] = 'live_safe';
	update_option( 'wp_seo_mcp_settings', $settings );

	// =========================================================================
	// PART C: edit_site_and_meta_text (Opt-In Custom Meta / ACF)
	// =========================================================================
	// Sanitizer blocklist check
	$sanitized_list = Tool_Site_Meta_Text::sanitize_meta_key_allowlist( "hero_subtitle\n_elementor_data\nrank_math_title\nyoast_meta\nwpseo_test\nvalid_key-2" );
	test_assert_same( [ 'hero_subtitle', 'valid_key-2' ], $sanitized_list, 'W3C.1: sanitize_meta_key_allowlist strips internal and SEO/Elementor keys' );

	update_post_meta( 901, 'non_scalar_meta', [ 'nested' => 'array' ] );
	$meta_list = $site_tool->handle( [ 'action' => 'list_custom_meta', 'post_id' => 901 ] );
	test_assert_true( ! is_wp_error( $meta_list ) && ! empty( $meta_list['allowlist_configured'] ), 'W3C.2: list_custom_meta reports configured allowlist' );
	test_assert_same( false, $meta_list['fields'][2]['editable'] ?? true, 'W3C.3: non_scalar_meta marked non-editable' );
	$hero_hash = (string) ( $meta_list['fields'][0]['content_hash'] ?? '' );

	// Negative checks
	$blk1 = $site_tool->handle( [ 'action' => 'update_custom_meta_text', 'post_id' => 901, 'meta_key' => '_elementor_data', 'value' => 'x' ] );
	test_assert_true( is_wp_error( $blk1 ) && 'mcp_meta_key_not_allowed' === $blk1->get_error_code(), 'W3C.4: rejects _elementor_data' );

	$blk2 = $site_tool->handle( [ 'action' => 'update_custom_meta_text', 'post_id' => 901, 'meta_key' => 'rank_math_title', 'value' => 'x' ] );
	test_assert_true( is_wp_error( $blk2 ) && 'mcp_meta_key_not_allowed' === $blk2->get_error_code(), 'W3C.5: rejects rank_math_title' );

	$not_allowlisted = $site_tool->handle( [ 'action' => 'update_custom_meta_text', 'post_id' => 901, 'meta_key' => 'unlisted_key', 'value' => 'x' ] );
	test_assert_true( is_wp_error( $not_allowlisted ) && 'mcp_meta_key_not_allowed' === $not_allowlisted->get_error_code(), 'W3C.6: rejects non-allowlisted meta key' );

	$non_scalar = $site_tool->handle( [ 'action' => 'update_custom_meta_text', 'post_id' => 901, 'meta_key' => 'non_scalar_meta', 'value' => 'x' ] );
	test_assert_true( is_wp_error( $non_scalar ) && 'mcp_non_scalar_meta' === $non_scalar->get_error_code(), 'W3C.7: rejects non-scalar stored meta' );

	$stale_meta = $site_tool->handle( [
		'action'        => 'update_custom_meta_text',
		'post_id'       => 901,
		'meta_key'      => 'hero_subtitle',
		'value'         => 'جدید',
		'expected_hash' => 'bad_hash',
	] );
	test_assert_true( is_wp_error( $stale_meta ) && 'mcp_stale_custom_meta' === $stale_meta->get_error_code(), 'W3C.8: rejects stale expected_hash on custom meta' );

	// Live update with allow_inline_html + XSS stripping + verification + rollback
	$meta_live = $site_tool->handle( [
		'action'            => 'update_custom_meta_text',
		'post_id'           => 901,
		'meta_key'          => 'hero_subtitle',
		'value'             => 'متن <strong>تست</strong> <script>alert(1)</script>',
		'allow_inline_html' => true,
		'expected_hash'     => $hero_hash,
	] );
	test_assert_same( 'applied', $meta_live['status'] ?? '', 'W3C.9: custom meta live update applied' );
	test_assert_true( ! empty( $meta_live['verification']['verified'] ), 'W3C.10: custom meta live update verified' );
	$stored_hero = (string) get_post_meta( 901, 'hero_subtitle', true );
	test_assert_true( false !== strpos( $stored_hero, '<strong>تست</strong>' ) && false === strpos( $stored_hero, '<script>' ), 'W3C.11: allow_inline_html keeps safe inline tag and strips script' );

	// Conflict rollback + force=true rollback
	update_post_meta( 901, 'hero_subtitle', 'تغییر دستی متا' );
	$meta_rb_conflict = $logger->rollback( (int) $meta_live['log_id'], false );
	test_assert_true( is_wp_error( $meta_rb_conflict ) && 'mcp_rollback_conflict' === $meta_rb_conflict->get_error_code(), 'W3C.12: custom meta rollback detects conflict' );

	$meta_rb_force = $logger->rollback( (int) $meta_live['log_id'], true );
	test_assert_true( true === $meta_rb_force, 'W3C.13: custom meta force=true rollback succeeds' );
	test_assert_same( 'زیرتیتر سفارشی', (string) get_post_meta( 901, 'hero_subtitle', true ), 'W3C.14: custom meta original value restored' );

	// Staging -> apply_staged for custom meta
	$settings['execution_mode'] = 'staging';
	update_option( 'wp_seo_mcp_settings', $settings );
	$meta_staged = $site_tool->handle( [
		'action'   => 'update_custom_meta_text',
		'post_id'  => 901,
		'meta_key' => 'cta_badge',
		'value'    => 'پیشنهاد ویژه',
	] );
	test_assert_same( 'staged_for_approval', $meta_staged['status'] ?? '', 'W3C.15: custom meta staging returns staged_for_approval' );
	test_assert_true( true === $logger->apply_staged( (int) $meta_staged['log_id'] ), 'W3C.16: custom meta apply_staged succeeds' );
	test_assert_same( 'پیشنهاد ویژه', (string) get_post_meta( 901, 'cta_badge', true ), 'W3C.17: staged custom meta persisted' );
}
