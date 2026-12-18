<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Client_Approval_Portal;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Elementor_Text;
use WP_SEO_MCP\Tools\Tool_Reports;
use WP_SEO_MCP\Tools\Tool_SEO_Controls;

function run_wave9_agency_mcp_atomic_tests(): void {
	wp_seo_mcp_test_reset();

	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '2.2.0', '>=' ), '9.1: WP_SEO_MCP_VERSION >= 2.2.0' );

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_posts' => true, 'edit_post' => true ],
	];

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'               => true,
			'bound_user_id'         => 1,
			'execution_mode'        => 'staging',
			'allowed_post_types'    => [ 'post', 'page' ],
			'protect_page_builders' => false,
		],
		false
	);

	$GLOBALS['wp_test_posts'][9001] = new WP_Post(
		[
			'ID'           => 9001,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'صفحه تحویل آژانس',
			'post_name'    => 'agency-handover-post',
			'post_content' => '<p>محتوای نمونه.</p>',
		]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_wave9', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );

	// =========================================================================
	// 1. Handover Pack & Passwordless Client Approval Portal (HMAC + 1-Time)
	// =========================================================================
	$batch_id = 'batch_wave9_client';
	$log_id   = $logger->record(
		'update_seo_metadata',
		9001,
		'seo:title',
		'',
		'عنوان تاییدشده توسط کارفرما',
		Audit_Logger::STATUS_PENDING,
		[ 'batch_id' => $batch_id ]
	);

	$report_gen = new Report_Generator( $guard, $adapter, $logger );
	$portal     = new Client_Approval_Portal( $logger );
	$tool_rep   = new Tool_Reports( $guard, $report_gen, $portal );

	$handover_json = $tool_rep->handle( [ 'action' => 'handover_pack', 'format' => 'json', 'days' => 30 ] );
	test_assert_true( is_array( $handover_json ) && ! is_wp_error( $handover_json ), '9.2: handover_pack JSON report generates cleanly' );
	test_assert_true( ! empty( $handover_json['data']['handover_ready'] ), '9.3: handover_pack marks handover_ready=true' );
	test_assert_same( 1, (int) ( $handover_json['data']['pending_batches'][ $batch_id ] ?? 0 ), '9.4: handover_pack includes pending batch summary' );

	$handover_html = $tool_rep->handle( [ 'action' => 'handover_pack', 'format' => 'html', 'client_name' => 'شرکت نمونه' ] );
	test_assert_true( is_array( $handover_html ) && false !== strpos( (string) ( $handover_html['html'] ?? '' ), 'خلاصه تحویل پروژه' ), '9.5: handover_pack renders Persian RTL HTML' );

	$handover_csv = $tool_rep->handle( [ 'action' => 'handover_pack', 'format' => 'csv', 'days' => 30 ] );
	test_assert_true( is_array( $handover_csv ) && false !== strpos( (string) ( $handover_csv['csv'] ?? '' ), '"pending_batches_count","1"' ), '9.5b: handover_pack CSV exports accurate handover metrics' );

	$link_res = $tool_rep->handle(
		[
			'action'      => 'create_approval_link',
			'batch_id'    => $batch_id,
			'ttl_hours'   => 24,
			'client_name' => 'شرکت نمونه',
		]
	);
	test_assert_true( is_array( $link_res ) && ! is_wp_error( $link_res ), '9.6: create_approval_link succeeds via MCP tool' );
	test_assert_true( ! isset( $link_res['token'] ) && ! isset( $link_res['portal_url'] ), '9.6b: MCP create_approval_link withholds raw token and portal_url (anti self-approval)' );
	test_assert_same( 'wp_admin_only', $link_res['delivery'] ?? '', '9.6c: MCP create_approval_link marks delivery=wp_admin_only' );

	// Direct wp-admin / server-side issuance returns full signed token and portal_url for human delivery
	$admin_link = $portal->create_approval_link( $batch_id, 24, 'شرکت نمونه' );
	test_assert_true( is_array( $admin_link ) && ! is_wp_error( $admin_link ), '9.6d: Direct wp-admin create_approval_link generates signed link' );
	test_assert_true( false !== strpos( (string) ( $admin_link['portal_url'] ?? '' ), 'format=html' ), '9.6e: portal_url includes format=html for direct browser preview' );
	$token = (string) ( $admin_link['token'] ?? '' );
	test_assert_true( '' !== $token && false !== strpos( $token, '.' ), '9.7: Signed token contains payload.signature' );

	// Tampered signature must fail
	$tampered = $portal->verify_token( $token . 'x' );
	test_assert_true( is_wp_error( $tampered ) && 'mcp_invalid_approval_signature' === $tampered->get_error_code(), '9.8: Tampered HMAC signature is rejected' );

	// GET portal preview (passwordless)
	$get_resp = $portal->handle_get( new WP_REST_Request( [], '', 'GET', '/seo-mcp/v1/approval-portal', [ 'token' => $token, 'format' => 'html' ] ) );
	test_assert_same( 200, $get_resp->get_status(), '9.9: Passwordless GET approval portal returns 200 HTML' );
	test_assert_true( false !== strpos( (string) $get_resp->get_data(), $batch_id ), '9.10: Approval portal HTML displays bound batch_id' );

	// POST approve executes batch and consumes one-time token
	$post_req = new WP_REST_Request( [], (string) wp_json_encode( [ 'token' => $token, 'decision' => 'approve' ] ), 'POST', '/seo-mcp/v1/approval-portal' );
	$post_res = $portal->handle_post( $post_req );
	test_assert_same( 200, $post_res->get_status(), '9.11: POST approval decision returns 200' );
	$post_data = $post_res->get_data();
	test_assert_true( ! empty( $post_data['token_consumed'] ), '9.12: Approval token marked consumed after decision' );
	test_assert_same( [ $log_id ], $post_data['succeeded_ids'] ?? [], '9.12b: Approval POST returns applied succeeded_ids' );
	test_assert_same( 'عنوان تاییدشده توسط کارفرما', $adapter->get_field( 9001, 'title' ), '9.13: Approved batch change applied to live SEO title' );

	// Replay attempt must fail with 403
	$replay_res = $portal->handle_post( $post_req );
	test_assert_same( 403, $replay_res->get_status(), '9.14: Replaying one-time approval token is blocked with 403' );

	// =========================================================================
	// 2. Modern MCP Protocol: Elicitation & MCP Apps UI Cards
	// =========================================================================
	$registry = new Tool_Registry();
	( new Tool_SEO_Controls( $guard, $logger ) )->register( $registry );
	$registry->register(
		'diagnose_page',
		'Mock diagnose_page for UI card test',
		[ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ] ],
		static fn( array $a ): array => [
			'post_id' => (int) ( $a['post_id'] ?? 0 ),
			'url'     => 'https://example.com/agency-handover-post/',
			'meta'    => [ 'seo_title' => 'عنوان سئو تست', 'meta_description' => 'توضیحات متا تست' ],
		]
	);

	$rpc  = new JsonRpc_Handler( $registry, $auth );
	$init = $rpc->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => [
				'protocolVersion' => '2025-11-25',
				'capabilities'    => [
					'elicitation' => [ 'supported' => true ],
					'ui'          => [ 'supported' => true ],
				],
			],
		]
	);
	test_assert_true( ! empty( $init['result']['capabilities']['experimental']['elicitation']['supported'] ), '9.15: Server advertises experimental.elicitation capability' );
	test_assert_true( ! empty( $init['result']['capabilities']['experimental']['ui']['supported'] ), '9.16: Server advertises experimental.ui capability' );

	// High-risk noindex call triggers elicitation before execution
	$elicit_res = $rpc->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 2,
			'method'  => 'tools/call',
			'params'  => [
				'name'      => 'manage_seo_controls',
				'arguments' => [
					'action'     => 'set_robots',
					'post_id'    => 9001,
					'directives' => [ 'noindex', 'follow' ],
				],
			],
		]
	);
	test_assert_same( 'elicitation_required', $elicit_res['result']['_meta']['elicitation']['status'] ?? '', '9.17: High-risk noindex triggers MCP elicitation when client supports it' );

	// Confirmed high-risk call proceeds normally
	$confirmed_res = $rpc->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 3,
			'method'  => 'tools/call',
			'params'  => [
				'name'      => 'manage_seo_controls',
				'arguments' => [
					'action'                 => 'set_robots',
					'post_id'                => 9001,
					'directives'             => [ 'noindex', 'follow' ],
					'_elicitation_confirmed' => true,
				],
			],
		]
	);
	test_assert_true( empty( $confirmed_res['result']['_meta']['elicitation'] ), '9.18: _elicitation_confirmed=true bypasses prompt and executes tool' );

	// MCP Apps UI SERP card attached on diagnose_page
	$ui_res = $rpc->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 4,
			'method'  => 'tools/call',
			'params'  => [
				'name'      => 'diagnose_page',
				'arguments' => [ 'post_id' => 9001 ],
			],
		]
	);
	test_assert_same( 'serp_preview', $ui_res['result']['_meta']['ui']['type'] ?? '', '9.19: MCP Apps UI attaches serp_preview card for diagnose_page' );
	test_assert_same( 'عنوان سئو تست', $ui_res['result']['_meta']['ui']['title'] ?? '', '9.20: SERP UI card carries SEO title' );

	// =========================================================================
	// 3. Elementor Atomic V4 Write Support Completion (e-image alt + link + rollback)
	// =========================================================================
	$atomic_doc = [
		[
			'id'       => 'sec_v4',
			'elType'   => 'e-flexbox',
			'elements' => [
				[
					'id'       => 'img_v4_1',
					'elType'   => 'e-image',
					'settings' => [
						'image' => [
							'$$type' => 'image',
							'value'  => [
								'id'  => [ '$$type' => 'number', 'value' => 55 ],
								'alt' => [ '$$type' => 'string', 'value' => 'متن جایگزین قدیم' ],
							],
						],
						'link'  => [
							'$$type' => 'link',
							'value'  => [
								'destination'   => [ '$$type' => 'url', 'value' => 'https://example.com/old' ],
								'isTargetBlank' => [ '$$type' => 'boolean', 'value' => false ],
							],
						],
					],
				],
			],
		],
	];

	update_post_meta( 9001, '_elementor_edit_mode', 'builder' );
	update_post_meta( 9001, '_elementor_data', (string) wp_json_encode( $atomic_doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

	$el_tool = new Tool_Elementor_Text( $guard, $logger );
	$staged  = $el_tool->handle(
		[
			'action'      => 'update_atomic_widget',
			'post_id'     => 9001,
			'widget_id'   => 'img_v4_1',
			'alt'         => 'متن جایگزین جدید سئو',
			'url'         => 'https://example.com/new-target',
			'is_external' => true,
		]
	);
	test_assert_true( is_array( $staged ) && ! is_wp_error( $staged ), '9.21: update_atomic_widget stages e-image alt + link update' );
	test_assert_same( 'staged_for_approval', $staged['status'] ?? '', '9.22: Atomic e-image edit respects staging mode' );

	$el_log_id = (int) ( $staged['log_id'] ?? 0 );
	$applied   = $logger->apply_staged( $el_log_id );
	test_assert_same( true, $applied, '9.23: Audit_Logger::apply_staged applies Atomic e-image update cleanly' );

	$live_img = Elementor_V2_Service::read_atomic_widget_state( 9001, 'img_v4_1' );
	test_assert_same( 'متن جایگزین جدید سئو', $live_img['alt'] ?? '', '9.24: Atomic e-image alt updated losslessly' );
	test_assert_same( 'https://example.com/new-target', $live_img['link_url'] ?? '', '9.25: Atomic e-image link updated losslessly' );

	$reverted = $logger->rollback( $el_log_id );
	test_assert_same( true, $reverted, '9.26: Atomic e-image change rolls back cleanly' );
	$after_rb = Elementor_V2_Service::read_atomic_widget_state( 9001, 'img_v4_1' );
	test_assert_same( 'متن جایگزین قدیم', $after_rb['alt'] ?? '', '9.27: Atomic e-image alt restored to exact previous value on rollback' );
}
