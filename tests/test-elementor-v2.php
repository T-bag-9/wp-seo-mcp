<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Elementor_Audit;
use WP_SEO_MCP\Tools\Tool_Elementor_Text;

function run_elementor_v2_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'staging',
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	// Page with V4 Atomic widgets (html-v3 editable, html-v3 with children locked, e-button static link, e-button query link, unknown $$type, classic image, atomic e-image, missing-alt image) + empty {}.
	$GLOBALS['wp_test_posts'][50] = new WP_Post( [ 'ID' => 50, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'v4-page', 'post_title' => 'V4 Page' ] );

	$v4_elements = [
		[
			'id'       => 'sec_v4',
			'elType'   => 'e-flexbox',
			'settings' => [ '_empty_keep' => new stdClass() ],
			'elements' => [
				[
					'id'       => 'eh_ok',
					'elType'   => 'e-heading',
					'settings' => [
						'title' => [
							'$$type' => 'html-v3',
							'value'  => [
								'content'  => [ '$$type' => 'string', 'value' => 'Old V4 Heading' ],
								'children' => [],
							],
						],
						'tag'   => [ '$$type' => 'string', 'value' => 'h2' ],
					],
				],
				[
					'id'       => 'eh_children',
					'elType'   => 'e-heading',
					'settings' => [
						'title' => [
							'$$type' => 'html-v3',
							'value'  => [
								'content'  => [ '$$type' => 'string', 'value' => 'Locked Heading' ],
								'children' => [ [ 'id' => 'span1' ] ],
							],
						],
					],
				],
				[
					'id'       => 'eb_ok',
					'elType'   => 'e-button',
					'settings' => [
						'text' => [ '$$type' => 'string', 'value' => 'Click Me' ],
						'link' => [
							'$$type' => 'link',
							'value'  => [
								'destination'   => [ '$$type' => 'url', 'value' => 'https://example.com/old' ],
								'isTargetBlank' => [ '$$type' => 'boolean', 'value' => false ],
							],
						],
					],
				],
				[
					'id'       => 'eb_query',
					'elType'   => 'e-button',
					'settings' => [
						'text' => [ '$$type' => 'string', 'value' => 'Query Btn' ],
						'link' => [
							'$$type' => 'link',
							'value'  => [
								'destination' => [ '$$type' => 'query', 'value' => [ 'id' => 99 ] ],
							],
						],
					],
				],
				[
					'id'       => 'ep_unknown',
					'elType'   => 'e-paragraph',
					'settings' => [
						'paragraph' => [ '$$type' => 'custom-prop-v9', 'value' => 'X' ],
					],
				],
				[
					'id'         => 'img_classic',
					'elType'     => 'widget',
					'widgetType' => 'image',
					'settings'   => [
						'image' => [ 'id' => 501, 'alt' => 'Stale Classic Alt' ],
					],
				],
				[
					'id'       => 'img_atomic',
					'elType'   => 'e-image',
					'settings' => [
						'image' => [
							'$$type' => 'image',
							'value'  => [
								'src' => [
									'$$type' => 'image-src',
									'value'  => [ 'id' => [ '$$type' => 'number', 'value' => 502 ] ],
								],
								'alt' => [ '$$type' => 'string', 'value' => '' ],
							],
						],
					],
				],
				[
					'id'         => 'img_missing_lib',
					'elType'     => 'widget',
					'widgetType' => 'image',
					'settings'   => [
						'image' => [ 'id' => 503, 'alt' => '' ],
					],
				],
			],
		],
	];

	update_post_meta( 50, '_elementor_data', json_encode( $v4_elements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	update_post_meta( 50, '_elementor_edit_mode', 'builder' );

	update_post_meta( 501, '_wp_attachment_image_alt', 'Fresh Classic Alt' );
	update_post_meta( 502, '_wp_attachment_image_alt', 'Fresh Atomic Alt' );
	// 503 intentionally has no _wp_attachment_image_alt.

	$auth   = new Auth();
	$auth->set_client_context( 'tok_el', [ 'read_only', 'meta_write', 'content_write' ] );
	$guard  = new Guard( $auth );
	$logger = new Audit_Logger( new Native_Adapter(), $auth );
	$tool   = new Tool_Elementor_Text( $guard, $logger );

	// 1. list_widgets reports editable_via and lock_reason accurately.
	$listed = $tool->handle( [ 'action' => 'list_widgets', 'post_id' => 50 ] );
	$by_id  = [];
	foreach ( $listed['widgets'] ?? [] as $w ) {
		$by_id[ $w['widget_id'] ] = $w;
	}
	test_assert_true( true === ( $by_id['eh_ok']['editable'] ?? false ), 'eh_ok is editable' );
	test_assert_same( 'update_atomic_widget', $by_id['eh_ok']['editable_via'] ?? '', 'eh_ok editable_via update_atomic_widget' );
	test_assert_true( false === ( $by_id['eh_children']['editable'] ?? true ), 'eh_children is locked' );
	test_assert_same( 'html_v3_has_children', $by_id['eh_children']['lock_reason'] ?? '', 'eh_children lock_reason is html_v3_has_children' );
	test_assert_true( false === ( $by_id['eb_query']['link_editable'] ?? true ), 'eb_query link is locked' );
	test_assert_true( false === ( $by_id['ep_unknown']['editable'] ?? true ), 'ep_unknown is locked' );

	// 2. Locked mutations fail immediately even in staging mode.
	test_assert_error_code( 'mcp_unsupported_atomic_prop', $tool->handle( [ 'action' => 'update_atomic_widget', 'post_id' => 50, 'widget_id' => 'eh_children', 'text' => 'Hack' ] ), 'html-v3 with children blocked' );
	test_assert_error_code( 'mcp_dynamic_field_locked', $tool->handle( [ 'action' => 'update_atomic_widget', 'post_id' => 50, 'widget_id' => 'eb_query', 'url' => 'https://example.com/x' ] ), 'query link blocked' );
	test_assert_error_code( 'mcp_unsupported_atomic_prop', $tool->handle( [ 'action' => 'update_atomic_widget', 'post_id' => 50, 'widget_id' => 'ep_unknown', 'text' => 'Hack' ] ), 'unknown $$type blocked' );

	// 3. Stage e-heading -> Stale Snapshot check -> Fresh Stage -> Apply -> Rollback Conflict -> Force Rollback -> {} preserved.
	$staged1 = $tool->handle( [ 'action' => 'update_atomic_widget', 'post_id' => 50, 'widget_id' => 'eh_ok', 'text' => 'New V4 Heading', 'tag' => 'h1' ] );
	test_assert_same( 'staged_for_approval', $staged1['status'] ?? '', 'eh_ok staged in staging mode' );

	// Mutate live heading manually -> triggers mcp_stale_snapshot on apply_staged.
	$raw_now = (string) get_post_meta( 50, '_elementor_data', true );
	update_post_meta( 50, '_elementor_data', str_replace( 'Old V4 Heading', 'Manual Edit', $raw_now ) );
	test_assert_error_code( 'mcp_stale_snapshot', $logger->apply_staged( (int) $staged1['log_id'] ), 'apply_staged detects stale snapshot on atomic widget' );

	// Fresh stage on current live state -> apply_staged succeeds & saves revision.
	$GLOBALS['wp_test_revisions'] = [];
	$staged2 = $tool->handle( [ 'action' => 'update_atomic_widget', 'post_id' => 50, 'widget_id' => 'eh_ok', 'text' => 'Final V4 Heading', 'tag' => 'h1' ] );
	test_assert_true( true === $logger->apply_staged( (int) $staged2['log_id'] ), 'Fresh atomic staged item applies cleanly' );
	test_assert_true( in_array( 50, $GLOBALS['wp_test_revisions'], true ), 'Atomic apply_staged saves post revision' );

	$after_apply_raw = (string) get_post_meta( 50, '_elementor_data', true );
	test_assert_true( false !== strpos( $after_apply_raw, '"_empty_keep":{}' ), 'Empty {} preserved after atomic update' );
	test_assert_true( false !== strpos( $after_apply_raw, 'Final V4 Heading' ), 'Atomic html-v3 text updated' );

	// Manual edit after apply -> rollback conflict -> force rollback restores 'Manual Edit'.
	update_post_meta( 50, '_elementor_data', str_replace( 'Final V4 Heading', 'Post-Apply Manual', $after_apply_raw ) );
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( (int) $staged2['log_id'], false ), 'Atomic rollback detects conflict' );
	test_assert_true( true === $logger->rollback( (int) $staged2['log_id'], true ), 'Atomic force rollback succeeds' );
	$after_rb_raw = (string) get_post_meta( 50, '_elementor_data', true );
	test_assert_true( false !== strpos( $after_rb_raw, 'Manual Edit' ) && false !== strpos( $after_rb_raw, '"_empty_keep":{}' ), 'Atomic force rollback restores previous text and {}' );

	// 4. Switch to live_safe: e-button link + is_external update & rollback.
	$opts = get_option( 'wp_seo_mcp_settings' );
	$opts['execution_mode'] = 'live_safe';
	update_option( 'wp_seo_mcp_settings', $opts );

	$btn_res = $tool->handle( [ 'action' => 'update_atomic_widget', 'post_id' => 50, 'widget_id' => 'eb_ok', 'url' => 'https://example.com/new', 'is_external' => true ] );
	test_assert_same( 'applied', $btn_res['status'] ?? '', 'e-button link applied in live_safe' );
	$btn_state = \WP_SEO_MCP\Integrations\Elementor_V2_Service::read_atomic_widget_state( 50, 'eb_ok' );
	test_assert_same( 'https://example.com/new', $btn_state['link_url'] ?? '', 'e-button destination updated' );
	test_assert_same( true, $btn_state['link_is_external'] ?? false, 'e-button isTargetBlank updated' );

	test_assert_true( true === $logger->rollback( (int) $btn_res['log_id'] ), 'e-button rollback succeeds' );
	$btn_rb = \WP_SEO_MCP\Integrations\Elementor_V2_Service::read_atomic_widget_state( 50, 'eb_ok' );
	test_assert_same( 'https://example.com/old', $btn_rb['link_url'] ?? '', 'e-button destination rolled back' );
	test_assert_same( false, $btn_rb['link_is_external'] ?? true, 'e-button isTargetBlank rolled back' );

	// 5. sync_image_alts: default dry_run=true, explicit dry_run, apply (classic + atomic + missing_in_media_library), cache_flushed, rollback.
	$default_dry = $tool->handle( [ 'action' => 'sync_image_alts', 'post_id' => 50 ] );
	test_assert_same( 'dry_run', $default_dry['status'] ?? '', 'sync_image_alts defaults to dry_run=true when dry_run is omitted' );
	$alt_before = \WP_SEO_MCP\Integrations\Elementor_V2_Service::get_image_alt_map( 50 );
	test_assert_same( 'Stale Classic Alt', $alt_before['img_classic'] ?? '', 'Default dry_run does not mutate classic image alt' );

	$dry = $tool->handle( [ 'action' => 'sync_image_alts', 'post_id' => 50, 'dry_run' => true ] );
	test_assert_same( 'dry_run', $dry['status'] ?? '', 'sync_image_alts dry_run returns dry_run status' );
	test_assert_same( 2, $dry['pending_sync_count'] ?? 0, 'dry_run finds 2 pending image alts (classic + atomic)' );
	test_assert_same( 1, $dry['missing_in_media_count'] ?? 0, 'dry_run reports 1 missing_in_media_library' );

	$sync_res = $tool->handle( [ 'action' => 'sync_image_alts', 'post_id' => 50, 'dry_run' => false ] );
	test_assert_same( 'applied', $sync_res['status'] ?? '', 'sync_image_alts applies in live_safe' );
	$alt_map = \WP_SEO_MCP\Integrations\Elementor_V2_Service::get_image_alt_map( 50 );
	test_assert_same( 'Fresh Classic Alt', $alt_map['img_classic'] ?? '', 'Classic image widget alt synced' );
	test_assert_same( 'Fresh Atomic Alt', $alt_map['img_atomic'] ?? '', 'Atomic e-image widget alt synced' );

	// Cache-flush-only path when alts already match but _elementor_element_cache exists.
	update_post_meta( 50, '_elementor_element_cache', 'cached-blob' );
	$flush_res = $tool->handle( [ 'action' => 'sync_image_alts', 'post_id' => 50, 'dry_run' => false ] );
	test_assert_same( 'cache_flushed', $flush_res['status'] ?? '', 'sync_image_alts flushes _elementor_element_cache when pending_sync is empty' );
	test_assert_same( '', (string) get_post_meta( 50, '_elementor_element_cache', true ), '_elementor_element_cache deleted' );

	// Rollback alt_sync restores original widget alts.
	test_assert_true( true === $logger->rollback( (int) $sync_res['log_id'] ), 'alt_sync rollback succeeds' );
	$alt_map_rb = \WP_SEO_MCP\Integrations\Elementor_V2_Service::get_image_alt_map( 50 );
	test_assert_same( 'Stale Classic Alt', $alt_map_rb['img_classic'] ?? '', 'Classic image alt restored on rollback' );
	test_assert_same( '', $alt_map_rb['img_atomic'] ?? 'nonempty', 'Atomic e-image alt restored on rollback' );

	// 6. template_impact (Blast Radius) with include/general, exclude/singular/post/101, and header H1 warning.
	$GLOBALS['wp_test_posts'][101] = new WP_Post( [ 'ID' => 101, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'p101', 'post_title' => 'P101' ] );
	$GLOBALS['wp_test_posts'][102] = new WP_Post( [ 'ID' => 102, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'p102', 'post_title' => 'P102' ] );
	// Note: post 50 is already a published 'page', so total published in ['post','page'] = 3 (50, 101, 102).

	$GLOBALS['wp_test_posts'][200] = new WP_Post( [ 'ID' => 200, 'post_type' => 'elementor_library', 'post_status' => 'publish', 'post_name' => 'hdr', 'post_title' => 'Global Header' ] );
	update_post_meta( 200, '_elementor_template_type', 'header' );
	update_post_meta( 200, '_elementor_conditions', [ 'include/general', 'exclude/singular/post/101' ] );
	update_post_meta( 200, '_elementor_data', json_encode( [
		[ 'id' => 'hdr_h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'Site Logo', 'header_size' => 'h1' ] ],
	] ) );

	$audit_tool = new Tool_Elementor_Audit( $guard );
	$impact_res = $audit_tool->handle( [ 'action' => 'template_impact', 'template_id' => 200 ] );
	$tpl        = $impact_res['templates'][0] ?? [];
	test_assert_same( 'header', $tpl['template_type'] ?? '', 'template_impact identifies header template' );
	test_assert_same( 2, $tpl['affected_posts_count'] ?? -1, 'template_impact calculates 3 - 1 = 2 affected posts' );
	test_assert_same( true, $tpl['includes_archives'] ?? false, 'template_impact detects archive coverage from include/general' );
	test_assert_same( 'high', $tpl['blast_radius_risk'] ?? '', 'template_impact marks global header as high risk' );
	test_assert_same( 1, $tpl['h1_count'] ?? 0, 'template_impact counts H1 inside header template' );
	test_assert_true( ! empty( $tpl['warnings'] ) && false !== strpos( implode( ' ', $tpl['warnings'] ), 'duplicate H1' ), 'template_impact emits duplicate H1 warning for header' );
}
